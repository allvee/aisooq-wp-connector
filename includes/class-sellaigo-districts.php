<?php
/**
 * The district named in a one-box Bangladeshi address.
 *
 * The order form asks for the whole address in one box and nothing else, but
 * WooCommerce picks a delivery charge by district. So the district is read out
 * of what the shopper wrote, in Bangla or English and in the older spellings
 * people still use. When none is named, nothing is guessed.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Districts {

	/** WooCommerce's state code => the ways the name is written. */
	const NAMES = array(
		'BD-01' => array( 'bandarban', 'বান্দরবান' ),
		'BD-02' => array( 'barguna', 'বরগুনা' ),
		'BD-03' => array( 'bogura', 'bogra', 'বগুড়া' ),
		'BD-04' => array( 'brahmanbaria', 'b baria', 'ব্রাহ্মণবাড়িয়া', 'বি বাড়িয়া' ),
		'BD-05' => array( 'bagerhat', 'বাগেরহাট' ),
		'BD-06' => array( 'barishal', 'barisal', 'বরিশাল' ),
		'BD-07' => array( 'bhola', 'ভোলা' ),
		'BD-08' => array( 'cumilla', 'comilla', 'কুমিল্লা' ),
		'BD-09' => array( 'chandpur', 'চাঁদপুর' ),
		'BD-10' => array( 'chattogram', 'chittagong', 'ctg', 'চট্টগ্রাম' ),
		'BD-11' => array( 'coxs bazar', 'cox bazar', 'coxsbazar', 'কক্সবাজার' ),
		'BD-12' => array( 'chuadanga', 'চুয়াডাঙ্গা' ),
		'BD-13' => array( 'dhaka', 'ঢাকা' ),
		'BD-14' => array( 'dinajpur', 'দিনাজপুর' ),
		'BD-15' => array( 'faridpur', 'ফরিদপুর' ),
		'BD-16' => array( 'feni', 'ফেনী' ),
		'BD-17' => array( 'gopalganj', 'gopalgonj', 'গোপালগঞ্জ' ),
		'BD-18' => array( 'gazipur', 'গাজীপুর' ),
		'BD-19' => array( 'gaibandha', 'গাইবান্ধা' ),
		'BD-20' => array( 'habiganj', 'hobiganj', 'হবিগঞ্জ' ),
		'BD-21' => array( 'jamalpur', 'জামালপুর' ),
		'BD-22' => array( 'jashore', 'jessore', 'যশোর' ),
		'BD-23' => array( 'jhenaidah', 'jhenaidaha', 'ঝিনাইদহ' ),
		'BD-24' => array( 'joypurhat', 'জয়পুরহাট' ),
		'BD-25' => array( 'jhalokati', 'jhalokathi', 'ঝালকাঠি' ),
		'BD-26' => array( 'kishoreganj', 'kishoregonj', 'কিশোরগঞ্জ' ),
		'BD-27' => array( 'khulna', 'খুলনা' ),
		'BD-28' => array( 'kurigram', 'কুড়িগ্রাম' ),
		'BD-29' => array( 'khagrachhari', 'khagrachari', 'খাগড়াছড়ি' ),
		'BD-30' => array( 'kushtia', 'কুষ্টিয়া' ),
		'BD-31' => array( 'lakshmipur', 'laxmipur', 'লক্ষ্মীপুর' ),
		'BD-32' => array( 'lalmonirhat', 'লালমনিরহাট' ),
		'BD-33' => array( 'manikganj', 'manikgonj', 'মানিকগঞ্জ' ),
		'BD-34' => array( 'mymensingh', 'ময়মনসিংহ' ),
		'BD-35' => array( 'munshiganj', 'munshigonj', 'মুন্সীগঞ্জ', 'মুন্সিগঞ্জ' ),
		'BD-36' => array( 'madaripur', 'মাদারীপুর' ),
		'BD-37' => array( 'magura', 'মাগুরা' ),
		'BD-38' => array( 'moulvibazar', 'moulovibazar', 'মৌলভীবাজার' ),
		'BD-39' => array( 'meherpur', 'মেহেরপুর' ),
		'BD-40' => array( 'narayanganj', 'narayangonj', 'নারায়ণগঞ্জ' ),
		'BD-41' => array( 'netrakona', 'netrokona', 'নেত্রকোণা', 'নেত্রকোনা' ),
		'BD-42' => array( 'narsingdi', 'narshingdi', 'নরসিংদী' ),
		'BD-43' => array( 'narail', 'নড়াইল' ),
		'BD-44' => array( 'natore', 'নাটোর' ),
		'BD-45' => array( 'chapainawabganj', 'chapai nawabganj', 'nawabganj', 'চাঁপাইনবাবগঞ্জ', 'চাঁপাই নবাবগঞ্জ' ),
		'BD-46' => array( 'nilphamari', 'নীলফামারী' ),
		'BD-47' => array( 'noakhali', 'নোয়াখালী' ),
		'BD-48' => array( 'naogaon', 'নওগাঁ' ),
		'BD-49' => array( 'pabna', 'পাবনা' ),
		'BD-50' => array( 'pirojpur', 'পিরোজপুর' ),
		'BD-51' => array( 'patuakhali', 'পটুয়াখালী' ),
		'BD-52' => array( 'panchagarh', 'পঞ্চগড়' ),
		'BD-53' => array( 'rajbari', 'রাজবাড়ী', 'রাজবাড়ি' ),
		'BD-54' => array( 'rajshahi', 'রাজশাহী' ),
		'BD-55' => array( 'rangpur', 'রংপুর' ),
		'BD-56' => array( 'rangamati', 'রাঙ্গামাটি', 'রাঙামাটি' ),
		'BD-57' => array( 'sherpur', 'শেরপুর' ),
		'BD-58' => array( 'satkhira', 'সাতক্ষীরা' ),
		'BD-59' => array( 'sirajganj', 'sirajgonj', 'সিরাজগঞ্জ' ),
		'BD-60' => array( 'sylhet', 'সিলেট' ),
		'BD-61' => array( 'sunamganj', 'sunamgonj', 'সুনামগঞ্জ' ),
		'BD-62' => array( 'shariatpur', 'শরীয়তপুর' ),
		'BD-63' => array( 'tangail', 'টাঙ্গাইল', 'টাঙ্গাইল' ),
		'BD-64' => array( 'thakurgaon', 'ঠাকুরগাঁও' ),
	);

	/**
	 * The district an address ends in, as WooCommerce's state code.
	 *
	 * An address runs from the house to the district, so the LAST one named is
	 * the answer: "Dhaka Road, Jashore" is Jashore.
	 *
	 * @param string $address What the shopper wrote.
	 * @return string e.g. `BD-13`, or '' when no district is named.
	 */
	public static function from_address( $address ) {
		$text = ' ' . self::plain( $address ) . ' ';
		$best = -1;
		$code = '';
		foreach ( self::NAMES as $state => $names ) {
			foreach ( $names as $name ) {
				$name = self::plain( $name );
				// "যশোরের", "ঢাকায়": a Bangla name may carry an ending; a Latin one may not.
				$needle = preg_match( '/^[a-z ]+$/', $name ) ? ' ' . $name . ' ' : ' ' . $name;
				$at     = strrpos( $text, $needle );
				if ( false !== $at && $at > $best ) {
					$best = $at;
					$code = $state;
				}
			}
		}
		return $code;
	}

	/** Lower case, punctuation as spaces, and one spelling for the dotted letters. */
	private static function plain( $text ) {
		$text = strtr(
			strtolower( (string) $text ),
			array(
				// ড়, ঢ় and য় are typed either as one character or as two.
				"\u{09A1}\u{09BC}" => "\u{09DC}",
				"\u{09A2}\u{09BC}" => "\u{09DD}",
				"\u{09AF}\u{09BC}" => "\u{09DF}",
				"'"                => '',
				"\u{2019}"         => '',
			)
		);
		$text = preg_replace( '/[^\p{L}\p{M}]+/u', ' ', $text );
		return trim( (string) $text );
	}
}
