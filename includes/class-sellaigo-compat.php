<?php
/**
 * What keeps a shop working that used this plugin under its earlier name
 * (AI Sooq, versions 2.x): the old class names, filters and queued jobs.
 *
 * The data itself is carried over once by SellAIGo_Install::migrate_legacy().
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Compat {

	/** Is a 2.x copy (installed in another folder) running beside this one? */
	public static function old_copy_active() {
		return defined( 'AISOOQ_VERSION' );
	}

	/** One admin notice, shown only to people who can act on it. */
	public static function notice( $message ) {
		add_action(
			'admin_notices',
			function () use ( $message ) {
				if ( ! current_user_can( 'activate_plugins' ) ) {
					return;
				}
				echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
			}
		);
	}

	public static function register() {
		// A theme may call AI_Sooq_Settings::store_profile() and friends.
		spl_autoload_register( array( __CLASS__, 'alias_class' ) );

		// Jobs queued before the update still carry the old hook names. Without
		// this they would run into nothing and be marked failed.
		foreach ( SellAIGo_Install::QUEUED_ACTIONS as $hook ) {
			add_action(
				'aisooq_' . substr( $hook, strlen( 'sellaigo_' ) ),
				function ( ...$args ) use ( $hook ) {
					do_action_ref_array( $hook, $args ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- one of our own hooks, listed in QUEUED_ACTIONS.
				},
				10,
				5
			);
		}
	}

	/** @param string $class */
	public static function alias_class( $class ) {
		if ( 0 !== strpos( $class, 'AI_Sooq_' ) ) {
			return;
		}
		$current = 'SellAIGo_' . substr( $class, strlen( 'AI_Sooq_' ) );
		if ( class_exists( $current, false ) ) {
			class_alias( $current, $class );
		}
	}

	/**
	 * Run code that a shop hooked to a filter under the plugin's earlier name.
	 *
	 * @param string $name  Filter name without a prefix, e.g. `order_payload`.
	 * @param mixed  $value Value after the current filter ran.
	 * @param mixed  ...$args
	 * @return mixed
	 */
	public static function old_filter( $name, $value, ...$args ) {
		$old = 'aisooq_' . $name;
		if ( ! has_filter( $old ) ) {
			return $value;
		}
		return apply_filters_deprecated( $old, array_merge( array( $value ), $args ), '3.0.0', 'sellaigo_' . $name ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the plugin's own earlier name.
	}
}
