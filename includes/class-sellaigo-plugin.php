<?php
/**
 * Orchestrator: wires the components and registers their hooks. One singleton,
 * constructed on `plugins_loaded` once WooCommerce is present.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Plugin {

	/** @var SellAIGo_Plugin|null */
	private static $instance = null;

	private $initialized = false;

	/** @var SellAIGo_Settings */
	private $settings;
	/** @var SellAIGo_Logger */
	private $logger;
	/** @var SellAIGo_Api_Client */
	private $api;
	/** @var SellAIGo_Attribution */
	private $attribution;
	/** @var SellAIGo_Order_Sync */
	private $order_sync;
	/** @var SellAIGo_Abandoned_Sync */
	private $abandoned_sync;
	/** @var SellAIGo_Order_Courier */
	private $order_courier;
	/** @var SellAIGo_Abandoned_Admin */
	private $abandoned_admin;
	/** @var SellAIGo_Block_Beacon */
	private $block_beacon;
	/** @var SellAIGo_Analytics */
	private $analytics;
	/** @var SellAIGo_Fraud */
	private $fraud;
	/** @var SellAIGo_Customer_Sync */
	private $customer_sync;
	/** @var SellAIGo_Catalog_Sync */
	private $catalog_sync;
	/** @var SellAIGo_Product_Sync */
	private $product_sync;
	/** @var SellAIGo_Seo_Sync */
	private $seo_sync;
	/** @var SellAIGo_Status_Poller */
	private $poller;
	/** @var SellAIGo_Privacy */
	private $privacy;
	/** @var SellAIGo_Blocklist */
	private $blocklist;
	/** @var SellAIGo_Blocklist_Admin */
	private $blocklist_admin;
	/** @var SellAIGo_Failed_Admin */
	private $failed_admin;

	private $orders_column;

	private $products_column;

	/** @var SellAIGo_Content */
	private $content;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function init() {
		if ( $this->initialized ) {
			return;
		}
		$this->initialized = true;

		$this->settings       = new SellAIGo_Settings();
		$this->logger         = new SellAIGo_Logger( $this->settings );
		$this->api            = new SellAIGo_Api_Client( $this->settings, $this->logger );
		$this->attribution    = new SellAIGo_Attribution( $this->settings, $this->logger );
		$this->order_sync     = new SellAIGo_Order_Sync( $this->settings, $this->api, $this->logger );
		$this->abandoned_sync  = new SellAIGo_Abandoned_Sync( $this->settings, $this->api, $this->logger );
		$this->order_courier   = new SellAIGo_Order_Courier( $this->settings, $this->api, $this->logger );
		$this->abandoned_admin = new SellAIGo_Abandoned_Admin( $this->settings, $this->abandoned_sync, $this->logger );
		$this->block_beacon    = new SellAIGo_Block_Beacon( $this->settings, $this->abandoned_sync, $this->logger );
		$this->analytics      = new SellAIGo_Analytics( $this->settings, $this->api, $this->logger );
		$this->fraud          = new SellAIGo_Fraud( $this->settings, $this->api, $this->logger );
		$this->customer_sync  = new SellAIGo_Customer_Sync( $this->settings, $this->api, $this->logger );
		$this->catalog_sync   = new SellAIGo_Catalog_Sync( $this->settings, $this->api, $this->logger );
		$this->product_sync   = new SellAIGo_Product_Sync( $this->settings, $this->api, $this->logger );
		$this->seo_sync       = new SellAIGo_Seo_Sync( $this->settings, $this->api, $this->logger );
		$this->poller         = new SellAIGo_Status_Poller( $this->settings, $this->api, $this->logger );
		$this->privacy        = new SellAIGo_Privacy();
		$this->blocklist       = new SellAIGo_Blocklist();
		$this->blocklist_admin = new SellAIGo_Blocklist_Admin( $this->logger, $this->settings );
		$this->failed_admin    = new SellAIGo_Failed_Admin( $this->settings, $this->order_sync, $this->logger );
		$this->orders_column  = new SellAIGo_Orders_Column( $this->settings, $this->logger );
		$this->products_column = new SellAIGo_Products_Column( $this->settings, $this->logger );

		// The settings screen (with Verify / Activate / Sync) is ALWAYS wired so
		// the operator can re-activate a paused connection. The sync/ingest
		// components only hook when the connection is Active — flipping the
		// master switch off fully pauses order/abandoned/analytics/fraud/poll.
		$this->settings->register();
		// Content shortcodes only read, so the pause switch leaves them alone: a
		// paused sync must not turn a published page into raw shortcode text.
		$this->content = new SellAIGo_Content( new SellAIGo_Content_Cache( $this->settings, $this->api ) );
		$this->content->register();
		add_action( 'admin_notices', array( 'SellAIGo_Install', 'admin_notices' ) );
		// Registered unconditionally: a data-subject request must be honourable
		// even while the connection is paused — the captured PII is still here.
		$this->privacy->register();
		// Always registered. The block list is LOCAL and still refuses
		// checkouts while the connection is paused, so it must stay visible and
		// manageable — a list you cannot see is worse than no list.
		$this->blocklist->register();
		$this->blocklist_admin->register();
		// Always registered. An order that gave up is still stranded while the
		// connection is paused, and that is exactly when an operator comes
		// looking — the screen itself refuses to retry until it is active.
		$this->failed_admin->register();
		// The abandoned-carts worklist + Resync screen is ALWAYS registered so the
		// operator can review captured carts even while the connection is paused
		// (Resync itself is gated on an active connection inside the handler).
		$this->abandoned_admin->register();
		$this->order_courier->register();

		$this->register_selling_tools();

		if ( $this->settings->is_active() ) {
			// Attribution was constructed but never registered, so its
			// enqueue + checkout-snapshot hooks never bound and every order
			// synced with empty UTM/click-id attribution.
			$this->attribution->register();
			$this->order_sync->register();
			$this->abandoned_sync->register();
			$this->block_beacon->register();
			$this->analytics->register();
			$this->fraud->register();
			$this->customer_sync->register();
			$this->catalog_sync->register();
			$this->product_sync->register();
			$this->seo_sync->register();
			$this->poller->register();
			$this->orders_column->register();
			$this->products_column->register();
		}

		// Self-heal cron schedules after a plugin update (activation may not run).
		SellAIGo_Install::schedule_crons();
	}

	/**
	 * The order form, parcels, texts and the sheet.
	 *
	 * Registered whether or not the connection is active: each is off until
	 * switched on, the form and the sheet need no connection at all, and the
	 * rest ask for it themselves and say so when it is missing.
	 */
	private function register_selling_tools() {
		$sms     = new SellAIGo_Sms( $this->settings, $this->api );
		$confirm = new SellAIGo_Order_Confirm( $this->settings, $this->api, $sms );
		$parcels = new SellAIGo_Parcels( $this->settings, $this->api, $this->order_sync, $this->logger );
		$sheet   = new SellAIGo_Sheet( $this->logger );
		$parts   = array(
			$sms,
			$confirm,
			$parcels,
			$sheet,
			new SellAIGo_Offers(),
			new SellAIGo_Order_Form( new SellAIGo_Order_Builder(), $this->fraud, $confirm, $this->logger ),
			new SellAIGo_Order_Form_Admin( $this->settings, $sms ),
			new SellAIGo_Parcels_Admin( $this->settings, $parcels, $sms ),
			new SellAIGo_Sms_Admin( $this->settings, $sms ),
			new SellAIGo_Sheet_Admin( $this->settings, $sheet ),
		);
		foreach ( $parts as $part ) {
			$part->register();
		}
	}

	/** @return SellAIGo_Api_Client */
	public function api() {
		return $this->api;
	}

	/** @return SellAIGo_Settings */
	public function settings() {
		return $this->settings;
	}

	/** @return SellAIGo_Order_Courier */
	public function order_courier() {
		return $this->order_courier;
	}

	/** @return SellAIGo_Order_Sync */
	public function order_sync() {
		return $this->order_sync;
	}

	/** @return SellAIGo_Product_Sync */
	public function product_sync() {
		return $this->product_sync;
	}

	/** @return SellAIGo_Customer_Sync */
	public function customer_sync() {
		return $this->customer_sync;
	}

	/** @return SellAIGo_Catalog_Sync */
	public function catalog_sync() {
		return $this->catalog_sync;
	}
}
