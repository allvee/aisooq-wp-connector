<?php
/**
 * Cache for platform content reads: transients with ETag revalidation.
 *
 * A fresh copy is served from the transient. A copy older than
 * `content_cache_ttl` is served at once and refreshed in the background with
 * If-None-Match. A platform that is down or erroring leaves the old copy in
 * place. There is no webhook: the connector has no inbound route.
 *
 * Keys carry a generation number, so "Clear content cache" works with an
 * external object cache too (which cannot be searched by key prefix).
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Content_Cache {

	const ACTION     = 'sellaigo_content_refresh';
	const PREFIX     = 'sellaigo_c_';
	const GEN_OPTION = 'sellaigo_content_gen';

	/** How long a copy is kept, so it can be served while the platform is down. */
	const KEEP = DAY_IN_SECONDS;

	/** One background refresh per key in this window. */
	const LOCK = 30;

	/** How long a failure is remembered, so a dead platform is not asked on every view. */
	const BACKOFF = 60;

	/** @var SellAIGo_Settings */
	private $settings;

	/** @var SellAIGo_Api_Client */
	private $api;

	public function __construct( SellAIGo_Settings $settings, SellAIGo_Api_Client $api ) {
		$this->settings = $settings;
		$this->api      = $api;
	}

	public function register() {
		add_action( self::ACTION, array( $this, 'refresh' ), 10, 2 );
	}

	/** Forget everything. The old transients expire on their own. */
	public function flush() {
		update_option( self::GEN_OPTION, $this->generation() + 1, false );
	}

	/**
	 * Read one storefront content address.
	 *
	 * @param string $path  Path below /api/v1, e.g. /content/faq.
	 * @param array  $query Query arguments.
	 * @return array `body` (array) on success, otherwise `reason`
	 *               (not_configured|not_found|bad_request|denied|unavailable).
	 */
	public function get( $path, array $query = array() ) {
		if ( '' === $this->settings->get_sid() || ( '' === $this->settings->get_storefront_base() && '' === $this->settings->get_api_base() ) ) {
			return array( 'reason' => 'not_configured' );
		}
		$key    = $this->key( $path, $query );
		$cached = get_transient( $key );

		if ( is_array( $cached ) && isset( $cached['body'] ) ) {
			$ttl = (int) $this->settings->get( 'content_cache_ttl', 60 );
			if ( time() - (int) $cached['fetched_at'] >= max( 60, $ttl ) ) {
				$this->queue_refresh( $key, $path, $query );
			}
			return array( 'body' => $cached['body'] );
		}
		if ( is_array( $cached ) && isset( $cached['reason'] ) ) {
			return array( 'reason' => $cached['reason'] );
		}
		// Nothing cached and the platform was just unreachable: do not make this
		// page wait for it again, once per shortcode on it.
		if ( get_transient( $this->down_key() ) ) {
			return array( 'reason' => 'unavailable' );
		}
		return $this->fetch( $key, $path, $query, null, SellAIGo_Api_Client::TIMEOUT_INTERACTIVE );
	}

	/**
	 * Background revalidation (Action Scheduler).
	 *
	 * @param string $path  Path below /api/v1.
	 * @param array  $query Query arguments.
	 */
	public function refresh( $path, $query = array() ) {
		$query  = is_array( $query ) ? $query : array();
		$key    = $this->key( $path, $query );
		$cached = get_transient( $key );
		$cached = ( is_array( $cached ) && isset( $cached['body'] ) ) ? $cached : null;
		$this->fetch( $key, $path, $query, $cached, SellAIGo_Api_Client::TIMEOUT );
	}

	private function fetch( $key, $path, array $query, $cached, $timeout ) {
		$etag = $cached ? (string) $cached['etag'] : '';
		$res  = $this->api->storefront_read( $path, $query, $etag, $timeout );
		$code = is_wp_error( $res ) ? 0 : (int) $res['status'];

		if ( 304 === $code && $cached ) {
			$cached['fetched_at'] = time();
			set_transient( $key, $cached, self::KEEP );
			return array( 'body' => $cached['body'] );
		}
		if ( 200 === $code && is_array( $res['body'] ) ) {
			set_transient(
				$key,
				array(
					'body'       => $res['body'],
					'etag'       => (string) $res['etag'],
					'fetched_at' => time(),
				),
				self::KEEP
			);
			return array( 'body' => $res['body'] );
		}

		// The platform answered and said no: unpublished, gone or refused. An
		// old copy must not outlive that.
		$refusals = array(
			400 => 'bad_request',
			401 => 'denied',
			403 => 'denied',
			404 => 'not_found',
		);
		if ( isset( $refusals[ $code ] ) ) {
			set_transient( $key, array( 'reason' => $refusals[ $code ] ), self::BACKOFF );
			return array( 'reason' => $refusals[ $code ] );
		}

		// Down, throttled or erroring. The stale copy, if any, stays.
		if ( 0 === $code || 429 === $code || $code >= 500 ) {
			set_transient( $this->down_key(), 1, self::BACKOFF );
		}
		if ( $cached ) {
			return array( 'body' => $cached['body'] );
		}
		set_transient( $key, array( 'reason' => 'unavailable' ), self::BACKOFF );
		return array( 'reason' => 'unavailable' );
	}

	private function queue_refresh( $key, $path, array $query ) {
		$lock = $key . '_lock';
		if ( get_transient( $this->down_key() ) || get_transient( $lock ) ) {
			return;
		}
		set_transient( $lock, 1, self::LOCK );
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::ACTION, array( $path, $query ), SELLAIGO_AS_GROUP );
		} else {
			wp_schedule_single_event( time(), self::ACTION, array( $path, $query ) );
		}
	}

	private function generation() {
		return (int) get_option( self::GEN_OPTION, 0 );
	}

	private function down_key() {
		return self::PREFIX . 'down_' . md5( $this->generation() . '|' . $this->settings->get_storefront_base() . '|' . $this->settings->get_api_base() );
	}

	/** Changing the store, the host or the token must never serve the old answer. */
	public function key( $path, array $query = array() ) {
		ksort( $query );
		return self::PREFIX . md5(
			wp_json_encode(
				array(
					$this->generation(),
					$this->settings->get_storefront_base(),
					$this->settings->get_api_base(),
					$this->settings->get_sid(),
					md5( (string) $this->settings->get( 'storefront_token' ) ),
					$path,
					$query,
				)
			)
		);
	}
}
