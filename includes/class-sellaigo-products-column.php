<?php
/**
 * "SellAIGo" column in the WooCommerce products list. Shows a green
 * "Synced" badge once a product carries the platform id, otherwise a per-row
 * "Sync" button that force-pushes just that product. (Products are a CPT, so
 * only the classic posts list — no HPOS equivalent.)
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Products_Column {

	const COL   = 'sellaigo_sync';
	const NONCE = 'sellaigo_product_col';

	/** @var SellAIGo_Settings */
	private $settings;
	/** @var SellAIGo_Logger */
	private $logger;

	public function __construct( SellAIGo_Settings $settings, SellAIGo_Logger $logger ) {
		$this->settings = $settings;
		$this->logger   = $logger;
	}

	public function register() {
		add_filter( 'manage_edit-product_columns', array( $this, 'add_column' ) );
		add_action( 'manage_product_posts_custom_column', array( $this, 'render' ), 20, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_sellaigo_product_sync', array( $this, 'ajax_sync_product' ) );
	}

	/** Insert the column right after the SKU column (fallback: append). */
	public function add_column( $columns ) {
		$label = __( 'SellAIGo', 'sellaigo-for-woocommerce' );
		$out   = array();
		foreach ( $columns as $key => $value ) {
			$out[ $key ] = $value;
			if ( 'sku' === $key ) {
				$out[ self::COL ] = $label;
			}
		}
		if ( ! isset( $out[ self::COL ] ) ) {
			$out[ self::COL ] = $label;
		}
		return $out;
	}

	public function render( $column, $post_id ) {
		if ( self::COL === $column ) {
			echo $this->cell( (int) $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput -- cell() escapes.
		}
	}

	/** Synced badge, or the per-product Sync button. */
	private function cell( $post_id ) {
		$platform_id = (string) get_post_meta( $post_id, SellAIGo_Product_Sync::PLATFORM_META, true );
		if ( '' !== $platform_id ) {
			return '<span class="sellaigo-prod-synced" style="color:#00844a;font-weight:600;white-space:nowrap;" title="' . esc_attr( 'Platform #' . $platform_id ) . '">&#10003; ' . esc_html__( 'Synced', 'sellaigo-for-woocommerce' ) . '</span>';
		}
		return '<button type="button" class="button button-small sellaigo-sync-product" data-product="' . esc_attr( (string) $post_id ) . '">' . esc_html__( 'Sync', 'sellaigo-for-woocommerce' ) . '</button>';
	}

	/** The Sync button's script, on the products list only. */
	public function enqueue_assets() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'edit-product' !== $screen->id ) {
			return;
		}
		SellAIGo_Admin_Shell::enqueue_script(
			'admin-products',
			'SellAIGoProducts',
			array(
				'nonce'   => wp_create_nonce( self::NONCE ),
				'syncing' => __( 'Syncing…', 'sellaigo-for-woocommerce' ),
				'synced'  => __( 'Synced', 'sellaigo-for-woocommerce' ),
				'failed'  => __( 'Sync failed', 'sellaigo-for-woocommerce' ),
			)
		);
	}

	/** Force-sync a single product (per-row Sync button). */
	public function ajax_sync_product() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'edit_products' ) && ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'sellaigo-for-woocommerce' ) ), 403 );
		}
		if ( ! $this->settings->is_active() ) {
			wp_send_json_error( array( 'message' => __( 'Connection is paused. Activate it first.', 'sellaigo-for-woocommerce' ) ) );
		}
		$product_id = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
		if ( ! $product_id ) {
			wp_send_json_error( array( 'message' => __( 'Missing product.', 'sellaigo-for-woocommerce' ) ) );
		}
		$res = SellAIGo_Plugin::instance()->product_sync()->sync_one( $product_id );
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( array( 'message' => $res['message'] ) );
		}
		wp_send_json_success( array( 'message' => $res['message'], 'id' => isset( $res['id'] ) ? $res['id'] : '' ) );
	}
}
