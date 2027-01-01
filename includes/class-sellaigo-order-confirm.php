<?php
/**
 * Confirming a cash-on-delivery order by SMS: a code before the order is made,
 * or a link after it. The merchant chooses; both are off until then.
 *
 * Neither may cost a sale. Where no SMS can be sent the order goes on as if
 * nothing had been asked, with a note on it that says so.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Order_Confirm {

	const ASK_ACTION = 'sellaigo_ask_confirmation';

	/** Where a link stands on an order: waiting, confirmed, cancelled, no_reply, or not_asked. */
	const META_STATE = '_sellaigo_confirm_state';

	/** Seconds the shopper waits for SellAIGo, which itself gives up on an SMS after five. */
	const CODE_TIMEOUT   = 10;
	const CODE_TTL       = 600;
	const CODE_TRIES     = 5;
	const CODES_PER_HOUR = 4;
	/** The order may still be on its way to SellAIGo when the link is asked for. */
	const ASK_TRIES      = 6;
	/** SellAIGo answers about at most this many orders in one request. */
	const POLL_BATCH     = 100;

	/** @var SellAIGo_Settings */
	private $settings;
	/** @var SellAIGo_Api_Client */
	private $api;
	/** @var SellAIGo_Sms */
	private $sms;

	public function __construct( SellAIGo_Settings $settings, SellAIGo_Api_Client $api, SellAIGo_Sms $sms ) {
		$this->settings = $settings;
		$this->api      = $api;
		$this->sms      = $sms;
	}

	public function register() {
		// Answers are read even after the switch is turned off: links already sent still get them.
		add_action( SELLAIGO_POLL_CRON, array( $this, 'poll' ), 20 );
		add_action( self::ASK_ACTION, array( $this, 'ask' ), 10, 2 );
		if ( SellAIGo_Order_Form_Options::CONFIRM_LINK === SellAIGo_Order_Form_Options::get( 'confirm' ) ) {
			add_action( 'woocommerce_checkout_order_processed', array( $this, 'schedule' ), 60, 1 );
			add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'schedule' ), 60, 1 );
		}
	}

	/* ── A code before the order ─────────────────────────────────────────── */

	/** Whether this number is asked for a code. */
	public function wants_code( $phone ) {
		return SellAIGo_Order_Form_Options::CONFIRM_CODE === SellAIGo_Order_Form_Options::get( 'confirm' )
			&& $this->sms->can_send_codes()
			&& ( ! SellAIGo_Order_Form_Options::get( 'confirm_new' ) || ! $this->has_kept_order( $phone ) );
	}

	/**
	 * Send a code: with the SMS plugin this site has, else through SellAIGo.
	 *
	 * @param string $phone Canonical number.
	 * @return string|WP_Error The challenge to answer; '' when no SMS could be
	 *         sent, so the order goes on; an error when this number has had its
	 *         share of codes, which must not become a way past them.
	 */
	public function send_code( $phone ) {
		return SellAIGo_Sms::can_text_strangers() ? $this->send_own_code( $phone ) : $this->send_sellaigo_code( $phone );
	}

	/** SellAIGo makes the code, keeps it and counts the tries; this site only remembers the number. */
	private function send_sellaigo_code( $phone ) {
		$res = $this->api->request( 'POST', '/connect/order-codes', self::code_request( $phone ), self::CODE_TIMEOUT );
		if ( is_wp_error( $res ) ) {
			return '';
		}
		if ( empty( $res['sent'] ) ) {
			$held = isset( $res['reason'] ) && in_array( $res['reason'], array( 'wait', 'too_many' ), true );
			return $held ? new WP_Error( $res['reason'], sanitize_text_field( $res['message'] ) ) : '';
		}
		$challenge = wp_generate_password( 32, false );
		set_transient( self::challenge_key( $challenge ), array( 'phone' => $phone, 'sellaigo' => true ), self::CODE_TTL );
		return $challenge;
	}

	private static function code_request( $phone ) {
		return array(
			'externalSource' => 'woocommerce',
			'phone'          => $phone,
			'language'       => SellAIGo_Order_Form_Options::language(),
		);
	}

	/** @return string|WP_Error As send_code(). */
	private function send_own_code( $phone ) {
		$count_key = 'sellaigo_codes_' . md5( $phone );
		$sent      = (int) get_transient( $count_key );
		if ( $sent >= self::CODES_PER_HOUR ) {
			return new WP_Error( 'too_many', SellAIGo_Order_Form_Options::text( 'too_many' ) );
		}
		$code = (string) wp_rand( 100000, 999999 );
		if ( ! SellAIGo_Sms::text_stranger( $phone, SellAIGo_Order_Form_Options::text( 'code_sms', self::shop_name(), $code ) ) ) {
			return '';
		}
		set_transient( $count_key, $sent + 1, HOUR_IN_SECONDS );
		$challenge = wp_generate_password( 32, false );
		set_transient(
			self::challenge_key( $challenge ),
			array(
				'phone' => $phone,
				'hash'  => wp_hash( $challenge . '|' . $code ),
				'tries' => 0,
			),
			self::CODE_TTL
		);
		return $challenge;
	}

	/**
	 * Whether the code is the one sent to this number. A right answer is used
	 * up; after too many wrong ones the code is dead.
	 *
	 * @return bool|null Null when SellAIGo could not be asked, which is no fault of the shopper's.
	 */
	public function check_code( $challenge, $code, $phone ) {
		$key  = self::challenge_key( $challenge );
		$kept = get_transient( $key );
		if ( ! is_array( $kept ) || $kept['phone'] !== $phone ) {
			return false;
		}
		if ( ! empty( $kept['sellaigo'] ) ) {
			$correct = $this->check_sellaigo_code( $code, $phone );
			if ( $correct ) {
				delete_transient( $key );
			}
			return $correct;
		}
		if ( $kept['tries'] >= self::CODE_TRIES ) {
			return false;
		}
		if ( hash_equals( $kept['hash'], wp_hash( $challenge . '|' . $code ) ) ) {
			delete_transient( $key );
			return true;
		}
		++$kept['tries'];
		set_transient( $key, $kept, self::CODE_TTL );
		return false;
	}

	/** @return bool|null As check_code(). */
	private function check_sellaigo_code( $code, $phone ) {
		if ( ! preg_match( '/^\d{6}$/', $code ) ) {
			return false;
		}
		$res = $this->api->request( 'POST', '/connect/order-codes/check', self::code_request( $phone ) + array( 'code' => $code ), self::CODE_TIMEOUT );
		if ( is_wp_error( $res ) ) {
			// A refusal (4xx) must not become a way past the code; silence or a fault there may.
			$data   = $res->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
			return $status >= 400 && $status < 500 ? false : null;
		}
		return ! empty( $res['correct'] );
	}

	private static function challenge_key( $challenge ) {
		return 'sellaigo_code_' . md5( (string) $challenge );
	}

	/** An earlier order on this number that went ahead: nobody needs to prove it twice. */
	private function has_kept_order( $phone ) {
		$args = array(
			'limit'  => 1,
			'return' => 'ids',
			'status' => array( 'wc-processing', 'wc-completed' ),
		);
		if ( SellAIGo_Order_Courier::hpos_enabled() ) {
			foreach ( SellAIGo_Order_Courier::phone_variants( $phone ) as $written ) {
				if ( wc_get_orders( $args + array( 'billing_phone' => $written ) ) ) {
					return true;
				}
			}
			return false;
		}
		$ids = SellAIGo_Order_Courier::order_ids_by_phone( $phone, 0 );
		return $ids && wc_get_orders( $args + array( 'include' => $ids ) );
	}

	/* ── A link after the order ──────────────────────────────────────────── */

	/** @param int|WC_Order $order */
	public function schedule( $order ) {
		$id = is_object( $order ) ? $order->get_id() : (int) $order;
		if ( $id && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + MINUTE_IN_SECONDS, self::ASK_ACTION, array( $id, 1 ), SELLAIGO_AS_GROUP );
		}
	}

	/**
	 * Ask SellAIGo to text the customer of one order a Confirm / Cancel link.
	 *
	 * @param int $order_id
	 * @param int $try_no
	 */
	public function ask( $order_id, $try_no = 1 ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $this->settings->is_active() || ! self::is_waiting_cod( $order ) || $order->get_meta( self::META_STATE ) ) {
			return;
		}
		$res = $this->api->post(
			'/connect/orders/' . rawurlencode( (string) $order_id ) . '/confirmation',
			array(
				'externalSource'   => 'woocommerce',
				'text'             => SellAIGo_Order_Form_Options::text(
					'link_sms',
					self::shop_name(),
					'#' . $order->get_order_number(),
					SellAIGo_Order_Builder::money( $order->get_total() )
				),
				'language'         => SellAIGo_Order_Form_Options::language(),
				'orderName'        => '#' . $order->get_order_number(),
				'waitHours'        => (int) SellAIGo_Order_Form_Options::get( 'link_hours' ),
				'cancelUnanswered' => (bool) SellAIGo_Order_Form_Options::get( 'link_cancel' ),
				'onlyNewNumbers'   => (bool) SellAIGo_Order_Form_Options::get( 'confirm_new' ),
			)
		);

		if ( ! is_wp_error( $res ) && ! empty( $res['asked'] ) ) {
			$order->update_meta_data( self::META_STATE, 'waiting' );
			$order->add_order_note( __( 'SellAIGo asked the customer by SMS to confirm this order.', 'sellaigo-for-woocommerce' ) );
			$order->save();
			return;
		}
		$reason = is_wp_error( $res ) ? $this->error_reason( $res ) : ( isset( $res['reason'] ) ? (string) $res['reason'] : '' );
		if ( in_array( $reason, array( 'order_missing', 'later' ), true ) && $try_no < self::ASK_TRIES ) {
			as_schedule_single_action( time() + 2 * MINUTE_IN_SECONDS * $try_no, self::ASK_ACTION, array( (int) $order_id, $try_no + 1 ), SELLAIGO_AS_GROUP );
			return;
		}
		$order->update_meta_data( self::META_STATE, 'not_asked' );
		if ( 'known_number' !== $reason ) {
			$order->add_order_note( self::not_asked_note( $reason ) );
		}
		$order->save();
	}

	/** `later` for a fault that may pass, `not_offered` for a clear no. */
	private function error_reason( WP_Error $error ) {
		$data = $error->get_error_data();
		$code = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
		return in_array( $code, array( 400, 403, 404 ), true ) ? 'not_offered' : 'later';
	}

	private static function not_asked_note( $reason ) {
		$why = array(
			'sms_not_set_up' => __( 'no SMS sender is set up in SellAIGo', 'sellaigo-for-woocommerce' ),
			'sms_turned_off' => __( 'this customer does not take SMS', 'sellaigo-for-woocommerce' ),
			'no_mobile'      => __( 'the order has no mobile number', 'sellaigo-for-woocommerce' ),
			'not_waiting'    => __( 'the order is already confirmed in SellAIGo', 'sellaigo-for-woocommerce' ),
			'not_offered'    => __( 'SellAIGo does not offer it to this shop yet', 'sellaigo-for-woocommerce' ),
		);
		return sprintf(
			/* translators: %s: reason, e.g. "the order has no mobile number". */
			__( 'The customer was not asked by SMS to confirm: %s. The order goes on as usual.', 'sellaigo-for-woocommerce' ),
			isset( $why[ $reason ] ) ? $why[ $reason ] : __( 'SellAIGo could not be reached', 'sellaigo-for-woocommerce' )
		);
	}

	/**
	 * Whether the confirmation SMS stands in for the "we have your order" one,
	 * so that a new order brings one message.
	 *
	 * @return bool|null Null while it is not settled yet.
	 */
	public static function replaces_placed_text( WC_Order $order ) {
		$state = $order->get_meta( self::META_STATE );
		if ( '' !== $state ) {
			return 'not_asked' !== $state;
		}
		$may_ask = SellAIGo_Order_Form_Options::CONFIRM_LINK === SellAIGo_Order_Form_Options::get( 'confirm' ) && self::is_waiting_cod( $order );
		return $may_ask ? null : false;
	}

	private static function is_waiting_cod( WC_Order $order ) {
		return 'cod' === $order->get_payment_method() && $order->has_status( array( 'pending', 'on-hold', 'processing' ) );
	}

	/** Read what the asked customers answered and bring it onto their orders. */
	public function poll() {
		if ( ! $this->settings->is_active() ) {
			return;
		}
		$ids = wc_get_orders(
			array(
				'limit'      => self::POLL_BATCH,
				'return'     => 'ids',
				'orderby'    => 'date',
				'order'      => 'DESC',
				'meta_key'   => self::META_STATE, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => 'waiting', // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		if ( ! $ids ) {
			return;
		}
		$res = $this->api->get( '/connect/confirmations?source=woocommerce&ids=' . implode( ',', array_map( 'intval', $ids ) ) );
		if ( is_wp_error( $res ) || empty( $res['confirmations'] ) || ! is_array( $res['confirmations'] ) ) {
			return;
		}
		foreach ( $res['confirmations'] as $answer ) {
			$id    = isset( $answer['externalId'] ) ? (int) $answer['externalId'] : 0;
			$order = in_array( $id, array_map( 'intval', $ids ), true ) ? wc_get_order( $id ) : null;
			if ( $order ) {
				$this->settle( $order, $answer );
			}
		}
	}

	/** @param array $answer One row of SellAIGo's answer. */
	private function settle( WC_Order $order, array $answer ) {
		$status = isset( $answer['status'] ) ? (string) $answer['status'] : '';
		$by     = isset( $answer['answeredBy'] ) ? (string) $answer['answeredBy'] : '';
		$gone   = isset( $answer['order'] ) && 'cancelled' === $answer['order'] && in_array( $by, array( 'link', 'auto_cancel' ), true );
		if ( $gone ) {
			$note = 'link' === $by
				? __( 'The customer cancelled this order from the SMS link.', 'sellaigo-for-woocommerce' )
				: __( 'Nobody answered the SMS link in time, so the order was cancelled.', 'sellaigo-for-woocommerce' );
			$order->update_meta_data( self::META_STATE, 'cancelled' );
			if ( self::is_waiting_cod( $order ) ) {
				$order->update_status( 'cancelled', $note );
			} else {
				$order->add_order_note( $note );
			}
			$order->save();
			return;
		}
		if ( 'confirmed' === $status ) {
			$order->update_meta_data( self::META_STATE, 'confirmed' );
			$order->add_order_note( __( 'The customer confirmed this order from the SMS link.', 'sellaigo-for-woocommerce' ) );
			$order->save();
		} elseif ( in_array( $status, array( 'no_reply', 'failed', 'skipped', 'superseded' ), true ) ) {
			$order->update_meta_data( self::META_STATE, 'no_reply' );
			$order->add_order_note( __( 'The customer did not answer the confirmation SMS.', 'sellaigo-for-woocommerce' ) );
			$order->save();
		}
	}

	private static function shop_name() {
		return wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	}
}
