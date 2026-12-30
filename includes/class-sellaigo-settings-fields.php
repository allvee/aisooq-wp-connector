<?php
/**
 * The settings form itself: six panels of controls.
 *
 * WHY THIS IS SEPARATE FROM SellAIGo_Settings AND FROM THE VIEW
 * -----------------------------------------------------------
 * Three jobs, three reasons to change, three files:
 *
 *   SellAIGo_Settings       the option schema, the save path, the AJAX
 *                          endpoints, the platform calls — changes when the
 *                          INTEGRATION changes.
 *   SellAIGo_Admin_Shell  the shell around the form: app bar, sidebar,
 *                          overview, footer — changes when the DESIGN changes.
 *   this class             the controls — changes when a SETTING changes.
 *
 * Adding a setting should not mean opening a file that also contains an OAuth
 * token mint, and restyling a card should not mean scrolling past forty form
 * fields to find it. Before the split all three lived in one 2,100-line class.
 *
 * EVERY METHOD IS STATIC AND TAKES ITS DATA
 * -----------------------------------------
 * Nothing here reads an option, makes a request or touches a global. The
 * caller has already resolved the settings array, the WooCommerce status list
 * and the platform's fraud config, and hands them over. That is what lets a
 * test render any panel in any state — including the "platform unreachable"
 * branch, which no fixture can reach by configuring things correctly.
 *
 * THE NAMES ARE LOAD-BEARING
 * --------------------------
 * `name="sellaigo[...]"` here and the keys in SellAIGo_Settings::defaults() are
 * one contract. The form posts EVERY field on every save, so a control that
 * silently stops rendering does not merely become uneditable — the next save
 * writes its default over whatever the merchant had set.
 * tests/test-settings-page.php derives its checklist from defaults() for
 * exactly that reason; do not hand-maintain a second list.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Settings_Fields {

	/** Print every panel, in the order the nav lists them. */
	public static function render_all( array $args ) {
		self::connection( $args['settings'] );
		self::sync( $args['settings'], $args['wc_statuses'] );
		self::fraud( $args['settings'], $args['fraud'] );
		self::messages( $args['settings'] );
		self::shipping( $args['settings'], $args['ship_methods'], $args['ship_rates'] );
		self::advanced( $args['settings'] );
	}

	/**
	 * Open a panel.
	 *
	 * A panel is no longer a card — it is a COLUMN of them, because the design
	 * groups a section's settings into two or three labelled surfaces rather
	 * than one long one. The heading is inside the panel rather than above the
	 * stack so that switching tabs switches the title with it, with no script:
	 * a page whose JavaScript failed shows every panel, each under its own
	 * name, which is exactly what it should degrade to.
	 *
	 * @param string $key   Section key. Also the panel and tab id.
	 * @param string $label The section's name, shown as the page heading.
	 */
	private static function panel_open( $key, $label ) {
		printf(
			'<section class="sellaigo-panel" id="sellaigo-panel-%1$s" data-panel="%1$s" role="tabpanel" aria-labelledby="sellaigo-tab-%1$s" tabindex="0">'
				. '<h2 class="sellaigo-tabtitle">%2$s</h2>',
			esc_attr( $key ),
			esc_html( $label )
		);
	}

	private static function panel_close() {
		echo '</section>';
	}

	/**
	 * Open one card inside a panel.
	 *
	 * @param string $label Small bold caption, or '' for an unlabelled card
	 *                      (the design uses one for a lone master switch).
	 * @param string $class Extra classes — `sellaigo-card--rows` for a card whose
	 *                      body is a list of full-bleed rows.
	 * @param string $attrs Raw, already-escaped attributes, e.g. from
	 *                      depends_on(). Never anything user-supplied.
	 */
	private static function card_open( $label = '', $class = '', $attrs = '' ) {
		echo '<div class="sellaigo-card ' . esc_attr( $class ) . '"' . $attrs . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $attrs is escaped at its source.
		if ( '' !== $label ) {
			echo '<span class="sellaigo-card__label">' . esc_html( $label ) . '</span>';
		}
	}

	private static function card_close() {
		echo '</div>';
	}

	/**
	 * An info glyph whose only job is to carry a `title`.
	 *
	 * The design hangs most of its explanatory prose off these rather than
	 * printing it under every field. A title alone is not reachable by
	 * keyboard, so each one is also given to assistive tech as its own label —
	 * `tabindex=0` plus `role=note` means it is focusable and announced, which
	 * is the cheapest honest version of a tooltip that does not need a widget.
	 */
	public static function hint( $text ) {
		return '<span class="sellaigo-hint" role="note" tabindex="0" title="' . esc_attr( $text ) . '" aria-label="' . esc_attr( $text ) . '">'
			. SellAIGo_Icons::svg( 'info' )
			. '</span>';
	}

	/**
	 * A field that only bites while another switch is on. Dimmed, never hidden
	 * and never disabled — an operator who came here to change this setting must
	 * still be able to find and change it, and a control that vanishes reads as
	 * a missing feature rather than an inactive one.
	 */
	private static function depends_on( $field, $note ) {
		return ' data-requires="' . esc_attr( $field ) . '" data-requires-note="' . esc_attr( $note ) . '"';
	}

	/* ── Sections ───────────────────────────────────────────────────────────
	 * Each one is the answer to a single question an operator arrived with.
	 * Splitting render_page() up this way is not cosmetic: the previous single
	 * 450-line method meant any change to one card risked the other five.
	 */

	/** "Where does this site send its data?" */
	public static function connection( $s ) {
		self::panel_open( 'connection', __( 'Connection', 'sellaigo-for-woocommerce' ) );

		self::card_open();
		?>
		<div class="sellaigo-rowline">
			<label class="sellaigo-check">
				<input type="checkbox" name="sellaigo[active]" value="1" <?php checked( $s['active'] ); ?> />
				<strong><?php esc_html_e( 'Active', 'sellaigo-for-woocommerce' ); ?></strong>
			</label>
			<?php echo self::hint( __( 'Syncs orders, carts, analytics & fraud. Uncheck to pause all syncing without losing settings.', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		</div>
		<?php
		self::card_close();

		self::card_open( __( 'How to connect', 'sellaigo-for-woocommerce' ) );
		?>
		<ol class="sellaigo-steps-text">
			<li>
				<?php
				printf(
					/* translators: %s: link to the SellAIGo admin. */
					esc_html__( 'Sign in to your store at %s. New to SellAIGo? Create your store there first.', 'sellaigo-for-woocommerce' ),
					'<a href="https://admin.sellaigo.com" target="_blank" rel="noopener noreferrer">admin.sellaigo.com</a>'
				);
				?>
			</li>
			<li><?php esc_html_e( 'Open Developers › Apps (OAuth), add an app for this shop and tick what it may use: orders, plus customers, products, brands, categories and collections if you will sync those.', 'sellaigo-for-woocommerce' ); ?></li>
			<li><?php esc_html_e( 'Copy the Store SID, Client ID and Client secret here, save, then press Verify.', 'sellaigo-for-woocommerce' ); ?></li>
		</ol>
		<p class="description"><?php esc_html_e( 'Nothing leaves your site before that. Once connected, new orders (items, totals, the buyer’s name, phone, email and address) are sent to your SellAIGo store. Unfinished carts, analytics, checkout screening and the other syncs are off until you switch them on under Sync and Fraud & courier.', 'sellaigo-for-woocommerce' ); ?></p>
		<?php
		self::card_close();

		self::card_open( __( 'API', 'sellaigo-for-woocommerce' ) );
		?>
		<div class="sellaigo-pair">
			<div class="sellaigo-field">
				<label class="h" for="sellaigo_api_base">
					<?php esc_html_e( 'Admin URL', 'sellaigo-for-woocommerce' ); ?>
					<?php echo self::hint( __( 'Leave as it is unless you run SellAIGo on your own server. Address only, without a path.', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</label>
				<input name="sellaigo[api_base]" id="sellaigo_api_base" type="url" class="code" value="<?php echo esc_attr( $s['api_base'] ); ?>" placeholder="https://api.admin.sellaigo.com" />
			</div>
			<div class="sellaigo-field">
				<label class="h" for="sellaigo_storefront_base">
					<?php esc_html_e( 'Storefront URL', 'sellaigo-for-woocommerce' ); ?>
					<?php echo self::hint( __( 'Used for analytics and checkout screening. Blank = the Admin URL.', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</label>
				<input name="sellaigo[storefront_base]" id="sellaigo_storefront_base" type="url" class="code" value="<?php echo esc_attr( $s['storefront_base'] ); ?>" placeholder="https://api.sellaigo.com" />
			</div>
		</div>
		<?php
		self::card_close();

		self::card_open( __( 'Credentials', 'sellaigo-for-woocommerce' ) );
		?>
		<div class="sellaigo-field">
			<label class="h" for="sellaigo_sid"><?php esc_html_e( 'Store SID', 'sellaigo-for-woocommerce' ); ?></label>
			<input name="sellaigo[sid]" id="sellaigo_sid" type="text" class="code" value="<?php echo esc_attr( $s['sid'] ); ?>" />
		</div>
		<div class="sellaigo-pair">
			<div class="sellaigo-field">
				<label class="h" for="sellaigo_client_id"><?php esc_html_e( 'Client ID', 'sellaigo-for-woocommerce' ); ?></label>
				<input name="sellaigo[client_id]" id="sellaigo_client_id" type="text" class="code" value="<?php echo esc_attr( $s['client_id'] ); ?>" placeholder="wapp_..." />
			</div>
			<div class="sellaigo-field">
				<label class="h" for="sellaigo_client_secret">
					<?php esc_html_e( 'Client secret', 'sellaigo-for-woocommerce' ); ?>
					<?php echo self::hint( __( 'Shown once when you register the app. Leave blank to keep the stored one.', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</label>
				<input name="sellaigo[client_secret]" id="sellaigo_client_secret" type="password" class="code" value="" placeholder="<?php echo '' !== $s['client_secret'] ? esc_attr__( '•••••••• stored', 'sellaigo-for-woocommerce' ) : 'wsk_...'; ?>" autocomplete="new-password" />
			</div>
		</div>
		<?php
		self::card_close();
		self::panel_close();
	}

	/** "What crosses between WooCommerce and the platform, and which way?" */
	public static function sync( $s, $wc_statuses ) {
		self::panel_open( 'sync', __( 'Sync', 'sellaigo-for-woocommerce' ) );

		self::card_open( __( 'Push', 'sellaigo-for-woocommerce' ) );
		?>
		<div class="sellaigo-checks">
			<label class="sellaigo-check"><input type="checkbox" name="sellaigo[enable_orders]" value="1" <?php checked( $s['enable_orders'] ); ?> /> <?php esc_html_e( 'Orders', 'sellaigo-for-woocommerce' ); ?></label>
			<label class="sellaigo-check"><input type="checkbox" name="sellaigo[enable_abandoned]" value="1" <?php checked( $s['enable_abandoned'] ); ?> /> <?php esc_html_e( 'Abandoned carts', 'sellaigo-for-woocommerce' ); ?></label>
			<label class="sellaigo-check"><input type="checkbox" name="sellaigo[enable_analytics]" value="1" <?php checked( $s['enable_analytics'] ); ?> /> <?php esc_html_e( 'Analytics', 'sellaigo-for-woocommerce' ); ?></label>
		</div>

		<div class="sellaigo-field"<?php echo self::depends_on( 'enable_orders', __( 'Orders sync is off', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?>>
			<span class="h"><?php esc_html_e( 'Order statuses', 'sellaigo-for-woocommerce' ); ?></span>
			<div class="sellaigo-chips">
				<?php foreach ( $wc_statuses as $key => $label ) : ?>
					<?php
					$slug = preg_replace( '/^wc-/', '', $key );
					$on   = in_array( $slug, (array) $s['order_statuses'], true );
					?>
					<label class="sellaigo-chip <?php echo $on ? 'is-on' : ''; ?>">
						<input type="checkbox" name="sellaigo[order_statuses][]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( $on ); ?> />
						<?php echo esc_html( $label ); ?>
					</label>
				<?php endforeach; ?>
			</div>
		</div>

		<div class="sellaigo-field sellaigo-field--inline"<?php echo self::depends_on( 'enable_abandoned', __( 'Abandoned-cart sync is off', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?>>
			<span class="sellaigo-inline">
				<label class="h" for="sellaigo_idle"><?php esc_html_e( 'Cart abandoned after', 'sellaigo-for-woocommerce' ); ?></label>
				<input name="sellaigo[abandoned_idle_min]" id="sellaigo_idle" type="number" min="5" value="<?php echo esc_attr( $s['abandoned_idle_min'] ); ?>" class="small-text" />
				<?php esc_html_e( 'min', 'sellaigo-for-woocommerce' ); ?>
			</span>
		</div>
		<?php
		self::card_close();

		/*
		 * The four two-way entities are a table in everything but markup: one
		 * switch and one direction each, and the value of seeing them together
		 * is comparing the directions down the column. Hence a row card rather
		 * than four separate fields.
		 */
		$entities = array(
			'customer' => array(
				'label' => __( 'Customers', 'sellaigo-for-woocommerce' ),
				'desc'  => __( 'Matched by email/phone. Needs customers.read + customers.write.', 'sellaigo-for-woocommerce' ),
			),
			'category' => array(
				'label' => __( 'Categories', 'sellaigo-for-woocommerce' ),
				'desc'  => __( 'Product categories + hierarchy. Matched to the platform by handle/slug. Needs categories.read + categories.write.', 'sellaigo-for-woocommerce' ),
			),
			'brand'    => array(
				'label' => __( 'Brands', 'sellaigo-for-woocommerce' ),
				'desc'  => __( 'Any brand taxonomy (native WC, Perfect Brands, YITH…). Matched by handle/slug. Needs brands.read + brands.write.', 'sellaigo-for-woocommerce' ),
			),
			'product'  => array(
				'label' => __( 'Products', 'sellaigo-for-woocommerce' ),
				'desc'  => __( 'Products + variants, mapped to existing platform products by SKU/handle. On pull, a product’s categories + brand are linked too. Needs products.read + products.write.', 'sellaigo-for-woocommerce' ),
			),
		);
		$dirs = array(
			'both' => __( 'Two-way (last edit wins)', 'sellaigo-for-woocommerce' ),
			'push' => __( 'WooCommerce → Platform', 'sellaigo-for-woocommerce' ),
			'pull' => __( 'Platform → WooCommerce', 'sellaigo-for-woocommerce' ),
		);

		self::card_open( __( 'Two-way sync', 'sellaigo-for-woocommerce' ), 'sellaigo-card--rows' );
		foreach ( $entities as $ent => $meta ) :
			$on  = "enable_{$ent}_sync";
			$dir = "{$ent}_sync_dir";
			?>
			<div class="sellaigo-row-item sellaigo-entity">
				<label class="sellaigo-check sellaigo-row-item__label">
					<input type="checkbox" name="sellaigo[<?php echo esc_attr( $on ); ?>]" value="1" <?php checked( $s[ $on ] ); ?> />
					<?php echo esc_html( $meta['label'] ); ?>
					<?php echo self::hint( $meta['desc'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</label>
				<select name="sellaigo[<?php echo esc_attr( $dir ); ?>]" id="sellaigo_<?php echo esc_attr( $dir ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: entity name */ __( '%s sync direction', 'sellaigo-for-woocommerce' ), $meta['label'] ) ); ?>">
					<?php foreach ( $dirs as $val => $text ) : ?>
						<option value="<?php echo esc_attr( $val ); ?>" <?php selected( $s[ $dir ], $val ); ?>><?php echo esc_html( $text ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
		<?php endforeach; ?>
		<div class="sellaigo-row-item sellaigo-checks">
			<label class="sellaigo-check">
				<input type="checkbox" name="sellaigo[auto_sku]" value="1" <?php checked( $s['auto_sku'] ); ?> />
				<?php esc_html_e( 'Auto-generate SKUs', 'sellaigo-for-woocommerce' ); ?>
				<?php echo self::hint( __( 'A product/variant with no SKU gets a unique one (SP-<id>) written to WooCommerce at sync time, so the platform can map it. Turn off if you manage SKUs yourself.', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</label>
			<label class="sellaigo-check">
				<input type="checkbox" name="sellaigo[allow_status_writeback]" value="1" <?php checked( $s['allow_status_writeback'] ); ?> />
				<?php esc_html_e( 'Platform updates order status', 'sellaigo-for-woocommerce' ); ?>
				<?php echo self::hint( __( 'When an order is progressed on the platform, mirror that status back onto the WooCommerce order.', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</label>
		</div>
		<?php
		self::card_close();
		self::panel_close();
	}

	/** "Which orders do I refuse, and which do I look at twice?" */
	public static function fraud( $s, $fraud ) {
		self::panel_open( 'fraud', __( 'Fraud & courier', 'sellaigo-for-woocommerce' ) );

		self::card_open();
		?>
		<div class="sellaigo-rowline">
			<label class="sellaigo-check">
				<input type="checkbox" name="sellaigo[enable_fraud]" value="1" <?php checked( $s['enable_fraud'] ); ?> />
				<strong><?php esc_html_e( 'Screen checkouts', 'sellaigo-for-woocommerce' ); ?></strong>
				<?php echo self::hint( __( 'Phone/name/address, IP velocity, courier history. Fails open if the API is unreachable.', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</label>
			<span class="sellaigo-field sellaigo-field--inlineselect"<?php echo self::depends_on( 'enable_fraud', __( 'Fraud screening is off', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?>>
				<label class="h" for="sellaigo_fraud_action"><?php esc_html_e( 'On detection', 'sellaigo-for-woocommerce' ); ?></label>
				<select name="sellaigo[fraud_action]" id="sellaigo_fraud_action">
					<option value="block" <?php selected( $s['fraud_action'], 'block' ); ?>><?php esc_html_e( 'Block checkout', 'sellaigo-for-woocommerce' ); ?></option>
					<option value="hold" <?php selected( $s['fraud_action'], 'hold' ); ?>><?php esc_html_e( 'Allow, set order On hold', 'sellaigo-for-woocommerce' ); ?></option>
					<option value="flag" <?php selected( $s['fraud_action'], 'flag' ); ?>><?php esc_html_e( 'Allow, add a flag note', 'sellaigo-for-woocommerce' ); ?></option>
				</select>
			</span>
		</div>
		<?php
		self::card_close();

		$fraud_state  = isset( $fraud['state'] ) ? $fraud['state'] : 'disconnected';
		$fraud_config = isset( $fraud['config'] ) && is_array( $fraud['config'] ) ? $fraud['config'] : null;

		if ( 'disconnected' === $fraud_state ) {
			self::card_open();
			echo '<p class="description">' . esc_html__( 'Connect the store (press Verify) to configure the screening layers.', 'sellaigo-for-woocommerce' ) . '</p>';
			self::card_close();
		} elseif ( 'error' === $fraud_state ) {
			self::card_open();
			?>
			<p class="description sellaigo-error">
				<?php
				printf(
					/* translators: %s: the error the platform returned. */
					esc_html__( 'Could not read the screening layers from the platform: %s', 'sellaigo-for-woocommerce' ),
					esc_html( isset( $fraud['message'] ) ? $fraud['message'] : '' )
				);
				?>
				<br />
				<?php esc_html_e( 'Check that the OAuth app is registered with the fraud scope, then press Verify. The master switch above is still saved and still sent to the platform.', 'sellaigo-for-woocommerce' ); ?>
			</p>
			<?php
			self::card_close();
		} else {
			$fraud = $fraud_config;
			$fv    = function ( $key, $default ) use ( $fraud ) {
				return array_key_exists( $key, $fraud ) ? $fraud[ $key ] : $default;
			};
			$pm    = $fv( 'phoneMode', 'bd' );
			$dep   = self::depends_on( 'enable_fraud', __( 'Fraud screening is off', 'sellaigo-for-woocommerce' ) );

			echo '<input type="hidden" name="sellaigo_fraud[_present]" value="1" />';
			echo '<div class="sellaigo-cardgrid">';

			self::card_open( '', '', $dep );
			?>
			<span class="sellaigo-card__label">
				<span class="sellaigo-tag sellaigo-tag--accent">1</span>
				<?php esc_html_e( 'Validation', 'sellaigo-for-woocommerce' ); ?>
				<?php echo self::hint( __( 'Rejects keyboard-mash names, junk addresses and malformed numbers instantly.', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</span>
			<label class="sellaigo-check"><input type="checkbox" name="sellaigo_fraud[name_validation]" value="1" <?php checked( ! empty( $fv( 'nameValidation', true ) ) ); ?> /> <?php esc_html_e( 'Block fake names', 'sellaigo-for-woocommerce' ); ?></label>
			<label class="sellaigo-check"><input type="checkbox" name="sellaigo_fraud[address_validation]" value="1" <?php checked( ! empty( $fv( 'addressValidation', true ) ) ); ?> /> <?php esc_html_e( 'Block fake addresses', 'sellaigo-for-woocommerce' ); ?></label>
			<div class="sellaigo-field">
				<label class="screen-reader-text" for="sellaigo_fraud_phone_mode"><?php esc_html_e( 'Phone number check', 'sellaigo-for-woocommerce' ); ?></label>
				<select name="sellaigo_fraud[phone_mode]" id="sellaigo_fraud_phone_mode">
					<option value="bd" <?php selected( $pm, 'bd' ); ?>><?php esc_html_e( 'Phone: Bangladesh mobile only', 'sellaigo-for-woocommerce' ); ?></option>
					<option value="intl" <?php selected( $pm, 'intl' ); ?>><?php esc_html_e( 'Phone: any valid number', 'sellaigo-for-woocommerce' ); ?></option>
					<option value="off" <?php selected( $pm, 'off' ); ?>><?php esc_html_e( 'Phone: off', 'sellaigo-for-woocommerce' ); ?></option>
				</select>
			</div>
			<?php
			self::card_close();

			self::card_open( '', '', $dep );
			?>
			<span class="sellaigo-card__label">
				<span class="sellaigo-tag sellaigo-tag--accent">2</span>
				<?php esc_html_e( 'IP rate limit', 'sellaigo-for-woocommerce' ); ?>
				<?php echo self::hint( __( 'Detects spam bursts from a single IP.', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</span>
			<span class="sellaigo-inline">
				<input name="sellaigo_fraud[ip_max_attempts]" type="number" min="1" max="100" step="1" value="<?php echo esc_attr( (int) $fv( 'ipMaxAttempts', 3 ) ); ?>" class="small-text" aria-label="<?php esc_attr_e( 'Blocked attempts before an IP is auto-blocked', 'sellaigo-for-woocommerce' ); ?>" />
				<?php esc_html_e( 'attempts in', 'sellaigo-for-woocommerce' ); ?>
				<input name="sellaigo_fraud[ip_window_hours]" type="number" min="1" max="168" step="1" value="<?php echo esc_attr( (int) $fv( 'ipWindowHours', 24 ) ); ?>" class="small-text" aria-label="<?php esc_attr_e( 'Window in hours', 'sellaigo-for-woocommerce' ); ?>" />
				<?php esc_html_e( 'h', 'sellaigo-for-woocommerce' ); ?>
			</span>
			<?php
			self::card_close();

			echo '</div>';
		}

		self::card_open();
		?>
		<span class="sellaigo-card__label">
			<span class="sellaigo-tag sellaigo-tag--accent">3</span>
			<?php esc_html_e( 'Courier history', 'sellaigo-for-woocommerce' ); ?>
			<?php echo self::hint( __( 'BDCourier knows how many past parcels a phone number accepted and how many came back. Each lookup is billed to your store.', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		</span>
		<div class="sellaigo-field">
			<label class="screen-reader-text" for="sellaigo_courier_ratio"><?php esc_html_e( 'Block checkout below a success rate', 'sellaigo-for-woocommerce' ); ?></label>
			<span class="sellaigo-inline">
				<?php esc_html_e( 'Block below', 'sellaigo-for-woocommerce' ); ?>
				<input name="sellaigo[courier_min_ratio]" id="sellaigo_courier_ratio" type="number" min="0" max="100" step="1" value="<?php echo esc_attr( $s['courier_min_ratio'] ); ?>" class="small-text" />
				<?php esc_html_e( '% success after', 'sellaigo-for-woocommerce' ); ?>
				<input name="sellaigo[courier_min_parcels]" type="number" min="1" step="1" value="<?php echo esc_attr( $s['courier_min_parcels'] ); ?>" class="small-text" aria-label="<?php esc_attr_e( 'Minimum parcel history before the gate applies', 'sellaigo-for-woocommerce' ); ?>" />
				<?php esc_html_e( 'parcels', 'sellaigo-for-woocommerce' ); ?>
				<?php echo self::hint( __( 'Set 0 to disable. Fails open if the API is unreachable.', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</span>
		</div>
		<label class="sellaigo-check">
			<input type="checkbox" name="sellaigo[auto_courier_check]" value="1" <?php checked( $s['auto_courier_check'] ); ?> />
			<?php esc_html_e( 'Auto-lookup on new orders', 'sellaigo-for-woocommerce' ); ?>
			<span class="sellaigo-tag sellaigo-tag--outline" title="<?php esc_attr_e( 'One billed lookup per order that has a phone number. The result shows in the Courier column on WooCommerce → Orders.', 'sellaigo-for-woocommerce' ); ?>"><?php esc_html_e( 'Billed', 'sellaigo-for-woocommerce' ); ?></span>
		</label>
		<p class="description sellaigo-cost">
			<?php echo SellAIGo_Icons::svg( 'info' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php esc_html_e( 'One billed lookup per order that has a phone number.', 'sellaigo-for-woocommerce' ); ?>
		</p>
		<?php
		self::card_close();

		echo '<div class="sellaigo-cardgrid">';

		self::card_open();
		?>
		<label class="sellaigo-check">
			<input type="checkbox" name="sellaigo[dup_order_block]" value="1" <?php checked( $s['dup_order_block'] ); ?> />
			<strong><?php esc_html_e( 'Block duplicate orders', 'sellaigo-for-woocommerce' ); ?></strong>
			<?php echo self::hint( __( 'Same mobile or e-mail within the window. Local check — no API call, nothing billed. Cancelled, failed and refunded orders never count.', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		</label>
		<div class="sellaigo-field"<?php echo self::depends_on( 'dup_order_block', __( 'Duplicate-order blocking is off', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?>>
			<label class="screen-reader-text" for="sellaigo_dup_hours"><?php esc_html_e( 'Duplicate-order window', 'sellaigo-for-woocommerce' ); ?></label>
			<span class="sellaigo-inline">
				<?php esc_html_e( 'Within', 'sellaigo-for-woocommerce' ); ?>
				<input name="sellaigo[dup_order_window_hours]" id="sellaigo_dup_hours" type="number" min="1" max="168" step="1" value="<?php echo esc_attr( $s['dup_order_window_hours'] ); ?>" class="small-text" />
				<?php esc_html_e( 'hours', 'sellaigo-for-woocommerce' ); ?>
			</span>
		</div>
		<?php
		self::card_close();

		self::card_open();
		?>
		<span class="sellaigo-card__label">
			<?php esc_html_e( 'Blocked-shopper contacts', 'sellaigo-for-woocommerce' ); ?>
			<?php echo self::hint( __( 'Shown as Call / WhatsApp buttons in the block popup, so a genuine buyer can still reach you. Blank uses the connected store’s contact number.', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		</span>
		<div class="sellaigo-field">
			<span class="sellaigo-affix">
				<span class="sellaigo-affix__icon" aria-hidden="true"><?php echo SellAIGo_Icons::svg( 'phone' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
				<input name="sellaigo[support_phone]" id="sellaigo_support_phone" type="text" value="<?php echo esc_attr( $s['support_phone'] ); ?>" placeholder="<?php esc_attr_e( 'Call number, e.g. 01XXXXXXXXX', 'sellaigo-for-woocommerce' ); ?>" aria-label="<?php esc_attr_e( 'Support phone number', 'sellaigo-for-woocommerce' ); ?>" />
			</span>
			<span class="sellaigo-affix">
				<span class="sellaigo-affix__icon" aria-hidden="true"><?php echo SellAIGo_Icons::svg( 'whatsapp-logo' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
				<input name="sellaigo[support_whatsapp]" id="sellaigo_support_whatsapp" type="text" value="<?php echo esc_attr( $s['support_whatsapp'] ); ?>" placeholder="<?php esc_attr_e( 'WhatsApp, e.g. 8801XXXXXXXXX', 'sellaigo-for-woocommerce' ); ?>" aria-label="<?php esc_attr_e( 'Support WhatsApp number', 'sellaigo-for-woocommerce' ); ?>" />
			</span>
			<span class="sellaigo-affix">
				<span class="sellaigo-affix__icon" aria-hidden="true"><?php echo SellAIGo_Icons::svg( 'messenger-logo' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
				<input name="sellaigo[support_messenger]" id="sellaigo_support_messenger" type="url" value="<?php echo esc_attr( $s['support_messenger'] ); ?>" placeholder="<?php esc_attr_e( 'Messenger, e.g. https://m.me/yourpage', 'sellaigo-for-woocommerce' ); ?>" aria-label="<?php esc_attr_e( 'Support Messenger link', 'sellaigo-for-woocommerce' ); ?>" />
			</span>
		</div>
		<?php
		self::card_close();

		echo '</div>';
		self::panel_close();
	}

	/** "What exactly does the shopper read when we turn them away?" */
	public static function messages( $s ) {
		self::panel_open( 'messages', __( 'Checkout messages', 'sellaigo-for-woocommerce' ) );

		$messages = array(
			array( 'msg_courier',        __( 'Courier delivery gate', 'sellaigo-for-woocommerce' ),        __( '{ratio} = delivery-success %, {parcels} = past parcel count.', 'sellaigo-for-woocommerce' ), 'textarea' ),
			array( 'msg_fraud_contact',  __( 'Details not verified', 'sellaigo-for-woocommerce' ),         __( 'Fraud — the shopper’s details could not be verified.', 'sellaigo-for-woocommerce' ), 'textarea' ),
			array( 'msg_fraud_velocity', __( 'Too many attempts', 'sellaigo-for-woocommerce' ),            __( 'Fraud — too many attempts from one shopper.', 'sellaigo-for-woocommerce' ), 'textarea' ),
			array( 'msg_fraud_generic',  __( 'Fallback', 'sellaigo-for-woocommerce' ),                     __( 'Fraud — other / fallback.', 'sellaigo-for-woocommerce' ), 'textarea' ),
			array( 'msg_duplicate',      __( 'Duplicate order', 'sellaigo-for-woocommerce' ),              __( '{hours} is replaced with the configured window.', 'sellaigo-for-woocommerce' ), 'textarea' ),
			array( 'msg_blocked',        __( 'Blocked by your list', 'sellaigo-for-woocommerce' ),         __( 'Shown when a checkout matches your own block list. Keep the reason vague — naming it tells an abuser which detail to change. Blank uses the built-in wording.', 'sellaigo-for-woocommerce' ), 'textarea' ),
			array( 'msg_help',           __( 'Popup contact prompt', 'sellaigo-for-woocommerce' ),         __( 'Line above the Call / WhatsApp buttons in the popup.', 'sellaigo-for-woocommerce' ), 'text' ),
		);

		self::card_open();
		echo '<p class="description">' . esc_html__( 'The exact text a shopper sees when checkout is blocked. Write it in Bangla, English, or both. Leave a box blank to use the built-in default.', 'sellaigo-for-woocommerce' ) . '</p>';
		foreach ( $messages as $msg ) :
			list( $key, $label, $help, $type ) = $msg;
			$id = 'sellaigo_' . $key;
			?>
			<div class="sellaigo-field">
				<label class="h" for="<?php echo esc_attr( $id ); ?>">
					<?php echo esc_html( $label ); ?>
					<?php echo self::hint( $help ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</label>
				<?php if ( 'textarea' === $type ) : ?>
					<textarea name="sellaigo[<?php echo esc_attr( $key ); ?>]" id="<?php echo esc_attr( $id ); ?>" rows="2"><?php echo esc_textarea( $s[ $key ] ); ?></textarea>
				<?php else : ?>
					<input name="sellaigo[<?php echo esc_attr( $key ); ?>]" id="<?php echo esc_attr( $id ); ?>" type="text" value="<?php echo esc_attr( $s[ $key ] ); ?>" />
				<?php endif; ?>
			</div>
		<?php endforeach;
		self::card_close();
		self::panel_close();
	}

	/** "Which platform rate does this WooCommerce shipping method mean?" */
	public static function shipping( $s, $ship_methods, $ship_rates ) {
		self::panel_open( 'shipping', __( 'Shipping', 'sellaigo-for-woocommerce' ) );

		if ( empty( $ship_methods ) ) {
			self::card_open();
			echo '<p class="description">' . esc_html__( 'No WooCommerce shipping methods found. Add zones + methods in WooCommerce › Settings › Shipping.', 'sellaigo-for-woocommerce' ) . '</p>';
			self::card_close();
			self::panel_close();
			return;
		}

		$map = (array) $s['shipping_map'];

		self::card_open( '', 'sellaigo-card--rows sellaigo-card--map' );
		?>
		<div class="sellaigo-row-item__head">
			<span><?php esc_html_e( 'WooCommerce', 'sellaigo-for-woocommerce' ); ?></span>
			<span>
				<?php esc_html_e( 'Platform rate', 'sellaigo-for-woocommerce' ); ?>
				<?php echo self::hint( __( 'Mapped charges link to that rate on the platform; unmapped ones raise a reconciliation alert.', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</span>
		</div>
		<?php foreach ( $ship_methods as $key => $label ) : ?>
			<?php $id = 'sellaigo_ship_' . sanitize_key( $key ); ?>
			<div class="sellaigo-row-item">
				<label class="sellaigo-row-item__label" for="<?php echo esc_attr( $id ); ?>" title="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label>
				<?php if ( ! empty( $ship_rates ) ) : ?>
					<select id="<?php echo esc_attr( $id ); ?>" name="sellaigo[shipping_map][<?php echo esc_attr( $key ); ?>]">
						<option value="0"><?php esc_html_e( 'Not mapped', 'sellaigo-for-woocommerce' ); ?></option>
						<?php foreach ( $ship_rates as $r ) : $rid = isset( $r['id'] ) ? (int) $r['id'] : 0; ?>
							<option value="<?php echo esc_attr( $rid ); ?>" <?php selected( isset( $map[ $key ] ) ? (int) $map[ $key ] : 0, $rid ); ?>>
								<?php echo esc_html( ( isset( $r['zoneName'] ) ? $r['zoneName'] . ' / ' : '' ) . ( isset( $r['name'] ) ? $r['name'] : '' ) . ( isset( $r['amount'] ) ? ' · ' . $r['amount'] : '' ) ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				<?php else : ?>
					<input type="number" min="0" id="<?php echo esc_attr( $id ); ?>" name="sellaigo[shipping_map][<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( isset( $map[ $key ] ) ? $map[ $key ] : '' ); ?>" placeholder="<?php esc_attr_e( 'platform rate id', 'sellaigo-for-woocommerce' ); ?>" class="small-text" />
				<?php endif; ?>
			</div>
		<?php endforeach; ?>
		<?php
		self::card_close();

		if ( empty( $ship_rates ) ) {
			self::card_open();
			echo '<p class="description">' . esc_html__( 'Could not load platform rates — press Verify, or create shipping rates on the platform first. You can enter rate ids manually meanwhile.', 'sellaigo-for-woocommerce' ) . '</p>';
			self::card_close();
		}

		self::panel_close();
	}

	/** Settings for the content shortcodes, and how to write one. */
	private static function content( $s ) {
		$locked = ! current_user_can( 'manage_options' );
		self::card_open( __( 'Content shortcodes', 'sellaigo-for-woocommerce' ) );
		?>
		<div class="sellaigo-pair">
			<div class="sellaigo-field">
				<label class="h" for="sellaigo_storefront_token">
					<?php esc_html_e( 'Storefront token', 'sellaigo-for-woocommerce' ); ?>
					<?php echo self::hint( __( 'Optional. Needs the read_content scope. Required only if the store enforces storefront tokens; it also lifts the limit of 120 requests a minute per IP address. Leave blank to keep the stored one.', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</label>
				<input name="sellaigo[storefront_token]" id="sellaigo_storefront_token" type="password" class="code" value="" placeholder="<?php echo '' !== $s['storefront_token'] ? esc_attr__( '•••••••• stored', 'sellaigo-for-woocommerce' ) : ''; ?>" autocomplete="new-password" <?php disabled( $locked ); ?> />
				<?php if ( '' !== $s['storefront_token'] ) : ?>
					<label class="sellaigo-check">
						<input type="checkbox" name="sellaigo[storefront_token_remove]" value="1" <?php disabled( $locked ); ?> />
						<?php esc_html_e( 'Remove the stored token', 'sellaigo-for-woocommerce' ); ?>
					</label>
				<?php endif; ?>
			</div>
			<div class="sellaigo-field">
				<label class="h" for="sellaigo_content_cache_ttl">
					<?php esc_html_e( 'Refresh content after (seconds)', 'sellaigo-for-woocommerce' ); ?>
					<?php echo self::hint( __( '60 to 3600. An older copy is shown at once while a new one is fetched in the background.', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</label>
				<input name="sellaigo[content_cache_ttl]" id="sellaigo_content_cache_ttl" type="number" min="60" max="3600" value="<?php echo esc_attr( $s['content_cache_ttl'] ); ?>" />
			</div>
		</div>
		<p><?php esc_html_e( 'Put a shortcode in any page, or in a Shortcode block:', 'sellaigo-for-woocommerce' ); ?></p>
		<p><code>&#91;sellaigo_content type="faq" handle="shipping" fields="question,answer" locale="bn" market="12"]</code></p>
		<p><code>&#91;sellaigo_content_list type="faq" take="10" sort="position:asc" filter="topic=delivery"]</code></p>
		<p>
			<a class="sellaigo-btn sellaigo-btn--ghost" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . SellAIGo_Content::CLEAR_ACTION ), SellAIGo_Content::CLEAR_ACTION ) ); ?>"><?php esc_html_e( 'Clear content cache', 'sellaigo-for-woocommerce' ); ?></a>
		</p>
		<?php
		self::card_close();
	}

	/** "Something is wrong and I need to see why." */
	public static function advanced( $s ) {
		self::panel_open( 'advanced', __( 'Advanced', 'sellaigo-for-woocommerce' ) );

		self::card_open( '', 'sellaigo-card--rows' );
		/** More rows for this card, printed by the callback. */
		do_action( 'sellaigo_advanced_rows', $s );
		?>
		<div class="sellaigo-row-item">
			<label class="sellaigo-check sellaigo-row-item__label">
				<input type="checkbox" name="sellaigo[debug_log]" value="1" <?php checked( $s['debug_log'] ); ?> />
				<?php esc_html_e( 'Debug logging', 'sellaigo-for-woocommerce' ); ?>
				<?php echo self::hint( __( 'Every request and response is written to WooCommerce › Status › Logs. Useful while setting up; noisy afterwards.', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</label>
			<a class="sellaigo-btn sellaigo-btn--ghost" href="<?php echo esc_url( admin_url( 'admin.php?page=wc-status&tab=logs' ) ); ?>"><?php esc_html_e( 'Open logs', 'sellaigo-for-woocommerce' ); ?></a>
		</div>
		<div class="sellaigo-row-item">
			<span class="sellaigo-row-item__label">
				<?php esc_html_e( 'Background queue', 'sellaigo-for-woocommerce' ); ?>
				<?php echo self::hint( __( 'Syncs run through Action Scheduler. A stuck queue is almost always a paused WP-Cron.', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</span>
			<a class="sellaigo-btn sellaigo-btn--ghost" href="<?php echo esc_url( admin_url( 'admin.php?page=wc-status&tab=action-scheduler&s=' . rawurlencode( SELLAIGO_AS_GROUP ) ) ); ?>"><?php esc_html_e( 'Scheduled actions', 'sellaigo-for-woocommerce' ); ?></a>
		</div>
		<?php
		self::card_close();
		self::content( $s );
		self::panel_close();
	}

}
