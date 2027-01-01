<?php
/**
 * Plugin Name:          SellAIGo for WooCommerce
 * Plugin URI:           https://github.com/allvee/aisooq-wp-connector
 * Description:          Connects your WooCommerce store to your SellAIGo account: orders, unfinished carts, customers, products and analytics in one place, plus checkout checks that stop fake and repeat orders.
 * Version:              3.0.2
 * Requires at least:    6.2
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               SellAIGo
 * Author URI:           https://sellaigo.com
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          sellaigo-for-woocommerce
 * Domain Path:          /languages
 * WC requires at least: 7.1
 * WC tested up to:      11.4
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

// Two copies of this plugin (the directory one and the older GitHub one) hold
// the same classes. The second to load stops here instead of ending in a fatal.
if ( defined( 'SELLAIGO_VERSION' ) ) {
	return;
}

define( 'SELLAIGO_VERSION', '3.0.2' );
define( 'SELLAIGO_FILE', __FILE__ );
define( 'SELLAIGO_DIR', plugin_dir_path( __FILE__ ) );
define( 'SELLAIGO_URL', plugin_dir_url( __FILE__ ) );
define( 'SELLAIGO_BASENAME', plugin_basename( __FILE__ ) );

// Shared identifiers used across the plugin.
define( 'SELLAIGO_OPTION', 'sellaigo_settings' );
define( 'SELLAIGO_TOKEN_TRANSIENT', 'sellaigo_token' );
define( 'SELLAIGO_AS_GROUP', 'sellaigo-for-woocommerce' );
define( 'SELLAIGO_SYNC_ACTION', 'sellaigo_sync_order' );
define( 'SELLAIGO_ABANDONED_CRON', 'sellaigo_abandoned_sweep' );
define( 'SELLAIGO_ABANDONED_PUSH_ACTION', 'sellaigo_abandoned_push' );
define( 'SELLAIGO_POLL_CRON', 'sellaigo_status_poll' );
define( 'SELLAIGO_CUSTOMER_SYNC_ACTION', 'sellaigo_sync_customer' );
define( 'SELLAIGO_CUSTOMER_PULL_CRON', 'sellaigo_customer_pull' );
define( 'SELLAIGO_TERM_SYNC_ACTION', 'sellaigo_sync_term' );
define( 'SELLAIGO_PRODUCT_SYNC_ACTION', 'sellaigo_sync_product' );
define( 'SELLAIGO_CATALOG_PULL_CRON', 'sellaigo_catalog_pull' );
define( 'SELLAIGO_PRODUCT_DELETE_ACTION', 'sellaigo_delete_product' );
define( 'SELLAIGO_BLOCK_GC_CRON', 'sellaigo_block_gc' );

// Order meta keys.
define( 'SELLAIGO_META_ID', '_sellaigo_order_id' );
define( 'SELLAIGO_META_HASH', '_sellaigo_sync_hash' );
define( 'SELLAIGO_META_SYNCED_AT', '_sellaigo_synced_at' );
define( 'SELLAIGO_META_ATTEMPTS', '_sellaigo_sync_attempts' );
define( 'SELLAIGO_META_PIXEL_SENT', '_sellaigo_purchase_pixel_sent' );
// Counts consecutive rate-limit deferrals. Separate from SELLAIGO_META_ATTEMPTS
// because a 429 is not a fault of the order — but it still needs a ceiling, or
// a permanently throttled platform re-queues every order forever.
define( 'SELLAIGO_META_RATE_DEFERRALS', '_sellaigo_rate_deferrals' );
// Why the last push failed, and when. Without these an order that exhausted its
// retries showed up as a number on a dashboard with no way to learn anything
// about it — see SellAIGo_Failed_Admin.
define( 'SELLAIGO_META_ERROR', '_sellaigo_sync_error' );
define( 'SELLAIGO_META_ERROR_CODE', '_sellaigo_sync_error_code' );
define( 'SELLAIGO_META_LAST_TRY', '_sellaigo_last_attempt_at' );

// Before anything that paints. The three screens printing their own inline
// <style> each require this themselves as well, because they must not depend on
// load order — but a fourth caller that forgot would fatal, and a class
// reachable only through its consumers is one missed `git add` from never
// shipping at all. require_once makes the belt and the braces free.
require_once SELLAIGO_DIR . 'includes/class-sellaigo-compat.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-palette.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-icons.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-logger.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-admin-shell.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-settings-fields.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-settings.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-api-client.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-attribution.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-order-mapper.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-order-sync.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-abandoned-sync.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-order-courier.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-abandoned-admin.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-block-beacon.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-analytics.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-fraud.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-customer-sync.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-seo.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-catalog-sync.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-product-sync.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-seo-sync.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-status-poller.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-orders-column.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-products-column.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-blocklist.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-blocklist-admin.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-failed-admin.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-privacy.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-content-cache.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-content.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-districts.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-form-fields.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-order-form-options.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-offers.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-order-builder.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-parcel-options.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-sms.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-order-confirm.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-order-form.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-order-form-admin.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-parcels.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-parcels-admin.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-sms-admin.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-sheet.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-sheet-admin.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-install.php';
require_once SELLAIGO_DIR . 'includes/class-sellaigo-plugin.php';

// github-build:start
// Only in the zip published on GitHub, for shops that installed it from there
// before the plugin was in the WordPress.org directory. bin/build-zip.sh takes
// this block and the updater out of the directory zip, where WordPress itself
// loads translations and delivers updates.
require_once SELLAIGO_DIR . 'includes/class-sellaigo-updater.php';
add_action(
	'init',
	function () {
		load_plugin_textdomain( 'sellaigo-for-woocommerce', false, dirname( SELLAIGO_BASENAME ) . '/languages' );
	}
);
// Outside the WooCommerce gate below: a store that switched WooCommerce off to
// debug something must still be offered security fixes.
add_action( 'plugins_loaded', array( 'SellAIGo_Updater', 'boot' ), 5 );
// github-build:end

register_activation_hook( __FILE__, array( 'SellAIGo_Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'SellAIGo_Install', 'deactivate' ) );

// Custom cron cadences must be available on every request (wp-cron included),
// independent of whether the full plugin boots — register globally.
add_filter( 'cron_schedules', array( 'SellAIGo_Install', 'cron_schedules' ) );

/**
 * Boot the plugin once WooCommerce is loaded. If WooCommerce is absent we show
 * an admin notice and stay dormant — every flow here is WooCommerce-specific.
 */
add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			SellAIGo_Compat::notice( __( 'SellAIGo for WooCommerce needs WooCommerce to be installed and active.', 'sellaigo-for-woocommerce' ) );
			return;
		}
		if ( SellAIGo_Compat::old_copy_active() ) {
			SellAIGo_Compat::notice( __( 'SellAIGo for WooCommerce is waiting: the older SellAIGo Connector is still active. Deactivate the older plugin and this one takes over its settings, block list and records.', 'sellaigo-for-woocommerce' ) );
			return;
		}
		SellAIGo_Compat::register();
		// Self-heal DB table + crons after an update-in-place (the activation
		// hook doesn't fire when plugin files are replaced).
		SellAIGo_Install::maybe_upgrade();
		SellAIGo_Plugin::instance()->init();
	},
	20
);

// Declare HPOS (High-Performance Order Storage) compatibility.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);
