<?php
/**
 * Orders in the merchant's own Google Sheet.
 *
 * No Google sign-in and no Google key are kept here. The merchant pastes a
 * small script into their sheet; it runs in their own Google account and takes
 * one row at a time. All this site holds is the script's address and a key it
 * made up itself, which only that script knows.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Sheet {

	const OPTION = 'sellaigo_sheet';
	const ACTION = 'sellaigo_sheet_row';
	const TRIES  = 4;

	/** The one kind of address a row is ever sent to: a script the merchant published at Google. */
	const SCRIPT_HOST = 'script.google.com';
	const SCRIPT_PATH = '#^/macros/s/[A-Za-z0-9_-]{10,200}/exec$#';

	/** @var SellAIGo_Logger */
	private $logger;

	public function __construct( SellAIGo_Logger $logger ) {
		$this->logger = $logger;
	}

	/** @return array{enabled:int,url:string,key:string} */
	public static function options() {
		$saved = get_option( self::OPTION, array() );
		return array_merge(
			array(
				'enabled' => 0,
				'url'     => '',
				'key'     => '',
			),
			is_array( $saved ) ? $saved : array()
		);
	}

	/** Our key for the script, made the first time it is needed. */
	public static function key() {
		$options = self::options();
		if ( '' === $options['key'] ) {
			$options['key'] = wp_generate_password( 40, false );
			update_option( self::OPTION, $options, false );
		}
		return $options['key'];
	}

	public static function is_script_url( $url ) {
		$parts = wp_parse_url( (string) $url );
		// Nothing else may be in it: no user, port, query or fragment.
		return is_array( $parts ) && array( 'scheme', 'host', 'path' ) === array_keys( $parts )
			&& 'https' === $parts['scheme'] && self::SCRIPT_HOST === $parts['host'] && 1 === preg_match( self::SCRIPT_PATH, $parts['path'] );
	}

	public function register() {
		add_action( self::ACTION, array( $this, 'send_order' ), 10, 2 );
		if ( self::options()['enabled'] ) {
			add_action( 'woocommerce_new_order', array( $this, 'schedule' ), 40, 1 );
			add_action( 'woocommerce_order_status_changed', array( $this, 'schedule' ), 40, 1 );
		}
	}

	/** One row per order however often it changes: the script finds the row by order number. */
	public function schedule( $order_id ) {
		$args = array( (int) $order_id, 1 );
		if ( function_exists( 'as_schedule_single_action' ) && ! as_has_scheduled_action( self::ACTION, $args, SELLAIGO_AS_GROUP ) ) {
			as_schedule_single_action( time() + MINUTE_IN_SECONDS, self::ACTION, $args, SELLAIGO_AS_GROUP );
		}
	}

	public function send_order( $order_id, $try_no = 1 ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || $order->has_status( 'checkout-draft' ) || ! self::options()['enabled'] ) {
			return;
		}
		$res = $this->post(
			array(
				'head' => array_values( self::columns() ),
				'row'  => self::row( $order ),
			)
		);
		if ( is_wp_error( $res ) ) {
			$this->logger->error( 'Google Sheet row for order ' . $order_id . ' failed: ' . $res->get_error_message() );
			if ( $try_no < self::TRIES ) {
				as_schedule_single_action( time() + 5 * MINUTE_IN_SECONDS * $try_no, self::ACTION, array( (int) $order_id, $try_no + 1 ), SELLAIGO_AS_GROUP );
			}
		}
	}

	/** @return true|WP_Error Whether the script answers and knows our key. */
	public function test() {
		return $this->post( array( 'test' => true ) );
	}

	/** @return array<string,string> */
	public static function columns() {
		return array(
			'number'   => __( 'Order', 'sellaigo-for-woocommerce' ),
			'date'     => __( 'Date', 'sellaigo-for-woocommerce' ),
			'status'   => __( 'Status', 'sellaigo-for-woocommerce' ),
			'name'     => __( 'Name', 'sellaigo-for-woocommerce' ),
			'phone'    => __( 'Phone', 'sellaigo-for-woocommerce' ),
			'address'  => __( 'Address', 'sellaigo-for-woocommerce' ),
			'items'    => __( 'Products', 'sellaigo-for-woocommerce' ),
			'delivery' => __( 'Delivery', 'sellaigo-for-woocommerce' ),
			'total'    => __( 'Total', 'sellaigo-for-woocommerce' ),
			'payment'  => __( 'Payment', 'sellaigo-for-woocommerce' ),
			'note'     => __( 'Note', 'sellaigo-for-woocommerce' ),
			'parcel'   => __( 'Parcel', 'sellaigo-for-woocommerce' ),
		);
	}

	/** @return string[] One order, in the order of columns(). */
	public static function row( WC_Order $order ) {
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = $item->get_name() . ' × ' . $item->get_quantity();
		}
		$created = $order->get_date_created();
		$place   = '' !== $order->get_shipping_address_1() ? 'shipping' : 'billing';
		$address = array();
		foreach ( array( 'address_1', 'address_2', 'city', 'postcode' ) as $part ) {
			$address[] = (string) $order->{"get_{$place}_{$part}"}();
		}
		$parcel = SellAIGo_Parcels::parcel( $order );
		return array_map(
			array( __CLASS__, 'plain' ),
			array(
				'#' . $order->get_order_number(),
				$created ? $created->date( 'Y-m-d H:i' ) : '',
				wc_get_order_status_name( $order->get_status() ),
				trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
				$order->get_billing_phone(),
				implode( ', ', array_unique( array_filter( $address ) ) ),
				implode( '; ', $items ),
				(string) $order->get_shipping_total(),
				(string) $order->get_total(),
				$order->get_payment_method_title(),
				$order->get_customer_note(),
				$parcel ? trim( SellAIGo_Parcels::courier_name( $parcel ) . ' ' . SellAIGo_Parcels::tracking_code( $parcel ) . ' ' . SellAIGo_Parcels::status_text( $parcel ) ) : '',
			)
		);
	}

	/** Text a sheet cannot take for a formula: shoppers write these cells. */
	private static function plain( $value ) {
		return ltrim( wp_strip_all_tags( (string) $value ), "=+-@ \t\r\n" );
	}

	/** @return true|WP_Error */
	private function post( array $body ) {
		$options = self::options();
		if ( ! self::is_script_url( $options['url'] ) ) {
			return new WP_Error( 'sellaigo_sheet_url', __( 'The address is not one of a published Google script.', 'sellaigo-for-woocommerce' ) );
		}
		$res = wp_safe_remote_post(
			$options['url'],
			array(
				'timeout'     => 20,
				// Google runs the script, then sends its answer from another address.
				'redirection' => 0,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => wp_json_encode( array( 'key' => self::key() ) + $body ),
			)
		);
		if ( ! is_wp_error( $res ) && 302 === (int) wp_remote_retrieve_response_code( $res ) ) {
			// Nothing of the order is in this second call. A script that is not open
			// to this site leads to a sign-in page, which is no answer of ours.
			$next = (string) wp_remote_retrieve_header( $res, 'location' );
			$res = wp_safe_remote_get( $next, array( 'timeout' => 20 ) );
		}
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$answer = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( is_array( $answer ) && ! empty( $answer['ok'] ) ) {
			return true;
		}
		return new WP_Error( 'sellaigo_sheet_answer', __( 'The script did not accept it. Paste the newest script into the sheet and publish it again with access for "Anyone".', 'sellaigo-for-woocommerce' ) );
	}

	/** The script the merchant pastes into their own sheet. */
	public static function script() {
		return strtr(
			<<<'SCRIPT'
// SellAIGo for WooCommerce: writes each order into the first tab of this sheet.
const KEY = '{{key}}';

function doPost(e) {
  const data = JSON.parse(e.postData.contents);
  if (data.key !== KEY) return answer(false);
  if (data.test) return answer(true);
  const lock = LockService.getScriptLock();
  lock.waitLock(20000);
  try {
    const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheets()[0];
    if (sheet.getLastRow() === 0) sheet.appendRow(data.head);
    const numbers = sheet.getRange(1, 1, sheet.getLastRow(), 1).getDisplayValues().map(function (r) { return r[0]; });
    const found = numbers.indexOf(data.row[0]);
    const line = found > 0 ? found + 1 : sheet.getLastRow() + 1;
    // As text, so that a phone number keeps its first 0.
    sheet.getRange(line, 1, 1, data.row.length).setNumberFormat('@').setValues([data.row]);
  } finally {
    lock.releaseLock();
  }
  return answer(true);
}

function answer(ok) {
  return ContentService.createTextOutput(JSON.stringify({ ok: ok })).setMimeType(ContentService.MimeType.JSON);
}
SCRIPT
			,
			array( '{{key}}' => self::key() )
		);
	}
}
