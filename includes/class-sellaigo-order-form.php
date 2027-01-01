<?php
/**
 * The cash-on-delivery order form on a product page: one name box, phone, full
 * address and a note. Inline under the product, in a popup, or anywhere with
 * the `[sellaigo_order_form]` shortcode. Off until the merchant switches it on.
 *
 * The form works inside the shop and needs no SellAIGo connection.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Order_Form {

	const SHORTCODE = 'sellaigo_order_form';
	const NONCE     = 'sellaigo_order_form';

	/** Calls one address may make in ten minutes. Bangladeshi mobile networks share addresses, so these are wide. */
	const QUOTES_PER_WINDOW = 400;
	const ORDERS_PER_WINDOW = 30;
	const WINDOW            = 600;

	/** Variations offered in the form's own list. */
	const MAX_OPTIONS = 60;

	/** @var SellAIGo_Order_Builder */
	private $builder;
	/** @var SellAIGo_Fraud */
	private $fraud;
	/** @var SellAIGo_Order_Confirm */
	private $confirm;
	/** @var SellAIGo_Logger */
	private $logger;

	/** @var array<int,bool> Products whose form is on this page already. */
	private $drawn = array();

	public function __construct( SellAIGo_Order_Builder $builder, SellAIGo_Fraud $fraud, SellAIGo_Order_Confirm $confirm, SellAIGo_Logger $logger ) {
		$this->builder = $builder;
		$this->fraud   = $fraud;
		$this->confirm = $confirm;
		$this->logger  = $logger;
	}

	public function register() {
		// Always known to WordPress, so a switched-off form leaves no raw shortcode on a page.
		add_shortcode( self::SHORTCODE, array( $this, 'shortcode' ) );
		if ( ! SellAIGo_Order_Form_Options::get( 'enabled' ) ) {
			return;
		}
		add_action( 'woocommerce_after_add_to_cart_form', array( $this, 'on_product_page' ), 5 );
		add_filter( 'body_class', array( $this, 'body_class' ) );
		foreach ( array( 'nonce', 'quote', 'place' ) as $call ) {
			add_action( 'wp_ajax_sellaigo_form_' . $call, array( $this, 'ajax_' . $call ) );
			add_action( 'wp_ajax_nopriv_sellaigo_form_' . $call, array( $this, 'ajax_' . $call ) );
		}
	}

	/* ── Drawing ─────────────────────────────────────────────────────────── */

	public function body_class( $classes ) {
		if ( SellAIGo_Order_Form_Options::get( 'hide_cart' ) && is_product() ) {
			$product = wc_get_product( get_queried_object_id() );
			// Never hide the only way to buy a product this form cannot sell.
			if ( $product && $this->options_of( $product ) ) {
				$classes[] = 'sellaigo-form-only';
			}
		}
		return $classes;
	}

	public function on_product_page() {
		global $product;
		if ( $product instanceof WC_Product ) {
			echo $this->html( $product, SellAIGo_Order_Form_Options::get( 'placement' ), (bool) SellAIGo_Order_Form_Options::get( 'sticky' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() escapes.
		}
	}

	/** `[sellaigo_order_form product="123" placement="popup"]`; without a product, the one the page is about. */
	public function shortcode( $atts ) {
		if ( ! SellAIGo_Order_Form_Options::get( 'enabled' ) ) {
			return '';
		}
		$atts    = shortcode_atts( array( 'product' => 0, 'placement' => 'inline' ), $atts, self::SHORTCODE );
		$product = wc_get_product( absint( $atts['product'] ) ? absint( $atts['product'] ) : get_the_ID() );
		return $product ? $this->html( $product, 'popup' === $atts['placement'] ? 'popup' : 'inline', false ) : '';
	}

	/**
	 * What can be ordered of a product: itself, or its variations.
	 *
	 * @return array<int,string> Id => name. Empty when this form cannot sell it.
	 */
	private function options_of( WC_Product $product ) {
		if ( ! $product->is_type( 'variable' ) ) {
			return SellAIGo_Offers::can_be_ordered( $product ) ? array( $product->get_id() => $product->get_name() ) : array();
		}
		$out = array();
		foreach ( array_slice( $product->get_visible_children(), 0, self::MAX_OPTIONS ) as $id ) {
			$variation = wc_get_product( $id );
			if ( $variation && SellAIGo_Offers::can_be_ordered( $variation ) ) {
				$out[ $id ] = wc_get_formatted_variation( $variation, true, false ) . ' · ' . SellAIGo_Order_Builder::money( wc_get_price_to_display( $variation ) );
			}
		}
		return $out;
	}

	/** @return string The form, or '' when the product cannot be ordered with it. */
	private function html( WC_Product $product, $placement, $sticky ) {
		$id      = $product->get_id();
		$options = $this->options_of( $product );
		if ( ! $options || isset( $this->drawn[ $id ] ) ) {
			return '';
		}
		$this->drawn[ $id ] = true;
		$this->assets();

		$popup  = 'popup' === $placement;
		$button = (string) SellAIGo_Order_Form_Options::get( 'button' );
		$button = '' !== $button ? $button : SellAIGo_Order_Form_Options::text( 'button' );
		$title  = (string) SellAIGo_Order_Form_Options::get( 'title' );
		$title  = '' !== $title ? $title : SellAIGo_Order_Form_Options::text( 'title' );
		$accent = (string) SellAIGo_Order_Form_Options::get( 'accent' );
		$style  = '--sof-accent:' . $accent . ';--sof-on-accent:' . self::ink_on( $accent );

		ob_start();
		?>
		<div class="sellaigo-of" data-sellaigo-form="<?php echo esc_attr( $id ); ?>" lang="<?php echo esc_attr( SellAIGo_Order_Form_Options::language() ); ?>" style="<?php echo esc_attr( $style ); ?>">
			<?php if ( $popup ) : ?>
				<button type="button" class="sellaigo-of__open" data-of-open><?php echo esc_html( $button ); ?></button>
				<dialog class="sellaigo-of__dialog" aria-labelledby="sellaigo-of-title-<?php echo esc_attr( $id ); ?>">
			<?php endif; ?>
			<?php $this->form( $product, $options, $title, $button, $popup ); ?>
			<?php if ( $popup ) : ?>
				</dialog>
			<?php endif; ?>
			<?php if ( $sticky ) : ?>
				<div class="sellaigo-of__sticky" data-of-sticky hidden>
					<span class="sellaigo-of__stickyname"><?php echo esc_html( $product->get_name() ); ?></span>
					<button type="button" class="sellaigo-of__open" data-of-open><?php echo esc_html( $button ); ?></button>
				</div>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private function form( WC_Product $product, array $options, $title, $button, $popup ) {
		$id     = $product->get_id();
		$field  = 'sellaigo-of-' . $id . '-';
		$single = ! $product->is_type( 'variable' );
		$tiers  = SellAIGo_Offers::tiers( $product );
		$extra  = SellAIGo_Offers::upsell( $product );
		$max    = SellAIGo_Offers::max_qty( $product );
		?>
		<form class="sellaigo-of__form" novalidate>
			<input type="hidden" name="product_id" value="<?php echo esc_attr( $id ); ?>" />
			<div class="sellaigo-of__head">
				<h3 class="sellaigo-of__title" id="sellaigo-of-title-<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $title ); ?></h3>
				<?php if ( $popup ) : ?>
					<button type="button" class="sellaigo-of__close" data-of-close aria-label="<?php echo esc_attr( SellAIGo_Order_Form_Options::text( 'close' ) ); ?>">&times;</button>
				<?php endif; ?>
			</div>

			<div class="sellaigo-of__fields" data-of-details>
				<?php if ( ! $single ) : ?>
					<p class="sellaigo-of__field">
						<label for="<?php echo esc_attr( $field ); ?>variation"><?php echo esc_html( SellAIGo_Order_Form_Options::text( 'option' ) ); ?></label>
						<select id="<?php echo esc_attr( $field ); ?>variation" name="variation_id">
							<?php foreach ( $options as $option_id => $name ) : ?>
								<option value="<?php echo esc_attr( $option_id ); ?>"><?php echo esc_html( $name ); ?></option>
							<?php endforeach; ?>
						</select>
						<span class="sellaigo-of__error" data-of-error="variation"></span>
					</p>
				<?php endif; ?>

				<?php if ( $tiers ) : ?>
					<div class="sellaigo-of__tiers">
						<?php foreach ( $tiers as $tier ) : ?>
							<button type="button" class="sellaigo-of__tier" data-of-tier="<?php echo esc_attr( $tier['qty'] ); ?>" aria-pressed="false"><?php echo esc_html( self::tier_text( $tier ) ); ?></button>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>

				<div class="sellaigo-of__field sellaigo-of__field--qty">
					<label for="<?php echo esc_attr( $field ); ?>qty"><?php echo esc_html( SellAIGo_Order_Form_Options::text( 'quantity' ) ); ?></label>
					<span class="sellaigo-of__qty">
						<button type="button" data-of-step="-1" aria-label="<?php echo esc_attr( SellAIGo_Order_Form_Options::text( 'less' ) ); ?>">&minus;</button>
						<input type="number" id="<?php echo esc_attr( $field ); ?>qty" name="qty" value="1" min="1" <?php echo $max ? 'max="' . esc_attr( $max ) . '"' : ''; ?> inputmode="numeric" />
						<button type="button" data-of-step="1" aria-label="<?php echo esc_attr( SellAIGo_Order_Form_Options::text( 'more' ) ); ?>">+</button>
					</span>
					<span class="sellaigo-of__error" data-of-error="quantity"></span>
				</div>

				<?php
				$this->text_field( $field, 'name', 'autocomplete="name"' );
				$this->text_field( $field, 'phone', 'autocomplete="tel" inputmode="tel"' );
				?>
				<p class="sellaigo-of__field">
					<label for="<?php echo esc_attr( $field ); ?>address"><?php echo esc_html( SellAIGo_Order_Form_Options::text( 'address' ) ); ?></label>
					<textarea id="<?php echo esc_attr( $field ); ?>address" name="address" rows="2" maxlength="400" autocomplete="street-address" placeholder="<?php echo esc_attr( SellAIGo_Order_Form_Options::text( 'address_hint' ) ); ?>"></textarea>
					<span class="sellaigo-of__error" data-of-error="address"></span>
				</p>
				<fieldset class="sellaigo-of__field sellaigo-of__areas" data-of-areas hidden>
					<legend><?php echo esc_html( SellAIGo_Order_Form_Options::text( 'delivery' ) ); ?></legend>
					<div data-of-arealist></div>
					<span class="sellaigo-of__error" data-of-error="rate"></span>
				</fieldset>
				<p class="sellaigo-of__field">
					<label for="<?php echo esc_attr( $field ); ?>note"><?php echo esc_html( SellAIGo_Order_Form_Options::text( 'note' ) ); ?></label>
					<input type="text" id="<?php echo esc_attr( $field ); ?>note" name="note" maxlength="300" />
				</p>
				<?php // A person never sees this box; only a script that fills in everything does. ?>
				<p class="sellaigo-of__trap" aria-hidden="true"><label><?php esc_html_e( 'Leave this empty', 'sellaigo-for-woocommerce' ); ?> <input type="text" name="website" tabindex="-1" autocomplete="off" /></label></p>

				<?php if ( $extra ) : ?>
					<label class="sellaigo-of__upsell">
						<input type="checkbox" name="upsell" value="1" />
						<?php echo $extra['product']->get_image( 'thumbnail', array( 'alt' => '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce's own image markup. ?>
						<span><?php echo esc_html( self::upsell_text( $extra ) ); ?></span>
					</label>
				<?php endif; ?>

				<dl class="sellaigo-of__sum" data-of-sum hidden></dl>
			</div>

			<div class="sellaigo-of__message" data-of-message role="alert"></div>
			<button type="submit" class="sellaigo-of__submit"><?php echo esc_html( $button ); ?></button>
			<p class="sellaigo-of__cod"><?php echo esc_html( SellAIGo_Order_Form_Options::text( 'cod' ) ); ?></p>
		</form>
		<?php
	}

	/** @param string $attributes Literal attributes, never anything typed. */
	private function text_field( $prefix, $name, $attributes ) {
		?>
		<p class="sellaigo-of__field">
			<label for="<?php echo esc_attr( $prefix . $name ); ?>"><?php echo esc_html( SellAIGo_Order_Form_Options::text( $name ) ); ?></label>
			<input type="text" id="<?php echo esc_attr( $prefix . $name ); ?>" name="<?php echo esc_attr( $name ); ?>" maxlength="100" <?php echo $attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literals above. ?> />
			<span class="sellaigo-of__error" data-of-error="<?php echo esc_attr( $name ); ?>"></span>
		</p>
		<?php
	}

	private static function tier_text( array $tier ) {
		if ( $tier['value'] <= 0 ) {
			return SellAIGo_Order_Form_Options::text( 'tier_free', $tier['qty'] );
		}
		$saving = 'fixed' === $tier['type'] ? SellAIGo_Order_Builder::money( $tier['value'] ) : (float) $tier['value'] . '%';
		return SellAIGo_Order_Form_Options::text( $tier['free_delivery'] ? 'tier_both' : 'tier_save', $tier['qty'], $saving );
	}

	private static function upsell_text( array $extra ) {
		$price = (float) wc_get_price_including_tax( $extra['product'] ) * ( 1 - $extra['percent'] / 100 );
		return SellAIGo_Order_Form_Options::text( 'upsell', $extra['product']->get_name(), SellAIGo_Order_Builder::money( $price ) );
	}

	/** Black or white, whichever reads on this colour. */
	private static function ink_on( $hex ) {
		$hex = ltrim( $hex, '#' );
		$hex = 3 === strlen( $hex ) ? $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2] : $hex;
		$sum = 0.299 * hexdec( substr( $hex, 0, 2 ) ) + 0.587 * hexdec( substr( $hex, 2, 2 ) ) + 0.114 * hexdec( substr( $hex, 4, 2 ) );
		return $sum > 150 ? '#000000' : '#ffffff';
	}

	private function assets() {
		wp_enqueue_style( 'sellaigo-order-form', SELLAIGO_URL . 'assets/css/sellaigo-order-form.css', array(), SELLAIGO_VERSION );
		wp_enqueue_script( 'sellaigo-order-form', SELLAIGO_URL . 'assets/js/sellaigo-order-form.js', array(), SELLAIGO_VERSION, true );
		wp_localize_script(
			'sellaigo-order-form',
			'SellAIGoOrderForm',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE ),
				'sending' => SellAIGo_Order_Form_Options::text( 'sending' ),
				'failed'  => SellAIGo_Order_Form_Options::text( 'failed' ),
			)
		);
	}

	/* ── Answering ───────────────────────────────────────────────────────── */

	/** A fresh nonce: a cached page carries one that has run out. */
	public function ajax_nonce() {
		nocache_headers();
		wp_send_json_success( array( 'nonce' => wp_create_nonce( self::NONCE ) ) );
	}

	/** What the order costs, as the shopper changes it. */
	public function ajax_quote() {
		$this->guard( 'quote', self::QUOTES_PER_WINDOW );
		$priced = $this->builder->price( $this->input() );
		if ( is_wp_error( $priced ) ) {
			$this->refuse( $priced->get_error_code(), $priced->get_error_message() );
		}
		wp_send_json_success( $this->summary( $priced ) );
	}

	/** Place the order, or answer with what is still missing. */
	public function ajax_place() {
		$this->guard( 'place', self::ORDERS_PER_WINDOW );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked it.
		if ( ! empty( $_POST['website'] ) ) {
			$this->refuse( 'form', SellAIGo_Order_Form_Options::text( 'failed' ) );
		}
		$input = $this->input();
		foreach ( self::missing( $input ) as $field => $message ) {
			$this->refuse( $field, $message );
		}

		$lock = 'sellaigo_form_' . md5( $input['phone'] );
		if ( ! self::lock( $lock ) ) {
			$this->refuse( 'form', SellAIGo_Order_Form_Options::text( 'too_many' ) );
		}
		try {
			$answer = $this->place( $input );
		} catch ( \Throwable $e ) {
			$this->logger->error( 'Order form failed: ' . $e->getMessage() );
			$answer = new WP_Error( 'form', SellAIGo_Order_Form_Options::text( 'failed' ) );
		}
		self::unlock( $lock );

		if ( is_wp_error( $answer ) ) {
			$this->refuse( $answer->get_error_code(), $answer->get_error_message() );
		}
		wp_send_json_success( $answer );
	}

	/**
	 * @param array $input Checked input.
	 * @return array|WP_Error `redirect` once the order is made, or `challenge` while a code is due.
	 */
	public function place( array $input ) {
		// A double tap, or a retry after a dropped answer, sends the same token:
		// it gets the order it already has.
		$token_key = '' !== $input['token'] ? 'sellaigo_formorder_' . md5( $input['token'] ) : '';
		$earlier   = $token_key ? wc_get_order( (int) get_transient( $token_key ) ) : null;
		if ( $earlier ) {
			return array( 'redirect' => $earlier->get_checkout_order_received_url() );
		}

		$priced = $this->builder->price( $input );
		if ( is_wp_error( $priced ) ) {
			return $priced;
		}
		if ( $priced['delivery']['choose'] && ! $priced['delivery']['rate'] ) {
			return new WP_Error( 'rate', SellAIGo_Order_Form_Options::text( 'need_delivery' ) );
		}
		// Asked again on the code's second round, because what was typed may have changed.
		$refusal = $this->fraud->refusal_for( $this->builder->posted( $input ) );
		if ( '' !== $refusal ) {
			return new WP_Error( 'form', $refusal );
		}

		$without_code = false;
		if ( $this->confirm->wants_code( $input['phone'] ) ) {
			if ( '' === $input['challenge'] ) {
				$challenge = $this->confirm->send_code( $input['phone'] );
				if ( is_wp_error( $challenge ) ) {
					return new WP_Error( 'form', $challenge->get_error_message() );
				}
				if ( '' !== $challenge ) {
					// The words of the code box come with the answer: a page holds
					// nothing of it until a code has really been sent.
					return array(
						'challenge' => $challenge,
						'label'     => SellAIGo_Order_Form_Options::text( 'code' ),
						'button'    => SellAIGo_Order_Form_Options::text( 'code_button' ),
						'text'      => SellAIGo_Order_Form_Options::text( 'code_sent', substr( $input['phone'], 0, 3 ) . '*****' . substr( $input['phone'], -3 ) ),
					);
				}
				$without_code = true;
			} else {
				$correct = $this->confirm->check_code( $input['challenge'], $input['code'], $input['phone'] );
				if ( false === $correct ) {
					return new WP_Error( 'code', SellAIGo_Order_Form_Options::text( 'code_wrong' ) );
				}
				$without_code = null === $correct;
			}
		}

		$order = $this->builder->create( $input, $priced );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		if ( $token_key ) {
			set_transient( $token_key, $order->get_id(), DAY_IN_SECONDS );
		}
		if ( $without_code ) {
			$order->add_order_note( __( 'This order has no confirmed SMS code: the SMS could not be sent, or the code could not be checked. The order went on without it.', 'sellaigo-for-woocommerce' ) );
		}
		return array( 'redirect' => $order->get_checkout_order_received_url() );
	}

	/** The nonce, and a ceiling per address. Answers and ends the request when either fails. */
	private function guard( $call, $limit ) {
		nocache_headers();
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			$this->refuse( 'nonce', SellAIGo_Order_Form_Options::text( 'expired' ) );
		}
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key   = 'sellaigo_form_' . $call . '_' . md5( $ip );
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			$this->refuse( 'form', SellAIGo_Order_Form_Options::text( 'too_many' ) );
		}
		set_transient( $key, $count + 1, self::WINDOW );
	}

	private function refuse( $field, $message ) {
		wp_send_json_error(
			array(
				'field'   => $field,
				'message' => $message,
			)
		);
	}

	/** @return array<string,mixed> The posted values, cleaned. */
	private function input() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() runs first.
		$text = function ( $key, $length ) {
			$value = isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : '';
			return trim( mb_substr( $value, 0, $length ) );
		};
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		return array(
			'product_id'   => absint( $text( 'product_id', 20 ) ),
			'variation_id' => absint( $text( 'variation_id', 20 ) ),
			'qty'          => absint( self::latin_digits( $text( 'qty', 8 ) ) ),
			'upsell'       => '1' === $text( 'upsell', 1 ),
			'rate'         => $text( 'rate', 100 ),
			'name'         => preg_replace( '/\s+/u', ' ', $text( 'name', 100 ) ),
			'phone'        => self::phone( $text( 'phone', 30 ) ),
			'address'      => preg_replace( '/\s+/u', ' ', $text( 'address', 400 ) ),
			'note'         => $text( 'note', 300 ),
			'token'        => preg_replace( '/[^A-Za-z0-9-]/', '', $text( 'token', 64 ) ),
			'challenge'    => preg_replace( '/[^A-Za-z0-9]/', '', $text( 'challenge', 64 ) ),
			'code'         => preg_replace( '/\D/', '', self::latin_digits( $text( 'code', 12 ) ) ),
		);
	}

	/** ০১৭… and 017… are the same number. */
	private static function latin_digits( $text ) {
		return strtr( $text, array_combine( array( '০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯' ), range( 0, 9 ) ) );
	}

	/** @return string The number as the shop's country writes it, or '' when it is not one. */
	public static function phone( $typed ) {
		$typed = self::latin_digits( (string) $typed );
		if ( 'BD' === WC()->countries->get_base_country() ) {
			$number = SellAIGo_Order_Courier::normalize_phone( $typed );
			return preg_match( '/^01[3-9]\d{8}$/', $number ) ? $number : '';
		}
		$digits = preg_replace( '/\D/', '', $typed );
		return WC_Validation::is_phone( $typed ) && strlen( $digits ) >= 6 ? trim( $typed ) : '';
	}

	/** @return array<string,string> Field => what to ask for, first one first. */
	private static function missing( array $input ) {
		$out = array();
		if ( mb_strlen( $input['name'] ) < 2 ) {
			$out['name'] = SellAIGo_Order_Form_Options::text( 'need_name' );
		}
		if ( '' === $input['phone'] ) {
			$out['phone'] = SellAIGo_Order_Form_Options::text( 'need_phone' );
		}
		if ( mb_strlen( $input['address'] ) < 6 ) {
			$out['address'] = SellAIGo_Order_Form_Options::text( 'need_address' );
		}
		return $out;
	}

	/** @return array The figures, as text ready to show. */
	private function summary( array $priced ) {
		$rows = array();
		foreach ( $priced['lines'] as $line ) {
			$rows[] = array( $line['product']->get_name() . ' × ' . $line['qty'], SellAIGo_Order_Builder::money( $line['shown'] ) );
		}
		if ( $priced['discount'] > 0 ) {
			$rows[] = array( SellAIGo_Order_Form_Options::text( 'discount' ), '−' . SellAIGo_Order_Builder::money( $priced['discount'] ) );
		}
		$rate = $priced['delivery']['rate'];
		if ( $rate ) {
			$rows[] = array(
				SellAIGo_Order_Form_Options::text( 'delivery' ),
				$rate['shown'] > 0 ? SellAIGo_Order_Builder::money( $rate['shown'] ) : SellAIGo_Order_Form_Options::text( 'free' ),
			);
		}
		$areas = array();
		foreach ( $priced['delivery']['choose'] ? $priced['delivery']['rates'] : array() as $one ) {
			$areas[] = array(
				'id'    => $one['id'],
				'label' => $one['label'] . ' · ' . ( $one['shown'] > 0 ? SellAIGo_Order_Builder::money( $one['shown'] ) : SellAIGo_Order_Form_Options::text( 'free' ) ),
			);
		}
		return array(
			'rows'  => $rows,
			'total' => array( SellAIGo_Order_Form_Options::text( 'total' ), SellAIGo_Order_Builder::money( $priced['total'] ) ),
			'areas' => $areas,
		);
	}

	/** One order at a time for one number. The database drops the lock with the request, even one that dies. */
	private static function lock( $name ) {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 15 )', substr( $wpdb->prefix . $name, 0, 64 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private static function unlock( $name ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', substr( $wpdb->prefix . $name, 0, 64 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
