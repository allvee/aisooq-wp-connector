<?php
/**
 * Attribute rules, the request they turn into, and the headers sent with it.
 *
 * @package SellAIGo
 */

require_once __DIR__ . '/content-testcase.php';

class Test_Content_Attributes extends SellAIGo_Content_TestCase {

	/** @dataProvider refused_entry */
	public function test_a_bad_entry_attribute_renders_nothing_and_sends_nothing( $atts ) {
		$this->assertSame( '', $this->entry( $atts ) );
		$this->assertSame( array(), $this->sent );
	}

	public function refused_entry() {
		return array(
			'no type'             => array( array( 'type' => '' ) ),
			'type with slash'     => array( array( 'type' => 'faq/../x' ) ),
			'type upper case'     => array( array( 'type' => 'FAQ' ) ),
			'type trailing line'  => array( array( 'type' => "faq\n" ) ),
			'dot handle'          => array( array( 'handle' => '..' ) ),
			'handle with slash'   => array( array( 'handle' => 'a/b' ) ),
			'fields with bracket' => array( array( 'fields' => 'a,where[x]' ) ),
			'bad locale'          => array( array( 'locale' => 'en_US' ) ),
			'market leading zero' => array( array( 'market' => '03' ) ),
			'market not digits'   => array( array( 'market' => '3&x=1' ) ),
		);
	}

	/** @dataProvider refused_list */
	public function test_a_bad_list_attribute_renders_nothing_and_sends_nothing( $atts ) {
		$this->assertSame( '', $this->content()->list_shortcode( $atts + array( 'type' => 'faq' ) ) );
		$this->assertSame( array(), $this->sent );
	}

	public function refused_list() {
		return array(
			'take 0'           => array( array( 'take' => '0' ) ),
			'take 21'          => array( array( 'take' => '21' ) ),
			'take text'        => array( array( 'take' => 'all' ) ),
			'sort without way' => array( array( 'sort' => 'position' ) ),
			'sort injection'   => array( array( 'sort' => 'a:asc&take=100' ) ),
			'filter no value'  => array( array( 'filter' => 'topic=' ) ),
			'filter no equals' => array( array( 'filter' => 'topic' ) ),
			'filter bad key'   => array( array( 'filter' => 'a]b=1' ) ),
			'eleven filters'   => array( array( 'filter' => implode( ';', array_map( function ( $i ) { return "f{$i}=1"; }, range( 1, 11 ) ) ) ) ),
		);
	}

	public function test_the_request_goes_to_the_storefront_host_with_the_store_header() {
		$this->entry( array( 'handle' => 'ডেলিভারি', 'market' => '12', 'locale' => 'bn' ) );

		$this->assertStringStartsWith( 'https://shop-api.example.test/api/v1/content/faq/' . rawurlencode( 'ডেলিভারি' ) . '?', $this->last_url() );
		$this->assertStringContainsString( 'locale=bn', $this->last_url() );
		$this->assertStringContainsString( 'market=12', $this->last_url() );
		$this->assertSame( 'store1', $this->last_headers()['X-Store-Sid'] );
		$this->assertArrayNotHasKey( 'Authorization', $this->last_headers() );
		$this->assertSame( 0, $this->sent[0]['args']['redirection'] );
		$this->assertSame( SellAIGo_Api_Client::TIMEOUT_INTERACTIVE, $this->sent[0]['args']['timeout'] );
	}

	public function test_the_token_header_is_sent_only_when_a_token_is_set() {
		$this->entry();
		$this->assertArrayNotHasKey( 'X-Storefront-Token', $this->last_headers() );

		$this->configure( array( 'storefront_token' => 'wst_abc' ) );
		$this->entry();
		$this->assertSame( 'wst_abc', $this->last_headers()['X-Storefront-Token'] );
	}

	public function test_the_admin_host_is_used_when_there_is_no_storefront_host() {
		update_option( SELLAIGO_OPTION, array( 'api_base' => 'https://admin.example.test', 'storefront_base' => '', 'sid' => 'store1' ) );
		$this->entry();
		$this->assertStringStartsWith( 'https://admin.example.test/api/v1/content/', $this->last_url() );
	}

	public function test_an_unconfigured_site_sends_nothing() {
		update_option( SELLAIGO_OPTION, array() );
		$this->assertSame( '', $this->entry() );
		$this->assertSame( array(), $this->sent );
	}

	public function test_the_locale_comes_from_wordpress() {
		add_filter( 'pre_determine_locale', function () {
			return 'bn_BD';
		} );
		$this->entry();
		$this->assertStringContainsString( 'locale=bn', $this->last_url() );
	}

	public function test_filter_and_sort_become_where_conditions() {
		$this->answers( 200, array( 'items' => array() ) );
		$this->content()->list_shortcode( array( 'type' => 'faq', 'filter' => 'topic=delivery; city = ঢাকা ;', 'sort' => 'position:desc' ) );
		parse_str( (string) wp_parse_url( $this->last_url(), PHP_URL_QUERY ), $q );

		$this->assertSame( '10', $q['take'] );
		$this->assertSame( 'position:desc', $q['sort'] );
		$this->assertSame( 'delivery', $q['where']['topic']['eq'] );
		$this->assertSame( 'ঢাকা', $q['where']['city']['eq'] );
	}
}
