<?php
/**
 * Parcels in wp-admin: the Parcel column and bulk actions of the orders list,
 * the box on an order, printing, and the "Couriers" screen.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Parcels_Admin {

	const PARENT_SLUG = SellAIGo_Settings::PAGE_SLUG;
	const PAGE_SLUG   = 'sellaigo-couriers';
	const CAPABILITY  = 'manage_woocommerce';
	/** Booking and printing are daily work, so whoever may edit orders may do them. */
	const ORDERS_CAP  = 'edit_shop_orders';
	const NONCE       = 'sellaigo_parcels';
	const SAVE        = 'sellaigo_parcels_save';
	const PRINT       = 'sellaigo_print';
	const COL         = 'sellaigo_parcel';

	/** Screens that hold orders: the two lists and the two edit pages. */
	const SCREENS = array( 'edit-shop_order', 'shop_order', 'woocommerce_page_wc-orders' );

	/** Where the couriers' own accounts are kept. */
	const COURIERS_URL = 'https://admin.sellaigo.com/settings/courier';

	/** @var SellAIGo_Settings */
	private $settings;
	/** @var SellAIGo_Parcels */
	private $parcels;
	/** @var SellAIGo_Sms */
	private $sms;

	public function __construct( SellAIGo_Settings $settings, SellAIGo_Parcels $parcels, SellAIGo_Sms $sms ) {
		$this->settings = $settings;
		$this->parcels  = $parcels;
		$this->sms      = $sms;
	}

	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_post_' . self::SAVE, array( $this, 'save' ) );
		if ( ! SellAIGo_Parcel_Options::get( 'enabled' ) ) {
			return;
		}
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_column' ), 25 );
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_column' ), 25 );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'column' ), 20, 2 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'column' ), 20, 2 );
		foreach ( array( 'edit-shop_order', 'woocommerce_page_wc-orders' ) as $list ) {
			add_filter( 'bulk_actions-' . $list, array( $this, 'bulk_actions' ) );
			add_filter( 'handle_bulk_actions-' . $list, array( $this, 'handle_bulk' ), 10, 3 );
		}
		add_action( 'admin_notices', array( $this, 'queued_notice' ) );
		add_action( 'add_meta_boxes', array( $this, 'add_box' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'wp_ajax_sellaigo_parcel_book', array( $this, 'ajax_book' ) );
		add_action( 'wp_ajax_sellaigo_parcel_cancel', array( $this, 'ajax_cancel' ) );
		add_action( 'admin_post_' . self::PRINT, array( $this, 'print_orders' ) );
	}

	/* ── The orders list ─────────────────────────────────────────────────── */

	public function add_column( $columns ) {
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$out[ self::COL ] = __( 'Parcel', 'sellaigo-for-woocommerce' );
			}
		}
		return $out + array( self::COL => __( 'Parcel', 'sellaigo-for-woocommerce' ) );
	}

	/** @param int|WC_Order $order The old list hands over an id, the new one the order. */
	public function column( $column, $order ) {
		if ( self::COL !== $column ) {
			return;
		}
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order );
		if ( $order instanceof WC_Order ) {
			$this->cell( $order );
		}
	}

	/** Where the parcel is, or the button that books one. */
	private function cell( WC_Order $order ) {
		$parcel = SellAIGo_Parcels::parcel( $order );
		echo '<span class="sellaigo-parcel" data-order="' . esc_attr( $order->get_id() ) . '">';
		if ( $parcel ) {
			echo '<strong>' . esc_html( SellAIGo_Parcels::status_text( $parcel ) ) . '</strong><br />';
			$words = trim( SellAIGo_Parcels::courier_name( $parcel ) . ' ' . SellAIGo_Parcels::tracking_code( $parcel ) );
			if ( ! empty( $parcel['trackingUrl'] ) ) {
				echo '<a href="' . esc_url( $parcel['trackingUrl'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $words ) . '</a>';
			} else {
				echo esc_html( $words );
			}
		}
		if ( ! SellAIGo_Parcels::is_booked( $parcel ) && ! $order->has_status( array( 'cancelled', 'refunded', 'failed', 'trash', 'completed' ) ) ) {
			echo ' <button type="button" class="button button-small" data-sellaigo-book>' . esc_html__( 'Book', 'sellaigo-for-woocommerce' ) . '</button>';
		}
		echo '</span>';
	}

	public function bulk_actions( $actions ) {
		$actions['sellaigo_book'] = __( 'SellAIGo: book parcels (default courier)', 'sellaigo-for-woocommerce' );
		foreach ( $this->parcels->bookable() as $slug => $name ) {
			/* translators: %s: courier name. */
			$actions[ 'sellaigo_book_' . $slug ] = sprintf( __( 'SellAIGo: book with %s', 'sellaigo-for-woocommerce' ), $name );
		}
		$actions['sellaigo_print_label']   = __( 'SellAIGo: print labels', 'sellaigo-for-woocommerce' );
		$actions['sellaigo_print_invoice'] = __( 'SellAIGo: print invoices', 'sellaigo-for-woocommerce' );
		$actions['sellaigo_print_packing'] = __( 'SellAIGo: print packing slips', 'sellaigo-for-woocommerce' );
		return $actions;
	}

	/** WordPress has checked the list's own nonce before this runs. */
	public function handle_bulk( $redirect, $action, $ids ) {
		if ( 0 !== strpos( (string) $action, 'sellaigo_' ) || ! current_user_can( self::ORDERS_CAP ) ) {
			return $redirect;
		}
		if ( 0 === strpos( $action, 'sellaigo_print_' ) ) {
			return self::print_url( (array) $ids, substr( $action, strlen( 'sellaigo_print_' ) ) );
		}
		if ( 0 === strpos( $action, 'sellaigo_book' ) ) {
			$partner = ltrim( substr( $action, strlen( 'sellaigo_book' ) ), '_' );
			return add_query_arg( 'sellaigo_queued', $this->parcels->queue( (array) $ids, $partner ), $redirect );
		}
		return $redirect;
	}

	public function queued_notice() {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, self::SCREENS, true ) || ! isset( $_GET['sellaigo_queued'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$count = absint( wp_unslash( $_GET['sellaigo_queued'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		echo '<div class="notice notice-info is-dismissible"><p>' . esc_html(
			sprintf(
				/* translators: %d: number of orders. */
				_n( '%d parcel is being booked. Reload this page in a minute; a refusal is written on its order.', '%d parcels are being booked. Reload this page in a minute; a refusal is written on its order.', $count, 'sellaigo-for-woocommerce' ),
				$count
			)
		) . '</p></div>';
	}

	/* ── One order ───────────────────────────────────────────────────────── */

	public function add_box() {
		foreach ( array( 'shop_order', 'woocommerce_page_wc-orders' ) as $screen ) {
			add_meta_box( 'sellaigo-parcel', __( 'Parcel', 'sellaigo-for-woocommerce' ), array( $this, 'box' ), $screen, 'side', 'high' );
		}
	}

	public function box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$parcel = SellAIGo_Parcels::parcel( $order );
		echo '<div class="sellaigo-parcel" data-order="' . esc_attr( $order->get_id() ) . '">';
		if ( $parcel ) {
			echo '<p><strong>' . esc_html( SellAIGo_Parcels::status_text( $parcel ) ) . '</strong><br />' . esc_html( trim( SellAIGo_Parcels::courier_name( $parcel ) . ' ' . SellAIGo_Parcels::tracking_code( $parcel ) ) ) . '</p>';
			if ( ! empty( $parcel['trackingUrl'] ) ) {
				echo '<p><a href="' . esc_url( $parcel['trackingUrl'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Track the parcel', 'sellaigo-for-woocommerce' ) . '</a></p>';
			}
		}
		if ( SellAIGo_Parcels::is_booked( $parcel ) ) {
			if ( in_array( $parcel['status'], array( 'in_review', 'pending', 'hold' ), true ) ) {
				echo '<p><button type="button" class="button" data-sellaigo-cancel>' . esc_html__( 'Take the parcel back', 'sellaigo-for-woocommerce' ) . '</button></p>';
			}
		} else {
			echo '<p><select data-sellaigo-courier aria-label="' . esc_attr__( 'Courier', 'sellaigo-for-woocommerce' ) . '"><option value="">' . esc_html__( 'Default courier', 'sellaigo-for-woocommerce' ) . '</option>';
			foreach ( $this->parcels->bookable() as $slug => $name ) {
				echo '<option value="' . esc_attr( $slug ) . '">' . esc_html( $name ) . '</option>';
			}
			echo '</select> <button type="button" class="button button-primary" data-sellaigo-book>' . esc_html__( 'Book', 'sellaigo-for-woocommerce' ) . '</button></p>';
		}
		echo '<p>';
		foreach ( array(
			'label'   => __( 'Label', 'sellaigo-for-woocommerce' ),
			'invoice' => __( 'Invoice', 'sellaigo-for-woocommerce' ),
			'packing' => __( 'Packing slip', 'sellaigo-for-woocommerce' ),
		) as $document => $words ) {
			echo '<a class="button" target="_blank" href="' . esc_url( self::print_url( array( $order->get_id() ), $document ) ) . '">' . esc_html( $words ) . '</a> ';
		}
		echo '</p></div>';
	}

	public function assets() {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, self::SCREENS, true ) ) {
			return;
		}
		SellAIGo_Admin_Shell::enqueue_script(
			'admin-parcels',
			'SellAIGoParcels',
			array(
				'nonce'  => wp_create_nonce( self::NONCE ),
				'busy'   => __( 'Booking…', 'sellaigo-for-woocommerce' ),
				'failed' => __( 'SellAIGo could not be reached. Try again.', 'sellaigo-for-woocommerce' ),
				'sure'   => __( 'Press again to take it back', 'sellaigo-for-woocommerce' ),
			)
		);
	}

	public function ajax_book() {
		$order   = $this->posted_order();
		$partner = isset( $_POST['partner'] ) ? sanitize_key( wp_unslash( $_POST['partner'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- posted_order() checked it.
		$this->answer( $this->parcels->book( $order, $partner ), $order );
	}

	public function ajax_cancel() {
		$order = $this->posted_order();
		$this->answer( $this->parcels->cancel( $order ), $order );
	}

	/** @return WC_Order The order a button was pressed for. Ends the request when it may not be touched. */
	private function posted_order() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( self::ORDERS_CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'sellaigo-for-woocommerce' ) ), 403 );
		}
		$order = wc_get_order( isset( $_POST['order'] ) ? absint( wp_unslash( $_POST['order'] ) ) : 0 );
		if ( ! $order instanceof WC_Order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'sellaigo-for-woocommerce' ) ) );
		}
		return $order;
	}

	/** @param true|WP_Error $result */
	private function answer( $result, WC_Order $order ) {
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		$parcel = SellAIGo_Parcels::parcel( wc_get_order( $order->get_id() ) );
		wp_send_json_success( array( 'text' => trim( SellAIGo_Parcels::status_text( $parcel ) . ' · ' . SellAIGo_Parcels::courier_name( $parcel ) . ' ' . SellAIGo_Parcels::tracking_code( $parcel ) ) ) );
	}

	/* ── Printing ────────────────────────────────────────────────────────── */

	/** @param int[] $ids */
	private static function print_url( array $ids, $document ) {
		return add_query_arg(
			array(
				'action'   => self::PRINT,
				'document' => $document,
				'orders'   => implode( ',', array_map( 'intval', $ids ) ),
				'_wpnonce' => wp_create_nonce( self::PRINT ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	public function print_orders() {
		check_admin_referer( self::PRINT );
		if ( ! current_user_can( self::ORDERS_CAP ) ) {
			wp_die( esc_html__( 'Permission denied.', 'sellaigo-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		$document = isset( $_GET['document'] ) ? sanitize_key( wp_unslash( $_GET['document'] ) ) : '';
		$ids      = isset( $_GET['orders'] ) ? wp_parse_id_list( sanitize_text_field( wp_unslash( $_GET['orders'] ) ) ) : array();
		if ( ! in_array( $document, array( 'label', 'invoice', 'packing' ), true ) ) {
			wp_die( esc_html__( 'Nothing to print.', 'sellaigo-for-woocommerce' ), '', array( 'response' => 400, 'back_link' => true ) );
		}
		if ( count( $ids ) > SellAIGo_Parcels::MAX_PRINTED ) {
			/* translators: %d: most orders in one print. */
			wp_die( esc_html( sprintf( __( 'Print up to %d orders at a time.', 'sellaigo-for-woocommerce' ), SellAIGo_Parcels::MAX_PRINTED ) ), '', array( 'response' => 400, 'back_link' => true ) );
		}
		$pdf = $this->parcels->pdf( $ids, $document );
		if ( is_wp_error( $pdf ) || 0 !== strpos( $pdf, '%PDF' ) ) {
			wp_die( esc_html( is_wp_error( $pdf ) ? $pdf->get_error_message() : __( 'SellAIGo sent no PDF. Try again.', 'sellaigo-for-woocommerce' ) ), '', array( 'response' => 502, 'back_link' => true ) );
		}
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: inline; filename="' . $document . '.pdf"' );
		header( 'Content-Length: ' . strlen( $pdf ) );
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a PDF, sent as one.
		exit;
	}

	/* ── The screen ──────────────────────────────────────────────────────── */

	public function add_menu() {
		add_submenu_page(
			self::PARENT_SLUG,
			__( 'Couriers', 'sellaigo-for-woocommerce' ),
			'<span class="dashicons dashicons-car" style="font-size:17px;width:17px;height:17px;vertical-align:-3px;"></span> ' . __( 'Couriers', 'sellaigo-for-woocommerce' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	public function save() {
		check_admin_referer( self::SAVE );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Permission denied.', 'sellaigo-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		$raw = isset( $_POST['parcels'] ) && is_array( $_POST['parcels'] ) ? wp_unslash( $_POST['parcels'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize() below cleans every value.
		update_option( SellAIGo_Parcel_Options::OPTION, SellAIGo_Parcel_Options::sanitize( $raw ) );
		delete_transient( SellAIGo_Parcels::COURIERS );
		SellAIGo_Sms::forget();
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&saved=1' ) );
		exit;
	}

	public function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$shell = array(
			'slug'     => self::PAGE_SLUG,
			'title'    => __( 'Couriers', 'sellaigo-for-woocommerce' ),
			'settings' => $this->settings,
		);
		SellAIGo_Admin_Shell::open( $shell );
		if ( isset( $_GET['saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			SellAIGo_Admin_Shell::note( 'check-circle', __( 'Saved.', 'sellaigo-for-woocommerce' ) );
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sellaigo-panel">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE ); ?>" />
			<?php
			wp_nonce_field( self::SAVE );
			$this->parcels_card();
			$this->couriers_card();
			$this->print_card();
			$this->sms_card();
			?>
			<p><button type="submit" class="sellaigo-btn sellaigo-btn--primary"><?php esc_html_e( 'Save', 'sellaigo-for-woocommerce' ); ?></button></p>
		</form>
		<?php
		SellAIGo_Admin_Shell::close( $shell );
	}

	private function parcels_card() {
		SellAIGo_Form_Fields::card_open(
			__( 'Parcels', 'sellaigo-for-woocommerce' ),
			__( 'Book one order or many from the orders list, and see where each parcel is. News comes about every ten minutes.', 'sellaigo-for-woocommerce' )
		);
		SellAIGo_Form_Fields::check( 'parcels[enabled]', __( 'Book and follow parcels here', 'sellaigo-for-woocommerce' ), SellAIGo_Parcel_Options::get( 'enabled' ) );
		SellAIGo_Form_Fields::check( 'parcels[complete]', __( 'Mark the order completed when the courier delivers it', 'sellaigo-for-woocommerce' ), SellAIGo_Parcel_Options::get( 'complete' ) );
		SellAIGo_Form_Fields::check( 'parcels[show_tracking]', __( 'Show the parcel to the customer, on the order page and in emails', 'sellaigo-for-woocommerce' ), SellAIGo_Parcel_Options::get( 'show_tracking' ) );
		SellAIGo_Form_Fields::card_close();
	}

	private function couriers_card() {
		SellAIGo_Form_Fields::card_open(
			__( 'Your couriers', 'sellaigo-for-woocommerce' ),
			__( 'Your accounts with the couriers are kept in SellAIGo, never in WordPress.', 'sellaigo-for-woocommerce' )
		);
		$couriers = $this->parcels->couriers( true );
		if ( is_wp_error( $couriers ) ) {
			SellAIGo_Admin_Shell::note( 'warning-circle', $couriers->get_error_message(), 'warn' );
		} else {
			echo '<div class="sellaigo-tablewrap"><table class="sellaigo-table"><tbody>';
			foreach ( $couriers as $courier ) {
				$state = __( 'Not connected', 'sellaigo-for-woocommerce' );
				if ( ! empty( $courier['isDefault'] ) && ! empty( $courier['isActive'] ) ) {
					$state = __( 'In use, default', 'sellaigo-for-woocommerce' );
				} elseif ( ! empty( $courier['isActive'] ) ) {
					$state = __( 'In use', 'sellaigo-for-woocommerce' );
				} elseif ( ! empty( $courier['connected'] ) ) {
					$state = __( 'Connected, switched off', 'sellaigo-for-woocommerce' );
				}
				echo '<tr><td>' . esc_html( isset( $courier['name'] ) ? $courier['name'] : '' ) . '</td><td>' . esc_html( $state ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '<p><a class="sellaigo-btn sellaigo-btn--secondary" href="' . esc_url( self::COURIERS_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Connect couriers in SellAIGo', 'sellaigo-for-woocommerce' ) . '</a></p>';
		SellAIGo_Form_Fields::card_close();
	}

	private function print_card() {
		SellAIGo_Form_Fields::card_open(
			__( 'Labels and invoices', 'sellaigo-for-woocommerce' ),
			__( 'Drawn with the template you chose in SellAIGo, under Settings, Invoice templates.', 'sellaigo-for-woocommerce' )
		);
		echo '<div class="sellaigo-pair">';
		SellAIGo_Form_Fields::select( 'parcels[label_paper]', __( 'Paper for labels', 'sellaigo-for-woocommerce' ), SellAIGo_Parcel_Options::get( 'label_paper' ), SellAIGo_Parcel_Options::papers() );
		SellAIGo_Form_Fields::select( 'parcels[invoice_paper]', __( 'Paper for invoices and packing slips', 'sellaigo-for-woocommerce' ), SellAIGo_Parcel_Options::get( 'invoice_paper' ), SellAIGo_Parcel_Options::papers() );
		echo '</div>';
		SellAIGo_Form_Fields::card_close();
	}

	private function sms_card() {
		SellAIGo_Form_Fields::card_open(
			__( 'Texts to the customer', 'sellaigo-for-woocommerce' ),
			__( 'SellAIGo texts the customer when a parcel is with the courier, out for delivery, delivered or returned. Here you can add one when the order is placed. What they cost is on the SMS screen.', 'sellaigo-for-woocommerce' )
		);
		if ( SellAIGo_Parcel_Options::get( 'sms_placed' ) && ! $this->sms->ready() ) {
			SellAIGo_Admin_Shell::note( 'warning-circle', $this->sms->why_not(), 'warn' );
		}
		$text = (string) SellAIGo_Parcel_Options::get( 'sms_placed_text' );
		$text = '' !== $text ? $text : SellAIGo_Parcel_Options::default_text();
		SellAIGo_Form_Fields::check( 'parcels[sms_placed]', __( 'Text the customer when an order is placed', 'sellaigo-for-woocommerce' ), SellAIGo_Parcel_Options::get( 'sms_placed' ) );
		SellAIGo_Form_Fields::input(
			'parcels[sms_placed_text]',
			__( 'Text', 'sellaigo-for-woocommerce' ),
			SellAIGo_Parcel_Options::get( 'sms_placed_text' ),
			array(
				'placeholder' => SellAIGo_Parcel_Options::default_text(),
				'help'        => $this->sms->cost( SellAIGo_Sms::example( $text ) ) . ' ' . __( '{shop}, {order}, {name} and {total} are filled in. Each 70 letters in Bangla, or 160 in English, is one SMS.', 'sellaigo-for-woocommerce' ),
			)
		);
		SellAIGo_Form_Fields::card_close();
	}
}
