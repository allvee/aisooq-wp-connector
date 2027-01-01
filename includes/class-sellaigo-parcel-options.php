<?php
/**
 * What the merchant chose for parcels, printing and texts about them. In an
 * option of its own, for the reason given in SellAIGo_Order_Form_Options.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Parcel_Options {

	const OPTION = 'sellaigo_parcels';

	/** @return array<string,mixed> */
	public static function defaults() {
		return array(
			'enabled'         => 0,
			'complete'        => 0,
			'show_tracking'   => 0,
			'label_paper'     => 'a4-4',
			'invoice_paper'   => 'a4',
			'sms_placed'      => 0,
			'sms_placed_text' => '',
		);
	}

	public static function get( $key ) {
		$saved = get_option( self::OPTION, array() );
		$all   = array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/** @return array<string,string> Paper SellAIGo prints on => words. */
	public static function papers() {
		return array(
			'a4'       => __( 'A4, one on a sheet', 'sellaigo-for-woocommerce' ),
			'a4-2'     => __( 'A4, two on a sheet', 'sellaigo-for-woocommerce' ),
			'a4-4'     => __( 'A4, four on a sheet', 'sellaigo-for-woocommerce' ),
			'a4-6'     => __( 'A4, six on a sheet', 'sellaigo-for-woocommerce' ),
			'a5'       => __( 'A5', 'sellaigo-for-woocommerce' ),
			'a6'       => __( 'A6', 'sellaigo-for-woocommerce' ),
			'4x6in'    => __( 'Label printer, 4 × 6 inch', 'sellaigo-for-woocommerce' ),
			'75x100mm' => __( 'Label printer, 75 × 100 mm', 'sellaigo-for-woocommerce' ),
		);
	}

	public static function default_text() {
		return 'bn' === SellAIGo_Order_Form_Options::language()
			? '{shop}: আপনার অর্ডার {order} পেয়েছি, মোট {total}। ধন্যবাদ।'
			: __( '{shop}: we have your order {order}, {total} in all. Thank you.', 'sellaigo-for-woocommerce' );
	}

	/** @param array $raw Unslashed form values. */
	public static function sanitize( array $raw ) {
		$on    = function ( $key ) use ( $raw ) {
			return empty( $raw[ $key ] ) ? 0 : 1;
		};
		$paper = function ( $key ) use ( $raw ) {
			$value = isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? sanitize_text_field( $raw[ $key ] ) : '';
			return isset( self::papers()[ $value ] ) ? $value : self::defaults()[ $key ];
		};
		$text  = isset( $raw['sms_placed_text'] ) && is_scalar( $raw['sms_placed_text'] ) ? sanitize_text_field( $raw['sms_placed_text'] ) : '';
		return array(
			'enabled'         => $on( 'enabled' ),
			'complete'        => $on( 'complete' ),
			'show_tracking'   => $on( 'show_tracking' ),
			'label_paper'     => $paper( 'label_paper' ),
			'invoice_paper'   => $paper( 'invoice_paper' ),
			'sms_placed'      => $on( 'sms_placed' ),
			'sms_placed_text' => mb_substr( $text, 0, SellAIGo_Sms::MAX_LENGTH ),
		);
	}
}
