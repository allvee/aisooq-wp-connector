<?php
/**
 * "SellAIGo" column in the WooCommerce orders list. Shows a green
 * "Synced" badge once an order carries the platform id, otherwise a per-order
 * "Sync" button that force-pushes just that order. Works on both the legacy
 * (posts) orders screen and the HPOS (`wc-orders`) screen.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Required here rather than relying on the main file's load order: every colour
// below comes from it, and a missing class would be a fatal on a merchant's
// orders screen.
require_once __DIR__ . '/class-sellaigo-palette.php';

class SellAIGo_Orders_Column {

	const COL   = 'sellaigo_sync';
	const NONCE = 'sellaigo_order_col';

	/**
	 * The palette entries footer_js() seeds and then paints with.
	 *
	 * Four of the five are WordPress's own colours rather than SellAIGo's, on
	 * purpose — see the comment inside the style block and SellAIGo_Palette::WP.
	 * Kept as a constant so tests/test-palette-drift.php can prove that every
	 * `var(--sellaigo-*)` in that block is actually seeded by it; one that is not
	 * resolves to nothing and the icon loses its colour silently.
	 */
	const STYLE_COLOURS = array(
		'wp-link',
		'wp-link-wash',
		'wp-link-hover',
		'wp-muted',
		'num-ok',
	);

	/** @var SellAIGo_Settings */
	private $settings;
	/** @var SellAIGo_Logger */
	private $logger;

	public function __construct( SellAIGo_Settings $settings, SellAIGo_Logger $logger ) {
		$this->settings = $settings;
		$this->logger   = $logger;
	}

	public function register() {
		// Legacy (posts) orders table.
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_column' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_legacy' ), 20, 2 );
		// HPOS (custom-table) orders table.
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_column' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'render_hpos' ), 20, 2 );
		// Click handler (inline, only on the orders screen) + the AJAX endpoint.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_sellaigo_order_sync', array( $this, 'ajax_sync_order' ) );
	}

	/** Insert the column right after the order Status column (fallback: append). */
	public function add_column( $columns ) {
		$label = __( 'SellAIGo', 'sellaigo-for-woocommerce' );
		$out   = array();
		foreach ( $columns as $key => $value ) {
			$out[ $key ] = $value;
			if ( 'order_status' === $key ) {
				$out[ self::COL ] = $label;
			}
		}
		if ( ! isset( $out[ self::COL ] ) ) {
			$out[ self::COL ] = $label;
		}
		return $out;
	}

	/** Legacy screen passes ($column, $post_id). */
	public function render_legacy( $column, $post_id ) {
		if ( self::COL === $column ) {
			echo $this->cell( wc_get_order( $post_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- cell() escapes.
		}
	}

	/** HPOS screen passes ($column, $order). */
	public function render_hpos( $column, $order ) {
		if ( self::COL === $column ) {
			echo $this->cell( $order ); // phpcs:ignore WordPress.Security.EscapeOutput -- cell() escapes.
		}
	}

	/**
	 * Synced badge + Resync, or the first-time Sync button.
	 *
	 * A synced order used to be a dead end: the badge was all you got, so the
	 * only way to push a corrected address or an edited line was to wait for
	 * the next status change to trigger a re-push. The server has always
	 * force-synced (`sync_one` ignores prior state and the platform upserts on
	 * externalId), so this exposes what the endpoint already did.
	 */
	private function cell( $order ) {
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return '';
		}
		$id          = (string) $order->get_id();
		$platform_id = (string) $order->get_meta( SELLAIGO_META_ID );

		if ( '' !== $platform_id ) {
			$at    = (string) $order->get_meta( SELLAIGO_META_SYNCED_AT );
			$title = trim( sprintf( 'Platform #%s %s', $platform_id, $at ? '· ' . $at : '' ) );
			/*
			 * Icons, at the same size as the courier column's, because this cell
			 * sits beside it and two neighbouring columns of differently-shaped
			 * controls read as two different kinds of thing. The words are not
			 * lost — every one of them survives in `aria-label` and `title`,
			 * which is also where the platform id and sync time live.
			 *
			 * `role="img"` on the state mark: a bare <span aria-label> is not
			 * announced by screen readers without one.
			 */
			return '<span class="sellaigo-order-cell">'
				. '<span class="sellaigo-order-synced" role="img" title="' . esc_attr( $title ) . '" aria-label="'
				. esc_attr__( 'Synced', 'sellaigo-for-woocommerce' ) . '">'
				. '<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span></span>'
				. '<button type="button" class="button-link sellaigo-sync-order sellaigo-order-icon is-resync" data-order="'
				. esc_attr( $id ) . '" title="'
				. esc_attr__( 'Push this order again — use after editing the address or items', 'sellaigo-for-woocommerce' )
				. '" aria-label="' . esc_attr__( 'Resync', 'sellaigo-for-woocommerce' ) . '">'
				. '<span class="dashicons dashicons-update" aria-hidden="true"></span></button>'
				. '</span>';
		}

		return '<span class="sellaigo-order-cell">'
			. '<button type="button" class="button-link sellaigo-sync-order sellaigo-order-icon" data-order="'
			. esc_attr( $id ) . '" title="'
			. esc_attr__( 'Push this order to SellAIGo now', 'sellaigo-for-woocommerce' )
			. '" aria-label="' . esc_attr__( 'Sync', 'sellaigo-for-woocommerce' ) . '">'
			. '<span class="dashicons dashicons-cloud-upload" aria-hidden="true"></span></button>'
			. '</span>';
	}

	/** The Sync button's script and look, on the orders list only. */
	public function enqueue_assets() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'edit-shop_order', 'woocommerce_page_wc-orders' ), true ) ) {
			return;
		}
		SellAIGo_Admin_Shell::enqueue_style( 'admin-orders', SellAIGo_Palette::vars( self::STYLE_COLOURS, 'body' ) );
		SellAIGo_Admin_Shell::enqueue_script(
			'admin-orders',
			'SellAIGoOrders',
			array(
				'nonce'   => wp_create_nonce( self::NONCE ),
				'syncing' => __( 'Syncing…', 'sellaigo-for-woocommerce' ),
				'synced'  => __( 'Synced', 'sellaigo-for-woocommerce' ),
				'resync'  => __( 'Resync', 'sellaigo-for-woocommerce' ),
				'failed'  => __( 'Sync failed', 'sellaigo-for-woocommerce' ),
			)
		);
	}

	/** Force-sync a single order (per-order Sync button). */
	public function ajax_sync_order() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'edit_shop_orders' ) && ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'sellaigo-for-woocommerce' ) ), 403 );
		}
		if ( ! $this->settings->is_active() ) {
			wp_send_json_error( array( 'message' => __( 'Connection is paused. Activate it first.', 'sellaigo-for-woocommerce' ) ) );
		}
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		if ( ! $order_id ) {
			wp_send_json_error( array( 'message' => __( 'Missing order.', 'sellaigo-for-woocommerce' ) ) );
		}
		$res = SellAIGo_Plugin::instance()->order_sync()->sync_one( $order_id );
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( array( 'message' => $res['message'] ) );
		}
		wp_send_json_success( array( 'message' => $res['message'], 'id' => isset( $res['id'] ) ? $res['id'] : '' ) );
	}
}
