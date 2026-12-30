<?php
/**
 * Transient cache: revalidation, stale-while-down, back-off, clearing.
 *
 * @package SellAIGo
 */

require_once __DIR__ . '/content-testcase.php';

class Test_Content_Cache extends SellAIGo_Content_TestCase {

	const PATH = '/content/faq/shipping';

	private function read( $cache = null ) {
		$cache = $cache ? $cache : $this->cache();
		return $cache->get( self::PATH, array( 'locale' => 'en' ) );
	}

	/** Age the stored copy past the refresh interval. */
	private function age() {
		$key    = $this->cache()->key( self::PATH, array( 'locale' => 'en' ) );
		$entry  = get_transient( $key );
		$entry['fetched_at'] = time() - 3700;
		set_transient( $key, $entry, DAY_IN_SECONDS );
		return $key;
	}

	private function queued() {
		return count( as_get_scheduled_actions( array( 'hook' => SellAIGo_Content_Cache::ACTION, 'status' => 'pending', 'per_page' => 20 ), 'ids' ) );
	}

	private function refresh() {
		$this->cache()->refresh( self::PATH, array( 'locale' => 'en' ) );
	}

	public function test_a_fresh_copy_sends_nothing() {
		$this->read();
		$this->read();
		$this->assertCount( 1, $this->sent );
	}

	public function test_a_stale_copy_is_served_at_once_and_queues_one_refresh() {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			$this->markTestSkipped( 'Action Scheduler (WooCommerce) is not loaded.' );
		}
		$this->read();
		$this->age();
		$this->answers( 200, array( 'fields' => array( 'title' => 'New' ) ) );

		$this->assertSame( 'Hello', $this->read()['body']['fields']['title'] );
		$this->assertSame( 'Hello', $this->read()['body']['fields']['title'] );
		$this->assertCount( 1, $this->sent, 'the page must not wait for the refresh' );
		$this->assertSame( 1, $this->queued() );
	}

	public function test_the_queued_action_refreshes_the_copy() {
		// The booted plugin has its own listener; count only one.
		remove_all_actions( SellAIGo_Content_Cache::ACTION );
		$this->content();
		$this->read();
		$this->age();
		$this->answers( 200, array( 'fields' => array( 'title' => 'New' ) ), 'W/"v2"' );
		do_action( SellAIGo_Content_Cache::ACTION, self::PATH, array( 'locale' => 'en' ) );

		$this->assertSame( 'New', $this->read()['body']['fields']['title'] );
		$this->assertCount( 2, $this->sent );
	}

	public function test_revalidation_sends_the_etag_and_a_304_keeps_the_body() {
		$this->read();
		$key = $this->age();
		$this->answers( 304 );
		$this->refresh();

		$this->assertSame( 'W/"v1"', $this->last_headers()['If-None-Match'] );
		$entry = get_transient( $key );
		$this->assertSame( 'Hello', $entry['body']['fields']['title'] );
		$this->assertGreaterThan( time() - 30, $entry['fetched_at'] );
	}

	public function test_a_dead_or_erroring_platform_leaves_the_stale_copy() {
		$this->read();
		$this->age();
		$this->goes_down();
		$this->refresh();
		$this->assertSame( 'Hello', $this->read()['body']['fields']['title'] );

		foreach ( array( 500, 429 ) as $code ) {
			$this->answers( $code );
			$this->refresh();
			$this->assertSame( 'Hello', $this->read()['body']['fields']['title'], "HTTP {$code}" );
		}
	}

	public function test_unpublished_content_does_not_outlive_the_platform_saying_so() {
		$this->read();
		$this->age();
		$this->answers( 404 );
		$this->refresh();
		$this->assertSame( array( 'reason' => 'not_found' ), $this->read() );
	}

	public function test_a_failed_first_read_is_remembered() {
		$this->goes_down();
		$this->assertSame( array( 'reason' => 'unavailable' ), $this->read() );
		$this->assertSame( array( 'reason' => 'unavailable' ), $this->read() );
		$this->assertCount( 1, $this->sent );
	}

	public function test_a_dead_platform_is_asked_once_however_many_shortcodes_there_are() {
		$this->goes_down();
		$this->read();
		$this->cache()->get( '/content/size-guide/main' );
		$this->assertCount( 1, $this->sent );
	}

	public function test_a_404_does_not_stop_other_reads() {
		$this->answers( 404 );
		$this->read();
		$this->cache()->get( '/content/size-guide/main' );
		$this->assertCount( 2, $this->sent );
	}

	public function test_clearing_the_cache_misses() {
		$this->read();
		$this->cache()->flush();
		$this->read();
		$this->assertCount( 2, $this->sent );
		$this->assertArrayNotHasKey( 'If-None-Match', $this->last_headers() );
	}

	public function test_the_key_differs_by_locale_market_attributes_and_store() {
		$cache = $this->cache();
		$keys  = array(
			$cache->key( self::PATH, array( 'locale' => 'en' ) ),
			$cache->key( self::PATH, array( 'locale' => 'bn' ) ),
			$cache->key( self::PATH, array( 'locale' => 'en', 'market' => '2' ) ),
			$cache->key( self::PATH, array( 'locale' => 'en', 'fields' => 'a' ) ),
			$cache->key( '/content/faq/other', array( 'locale' => 'en' ) ),
		);
		$this->configure( array( 'sid' => 'store2' ) );
		$keys[] = $this->cache()->key( self::PATH, array( 'locale' => 'en' ) );
		$this->assertSame( $keys, array_unique( $keys ) );
	}

	public function test_the_clear_button_is_nonce_and_capability_checked() {
		$content = $this->content();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		try {
			$content->handle_clear();
			$this->fail( 'a subscriber must be refused' );
		} catch ( WPDieException $e ) {
			$this->assertFalse( get_option( SellAIGo_Content_Cache::GEN_OPTION ) );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SellAIGo_Content::CLEAR_ACTION );
		add_filter( 'wp_redirect', function ( $to ) {
			throw new RuntimeException( $to );
		} );
		try {
			$content->handle_clear();
			$this->fail( 'expected a redirect' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'sellaigo_content_cleared=1', $e->getMessage() );
		}
		unset( $_REQUEST['_wpnonce'] );
		$this->assertSame( 1, (int) get_option( SellAIGo_Content_Cache::GEN_OPTION ) );
	}

	public function test_uninstall_removes_the_cache() {
		global $wpdb;
		$count = function () use ( $wpdb ) {
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%sellaigo\\_c\\_%'" );
		};
		$this->read();
		$this->cache()->flush();
		wp_schedule_single_event( time() + 60, SellAIGo_Content_Cache::ACTION, array( self::PATH, array() ) );
		$this->assertGreaterThan( 0, $count() );

		defined( 'WP_UNINSTALL_PLUGIN' ) || define( 'WP_UNINSTALL_PLUGIN', true );
		require_once SELLAIGO_DIR . 'uninstall.php';
		if ( function_exists( 'sellaigo_uninstall_site' ) ) {
			sellaigo_uninstall_site();
		}

		$this->assertSame( 0, $count() );
		$this->assertFalse( get_option( SellAIGo_Content_Cache::GEN_OPTION ) );
		$this->assertFalse( wp_next_scheduled( SellAIGo_Content_Cache::ACTION, array( self::PATH, array() ) ) );
	}
}
