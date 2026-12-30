<?php
/**
 * Incomplete/abandoned cart capture + sweep.
 *
 * WooCommerce doesn't persist abandoned carts, so we snapshot the live cart
 * into our own table keyed by the WC session id, then a WP-Cron sweep pushes
 * carts idle beyond the threshold to POST /connect/abandoned (free-text lines,
 * OAuth-guarded). Converted carts are dropped on checkout.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Abandoned_Sync {

	const SWEEP_BATCH = 25;

	/** Rows the 30-day garbage collector removes per run. */
	const GC_BATCH = 500;

	/** @var SellAIGo_Settings */
	private $settings;
	/** @var SellAIGo_Api_Client */
	private $api;
	/** @var SellAIGo_Logger */
	private $logger;

	public function __construct( SellAIGo_Settings $settings, SellAIGo_Api_Client $api, SellAIGo_Logger $logger ) {
		$this->settings = $settings;
		$this->api      = $api;
		$this->logger   = $logger;
	}

	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'sellaigo_abandoned_carts';
	}

	/**
	 * Snapshot the shopper's first-touch campaign/social attribution from the
	 * front-end tracker cookie (sellaigo_first, written by assets/js/sellaigo-attr.js), so a
	 * captured cart records which channel/campaign it came from — the same
	 * signal the order push carries. Returns the abandoned-table columns; the
	 * flat UTM go in their own columns, the click ids (fbclid/gclid/ttclid) ride
	 * in attribution_json. Empty array-safe: unknown fields stay null.
	 *
	 * @return array<string,string|null>
	 */
	private function attribution_snapshot() {
		$t = array();
		// Falls back to the pre-rename cookie names, so a visitor who landed
		// before the update keeps their first-touch attribution.
		foreach ( array( 'sellaigo_first', 'aisooq_first' ) as $cookie ) {
			if ( empty( $_COOKIE[ $cookie ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				continue;
			}
			$decoded = json_decode( wp_unslash( $_COOKIE[ $cookie ] ), true ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput
			if ( is_array( $decoded ) ) {
				$t = $decoded;
				break;
			}
		}
		$get = function ( $key, $max = 128 ) use ( $t ) {
			return isset( $t[ $key ] ) && '' !== $t[ $key ]
				? substr( sanitize_text_field( (string) $t[ $key ] ), 0, $max )
				: null;
		};
		$clicks = array_filter( array(
			'fbclid' => $get( 'fbclid', 512 ),
			'gclid'  => $get( 'gclid', 512 ),
			'ttclid' => $get( 'ttclid', 512 ),
		) );
		return array(
			'utm_source'       => $get( 'utm_source' ),
			'utm_medium'       => $get( 'utm_medium' ),
			'utm_campaign'     => $get( 'utm_campaign' ),
			'utm_term'         => $get( 'utm_term' ),
			'utm_content'      => $get( 'utm_content' ),
			'referrer'         => $get( 'referrer', 1024 ),
			'landing_path'     => $get( 'landing_path', 1024 ),
			'traffic_source'   => $get( 'traffic_source', 32 ),
			'attribution_json' => $clicks ? wp_json_encode( $clicks ) : null,
		);
	}

	public function register() {
		add_action( 'woocommerce_add_to_cart', array( $this, 'capture' ), 20 );
		add_action( 'woocommerce_after_cart_item_quantity_update', array( $this, 'capture' ), 20 );
		add_action( 'woocommerce_cart_item_removed', array( $this, 'capture' ), 20 );
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'capture_checkout' ), 20 );
		// Drop the row once the cart converts.
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'mark_converted' ), 20 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'mark_converted_order' ), 20 );
		// Sweep worker + instant per-cart push.
		add_action( SELLAIGO_ABANDONED_CRON, array( $this, 'sweep' ) );
		add_action( SELLAIGO_ABANDONED_PUSH_ACTION, array( $this, 'handle_push' ), 10, 1 );
	}

	/**
	 * Capture from the checkout AJAX review. This fires as the shopper fills the
	 * checkout form (before placing the order), so it carries the name + full
	 * billing/shipping address the customer already typed. Persist every field
	 * we recognise onto the WC customer so {@see capture()} snapshots them into
	 * the abandoned row — otherwise a cart abandoned at the address step reaches
	 * the platform with a phone but no name/address.
	 */
	public function capture_checkout( $post_data ) {
		if ( is_string( $post_data ) ) {
			parse_str( $post_data, $fields );
			if ( function_exists( 'WC' ) && WC()->customer ) {
				$cust = WC()->customer;
				// field name => customer setter. Both billing_* and shipping_*
				// (the latter used when "ship to a different address" is on).
				$map = array(
					'billing_email'       => 'set_billing_email',
					'billing_phone'       => 'set_billing_phone',
					'billing_first_name'  => 'set_billing_first_name',
					'billing_last_name'   => 'set_billing_last_name',
					'billing_company'     => 'set_billing_company',
					'billing_address_1'   => 'set_billing_address_1',
					'billing_address_2'   => 'set_billing_address_2',
					'billing_city'        => 'set_billing_city',
					'billing_state'       => 'set_billing_state',
					'billing_postcode'    => 'set_billing_postcode',
					'billing_country'     => 'set_billing_country',
					'shipping_first_name' => 'set_shipping_first_name',
					'shipping_last_name'  => 'set_shipping_last_name',
					'shipping_company'    => 'set_shipping_company',
					'shipping_address_1'  => 'set_shipping_address_1',
					'shipping_address_2'  => 'set_shipping_address_2',
					'shipping_city'       => 'set_shipping_city',
					'shipping_state'      => 'set_shipping_state',
					'shipping_postcode'   => 'set_shipping_postcode',
					'shipping_country'    => 'set_shipping_country',
				);
				foreach ( $map as $field => $setter ) {
					if ( empty( $fields[ $field ] ) || ! is_callable( array( $cust, $setter ) ) ) {
						continue;
					}
					$value = ( 'billing_email' === $field )
						? sanitize_email( $fields[ $field ] )
						: sanitize_text_field( $fields[ $field ] );
					$cust->$setter( $value );
				}
			}
		}
		$this->capture();
	}

	/** Snapshot the current cart into the capture table. */
	public function capture() {
		try {
		if ( ! $this->settings->get( 'enable_abandoned' ) ) {
			return;
		}
		if ( ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->session ) {
			return;
		}
		$session_key = WC()->session->get_customer_id();
		if ( empty( $session_key ) ) {
			return;
		}
		if ( WC()->cart->is_empty() ) {
			$this->delete_row( $session_key );
			return;
		}

		$lines = array();
		foreach ( WC()->cart->get_cart() as $ci ) {
			$product = isset( $ci['data'] ) ? $ci['data'] : null;
			$qty     = isset( $ci['quantity'] ) ? (int) $ci['quantity'] : 1;
			$subtotal = isset( $ci['line_subtotal'] ) ? (float) $ci['line_subtotal'] : 0.0;
			$unit    = $qty > 0 ? round( $subtotal / $qty, 2 ) : $subtotal;
			$lines[] = array(
				// product_id lets the admin worklist filter carts by product and
				// lets Convert re-add the exact product to the WooCommerce order.
				'product_id' => $product ? $product->get_id() : null,
				'title'      => $this->clamp( $product ? $product->get_name() : __( 'Item', 'sellaigo-for-woocommerce' ), 255 ),
				'sku'        => ( $product && $product->get_sku() ) ? $this->clamp( $product->get_sku(), 64 ) : null,
				'qty'        => max( 1, $qty ),
				'price'      => max( 0, (float) $unit ),
			);
		}

		// Normalize contact to the platform's standard up front — a malformed
		// email / phone would be dropped at push and could leave a cart wrongly
		// "reachable". Clean here so the contact gate + worklist are accurate too.
		$email   = $this->clean_email( $this->current_email() );
		$phone   = $this->clean_msisdn( ( WC()->customer ) ? WC()->customer->get_billing_phone() : '' );

		// An abandoned cart is only an actionable "incomplete order" once we have
		// a way to reach the shopper. `woocommerce_add_to_cart` fires long before
		// the checkout contact step, so capturing then would store blank-customer
		// rows that clutter the worklist and can never be recovered. Skip until an
		// email or phone exists; once the shopper types one at checkout, capture()
		// runs again (with contact) and the cart is stored then. A row that lost
		// its cart entirely is still cleaned up above.
		if ( '' === trim( (string) $email ) && '' === trim( (string) $phone ) ) {
			return;
		}

		$name    = $this->current_name();
		$address = $this->current_address();
		$has_addr = ! empty( $address['address1'] );
		$now     = current_time( 'mysql', true ); // GMT

		global $wpdb;
		$table = self::table_name();
		$exists = $wpdb->get_var( $wpdb->prepare( "SELECT session_key FROM {$table} WHERE session_key = %s", $session_key ) ); // phpcs:ignore WordPress.DB
		$data = array(
			'customer_name' => $name ? $name : null,
			'email'         => $email,
			'phone'         => $phone,
			'address_json'  => $address ? wp_json_encode( $address ) : null,
			'cart_json'     => wp_json_encode( $lines ),
			'subtotal'      => (float) WC()->cart->get_subtotal(),
			'currency'      => get_woocommerce_currency(),
			// Furthest step reached: a captured shipping address means the shopper
			// got past contact. Fall back to 'contact' for a phone/email-only row.
			'furthest_step' => $has_addr ? 'address' : 'contact',
			'converted'     => 0,
			// A changed cart must be re-pushed: clear the synced flag so the
			// next sweep picks it up again (the sweep filters on synced=0).
			'synced'        => 0,
			'updated_at'    => $now,
		);
		if ( $exists ) {
			// A shopper who already bought once and is now filling a NEW cart
			// must be recoverable again. The row is reused per session, so its
			// `converted` status persisted and every later cart from the same
			// customer was silently never captured. Real cart activity reopens
			// a converted row — but NOT one an operator dispositioned as
			// cancelled or fake, which stays as they left it.
			if ( 'converted' === $this->row_status( $session_key ) ) {
				$data['status']      = 'active';
				$data['wc_order_id'] = null;
			}
			$wpdb->update( $table, $data, array( 'session_key' => $session_key ) ); // phpcs:ignore WordPress.DB
		} else {
			// First-touch attribution: snapshot the campaign/social source once, on
			// the row's creation, so a recovered cart keeps who/where it came from.
			$data = array_merge( $data, $this->attribution_snapshot() );
			$data['session_key'] = $session_key;
			$data['created_at']  = $now;
			$wpdb->insert( $table, $data ); // phpcs:ignore WordPress.DB
		}

		// Push instantly (async) when we can reach the shopper — don't wait for
		// the sweep. Carts with no contact yet fall through to the sweep.
		if ( ! empty( $email ) || ! empty( $phone ) ) {
			$this->schedule_instant_push( $session_key );
		}
		} catch ( \Throwable $e ) {
			// Abandoned capture must never disrupt the cart/checkout experience.
			$this->logger->error( 'Abandoned capture error (ignored): ' . $e->getMessage() );
		}
	}

	/**
	 * The row key for a block-checkout beacon post, derived from the caller's
	 * own WooCommerce session.
	 *
	 * The `blk_` prefix is retained deliberately: it marks the row as having
	 * come from the PUBLIC beacon, which convert_to_wc_order() relies on to
	 * decide whether the captured prices can be trusted.
	 *
	 * @return string Empty when there is no session to bind to.
	 */
	private static function beacon_key() {
		if ( ! function_exists( 'WC' ) ) {
			return '';
		}
		// A REST request outside the Store API namespace may not have had the
		// session handler started yet.
		if ( ! WC()->session && method_exists( WC(), 'initialize_session' ) ) {
			WC()->initialize_session();
		}
		if ( ! WC()->session ) {
			return '';
		}
		$customer_id = (string) WC()->session->get_customer_id();
		if ( '' === $customer_id ) {
			return '';
		}
		return 'blk_' . substr( preg_replace( '/[^A-Za-z0-9_\-]/', '', $customer_id ), 0, 60 );
	}

	/**
	 * Capture from the block (Store API) checkout beacon. WooCommerce Blocks has
	 * no server hook that fires while the shopper fills the form — only at order
	 * placement — so the storefront JS posts the contact + address + cart it read
	 * from the checkout data store here. Mirrors {@see capture()}'s DB write,
	 * keyed by the browser-stable beacon key, and honours the same contact gate.
	 *
	 * @param array $data Decoded beacon payload.
	 * @return bool True when a row was written.
	 */
	public function capture_beacon( array $data ) {
		if ( ! $this->settings->get( 'enable_abandoned' ) ) {
			return false;
		}
		// The row key is derived SERVER-SIDE, never taken from the request.
		//
		// It used to be `$data['key']`, a value the browser made up and sent —
		// so an anonymous caller could write to, or overwrite, any row by
		// naming its key, and every browser with localStorage disabled shared
		// the single literal 'k-nostorage' and therefore one row. Binding to
		// the WooCommerce session means a beacon can only ever touch the cart
		// belonging to the session that sent it.
		$session_key = self::beacon_key();
		if ( '' === $session_key ) {
			return false;
		}

		$email = isset( $data['email'] ) ? $this->clean_email( $data['email'] ) : '';
		$phone = isset( $data['phone'] ) ? $this->clean_msisdn( $data['phone'] ) : '';
		// An incomplete order needs a way to reach the shopper (same gate as capture()).
		if ( '' === $email && '' === $phone ) {
			return false;
		}

		$lines = array();
		foreach ( (array) ( isset( $data['lines'] ) ? $data['lines'] : array() ) as $l ) {
			if ( ! is_array( $l ) ) {
				continue;
			}
			$lines[] = array(
				'product_id' => isset( $l['product_id'] ) ? (int) $l['product_id'] : null,
				'title'      => isset( $l['title'] ) ? $this->clamp( sanitize_text_field( (string) $l['title'] ), 255 ) : __( 'Item', 'sellaigo-for-woocommerce' ),
				'sku'        => ! empty( $l['sku'] ) ? $this->clamp( sanitize_text_field( (string) $l['sku'] ), 64 ) : null,
				'qty'        => max( 1, isset( $l['qty'] ) ? (int) $l['qty'] : 1 ),
				'price'      => isset( $l['price'] ) ? max( 0, (float) $l['price'] ) : 0.0,
			);
		}
		if ( empty( $lines ) ) {
			return false;
		}

		$name = trim(
			( isset( $data['first_name'] ) ? sanitize_text_field( (string) $data['first_name'] ) : '' ) . ' ' .
			( isset( $data['last_name'] ) ? sanitize_text_field( (string) $data['last_name'] ) : '' )
		);
		$field = function ( $k ) use ( $data ) {
			return isset( $data[ $k ] ) ? sanitize_text_field( (string) $data[ $k ] ) : '';
		};
		$address = array_filter(
			array(
				'name'     => $name,
				'phone'    => $phone,
				'email'    => $email,
				'address1' => $field( 'address_1' ),
				'address2' => $field( 'address_2' ),
				'city'     => $field( 'city' ),
				'province' => $field( 'state' ),
				'zip'      => $field( 'postcode' ),
				'country'  => $field( 'country' ),
			),
			function ( $v ) { return '' !== $v && null !== $v; }
		);

		$has_addr = ! empty( $address['address1'] );
		$subtotal = isset( $data['subtotal'] ) ? max( 0, (float) $data['subtotal'] ) : 0.0;
		$currency = isset( $data['currency'] ) ? substr( sanitize_text_field( (string) $data['currency'] ), 0, 8 ) : get_woocommerce_currency();
		$now      = current_time( 'mysql', true );

		global $wpdb;
		$table  = self::table_name();
		$exists = $wpdb->get_var( $wpdb->prepare( "SELECT session_key FROM {$table} WHERE session_key = %s", $session_key ) ); // phpcs:ignore WordPress.DB
		// No `status` key: insert defaults to 'active', updates preserve any
		// operator disposition — exactly like capture().
		$shared = array(
			'customer_name' => $name ? $name : null,
			'email'         => $email ? $email : null,
			'phone'         => $phone ? $phone : null,
			'address_json'  => $address ? wp_json_encode( $address ) : null,
			'cart_json'     => wp_json_encode( $lines ),
			'subtotal'      => $subtotal,
			'currency'      => $currency ? $currency : 'BDT',
			'furthest_step' => $has_addr ? 'address' : 'contact',
			'synced'        => 0,
			'updated_at'    => $now,
		);
		if ( $exists ) {
			$wpdb->update( $table, $shared, array( 'session_key' => $session_key ) ); // phpcs:ignore WordPress.DB
		} else {
			$shared = array_merge( $shared, $this->attribution_snapshot() );
			$shared['session_key'] = $session_key;
			$shared['created_at']  = $now;
			$wpdb->insert( $table, $shared ); // phpcs:ignore WordPress.DB
		}
		$this->schedule_instant_push( $session_key );
		return true;
	}

	private function current_email() {
		if ( function_exists( 'WC' ) && WC()->customer && WC()->customer->get_billing_email() ) {
			return WC()->customer->get_billing_email();
		}
		if ( is_user_logged_in() ) {
			$u = wp_get_current_user();
			return $u ? $u->user_email : '';
		}
		return '';
	}

	/** Best-effort customer full name: billing name, else the logged-in profile. */
	private function current_name() {
		if ( function_exists( 'WC' ) && WC()->customer ) {
			$name = trim( (string) WC()->customer->get_billing_first_name() . ' ' . (string) WC()->customer->get_billing_last_name() );
			if ( '' === $name ) {
				$name = trim( (string) WC()->customer->get_shipping_first_name() . ' ' . (string) WC()->customer->get_shipping_last_name() );
			}
			if ( '' !== $name ) {
				return $name;
			}
		}
		if ( is_user_logged_in() ) {
			$u = wp_get_current_user();
			if ( $u ) {
				$name = trim( $u->first_name . ' ' . $u->last_name );
				return '' !== $name ? $name : $u->display_name;
			}
		}
		return '';
	}

	/**
	 * Snapshot the shopper's address into the free-form shape the platform's
	 * abandoned-cart reader understands (name/phone/email/address1/address2/city/
	 * province/zip/country). Prefers billing, falls back to shipping per field.
	 * Empty fields are dropped so a half-filled form still yields a useful blob.
	 *
	 * @return array<string,string>
	 */
	private function current_address() {
		if ( ! function_exists( 'WC' ) || ! WC()->customer ) {
			return array();
		}
		$c   = WC()->customer;
		$get = function ( $billing_getter, $shipping_getter ) use ( $c ) {
			$v = is_callable( array( $c, $billing_getter ) ) ? trim( (string) $c->$billing_getter() ) : '';
			if ( '' === $v && is_callable( array( $c, $shipping_getter ) ) ) {
				$v = trim( (string) $c->$shipping_getter() );
			}
			return $v;
		};
		$address = array(
			'name'     => $this->current_name(),
			'phone'    => trim( (string) $c->get_billing_phone() ),
			'email'    => $this->current_email(),
			'address1' => $get( 'get_billing_address_1', 'get_shipping_address_1' ),
			'address2' => $get( 'get_billing_address_2', 'get_shipping_address_2' ),
			'city'     => $get( 'get_billing_city', 'get_shipping_city' ),
			'province' => $get( 'get_billing_state', 'get_shipping_state' ),
			'zip'      => $get( 'get_billing_postcode', 'get_shipping_postcode' ),
			'country'  => $get( 'get_billing_country', 'get_shipping_country' ),
			'company'  => $get( 'get_billing_company', 'get_shipping_company' ),
		);
		return array_filter( $address, function ( $v ) { return '' !== $v && null !== $v; } );
	}

	/**
	 * The cart's session completed checkout — mark the row recovered (status =
	 * converted) instead of deleting it, so it drops out of the sweep/push
	 * working set yet still counts toward the recovery analytics on the
	 * Abandoned carts screen (and links to the order it became). The 30-day GC
	 * in {@see sweep()} prunes it later.
	 */
	public function mark_converted( $order_id ) {
		try {
			global $wpdb;

			// The session row, when there is a session. The contact-based sweep
			// below must still run without one — a Store API checkout can reach
			// here with no usable session key, and that is exactly the case
			// whose row would otherwise never be closed.
			$session_key = ( function_exists( 'WC' ) && WC()->session )
				? (string) WC()->session->get_customer_id()
				: '';
			if ( '' !== $session_key ) {
				$data = array( 'status' => 'converted', 'converted' => 1, 'updated_at' => current_time( 'mysql', true ) );
				if ( $order_id ) {
					$data['wc_order_id'] = (int) $order_id;
				}
				$wpdb->update( self::table_name(), $data, array( 'session_key' => $session_key ) ); // phpcs:ignore WordPress.DB
			}

			// Also close any row captured by the BLOCK-checkout beacon.
			//
			// capture_beacon() keys its rows `blk_<browser key>`, which is not
			// the WooCommerce session customer id matched above — so a block
			// checkout left its row `active` forever. It kept being pushed, and
			// the platform went on chasing a shopper who had already paid.
			// The shopper just completed an order with this e-mail/phone, so
			// any still-active row for the same contact is recovered by
			// definition.
			$order = $order_id ? wc_get_order( $order_id ) : null;
			if ( $order ) {
				$table   = self::table_name();
				$email   = $this->clean_email( $order->get_billing_email() );
				$phone   = $this->clean_msisdn( $order->get_billing_phone() );
				$clauses = array();
				$params  = array();
				if ( '' !== $email ) {
					$clauses[] = 'email = %s';
					$params[]  = $email;
				}
				if ( '' !== $phone ) {
					$clauses[] = 'phone = %s';
					$params[]  = $phone;
				}
				if ( $clauses ) {
					$sql = "UPDATE {$table} SET status = 'converted', converted = 1, wc_order_id = %d, updated_at = %s"
						. ' WHERE converted = 0 AND (' . implode( ' OR ', $clauses ) . ')';
					array_unshift( $params, (int) $order_id, current_time( 'mysql', true ) );
					$wpdb->query( $wpdb->prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB
				}
			}

			// Stamp the cart fingerprint on the order so the order push can tell the
			// platform which abandoned checkout this order recovered — same key the
			// abandoned push used (sha256(sid|session_key)) — so the platform closes
			// the matching recovery-inbox row instead of chasing an already-bought cart.
			if ( $order && '' !== $session_key ) {
				$sid = $this->settings->get_sid();
				if ( ! empty( $sid ) ) {
					$order->update_meta_data( '_sellaigo_cart_fingerprint', hash( 'sha256', $sid . '|' . $session_key ) );
					$order->save();
				}
			}
		} catch ( \Throwable $e ) {
			// Never let cart bookkeeping break the order the shopper just placed.
			$this->logger->error( 'Abandoned mark_converted error (order kept): ' . $e->getMessage() );
		}
	}

	public function mark_converted_order( $order ) {
		$this->mark_converted( is_object( $order ) && method_exists( $order, 'get_id' ) ? $order->get_id() : 0 );
	}

	/**
	 * The stored lifecycle status of one row, or '' when there is none.
	 *
	 * @param string $session_key
	 * @return string
	 */
	private function row_status( $session_key ) {
		global $wpdb;
		return (string) $wpdb->get_var( // phpcs:ignore WordPress.DB
			$wpdb->prepare( 'SELECT status FROM ' . self::table_name() . ' WHERE session_key = %s', $session_key )
		);
	}

	private function delete_row( $session_key ) {
		if ( empty( $session_key ) ) {
			return;
		}
		global $wpdb;
		$wpdb->delete( self::table_name(), array( 'session_key' => $session_key ) ); // phpcs:ignore WordPress.DB
	}

	/** WP-Cron: push carts idle past the threshold. */
	public function sweep() {
		if ( ! $this->settings->get( 'enable_abandoned' ) ) {
			return;
		}
		global $wpdb;
		$table  = self::table_name();
		$idle   = max( 5, (int) $this->settings->get( 'abandoned_idle_min' ) );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $idle * MINUTE_IN_SECONDS );

		// Only un-pushed rows (synced = 0). A changed cart resets synced=0 in
		// capture(), so it re-queues automatically. Filtering in SQL (not with
		// a PHP `continue`) is essential: otherwise already-pushed rows would
		// permanently occupy the oldest-first LIMIT window and starve newer
		// carts.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = 'active' AND synced = 0 AND updated_at < %s ORDER BY updated_at ASC LIMIT %d",
				$cutoff,
				self::SWEEP_BATCH
			)
		);

		foreach ( (array) $rows as $row ) {
			$lines = json_decode( $row->cart_json, true );
			if ( empty( $lines ) || ! is_array( $lines ) ) {
				continue;
			}
			// Unreachable carts (no contact) can't be recovered — mark synced
			// so they leave the working set instead of being re-scanned forever.
			if ( empty( $row->email ) && empty( $row->phone ) ) {
				$wpdb->update( $table, array( 'synced' => 1 ), array( 'session_key' => $row->session_key ) ); // phpcs:ignore WordPress.DB
				continue;
			}
			$this->push_row( $row );
		}

		// Garbage-collect stale rows (abandoned-and-never-returned OR long-since
		// recovered) so the table can't grow unbounded. Recovered rows are kept
		// 30 days for the recovery analytics, then pruned alongside dead carts.
		$gc_cutoff = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		$wpdb->query( // phpcs:ignore WordPress.DB
			// LIMIT, because this runs every 15 minutes against a table that
			// grows with traffic. An unbounded DELETE on a store with a large
			// backlog is a long-held lock on the table the checkout writes to.
			// Whatever this run does not reach, the next one does.
			$wpdb->prepare( "DELETE FROM {$table} WHERE updated_at < %s LIMIT %d", $gc_cutoff, self::GC_BATCH )
		);
	}

	/** Clamp a string to a max length, multibyte-safe, matching the platform DTO. */
	private function clamp( $s, $len ) {
		$s = (string) $s;
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $len ) : substr( $s, 0, $len );
	}

	/**
	 * Length-bound the email, keeping whatever the shopper actually entered.
	 * Email is NOT mandatory (a phone-only cart is the BD norm) — but if it's
	 * there, catch it. The platform stores it as a plain string (no format
	 * check), so we don't reject valid-but-unusual addresses; we only drop a
	 * blank or an obvious non-email (no "@").
	 */
	public function clean_email( $email ) {
		$email = sanitize_email( (string) $email );
		return ( '' !== $email && false !== strpos( $email, '@' ) ) ? $this->clamp( $email, 255 ) : '';
	}

	/** Normalize a phone to `+`?digits, clamped to the platform's 32-char limit. */
	public function clean_msisdn( $phone ) {
		$phone = trim( (string) $phone );
		if ( '' === $phone ) {
			return '';
		}
		$plus   = ( '+' === substr( $phone, 0, 1 ) ) ? '+' : '';
		$digits = preg_replace( '/\D+/', '', $phone );
		return '' === $digits ? '' : $this->clamp( $plus . $digits, 32 );
	}

	/**
	 * Map stored cart lines to the platform's line contract, clamped to its
	 * limits (title ≤255, sku ≤64, qty int ≥1, price ≥0). Drops the plugin-local
	 * `product_id` (not part of the platform DTO) and any non-array/blank line.
	 *
	 * @param mixed $lines
	 * @return array
	 */
	private function standardize_lines( $lines ) {
		$out = array();
		foreach ( (array) $lines as $l ) {
			if ( ! is_array( $l ) ) {
				continue;
			}
			$title = isset( $l['title'] ) ? $this->clamp( $l['title'], 255 ) : '';
			if ( '' === $title ) {
				$title = __( 'Item', 'sellaigo-for-woocommerce' );
			}
			$line = array(
				'title' => $title,
				'qty'   => max( 1, isset( $l['qty'] ) ? (int) $l['qty'] : 1 ),
				'price' => isset( $l['price'] ) ? max( 0, (float) $l['price'] ) : 0.0,
			);
			if ( ! empty( $l['sku'] ) ) {
				$line['sku'] = $this->clamp( $l['sku'], 64 );
			}
			$out[] = $line;
		}
		return $out;
	}

	/**
	 * Build + send one abandoned-cart row to the platform. Returns bool. Every
	 * field is normalized + clamped to the platform's IngestAbandonedDto limits
	 * here, so a push is never rejected (and never retry-loops) on bad data.
	 */
	private function push_row( $row ) {
		$lines  = $this->standardize_lines( json_decode( $row->cart_json, true ) );
		$email  = $this->clean_email( $row->email );
		$msisdn = $this->clean_msisdn( $row->phone );
		// Need at least one valid line AND one reachable contact.
		if ( empty( $lines ) || ( '' === $email && '' === $msisdn ) ) {
			return false;
		}
		global $wpdb;
		$payload = array(
			'fingerprint'  => hash( 'sha256', $this->settings->get_sid() . '|' . $row->session_key ),
			'email'        => '' !== $email ? $email : null,
			'msisdn'       => '' !== $msisdn ? $msisdn : null,
			'lines'        => $lines,
			'subtotal'     => max( 0, (float) $row->subtotal ),
			'currency'     => $this->clamp( $row->currency ? $row->currency : 'BDT', 3 ),
			'furthestStep' => $this->clamp( $row->furthest_step ? $row->furthest_step : 'contact', 32 ),
		);
		// Carry the captured name + address so the platform can show who the cart
		// belongs to and one-click convert it (omitted when never captured).
		if ( ! empty( $row->customer_name ) ) {
			$payload['customerName'] = $this->clamp( $row->customer_name, 255 );
		}
		$address = isset( $row->address_json ) && '' !== (string) $row->address_json
			? json_decode( $row->address_json, true )
			: null;
		if ( is_array( $address ) && ! empty( $address ) ) {
			$payload['addressDraft'] = $address;
		}
		// Campaign/social attribution captured at cart creation, carried so a
		// recovered cart keeps its source and can be mapped to the ad channel.
		$attribution = array_filter(
			array(
				'referrer'    => isset( $row->referrer ) ? $row->referrer : null,
				'landingPath' => isset( $row->landing_path ) ? $row->landing_path : null,
				'utmSource'   => isset( $row->utm_source ) ? $row->utm_source : null,
				'utmMedium'   => isset( $row->utm_medium ) ? $row->utm_medium : null,
				'utmCampaign' => isset( $row->utm_campaign ) ? $row->utm_campaign : null,
				'utmTerm'     => isset( $row->utm_term ) ? $row->utm_term : null,
				'utmContent'  => isset( $row->utm_content ) ? $row->utm_content : null,
			),
			function ( $v ) { return null !== $v && '' !== $v; }
		);
		if ( ! empty( $attribution ) ) {
			$payload['attribution'] = $attribution;
		}
		$res = $this->api->post( '/connect/abandoned', $payload );
		if ( is_wp_error( $res ) ) {
			$this->logger->error( 'Abandoned push failed for ' . $row->session_key . ': ' . $res->get_error_message() );
			return false; // leave synced=0 so a later sweep retries
		}
		$wpdb->update( // phpcs:ignore WordPress.DB
			self::table_name(),
			array( 'synced' => 1, 'synced_hash' => md5( (string) wp_json_encode( $payload ) ) ),
			array( 'session_key' => $row->session_key )
		);
		$this->logger->debug( 'Abandoned cart ' . $row->session_key . ' pushed.' );
		return true;
	}

	/**
	 * Instant path: schedule an async push of this session's cart right after a
	 * capture, so an abandoned cart reaches the platform in seconds instead of
	 * waiting for the sweep. Debounced per session so rapid cart edits coalesce
	 * into one call; the sweep remains the backstop for anything missed.
	 */
	private function schedule_instant_push( $session_key ) {
		if ( empty( $session_key ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		if ( function_exists( 'as_has_scheduled_action' )
			&& as_has_scheduled_action( SELLAIGO_ABANDONED_PUSH_ACTION, array( $session_key ), SELLAIGO_AS_GROUP ) ) {
			return;
		}
		as_enqueue_async_action( SELLAIGO_ABANDONED_PUSH_ACTION, array( $session_key ), SELLAIGO_AS_GROUP );
	}

	/** Action Scheduler callback: push one session's cart now. */
	public function handle_push( $session_key ) {
		if ( ! $this->settings->get( 'enable_abandoned' ) ) {
			return;
		}
		global $wpdb;
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB
			$wpdb->prepare( 'SELECT * FROM ' . self::table_name() . " WHERE session_key = %s AND status = 'active' AND synced = 0", $session_key )
		);
		if ( $row ) {
			$this->push_row( $row );
		}
	}

	/**
	 * Force-push one captured cart to the platform now, regardless of its synced
	 * flag — the "Resync" action on the abandoned-carts admin screen. Safe to
	 * call repeatedly: the platform upserts on (sid, fingerprint) and the
	 * fingerprint is derived from the stable session key, so a resync UPDATES the
	 * existing platform row and never creates a duplicate.
	 *
	 * @param string $session_key
	 * @return bool True when the cart was (re)sent.
	 */
	public function resync( $session_key ) {
		if ( empty( $session_key ) ) {
			return false;
		}
		global $wpdb;
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB
			$wpdb->prepare( 'SELECT * FROM ' . self::table_name() . " WHERE session_key = %s AND status = 'active'", $session_key )
		);
		return $row ? $this->push_row( $row ) : false;
	}

	/**
	 * Bulk resync every contactable, un-converted cart (oldest first). Returns
	 * the number actually (re)sent. Dedupe-safe for the same reason as {@see
	 * resync()}.
	 *
	 * @param int $limit
	 * @return int
	 */
	public function resync_pending( $limit = 100 ) {
		global $wpdb;
		$limit = max( 1, min( 500, (int) $limit ) );
		// `synced = 0` is the same predicate the screen's "pending" KPI counts.
		// Without it the oldest rows were re-pushed regardless of whether they
		// had already been sent, so on a store with more active carts than one
		// page the button re-sent the same already-synced rows every time and
		// the number beside it never moved.
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				'SELECT * FROM ' . self::table_name() . " WHERE status = 'active' AND synced = 0 AND ( ( email IS NOT NULL AND email <> '' ) OR ( phone IS NOT NULL AND phone <> '' ) ) ORDER BY updated_at ASC LIMIT %d",
				$limit
			)
		);
		// Queue rather than push inline.
		//
		// This ran up to 100 sequential blocking HTTP calls inside one
		// admin-ajax request. On a slow platform that exceeds any sane PHP
		// timeout, and the operator saw a dead spinner with no record of where
		// it stopped. Action Scheduler already runs these with bounded
		// concurrency and its own retry, so hand them over and return at once.
		//
		// Without Action Scheduler there is nothing to hand them to, so fall
		// back to the inline push rather than silently doing nothing.
		$sent = 0;
		foreach ( (array) $rows as $row ) {
			if ( function_exists( 'as_enqueue_async_action' ) ) {
				$this->schedule_instant_push( $row->session_key );
				$sent++;
			} elseif ( $this->push_row( $row ) ) {
				$sent++;
			}
		}
		return $sent;
	}

	/** Fetch one captured cart row by session key (admin worklist). */
	public function get_row( $session_key ) {
		if ( empty( $session_key ) ) {
			return null;
		}
		global $wpdb;
		return $wpdb->get_row( // phpcs:ignore WordPress.DB
			$wpdb->prepare( 'SELECT * FROM ' . self::table_name() . ' WHERE session_key = %s', $session_key )
		);
	}

	/**
	 * Operator disposition change from the worklist (cancel / fake / reopen).
	 * A local-only status flip: the platform already has its copy from the
	 * capture-time push, so this never calls the API. A non-active status drops
	 * the cart out of the sweep/resync working set.
	 *
	 * @param string $session_key
	 * @param string $status active|cancelled|fake
	 * @return bool
	 */
	public function set_status( $session_key, $status ) {
		$allowed = array( 'active', 'cancelled', 'fake' );
		if ( empty( $session_key ) || ! in_array( $status, $allowed, true ) ) {
			return false;
		}
		global $wpdb;
		return false !== $wpdb->update( // phpcs:ignore WordPress.DB
			self::table_name(),
			array( 'status' => $status, 'updated_at' => current_time( 'mysql', true ) ),
			array( 'session_key' => $session_key )
		);
	}

	/**
	 * Persist a courier delivery-history lookup onto the cart row.
	 *
	 * The lookup costs the merchant a paid BDCourier call on the platform, so
	 * the answer is kept until an operator explicitly re-checks — it must
	 * survive a page reload, a filter change, and a re-render of the worklist.
	 *
	 * Deliberately does NOT touch `updated_at`: that column orders the worklist
	 * and defines the sweep/resync working set, and an operator reading a ratio
	 * is not cart activity. Bumping it would shuffle a cart to the top of the
	 * list just for being looked at.
	 *
	 * The phone that was checked is stored alongside the result. The beacon
	 * rewrites `phone` as the shopper types, so a ratio fetched against a
	 * half-entered number must not later be shown as if it described the
	 * corrected one — {@see courier_snapshot()} discards it on mismatch.
	 *
	 * @param string $session_key
	 * @param string $phone   The phone the lookup was made against.
	 * @param array  $payload Decoded `GET /connect/courier` response.
	 * @return bool
	 */
	public function save_courier( $session_key, $phone, array $payload ) {
		if ( empty( $session_key ) ) {
			return false;
		}
		$ratio   = isset( $payload['successRatio'] ) && is_numeric( $payload['successRatio'] ) ? (float) $payload['successRatio'] : null;
		$parcels = isset( $payload['totalParcel'] ) && is_numeric( $payload['totalParcel'] ) ? (int) $payload['totalParcel'] : null;

		$detail = array(
			'phone'     => (string) $phone,
			'success'   => isset( $payload['successParcel'] ) && is_numeric( $payload['successParcel'] ) ? (int) $payload['successParcel'] : null,
			'cancelled' => isset( $payload['cancelledParcel'] ) && is_numeric( $payload['cancelledParcel'] ) ? (int) $payload['cancelledParcel'] : null,
			'couriers'  => array(),
		);
		// `couriers[]` arrived with the platform build that widened
		// /connect/courier. Against an older platform it is simply absent, and
		// the row still stores (and later renders) the headline figures.
		if ( ! empty( $payload['couriers'] ) && is_array( $payload['couriers'] ) ) {
			foreach ( $payload['couriers'] as $c ) {
				if ( ! is_array( $c ) ) {
					continue;
				}
				$detail['couriers'][] = array(
					'slug'      => isset( $c['slug'] ) ? $this->clamp( (string) $c['slug'], 40 ) : '',
					'name'      => isset( $c['name'] ) ? $this->clamp( (string) $c['name'], 60 ) : '',
					'total'     => isset( $c['total'] ) ? (int) $c['total'] : 0,
					'success'   => isset( $c['success'] ) ? (int) $c['success'] : 0,
					'cancelled' => isset( $c['cancelled'] ) ? (int) $c['cancelled'] : 0,
					'ratio'     => isset( $c['ratio'] ) && is_numeric( $c['ratio'] ) ? round( (float) $c['ratio'], 2 ) : null,
				);
			}
		}

		global $wpdb;
		return false !== $wpdb->update( // phpcs:ignore WordPress.DB
			self::table_name(),
			array(
				'courier_ratio'      => $ratio,
				'courier_parcels'    => $parcels,
				'courier_json'       => wp_json_encode( $detail ),
				'courier_checked_at' => current_time( 'mysql', true ),
			),
			array( 'session_key' => $session_key )
		);
	}

	/**
	 * Read a saved courier lookup back off a cart row for rendering.
	 *
	 * Returns null when the cart has never been checked, or when the stored
	 * result belongs to a phone number the cart no longer carries — in both
	 * cases the worklist should offer a fresh check rather than a stale answer.
	 *
	 * @param object $row
	 * @return array|null { ratio, parcels, success, cancelled, couriers[], checked_at }
	 */
	public function courier_snapshot( $row ) {
		if ( ! $row || empty( $row->courier_checked_at ) ) {
			return null;
		}
		$detail = json_decode( (string) $row->courier_json, true );
		$detail = is_array( $detail ) ? $detail : array();

		// Stale-by-phone guard: the number moved on since the lookup.
		$checked_phone = isset( $detail['phone'] ) ? (string) $detail['phone'] : '';
		if ( '' !== $checked_phone && $checked_phone !== (string) $row->phone ) {
			return null;
		}

		// Re-type every field on the way out. JSON has no int/float distinction,
		// so a whole-number ratio saved as 90.0 decodes as int 90 while 76.5
		// decodes as float — the renderer should not have to care which. This
		// also fills any key an older or truncated payload is missing, so the
		// breakdown table can index fields without guarding each one.
		$couriers = array();
		if ( isset( $detail['couriers'] ) && is_array( $detail['couriers'] ) ) {
			foreach ( $detail['couriers'] as $c ) {
				if ( ! is_array( $c ) ) {
					continue;
				}
				$couriers[] = array(
					'slug'      => isset( $c['slug'] ) ? (string) $c['slug'] : '',
					'name'      => isset( $c['name'] ) ? (string) $c['name'] : '',
					'total'     => isset( $c['total'] ) ? (int) $c['total'] : 0,
					'success'   => isset( $c['success'] ) ? (int) $c['success'] : 0,
					'cancelled' => isset( $c['cancelled'] ) ? (int) $c['cancelled'] : 0,
					'ratio'     => isset( $c['ratio'] ) && is_numeric( $c['ratio'] ) ? (float) $c['ratio'] : null,
				);
			}
		}

		return array(
			'ratio'      => null === $row->courier_ratio ? null : (float) $row->courier_ratio,
			'parcels'    => null === $row->courier_parcels ? null : (int) $row->courier_parcels,
			'success'    => isset( $detail['success'] ) && null !== $detail['success'] ? (int) $detail['success'] : null,
			'cancelled'  => isset( $detail['cancelled'] ) && null !== $detail['cancelled'] ? (int) $detail['cancelled'] : null,
			'couriers'   => $couriers,
			'checked_at' => (string) $row->courier_checked_at,
		);
	}

	/** Delete one captured cart from the local worklist (local-only). */
	public function delete_cart( $session_key ) {
		if ( empty( $session_key ) ) {
			return false;
		}
		global $wpdb;
		return false !== $wpdb->delete( self::table_name(), array( 'session_key' => $session_key ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Convert a captured cart into a native WooCommerce order (pending payment),
	 * so it flows through the normal order pipeline — including the existing
	 * order-sync that mirrors it to the platform. Catalog lines are re-added by
	 * product id / SKU; a line whose product no longer exists is added as a
	 * priced fee so the total still matches. Marks the cart converted and links
	 * the new order id. Returns the order id or a WP_Error.
	 *
	 * @param string $session_key
	 * @return int|WP_Error
	 */
	public function convert_to_wc_order( $session_key ) {
		if ( ! function_exists( 'wc_create_order' ) ) {
			return new WP_Error( 'sellaigo_no_wc', __( 'WooCommerce is not active.', 'sellaigo-for-woocommerce' ) );
		}
		$row = $this->get_row( $session_key );
		if ( ! $row ) {
			return new WP_Error( 'sellaigo_no_row', __( 'Cart not found.', 'sellaigo-for-woocommerce' ) );
		}
		if ( 'converted' === $row->status && $row->wc_order_id ) {
			return (int) $row->wc_order_id;
		}
		$lines = json_decode( (string) $row->cart_json, true );
		if ( empty( $lines ) || ! is_array( $lines ) ) {
			return new WP_Error( 'sellaigo_empty_cart', __( 'This cart has no items to convert.', 'sellaigo-for-woocommerce' ) );
		}

		$order = wc_create_order();
		if ( is_wp_error( $order ) ) {
			return $order;
		}

		// Rows written by the public REST beacon carry browser-supplied prices.
		$beacon_row = ( 0 === strpos( (string) $row->session_key, 'blk_' ) );

		foreach ( $lines as $l ) {
			$qty     = isset( $l['qty'] ) ? max( 1, (int) $l['qty'] ) : 1;
			$price   = isset( $l['price'] ) ? (float) $l['price'] : 0.0;
			$product = null;
			if ( ! empty( $l['product_id'] ) ) {
				$product = wc_get_product( (int) $l['product_id'] );
			}
			if ( ! $product && ! empty( $l['sku'] ) && function_exists( 'wc_get_product_id_by_sku' ) ) {
				$pid = wc_get_product_id_by_sku( (string) $l['sku'] );
				if ( $pid ) {
					$product = wc_get_product( $pid );
				}
			}
			if ( $product ) {
				if ( $beacon_row ) {
					// This row came from the PUBLIC beacon, so its prices were
					// supplied by a browser — an anonymous caller could seed a
					// real product at 0.01 and wait for an operator to press
					// Convert. Use the catalogue price this store actually
					// charges; there is nothing else here worth trusting.
					$order->add_product( $product, $qty );
				} else {
					// Server-captured row (read from WC()->cart in this very
					// process): pin the captured unit price, which may
					// legitimately differ from today's catalogue price.
					$order->add_product( $product, $qty, array(
						'subtotal' => $price * $qty,
						'total'    => $price * $qty,
					) );
				}
			} elseif ( ! $beacon_row ) {
				// No resolvable product: carry it as a priced fee so the total
				// still matches what the shopper saw. Skipped entirely for a
				// beacon row, where both the description and the amount are
				// attacker-controlled and there is no product to check them
				// against.
				$item = new WC_Order_Item_Fee();
				$item->set_name( ! empty( $l['title'] ) ? (string) $l['title'] : __( 'Item', 'sellaigo-for-woocommerce' ) );
				$item->set_amount( $price * $qty );
				$item->set_total( $price * $qty );
				$order->add_item( $item );
			}
		}

		// Address from the captured draft (billing + shipping).
		$addr = json_decode( (string) $row->address_json, true );
		$addr = is_array( $addr ) ? $addr : array();
		$name = (string) ( $row->customer_name ?? '' );
		if ( '' === $name && ! empty( $addr['name'] ) ) {
			$name = (string) $addr['name'];
		}
		$parts = preg_split( '/\s+/', trim( $name ), 2 );
		$billing = array(
			'first_name' => isset( $parts[0] ) ? $parts[0] : '',
			'last_name'  => isset( $parts[1] ) ? $parts[1] : '',
			'email'      => (string) ( $row->email ?? ( $addr['email'] ?? '' ) ),
			'phone'      => (string) ( $row->phone ?? ( $addr['phone'] ?? '' ) ),
			'address_1'  => (string) ( $addr['address1'] ?? '' ),
			'address_2'  => (string) ( $addr['address2'] ?? '' ),
			'city'       => (string) ( $addr['city'] ?? '' ),
			'state'      => (string) ( $addr['province'] ?? '' ),
			'postcode'   => (string) ( $addr['zip'] ?? '' ),
			'country'    => (string) ( $addr['country'] ?? '' ),
			'company'    => (string) ( $addr['company'] ?? '' ),
		);
		$order->set_address( $billing, 'billing' );
		$order->set_address( $billing, 'shipping' );
		if ( $row->currency ) {
			$order->set_currency( $row->currency );
		}
		$order->add_order_note( __( 'Created from an abandoned cart by SellAIGo.', 'sellaigo-for-woocommerce' ) );
		$order->calculate_totals();
		$order->set_status( 'pending', __( 'Recovered from abandoned cart.', 'sellaigo-for-woocommerce' ) );
		$order->save();

		$order_id = $order->get_id();
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB
			self::table_name(),
			array(
				'status'      => 'converted',
				'converted'   => 1,
				'wc_order_id' => $order_id,
				'updated_at'  => current_time( 'mysql', true ),
			),
			array( 'session_key' => $session_key )
		);
		return $order_id;
	}
}
