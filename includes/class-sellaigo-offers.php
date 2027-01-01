<?php
/**
 * Quantity offers, the one-tick add-on and the limits of an order.
 *
 * Only rules live here. Every price comes from WooCommerce at the moment it is
 * asked, so nothing a browser sends can change what a shopper pays.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Offers {

	/** A product's own choices: array( offers, tiers, upsell, upsell_id, upsell_percent, max_qty ). */
	const META = '_sellaigo_form_offer';

	/** What a product does with the shop-wide offers. */
	const FOLLOW = 'follow';
	const OWN    = 'own';
	const NONE   = 'none';

	/** @return array<string,mixed> */
	public static function product_choices( $product_id ) {
		$saved = get_post_meta( (int) $product_id, self::META, true );
		return array_merge(
			array(
				'offers'         => self::FOLLOW,
				'tiers'          => array(),
				'upsell'         => self::FOLLOW,
				'upsell_id'      => 0,
				'upsell_percent' => 0,
				'max_qty'        => 0,
			),
			is_array( $saved ) ? $saved : array()
		);
	}

	/** The product whose page this is: a variation answers with its parent. */
	private static function base_id( WC_Product $product ) {
		return $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
	}

	/** @return array<int,array> Quantity offers of a product, smallest first. */
	public static function tiers( WC_Product $product ) {
		$own = self::product_choices( self::base_id( $product ) );
		if ( self::NONE === $own['offers'] ) {
			return array();
		}
		return self::OWN === $own['offers'] ? $own['tiers'] : SellAIGo_Order_Form_Options::get( 'tiers' );
	}

	/** The offer a quantity has reached: the largest one it covers. */
	public static function tier_for( WC_Product $product, $qty ) {
		$reached = null;
		foreach ( self::tiers( $product ) as $tier ) {
			if ( $qty >= $tier['qty'] ) {
				$reached = $tier;
			}
		}
		return $reached;
	}

	/**
	 * The share of a line an offer takes off, 0 to 1.
	 *
	 * @param array|null $tier  From tier_for().
	 * @param float      $price What the line costs without it, as the shopper sees it.
	 */
	public static function share( $tier, $price ) {
		if ( ! $tier || $price <= 0 ) {
			return 0.0;
		}
		$share = 'fixed' === $tier['type'] ? $tier['value'] / $price : $tier['value'] / 100;
		return max( 0.0, min( 1.0, (float) $share ) );
	}

	/**
	 * The add-on offered beside a product.
	 *
	 * @return array{product:WC_Product,percent:float}|null Null when none is
	 *         chosen, it cannot be bought now, or it is the product itself.
	 */
	public static function upsell( WC_Product $product ) {
		$base = self::base_id( $product );
		$own  = self::product_choices( $base );
		if ( self::NONE === $own['upsell'] ) {
			return null;
		}
		$is_own  = self::OWN === $own['upsell'];
		$id      = $is_own ? (int) $own['upsell_id'] : (int) SellAIGo_Order_Form_Options::get( 'upsell_id' );
		$percent = $is_own ? (float) $own['upsell_percent'] : (float) SellAIGo_Order_Form_Options::get( 'upsell_percent' );
		$extra   = $id ? wc_get_product( $id ) : null;
		if ( ! $extra || self::base_id( $extra ) === $base || ! self::can_be_ordered( $extra ) || ! $extra->has_enough_stock( 1 ) ) {
			return null;
		}
		return array(
			'product' => $extra,
			'percent' => max( 0.0, min( 100.0, $percent ) ),
		);
	}

	/** One exact thing that is for sale now: a simple product, or a variation with nothing left to choose. */
	public static function can_be_ordered( WC_Product $product ) {
		if ( $product->is_type( 'variation' ) ) {
			if ( in_array( '', $product->get_variation_attributes(), true ) ) {
				return false;
			}
			$page = get_post( $product->get_parent_id() );
		} elseif ( $product->is_type( 'simple' ) ) {
			$page = get_post( $product->get_id() );
		} else {
			return false;
		}
		return $page && 'publish' === $page->post_status && '' === $page->post_password
			&& 'publish' === $product->get_status() && $product->is_purchasable() && $product->is_in_stock();
	}

	/**
	 * Most pieces of a product in one order.
	 *
	 * @return int 0 for no limit.
	 */
	public static function max_qty( WC_Product $product ) {
		$own    = (int) self::product_choices( self::base_id( $product ) )['max_qty'];
		$chosen = $own ? $own : (int) SellAIGo_Order_Form_Options::get( 'max_qty' );
		$sold   = (int) $product->get_max_purchase_quantity(); // -1 when WooCommerce sets none.
		$limits = array_filter(
			array( $chosen, $sold ),
			function ( $limit ) {
				return $limit > 0;
			}
		);
		return $limits ? min( $limits ) : 0;
	}

	public function register() {
		add_action( 'woocommerce_check_cart_items', array( $this, 'check_cart' ) );
	}

	/** The limit holds in the ordinary cart too, or it would only move the large order there. */
	public function check_cart() {
		if ( ! SellAIGo_Order_Form_Options::get( 'enabled' ) || ! WC()->cart ) {
			return;
		}
		$count = array();
		foreach ( WC()->cart->get_cart() as $line ) {
			if ( empty( $line['data'] ) || ! $line['data'] instanceof WC_Product ) {
				continue;
			}
			$base           = self::base_id( $line['data'] );
			$count[ $base ] = ( isset( $count[ $base ] ) ? $count[ $base ] : 0 ) + (int) $line['quantity'];
		}
		foreach ( $count as $base => $qty ) {
			$own = (int) self::product_choices( $base )['max_qty'];
			$max = $own ? $own : (int) SellAIGo_Order_Form_Options::get( 'max_qty' );
			if ( $max && $qty > $max ) {
				wc_add_notice( esc_html( get_the_title( $base ) . ': ' . SellAIGo_Order_Form_Options::text( 'max_qty', $max ) ), 'error' );
			}
		}
	}
}
