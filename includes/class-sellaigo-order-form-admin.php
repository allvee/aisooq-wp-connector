<?php
/**
 * The "Order form" screen, and the same choices on one product.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Order_Form_Admin {

	const PARENT_SLUG = SellAIGo_Settings::PAGE_SLUG;
	const PAGE_SLUG   = 'sellaigo-order-form';
	const CAPABILITY  = 'manage_woocommerce';
	const SAVE        = 'sellaigo_order_form_save';
	const PANEL       = 'sellaigo_order_form_panel';

	/** @var SellAIGo_Settings */
	private $settings;
	/** @var SellAIGo_Sms */
	private $sms;

	public function __construct( SellAIGo_Settings $settings, SellAIGo_Sms $sms ) {
		$this->settings = $settings;
		$this->sms      = $sms;
	}

	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_post_' . self::SAVE, array( $this, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		if ( SellAIGo_Order_Form_Options::get( 'enabled' ) ) {
			add_filter( 'woocommerce_product_data_tabs', array( $this, 'product_tab' ) );
			add_action( 'woocommerce_product_data_panels', array( $this, 'product_panel' ) );
			add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_product' ) );
		}
	}

	public function add_menu() {
		add_submenu_page(
			self::PARENT_SLUG,
			__( 'Order form', 'sellaigo-for-woocommerce' ),
			'<span class="dashicons dashicons-feedback" style="font-size:17px;width:17px;height:17px;vertical-align:-3px;"></span> ' . __( 'Order form', 'sellaigo-for-woocommerce' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/** WooCommerce's product search box needs WooCommerce's own script and style. */
	public function assets( $hook ) {
		if ( false !== strpos( (string) $hook, self::PAGE_SLUG ) ) {
			wp_enqueue_script( 'wc-enhanced-select' );
			wp_enqueue_style( 'woocommerce_admin_styles' );
		}
	}

	public function save() {
		check_admin_referer( self::SAVE );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Permission denied.', 'sellaigo-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		$raw = isset( $_POST['form'] ) && is_array( $_POST['form'] ) ? wp_unslash( $_POST['form'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize() below cleans every value.
		update_option( SellAIGo_Order_Form_Options::OPTION, SellAIGo_Order_Form_Options::sanitize( $raw ) );
		SellAIGo_Sms::forget();
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&saved=1' ) );
		exit;
	}

	public function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$o     = SellAIGo_Order_Form_Options::all();
		$shell = array(
			'slug'     => self::PAGE_SLUG,
			'title'    => __( 'Order form', 'sellaigo-for-woocommerce' ),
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
			$this->form_card( $o );
			$this->offers_card( $o );
			$this->limits_card( $o );
			$this->confirm_card( $o );
			?>
			<p><button type="submit" class="sellaigo-btn sellaigo-btn--primary"><?php esc_html_e( 'Save', 'sellaigo-for-woocommerce' ); ?></button></p>
		</form>
		<?php
		SellAIGo_Admin_Shell::close( $shell );
	}

	private function form_card( array $o ) {
		SellAIGo_Form_Fields::card_open(
			__( 'Form', 'sellaigo-for-woocommerce' ),
			__( 'The customer writes a name, a phone number, the full address and a note, and pays on delivery. It becomes an ordinary WooCommerce order.', 'sellaigo-for-woocommerce' )
		);
		SellAIGo_Form_Fields::check( 'form[enabled]', __( 'Show the order form on product pages', 'sellaigo-for-woocommerce' ), $o['enabled'] );
		SellAIGo_Form_Fields::check( 'form[hide_cart]', __( 'Hide the "Add to cart" button where the form is shown', 'sellaigo-for-woocommerce' ), $o['hide_cart'] );
		SellAIGo_Form_Fields::check( 'form[sticky]', __( 'Keep an order button at the bottom of the screen', 'sellaigo-for-woocommerce' ), $o['sticky'] );
		echo '<div class="sellaigo-pair">';
		SellAIGo_Form_Fields::select(
			'form[placement]',
			__( 'Where', 'sellaigo-for-woocommerce' ),
			$o['placement'],
			array(
				'inline' => __( 'On the page, under the product', 'sellaigo-for-woocommerce' ),
				'popup'  => __( 'In a popup, behind a button', 'sellaigo-for-woocommerce' ),
			),
			__( 'Anywhere else: [sellaigo_order_form product="123"]', 'sellaigo-for-woocommerce' )
		);
		SellAIGo_Form_Fields::select(
			'form[language]',
			__( 'Language', 'sellaigo-for-woocommerce' ),
			$o['language'],
			array(
				'auto' => __( 'Same as the site', 'sellaigo-for-woocommerce' ),
				'bn'   => 'বাংলা',
				'en'   => 'English',
			)
		);
		SellAIGo_Form_Fields::input( 'form[title]', __( 'Title', 'sellaigo-for-woocommerce' ), $o['title'], array( 'placeholder' => SellAIGo_Order_Form_Options::text( 'title' ) ) );
		SellAIGo_Form_Fields::input( 'form[button]', __( 'Button', 'sellaigo-for-woocommerce' ), $o['button'], array( 'placeholder' => SellAIGo_Order_Form_Options::text( 'button' ) ) );
		SellAIGo_Form_Fields::input( 'form[accent]', __( 'Button colour', 'sellaigo-for-woocommerce' ), $o['accent'], array( 'type' => 'color' ) );
		SellAIGo_Form_Fields::select(
			'form[delivery]',
			__( 'Delivery charge', 'sellaigo-for-woocommerce' ),
			$o['delivery'],
			array(
				'auto'   => __( 'Worked out from the address', 'sellaigo-for-woocommerce' ),
				'choose' => __( 'The customer chooses, when there are several', 'sellaigo-for-woocommerce' ),
			),
			__( 'Charges come from WooCommerce, Settings, Shipping. The district is read from the address.', 'sellaigo-for-woocommerce' )
		);
		echo '</div>';
		SellAIGo_Form_Fields::card_close();
	}

	private function offers_card( array $o ) {
		SellAIGo_Form_Fields::card_open(
			__( 'Quantity offers', 'sellaigo-for-woocommerce' ),
			__( 'For every product ordered with the form. A product can have its own, or none, under Product data, Order form.', 'sellaigo-for-woocommerce' )
		);
		SellAIGo_Form_Fields::tiers( 'form[tiers]', $o['tiers'] );
		SellAIGo_Form_Fields::card_close();

		SellAIGo_Form_Fields::card_open( __( 'One-tick add-on', 'sellaigo-for-woocommerce' ) );
		echo '<div class="sellaigo-pair">';
		SellAIGo_Form_Fields::product( 'form[upsell_id]', __( 'Product to offer', 'sellaigo-for-woocommerce' ), (int) $o['upsell_id'], __( 'Shown only while it is in stock.', 'sellaigo-for-woocommerce' ) );
		SellAIGo_Form_Fields::input( 'form[upsell_percent]', __( 'Percent off', 'sellaigo-for-woocommerce' ), $o['upsell_percent'], array( 'type' => 'number', 'min' => 0, 'max' => 100, 'step' => 'any' ) );
		echo '</div>';
		SellAIGo_Form_Fields::card_close();
	}

	private function limits_card( array $o ) {
		SellAIGo_Form_Fields::card_open( __( 'Limits', 'sellaigo-for-woocommerce' ), __( '0 means no limit.', 'sellaigo-for-woocommerce' ) );
		echo '<div class="sellaigo-pair">';
		SellAIGo_Form_Fields::input( 'form[max_qty]', __( 'Most pieces of one product in an order', 'sellaigo-for-woocommerce' ), $o['max_qty'], array( 'type' => 'number', 'min' => 0, 'help' => __( 'Holds in the ordinary cart too.', 'sellaigo-for-woocommerce' ) ) );
		SellAIGo_Form_Fields::input( 'form[min_total]', __( 'Smallest order, before delivery', 'sellaigo-for-woocommerce' ), $o['min_total'], array( 'type' => 'number', 'min' => 0, 'step' => 'any' ) );
		echo '</div>';
		echo '<p class="description">' . esc_html__( 'How often one person may order is set under Settings, Fraud & courier (repeat orders).', 'sellaigo-for-woocommerce' ) . '</p>';
		SellAIGo_Form_Fields::card_close();
	}

	private function confirm_card( array $o ) {
		SellAIGo_Form_Fields::card_open(
			__( 'Confirm by SMS', 'sellaigo-for-woocommerce' ),
			__( 'Your SMS company charges for each SMS. When none can be sent, the order goes on without it.', 'sellaigo-for-woocommerce' )
		);
		if ( SellAIGo_Order_Form_Options::CONFIRM_CODE === $o['confirm'] && ! SellAIGo_Sms::can_text_strangers() ) {
			SellAIGo_Admin_Shell::note( 'warning-circle', __( 'No code is being sent: SellAIGo does not send codes for WordPress shops yet, and no SMS plugin on this site offers to (filter: sellaigo_send_sms). Orders go on as usual meanwhile.', 'sellaigo-for-woocommerce' ), 'warn' );
		}
		if ( SellAIGo_Order_Form_Options::CONFIRM_LINK === $o['confirm'] && ! $this->sms->ready() ) {
			SellAIGo_Admin_Shell::note( 'warning-circle', __( 'No SMS is going out: set up an SMS sender in SellAIGo, under Plugins, SMS. Orders go on as usual meanwhile.', 'sellaigo-for-woocommerce' ), 'warn' );
		}
		SellAIGo_Form_Fields::select(
			'form[confirm]',
			__( 'Ask the customer', 'sellaigo-for-woocommerce' ),
			$o['confirm'],
			array(
				SellAIGo_Order_Form_Options::CONFIRM_OFF  => __( 'Do not ask', 'sellaigo-for-woocommerce' ),
				SellAIGo_Order_Form_Options::CONFIRM_CODE => __( 'For a code, before the order (order form only)', 'sellaigo-for-woocommerce' ),
				SellAIGo_Order_Form_Options::CONFIRM_LINK => __( 'With a link, after the order (every cash-on-delivery order)', 'sellaigo-for-woocommerce' ),
			)
		);
		SellAIGo_Form_Fields::check( 'form[confirm_new]', __( 'Only numbers with no earlier order that went ahead', 'sellaigo-for-woocommerce' ), $o['confirm_new'] );
		SellAIGo_Form_Fields::input(
			'form[link_hours]',
			__( 'Hours the link works', 'sellaigo-for-woocommerce' ),
			$o['link_hours'],
			array(
				'type' => 'number',
				'min'  => SellAIGo_Order_Form_Options::LINK_HOURS_MIN,
				'max'  => SellAIGo_Order_Form_Options::LINK_HOURS_MAX,
			)
		);
		SellAIGo_Form_Fields::check( 'form[link_cancel]', __( 'Cancel the order when nobody answers the link in that time', 'sellaigo-for-woocommerce' ), $o['link_cancel'] );
		SellAIGo_Form_Fields::card_close();
	}

	/* ── One product ─────────────────────────────────────────────────────── */

	public function product_tab( $tabs ) {
		$tabs['sellaigo_order_form'] = array(
			'label'    => __( 'Order form', 'sellaigo-for-woocommerce' ),
			'target'   => self::PANEL,
			'class'    => array( 'show_if_simple', 'show_if_variable' ),
			'priority' => 75,
		);
		return $tabs;
	}

	public function product_panel() {
		global $post;
		$own     = SellAIGo_Offers::product_choices( $post->ID );
		$choices = array(
			SellAIGo_Offers::FOLLOW => __( 'Same as the shop', 'sellaigo-for-woocommerce' ),
			SellAIGo_Offers::OWN    => __( 'Its own, below', 'sellaigo-for-woocommerce' ),
			SellAIGo_Offers::NONE   => __( 'None', 'sellaigo-for-woocommerce' ),
		);
		echo '<div id="' . esc_attr( self::PANEL ) . '" class="panel woocommerce_options_panel hidden"><div class="options_group">';
		woocommerce_wp_select( array( 'id' => 'sellaigo_offer_offers', 'name' => 'sellaigo_offer[offers]', 'label' => __( 'Quantity offers', 'sellaigo-for-woocommerce' ), 'options' => $choices, 'value' => $own['offers'] ) );
		SellAIGo_Form_Fields::tiers( 'sellaigo_offer[tiers]', $own['tiers'] );
		echo '</div><div class="options_group">';
		woocommerce_wp_select( array( 'id' => 'sellaigo_offer_upsell', 'name' => 'sellaigo_offer[upsell]', 'label' => __( 'One-tick add-on', 'sellaigo-for-woocommerce' ), 'options' => $choices, 'value' => $own['upsell'] ) );
		echo '<div class="form-field" style="padding:0 20px 9px 12px">';
		SellAIGo_Form_Fields::product( 'sellaigo_offer[upsell_id]', __( 'Product to offer', 'sellaigo-for-woocommerce' ), (int) $own['upsell_id'] );
		echo '</div>';
		woocommerce_wp_text_input( array( 'id' => 'sellaigo_offer_percent', 'name' => 'sellaigo_offer[upsell_percent]', 'label' => __( 'Percent off', 'sellaigo-for-woocommerce' ), 'type' => 'number', 'value' => $own['upsell_percent'], 'custom_attributes' => array( 'min' => 0, 'max' => 100, 'step' => 'any' ) ) );
		woocommerce_wp_text_input( array( 'id' => 'sellaigo_offer_max', 'name' => 'sellaigo_offer[max_qty]', 'label' => __( 'Most pieces in an order', 'sellaigo-for-woocommerce' ), 'type' => 'number', 'value' => $own['max_qty'], 'custom_attributes' => array( 'min' => 0 ), 'description' => __( '0 follows the shop.', 'sellaigo-for-woocommerce' ) ) );
		echo '</div></div>';
	}

	/** @param WC_Product $product WooCommerce has checked the nonce and the right to edit it. */
	public function save_product( $product ) {
		if ( ! isset( $_POST['sellaigo_offer'] ) || ! is_array( $_POST['sellaigo_offer'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return;
		}
		$raw  = wp_unslash( $_POST['sellaigo_offer'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned value by value below.
		$pick = function ( $key ) use ( $raw ) {
			$value = isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? sanitize_key( $raw[ $key ] ) : '';
			return in_array( $value, array( SellAIGo_Offers::OWN, SellAIGo_Offers::NONE ), true ) ? $value : SellAIGo_Offers::FOLLOW;
		};
		$own  = array(
			'offers'         => $pick( 'offers' ),
			'tiers'          => SellAIGo_Order_Form_Options::clean_tiers( isset( $raw['tiers'] ) ? $raw['tiers'] : array() ),
			'upsell'         => $pick( 'upsell' ),
			'upsell_id'      => isset( $raw['upsell_id'] ) ? absint( $raw['upsell_id'] ) : 0,
			'upsell_percent' => isset( $raw['upsell_percent'] ) && is_numeric( $raw['upsell_percent'] ) ? max( 0, min( 100, (float) $raw['upsell_percent'] ) ) : 0,
			'max_qty'        => isset( $raw['max_qty'] ) ? absint( $raw['max_qty'] ) : 0,
		);
		if ( SellAIGo_Offers::product_choices( 0 ) == $own ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- nothing chosen, nothing kept.
			$product->delete_meta_data( SellAIGo_Offers::META );
			return;
		}
		$product->update_meta_data( SellAIGo_Offers::META, $own );
	}
}
