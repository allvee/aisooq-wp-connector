<?php
/**
 * SMS to the shop's customers, sent by SellAIGo from the sender the shop set up
 * there. No SMS account is typed into WordPress.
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

	/** Whether the shop has an SMS sender in SellAIGo, for a few minutes. */
	const READY_CACHE = 'sellaigo_sms_ready';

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

	/** Whether the shop has an SMS sender in SellAIGo. */
	public function ready() {
		if ( ! $this->settings->is_active() ) {
			return false;
		}
		$known = get_transient( self::READY_CACHE );
		if ( false === $known ) {
			$res   = $this->api->get( '/connect/sms', 6 );
			$known = ! is_wp_error( $res ) && ! empty( $res['configured'] ) ? 'yes' : 'no';
			set_transient( self::READY_CACHE, $known, 10 * MINUTE_IN_SECONDS );
		}
		return 'yes' === $known;
	}

	/** Whether a number that has no order yet can be sent a code. */
	public function can_send_codes() {
		return self::can_text_strangers() || $this->ready();
	}

	/** Ask again, after the merchant changed something. */
	public static function forget() {
		delete_transient( self::READY_CACHE );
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
