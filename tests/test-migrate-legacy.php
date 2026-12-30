<?php
/**
 * A shop that used this plugin under its earlier name (AI Sooq, 2.x) updates
 * and loses nothing: settings, status, sync cursors, the block list and its
 * record, captured carts, every order's link to SellAIGo, and the messages its
 * shoppers have been reading.
 *
 * @package SellAIGo
 */
class Test_Migrate_Legacy extends WP_UnitTestCase {

	private function run_migrate() {
		$m = new ReflectionMethod( 'SellAIGo_Install', 'migrate_legacy' );
		$m->setAccessible( true );
		$m->invoke( null );
	}

	private function old_shop( array $settings = array() ) {
		delete_option( 'sellaigo_settings' );
		delete_option( 'sellaigo_status' );
		update_option( 'aisooq_settings', array_merge( array( 'sid' => 'store1', 'client_secret' => 'wsk_x', 'active' => 1, 'enable_updates' => 0 ), $settings ) );
		update_option( 'aisooq_status', array( 'ok' => 1, 'sid' => 'store1' ) );
	}

	public function test_settings_status_and_cursors_carry_over() {
		$this->old_shop( array( 'api_base' => 'https://api.admin.example.com' ) );
		delete_option( 'sellaigo_poll_cursor' );
		update_option( 'aisooq_poll_cursor', '2026-12-01' );

		$this->run_migrate();

		$s = new SellAIGo_Settings();
		$this->assertSame( 'store1', $s->get( 'sid' ) );
		$this->assertSame( 'wsk_x', $s->get( 'client_secret' ) );
		$this->assertSame( 'https://api.admin.example.com', $s->get_api_base() );
		$this->assertSame( array( 'ok' => 1, 'sid' => 'store1' ), get_option( 'sellaigo_status' ) );
		$this->assertSame( '2026-12-01', get_option( 'sellaigo_poll_cursor' ) );
	}

	/** Blank meant "the admin host"; it must not become SellAIGo's own address. */
	public function test_a_blank_address_stays_blank() {
		$this->old_shop( array( 'api_base' => 'https://one.example.com' ) );
		$this->run_migrate();
		$this->assertSame( '', ( new SellAIGo_Settings() )->get_storefront_base() );
	}

	public function test_the_shoppers_keep_reading_the_same_messages() {
		$this->old_shop( array( 'msg_duplicate' => 'My own words', 'msg_blocked' => '' ) );
		$this->run_migrate();
		$s = new SellAIGo_Settings();
		$this->assertSame( 'My own words', $s->get( 'msg_duplicate' ) );
		$this->assertSame( SellAIGo_Settings::bangla_messages()['msg_courier'], $s->get( 'msg_courier' ) );
	}

	public function test_a_new_shop_starts_with_the_built_in_messages_and_our_addresses() {
		delete_option( 'sellaigo_settings' );
		$s = new SellAIGo_Settings();
		$this->assertSame( '', $s->get( 'msg_courier' ) );
		$this->assertSame( 'https://api.admin.sellaigo.com', $s->get_api_base() );
		$this->assertSame( 'https://api.sellaigo.com', $s->get_storefront_base() );
		$this->assertFalse( $s->is_configured() );
	}

	public function test_current_settings_are_never_overwritten() {
		$this->old_shop();
		update_option( 'sellaigo_settings', array( 'sid' => 'new' ) );
		$this->run_migrate();
		$this->assertSame( array( 'sid' => 'new' ), get_option( 'sellaigo_settings' ) );
	}

	public function test_meta_is_rekeyed_in_every_store_and_nothing_else_is() {
		$post_id = self::factory()->post->create();
		$user_id = self::factory()->user->create();
		$term_id = self::factory()->term->create( array( 'taxonomy' => 'post_tag' ) );
		update_post_meta( $post_id, '_aisooq_order_id', '12345' );
		update_post_meta( $post_id, '_aisooq_sync_hash', 'abc' );
		update_post_meta( $post_id, '_aisooqX_order_id', 'other plugin' );
		update_post_meta( $post_id, '_edit_lock', '123' );
		update_user_meta( $user_id, '_aisooq_platform_customer_id', '77' );
		update_term_meta( $term_id, '_aisooq_platform_id', '9' );

		$this->run_migrate();
		wp_cache_flush();

		$this->assertSame( '12345', get_post_meta( $post_id, '_sellaigo_order_id', true ) );
		$this->assertSame( 'abc', get_post_meta( $post_id, '_sellaigo_sync_hash', true ) );
		$this->assertSame( '77', get_user_meta( $user_id, '_sellaigo_platform_customer_id', true ) );
		$this->assertSame( '9', get_term_meta( $term_id, '_sellaigo_platform_id', true ) );
		$this->assertSame( '', get_post_meta( $post_id, '_aisooq_order_id', true ) );
		$this->assertSame( 'other plugin', get_post_meta( $post_id, '_aisooqX_order_id', true ) );
		$this->assertSame( '123', get_post_meta( $post_id, '_edit_lock', true ) );
	}

	/** Every meta key the code writes must be in the list the update re-keys. */
	public function test_every_meta_key_in_the_code_is_carried_over() {
		$m = new ReflectionMethod( 'SellAIGo_Install', 'owned_meta_keys' );
		$m->setAccessible( true );
		$owned = $m->invoke( null );

		$source = (string) file_get_contents( SELLAIGO_DIR . 'sellaigo-for-woocommerce.php' );
		foreach ( (array) glob( SELLAIGO_DIR . 'includes/*.php' ) as $file ) {
			$source .= (string) file_get_contents( $file );
		}
		preg_match_all( "/'(_sellaigo_[a-z_]+)'/", $source, $found );
		$used = array_diff( array_unique( $found[1] ), array( '_sellaigo_' ) );
		$this->assertSame( array(), array_values( array_diff( $used, $owned ) ) );
	}

	public function test_tables_are_renamed_with_their_rows() {
		global $wpdb;
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		foreach ( SellAIGo_Install::TABLES as $suffix ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}sellaigo_{$suffix}`" ); // phpcs:ignore
			$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}aisooq_{$suffix}`" ); // phpcs:ignore
		}
		$wpdb->query( "CREATE TABLE `{$wpdb->prefix}aisooq_blocklist` (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, type varchar(16) NOT NULL, value varchar(191) NOT NULL, mode varchar(8) NOT NULL DEFAULT 'block', PRIMARY KEY (id), UNIQUE KEY type_value (type, value))" ); // phpcs:ignore
		$wpdb->query( "INSERT INTO `{$wpdb->prefix}aisooq_blocklist` (type, value, mode) VALUES ('phone', '01712345678', 'block')" ); // phpcs:ignore

		$this->run_migrate();
		SellAIGo_Install::create_table();
		SellAIGo_Blocklist::flush_caches();

		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'aisooq_blocklist' ) ) ) );
		$this->assertSame( 'block', SellAIGo_Blocklist::decide( '+880 1712-345678', '', '' )['decision'] );

		$wpdb->query( "DELETE FROM `{$wpdb->prefix}sellaigo_blocklist`" ); // phpcs:ignore
	}

	public function test_old_schedules_and_version_are_cleared() {
		foreach ( SellAIGo_Install::LEGACY_CRONS as $hook ) {
			wp_schedule_event( time() + 3600, 'hourly', $hook );
		}
		update_option( 'aisooq_version', '2.17.1' );
		$this->run_migrate();
		foreach ( SellAIGo_Install::LEGACY_CRONS as $hook ) {
			$this->assertFalse( wp_next_scheduled( $hook ), $hook );
		}
		$this->assertFalse( get_option( 'aisooq_version' ) );
	}

	public function test_running_twice_changes_nothing_more() {
		$this->old_shop();
		$this->run_migrate();
		$after = get_option( 'sellaigo_settings' );
		update_option( 'aisooq_settings', array( 'sid' => 'stale' ) );
		$this->run_migrate();
		$this->assertSame( $after, get_option( 'sellaigo_settings' ) );
	}

	/** A job queued by 2.x still runs, and a theme's old filter still counts. */
	public function test_old_hook_names_still_work() {
		$seen = array();
		remove_all_actions( SELLAIGO_SYNC_ACTION );
		add_action(
			SELLAIGO_SYNC_ACTION,
			function ( ...$args ) use ( &$seen ) {
				$seen[] = $args;
			},
			10,
			5
		);
		do_action( 'aisooq_sync_order', 0, true );
		$this->assertSame( array( array( 0, true ) ), $seen );

		$this->setExpectedDeprecated( 'aisooq_demo' );
		add_filter(
			'aisooq_demo',
			function ( $v ) {
				return $v . '!';
			}
		);
		$this->assertSame( 'a!', SellAIGo_Compat::old_filter( 'demo', 'a' ) );
		$this->assertTrue( class_exists( 'AI_Sooq_Settings' ) );
		foreach ( array( 'aisooq_content', 'aisooq_content_list', 'sellaigo_content', 'sellaigo_content_list' ) as $tag ) {
			$this->assertTrue( shortcode_exists( $tag ), $tag );
		}
	}
}
