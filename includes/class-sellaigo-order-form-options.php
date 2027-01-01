<?php
/**
 * What the merchant chose for the order form, and the words it shows.
 *
 * Kept in an option of its own. The main settings form posts every one of its
 * fields on each save, so a key added there but drawn on another screen would be
 * wiped by the next save of that form.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Order_Form_Options {

	const OPTION = 'sellaigo_order_form';

	/** Rows of the quantity-offer table, on the screen and on a product. */
	const MAX_TIERS = 4;

	const CONFIRM_OFF  = 'off';
	const CONFIRM_CODE = 'code';
	const CONFIRM_LINK = 'link';

	/** How long a confirmation link may work: SellAIGo's own limits. */
	const LINK_HOURS_MIN = 2;
	const LINK_HOURS_MAX = 168;

	/** @return array<string,mixed> Every setting, off or empty. */
	public static function defaults() {
		return array(
			'enabled'        => 0,
			'placement'      => 'inline',
			'language'       => 'auto',
			'title'          => '',
			'button'         => '',
			'accent'         => '#1d2327',
			'hide_cart'      => 0,
			'sticky'         => 0,
			'delivery'       => 'auto',
			'tiers'          => array(),
			'upsell_id'      => 0,
			'upsell_percent' => 0,
			'max_qty'        => 0,
			'min_total'      => 0,
			'confirm'        => self::CONFIRM_OFF,
			'confirm_new'    => 0,
			'link_hours'     => 24,
			'link_cancel'    => 0,
		);
	}

	/** @return array<string,mixed> */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * @param array $raw Unslashed form values.
	 * @return array<string,mixed> Safe to store.
	 */
	public static function sanitize( array $raw ) {
		$one_of = function ( $key, array $allowed ) use ( $raw ) {
			$value = isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? sanitize_key( $raw[ $key ] ) : '';
			return in_array( $value, $allowed, true ) ? $value : $allowed[0];
		};
		$text   = function ( $key ) use ( $raw ) {
			return isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? mb_substr( sanitize_text_field( $raw[ $key ] ), 0, 80 ) : '';
		};
		$number = function ( $key, $min, $max ) use ( $raw ) {
			$value = isset( $raw[ $key ] ) && is_numeric( $raw[ $key ] ) ? $raw[ $key ] + 0 : 0;
			return max( $min, min( $max, $value ) );
		};
		$accent = isset( $raw['accent'] ) && is_scalar( $raw['accent'] ) ? sanitize_hex_color( $raw['accent'] ) : '';

		return array(
			'enabled'        => empty( $raw['enabled'] ) ? 0 : 1,
			'placement'      => $one_of( 'placement', array( 'inline', 'popup' ) ),
			'language'       => $one_of( 'language', array( 'auto', 'bn', 'en' ) ),
			'title'          => $text( 'title' ),
			'button'         => $text( 'button' ),
			'accent'         => $accent ? $accent : self::defaults()['accent'],
			'hide_cart'      => empty( $raw['hide_cart'] ) ? 0 : 1,
			'sticky'         => empty( $raw['sticky'] ) ? 0 : 1,
			'delivery'       => $one_of( 'delivery', array( 'auto', 'choose' ) ),
			'tiers'          => self::clean_tiers( isset( $raw['tiers'] ) ? $raw['tiers'] : array() ),
			'upsell_id'      => absint( $number( 'upsell_id', 0, PHP_INT_MAX ) ),
			'upsell_percent' => (float) $number( 'upsell_percent', 0, 100 ),
			'max_qty'        => (int) $number( 'max_qty', 0, 9999 ),
			'min_total'      => (float) $number( 'min_total', 0, 99999999 ),
			'confirm'        => $one_of( 'confirm', array( self::CONFIRM_OFF, self::CONFIRM_CODE, self::CONFIRM_LINK ) ),
			'confirm_new'    => empty( $raw['confirm_new'] ) ? 0 : 1,
			'link_hours'     => (int) $number( 'link_hours', self::LINK_HOURS_MIN, self::LINK_HOURS_MAX ),
			'link_cancel'    => empty( $raw['link_cancel'] ) ? 0 : 1,
		);
	}

	/**
	 * Quantity offers, smallest quantity first, one per quantity. A row that
	 * gives nothing is dropped.
	 *
	 * @param mixed $raw Rows of qty, type, value, free_delivery.
	 * @return array<int,array{qty:int,type:string,value:float,free_delivery:int}>
	 */
	public static function clean_tiers( $raw ) {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$qty   = isset( $row['qty'] ) ? absint( $row['qty'] ) : 0;
			$type  = isset( $row['type'] ) && 'fixed' === $row['type'] ? 'fixed' : 'percent';
			$value = isset( $row['value'] ) && is_numeric( $row['value'] ) ? max( 0, (float) $row['value'] ) : 0.0;
			$value = 'percent' === $type ? min( 100, $value ) : $value;
			$free  = empty( $row['free_delivery'] ) ? 0 : 1;
			if ( $qty < 2 || ( $value <= 0 && ! $free ) ) {
				continue;
			}
			$out[ $qty ] = array(
				'qty'           => $qty,
				'type'          => $type,
				'value'         => (float) $value,
				'free_delivery' => $free,
			);
		}
		ksort( $out );
		return array_slice( array_values( $out ), 0, self::MAX_TIERS );
	}

	/** @return string `bn` or `en`: what the shopper reads. */
	public static function language() {
		$chosen = (string) self::get( 'language' );
		if ( 'auto' !== $chosen ) {
			return $chosen;
		}
		return 0 === strpos( determine_locale(), 'bn' ) ? 'bn' : 'en';
	}

	/**
	 * One sentence of the form, in the language the merchant chose for it, which
	 * need not be the language of the site.
	 *
	 * @param string $key     A key of english().
	 * @param mixed  ...$args Values for the placeholders.
	 */
	public static function text( $key, ...$args ) {
		$words = 'bn' === self::language() ? self::bangla() + self::english() : self::english();
		$text  = isset( $words[ $key ] ) ? $words[ $key ] : '';
		return $args ? vsprintf( $text, $args ) : $text;
	}

	/** @return array<string,string> */
	private static function english() {
		return array(
			'title'         => __( 'Order now, pay when you receive it', 'sellaigo-for-woocommerce' ),
			'button'        => __( 'Order now', 'sellaigo-for-woocommerce' ),
			'name'          => __( 'Your name', 'sellaigo-for-woocommerce' ),
			'phone'         => __( 'Mobile number', 'sellaigo-for-woocommerce' ),
			'address'       => __( 'Full address', 'sellaigo-for-woocommerce' ),
			'address_hint'  => __( 'House, road, area and district', 'sellaigo-for-woocommerce' ),
			'note'          => __( 'Order note (optional)', 'sellaigo-for-woocommerce' ),
			'option'        => __( 'Choose an option', 'sellaigo-for-woocommerce' ),
			'quantity'      => __( 'Quantity', 'sellaigo-for-woocommerce' ),
			'less'          => __( 'One less', 'sellaigo-for-woocommerce' ),
			'more'          => __( 'One more', 'sellaigo-for-woocommerce' ),
			'delivery'      => __( 'Delivery', 'sellaigo-for-woocommerce' ),
			'free'          => __( 'Free', 'sellaigo-for-woocommerce' ),
			'discount'      => __( 'Discount', 'sellaigo-for-woocommerce' ),
			'total'         => __( 'Total', 'sellaigo-for-woocommerce' ),
			'cod'           => __( 'Pay in cash when your parcel arrives.', 'sellaigo-for-woocommerce' ),
			'sending'       => __( 'Placing your order…', 'sellaigo-for-woocommerce' ),
			'close'         => __( 'Close', 'sellaigo-for-woocommerce' ),
			/* translators: 1: quantity, 2: saving, e.g. "10%" or "৳100". */
			'tier_save'     => __( 'Take %1$d, save %2$s', 'sellaigo-for-woocommerce' ),
			/* translators: %d: quantity. */
			'tier_free'     => __( 'Take %d, free delivery', 'sellaigo-for-woocommerce' ),
			/* translators: 1: quantity, 2: saving, e.g. "10%" or "৳100". */
			'tier_both'     => __( 'Take %1$d, save %2$s and get free delivery', 'sellaigo-for-woocommerce' ),
			/* translators: 1: product name, 2: price. */
			'upsell'        => __( 'Add %1$s for %2$s', 'sellaigo-for-woocommerce' ),
			'need_name'     => __( 'Please write your name.', 'sellaigo-for-woocommerce' ),
			'need_phone'    => __( 'Please write a correct mobile number.', 'sellaigo-for-woocommerce' ),
			'need_address'  => __( 'Please write your full address.', 'sellaigo-for-woocommerce' ),
			'need_option'   => __( 'Please choose an option.', 'sellaigo-for-woocommerce' ),
			'need_delivery' => __( 'Please choose your delivery area.', 'sellaigo-for-woocommerce' ),
			'unavailable'   => __( 'This product cannot be ordered right now.', 'sellaigo-for-woocommerce' ),
			/* translators: %d: pieces left. */
			'stock'         => __( 'Only %d left in stock.', 'sellaigo-for-woocommerce' ),
			/* translators: %d: most pieces allowed. */
			'max_qty'       => __( 'You can order at most %d in one order.', 'sellaigo-for-woocommerce' ),
			/* translators: %s: amount of money. */
			'min_total'     => __( 'The smallest order is %s.', 'sellaigo-for-woocommerce' ),
			'too_many'      => __( 'Too many tries. Please wait a few minutes and try again.', 'sellaigo-for-woocommerce' ),
			'expired'       => __( 'The page was open for a long time. Please reload it and try again.', 'sellaigo-for-woocommerce' ),
			'failed'        => __( 'Your order could not be placed. Please try again.', 'sellaigo-for-woocommerce' ),
			/* translators: %s: phone number, partly hidden. */
			'code_sent'     => __( 'We sent a code to %s. Write it here to place the order.', 'sellaigo-for-woocommerce' ),
			'code'          => __( 'Code', 'sellaigo-for-woocommerce' ),
			'code_button'   => __( 'Confirm order', 'sellaigo-for-woocommerce' ),
			'code_wrong'    => __( 'The code is not correct.', 'sellaigo-for-woocommerce' ),
			/* translators: 1: shop name, 2: code. */
			'code_sms'      => __( '%1$s: your order code is %2$s. It works for 10 minutes.', 'sellaigo-for-woocommerce' ),
			/* translators: 1: shop name, 2: order number, 3: amount. */
			'link_sms'      => __( '%1$s: please confirm your order %2$s, %3$s cash on delivery.', 'sellaigo-for-woocommerce' ),
		);
	}

	/** @return array<string,string> */
	private static function bangla() {
		return array(
			'title'         => 'এখনই অর্ডার করুন, পণ্য হাতে পেয়ে টাকা দিন',
			'button'        => 'অর্ডার করুন',
			'name'          => 'আপনার নাম',
			'phone'         => 'মোবাইল নম্বর',
			'address'       => 'সম্পূর্ণ ঠিকানা',
			'address_hint'  => 'বাসা, রাস্তা, এলাকা ও জেলা',
			'note'          => 'অর্ডার নোট (না দিলেও চলবে)',
			'option'        => 'একটি বেছে নিন',
			'quantity'      => 'পরিমাণ',
			'less'          => 'একটি কমান',
			'more'          => 'একটি বাড়ান',
			'delivery'      => 'ডেলিভারি চার্জ',
			'free'          => 'ফ্রি',
			'discount'      => 'ছাড়',
			'total'         => 'সর্বমোট',
			'cod'           => 'পার্সেল হাতে পেয়ে টাকা দেবেন।',
			'sending'       => 'অর্ডার হচ্ছে…',
			'close'         => 'বন্ধ করুন',
			'tier_save'     => '%1$dটি নিলে %2$s ছাড়',
			'tier_free'     => '%dটি নিলে ডেলিভারি ফ্রি',
			'tier_both'     => '%1$dটি নিলে %2$s ছাড়, ডেলিভারি ফ্রি',
			'upsell'        => 'সাথে %1$s নিন, দাম %2$s',
			'need_name'     => 'আপনার নাম লিখুন।',
			'need_phone'    => 'সঠিক মোবাইল নম্বর লিখুন।',
			'need_address'  => 'সম্পূর্ণ ঠিকানা লিখুন।',
			'need_option'   => 'একটি বেছে নিন।',
			'need_delivery' => 'ডেলিভারির এলাকা বেছে নিন।',
			'unavailable'   => 'পণ্যটি এখন অর্ডার করা যাচ্ছে না।',
			'stock'         => 'স্টকে আছে আর মাত্র %dটি।',
			'max_qty'       => 'এক অর্ডারে সর্বোচ্চ %dটি নেওয়া যাবে।',
			'min_total'     => 'সর্বনিম্ন অর্ডার %s।',
			'too_many'      => 'অনেকবার চেষ্টা হয়েছে। কয়েক মিনিট পর আবার চেষ্টা করুন।',
			'expired'       => 'পেজটি অনেকক্ষণ খোলা ছিল। রিলোড করে আবার চেষ্টা করুন।',
			'failed'        => 'অর্ডারটি করা যায়নি। আবার চেষ্টা করুন।',
			'code_sent'     => '%s নম্বরে একটি কোড পাঠানো হয়েছে। কোডটি লিখে অর্ডার নিশ্চিত করুন।',
			'code'          => 'কোড',
			'code_button'   => 'অর্ডার নিশ্চিত করুন',
			'code_wrong'    => 'কোডটি সঠিক নয়।',
			'code_sms'      => '%1$s: আপনার অর্ডারের কোড %2$s। ১০ মিনিট কাজ করবে।',
			'link_sms'      => '%1$s: আপনার অর্ডার %2$s, মোট %3$s ক্যাশ অন ডেলিভারি। অর্ডারটি নিশ্চিত করুন।',
		);
	}
}
