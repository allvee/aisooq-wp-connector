<?php
/**
 * Prices an order-form order and makes it, through WooCommerce.
 *
 * The browser says WHICH product, how many and where to. What it costs, what is
 * in stock, what delivery costs and which offer applies are all worked out here
 * from the shop's own records, once for the figures shown and again when the
 * order is placed. The shopper's ordinary cart is never touched.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Order_Builder {

	/** `created_via` of an order made here, shown by WooCommerce as its origin. */
	const CREATED_VIA = 'sellaigo_form';

	/**
	 * @param array $input product_id, variation_id, qty, upsell, rate, address.
	 * @return array|WP_Error Lines and money, ready to show or to become an order.
	 */
	public function price( array $input ) {
		$product = $this->chosen_product( $input );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		$qty   = max( 1, (int) $input['qty'] );
		$error = $this->quantity_error( $product, $qty );
		if ( $error ) {
			return $error;
		}

		$tier  = SellAIGo_Offers::tier_for( $product, $qty );
		$lines = array( $this->line( $product, $qty, $tier ) );
		$extra = empty( $input['upsell'] ) ? null : SellAIGo_Offers::upsell( $product );
		if ( $extra ) {
			$lines[] = $this->line( $extra['product'], 1, array( 'type' => 'percent', 'value' => $extra['percent'] ) );
		}

		$shown    = array_sum( wp_list_pluck( $lines, 'shown' ) );
		$discount = array_sum( wp_list_pluck( $lines, 'saved' ) );
		$minimum  = (float) SellAIGo_Order_Form_Options::get( 'min_total' );
		if ( $minimum > 0 && $shown - $discount < $minimum ) {
			return new WP_Error( 'quantity', SellAIGo_Order_Form_Options::text( 'min_total', self::money( $minimum ) ) );
		}

		$state    = $this->state( isset( $input['address'] ) ? $input['address'] : '' );
		$delivery = $this->delivery( $lines, $state, $shown - $discount, isset( $input['rate'] ) ? $input['rate'] : '', $tier && $tier['free_delivery'] );

		return array(
			'product'  => $product,
			'lines'    => $lines,
			'subtotal' => $shown,
			'discount' => $discount,
			'state'    => $state,
			'delivery' => $delivery,
			'total'    => $shown - $discount + ( $delivery['rate'] ? $delivery['rate']['shown'] : 0 ),
		);
	}

	/** An amount as plain text, in the shop's currency and format. */
	public static function money( $amount ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' );
	}

	/** @return WC_Product|WP_Error */
	private function chosen_product( array $input ) {
		$product = wc_get_product( (int) $input['product_id'] );
		if ( $product && $product->is_type( 'variable' ) ) {
			$variation = empty( $input['variation_id'] ) ? null : wc_get_product( (int) $input['variation_id'] );
			if ( ! $variation || ! $variation->is_type( 'variation' ) || $variation->get_parent_id() !== $product->get_id() ) {
				return new WP_Error( 'variation', SellAIGo_Order_Form_Options::text( 'need_option' ) );
			}
			$product = $variation;
		}
		if ( ! $product || ! SellAIGo_Offers::can_be_ordered( $product ) ) {
			return new WP_Error( 'product', SellAIGo_Order_Form_Options::text( 'unavailable' ) );
		}
		return $product;
	}

	/** @return WP_Error|null */
	private function quantity_error( WC_Product $product, $qty ) {
		if ( ! $product->has_enough_stock( $qty ) ) {
			return new WP_Error( 'quantity', SellAIGo_Order_Form_Options::text( 'stock', max( 0, (int) $product->get_stock_quantity() ) ) );
		}
		$max = SellAIGo_Offers::max_qty( $product );
		if ( $max && $qty > $max ) {
			return new WP_Error( 'quantity', SellAIGo_Order_Form_Options::text( 'max_qty', $max ) );
		}
		return null;
	}

	/** One line: `shown` and `saved` as the shopper reads them, `net` and `net_total` as WooCommerce stores them. */
	private function line( WC_Product $product, $qty, $tier ) {
		$shown = (float) wc_get_price_including_tax( $product, array( 'qty' => $qty ) );
		$net   = (float) wc_get_price_excluding_tax( $product, array( 'qty' => $qty ) );
		$share = SellAIGo_Offers::share( $tier, $shown );
		return array(
			'product'   => $product,
			'qty'       => $qty,
			'shown'     => $shown,
			'saved'     => round( $shown * $share, wc_get_price_decimals() ),
			'net'       => $net,
			'net_total' => round( $net * ( 1 - $share ), wc_get_rounding_precision() ),
		);
	}

	private function country() {
		return WC()->countries->get_base_country();
	}

	/** The WooCommerce state the address names, where that can be told. */
	private function state( $address ) {
		return 'BD' === $this->country() ? SellAIGo_Districts::from_address( $address ) : '';
	}

	/**
	 * What delivery can cost and which charge applies.
	 *
	 * Nothing extra is asked as long as the shop's zones can answer from the
	 * address. The shopper chooses only when the merchant wants them to, or when
	 * the address names no district and no zone covers the whole country.
	 *
	 * @return array{rates:array,rate:array|null,choose:bool}
	 */
	private function delivery( array $lines, $state, $spent, $chosen, $free ) {
		$none   = array( 'rates' => array(), 'rate' => null, 'choose' => false );
		$parcel = array_filter(
			$lines,
			function ( $line ) {
				return $line['product']->needs_shipping();
			}
		);
		if ( ! $parcel || ! wc_shipping_enabled() ) {
			return $none;
		}

		$package = $this->package( $parcel, $state );
		$rates   = $this->zone_rates( WC_Shipping_Zones::get_zone_matching_package( $package ), $package, $spent );
		$choose  = 'choose' === SellAIGo_Order_Form_Options::get( 'delivery' ) && count( $rates ) > 1;
		if ( ! $rates ) {
			$rates  = $this->every_zone_rate( $package, $spent );
			$choose = count( $rates ) > 1;
		}
		if ( ! $rates ) {
			return $none;
		}
		if ( $free ) {
			$choose = false;
			$rates  = array_map(
				function ( $rate ) {
					return array_merge( $rate, array( 'cost' => 0.0, 'taxes' => array(), 'shown' => 0.0 ) );
				},
				$rates
			);
		}

		if ( $choose ) {
			return array(
				'rates'  => $rates,
				'rate'   => isset( $rates[ $chosen ] ) ? $rates[ $chosen ] : null,
				'choose' => true,
			);
		}
		// A free rate wins where the shop offers one; otherwise the first, as WooCommerce does.
		$rate = reset( $rates );
		foreach ( $rates as $one ) {
			if ( $one['shown'] <= 0 ) {
				$rate = $one;
				break;
			}
		}
		return array( 'rates' => $rates, 'rate' => $rate, 'choose' => false );
	}

	/** The parcel, in the shape WooCommerce's shipping methods read. */
	private function package( array $lines, $state ) {
		$contents = array();
		foreach ( $lines as $i => $line ) {
			$product                       = $line['product'];
			$contents[ 'sellaigo_' . $i ] = array(
				'key'               => 'sellaigo_' . $i,
				'product_id'        => $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id(),
				'variation_id'      => $product->is_type( 'variation' ) ? $product->get_id() : 0,
				'variation'         => array(),
				'quantity'          => $line['qty'],
				'data'              => $product,
				'line_subtotal'     => $line['net'],
				'line_subtotal_tax' => 0,
				'line_total'        => $line['net_total'],
				'line_tax'          => 0,
			);
		}
		$cost = array_sum( wp_list_pluck( $lines, 'net_total' ) );
		return array(
			'contents'        => $contents,
			'contents_cost'   => $cost,
			'cart_subtotal'   => $cost,
			'applied_coupons' => array(),
			'user'            => array( 'ID' => get_current_user_id() ),
			'destination'     => array(
				'country'   => $this->country(),
				'state'     => $state,
				'postcode'  => '',
				'city'      => '',
				'address'   => '',
				'address_1' => '',
				'address_2' => '',
			),
		);
	}

	/**
	 * The charges of one zone for this parcel.
	 *
	 * @param WC_Shipping_Zone $zone
	 * @param array            $package
	 * @param float            $spent What the shopper pays for the goods.
	 * @return array<string,array{id:string,method:string,instance:int,label:string,cost:float,taxes:array,shown:float}>
	 */
	private function zone_rates( $zone, array $package, $spent ) {
		// "Free over ৳X" asks the shopper's ordinary cart how much is in it, and
		// this order is not in that cart.
		$free = function ( $available, $asked, $method ) use ( $spent ) {
			unset( $available, $asked );
			if ( in_array( $method->requires, array( 'min_amount', 'either' ), true ) ) {
				return $spent >= (float) $method->min_amount;
			}
			return '' === (string) $method->requires;
		};
		add_filter( 'woocommerce_shipping_free_shipping_is_available', $free, 99, 3 );
		$found = array();
		foreach ( $zone->get_shipping_methods( true ) as $method ) {
			// The address was asked so that the parcel can be brought there.
			if ( in_array( $method->id, array( 'local_pickup', 'pickup_location' ), true ) ) {
				continue;
			}
			$found += $method->get_rates_for_package( $package );
		}
		remove_filter( 'woocommerce_shipping_free_shipping_is_available', $free, 99 );

		// WooCommerce's own hook: shops hide or re-price delivery charges with it.
		$found = apply_filters( 'woocommerce_package_rates', $found, $package ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$rates = array();
		foreach ( is_array( $found ) ? $found : array() as $rate ) {
			if ( ! $rate instanceof WC_Shipping_Rate ) {
				continue;
			}
			$rates[ $rate->get_id() ] = array(
				'id'       => $rate->get_id(),
				'method'   => $rate->get_method_id(),
				'instance' => (int) $rate->get_instance_id(),
				'label'    => $rate->get_label(),
				'cost'     => (float) $rate->get_cost(),
				'taxes'    => $rate->get_taxes(),
				'shown'    => (float) $rate->get_cost() + (float) $rate->get_shipping_tax(),
			);
		}
		return $rates;
	}

	/** Every charge the shop has for its own country, when no single zone fits. */
	private function every_zone_rate( array $package, $spent ) {
		$rates   = array();
		$country = $this->country();
		foreach ( WC_Shipping_Zones::get_zones() as $row ) {
			$zone = new WC_Shipping_Zone( $row['id'] );
			$here = false;
			foreach ( $zone->get_zone_locations() as $place ) {
				$here = $here || $place->code === $country || 0 === strpos( (string) $place->code, $country . ':' );
			}
			if ( ! $here ) {
				continue;
			}
			foreach ( $this->zone_rates( $zone, $package, $spent ) as $id => $rate ) {
				$rate['label'] = $zone->get_zone_name() . ': ' . $rate['label'];
				$rates[ $id ]  = $rate;
			}
		}
		return $rates;
	}

	/**
	 * Make the WooCommerce order.
	 *
	 * @param array $input  Checked details: name, phone, address, note.
	 * @param array $priced From price(), worked out in this same request.
	 * @return WC_Order|WP_Error
	 */
	public function create( array $input, array $priced ) {
		$order = new WC_Order();
		try {
			$this->fill( $order, $input, $priced );
			// WooCommerce's own hold, the one its checkout takes: two people
			// pressing for the last piece cannot both have it.
			wc_reserve_stock_for_order( $order );
		} catch ( \Exception $e ) {
			if ( $order->get_id() ) {
				$order->delete( true );
			}
			return new WP_Error( 'quantity', wp_strip_all_tags( $e->getMessage() ) );
		}

		// What WooCommerce announces when its checkout has an order. The fraud
		// hold, the visit record and the unfinished cart all listen for it, and
		// so do other plugins.
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), $this->posted( $input ), $order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		$order = wc_get_order( $order->get_id() );
		// The status WooCommerce's cash-on-delivery method gives, through its own
		// filter, so a shop that changed it gets the same here. Stock and emails
		// follow from the status.
		$status = apply_filters( 'woocommerce_cod_process_payment_order_status', 'processing', $order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$order->update_status( $status, __( 'Ordered with the SellAIGo order form. Payment to be made upon delivery.', 'sellaigo-for-woocommerce' ) );
		return wc_get_order( $order->get_id() );
	}

	private function fill( WC_Order $order, array $input, array $priced ) {
		$states = WC()->countries->get_states( $this->country() );
		$place  = array(
			'first_name' => $input['name'], // One box, kept whole: a Bangladeshi name does not split.
			'last_name'  => '',
			'address_1'  => $input['address'],
			'city'       => isset( $states[ $priced['state'] ] ) ? trim( $states[ $priced['state'] ] ) : '',
			'state'      => $priced['state'],
			'country'    => $this->country(),
			'phone'      => $input['phone'],
		);
		$user   = wp_get_current_user();
		$order->set_created_via( self::CREATED_VIA );
		$order->set_currency( get_woocommerce_currency() );
		$order->set_prices_include_tax( 'yes' === get_option( 'woocommerce_prices_include_tax' ) );
		$order->set_customer_id( $user->ID );
		$order->set_customer_ip_address( WC_Geolocation::get_ip_address() );
		$order->set_customer_user_agent( wc_get_user_agent() );
		$order->set_customer_note( $input['note'] );
		$order->set_address( $place + array( 'email' => $user->ID ? $user->user_email : '' ), 'billing' );
		$order->set_address( $place, 'shipping' );
		$gateways = WC()->payment_gateways()->payment_gateways();
		$order->set_payment_method( 'cod' );
		$order->set_payment_method_title( isset( $gateways['cod'] ) ? $gateways['cod']->get_title() : __( 'Cash on delivery', 'sellaigo-for-woocommerce' ) );

		foreach ( $priced['lines'] as $line ) {
			$item = new WC_Order_Item_Product();
			$item->set_product( $line['product'] );
			$item->set_quantity( $line['qty'] );
			$item->set_subtotal( $line['net'] );
			$item->set_total( $line['net_total'] );
			$item->set_backorder_meta();
			$order->add_item( $item );
		}
		$rate = $priced['delivery']['rate'];
		if ( $rate ) {
			$item = new WC_Order_Item_Shipping();
			$item->set_props(
				array(
					'method_title' => $rate['label'],
					'method_id'    => $rate['method'],
					'instance_id'  => $rate['instance'],
					'total'        => wc_format_decimal( $rate['cost'] ),
					'taxes'        => array( 'total' => $rate['taxes'] ),
				)
			);
			$order->add_item( $item );
		}

		$taxed = wc_tax_enabled();
		if ( $taxed ) {
			$order->save(); // WooCommerce works tax out from saved lines.
		}
		$order->calculate_totals( $taxed );
	}

	/** The details as WooCommerce's checkout names them. */
	public function posted( array $input ) {
		return array(
			'billing_first_name' => $input['name'],
			'billing_last_name'  => '',
			'billing_phone'      => $input['phone'],
			'billing_email'      => is_user_logged_in() ? wp_get_current_user()->user_email : '',
			'billing_address_1'  => $input['address'],
			'shipping_address_1' => $input['address'],
			'order_comments'     => $input['note'],
			'payment_method'     => 'cod',
		);
	}
}
