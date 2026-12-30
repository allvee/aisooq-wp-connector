<?php
/**
 * Settings store + admin screen for the connector.
 *
 * One WooCommerce site connects to exactly one SellAIGo store (an OAuth app is
 * bound to one sid). Credentials are entered once by the operator.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Required here rather than relying on the main file's load order: the admin
// menu glyph is painted from it on every single admin screen.
require_once __DIR__ . '/class-sellaigo-palette.php';

class SellAIGo_Settings {

	/**
	 * The palette entries menu_icon_css() seeds and then paints with.
	 *
	 * A constant so tests/test-palette-drift.php can hold it against the
	 * `var(--sellaigo-*)` uses in that block: a name used but not seeded resolves
	 * to nothing and the sidebar glyph vanishes on every admin screen.
	 */
	const MENU_COLOURS = array(
		'hl',
		'wp-menu-ink',
	);

	const CAPABILITY = 'manage_woocommerce';
	const PAGE_SLUG  = 'sellaigo';
	const NONCE      = 'sellaigo_settings';

	/** @var array|null */
	private $cache = null;

	const STATUS_OPTION = 'sellaigo_status';

	public function defaults() {
		return array(
			'active'                => 1,
			// SellAIGo's own addresses. A store on its own installation of the
			// platform types its two addresses over these.
			'api_base'              => 'https://api.admin.sellaigo.com',
			'storefront_base'       => 'https://api.sellaigo.com',
			'sid'                   => '',
			'client_id'             => '',
			'client_secret'         => '',
			'enable_orders'         => 1,
			'enable_abandoned'      => 0,
			'enable_analytics'      => 0,
			'enable_fraud'          => 0,
			'fraud_action'          => 'block',
			'courier_min_ratio'     => 0,
			'courier_min_parcels'   => 3,
			// Refuse a second order from the same buyer inside a short window.
			// Off by default: a real shopper legitimately places a second order
			// the same day, so this is only right for stores whose problem is
			// repeat prank/COD orders from one number.
			'dup_order_block'       => 0,
			'dup_order_window_hours' => 24,
			// Look up courier delivery history automatically when an order is
			// placed, instead of an operator pressing a button per order.
			// Off by default: BDCourier bills per lookup, so turning this on for
			// a merchant without asking would spend their money.
			'auto_courier_check'    => 0,
			// Shown to a shopper when checkout is blocked by fraud/courier — so a
			// genuine buyer can still reach the store. Blank = use the connected
			// tenant's contact number.
			'support_phone'         => '',
			'support_whatsapp'      => '',
			// Optional Messenger link (m.me/<page> or a full messenger URL) shown as
			// a third contact button on a blocked checkout.
			'support_messenger'     => '',
			// What a refused shopper reads, per case. Blank = the built-in sentence
			// in the site's own language.
			'msg_courier'           => '',
			'msg_fraud_contact'     => '',
			'msg_fraud_velocity'    => '',
			'msg_fraud_generic'     => '',
			'msg_duplicate'         => '',
			'msg_blocked'           => '',
			'msg_help'              => '',
			'enable_customer_sync'  => 0,
			'customer_sync_dir'     => 'both',
			// Catalog is three independently-controlled entities, each with its
			// own on/off + direction (mirrors the platform, which already splits
			// them by route + scope: /connect/categories, /connect/brands,
			// /connect/products).
			'enable_category_sync'  => 0,
			'category_sync_dir'     => 'push',
			'enable_brand_sync'     => 0,
			'brand_sync_dir'        => 'push',
			'enable_product_sync'   => 0,
			'product_sync_dir'      => 'both',
			// Auto-generate a unique SKU on WooCommerce products/variants that
			// lack one at sync time, so the platform can map them by SKU.
			'auto_sku'              => 1,
			// Legacy bundled switch — kept only so a pre-split install can
			// inherit its value into the three keys above (see all()).
			'enable_catalog_sync'   => 0,
			'catalog_sync_dir'      => 'push',
			'order_statuses'        => array( 'pending', 'on-hold', 'processing', 'completed', 'refunded', 'cancelled', 'failed' ),
			'abandoned_idle_min'    => 30,
			'allow_status_writeback' => 0,
			'debug_log'             => 0,
			// Content shortcodes. The token is optional: needed only when the
			// store enforces storefront tokens, and it lifts the per-IP limit.
			'storefront_token'      => '',
			'content_cache_ttl'     => 60,
			// WooCommerce-method → platform-shipping-rate map, keyed by the
			// shipping line code "<method_id>:<instance_id>" → platform rate id.
			'shipping_map'          => array(),
		);
	}

	/**
	 * The checkout messages in Bangla: the starting ones on a Bangla site, and
	 * the ones a shop that used the plugin before 3.0 has been showing.
	 *
	 * {ratio}, {parcels} and {hours} are filled in when a message is shown.
	 *
	 * @return array<string,string>
	 */
	public static function bangla_messages() {
		return array(
			'msg_courier'        => 'দুঃখিত, এই মোবাইল নম্বরে কুরিয়ার ডেলিভারি সফলতার হার কম ({ratio}% — {parcels}টি পার্সেলের মধ্যে)। অর্ডারটি নিশ্চিত করতে আমাদের সাথে যোগাযোগ করুন।',
			'msg_fraud_contact'  => 'আপনার দেওয়া তথ্য যাচাই করা যায়নি। সঠিক নাম, মোবাইল নম্বর ও ঠিকানা দিয়ে আবার চেষ্টা করুন অথবা আমাদের সাথে যোগাযোগ করুন।',
			'msg_fraud_velocity' => 'অল্প সময়ে অনেকবার চেষ্টা করা হয়েছে। কিছুক্ষণ পর আবার চেষ্টা করুন অথবা আমাদের সাথে যোগাযোগ করুন।',
			'msg_fraud_generic'  => 'দুঃখিত, এই মুহূর্তে অর্ডারটি গ্রহণ করা যাচ্ছে না। সহায়তার জন্য আমাদের সাথে যোগাযোগ করুন।',
			'msg_duplicate'      => 'আপনার একটি অর্ডার ইতিমধ্যে গ্রহণ করা হয়েছে। {hours} ঘণ্টার মধ্যে একই নম্বর থেকে আবার অর্ডার করা যাবে না। অর্ডারে কিছু যোগ বা পরিবর্তন করতে আমাদের সাথে যোগাযোগ করুন।',
			'msg_help'           => 'অর্ডার সম্পন্ন করতে সাহায্য দরকার? আমাদের সাথে যোগাযোগ করুন:',
		);
	}

	public function all() {
		if ( null === $this->cache ) {
			$stored   = get_option( SELLAIGO_OPTION, array() );
			$stored   = is_array( $stored ) ? $stored : array();
			$defaults = $this->defaults();
			if ( 0 === strpos( get_locale(), 'bn' ) ) {
				$defaults = array_merge( $defaults, self::bangla_messages() );
			}
			$merged = wp_parse_args( $stored, $defaults );

			// One-time forward-migration: an install saved before catalog was
			// split into category/brand/product inherits its single bundled
			// switch + direction into all three granular controls, so its
			// behaviour is unchanged after upgrade.
			if ( array_key_exists( 'enable_catalog_sync', $stored ) && ! array_key_exists( 'enable_category_sync', $stored ) ) {
				$legacy_on  = empty( $stored['enable_catalog_sync'] ) ? 0 : 1;
				$legacy_dir = isset( $stored['catalog_sync_dir'] ) ? $stored['catalog_sync_dir'] : 'push';
				foreach ( array( 'category', 'brand', 'product' ) as $e ) {
					$merged[ "enable_{$e}_sync" ] = $legacy_on;
					$merged[ "{$e}_sync_dir" ]    = $legacy_dir;
				}
			}
			$this->cache = $merged;
		}
		return $this->cache;
	}

	/**
	 * @param string $key
	 * @param mixed  $default
	 * @return mixed
	 */
	public function get( $key, $default = null ) {
		$all = $this->all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/** Admin host root, no trailing slash. The API client appends `/api/v1`. */
	public function get_api_base() {
		return untrailingslashit( trim( (string) $this->get( 'api_base' ) ) );
	}

	/** Storefront host root (client-api: /pixel, /fraud). Blank ⇒ falls back
	 *  to the admin host for single-host deployments. */
	public function get_storefront_base() {
		return untrailingslashit( trim( (string) $this->get( 'storefront_base' ) ) );
	}

	public function get_sid() {
		return trim( (string) $this->get( 'sid' ) );
	}

	public function is_configured() {
		return '' !== $this->get_api_base() && '' !== $this->get_sid()
			&& '' !== trim( (string) $this->get( 'client_id' ) )
			&& '' !== trim( (string) $this->get( 'client_secret' ) );
	}

	/** Master switch. When off, no sync/ingest hooks are registered. */
	public function is_active() {
		return (bool) $this->get( 'active' );
	}

	/**
	 * The connected store's profile, as the platform last reported it.
	 *
	 * Cached from `/connect/ping` — name, contact, currency, and the storefront
	 * choices the owner made in SellAIGo admin (currently the Bengali typeface).
	 * Public because a theme legitimately needs it: the alternative is a theme
	 * reaching into this plugin's private option, which breaks the moment the
	 * option's shape changes.
	 *
	 * @param string|null $key Dot-free key to read, or null for the whole array.
	 * @return mixed
	 */
	public static function store_profile( $key = null, $default = null ) {
		$status = get_option( self::STATUS_OPTION, array() );
		$store  = ( is_array( $status ) && isset( $status['store'] ) && is_array( $status['store'] ) )
			? $status['store']
			: array();
		if ( null === $key ) {
			return $store;
		}
		return array_key_exists( $key, $store ) ? $store[ $key ] : $default;
	}

	/** Last successful verify result (sid, scopes, time) or empty. */
	public function status() {
		$s = get_option( self::STATUS_OPTION, array() );
		return is_array( $s ) ? $s : array();
	}

	/**
	 * Read-only dashboard KPIs (cached 5 min). Cheap, HPOS-safe: order count via
	 * WC_Order_Query pagination, queue/failures via Action Scheduler, catalog +
	 * customer counts via meta, abandoned from the capture table.
	 *
	 * @return array
	 */
	public function stats() {
		$cached = get_transient( 'sellaigo_dashboard_stats' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		global $wpdb;
		$stats = array(
			'orders_synced' => 0,
			'queue'         => 0,
			'failed'        => 0,
			'queue_errors'  => 0,
			'abandoned'     => 0,
			'products'      => 0,
			'customers'     => 0,
		);

		if ( function_exists( 'wc_get_orders' ) ) {
			$q = wc_get_orders( array(
				'limit'        => 1,
				'paginate'     => true,
				'return'       => 'ids',
				'meta_key'     => SELLAIGO_META_ID, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_compare' => 'EXISTS',
			) );
			if ( is_object( $q ) && isset( $q->total ) ) {
				$stats['orders_synced'] = (int) $q->total;
			}
		}

		if ( function_exists( 'as_get_scheduled_actions' ) ) {
			$base = array( 'group' => SELLAIGO_AS_GROUP, 'per_page' => 500 );
			$stats['queue']  = count( (array) as_get_scheduled_actions( array_merge( $base, array( 'status' => 'pending' ) ), 'ids' ) );
			// Action Scheduler's own `failed` status is not the number we want.
			// handle_failure() CATCHES the API error and returns normally, so
			// the action completes successfully and this count is structurally
			// zero — the screen reported a clean queue while orders were
			// silently giving up. It is kept as a separate queue-level figure.
			$stats['queue_errors'] = count( (array) as_get_scheduled_actions( array_merge( $base, array( 'status' => 'failed' ) ), 'ids' ) );
		}

		// Orders that exhausted their retry budget. One query shape, shared with
		// the Failed syncs screen, so the tile and the list can never describe
		// different sets of orders.
		$stats['failed'] = class_exists( 'SellAIGo_Order_Sync' ) ? SellAIGo_Order_Sync::failed_count( true ) : 0;

		if ( class_exists( 'SellAIGo_Abandoned_Sync' ) ) {
			$ab = SellAIGo_Abandoned_Sync::table_name();
			if ( $ab === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $ab ) ) ) { // phpcs:ignore WordPress.DB
				$stats['abandoned'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$ab} WHERE synced = 1" ); // phpcs:ignore WordPress.DB
			}
		}

		$stats['products'] = (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB
			"SELECT COUNT(1) FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type = 'product'",
			'_sellaigo_platform_id'
		) );
		$stats['customers'] = (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB
			"SELECT COUNT(1) FROM {$wpdb->usermeta} WHERE meta_key = %s",
			'_sellaigo_platform_customer_id'
		) );

		set_transient( 'sellaigo_dashboard_stats', $stats, 5 * MINUTE_IN_SECONDS );
		return $stats;
	}

	/** Format a KPI count, showing "500+" when the query was capped. */
	private function kpi_num( $n, $cap = 500 ) {
		return $n >= $cap ? ( $cap . '+' ) : number_format_i18n( $n );
	}

	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'maybe_save' ) );
		add_action( 'wp_ajax_sellaigo_test', array( $this, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_sellaigo_sync', array( $this, 'ajax_sync' ) );
		// Shared "Bazaar Console" admin design system for both plugin screens.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		// Menu icon: white by default, marigold when the menu is current/hovered.
		add_action( 'admin_enqueue_scripts', array( $this, 'menu_icon_css' ) );
		add_filter(
			'plugin_action_links_' . SELLAIGO_BASENAME,
			array( $this, 'action_links' )
		);
	}

	/** Load the shared admin stylesheet on the plugin's own screens only. */
	public function enqueue_admin_assets( $hook ) {
		if ( false === strpos( (string) $hook, 'sellaigo' ) ) {
			return;
		}
		wp_enqueue_style( 'sellaigo-admin', SELLAIGO_URL . 'assets/css/sellaigo-admin.css', array(), SELLAIGO_VERSION );

		/*
		 * The application shell — app bar, sidebar, cards, tables. Every
		 * SellAIGo screen wears it, so it rides along with the base sheet on the
		 * same hook test rather than naming the four screens individually: a
		 * fifth screen would otherwise render unstyled until someone
		 * remembered to add it here.
		 */
		wp_enqueue_style(
			'sellaigo-app',
			SELLAIGO_URL . 'assets/css/sellaigo-app.css',
			array( 'sellaigo-admin' ),
			SELLAIGO_VERSION
		);

		/*
		 * The date-range picker. Enqueued on every SellAIGo screen rather than
		 * only the one that uses it today: it costs 5KB, it initialises itself
		 * from whatever markup is on the page, and a screen that adds a range
		 * filter should not also have to remember to add a script.
		 *
		 * In the footer, because it reads the trigger out of the DOM on load.
		 */
		wp_enqueue_script(
			'sellaigo-daterange',
			SELLAIGO_URL . 'assets/js/sellaigo-daterange.js',
			array(),
			SELLAIGO_VERSION,
			true
		);
	}

	/**
	 * Recolour the top-level admin-menu icon: white in the resting state,
	 * marigold when the item is current/open/hovered. WordPress renders the
	 * base64 icon as a dimmed background/img and can't tint it, so we hide that
	 * and paint the same glyph as a CSS mask whose colour we control. Loaded
	 * on all admin screens because the menu shows everywhere.
	 *
	 * WHY THIS BLOCK SEEDS ITS OWN COLOURS INSTEAD OF JUST USING THE ONES IN
	 * assets/css/sellaigo-admin.css: that sheet declares its tokens on
	 * `.wrap.sellaigo, .wrap.sellaigo-ab, .wrap.sellaigo-bl`, and it is enqueued only
	 * on hooks containing "sellaigo" (see enqueue_admin_assets() above). This rule
	 * targets #adminmenu, which is neither inside `.wrap.sellaigo*` nor on a
	 * plugin screen most of the time. Custom properties only inherit down the
	 * tree, so a bare `var(--hl)` here would be invalid at computed-value time
	 * and background-color would compute to transparent — the sidebar glyph
	 * would simply vanish on every screen. Seeding on $sel keeps the values
	 * named and greppable while resolving locally, whatever is enqueued.
	 */
	public function menu_icon_css() {
		$icon = self::menu_icon();
		$sel  = '#toplevel_page_' . self::PAGE_SLUG;
		$css  = SellAIGo_Palette::vars( self::MENU_COLOURS, $sel )
			. $sel . ' .wp-menu-image,' . $sel . ' .wp-menu-image.svg{background-image:none !important;}'
			. $sel . ' .wp-menu-image img{opacity:0 !important;}'
			. $sel . ' .wp-menu-image{position:relative;}'
			. $sel . ' .wp-menu-image:after{content:"";position:absolute;top:7px;left:0;right:0;margin:0 auto;width:20px;height:20px;background-color:var(--sellaigo-wp-menu-ink);'
			. '-webkit-mask:url(\'' . $icon . '\') center/20px no-repeat;mask:url(\'' . $icon . '\') center/20px no-repeat;transition:background-color .15s ease;}'
			. $sel . ':hover .wp-menu-image:after,'
			. $sel . '.current .wp-menu-image:after,'
			. $sel . '.wp-has-current-submenu .wp-menu-image:after,'
			. $sel . '.opensub .wp-menu-image:after{background-color:var(--sellaigo-hl);}';
		// No file of its own: a handle without a source only carries the inline CSS.
		wp_register_style( 'sellaigo-menu', false, array(), SELLAIGO_VERSION );
		wp_enqueue_style( 'sellaigo-menu' );
		wp_add_inline_style( 'sellaigo-menu', $css );
	}

	public function action_links( $links ) {
		$url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'sellaigo-for-woocommerce' ) . '</a>' );
		return $links;
	}

	public function add_menu() {
		add_menu_page(
			__( 'SellAIGo', 'sellaigo-for-woocommerce' ),
			__( 'SellAIGo', 'sellaigo-for-woocommerce' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render_page' ),
			self::menu_icon(),
			58
		);
		// Re-title the auto-created first submenu to "Settings" with an icon
		// (same slug replaces the default "SellAIGo" entry).
		add_submenu_page(
			self::PAGE_SLUG,
			__( 'Settings', 'sellaigo-for-woocommerce' ),
			'<span class="dashicons dashicons-admin-generic" style="font-size:17px;width:17px;height:17px;vertical-align:-3px;"></span> ' . __( 'Settings', 'sellaigo-for-woocommerce' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Admin-menu icon as a base64 SVG data URI — the WordPress-recommended
	 * pattern: a single-colour square mark of filled paths, which WordPress and
	 * menu_icon_css() tint. A new logo only means a new assets/img/menu-icon.svg.
	 */
	private static function menu_icon() {
		$svg = (string) file_get_contents( SELLAIGO_DIR . 'assets/img/menu-icon.svg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file of this plugin, not a URL.
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the form add_menu_page() asks an SVG icon in.
	}

	/**
	 * Handle the settings form POST. Uses a manual save (not register_setting)
	 * so we can mask the secret and keep the old value when the field is blank.
	 */
	/**
	 * Validate an operator-supplied platform endpoint.
	 *
	 * Bearer tokens and OAuth credentials are sent to whatever this resolves
	 * to, so it must be a plain https origin. A non-https scheme would put the
	 * client secret on the wire in clear; a URL with credentials, a port, a
	 * path or a query is not an API origin and usually means someone is trying
	 * to steer the request somewhere it should not go.
	 *
	 * Returns the previous value when the input is unusable, so a typo cannot
	 * silently blank the connection.
	 *
	 * @param string $value    Submitted URL.
	 * @param string $fallback Currently stored value.
	 * @return string
	 */
	private static function clean_endpoint( $value, $fallback ) {
		$value = untrailingslashit( esc_url_raw( trim( (string) $value ) ) );
		if ( '' === $value ) {
			return '';
		}
		$parts = wp_parse_url( $value );
		if ( empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return (string) $fallback;
		}
		$host  = strtolower( $parts['host'] );
		$local = in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true );

		// http is tolerated only for local development.
		if ( 'https' !== $parts['scheme'] && ! ( 'http' === $parts['scheme'] && $local ) ) {
			return (string) $fallback;
		}
		// No embedded credentials.
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return (string) $fallback;
		}
		// Host only — the client appends its own paths.
		if ( ! empty( $parts['query'] ) || ! empty( $parts['fragment'] ) ) {
			return (string) $fallback;
		}
		return $value;
	}

	public function maybe_save() {
		if ( empty( $_POST['sellaigo_save'] ) ) {
			return;
		}
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		check_admin_referer( self::NONCE );

		$existing = $this->all();
		$raw      = isset( $_POST['sellaigo'] ) && is_array( $_POST['sellaigo'] ) ? wp_unslash( $_POST['sellaigo'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above

		$clean                          = array();
		$clean['active']                = empty( $raw['active'] ) ? 0 : 1;

		// The connection credentials are administrator-only.
		//
		// This screen is gated on `manage_woocommerce`, which a Shop Manager
		// has. The client secret is write-only in the form, but the ENDPOINT is
		// not: a Shop Manager could repoint `api_base` at a host they control
		// and press Verify, and the token mint would post this store's
		// client_id and client_secret straight to them. Steering where the
		// credentials are sent is as sensitive as reading them, so both are
		// held to `manage_options`; everything else on this screen stays
		// editable by a shop manager.
		if ( current_user_can( 'manage_options' ) ) {
			$clean['api_base']        = self::clean_endpoint( isset( $raw['api_base'] ) ? $raw['api_base'] : '', $existing['api_base'] );
			$clean['storefront_base'] = self::clean_endpoint( isset( $raw['storefront_base'] ) ? $raw['storefront_base'] : '', $existing['storefront_base'] );
			$clean['sid']             = sanitize_text_field( isset( $raw['sid'] ) ? $raw['sid'] : '' );
			$clean['client_id']       = sanitize_text_field( isset( $raw['client_id'] ) ? $raw['client_id'] : '' );
			// Secret is write-only in the UI: blank submit keeps the stored value.
			$secret_in                = isset( $raw['client_secret'] ) ? trim( $raw['client_secret'] ) : '';
			$clean['client_secret']   = ( '' === $secret_in ) ? $existing['client_secret'] : sanitize_text_field( $secret_in );
			// Write-only like the secret; a tick is the only way to remove it.
			$token_in                  = isset( $raw['storefront_token'] ) ? sanitize_text_field( trim( $raw['storefront_token'] ) ) : '';
			$clean['storefront_token'] = ( '' === $token_in ) ? $existing['storefront_token'] : $token_in;
			if ( ! empty( $raw['storefront_token_remove'] ) ) {
				$clean['storefront_token'] = '';
			}
		} else {
			$clean['api_base']        = $existing['api_base'];
			$clean['storefront_base'] = $existing['storefront_base'];
			$clean['sid']             = $existing['sid'];
			$clean['client_id']       = $existing['client_id'];
			$clean['client_secret']   = $existing['client_secret'];
			$clean['storefront_token'] = $existing['storefront_token'];
		}
		$clean['enable_orders']         = empty( $raw['enable_orders'] ) ? 0 : 1;
		$clean['enable_abandoned']      = empty( $raw['enable_abandoned'] ) ? 0 : 1;
		$clean['enable_analytics']      = empty( $raw['enable_analytics'] ) ? 0 : 1;
		$clean['enable_fraud']          = empty( $raw['enable_fraud'] ) ? 0 : 1;
		$fraud_action                   = isset( $raw['fraud_action'] ) ? sanitize_key( $raw['fraud_action'] ) : 'block';
		$clean['fraud_action']          = in_array( $fraud_action, array( 'block', 'hold', 'flag' ), true ) ? $fraud_action : 'block';
		$clean['courier_min_ratio']     = max( 0, min( 100, absint( isset( $raw['courier_min_ratio'] ) ? $raw['courier_min_ratio'] : 0 ) ) );
		$clean['courier_min_parcels']   = max( 1, absint( isset( $raw['courier_min_parcels'] ) ? $raw['courier_min_parcels'] : 3 ) );
		$clean['auto_courier_check']    = empty( $raw['auto_courier_check'] ) ? 0 : 1;
		$clean['dup_order_block']       = empty( $raw['dup_order_block'] ) ? 0 : 1;
		// 1 hour floor (0 would mean "block forever" once saved, which reads as
		// the toggle being broken); 168 = one week ceiling.
		$dup_hours                      = absint( isset( $raw['dup_order_window_hours'] ) ? $raw['dup_order_window_hours'] : 24 );
		$clean['dup_order_window_hours'] = max( 1, min( 168, $dup_hours ? $dup_hours : 24 ) );
		$clean['support_phone']         = sanitize_text_field( isset( $raw['support_phone'] ) ? $raw['support_phone'] : '' );
		$clean['support_whatsapp']      = sanitize_text_field( isset( $raw['support_whatsapp'] ) ? $raw['support_whatsapp'] : '' );
		$clean['support_messenger']     = esc_url_raw( isset( $raw['support_messenger'] ) ? trim( $raw['support_messenger'] ) : '' );
		foreach ( array( 'msg_courier', 'msg_fraud_contact', 'msg_fraud_velocity', 'msg_fraud_generic', 'msg_duplicate', 'msg_blocked', 'msg_help' ) as $mk ) {
			$clean[ $mk ] = isset( $raw[ $mk ] ) ? sanitize_textarea_field( $raw[ $mk ] ) : '';
		}
		$clean['enable_customer_sync']  = empty( $raw['enable_customer_sync'] ) ? 0 : 1;
		$cust_dir                       = isset( $raw['customer_sync_dir'] ) ? sanitize_key( $raw['customer_sync_dir'] ) : 'both';
		$clean['customer_sync_dir']     = in_array( $cust_dir, array( 'push', 'pull', 'both' ), true ) ? $cust_dir : 'both';
		$dir_wl = array( 'push', 'pull', 'both' );
		$dir_of = function ( $key, $fallback ) use ( $raw, $dir_wl ) {
			$v = isset( $raw[ $key ] ) ? sanitize_key( $raw[ $key ] ) : $fallback;
			return in_array( $v, $dir_wl, true ) ? $v : $fallback;
		};
		$clean['enable_category_sync']  = empty( $raw['enable_category_sync'] ) ? 0 : 1;
		$clean['category_sync_dir']     = $dir_of( 'category_sync_dir', 'push' );
		$clean['enable_brand_sync']     = empty( $raw['enable_brand_sync'] ) ? 0 : 1;
		$clean['brand_sync_dir']        = $dir_of( 'brand_sync_dir', 'push' );
		$clean['enable_product_sync']   = empty( $raw['enable_product_sync'] ) ? 0 : 1;
		$clean['product_sync_dir']      = $dir_of( 'product_sync_dir', 'both' );
		$clean['auto_sku']              = empty( $raw['auto_sku'] ) ? 0 : 1;
		// Mirror into the legacy bundled keys so any not-yet-updated reader (and
		// the migration guard in all()) still resolves a sane value.
		$clean['enable_catalog_sync']   = ( $clean['enable_category_sync'] || $clean['enable_brand_sync'] || $clean['enable_product_sync'] ) ? 1 : 0;
		$clean['catalog_sync_dir']      = $clean['category_sync_dir'];
		$clean['allow_status_writeback'] = empty( $raw['allow_status_writeback'] ) ? 0 : 1;
		$clean['debug_log']             = empty( $raw['debug_log'] ) ? 0 : 1;
		$content_ttl                    = absint( isset( $raw['content_cache_ttl'] ) ? $raw['content_cache_ttl'] : 60 );
		$clean['content_cache_ttl']     = max( 60, min( 3600, $content_ttl ? $content_ttl : 60 ) );
		$clean['abandoned_idle_min']    = max( 5, absint( isset( $raw['abandoned_idle_min'] ) ? $raw['abandoned_idle_min'] : 30 ) );

		$statuses = isset( $raw['order_statuses'] ) && is_array( $raw['order_statuses'] ) ? $raw['order_statuses'] : array();
		$clean['order_statuses'] = array_values( array_map( 'sanitize_key', $statuses ) );

		// Shipping-rate map: keep only "code => positive rate id" entries. When
		// the form doesn't post a map, preserve the stored one (so a map set by
		// a future UI / filter isn't wiped by an unrelated save).
		if ( isset( $raw['shipping_map'] ) && is_array( $raw['shipping_map'] ) ) {
			$clean['shipping_map'] = array();
			foreach ( $raw['shipping_map'] as $code => $rate_id ) {
				$rid = absint( $rate_id );
				if ( $rid > 0 ) {
					$clean['shipping_map'][ substr( sanitize_text_field( (string) $code ), 0, 64 ) ] = $rid;
				}
			}
		} else {
			$clean['shipping_map'] = isset( $existing['shipping_map'] ) && is_array( $existing['shipping_map'] ) ? $existing['shipping_map'] : array();
		}

		/**
		 * The settings about to be stored, after cleaning.
		 *
		 * @param array $clean    What will be stored.
		 * @param array $raw      What the form sent, unslashed and NOT cleaned.
		 * @param array $existing What is stored now.
		 */
		$clean = (array) apply_filters( 'sellaigo_clean_settings', $clean, $raw, $existing );

		// autoload=false: this option holds the OAuth client secret, and an
		// autoloaded option is read into memory on EVERY request, front end
		// included. Only the handful of paths that talk to the platform need it.
		update_option( SELLAIGO_OPTION, $clean, false );
		$this->cache = null;
		// Reset the cached token whenever credentials might have changed.
		delete_transient( SELLAIGO_TOKEN_TRANSIENT );
		// …and the cached platform reads, so a negative result cached during an
		// outage does not outlive the credentials the operator just corrected.
		$this->flush_page_cache();

		add_settings_error( 'sellaigo_connector', 'saved', __( 'Settings saved.', 'sellaigo-for-woocommerce' ), 'updated' );

		// Push the platform-side fraud layers (name/address/phone/IP) + arm the
		// master switch to match the local toggle. The platform is the source of
		// truth for these; the plugin dashboard just configures them.
		$this->push_platform_fraud( $clean );
	}

	/**
	 * Sync the fraud-prevention configuration to the platform via
	 * PUT /connect/fraud-config. The master switch mirrors the local
	 * `enable_fraud` toggle (so one action arms both the plugin's fraud-screen
	 * call AND the platform engine), and the layer settings come from the
	 * `sellaigo_fraud[...]` fields. No-op when the fraud card wasn't submitted or the
	 * store isn't connected. Never blocks the save — a failure just warns.
	 *
	 * @param array $clean the sanitized local settings just saved
	 */
	private function push_platform_fraud( $clean ) {
		$fraud  = isset( $_POST['sellaigo_fraud'] ) && is_array( $_POST['sellaigo_fraud'] ) ? wp_unslash( $_POST['sellaigo_fraud'] ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in maybe_save()
		$status = get_option( self::STATUS_OPTION, array() );

		if ( empty( $status['ok'] ) ) {
			if ( null !== $fraud ) {
				add_settings_error( 'sellaigo_connector', 'fraud_offline', __( 'Fraud layers not saved to the platform — connect the store first (Verify connection).', 'sellaigo-for-woocommerce' ), 'warning' );
			}
			return;
		}

		// The layer card is absent whenever the config read failed — but the
		// MASTER SWITCH was still on this submit, and it is the switch that arms
		// the platform's engine. Returning here left the local toggle reading ON
		// while the platform stayed off, which is the worst possible split:
		// the operator believes checkouts are screened and they are not.
		// Send `enabled` alone, and leave the layer fields untouched rather than
		// overwriting the platform's real values with defaults we never read.
		if ( null === $fraud ) {
			$res = SellAIGo_Plugin::instance()->api()->request(
				'PUT',
				'/connect/fraud-config',
				array( 'enabled' => (bool) $clean['enable_fraud'] )
			);
			if ( is_wp_error( $res ) ) {
				add_settings_error(
					'sellaigo_connector',
					'fraud_put',
					sprintf(
						/* translators: %s: error */
						__( 'The fraud master switch could not be sent to the platform: %s', 'sellaigo-for-woocommerce' ),
						$res->get_error_message()
					),
					'warning'
				);
			}
			return;
		}

		$phone_mode = isset( $fraud['phone_mode'] ) ? sanitize_key( $fraud['phone_mode'] ) : 'bd';
		if ( ! in_array( $phone_mode, array( 'bd', 'intl', 'off' ), true ) ) {
			$phone_mode = 'bd';
		}
		$payload = array(
			// One master: the local checkbox arms the platform engine too.
			'enabled'           => (bool) $clean['enable_fraud'],
			'phoneMode'         => $phone_mode,
			'nameValidation'    => ! empty( $fraud['name_validation'] ),
			'addressValidation' => ! empty( $fraud['address_validation'] ),
			'ipMaxAttempts'     => max( 1, min( 100, absint( isset( $fraud['ip_max_attempts'] ) ? $fraud['ip_max_attempts'] : 3 ) ) ),
			'ipWindowHours'     => max( 1, min( 168, absint( isset( $fraud['ip_window_hours'] ) ? $fraud['ip_window_hours'] : 24 ) ) ),
		);

		$res = SellAIGo_Plugin::instance()->api()->request( 'PUT', '/connect/fraud-config', $payload );
		if ( is_wp_error( $res ) ) {
			add_settings_error( 'sellaigo_connector', 'fraud_put', sprintf( /* translators: %s: error */ __( 'Fraud layers could not be saved to the platform: %s', 'sellaigo-for-woocommerce' ), $res->get_error_message() ), 'warning' );
		}
	}

	/**
	 * A platform GET whose answer is cached — including its failures.
	 *
	 * The settings screen used to make up to three uncached 20-second calls
	 * before emitting a single byte, so the one page an operator opens to
	 * diagnose an outage was the page the outage made unusable, and every
	 * reload paid the full cost again.
	 *
	 * The failure is cached too, deliberately: without that, a down platform
	 * costs a fresh 20s wait per call per reload. The key carries the api_base
	 * and store id, so pointing at a different store invalidates it for free.
	 *
	 * @param string $path     Admin API path.
	 * @param int    $ttl      Seconds to cache a successful answer.
	 * @param int    $fail_ttl Seconds to remember a failure.
	 * @return array|WP_Error
	 */
	private function flush_page_cache() {
		foreach ( array( '/connect/fraud-config', '/connect/shipping-rates', '/connect/ping' ) as $path ) {
			delete_transient( 'sellaigo_pg_' . md5( $this->get_api_base() . '|' . $this->get_sid() . '|' . $path ) );
		}
	}

	private function cached_get( $path, $ttl = 900, $fail_ttl = 60 ) {
		$key = 'sellaigo_pg_' . md5( $this->get_api_base() . '|' . $this->get_sid() . '|' . $path );
		$hit = get_transient( $key );
		if ( false !== $hit ) {
			return ( is_array( $hit ) && isset( $hit['__sellaigo_error'] ) )
				? new WP_Error( 'sellaigo_cached_error', (string) $hit['__sellaigo_error'] )
				: $hit;
		}
		// Shorter than the background timeout: a human is watching this render.
		$res = SellAIGo_Plugin::instance()->api()->get( $path, 8 );
		if ( is_wp_error( $res ) ) {
			set_transient( $key, array( '__sellaigo_error' => $res->get_error_message() ), $fail_ttl );
			return $res;
		}
		set_transient( $key, $res, $ttl );
		return $res;
	}

	/**
	 * Read the platform fraud config for the settings form.
	 *
	 * Three outcomes, kept distinct on purpose. Collapsing them all to null
	 * meant a store that WAS connected but whose fraud-config read failed was
	 * told "connect the store" — advice that is both wrong and unactionable —
	 * while the real error (a missing OAuth scope, most often) went unsaid.
	 *
	 * @param array $status Stored connection status.
	 * @return array{state:string,config:?array,message:string}
	 */
	private function load_platform_fraud( $status ) {
		if ( empty( $status['ok'] ) ) {
			return array( 'state' => 'disconnected', 'config' => null, 'message' => '' );
		}
		$res = $this->cached_get( '/connect/fraud-config' );
		if ( is_wp_error( $res ) ) {
			return array( 'state' => 'error', 'config' => null, 'message' => $res->get_error_message() );
		}
		if ( ! is_array( $res ) ) {
			return array( 'state' => 'error', 'config' => null, 'message' => __( 'The platform returned an unexpected response.', 'sellaigo-for-woocommerce' ) );
		}
		return array( 'state' => 'ok', 'config' => $res, 'message' => '' );
	}

	public function ajax_test_connection() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'sellaigo-for-woocommerce' ) ), 403 );
		}
		// Verify means "ask the platform now", so it must never be answered
		// from the render cache — and its result should refresh that cache.
		$this->flush_page_cache();
		$api    = SellAIGo_Plugin::instance()->api();
		$result = $api->get( '/connect/ping' );
		if ( is_wp_error( $result ) ) {
			update_option(
				self::STATUS_OPTION,
				array( 'ok' => 0, 'error' => $result->get_error_message(), 'time' => current_time( 'mysql' ) )
			);
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		$scopes = isset( $result['scopes'] ) && is_array( $result['scopes'] ) ? $result['scopes'] : array();
		$store  = isset( $result['store'] ) && is_array( $result['store'] ) ? $result['store'] : array();
		update_option(
			self::STATUS_OPTION,
			array(
				'ok'     => 1,
				'sid'    => isset( $result['sid'] ) ? $result['sid'] : '',
				'scopes' => $scopes,
				'store'  => $store,
				'time'   => current_time( 'mysql' ),
			)
		);
		$who = ! empty( $store['name'] ) ? $store['name'] : ( isset( $result['sid'] ) ? $result['sid'] : '?' );
		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: 1: store name, 2: number of permissions */
					__( 'Connected to "%1$s" — %2$d permissions granted. Reloading…', 'sellaigo-for-woocommerce' ),
					$who,
					count( $scopes )
				),
				'reload'  => true,
			)
		);
	}

	/** Group `resource.action` scopes into resource → [actions]. */
	private function group_scopes( $scopes ) {
		$groups = array();
		foreach ( (array) $scopes as $s ) {
			$s        = (string) $s;
			$parts    = explode( '.', $s, 2 );
			$resource = $parts[0];
			$action   = ( isset( $parts[1] ) && '' !== $parts[1] ) ? $parts[1] : $s;
			if ( ! isset( $groups[ $resource ] ) ) {
				$groups[ $resource ] = array();
			}
			if ( ! in_array( $action, $groups[ $resource ], true ) ) {
				$groups[ $resource ][] = $action;
			}
		}
		ksort( $groups );
		return $groups;
	}

	/**
	 * Backfill one entity type to the platform (the per-entity Sync buttons).
	 * Dispatches on the `entity` param: orders | products | customers |
	 * categories. Each is gated on its own enable-toggle.
	 */
	public function ajax_sync() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'sellaigo-for-woocommerce' ) ), 403 );
		}
		if ( ! $this->is_active() ) {
			wp_send_json_error( array( 'message' => __( 'Connection is paused. Activate it first.', 'sellaigo-for-woocommerce' ) ) );
		}

		$entity = isset( $_POST['entity'] ) ? sanitize_key( wp_unslash( $_POST['entity'] ) ) : 'orders';
		$plugin = SellAIGo_Plugin::instance();

		switch ( $entity ) {
			case 'products':
				if ( ! $this->get( 'enable_product_sync' ) ) {
					wp_send_json_error( array( 'message' => __( 'Product sync is turned off.', 'sellaigo-for-woocommerce' ) ) );
				}
				$count = $plugin->product_sync()->backfill( 200 );
				/* translators: %d: number of products queued. */
				$msg   = sprintf( _n( 'Queued %d product for sync.', 'Queued %d products for sync.', $count, 'sellaigo-for-woocommerce' ), $count );
				break;
			case 'customers':
				if ( ! $this->get( 'enable_customer_sync' ) ) {
					wp_send_json_error( array( 'message' => __( 'Customer sync is turned off.', 'sellaigo-for-woocommerce' ) ) );
				}
				$count = $plugin->customer_sync()->backfill( 500 );
				/* translators: %d: number of customers queued. */
				$msg   = sprintf( _n( 'Queued %d customer for sync.', 'Queued %d customers for sync.', $count, 'sellaigo-for-woocommerce' ), $count );
				break;
			case 'categories':
				if ( ! $this->get( 'enable_category_sync' ) ) {
					wp_send_json_error( array( 'message' => __( 'Category sync is turned off.', 'sellaigo-for-woocommerce' ) ) );
				}
				$count = $plugin->catalog_sync()->backfill_categories( 500 );
				/* translators: %d: number of categories queued. */
				$msg   = sprintf( _n( 'Queued %d category for sync.', 'Queued %d categories for sync.', $count, 'sellaigo-for-woocommerce' ), $count );
				break;
			case 'orders':
			default:
				if ( ! $this->get( 'enable_orders' ) ) {
					wp_send_json_error( array( 'message' => __( 'Order sync is turned off.', 'sellaigo-for-woocommerce' ) ) );
				}
				$count = $plugin->order_sync()->backfill( 100 );
				/* translators: %d: number of orders queued. */
				$msg   = sprintf( _n( 'Queued %d order for sync.', 'Queued %d orders for sync.', $count, 'sellaigo-for-woocommerce' ), $count );
				break;
		}
		wp_send_json_success( array( 'message' => $msg ) );
	}

	/**
	 * Data for the shipping-mapping card: the store's WooCommerce shipping
	 * methods (keyed by "<method_id>:<instance_id>" — the shipping line code)
	 * and the platform's shipping rates (fetched once, fail-soft).
	 *
	 * @return array{0:array<string,string>,1:array}
	 */
	private function shipping_map_data() {
		$methods = array();
		if ( class_exists( 'WC_Shipping_Zones' ) ) {
			$list = array();
			foreach ( WC_Shipping_Zones::get_zones() as $z ) {
				$list[] = array( 'name' => $z['zone_name'], 'methods' => $z['shipping_methods'] );
			}
			$rest = WC_Shipping_Zones::get_zone( 0 );
			if ( $rest ) {
				$list[] = array( 'name' => __( 'Rest of the World', 'sellaigo-for-woocommerce' ), 'methods' => $rest->get_shipping_methods() );
			}
			foreach ( $list as $z ) {
				foreach ( (array) $z['methods'] as $mobj ) {
					if ( ! is_object( $mobj ) || ! isset( $mobj->id ) ) {
						continue;
					}
					$key             = $mobj->id . ':' . $mobj->instance_id;
					$methods[ $key ] = $z['name'] . ' — ' . $mobj->get_title();
				}
			}
		}

		$rates = array();
		if ( $this->is_configured() ) {
			$res = $this->cached_get( '/connect/shipping-rates' );
			if ( ! is_wp_error( $res ) && isset( $res['rates'] ) && is_array( $res['rates'] ) ) {
				$rates = $res['rates'];
			}
		}
		return array( $methods, $rates );
	}

	/**
	 * The settings screen, as sections rather than one scroll.
	 *
	 * There are ~40 controls here spanning six unrelated jobs — credentials,
	 * what syncs, fraud rules, shopper-facing copy, shipping ids, diagnostics.
	 * As one column that is a wall: the thing you came for is never where you
	 * look, and it all reads as equally important. So the fields are grouped by
	 * the job they belong to and shown one group at a time, WordPress's own
	 * nav-tab idiom rather than a bespoke widget, so it reads as part of the
	 * admin instead of a plugin's private universe.
	 *
	 * THE ONE RULE THIS LAYOUT MUST NOT BREAK: every panel stays in the DOM.
	 * Tabs toggle visibility, nothing more. This is a single form that posts
	 * every field on every save, and an unchecked box posts nothing at all — if
	 * a hidden tab's inputs were actually absent, saving from any other tab
	 * would silently switch off everything you couldn't see. Rendering all of
	 * them is also why this degrades correctly: with JS off the tab strip never
	 * appears and the page is exactly the long form it was before.
	 */
	private function sections() {
		return array(
			'connection' => array( 'icon' => 'link',              'label' => __( 'Connection', 'sellaigo-for-woocommerce' ) ),
			'sync'       => array( 'icon' => 'arrows-clockwise',  'label' => __( 'Sync', 'sellaigo-for-woocommerce' ) ),
			'fraud'      => array( 'icon' => 'shield-check',      'label' => __( 'Fraud & courier', 'sellaigo-for-woocommerce' ) ),
			'messages'   => array( 'icon' => 'chats',             'label' => __( 'Checkout messages', 'sellaigo-for-woocommerce' ) ),
			'shipping'   => array( 'icon' => 'map-pin',           'label' => __( 'Shipping', 'sellaigo-for-woocommerce' ) ),
			'advanced'   => array( 'icon' => 'gear',              'label' => __( 'Advanced', 'sellaigo-for-woocommerce' ) ),
		);
	}


	public function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$s           = $this->all();
		$wc_statuses = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array();
		list( $ship_methods, $ship_rates ) = $this->shipping_map_data();

		$status = $this->status();
		// Back-fill the store profile for a connection that was verified before
		// the profile existed (its saved status has no `store`) — one ping, then
		// cached — so the store name/permissions show without a manual re-verify.
		if ( ! empty( $status['ok'] ) && empty( $status['store'] ) && $this->is_configured() ) {
			$ping = $this->cached_get( '/connect/ping' );
			if ( ! is_wp_error( $ping ) && isset( $ping['store'] ) && is_array( $ping['store'] ) ) {
				$status['store'] = $ping['store'];
				if ( isset( $ping['scopes'] ) && is_array( $ping['scopes'] ) ) {
					$status['scopes'] = $ping['scopes'];
				}
				update_option( self::STATUS_OPTION, $status );
			}
		}

		// Live platform fraud config (name/address/phone/IP layers) so the form
		// renders the real per-tenant values; null when disconnected.
		$fraud  = $this->load_platform_fraud( $status );
		$active = $this->is_active();
		$k      = $this->stats();
		$sections = $this->sections();
		?>
		<div class="wrap sellaigo sellaigo-app">
			<?php
			/*
			 * wp-admin needs an <h1> in `.wrap` — it is where it splices admin
			 * notices in, and a screen with no level-one heading is a real
			 * navigation failure for a screen-reader user. The app bar carries
			 * the visible identity, so this one is for those two jobs only.
			 */
			?>
			<h1 class="screen-reader-text"><?php esc_html_e( 'SellAIGo settings', 'sellaigo-for-woocommerce' ); ?></h1>
			<?php settings_errors( 'sellaigo_connector' ); ?>

			<?php SellAIGo_Admin_Shell::unsaved_bar(); ?>
			<?php
			SellAIGo_Admin_Shell::app_bar( array(
				'name'   => __( 'SellAIGo', 'sellaigo-for-woocommerce' ),
				'verify' => true,
				'sync'   => array(
					'orders'     => __( 'Orders', 'sellaigo-for-woocommerce' ),
					'products'   => __( 'Products', 'sellaigo-for-woocommerce' ),
					'customers'  => __( 'Customers', 'sellaigo-for-woocommerce' ),
					'categories' => __( 'Categories', 'sellaigo-for-woocommerce' ),
				),
			) + SellAIGo_Admin_Shell::state( $this ) );
			?>

			<div class="sellaigo-body">
				<aside class="sellaigo-side">
					<?php
					SellAIGo_Admin_Shell::settings_nav( $sections );
					SellAIGo_Admin_Shell::screen_links( SellAIGo_Admin_Shell::other_screens( self::PAGE_SLUG ) );
					?>
				</aside>

				<main class="sellaigo-main">
					<section class="sellaigo-overview">
						<?php
						if ( ! empty( $status['ok'] ) ) {
							$store = isset( $status['store'] ) && is_array( $status['store'] ) ? $status['store'] : array();
							$sid   = isset( $status['sid'] ) ? $status['sid'] : '';
							SellAIGo_Admin_Shell::store_bar(
								! empty( $store['name'] ) ? $store['name'] : $sid,
								$this->store_meta( $store )
							);
						}

						SellAIGo_Admin_Shell::stats( $this->stat_cards( $k ) );

						$scopes = isset( $status['scopes'] ) && is_array( $status['scopes'] ) ? $status['scopes'] : array();
						SellAIGo_Admin_Shell::disclosures(
							$this->setup_steps( $s, $status, $ship_methods ),
							count( $scopes ),
							$this->group_scopes( $scopes )
						);
						?>
					</section>

					<form method="post" action="" id="sellaigo-settings-form">
						<?php wp_nonce_field( self::NONCE ); ?>

						<div class="sellaigo-panels">
							<?php
							SellAIGo_Settings_Fields::render_all( array(
								'settings'     => $s,
								'wc_statuses'  => $wc_statuses,
								'fraud'        => $fraud,
								'ship_methods' => $ship_methods,
								'ship_rates'   => $ship_rates,
							) );
							?>
						</div>

						<div class="sellaigo-savebar">
							<button type="submit" id="sellaigo-save" name="sellaigo_save" value="1" class="sellaigo-btn sellaigo-btn--primary"><?php esc_html_e( 'Save', 'sellaigo-for-woocommerce' ); ?></button>
							<?php echo SellAIGo_Settings_Fields::hint( __( 'Save first, then use Verify / Sync now above.', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in hint(). ?>
						</div>
					</form>

					<?php SellAIGo_Admin_Shell::main_links( SellAIGo_Admin_Shell::other_screens( self::PAGE_SLUG ) ); ?>
					<?php SellAIGo_Admin_Shell::footer( SELLAIGO_VERSION ); ?>
				</main>
			</div>
		</div>
		<?php
		$this->render_page_script();
	}

	/**
	 * The store strip's rows, minus the ones this platform did not send.
	 *
	 * Deliberately does NOT include the last-verified time. It is already the
	 * second half of the app bar's connection tooltip, and a fifth row wrapped
	 * this strip onto a second line at every width it was drawn for.
	 */
	private function store_meta( array $store ) {
		$candidates = array(
			array( 'icon' => 'phone',           'label' => __( 'Contact', 'sellaigo-for-woocommerce' ),  'value' => isset( $store['contactPhone'] ) ? $store['contactPhone'] : '' ),
			array( 'icon' => 'envelope-simple', 'label' => __( 'Email', 'sellaigo-for-woocommerce' ),    'value' => isset( $store['email'] ) ? $store['email'] : '' ),
			array( 'icon' => 'globe',           'label' => __( 'Domain', 'sellaigo-for-woocommerce' ),   'value' => isset( $store['domain'] ) ? $store['domain'] : '' ),
			array(
				'icon'  => 'coins',
				'label' => __( 'Currency · Country', 'sellaigo-for-woocommerce' ),
				'value' => trim( ( isset( $store['currency'] ) ? $store['currency'] : '' ) . ' · ' . ( isset( $store['country'] ) ? $store['country'] : '' ), ' ·' ),
			),
		);

		$rows = array();
		foreach ( $candidates as $row ) {
			if ( '' !== trim( (string) $row['value'] ) ) {
				$rows[] = $row;
			}
		}
		return $rows;
	}

	/** The six figures, in the order the design puts them. */
	private function stat_cards( array $k ) {
		return array(
			array( 'icon' => 'shopping-cart',        'label' => __( 'Orders', 'sellaigo-for-woocommerce' ),    'value' => number_format_i18n( $k['orders_synced'] ), 'sub' => __( 'Orders synced', 'sellaigo-for-woocommerce' ), 'tone' => '' ),
			array( 'icon' => 'arrows-clockwise',     'label' => __( 'Queue', 'sellaigo-for-woocommerce' ),     'value' => $this->kpi_num( $k['queue'] ),  'sub' => __( 'In queue — awaiting push', 'sellaigo-for-woocommerce' ), 'tone' => $k['queue'] > 0 ? 'is-warn' : '' ),
			array(
				'icon'  => 'warning-circle',
				'label' => __( 'Failed', 'sellaigo-for-woocommerce' ),
				'value' => $this->kpi_num( $k['failed'] ),
				// Counts orders that exhausted their retries — they are NOT
				// still retrying, and saying so was the reason a merchant could
				// watch this tile read zero-and-fine while orders quietly
				// stopped syncing.
				'sub'   => sprintf(
					/* translators: %d: the retry limit. */
					__( 'Gave up after %d attempts', 'sellaigo-for-woocommerce' ),
					(int) SellAIGo_Order_Sync::MAX_ATTEMPTS
				),
				'tone'  => $k['failed'] > 0 ? 'is-err' : '',
			),
			array( 'icon' => 'shopping-cart-simple', 'label' => __( 'Carts', 'sellaigo-for-woocommerce' ),     'value' => number_format_i18n( $k['abandoned'] ), 'sub' => __( 'Abandoned carts pushed', 'sellaigo-for-woocommerce' ), 'tone' => '' ),
			array( 'icon' => 'bag',                  'label' => __( 'Products', 'sellaigo-for-woocommerce' ),  'value' => number_format_i18n( $k['products'] ),  'sub' => __( 'Products synced', 'sellaigo-for-woocommerce' ), 'tone' => '' ),
			array( 'icon' => 'users',                'label' => __( 'Customers', 'sellaigo-for-woocommerce' ), 'value' => number_format_i18n( $k['customers'] ), 'sub' => __( 'Customers synced', 'sellaigo-for-woocommerce' ), 'tone' => '' ),
		);
	}

	/**
	 * The setup guide, with each step's "done" derived from the real settings
	 * rather than remembered in an option.
	 *
	 * Deriving it is the whole point: a stored checklist goes stale the moment
	 * someone clears a credential, and then the guide cheerfully reports a
	 * finished setup for a store that is not syncing.
	 */
	private function setup_steps( array $s, array $status, array $ship_methods ) {
		$mapped = true;
		if ( $ship_methods ) {
			$map = (array) $s['shipping_map'];
			foreach ( array_keys( $ship_methods ) as $method ) {
				if ( empty( $map[ $method ] ) ) {
					$mapped = false;
					break;
				}
			}
		}

		return array(
			array(
				'label' => __( 'Add credentials', 'sellaigo-for-woocommerce' ),
				'done'  => '' !== $s['api_base'] && '' !== $s['client_id'] && '' !== $s['sid'],
				'tab'   => 'connection',
			),
			array(
				'label' => __( 'Verify connection', 'sellaigo-for-woocommerce' ),
				'done'  => ! empty( $status['ok'] ),
				// Not a place you can navigate to — it is the button in the bar.
				'tab'   => '',
			),
			array(
				'label' => __( 'Choose what to sync', 'sellaigo-for-woocommerce' ),
				'done'  => ! empty( $s['enable_orders'] ) || ! empty( $s['enable_abandoned'] ),
				'tab'   => 'sync',
			),
			array(
				'label' => __( 'Turn on fraud screening', 'sellaigo-for-woocommerce' ),
				'done'  => ! empty( $s['enable_fraud'] ),
				'tab'   => 'fraud',
			),
			array(
				'label' => __( 'Map shipping', 'sellaigo-for-woocommerce' ),
				'done'  => $mapped,
				'tab'   => 'shipping',
			),
		);
	}

	/**
	 * The screen's behaviour. Small jobs, no framework:
	 * tab switching, search, dependent-field dimming, the unsaved bar, and the
	 * pre-existing Verify / Sync calls.
	 *
	 * Printed inline rather than enqueued because it is single-screen and needs
	 * a nonce and several translated strings interpolated into it.
	 *
	 * EVERY PROGRESSIVE-ENHANCEMENT DECISION HERE POINTS THE SAME WAY: nothing
	 * below is required to use the page. Panels are hidden by this script and
	 * by nothing else, so a blocked or broken script leaves all six visible,
	 * each under its own heading, with one Save at the bottom that still works.
	 */
	private function render_page_script() {
		$default = key( $this->sections() );
		SellAIGo_Admin_Shell::enqueue_script(
			'admin-settings',
			'SellAIGoSettings',
			array(
				'defaultTab' => $default,
				'noMatch' => __( 'No matches', 'sellaigo-for-woocommerce' ),
				'nonce' => wp_create_nonce( self::NONCE ),
				'failed' => __( 'Request failed', 'sellaigo-for-woocommerce' ),
				'verifying' => __( 'Verifying…', 'sellaigo-for-woocommerce' ),
				'queueing' => __( 'Queueing…', 'sellaigo-for-woocommerce' ),
			)
		);
	}
}
