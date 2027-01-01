<?php
/**
 * The "Google Sheets" screen.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Sheet_Admin {

	const PARENT_SLUG = SellAIGo_Settings::PAGE_SLUG;
	const PAGE_SLUG   = 'sellaigo-sheet';
	const CAPABILITY  = 'manage_woocommerce';
	const SAVE        = 'sellaigo_sheet_save';

	/** @var SellAIGo_Settings */
	private $settings;
	/** @var SellAIGo_Sheet */
	private $sheet;

	public function __construct( SellAIGo_Settings $settings, SellAIGo_Sheet $sheet ) {
		$this->settings = $settings;
		$this->sheet    = $sheet;
	}

	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_post_' . self::SAVE, array( $this, 'save' ) );
	}

	public function add_menu() {
		add_submenu_page(
			self::PARENT_SLUG,
			__( 'Google Sheets', 'sellaigo-for-woocommerce' ),
			'<span class="dashicons dashicons-media-spreadsheet" style="font-size:17px;width:17px;height:17px;vertical-align:-3px;"></span> ' . __( 'Google Sheets', 'sellaigo-for-woocommerce' ),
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
		$url     = isset( $_POST['sheet_url'] ) ? esc_url_raw( trim( sanitize_text_field( wp_unslash( $_POST['sheet_url'] ) ) ) ) : '';
		$options = self::with_key();
		$valid   = SellAIGo_Sheet::is_script_url( $url );

		$options['url']     = $valid ? $url : '';
		$options['enabled'] = $valid && ! empty( $_POST['sheet_enabled'] ) ? 1 : 0;
		update_option( SellAIGo_Sheet::OPTION, $options, false );

		$result = '1';
		if ( '' !== $url && ! $valid ) {
			$result = 'url';
		} elseif ( $options['enabled'] && is_wp_error( $this->sheet->test() ) ) {
			$result = 'silent';
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&saved=' . $result ) );
		exit;
	}

	private static function with_key() {
		SellAIGo_Sheet::key();
		return SellAIGo_Sheet::options();
	}

	public function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$options = self::with_key();
		$saved   = isset( $_GET['saved'] ) ? sanitize_key( wp_unslash( $_GET['saved'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$shell   = array(
			'slug'     => self::PAGE_SLUG,
			'title'    => __( 'Google Sheets', 'sellaigo-for-woocommerce' ),
			'settings' => $this->settings,
		);
		SellAIGo_Admin_Shell::open( $shell );
		if ( 'url' === $saved ) {
			SellAIGo_Admin_Shell::note( 'warning-circle', __( 'That is not the address of a published Google script. It starts with https://script.google.com/macros/s/ and ends with /exec.', 'sellaigo-for-woocommerce' ), 'err' );
		} elseif ( 'silent' === $saved ) {
			SellAIGo_Admin_Shell::note( 'warning-circle', __( 'Saved, but the script did not answer as it should. Paste the script below again and publish it with access for "Anyone".', 'sellaigo-for-woocommerce' ), 'warn' );
		} elseif ( '' !== $saved ) {
			SellAIGo_Admin_Shell::note( 'check-circle', __( 'Saved.', 'sellaigo-for-woocommerce' ) );
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sellaigo-panel">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE ); ?>" />
			<?php
			wp_nonce_field( self::SAVE );
			SellAIGo_Form_Fields::card_open(
				__( 'Orders in your Google Sheet', 'sellaigo-for-woocommerce' ),
				__( 'Each order becomes a row, and the row follows its status. Customer names, phone numbers and addresses go to your own Google account.', 'sellaigo-for-woocommerce' )
			);
			SellAIGo_Form_Fields::check( 'sheet_enabled', __( 'Send orders to the sheet', 'sellaigo-for-woocommerce' ), $options['enabled'] );
			SellAIGo_Form_Fields::input( 'sheet_url', __( 'Web app URL', 'sellaigo-for-woocommerce' ), $options['url'], array( 'type' => 'url', 'placeholder' => 'https://script.google.com/macros/s/…/exec' ) );
			SellAIGo_Form_Fields::card_close();

			SellAIGo_Form_Fields::card_open( __( 'Once, in the sheet', 'sellaigo-for-woocommerce' ) );
			echo '<ol>';
			foreach ( array(
				__( 'Open your sheet, then Extensions, Apps Script.', 'sellaigo-for-woocommerce' ),
				__( 'Delete what is there, paste the script below and save.', 'sellaigo-for-woocommerce' ),
				__( 'Press Deploy, New deployment, Web app. Run it as yourself, with access for "Anyone".', 'sellaigo-for-woocommerce' ),
				__( 'Copy the Web app URL into the box above.', 'sellaigo-for-woocommerce' ),
			) as $step ) {
				echo '<li>' . esc_html( $step ) . '</li>';
			}
			echo '</ol>';
			?>
			<div class="sellaigo-field">
				<label class="h" for="sellaigo-sheet-script"><?php esc_html_e( 'Script', 'sellaigo-for-woocommerce' ); ?></label>
				<textarea id="sellaigo-sheet-script" class="code" rows="12" readonly><?php echo esc_textarea( SellAIGo_Sheet::script() ); ?></textarea>
				<p class="description"><?php esc_html_e( 'The key in it belongs to this shop. Share the script with nobody.', 'sellaigo-for-woocommerce' ); ?></p>
			</div>
			<?php SellAIGo_Form_Fields::card_close(); ?>
			<p><button type="submit" class="sellaigo-btn sellaigo-btn--primary"><?php esc_html_e( 'Save', 'sellaigo-for-woocommerce' ); ?></button></p>
		</form>
		<?php
		SellAIGo_Admin_Shell::close( $shell );
	}
}
