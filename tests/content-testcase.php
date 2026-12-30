<?php
/**
 * Shared fixture for the content shortcode tests: a configured store and a
 * fake platform behind `pre_http_request`. Nothing leaves the machine.
 *
 * @package SellAIGo
 */

abstract class SellAIGo_Content_TestCase extends WP_UnitTestCase {

	/** @var array Requests the plugin made: array( url, args ). */
	protected $sent = array();

	/** @var array|WP_Error What the platform answers next. */
	protected $answer;

	public function set_up() {
		parent::set_up();
		$this->sent = array();
		$this->configure();
		$this->answers( 200, array( 'fields' => array( 'title' => 'Hello' ) ), 'W/"v1"' );
		add_filter( 'pre_http_request', array( $this, 'platform' ), 10, 3 );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( SellAIGo_Content_Cache::ACTION );
		}
	}

	public function tear_down() {
		delete_option( SELLAIGO_OPTION );
		parent::tear_down();
	}

	public function platform( $pre, $args, $url ) {
		$this->sent[] = array( 'url' => $url, 'args' => $args );
		return $this->answer;
	}

	protected function configure( array $extra = array() ) {
		update_option(
			SELLAIGO_OPTION,
			$extra + array(
				'api_base'        => 'https://admin.example.test',
				'storefront_base' => 'https://shop-api.example.test',
				'sid'             => 'store1',
			)
		);
	}

	protected function answers( $code, $body = null, $etag = '' ) {
		$this->answer = array(
			'response' => array( 'code' => $code, 'message' => '' ),
			'headers'  => '' === $etag ? array() : array( 'etag' => $etag ),
			'body'     => null === $body ? '' : wp_json_encode( $body ),
			'cookies'  => array(),
		);
	}

	protected function goes_down() {
		$this->answer = new WP_Error( 'http_request_failed', 'down' );
	}

	protected function cache() {
		$settings = new SellAIGo_Settings();
		return new SellAIGo_Content_Cache( $settings, new SellAIGo_Api_Client( $settings, new SellAIGo_Logger( $settings ) ) );
	}

	protected function content() {
		$content = new SellAIGo_Content( $this->cache() );
		$content->register();
		return $content;
	}

	protected function entry( array $atts = array() ) {
		return $this->content()->entry_shortcode( $atts + array( 'type' => 'faq', 'handle' => 'shipping' ) );
	}

	protected function last_url() {
		return $this->sent[ count( $this->sent ) - 1 ]['url'];
	}

	protected function last_headers() {
		return $this->sent[ count( $this->sent ) - 1 ]['args']['headers'];
	}

	protected function as_editor() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
	}
}
