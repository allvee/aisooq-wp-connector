<?php
/**
 * The SMS balance as the shop sees it. Every figure comes from SellAIGo.
 *
 * @package SellAIGo
 */

class Test_SellAIGo_Sms extends WP_UnitTestCase {

	/** @var array What SellAIGo answers, and the addresses it was asked at. */
	private $answer;
	private $asked = array();

	public function set_up() {
		parent::set_up();
		update_option( SELLAIGO_OPTION, array( 'active' => 1, 'api_base' => 'https://api.example.test', 'sid' => 's1', 'client_id' => 'c', 'client_secret' => 's' ) );
		set_transient( SELLAIGO_TOKEN_TRANSIENT, 'wat_test', 3600 );
		SellAIGo_Sms::forget();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->answer = array(
			'configured'  => true,
			'rechargeUrl' => 'https://admin.sellaigo.com/sms/balance',
			'balance'     => array(
				'state' => 'balance', 'left' => 43, 'freeLeft' => 43, 'balancePaisa' => 0, 'pricePaisa' => 125, 'lowSms' => 10, 'sentThisMonth' => 7,
				'recharge' => array( 'where' => 'here', 'minPaisa' => 70000 ),
			),
			'history'     => array(
				array( 'id' => 2, 'kind' => 'adjustment', 'sms' => 0, 'freeDelta' => 0, 'paisaDelta' => -550, 'freeAfter' => 43, 'paisaAfter' => 0, 'note' => '<b>Sorry</b>', 'createdAt' => '2027-01-08T10:00:00.000Z' ),
				array( 'id' => 1, 'kind' => 'free', 'sms' => 0, 'freeDelta' => 50, 'paisaDelta' => 0, 'freeAfter' => 50, 'paisaAfter' => 0, 'note' => 'example.org', 'createdAt' => '2027-01-07T10:00:00.000Z' ),
			),
		);
		add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
			$this->asked[] = $url;
			return is_array( $this->answer )
				? array( 'response' => array( 'code' => 200, 'message' => '' ), 'headers' => array(), 'body' => wp_json_encode( $this->answer ) )
				: new WP_Error( 'http_request_failed', 'nobody there' );
		}, 20, 3 );
	}

	private function sms() {
		$settings = new SellAIGo_Settings();
		return new SellAIGo_Sms( $settings, new SellAIGo_Api_Client( $settings, new SellAIGo_Logger( $settings ) ) );
	}

	private function screen() {
		ob_start();
		( new SellAIGo_Sms_Admin( new SellAIGo_Settings(), $this->sms() ) )->render_page();
		return ob_get_clean();
	}

	/** @dataProvider texts */
	public function test_a_text_is_counted_as_it_is_charged( $text, $parts ) {
		$this->assertSame( $parts, SellAIGo_Sms::parts( $text ) );
	}

	public function texts() {
		return array(
			array( '', 0 ),
			array( str_repeat( 'a', 160 ), 1 ),
			array( str_repeat( 'a', 161 ), 2 ),
			array( str_repeat( 'a', 307 ), 3 ),
			array( str_repeat( 'a', 159 ) . '[', 2 ),
			array( str_repeat( 'ক', 70 ), 1 ),
			array( str_repeat( 'ক', 71 ), 2 ),
			array( str_repeat( 'ক', 135 ), 3 ),
			array( str_repeat( 'a', 100 ) . '৳', 2 ),
			array( str_repeat( '🙂', 36 ), 2 ),
		);
	}

	public function test_the_shop_says_who_it_is_so_that_free_sms_are_once() {
		$this->assertTrue( $this->sms()->ready() );
		$this->assertStringContainsString( '/connect/sms?source=woocommerce&shop=' . wp_parse_url( home_url(), PHP_URL_HOST ), $this->asked[0] );
		$this->sms()->ready();
		$this->assertCount( 1, $this->asked, 'Asked once in a while, not on every page.' );
	}

	public function test_the_screen_shows_sellaigos_own_figures_and_leads_there_to_pay() {
		$html = $this->screen();
		$this->assertStringContainsString( '৳1.25', $html );
		$this->assertStringContainsString( '৳700', $html );
		$this->assertStringContainsString( '-৳5.50', $html );
		$this->assertStringContainsString( 'href="https://admin.sellaigo.com/sms/balance"', $html );
		$this->assertStringContainsString( '&lt;b&gt;Sorry', $html );
		$this->assertSame( 'About 2 SMS, ৳2.50.', $this->sms()->cost( str_repeat( 'ক', 80 ) ) );
	}

	public function test_no_recharge_where_there_is_nothing_to_pay() {
		foreach ( array( 'own_account', 'included', 'not_set_up' ) as $state ) {
			$this->answer['balance']['state'] = $state;
			$html                             = $this->screen();
			$this->assertStringNotContainsString( 'sms/balance', $html );
			$this->assertStringNotContainsString( '৳', $html );
			$this->assertSame( 'About 1 SMS.', $this->sms()->cost( 'hello' ) );
		}
	}

	public function test_an_empty_balance_says_where_to_recharge() {
		$this->answer['configured']      = false;
		$this->answer['balance']['left'] = 0;
		$this->assertFalse( $this->sms()->ready() );
		$this->assertStringContainsString( 'Recharge', $this->sms()->why_not() );
		$this->assertStringContainsString( 'No SMS left', $this->screen() );
		$this->answer['balance']['state'] = 'not_set_up';
		SellAIGo_Sms::forget();
		$this->assertStringContainsString( 'set up an SMS sender', $this->sms()->why_not() );
	}

	public function test_the_screen_opens_while_sellaigo_is_away_and_while_not_connected() {
		$this->answer = null;
		$this->assertStringContainsString( 'nobody there', $this->screen() );
		$this->assertFalse( $this->sms()->ready() );
		update_option( SELLAIGO_OPTION, array( 'active' => 0 ) );
		$this->asked = array();
		$this->assertStringContainsString( 'Connect your shop', $this->screen() );
		$this->assertSame( array(), $this->asked );
	}
}
