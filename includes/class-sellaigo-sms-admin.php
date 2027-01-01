<?php
/**
 * The SMS screen: what is left, what one costs, what was sent, and the way to
 * recharge. SellAIGo keeps the balance and takes the payment on its own site;
 * nothing is paid, and no figure is written, here.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Sms_Admin {

	const PARENT_SLUG = SellAIGo_Settings::PAGE_SLUG;
	const PAGE_SLUG   = 'sellaigo-sms';
	const CAPABILITY  = 'manage_woocommerce';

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
	}

	public function add_menu() {
		add_submenu_page(
			self::PARENT_SLUG,
			__( 'SMS', 'sellaigo-for-woocommerce' ),
			'<span class="dashicons dashicons-testimonial" style="font-size:17px;width:17px;height:17px;vertical-align:-3px;"></span> ' . __( 'SMS', 'sellaigo-for-woocommerce' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	public function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$shell = array(
			'slug'     => self::PAGE_SLUG,
			'title'    => __( 'SMS', 'sellaigo-for-woocommerce' ),
			'settings' => $this->settings,
		);
		SellAIGo_Admin_Shell::open( $shell );
		echo '<div class="sellaigo-panel">';
		$this->body();
		echo '</div>';
		SellAIGo_Admin_Shell::close( $shell );
	}

	private function body() {
		if ( ! $this->settings->is_active() ) {
			SellAIGo_Admin_Shell::note( 'info', __( 'Connect your shop to SellAIGo first, under Settings.', 'sellaigo-for-woocommerce' ), 'warn' );
			return;
		}
		$account = $this->sms->account_now();
		if ( is_wp_error( $account ) || empty( $account['balance'] ) ) {
			SellAIGo_Admin_Shell::note( 'warning-circle', is_wp_error( $account ) ? $account->get_error_message() : __( 'SellAIGo does not answer right now. Try again in a minute.', 'sellaigo-for-woocommerce' ), 'warn' );
			return;
		}
		$balance = $account['balance'];
		if ( 'balance' !== $balance['state'] ) {
			SellAIGo_Form_Fields::card_open( __( 'SMS', 'sellaigo-for-woocommerce' ), self::without_balance( $balance['state'] ) );
			SellAIGo_Form_Fields::card_close();
			return;
		}
		$this->balance_card( $balance, isset( $account['rechargeUrl'] ) ? (string) $account['rechargeUrl'] : '' );
		$this->history_card( isset( $account['history'] ) && is_array( $account['history'] ) ? $account['history'] : array() );
	}

	private static function without_balance( $state ) {
		if ( 'own_account' === $state ) {
			return __( 'Your SMS go through the SMS account you set up in SellAIGo. That company charges you; nothing is paid to SellAIGo.', 'sellaigo-for-woocommerce' );
		}
		return 'not_set_up' === $state
			? __( 'No SMS can be sent yet: no SMS account is set up in SellAIGo.', 'sellaigo-for-woocommerce' )
			: __( 'Your SMS are not paid from a balance. Nothing to recharge.', 'sellaigo-for-woocommerce' );
	}

	private function balance_card( array $balance, $recharge_url ) {
		$left = (int) $balance['left'];
		if ( 0 === $left ) {
			SellAIGo_Admin_Shell::note( 'warning-circle', __( 'No SMS left, so none are sent. Orders go on as usual.', 'sellaigo-for-woocommerce' ), 'warn' );
		} elseif ( $left <= (int) $balance['lowSms'] ) {
			/* translators: %d: number of SMS. */
			SellAIGo_Admin_Shell::note( 'warning-circle', sprintf( __( '%d SMS left.', 'sellaigo-for-woocommerce' ), $left ), 'warn' );
		}
		SellAIGo_Form_Fields::card_open(
			__( 'Balance', 'sellaigo-for-woocommerce' ),
			__( 'A long SMS counts as several: each holds 70 letters in Bangla, 160 in English. An SMS the phone company refuses is given back.', 'sellaigo-for-woocommerce' )
		);
		$rows = array(
			__( 'SMS left', 'sellaigo-for-woocommerce' )         => number_format_i18n( $left ),
			__( 'Free SMS', 'sellaigo-for-woocommerce' )         => number_format_i18n( (int) $balance['freeLeft'] ),
			__( 'Bought', 'sellaigo-for-woocommerce' )           => SellAIGo_Sms::taka( $balance['balancePaisa'] ),
			__( 'Price of one SMS', 'sellaigo-for-woocommerce' ) => SellAIGo_Sms::taka( $balance['pricePaisa'] ),
			__( 'Sent this month', 'sellaigo-for-woocommerce' )  => number_format_i18n( (int) $balance['sentThisMonth'] ),
		);
		echo '<div class="sellaigo-tablewrap"><table class="sellaigo-table"><tbody>';
		foreach ( $rows as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
		if ( 0 === strpos( $recharge_url, 'https://' ) ) {
			echo '<p><a class="sellaigo-btn sellaigo-btn--primary" href="' . esc_url( $recharge_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Recharge in SellAIGo', 'sellaigo-for-woocommerce' ) . '</a></p>';
			/* translators: %s: smallest recharge, such as ৳500. */
			echo '<p class="description">' . esc_html( sprintf( __( 'From %s. It shows here as soon as the payment is confirmed.', 'sellaigo-for-woocommerce' ), SellAIGo_Sms::taka( $balance['recharge']['minPaisa'] ) ) ) . '</p>';
		}
		SellAIGo_Form_Fields::card_close();
	}

	private function history_card( array $rows ) {
		SellAIGo_Form_Fields::card_open( __( 'History', 'sellaigo-for-woocommerce' ), $rows ? '' : __( 'Nothing yet.', 'sellaigo-for-woocommerce' ) );
		if ( $rows ) {
			echo '<div class="sellaigo-tablewrap"><table class="sellaigo-table"><thead><tr>';
			foreach ( array( __( 'When', 'sellaigo-for-woocommerce' ), __( 'What', 'sellaigo-for-woocommerce' ), __( 'SMS', 'sellaigo-for-woocommerce' ), __( 'Amount', 'sellaigo-for-woocommerce' ), __( 'Left after', 'sellaigo-for-woocommerce' ) ) as $head ) {
				echo '<th>' . esc_html( $head ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $rows as $row ) {
				$this->history_row( $row );
			}
			echo '</tbody></table></div>';
		}
		SellAIGo_Form_Fields::card_close();
	}

	private function history_row( array $row ) {
		$kinds = array(
			'free'            => __( 'Free SMS', 'sellaigo-for-woocommerce' ),
			'recharge'        => __( 'Recharge', 'sellaigo-for-woocommerce' ),
			'recharge_refund' => __( 'Recharge refunded', 'sellaigo-for-woocommerce' ),
			'usage'           => __( 'Sent', 'sellaigo-for-woocommerce' ),
			'refund'          => __( 'Not sent, given back', 'sellaigo-for-woocommerce' ),
			'adjustment'      => __( 'Changed by SellAIGo', 'sellaigo-for-woocommerce' ),
		);
		$what  = isset( $kinds[ $row['kind'] ] ) ? $kinds[ $row['kind'] ] : $row['kind'];
		if ( 'adjustment' === $row['kind'] && ! empty( $row['note'] ) ) {
			$what .= ': ' . $row['note'];
		}
		$sms   = (int) $row['sms'] ? (int) $row['sms'] : (int) $row['freeDelta'];
		$cells = array(
			wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $row['createdAt'] ) ),
			$what,
			$sms ? number_format_i18n( $sms ) : '',
			(int) $row['paisaDelta'] ? SellAIGo_Sms::taka( $row['paisaDelta'] ) : '',
			/* translators: 1: free SMS left, 2: money left. */
			sprintf( __( '%1$d free, %2$s', 'sellaigo-for-woocommerce' ), (int) $row['freeAfter'], SellAIGo_Sms::taka( $row['paisaAfter'] ) ),
		);
		echo '<tr><td>' . implode( '</td><td>', array_map( 'esc_html', $cells ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each cell is escaped.
	}
}
