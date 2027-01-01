<?php
/**
 * SMS to the shop's customers, sent by SellAIGo: from the SMS account the shop
 * has there, or from the balance it keeps there. Nothing about either is typed
 * into WordPress, and no price is written here: SellAIGo says what an SMS costs.
 *
 * SellAIGo writes this site's words only to the number on an order it holds,
 * never to one this site names. A code for an order that does not exist yet is
 * in SellAIGo's own words, or goes out through an SMS plugin the shop already
 * has, which offers itself with `sellaigo_send_sms`.
 *
 * Every answer that is not a clear yes counts as "no SMS", and the order it
 * belonged to simply goes on.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Sms {

	/** What SellAIGo said of the shop's SMS, for a few minutes. */
	const ACCOUNT_CACHE = 'sellaigo_sms_account';

	const PLACED_ACTION = 'sellaigo_text_placed';
	/** The order may still be on its way to SellAIGo when its text is due. */
	const TRIES         = 5;
	/** SellAIGo's own ceiling for one text. */
	const MAX_LENGTH    = 268;

	/** @var SellAIGo_Settings */
	private $settings;
	/** @var SellAIGo_Api_Client */
	private $api;

	public function __construct( SellAIGo_Settings $settings, SellAIGo_Api_Client $api ) {
		$this->settings = $settings;
		$this->api      = $api;
	}

	public function register() {
		add_action( self::PLACED_ACTION, array( $this, 'text_placed' ), 10, 2 );
		if ( SellAIGo_Parcel_Options::get( 'sms_placed' ) ) {
			add_action( 'woocommerce_checkout_order_processed', array( $this, 'schedule_placed' ), 60, 1 );
			add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'schedule_placed' ), 60, 1 );
		}
	}

	/** Whether an SMS can go out through SellAIGo. */
	public function ready() {
		$account = $this->account();
		return ! empty( $account['configured'] );
	}

	/**
	 * How the shop's SMS are paid for and what is left of them. The first time a
	 * shop asks, SellAIGo opens its balance with the free SMS.
	 *
	 * @return array `configured`, `balance` and `rechargeUrl`; empty while SellAIGo does not answer.
	 */
	public function account() {
		if ( ! $this->settings->is_active() ) {
			return array();
		}
		$known = get_transient( self::ACCOUNT_CACHE );
		if ( ! is_array( $known ) ) {
			$res   = $this->api->get( self::account_path(), 6 );
			$known = is_array( $res ) ? $res : array();
			set_transient( self::ACCOUNT_CACHE, $known, 10 * MINUTE_IN_SECONDS );
		}
		return $known;
	}

	/** The same as it is now, with the last movements. @return array|WP_Error */
	public function account_now() {
		$res = $this->api->get( self::account_path() . '&history=true' );
		if ( is_array( $res ) ) {
			set_transient( self::ACCOUNT_CACHE, array_diff_key( $res, array( 'history' => 1 ) ), 10 * MINUTE_IN_SECONDS );
		}
		return $res;
	}

	private static function account_path() {
		return '/connect/sms?source=woocommerce&shop=' . rawurlencode( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/** Why no SMS goes out, for the merchant; '' when one can. */
	public function why_not() {
		$account = $this->account();
		if ( ! empty( $account['configured'] ) ) {
			return '';
		}
		return isset( $account['balance']['state'] ) && 'balance' === $account['balance']['state']
			? __( 'No SMS left, so none are sent. Recharge on the SMS screen. Orders go on as usual meanwhile.', 'sellaigo-for-woocommerce' )
			: __( 'No SMS is going out: set up an SMS sender in SellAIGo, under Plugins, SMS. Orders go on as usual meanwhile.', 'sellaigo-for-woocommerce' );
	}

	/** SMS a text is charged as: 160 plain letters each, 70 once one is Bangla or an emoji, a little less in a long text. */
	public static function parts( $text ) {
		$text = (string) $text;
		if ( '' === $text ) {
			return 0;
		}
		// Plain letters as the phone network has them; those of the second list take two places.
		$plain = 1 === preg_match( '/^[@£$¥èéùìòÇ\\nØø\\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&\'()*+,\-.\/0-9:;<=>?¡A-ZÄÖÑÜ§¿a-zäöñüà^{}\\\\\[~\]|€]*$/u', $text );
		if ( $plain ) {
			$length = mb_strlen( $text ) + preg_match_all( '/[\^{}\\\\\[~\]|€]/u', $text );
			return $length <= 160 ? 1 : (int) ceil( $length / 153 );
		}
		$length = strlen( mb_convert_encoding( $text, 'UTF-16LE', 'UTF-8' ) ) / 2;
		return $length <= 70 ? 1 : (int) ceil( $length / 67 );
	}

	/** "About 2 SMS, ৳2": what a text the merchant writes comes to. */
	public function cost( $text ) {
		$parts   = self::parts( $text );
		$account = $this->account();
		if ( ! isset( $account['balance']['state'], $account['balance']['pricePaisa'] ) || 'balance' !== $account['balance']['state'] ) {
			/* translators: %d: number of SMS. */
			return sprintf( __( 'About %d SMS.', 'sellaigo-for-woocommerce' ), $parts );
		}
		/* translators: 1: number of SMS, 2: price, such as ৳2. */
		return sprintf( __( 'About %1$d SMS, %2$s.', 'sellaigo-for-woocommerce' ), $parts, self::taka( $parts * (int) $account['balance']['pricePaisa'] ) );
	}

	public static function taka( $paisa ) {
		$paisa = (int) $paisa;
		return ( $paisa < 0 ? '-' : '' ) . '৳' . number_format_i18n( abs( $paisa ) / 100, 0 === $paisa % 100 ? 0 : 2 );
	}

	/** The placed text with an example order in it. */
	public static function example( $text ) {
		return strtr(
			$text,
			array(
				'{shop}'  => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'{order}' => '#1023',
				'{name}'  => 'Rahim Uddin',
				'{total}' => SellAIGo_Order_Builder::money( 1250 ),
			)
		);
	}

	/** Whether a number that has no order yet can be sent a code. */
	public function can_send_codes() {
		return self::can_text_strangers() || $this->ready();
	}

	/** Ask again, after the merchant changed something. */
	public static function forget() {
		delete_transient( self::ACCOUNT_CACHE );
	}

	/** Whether an SMS plugin on this site offers to text a number that has no order yet. */
	public static function can_text_strangers() {
		return (bool) has_filter( 'sellaigo_send_sms' );
	}

	/**
	 * Text a number that has no order yet.
	 *
	 * @param string $phone
	 * @param string $text
	 * @return bool Whether it was handed over.
	 */
	public static function text_stranger( $phone, $text ) {
		/**
		 * Send a one-time code with an SMS sender this site already has.
		 *
		 * @param bool   $sent  Return true once the text was handed over.
		 * @param string $phone
		 * @param string $text
		 */
		return true === apply_filters( 'sellaigo_send_sms', false, $phone, $text );
	}

	/** @param int|WC_Order $order */
	public function schedule_placed( $order ) {
		$id = is_object( $order ) ? $order->get_id() : (int) $order;
		if ( $id && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + MINUTE_IN_SECONDS, self::PLACED_ACTION, array( $id, 1 ), SELLAIGO_AS_GROUP );
		}
	}

	/** "We have your order": SellAIGo sends it once, however often it is asked. */
	public function text_placed( $order_id, $try_no = 1 ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $this->settings->is_active() || $order->has_status( array( 'cancelled', 'failed', 'refunded', 'trash' ) ) ) {
			return;
		}
		$replaced = SellAIGo_Order_Confirm::replaces_placed_text( $order );
		if ( null === $replaced && $try_no < self::TRIES ) {
			$this->text_later( $order_id, $try_no );
			return;
		}
		if ( $replaced ) {
			return;
		}
		$text = mb_substr( self::fill( (string) SellAIGo_Parcel_Options::get( 'sms_placed_text' ), $order ), 0, self::MAX_LENGTH );
		$res  = $this->api->post(
			'/connect/orders/' . rawurlencode( (string) $order_id ) . '/sms',
			array(
				'externalSource' => 'woocommerce',
				'stage'          => 'placed',
				'text'           => $text,
			)
		);
		if ( is_wp_error( $res ) && $try_no < self::TRIES ) {
			$this->text_later( $order_id, $try_no );
		}
	}

	private function text_later( $order_id, $try_no ) {
		as_schedule_single_action( time() + 2 * MINUTE_IN_SECONDS * $try_no, self::PLACED_ACTION, array( (int) $order_id, $try_no + 1 ), SELLAIGO_AS_GROUP );
	}

	/** Put the order's own words into `{shop}`, `{order}`, `{name}` and `{total}`. */
	private static function fill( $text, WC_Order $order ) {
		return strtr(
			'' !== $text ? $text : SellAIGo_Parcel_Options::default_text(),
			array(
				'{shop}'  => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'{order}' => '#' . $order->get_order_number(),
				'{name}'  => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
				'{total}' => SellAIGo_Order_Builder::money( $order->get_total() ),
			)
		);
	}
}
