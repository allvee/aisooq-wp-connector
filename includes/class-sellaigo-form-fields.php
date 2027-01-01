<?php
/**
 * The labelled inputs the newer screens are built from, in the plugin's own
 * card style. One place, so that a switch looks and reads the same on each.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Form_Fields {

	public static function card_open( $label, $text = '' ) {
		echo '<div class="sellaigo-card"><span class="sellaigo-card__label">' . esc_html( $label ) . '</span>';
		if ( '' !== $text ) {
			echo '<p class="description">' . esc_html( $text ) . '</p>';
		}
	}

	public static function card_close() {
		echo '</div>';
	}

	public static function check( $name, $label, $on, $help = '' ) {
		?>
		<label class="sellaigo-check">
			<input type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( (bool) $on ); ?> />
			<?php echo esc_html( $label ); ?>
			<?php echo '' !== $help ? SellAIGo_Settings_Fields::hint( $help ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- hint() escapes. ?>
		</label>
		<?php
	}

	/**
	 * A labelled box.
	 *
	 * @param string $name  Field name.
	 * @param string $label Its words.
	 * @param mixed  $value What is in it now.
	 * @param array  $args  `type`, `help`, `placeholder`, `min`, `max`, `step`.
	 */
	public static function input( $name, $label, $value, array $args = array() ) {
		$type = isset( $args['type'] ) ? $args['type'] : 'text';
		self::field_open( $name, $label );
		echo '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( self::id( $name ) ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"';
		foreach ( array( 'placeholder', 'min', 'max', 'step' ) as $key ) {
			if ( isset( $args[ $key ] ) ) {
				echo ' ' . esc_attr( $key ) . '="' . esc_attr( $args[ $key ] ) . '"';
			}
		}
		echo ' />';
		self::field_close( isset( $args['help'] ) ? $args['help'] : '' );
	}

	/** @param array<string,string> $choices Value => words. */
	public static function select( $name, $label, $value, array $choices, $help = '' ) {
		self::field_open( $name, $label );
		echo '<select id="' . esc_attr( self::id( $name ) ) . '" name="' . esc_attr( $name ) . '">';
		foreach ( $choices as $key => $words ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( (string) $value, (string) $key, false ) . '>' . esc_html( $words ) . '</option>';
		}
		echo '</select>';
		self::field_close( $help );
	}

	/** WooCommerce's own product search box. */
	public static function product( $name, $label, $product_id, $help = '' ) {
		$product = $product_id ? wc_get_product( $product_id ) : null;
		self::field_open( $name, $label );
		echo '<select id="' . esc_attr( self::id( $name ) ) . '" name="' . esc_attr( $name ) . '" class="wc-product-search" style="width:100%" data-allow_clear="true" data-action="woocommerce_json_search_products_and_variations" data-placeholder="' . esc_attr__( 'Search for a product', 'sellaigo-for-woocommerce' ) . '">';
		if ( $product ) {
			echo '<option value="' . esc_attr( $product_id ) . '" selected>' . esc_html( wp_strip_all_tags( $product->get_formatted_name() ) ) . '</option>';
		}
		echo '</select>';
		self::field_close( $help );
	}

	/** The quantity-offer table, on the screen and on a product. */
	public static function tiers( $name, array $tiers ) {
		echo '<div class="sellaigo-tablewrap"><table class="sellaigo-table sellaigo-tiers"><thead><tr>';
		foreach ( array(
			__( 'Pieces', 'sellaigo-for-woocommerce' ),
			__( 'Saving', 'sellaigo-for-woocommerce' ),
			__( 'Counted in', 'sellaigo-for-woocommerce' ),
			__( 'Free delivery', 'sellaigo-for-woocommerce' ),
		) as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		for ( $i = 0; $i < SellAIGo_Order_Form_Options::MAX_TIERS; $i++ ) {
			$tier = isset( $tiers[ $i ] ) ? $tiers[ $i ] : array( 'qty' => '', 'type' => 'percent', 'value' => '', 'free_delivery' => 0 );
			$row  = $name . '[' . $i . ']';
			?>
			<tr>
				<td><input type="number" min="2" name="<?php echo esc_attr( $row ); ?>[qty]" value="<?php echo esc_attr( $tier['qty'] ); ?>" aria-label="<?php esc_attr_e( 'Pieces', 'sellaigo-for-woocommerce' ); ?>" /></td>
				<td><input type="number" min="0" step="any" name="<?php echo esc_attr( $row ); ?>[value]" value="<?php echo esc_attr( $tier['value'] ); ?>" aria-label="<?php esc_attr_e( 'Saving', 'sellaigo-for-woocommerce' ); ?>" /></td>
				<td>
					<select name="<?php echo esc_attr( $row ); ?>[type]" aria-label="<?php esc_attr_e( 'Counted in', 'sellaigo-for-woocommerce' ); ?>">
						<option value="percent" <?php selected( $tier['type'], 'percent' ); ?>><?php esc_html_e( 'Percent', 'sellaigo-for-woocommerce' ); ?></option>
						<option value="fixed" <?php selected( $tier['type'], 'fixed' ); ?>><?php echo esc_html( get_woocommerce_currency() ); ?></option>
					</select>
				</td>
				<td><input type="checkbox" name="<?php echo esc_attr( $row ); ?>[free_delivery]" value="1" <?php checked( (bool) $tier['free_delivery'] ); ?> aria-label="<?php esc_attr_e( 'Free delivery', 'sellaigo-for-woocommerce' ); ?>" /></td>
			</tr>
			<?php
		}
		echo '</tbody></table></div>';
	}

	private static function id( $name ) {
		return 'sellaigo-' . trim( preg_replace( '/[^a-z0-9]+/i', '-', $name ), '-' );
	}

	private static function field_open( $name, $label ) {
		echo '<div class="sellaigo-field"><label class="h" for="' . esc_attr( self::id( $name ) ) . '">' . esc_html( $label ) . '</label>';
	}

	private static function field_close( $help ) {
		if ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</div>';
	}
}
