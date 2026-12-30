<?php
/**
 * Settings store: defaults, and the one-time forward migration that splits the
 * old single "catalog" switch into independent category/brand/product controls.
 *
 * @package SellAIGo
 */

class Test_Settings extends WP_UnitTestCase {

	public function tear_down() {
		delete_option( SELLAIGO_OPTION );
		parent::tear_down();
	}

	public function test_defaults_are_present() {
		delete_option( SELLAIGO_OPTION );
		$s = new SellAIGo_Settings();
		$this->assertSame( 1, $s->get( 'active' ) );
		$this->assertSame( 0, $s->get( 'enable_category_sync' ) );
		$this->assertSame( 'both', $s->get( 'product_sync_dir' ) );
		$this->assertSame( 'block', $s->get( 'fraud_action' ) );
	}

	public function test_legacy_catalog_switch_migrates_to_granular() {
		update_option( SELLAIGO_OPTION, array(
			'enable_catalog_sync' => 1,
			'catalog_sync_dir'    => 'pull',
		) );

		$s = new SellAIGo_Settings();

		foreach ( array( 'category', 'brand', 'product' ) as $e ) {
			$this->assertSame( 1, $s->get( "enable_{$e}_sync" ), "$e enabled from legacy catalog switch" );
			$this->assertSame( 'pull', $s->get( "{$e}_sync_dir" ), "$e direction inherited" );
		}
	}

	public function test_fresh_install_does_not_enable_granular() {
		update_option( SELLAIGO_OPTION, array( 'active' => 1, 'sid' => 'x' ) );
		$s = new SellAIGo_Settings();
		$this->assertSame( 0, $s->get( 'enable_category_sync' ) );
		$this->assertSame( 0, $s->get( 'enable_brand_sync' ) );
	}

	public function test_get_api_base_and_configured() {
		update_option( SELLAIGO_OPTION, array(
			'api_base'      => 'https://api.admin.example.com/',
			'sid'           => 'store1',
			'client_id'     => 'wapp_1',
			'client_secret' => 'secret',
		) );
		$s = new SellAIGo_Settings();
		$this->assertSame( 'https://api.admin.example.com', $s->get_api_base() );
		$this->assertTrue( $s->is_configured() );
	}

	private function save( array $raw, $role = 'administrator' ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		get_role( $role )->add_cap( SellAIGo_Settings::CAPABILITY );
		$_POST                = array( 'sellaigo_save' => '1', 'sellaigo' => $raw );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SellAIGo_Settings::NONCE );
		add_filter( 'pre_http_request', function () {
			return new WP_Error( 'offline', 'no network in tests' );
		} );
		$s = new SellAIGo_Settings();
		$s->maybe_save();
		$_POST = array();
		unset( $_REQUEST['_wpnonce'] );
		return get_option( SELLAIGO_OPTION );
	}

	public function test_the_storefront_token_is_write_only_and_removable() {
		$this->assertSame( 'wst_one', $this->save( array( 'storefront_token' => ' wst_one ' ) )['storefront_token'] );
		$this->assertSame( 'wst_one', $this->save( array( 'storefront_token' => '' ) )['storefront_token'], 'blank keeps it' );
		$this->assertSame( 'wst_one', $this->save( array( 'storefront_token' => 'evil' ), 'editor' )['storefront_token'], 'administrators only' );
		$this->assertSame( '', $this->save( array( 'storefront_token_remove' => '1' ) )['storefront_token'] );
	}

	public function test_the_refresh_interval_is_clamped() {
		$this->assertSame( 60, $this->save( array() )['content_cache_ttl'] );
		$this->assertSame( 60, $this->save( array( 'content_cache_ttl' => '5' ) )['content_cache_ttl'] );
		$this->assertSame( 3600, $this->save( array( 'content_cache_ttl' => '999999' ) )['content_cache_ttl'] );
	}

	public function test_the_token_is_never_echoed_into_the_settings_page() {
		$s = array( 'storefront_token' => 'wst_supersecret' ) + ( new SellAIGo_Settings() )->defaults();
		ob_start();
		SellAIGo_Settings_Fields::advanced( $s );
		$html = ob_get_clean();
		$this->assertStringNotContainsString( 'wst_supersecret', $html );
		$this->assertStringContainsString( 'name="sellaigo[storefront_token]"', $html );
		$this->assertStringContainsString( 'action=sellaigo_clear_content', $html );
	}
}
