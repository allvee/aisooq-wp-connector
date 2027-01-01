<?php
/**
 * Activation / deactivation: the abandoned-cart capture table and the two
 * WP-Cron schedules (abandoned sweep, status poll).
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Install {

	/** Register custom cron cadences. Hooked on `cron_schedules` globally. */
	public static function cron_schedules( $schedules ) {
		if ( ! isset( $schedules['sellaigo_10min'] ) ) {
			$schedules['sellaigo_10min'] = array(
				'interval' => 10 * MINUTE_IN_SECONDS,
				'display'  => __( 'Every 10 minutes (SellAIGo)', 'sellaigo-for-woocommerce' ),
			);
		}
		if ( ! isset( $schedules['sellaigo_15min'] ) ) {
			$schedules['sellaigo_15min'] = array(
				'interval' => 15 * MINUTE_IN_SECONDS,
				'display'  => __( 'Every 15 minutes (SellAIGo)', 'sellaigo-for-woocommerce' ),
			);
		}
		return $schedules;
	}

	public static function activate() {
		// The 2.x copy is still running on this data. Leave everything in place;
		// maybe_upgrade() takes it over once that copy is deactivated.
		if ( SellAIGo_Compat::old_copy_active() ) {
			return;
		}
		self::migrate_legacy();
		self::create_table();
		self::schedule_crons();
		// Drop any cached access token so the next request re-mints with the
		// current scope logic (an old token may carry a stale narrow scope).
		delete_transient( SELLAIGO_TOKEN_TRANSIENT );
		update_option( 'sellaigo_version', SELLAIGO_VERSION, false );
	}

	/**
	 * Carry a shop over from this plugin's earlier name (AI Sooq, versions
	 * 2.x: `aisooq_*` options and tables, `_aisooq_*` meta).
	 *
	 * Copies the options, RENAMES the three tables and RE-KEYS our meta in
	 * every meta store (posts / products, users, terms, HPOS order meta), so
	 * settings, the block list, captured carts and each order's link to
	 * SellAIGo survive the update.
	 *
	 * Runs on activation and on every version change; each step is guarded, so
	 * a re-run is a cheap no-op.
	 */
	private static function migrate_legacy() {
		global $wpdb;

		// 1. Options. An old value is taken only while there is none under the
		//    current name, so a re-run can't undo a later change.
		foreach ( self::LEGACY_OPTIONS as $key ) {
			$val = get_option( 'aisooq_' . $key, null );
			if ( null === $val || false !== get_option( 'sellaigo_' . $key, false ) ) {
				continue;
			}
			if ( 'settings' === $key && is_array( $val ) ) {
				// Under the old name an unsaved message was a Bangla one. A new
				// shop now starts from its own language, so the shops that have
				// been showing the Bangla ones keep them.
				// Blank addresses meant "not set" then; they must not turn into
				// SellAIGo's own, which are the new default.
				$val = array_merge( SellAIGo_Settings::bangla_messages(), array( 'api_base' => '', 'storefront_base' => '' ), $val );
			}
			update_option( 'sellaigo_' . $key, $val, false );
		}

		// 2. Tables, with their rows. Each at most once: the new name must be free.
		foreach ( self::TABLES as $suffix ) {
			$old = $wpdb->prefix . 'aisooq_' . $suffix;
			$new = $wpdb->prefix . 'sellaigo_' . $suffix;
			if ( self::table_exists( $old ) && ! self::table_exists( $new ) ) {
				$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $old, $new ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a schema change has no API and nothing to cache.
			}
		}

		// 3. Meta, by exact key: only what this plugin has written. An IN() list
		//    uses the meta_key index, so a big shop does not pay a table scan.
		$keys = self::owned_meta_keys();
		$case = '';
		$args = array();
		$old  = array();
		foreach ( $keys as $key ) {
			$from   = '_aisooq_' . substr( $key, strlen( '_sellaigo_' ) );
			$old[]  = $from;
			$args[] = $from;
			$args[] = $key;
			$case  .= ' WHEN %s THEN %s';
		}
		$in     = implode( ', ', array_fill( 0, count( $old ), '%s' ) );
		$stores = array( $wpdb->postmeta, $wpdb->usermeta, $wpdb->termmeta );
		$hpos   = $wpdb->prefix . 'wc_orders_meta';
		if ( self::table_exists( $hpos ) ) {
			$stores[] = $hpos;
		}
		foreach ( $stores as $store ) {
			// phpcs:disable WordPress.DB -- $case and $in hold placeholders only; every value goes through prepare().
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET meta_key = CASE meta_key{$case} ELSE meta_key END WHERE meta_key IN ({$in})",
					array_merge( array( $store ), $args, $old )
				)
			);
			// phpcs:enable
		}

		// 4. The old access token and schedules. schedule_crons() sets up the
		//    current ones.
		delete_transient( 'aisooq_token' );
		foreach ( self::LEGACY_CRONS as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
		delete_option( 'aisooq_version' );
	}

	/** Options carried over from the earlier name, without their prefix. */
	const LEGACY_OPTIONS = array(
		'settings',
		'status',
		'poll_cursor',
		'customer_cursor',
		'prod_pull_cursor',
		'redirect_cursor',
		'redirect_push_hashes',
		'redirects',
		'robots_disallow',
		'content_gen',
	);

	/** Our tables, without the prefix. */
	const TABLES = array( 'abandoned_carts', 'blocklist', 'block_log' );

	const LEGACY_CRONS = array(
		'aisooq_abandoned_sweep',
		'aisooq_status_poll',
		'aisooq_customer_pull',
		'aisooq_catalog_pull',
		'aisooq_block_gc',
	);

	/** @param string $table Full table name. */
	private static function table_exists( $table ) {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- asked during install only.
	}

	/**
	 * Every meta key this plugin has ever written, on the current `_sellaigo_`
	 * namespace. Used to re-key a 2.x install exactly.
	 *
	 * @return string[]
	 */
	private static function owned_meta_keys() {
		return array(
			'_sellaigo_attribution',
			'_sellaigo_cart_fingerprint',
			'_sellaigo_confirm_state',
			'_sellaigo_courier_checked_at',
			'_sellaigo_courier_json',
			'_sellaigo_courier_parcels',
			'_sellaigo_courier_phone',
			'_sellaigo_courier_ratio',
			'_sellaigo_cust_hash',
			'_sellaigo_cust_platform_updated',
			'_sellaigo_cust_synced_at',
			'_sellaigo_form_offer',
			'_sellaigo_fraud_flagged',
			'_sellaigo_fraud_layer',
			'_sellaigo_fraud_reason',
			'_sellaigo_last_attempt_at',
			'_sellaigo_order_id',
			'_sellaigo_parcel',
			'_sellaigo_platform_customer_id',
			'_sellaigo_platform_id',
			'_sellaigo_prod_hash',
			'_sellaigo_prod_platform_updated',
			'_sellaigo_prod_rate_deferrals',
			'_sellaigo_purchase_pixel_sent',
			'_sellaigo_rate_deferrals',
			'_sellaigo_sync_attempts',
			'_sellaigo_sync_error',
			'_sellaigo_sync_error_code',
			'_sellaigo_sync_hash',
			'_sellaigo_synced_at',
			'_sellaigo_term_hash',
			'_sellaigo_term_platform_updated',
		);
	}

	/**
	 * Self-heal on update-in-place. WordPress does NOT fire the activation hook
	 * when a plugin is updated by replacing its files, so re-run the idempotent
	 * setup (dbDelta table + cron scheduling) whenever the stored version differs
	 * from the running one. Cheap: after the first post-update request stores the
	 * new version, this is a single get_option no-op.
	 */
	public static function maybe_upgrade() {
		if ( SELLAIGO_VERSION === get_option( 'sellaigo_version' ) ) {
			return;
		}
		// Stamp the version FIRST.
		//
		// This runs on `plugins_loaded`, so the request that pays for it is
		// whatever hit the site first after the files were replaced — usually a
		// shopper, not an admin. Stamping only at the end meant that if any step
		// below timed out or fatalled, the very next request started the whole
		// upgrade again, and the site could sit in that loop indefinitely.
		// Each step below is independently guarded and idempotent, so losing one
		// to a crash is recoverable; an unbounded retry loop is not.
		update_option( 'sellaigo_version', SELLAIGO_VERSION, false );

		self::migrate_legacy();
		self::create_table();
		self::schedule_crons();
		// Drop any cached access token so the next request re-mints with the
		// current scope logic (an old token may carry a stale narrow scope).
		delete_transient( SELLAIGO_TOKEN_TRANSIENT );
	}

	/**
	 * Surface a failed table creation to the operator.
	 *
	 * dbDelta() reports nothing useful on failure, so a CREATE TABLE that the
	 * database refused (no permission, disk full, row-size limit) used to leave
	 * the plugin silently writing abandoned carts nowhere, forever, with a
	 * perfectly healthy-looking settings screen.
	 */
	public static function admin_notices() {
		if ( ! get_option( 'sellaigo_table_missing' ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>';
		printf(
			/* translators: %s: comma-separated list of database table names. */
			esc_html__(
				'SellAIGo for WooCommerce could not create these database tables: %s. The features that depend on them are disabled until this is fixed — check the database user\'s CREATE TABLE permission, then deactivate and reactivate the plugin.',
				'sellaigo-for-woocommerce'
			),
			esc_html( (string) get_option( 'sellaigo_table_missing' ) )
		);
		echo '</p></div>';
	}

	/**
	 * Every Action Scheduler hook this plugin queues work on.
	 *
	 * uninstall.php keeps its own literal copy because it runs without the plugin
	 * loaded and cannot read this constant; tests/test-upgrade-path.php holds the
	 * two lists together so neither can gain a hook the other misses.
	 */
	const QUEUED_ACTIONS = array(
		SELLAIGO_SYNC_ACTION,
		SELLAIGO_CUSTOMER_SYNC_ACTION,
		SELLAIGO_TERM_SYNC_ACTION,
		SELLAIGO_PRODUCT_SYNC_ACTION,
		SELLAIGO_PRODUCT_DELETE_ACTION,
		SELLAIGO_ABANDONED_PUSH_ACTION,
		'sellaigo_content_refresh',
		SellAIGo_Sms::PLACED_ACTION,
		SellAIGo_Order_Confirm::ASK_ACTION,
		SellAIGo_Parcels::BOOK_ACTION,
		SellAIGo_Sheet::ACTION,
	);

	public static function deactivate() {
		wp_clear_scheduled_hook( SELLAIGO_BLOCK_GC_CRON );
		wp_clear_scheduled_hook( SELLAIGO_ABANDONED_CRON );
		wp_clear_scheduled_hook( SELLAIGO_POLL_CRON );
		wp_clear_scheduled_hook( SELLAIGO_CUSTOMER_PULL_CRON );
		wp_clear_scheduled_hook( SELLAIGO_CATALOG_PULL_CRON );

		// Deactivating cleared WP-Cron and left the queue alone. But the queue is
		// WooCommerce's, not ours: it kept running while this plugin was off, found
		// no callback registered for any of these hooks, and marked every job
		// FAILED. A store that paused the plugin for a day came back to hundreds of
		// failed actions under WooCommerce → Status → Scheduled Actions, reading
		// like a crash that never happened.
		//
		// Dropping them loses nothing the failure did not already lose — a failed
		// job is not retried either. What survives is the order itself: its sync
		// hash still describes the last payload the platform accepted, so the next
		// change pushes it normally, and "Sync now" in Settings re-sends the rest.
		//
		// By HOOK alone, with no group. `as_unschedule_all_actions( $hook, array(),
		// $group )` looks like "everything for this hook in this group", but with
		// both set it falls through to an EXACT match on the empty args array — and
		// every job here carries args (an order push is [ order_id, backfill ]), so
		// it matched nothing and removed nothing. Hook-only takes the store's
		// cancel-by-hook path, which ignores args; these hook names are unique to
		// this plugin, so nothing else is caught by it.
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			foreach ( self::QUEUED_ACTIONS as $hook ) {
				as_unschedule_all_actions( $hook );
			}
		}
	}

	public static function schedule_crons() {
		if ( ! wp_next_scheduled( SELLAIGO_ABANDONED_CRON ) ) {
			wp_schedule_event( time() + 300, 'sellaigo_15min', SELLAIGO_ABANDONED_CRON );
		}
		if ( ! wp_next_scheduled( SELLAIGO_POLL_CRON ) ) {
			wp_schedule_event( time() + 300, 'sellaigo_10min', SELLAIGO_POLL_CRON );
		}
		if ( ! wp_next_scheduled( SELLAIGO_CUSTOMER_PULL_CRON ) ) {
			wp_schedule_event( time() + 300, 'sellaigo_15min', SELLAIGO_CUSTOMER_PULL_CRON );
		}
		if ( ! wp_next_scheduled( SELLAIGO_CATALOG_PULL_CRON ) ) {
			wp_schedule_event( time() + 300, 'sellaigo_15min', SELLAIGO_CATALOG_PULL_CRON );
		}
		// Daily is plenty: the block log is pruned on retention, not volume.
		if ( ! wp_next_scheduled( SELLAIGO_BLOCK_GC_CRON ) ) {
			wp_schedule_event( time() + 600, 'daily', SELLAIGO_BLOCK_GC_CRON );
		}
	}

	public static function create_table() {
		global $wpdb;
		$table           = SellAIGo_Abandoned_Sync::table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
  session_key varchar(64) NOT NULL,
  customer_name varchar(191) DEFAULT NULL,
  email varchar(191) DEFAULT NULL,
  phone varchar(64) DEFAULT NULL,
  address_json longtext,
  cart_json longtext,
  subtotal decimal(18,4) NOT NULL DEFAULT 0,
  currency varchar(8) DEFAULT NULL,
  furthest_step varchar(32) DEFAULT NULL,
  utm_source varchar(128) DEFAULT NULL,
  utm_medium varchar(128) DEFAULT NULL,
  utm_campaign varchar(128) DEFAULT NULL,
  utm_term varchar(128) DEFAULT NULL,
  utm_content varchar(128) DEFAULT NULL,
  referrer varchar(1024) DEFAULT NULL,
  landing_path varchar(1024) DEFAULT NULL,
  traffic_source varchar(32) DEFAULT NULL,
  attribution_json longtext,
  status varchar(20) NOT NULL DEFAULT 'active',
  courier_ratio decimal(6,2) DEFAULT NULL,
  courier_parcels int(11) DEFAULT NULL,
  courier_json longtext,
  courier_checked_at datetime DEFAULT NULL,
  wc_order_id bigint(20) unsigned DEFAULT NULL,
  converted tinyint(1) NOT NULL DEFAULT 0,
  synced tinyint(1) NOT NULL DEFAULT 0,
  synced_hash varchar(64) DEFAULT NULL,
  created_at datetime DEFAULT NULL,
  updated_at datetime DEFAULT NULL,
  PRIMARY KEY  (session_key),
  KEY status_synced_updated (status, synced, updated_at),
  KEY converted_synced_updated (converted, synced, updated_at)
) {$charset_collate};";

		// The operator's own block/allow list, and the record of every checkout
		// this plugin refused. Both are local by design — see SellAIGo_Blocklist.
		$block_table = SellAIGo_Blocklist::table_name();
		$sql        .= "\nCREATE TABLE {$block_table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  type varchar(16) NOT NULL,
  value varchar(191) NOT NULL,
  mode varchar(8) NOT NULL DEFAULT 'block',
  reason varchar(255) DEFAULT NULL,
  expires_at datetime DEFAULT NULL,
  hits int(11) unsigned NOT NULL DEFAULT 0,
  last_hit_at datetime DEFAULT NULL,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY type_value (type, value),
  KEY mode_type (mode, type),
  KEY expires_at (expires_at)
) {$charset_collate};";

		$log_table = SellAIGo_Blocklist::log_table_name();
		$sql      .= "\nCREATE TABLE {$log_table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  gate varchar(32) NOT NULL,
  action varchar(16) NOT NULL DEFAULT 'block',
  reason varchar(255) DEFAULT NULL,
  phone varchar(64) DEFAULT NULL,
  email varchar(191) DEFAULT NULL,
  ip varchar(45) DEFAULT NULL,
  name varchar(191) DEFAULT NULL,
  order_id bigint(20) unsigned DEFAULT NULL,
  created_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY created_at (created_at),
  KEY gate_created (gate, created_at),
  KEY phone (phone),
  KEY ip (ip)
) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		// dbDelta() swallows failures, so verify the tables are really there.
		// Without this a refused CREATE TABLE left every cart capture writing
		// into nothing, indefinitely and invisibly — and a missing blocklist
		// table would silently mean "nobody is blocked", which is worse than
		// an error because it looks like everything is working.
		$missing = array();
		foreach ( array( $table, $block_table, $log_table ) as $t ) {
			if ( $t !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) ) { // phpcs:ignore WordPress.DB
				$missing[] = $t;
			}
		}
		if ( $missing ) {
			update_option( 'sellaigo_table_missing', implode( ', ', $missing ), false );
			return;
		}
		delete_option( 'sellaigo_table_missing' );

		// Back-fill the disposition column on installs upgrading from a build
		// that only had the `converted` flag, so an already-recovered cart keeps
		// its status after the column is added (dbDelta defaults it to 'active').
		$col = $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM ' . $table . ' LIKE %s', 'status' ) ); // phpcs:ignore WordPress.DB
		if ( 'status' === $col ) {
			$wpdb->query( "UPDATE {$table} SET status = 'converted' WHERE converted = 1 AND status = 'active'" ); // phpcs:ignore WordPress.DB
		}
	}
}
