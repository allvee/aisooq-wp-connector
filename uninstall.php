<?php
/**
 * Uninstall cleanup: settings, cached token, cursors, cron events, queued
 * Action Scheduler jobs and the abandoned-cart capture table.
 *
 * Order meta (_sellaigo_order_id …) is intentionally left in place so
 * re-installing keeps the order→platform mapping. Everything else goes.
 *
 * Also clears what the plugin stored under its earlier name (AI Sooq, 2.x):
 * the settings are copied, not moved, when a shop updates.
 *
 * On a multisite network this runs ONCE for the whole network, so it has to
 * walk every site itself; without that, uninstalling left the table and every
 * option behind on all but one site.
 *
 * @package SellAIGo
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove every trace of the plugin from the CURRENT site.
 */
function sellaigo_uninstall_site() {
	global $wpdb;

	$options = array(
		'sellaigo_settings',
		'sellaigo_status',
		'sellaigo_version',
		'sellaigo_table_missing',
		'sellaigo_failed_count',
		'sellaigo_blocklist_notice',
		'sellaigo_order_form',
		'sellaigo_parcels',
		'sellaigo_sheet',
		// Sync cursors and caches.
		'sellaigo_poll_cursor',
		'sellaigo_parcel_cursor',
		'sellaigo_customer_cursor',
		'sellaigo_prod_pull_cursor',
		'sellaigo_redirect_cursor',
		'sellaigo_redirect_push_hashes',
		'sellaigo_redirects',
		'sellaigo_robots_disallow',
		'sellaigo_content_gen',
		// The earlier name (2.x). The settings among them hold the client secret.
		'aisooq_settings',
		'aisooq_status',
		'aisooq_version',
		'aisooq_table_missing',
		'aisooq_failed_count',
		'aisooq_blocklist_notice',
		'aisooq_poll_cursor',
		'aisooq_customer_cursor',
		'aisooq_prod_pull_cursor',
		'aisooq_redirect_cursor',
		'aisooq_redirect_push_hashes',
		'aisooq_redirects',
		'aisooq_robots_disallow',
		'aisooq_content_gen',
	);
	foreach ( $options as $option ) {
		delete_option( $option );
	}

	foreach ( array( 'sellaigo_token', 'aisooq_token' ) as $transient ) {
		delete_transient( $transient );
	}
	foreach ( array( 'dashboard_stats', 'ab_products', 'ab_stats', 'failed_count', 'sms_ready', 'couriers' ) as $cache ) {
		delete_transient( 'sellaigo_' . $cache );
	}
	delete_site_transient( 'sellaigo_update_manifest' );
	delete_site_transient( 'sellaigo_update_etag' );

	// Cached content reads (`sellaigo_c_*`). With an external object cache these
	// are not in the table and expire on their own within a day.
	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_sellaigo_c_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_sellaigo_c_' ) . '%'
		)
	);
	// The refresh event carries arguments, so it is removed by hook.
	wp_unschedule_hook( 'sellaigo_content_refresh' );

	$crons = array(
		'sellaigo_abandoned_sweep',
		'sellaigo_status_poll',
		'sellaigo_customer_pull',
		'sellaigo_catalog_pull',
		'sellaigo_block_gc',
		// The earlier name.
		'aisooq_abandoned_sweep',
		'aisooq_status_poll',
		'aisooq_customer_pull',
		'aisooq_catalog_pull',
		'aisooq_block_gc',
	);
	foreach ( $crons as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}

	// Queued Action Scheduler work outlives the plugin files, so an order push
	// scheduled minutes before uninstall would keep being retried against a
	// callback that no longer exists.
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		foreach ( array( 'sellaigo_sync_order', 'sellaigo_sync_customer', 'sellaigo_sync_term', 'sellaigo_sync_product', 'sellaigo_delete_product', 'sellaigo_abandoned_push', 'sellaigo_content_refresh', 'sellaigo_text_placed', 'sellaigo_ask_confirmation', 'sellaigo_book_parcel', 'sellaigo_sheet_row' ) as $action ) {
			// Hook only, no group: with both set this fell through to an exact
			// match on EMPTY args, and every job here carries args, so it removed
			// nothing. See SellAIGo_Install::deactivate() for the full story.
			as_unschedule_all_actions( $action );
		}
	}

	// A product's own choices for the order form.
	delete_metadata( 'post', 0, '_sellaigo_form_offer', '', true );

	// Per-user sync bookkeeping. Order meta is deliberately kept (see above),
	// but user meta maps this store's users onto a platform we're disconnecting.
	foreach ( array( '_sellaigo_cust_hash', '_sellaigo_cust_platform_updated', '_sellaigo_cust_synced_at', '_sellaigo_platform_customer_id' ) as $meta_key ) {
		delete_metadata( 'user', 0, $meta_key, '', true );
	}

	// Failure bookkeeping on orders. String literals, not SELLAIGO_META_* — this
	// file runs with the plugin deactivated and its constants undefined.
	foreach ( array( '_sellaigo_sync_error', '_sellaigo_sync_error_code', '_sellaigo_last_attempt_at' ) as $meta_key ) {
		delete_metadata( 'post', 0, $meta_key, '', true );
	}
	$hpos = $wpdb->prefix . 'wc_orders_meta';
	if ( $hpos === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $hpos ) ) ) { // phpcs:ignore WordPress.DB
		$keys = array( '_sellaigo_sync_error', '_sellaigo_sync_error_code', '_sellaigo_last_attempt_at' );
		$in   = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$hpos}` WHERE meta_key IN ({$in})", $keys ) ); // phpcs:ignore WordPress.DB
	}

	foreach ( array( 'sellaigo_abandoned_carts', 'sellaigo_blocklist', 'sellaigo_block_log', 'aisooq_abandoned_carts', 'aisooq_blocklist', 'aisooq_block_log' ) as $suffix ) {
		$table = $wpdb->prefix . $suffix;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
	}
}

if ( is_multisite() ) {
	$sellaigo_site_ids = get_sites(
		array(
			'fields'                 => 'ids',
			'number'                 => 0,
			'update_site_meta_cache' => false,
		)
	);
	foreach ( $sellaigo_site_ids as $sellaigo_site_id ) {
		switch_to_blog( $sellaigo_site_id );
		sellaigo_uninstall_site();
		restore_current_blog();
	}
} else {
	sellaigo_uninstall_site();
}
