<?php
/**
 * Block (Store API) checkout abandoned-cart beacon.
 *
 * WooCommerce Blocks has no server-side hook that fires while the shopper fills
 * the checkout form (unlike the classic checkout's
 * `woocommerce_checkout_update_order_review`), so a small front-end script
 * ({@see assets/js/sellaigo-block-beacon.js}) reads the contact + cart from the
 * checkout data store and POSTs a snapshot to the REST route here, which hands
 * it to {@see SellAIGo_Abandoned_Sync::capture_beacon()}. Only loaded on a
 * block-based checkout; classic checkouts are already captured server-side.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Block_Beacon {

	const REST_NS    = 'sellaigo/v1';
	const REST_ROUTE = '/abandoned-beacon';

	/** @var SellAIGo_Settings */
	private $settings;
	/** @var SellAIGo_Abandoned_Sync */
	private $abandoned;
	/** @var SellAIGo_Logger */
	private $logger;

	public function __construct( SellAIGo_Settings $settings, SellAIGo_Abandoned_Sync $abandoned, SellAIGo_Logger $logger ) {
		$this->settings  = $settings;
		$this->abandoned = $abandoned;
		$this->logger    = $logger;
	}

	/** Beacon posts allowed per IP per minute (storefront debounce is 4s). */
	const MAX_PER_MINUTE = 30;

	/** Cart lines accepted in one beacon payload. */
	const MAX_LINES = 100;

	public function register() {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20 );
	}

	public function routes() {
		register_rest_route(
			self::REST_NS,
			self::REST_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => '__return_true', // public storefront beacon; nonce-checked in handle()
			)
		);
	}

	/**
	 * @param WP_REST_Request $req
	 * @return WP_REST_Response
	 */
	public function handle( $req ) {
		// CSRF guard: the storefront localises a fresh wp_rest nonce. A missing /
		// stale nonce just no-ops the beacon (never an error the shopper sees).
		$nonce = $req->get_header( 'X-WP-Nonce' );
		if ( ! $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 403 );
		}
		if ( ! $this->settings->is_active() || ! $this->settings->get( 'enable_abandoned' ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 200 );
		}
		// The nonce above is CSRF protection, not authentication: any anonymous
		// visitor can load the checkout page and read a valid `wp_rest` nonce.
		// Without a throttle, one scripted client could insert unbounded rows
		// into the carts table — each carrying attacker-supplied contact
		// details, and each pushed on to the platform.
		if ( $this->rate_limited() ) {
			return new WP_REST_Response( array( 'ok' => false ), 429 );
		}
		$data = $req->get_json_params();
		if ( ! is_array( $data ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 400 );
		}
		// A cart is a handful of lines. Anything larger is not a real checkout,
		// and capture_beacon() would otherwise json_encode it into a longtext.
		if ( isset( $data['lines'] ) && is_array( $data['lines'] ) && count( $data['lines'] ) > self::MAX_LINES ) {
			$data['lines'] = array_slice( $data['lines'], 0, self::MAX_LINES );
		}
		$ok = $this->abandoned->capture_beacon( $data );
		return new WP_REST_Response( array( 'ok' => (bool) $ok ), 200 );
	}

	/**
	 * Per-IP throttle for the public beacon.
	 *
	 * The storefront debounces to one post every 4s, so a real shopper stays
	 * far under this even on a long checkout.
	 *
	 * @return bool
	 */
	private function rate_limited() {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] )
			? preg_replace( '/[^0-9a-fA-F:.]/', '', sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) )
			: '0';
		$key = 'sellaigo_bcn_rl_' . md5( (string) $ip );
		$n   = (int) get_transient( $key );
		if ( $n >= self::MAX_PER_MINUTE ) {
			return true;
		}
		set_transient( $key, $n + 1, MINUTE_IN_SECONDS );
		return false;
	}

	public function enqueue() {
		if ( is_admin() || ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}
		if ( ! $this->settings->is_active() || ! $this->settings->get( 'enable_abandoned' ) ) {
			return;
		}
		// Classic checkout is captured server-side; only the block checkout needs
		// this front-end beacon.
		if ( function_exists( 'has_block' ) && ! has_block( 'woocommerce/checkout' ) ) {
			return;
		}
		wp_enqueue_script(
			'sellaigo-block-beacon',
			SELLAIGO_URL . 'assets/js/sellaigo-block-beacon.js',
			array( 'wp-data' ),
			SELLAIGO_VERSION,
			true
		);
		wp_localize_script(
			'sellaigo-block-beacon',
			'SellAIGoBeacon',
			array(
				'url'      => rest_url( self::REST_NS . self::REST_ROUTE ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'debounce' => 4000,
			)
		);
	}
}
