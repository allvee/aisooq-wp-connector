<?php
/**
 * Courier delivery history on orders, checked automatically at placement.
 *
 * The abandoned-cart worklist makes an operator press "Check ratio" per row,
 * which is right there: those are browsing sessions, most never convert, and
 * every lookup is billed. A placed order is different — someone has committed
 * to a COD parcel, and the decision the shop makes next (dispatch, or call
 * first) wants the delivery history in front of them without a click. So this
 * checks once, on placement, in the background.
 *
 * Same persistence contract as the cart worklist: stored on the order, kept
 * until someone presses Recheck, and a "no history" answer is stored too so an
 * unknown number isn't re-queried — and re-charged — on every screen load.
 *
 * Off by default. Turning on a per-order billed lookup without being asked is
 * not a decision a plugin gets to make for a merchant.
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

class SellAIGo_Order_Courier {

	const META_RATIO   = '_sellaigo_courier_ratio';
	const META_PARCELS = '_sellaigo_courier_parcels';
	const META_JSON    = '_sellaigo_courier_json';
	const META_CHECKED = '_sellaigo_courier_checked_at';
	const META_PHONE   = '_sellaigo_courier_phone';

	/** How long one paid courier answer is reused across call sites. */
	const LOOKUP_TTL = 600;
	const ACTION       = 'sellaigo_order_courier_check';
	const NONCE        = 'sellaigo_order_courier';

	/** @var SellAIGo_Settings */
	private $settings;
	/** @var SellAIGo_Api_Client */
	private $api;
	/** @var SellAIGo_Logger */
	private $logger;

	public function __construct( SellAIGo_Settings $settings, SellAIGo_Api_Client $api, SellAIGo_Logger $logger ) {
		$this->settings = $settings;
		$this->api      = $api;
		$this->logger   = $logger;
	}

	public function register() {
		// Queue rather than check inline: the lookup is a network round-trip to
		// the platform and then to BDCourier, and nothing about it should be on
		// the path between a shopper pressing "place order" and seeing the
		// confirmation page.
		add_action( 'woocommerce_checkout_order_created', array( $this, 'on_order_created' ), 20, 1 );
		add_action( 'woocommerce_new_order', array( $this, 'on_new_order' ), 20, 1 );
		add_action( self::ACTION, array( $this, 'run_check' ), 10, 1 );

		add_action( 'wp_ajax_sellaigo_order_courier_recheck', array( $this, 'ajax_recheck' ) );
		add_action( 'wp_ajax_sellaigo_order_courier_detail', array( $this, 'ajax_detail' ) );
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );

		// A column on the orders list: the whole point is seeing risk across the
		// day's orders at a glance, not one order at a time.
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_column' ), 20 );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_column_legacy' ), 20, 2 );
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_column' ), 20 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'render_column_hpos' ), 20, 2 );

		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	/** Automatic checking is opt-in — each lookup costs the merchant money. */
	public function is_enabled() {
		return $this->settings->is_active()
			&& ! empty( $this->settings->get( 'auto_courier_check' ) );
	}

	public function on_order_created( $order ) {
		if ( $order instanceof WC_Order ) {
			$this->schedule( $order->get_id() );
		}
	}

	public function on_new_order( $order_id ) {
		$this->schedule( (int) $order_id );
	}

	private function schedule( $order_id ) {
		if ( ! $order_id || ! $this->is_enabled() ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || '' === trim( (string) $order->get_billing_phone() ) ) {
			return;
		}
		// Already answered for this exact number — don't buy the same fact twice.
		if ( $this->snapshot( $order ) ) {
			return;
		}
		$args = array( 'order_id' => $order_id );
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::ACTION, $args, SELLAIGO_AS_GROUP ) ) {
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::ACTION, $args, SELLAIGO_AS_GROUP );
		} else {
			// No Action Scheduler (WooCommerce always ships it, but a hard
			// dependency on it here would silently drop the feature).
			$this->run_check( $order_id );
		}
	}

	/**
	 * Perform the lookup and store it.
	 *
	 * @param int|array $args Order id, or the Action Scheduler args array.
	 * @return bool
	 */
	public function run_check( $args ) {
		$order_id = is_array( $args ) ? (int) ( $args['order_id'] ?? 0 ) : (int) $args;
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order ) {
			return false;
		}

		$phone = trim( (string) $order->get_billing_phone() );
		if ( '' === $phone ) {
			return false;
		}

		// Every lookup here is billed to the merchant, and this runs from a
		// queue — so the world may have moved on since it was scheduled.
		//
		// Re-check that automatic checking is still on: the operator may have
		// turned it off, or paused the connection, between enqueue and
		// execution, and a queued job must not keep spending their money after
		// they said stop.
		if ( ! $this->is_enabled() ) {
			$this->logger->debug( sprintf( 'Courier check for order %d skipped: automatic checking is off.', $order_id ) );
			return false;
		}

		// And do not buy the same fact twice. Pressing "Recheck" in the admin
		// answers this order while the queued automatic check is still pending;
		// without this the merchant was charged for both.
		$existing = $order->get_meta( self::META_CHECKED );
		if ( $existing && trim( (string) $order->get_meta( self::META_PHONE ) ) === $phone ) {
			$this->logger->debug( sprintf( 'Courier check for order %d skipped: already checked this number.', $order_id ) );
			return false;
		}

		$res = self::cached_lookup( $this->api, $phone );
		if ( is_wp_error( $res ) || null === $res ) {
			$this->logger->error( sprintf( 'Courier check for order %d failed: %s', $order_id, $res->get_error_message() ) );
			return false;
		}

		$this->save( $order, $phone, is_array( $res ) ? $res : array() );
		return true;
	}

	/** Persist a lookup onto the order. Mirrors SellAIGo_Abandoned_Sync::save_courier. */
	public function save( WC_Order $order, $phone, array $payload ) {
		$ratio   = isset( $payload['successRatio'] ) && is_numeric( $payload['successRatio'] ) ? (float) $payload['successRatio'] : null;
		$parcels = isset( $payload['totalParcel'] ) && is_numeric( $payload['totalParcel'] ) ? (int) $payload['totalParcel'] : null;

		$detail = array(
			'success'   => isset( $payload['successParcel'] ) && is_numeric( $payload['successParcel'] ) ? (int) $payload['successParcel'] : null,
			'cancelled' => isset( $payload['cancelledParcel'] ) && is_numeric( $payload['cancelledParcel'] ) ? (int) $payload['cancelledParcel'] : null,
			// Which upstream answered. Absent on a normal BDCourier reply; set
			// when the platform fell back because BDCourier was down. Kept
			// because the two are not interchangeable evidence — a ratio from
			// one courier's own parcels, or from this shop's own deliveries,
			// supports a different decision from a national one, and an
			// operator who is not told cannot know which they are looking at.
			'source'    => isset( $payload['source'] ) && is_string( $payload['source'] )
				? substr( $payload['source'], 0, 40 )
				: null,
			'couriers'  => array(),
		);
		if ( ! empty( $payload['couriers'] ) && is_array( $payload['couriers'] ) ) {
			foreach ( $payload['couriers'] as $c ) {
				if ( ! is_array( $c ) ) {
					continue;
				}
				$detail['couriers'][] = array(
					'slug'      => isset( $c['slug'] ) ? substr( (string) $c['slug'], 0, 40 ) : '',
					'name'      => isset( $c['name'] ) ? substr( (string) $c['name'], 0, 60 ) : '',
					'total'     => isset( $c['total'] ) ? (int) $c['total'] : 0,
					'success'   => isset( $c['success'] ) ? (int) $c['success'] : 0,
					'cancelled' => isset( $c['cancelled'] ) ? (int) $c['cancelled'] : 0,
					'ratio'     => isset( $c['ratio'] ) && is_numeric( $c['ratio'] ) ? round( (float) $c['ratio'], 2 ) : null,
				);
			}
		}

		$order->update_meta_data( self::META_RATIO, null === $ratio ? '' : $ratio );
		$order->update_meta_data( self::META_PARCELS, null === $parcels ? '' : $parcels );
		// JSON_UNESCAPED_UNICODE: meta values are unslashed on save, which eats
		// \uXXXX escapes and turns them into literal text.
		$order->update_meta_data( self::META_JSON, wp_json_encode( $detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		$order->update_meta_data( self::META_CHECKED, gmdate( 'Y-m-d H:i:s' ) );
		$order->update_meta_data( self::META_PHONE, $phone );
		$order->save();

		return true;
	}

	/**
	 * Read a stored lookup back, or null when there isn't a usable one.
	 *
	 * Discarded when the order's phone has changed since — an operator can edit
	 * a billing number, and a ratio fetched for the old one does not describe
	 * the new one.
	 */
	public function snapshot( WC_Order $order ) {
		$checked = (string) $order->get_meta( self::META_CHECKED );
		if ( '' === $checked ) {
			return null;
		}
		$for = (string) $order->get_meta( self::META_PHONE );
		if ( '' !== $for && $for !== trim( (string) $order->get_billing_phone() ) ) {
			return null;
		}

		$raw    = $order->get_meta( self::META_JSON );
		$detail = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : array();
		$detail = is_array( $detail ) ? $detail : array();

		$couriers = array();
		foreach ( ( $detail['couriers'] ?? array() ) as $c ) {
			if ( ! is_array( $c ) ) {
				continue;
			}
			$couriers[] = array(
				'slug'      => (string) ( $c['slug'] ?? '' ),
				'name'      => (string) ( $c['name'] ?? '' ),
				'total'     => (int) ( $c['total'] ?? 0 ),
				'success'   => (int) ( $c['success'] ?? 0 ),
				'cancelled' => (int) ( $c['cancelled'] ?? 0 ),
				'ratio'     => isset( $c['ratio'] ) && is_numeric( $c['ratio'] ) ? (float) $c['ratio'] : null,
			);
		}

		$ratio   = $order->get_meta( self::META_RATIO );
		$parcels = $order->get_meta( self::META_PARCELS );

		return array(
			'ratio'      => ( '' === $ratio || null === $ratio ) ? null : (float) $ratio,
			'parcels'    => ( '' === $parcels || null === $parcels ) ? null : (int) $parcels,
			'success'    => isset( $detail['success'] ) && null !== $detail['success'] ? (int) $detail['success'] : null,
			'cancelled'  => isset( $detail['cancelled'] ) && null !== $detail['cancelled'] ? (int) $detail['cancelled'] : null,
			'source'     => isset( $detail['source'] ) && is_string( $detail['source'] ) && '' !== $detail['source']
				? $detail['source']
				: null,
			'couriers'   => $couriers,
			'checked_at' => $checked,
		);
	}

	/**
	 * Courier brand marks, mirroring the platform console's `courier-chip.tsx`
	 * so the same parcel looks the same in both places.
	 *
	 * Each courier is a monogram tile: its initials on its own colours. That is
	 * deliberate, and please do NOT add logo files here.
	 *
	 * This plugin used to bundle the couriers' actual logos. They are the
	 * companies' registered trademarks, and shipping them inside a GPL-licensed
	 * zip put a redistribution question on every store that installed it — one
	 * nobody had answered and nobody needed to be asked. The monogram carries
	 * the same information (you can tell Pathao from RedX at a glance in a
	 * list), never renders as a broken image, and belongs to us.
	 *
	 * BDCourier returns lowercase slugs; keep the keys lowercase.
	 *
	 * These hexes stay here and NOT in SellAIGo_Palette on purpose. They are the
	 * couriers' brand colours, not this plugin's design palette: they change
	 * when BDCourier adds a carrier, never when our design does, and each is
	 * already a named entry beside the label and monogram it belongs with.
	 * Moving the colours into the palette would split one carrier's record
	 * across two files and give the drift test a set of values that have no
	 * counterpart in the stylesheet to drift from. The unbranded fallback in
	 * brand_of() below is the one exception — that pair IS ours.
	 */
	const COURIER_BRAND = array(
		'steadfast' => array( 'label' => 'Steadfast', 'mono' => 'SF', 'bg' => '#e7f0fb', 'fg' => '#14539a' ),
		'pathao'    => array( 'label' => 'Pathao',    'mono' => 'P',  'bg' => '#fdeaef', 'fg' => '#b21f45' ),
		'redx'      => array( 'label' => 'RedX',      'mono' => 'RX', 'bg' => '#fdeaea', 'fg' => '#b32d2e' ),
		'paperfly'  => array( 'label' => 'Paperfly',  'mono' => 'Pf', 'bg' => '#e8f4fd', 'fg' => '#12628f' ),
		'ecourier'  => array( 'label' => 'eCourier',  'mono' => 'eC', 'bg' => '#e6f6ee', 'fg' => '#00844a' ),
		'sundarban' => array( 'label' => 'Sundarban', 'mono' => 'Sb', 'bg' => '#e5f5f4', 'fg' => '#0f6f6a' ),
		'carrybee'  => array( 'label' => 'CarryBee',  'mono' => 'CB', 'bg' => '#fdf3e0', 'fg' => '#8a5a00' ),
		'parceldex' => array( 'label' => 'ParcelDex', 'mono' => 'Px', 'bg' => '#ecebfb', 'fg' => '#3f38a8' ),
	);

	/**
	 * Brand record for a slug. An unknown courier — BDCourier adds them without
	 * telling anyone — falls back to a neutral tile with its first letter and a
	 * tidied-up name, so it appears sensibly instead of blank.
	 */
	public static function brand_of( $slug ) {
		$slug = strtolower( trim( (string) $slug ) );
		if ( isset( self::COURIER_BRAND[ $slug ] ) ) {
			return self::COURIER_BRAND[ $slug ];
		}
		return array(
			'label'  => '' === $slug ? __( 'Unknown courier', 'sellaigo-for-woocommerce' ) : ucfirst( $slug ),
			'mono'   => '' === $slug ? '?' : strtoupper( substr( $slug, 0, 1 ) ),
			// The same neutral pair the "no previous order" pill uses, taken
			// from the palette rather than re-typed: an unbranded tile is not
			// a colour decision of its own. Real hex, not var(), because this
			// lands in a style="" attribute on a <span> that also renders in
			// contexts this class does not print CSS for.
			'bg'     => SellAIGo_Palette::value( 'track' ),
			'fg'     => SellAIGo_Palette::value( 'wp-muted' ),
		);
	}

	/**
	 * The courier's monogram tile — its initials on its own colours.
	 *
	 * See COURIER_BRAND for why there is no artwork to render instead.
	 *
	 * @param string $slug BDCourier courier slug.
	 * @param string $name Name as the API gave it, used when the slug is unknown.
	 */
	public static function courier_mark( $slug, $name = '' ) {
		$b     = self::brand_of( $slug );
		$label = '' !== trim( (string) $name ) ? trim( (string) $name ) : $b['label'];

		return sprintf(
			'<span class="sellaigo-cmark" style="background:%s;color:%s" title="%s" aria-hidden="true">%s</span>',
			esc_attr( $b['bg'] ),
			esc_attr( $b['fg'] ),
			esc_attr( $label ),
			esc_html( $b['mono'] )
		);
	}

	/** Risk band for the badge — same thresholds the platform's gate uses. */
	public static function tone( $ratio ) {
		if ( null === $ratio ) {
			return 'muted';
		}
		return $ratio >= 80 ? 'ok' : ( $ratio >= 60 ? 'warn' : 'err' );
	}

	/**
	 * The ramp's saturation and lightness, held out here because the contrast
	 * of the white figure printed on the fill rests entirely on the lightness.
	 *
	 * At the lightness this shipped with (38%) that figure measured 3.49:1 at
	 * 93%, 3.08:1 at 61% and 2.88:1 at its worst point (hue 60) against WCAG
	 * 2.2 AA's 4.5:1 for a 10-12px label — the text-shadow below reads better
	 * than that but earns no credit. Only hues 0-30 passed, and by the `$pos`
	 * rule below those are exactly the ratios under ~25% whose figure sits
	 * OUTSIDE the fill, so every case that actually painted white on colour
	 * failed. 29% is the highest whole lightness at this saturation where white
	 * clears 4.5:1 at every hue the ramp can reach (worst 4.67:1 at hue 60, and
	 * still 4.60:1 if a browser rounds each channel up); 30% drops to 4.41:1.
	 * Raise either number and the label goes back under AA.
	 *
	 * One lightness for the whole ramp, rather than clawing brightness back hue
	 * by hue: a per-hue lightness makes the middle of the range darker than both
	 * ends, and a bar whose job is "order these two rows at a glance" must not
	 * encode the value in two directions at once. Choosing the label colour from
	 * the fill's luminance instead does not rescue 38% either — hue 40 there is
	 * 4.20:1 against white and 3.79:1 against `wp-fg` (#1d2327), the ink used
	 * outside the bar, so no label colour passes and the fill has to come down
	 * regardless.
	 */
	const RATIO_FILL_SAT   = 62;
	const RATIO_FILL_LIGHT = 29;

	/**
	 * Lowest ratio whose fill is long enough to sit under the centred figure.
	 *
	 * Pairs with RATIO_FILL_LIGHT: that one makes white legible ON the fill, this
	 * one makes sure the white is actually on the fill and not on bare track. Both
	 * are needed — darkening the fill does nothing for a label floating past its
	 * right edge. See the comment at the `$pos` assignment for the measurements.
	 */
	const RATIO_LABEL_INSIDE_MIN = 72;

	/**
	 * The delivery-success ratio as a filled bar with the figure on it.
	 *
	 * A bar rather than a bare number because this value is read in a hurry,
	 * one row at a time, to answer "do I trust this COD order?" — a length is
	 * comparable at a glance in a way that 72% next to 68% is not.
	 *
	 * Colour runs continuously from red at 0 to green at 100 (hue 0→120), not
	 * in three steps: the three-tone badge put 79% and 61% in the same bucket
	 * while 80% and 79% looked unrelated, which is exactly backwards for a
	 * threshold operators tune by feel. The tone class is still emitted so the
	 * existing ok/warn/err styling and any CSS overrides keep working.
	 *
	 * Below ~32% the fill is too short to hold the label, so the figure moves
	 * outside it — inside it would either overflow the fill or be clipped, and
	 * a low ratio is precisely the case you must be able to read.
	 */
	public static function ratio_bar( $ratio, $parcels = null, $success = null, $cancelled = null ) {
		$pct  = max( 0, min( 100, (float) $ratio ) );
		$hue  = (int) round( $pct * 1.2 );
		$fill = sprintf( 'hsl(%d %d%% %d%%)', $hue, self::RATIO_FILL_SAT, self::RATIO_FILL_LIGHT );
		/*
		 * 72, not 32. The label is a SIBLING of the fill, not a child of it, and
		 * `.inside` gives it `left:0;width:100%;text-align:center` — so it centres
		 * on the TRACK while the fill only reaches `$pct` of it. Until the fill
		 * passes the centred glyph box, the white figure sits on bare `track`
		 * (#f0f0f1) at 1.14:1, which is not low contrast so much as invisible.
		 *
		 * Measured in a browser rather than reasoned about, at both widths this
		 * bar renders at: the glyphs clear the fill from 58% on a 168px track, and
		 * only from 72% on the 56px minimum the orders column uses. 72 is the
		 * threshold that holds at every width.
		 *
		 * The cost is that 32-71 now reads outside instead of inside. That is the
		 * right trade: outside is `wp-fg` (#1d2327) on the track at 13.95:1, so
		 * the figure is legible in exactly the mid-range where it used to
		 * disappear.
		 */
		$pos  = $pct >= self::RATIO_LABEL_INSIDE_MIN ? 'inside' : 'outside';
		$tone = self::tone( $ratio );

		/*
		 * When the delivered/returned split is known the bar shows it directly:
		 * green for what landed, red for what came back, and the track showing
		 * through for anything still moving. One length then answers both "how
		 * often does this number take delivery" and "how much of the rest
		 * actually bounced" — a 70% with 30% red is a different parcel from a
		 * 70% with nothing red and three still in transit.
		 *
		 * Colour is never the only carrier: the figure stays on the bar, the
		 * counts sit in their own labelled pills beside it, and the aria-label
		 * spells the whole thing out.
		 */
		$segmented = null !== $success && null !== $cancelled && $parcels > 0;
		$okPct     = $segmented ? max( 0, min( 100, ( (int) $success / (int) $parcels ) * 100 ) ) : 0;
		$errPct    = $segmented ? max( 0, min( 100 - $okPct, ( (int) $cancelled / (int) $parcels ) * 100 ) ) : 0;
		// Round the right end only when the two segments actually reach it;
		// otherwise the red would look finished while parcels are still moving.
		$filled = $okPct + $errPct;
		// Where the figure can be read. Centred and white while it sits over a
		// segment; once most of the bar is bare track it moves right and turns
		// dark, so a low ratio — the one you most need to read — stays legible.
		if ( $segmented ) {
			$pos = $filled >= 55 ? 'inside' : 'outside';
		}

		if ( $segmented ) {
			$label = sprintf(
				/* translators: 1: success percentage, 2: delivered count, 3: returned count, 4: total parcels */
				__( 'Courier delivery success %1$s%% — %2$s delivered, %3$s returned, of %4$s parcels', 'sellaigo-for-woocommerce' ),
				round( $pct ),
				$success,
				$cancelled,
				$parcels
			);
		} elseif ( null === $parcels ) {
			/* translators: %s: delivery success percentage */
			$label = sprintf( __( 'Courier delivery success %s%%', 'sellaigo-for-woocommerce' ), round( $pct ) );
		} else {
			$label = sprintf(
				/* translators: 1: success percentage, 2: number of past parcels */
				__( 'Courier delivery success %1$s%% over %2$s parcels', 'sellaigo-for-woocommerce' ),
				round( $pct ),
				$parcels
			);
		}

		ob_start();
		?>
		<div class="sellaigo-ratio <?php echo esc_attr( $tone . ' ' . $pos ); ?>">
			<div class="sellaigo-ratio-track" role="progressbar"
				aria-valuemin="0" aria-valuemax="100"
				aria-valuenow="<?php echo esc_attr( round( $pct ) ); ?>"
				aria-label="<?php echo esc_attr( $label ); ?>">
				<?php if ( $segmented ) : ?>
					<div class="sellaigo-ratio-fill is-ok<?php echo $errPct <= 0 && $filled >= 99.5 ? ' is-full' : ''; ?>" style="width:<?php echo esc_attr( $okPct ); ?>%"></div>
					<?php if ( $errPct > 0 ) : ?>
						<div class="sellaigo-ratio-fill is-err<?php echo $filled >= 99.5 ? ' is-full' : ''; ?>" style="left:<?php echo esc_attr( $okPct ); ?>%;width:<?php echo esc_attr( $errPct ); ?>%"></div>
					<?php endif; ?>
				<?php else : ?>
					<div class="sellaigo-ratio-fill" style="width:<?php echo esc_attr( $pct ); ?>%;background:<?php echo esc_attr( $fill ); ?>"></div>
				<?php endif; ?>
				<span class="sellaigo-ratio-val"><?php echo esc_html( round( $pct ) . '%' ); ?></span>
			</div>
			<?php
			/*
			 * The parcel total is only spelled out when the caller has no other
			 * way to show it. Once the figures are on their own line above, a
			 * "25 parcels" beside the bar repeats the first pill and takes width
			 * the bar could have used — which is exactly what it did in the real
			 * orders list.
			 */
			?>
			<?php if ( null !== $parcels && ! $segmented ) : ?>
				<span class="sellaigo-ratio-meta">
					<?php
					printf(
						/* translators: %s: number of parcels */
						esc_html( _n( '%s parcel', '%s parcels', (int) $parcels, 'sellaigo-for-woocommerce' ) ),
						esc_html( $parcels )
					);
					?>
				</span>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/* ── Order screen ────────────────────────────────────────────────────── */

	public function add_meta_box() {
		$screens = array( 'shop_order', 'woocommerce_page_wc-orders' );
		foreach ( $screens as $screen ) {
			add_meta_box(
				'sellaigo_order_courier',
				__( 'Courier history', 'sellaigo-for-woocommerce' ),
				array( $this, 'render_meta_box' ),
				$screen,
				'side',
				'default'
			);
		}
	}

	public function render_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order ) {
			return;
		}
		echo $this->cell( $order, true ); // phpcs:ignore WordPress.Security.EscapeOutput
		wp_nonce_field( self::NONCE, 'sellaigo_courier_nonce' );
	}

	/**
	 * The courier cell, rendered server-side and returned verbatim by the AJAX
	 * recheck — so what appears after a check is what a reload renders.
	 */
	public function cell( WC_Order $order, $detailed = false ) {
		$phone = trim( (string) $order->get_billing_phone() );
		if ( '' === $phone ) {
			return '<span class="sellaigo-dim">' . esc_html__( 'No phone on this order', 'sellaigo-for-woocommerce' ) . '</span>';
		}

		$snap   = $this->snapshot( $order );
		$active = $this->settings->is_active();
		$why    = $active
			? __( 'Look up this number\'s courier delivery history', 'sellaigo-for-woocommerce' )
			: __( 'Connection is paused — activate it in SellAIGo → Settings', 'sellaigo-for-woocommerce' );

		ob_start();
		?>
		<div class="sellaigo-ordc" data-order="<?php echo esc_attr( $order->get_id() ); ?>">
			<?php if ( null === $snap ) : ?>
				<button type="button" class="button button-small sellaigo-ordc-check" title="<?php echo esc_attr( $why ); ?>" <?php disabled( ! $active ); ?>>
					<?php esc_html_e( 'Check courier history', 'sellaigo-for-woocommerce' ); ?>
				</button>
				<?php if ( ! $active ) : ?>
					<span class="sellaigo-ordc-why"><?php esc_html_e( 'connection paused', 'sellaigo-for-woocommerce' ); ?></span>
				<?php endif; ?>
			<?php else : ?>
				<?php
				$tone    = self::tone( $snap['ratio'] );
				$checked = $snap['checked_at'] ? human_time_diff( strtotime( $snap['checked_at'] . ' UTC' ) ) : '';
				?>
				<?php
				/*
				 * The tally, above the bar: parcels sent | delivered | returned |
				 * past orders at THIS shop.
				 *
				 * The bar answers "how often does this number take delivery"; it
				 * cannot say how much evidence is behind it. 100% over one parcel
				 * and 100% over forty are the same bar and a completely different
				 * decision, so the counts have to be on the row, not one click
				 * away in a panel nobody opens while scanning.
				 *
				 * The fourth figure is deliberately a different kind of number —
				 * how this customer has behaved HERE, which the national ratio
				 * knows nothing about. A 55% number who has taken four parcels
				 * from you and refused none is not a 55% risk to you.
				 */
				$mine = $this->customer_order_count( $order );
				?>
				<div class="sellaigo-ordc-row">
				<div class="sellaigo-ordc-counts">
					<?php if ( null !== $snap['parcels'] ) : ?>
						<span class="sellaigo-pill total" title="<?php esc_attr_e( 'Parcels this number has been sent, across all couriers', 'sellaigo-for-woocommerce' ); ?>">
							<?php echo esc_html( number_format_i18n( $snap['parcels'] ) ); ?>
						</span>
					<?php endif; ?>
					<?php if ( null !== $snap['success'] ) : ?>
						<span class="sellaigo-pill ok" title="<?php esc_attr_e( 'Delivered', 'sellaigo-for-woocommerce' ); ?>">
							<?php echo esc_html( number_format_i18n( $snap['success'] ) ); ?>
						</span>
					<?php endif; ?>
					<?php if ( null !== $snap['cancelled'] ) : ?>
						<span class="sellaigo-pill err" title="<?php esc_attr_e( 'Returned / refused', 'sellaigo-for-woocommerce' ); ?>">
							<?php echo esc_html( number_format_i18n( $snap['cancelled'] ) ); ?>
						</span>
					<?php endif; ?>
					<?php if ( $mine ) : ?>
						<span class="sellaigo-pill mine" title="<?php esc_attr_e( 'Orders this customer has placed at this shop before', 'sellaigo-for-woocommerce' ); ?>">
							<?php
							printf(
								/* translators: %s: number of past orders at this shop */
								esc_html( _n( '%s order', '%s orders', (int) $mine, 'sellaigo-for-woocommerce' ) ),
								esc_html( number_format_i18n( $mine ) )
							);
							?>
						</span>
					<?php elseif ( 0 === $mine ) : ?>
						<span class="sellaigo-pill first" title="<?php esc_attr_e( 'No previous order at this shop', 'sellaigo-for-woocommerce' ); ?>">
							<?php esc_html_e( 'first', 'sellaigo-for-woocommerce' ); ?>
						</span>
					<?php endif; ?>
				</div>

					<?php if ( null === $snap['ratio'] ) : ?>
						<span class="sellaigo-dim sellaigo-ordc-nohist" title="<?php esc_attr_e( 'No BDCourier history for this number, or BDCourier is not configured for this store.', 'sellaigo-for-woocommerce' ); ?>">
							<?php esc_html_e( 'No history', 'sellaigo-for-woocommerce' ); ?>
						</span>
					<?php else : ?>
						<?php
						// Delivered/returned are passed so the bar can show the
						// split in place rather than only the headline figure.
						echo self::ratio_bar( $snap['ratio'], $snap['parcels'], $snap['success'], $snap['cancelled'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- ratio_bar() escapes.
						?>
					<?php endif; ?>

					<?php
					/*
					 * Both controls are icons on their own row under the bar.
					 * As text they were the widest things in the column while
					 * being the least-used controls in it, and the figures are
					 * what the column exists to show. Icon-only demands a name
					 * for anyone not seeing it, so the words survive in
					 * aria-label and title — which is also where the "why" copy
					 * explains a paused connection.
					 */
					?>
					<div class="sellaigo-ordc-actions">
						<?php if ( ! $detailed ) : ?>
							<button type="button" class="button-link sellaigo-ordc-eye sellaigo-ordc-icon"
								title="<?php esc_attr_e( 'See the full courier history and this customer\'s past orders', 'sellaigo-for-woocommerce' ); ?>"
								aria-label="<?php esc_attr_e( 'See the full courier history', 'sellaigo-for-woocommerce' ); ?>">
								<span class="dashicons dashicons-visibility" aria-hidden="true"></span>
							</button>
						<?php endif; ?>
						<button type="button" class="button-link sellaigo-ordc-check sellaigo-ordc-icon"
							title="<?php echo esc_attr( $why ); ?>"
							aria-label="<?php esc_attr_e( 'Recheck courier history', 'sellaigo-for-woocommerce' ); ?>"
							<?php disabled( ! $active ); ?>>
							<span class="dashicons dashicons-update" aria-hidden="true"></span>
						</button>
						<?php if ( ! $active ) : ?>
							<span class="sellaigo-ordc-why"><?php esc_html_e( 'connection paused', 'sellaigo-for-woocommerce' ); ?></span>
						<?php endif; ?>
					</div>
				</div>

				<?php if ( $detailed && $snap['couriers'] ) : ?>
					<div class="sellaigo-ordc-scroll">
					<table class="sellaigo-ordc-tbl">
						<thead><tr>
							<th><?php esc_html_e( 'Courier', 'sellaigo-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Sent', 'sellaigo-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Got', 'sellaigo-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Back', 'sellaigo-for-woocommerce' ); ?></th>
						</tr></thead>
						<tbody>
						<?php foreach ( $snap['couriers'] as $c ) : ?>
							<?php $label = '' !== $c['name'] ? $c['name'] : self::brand_of( $c['slug'] )['label']; ?>
							<tr>
								<td class="sellaigo-ordc-courier">
									<?php
									// The logo does the recognising; the name is
									// there for a screen reader and for a courier
									// we ship no artwork for.
									echo self::courier_mark( $c['slug'], $label ); // phpcs:ignore WordPress.Security.EscapeOutput -- courier_mark() escapes.
									?>
									<span class="sellaigo-ordc-cname"><?php echo esc_html( $label ); ?></span>
								</td>
								<td><?php echo esc_html( number_format_i18n( $c['total'] ) ); ?></td>
								<td class="sellaigo-num-ok"><?php echo esc_html( number_format_i18n( $c['success'] ) ); ?></td>
								<td class="sellaigo-num-err"><?php echo esc_html( number_format_i18n( $c['cancelled'] ) ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					</div>
				<?php endif; ?>

				<?php
				$hist = $detailed ? $this->customer_history( $order ) : null;
				if ( $hist && $hist['total'] > 0 ) :
					?>
					<div class="sellaigo-ordc-hist">
						<strong><?php
						/* translators: %s: number of previous orders this customer has at this shop. */
						echo esc_html( sprintf( _n( '%s past order here', '%s past orders here', $hist['total'], 'sellaigo-for-woocommerce' ), number_format_i18n( $hist['total'] ) ) ); ?></strong>
						<span class="sellaigo-num-ok"><?php
						/* translators: %s: number of past orders the customer kept. */
						echo esc_html( sprintf( __( '%s kept', 'sellaigo-for-woocommerce' ), number_format_i18n( $hist['completed'] ) ) ); ?></span>
						<span class="sellaigo-num-err"><?php
						/* translators: %s: number of past orders the customer cancelled. */
						echo esc_html( sprintf( __( '%s cancelled', 'sellaigo-for-woocommerce' ), number_format_i18n( $hist['cancelled'] ) ) ); ?></span>
						<?php if ( $hist['spent'] > 0 ) : ?>
							<span class="sellaigo-dim"><?php echo wp_kses_post( wc_price( $hist['spent'] ) ); ?></span>
						<?php endif; ?>
					</div>
				<?php elseif ( $detailed && null !== $hist ) : ?>
					<div class="sellaigo-ordc-hist sellaigo-dim">
						<?php esc_html_e( 'First order from this customer.', 'sellaigo-for-woocommerce' ); ?>
					</div>
				<?php endif; ?>

				<?php
				/*
				 * Say so when the figures did NOT come from the national lookup.
				 * BDCourier goes down; the platform then falls back to Steadfast's
				 * own fraud check, and failing that to this shop's own delivery
				 * outcomes. Both are narrower — a 100% built from three of your
				 * own parcels is not the same evidence as 100% over forty across
				 * every courier — and an operator who is not told cannot know
				 * which they are looking at.
				 */
				$src = $snap['source'];
				if ( $src ) :
					$note = 'steadfast_fraud_check' === $src
						? __( 'From Steadfast only — the national lookup was unavailable.', 'sellaigo-for-woocommerce' )
						: ( 'platform_orders' === $src
							? __( 'From your own deliveries — the national lookup was unavailable.', 'sellaigo-for-woocommerce' )
							: '' );
					?>
					<?php if ( '' !== $note ) : ?>
						<div class="sellaigo-ordc-src" title="<?php echo esc_attr( $note ); ?>">
							<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
							<?php if ( $detailed ) : ?>
								<?php echo esc_html( $note ); ?>
							<?php else : ?>
								<?php
								echo esc_html(
									'steadfast_fraud_check' === $src
										? __( 'Steadfast only', 'sellaigo-for-woocommerce' )
										: __( 'Your orders only', 'sellaigo-for-woocommerce' )
								);
								?>
							<?php endif; ?>
						</div>
					<?php endif; ?>
				<?php endif; ?>

				<?php if ( $detailed && $checked ) : ?>
					<div class="sellaigo-dim sellaigo-ordc-when">
						<?php
						/* translators: %s: human-readable time difference, e.g. "3 hours" */
						echo esc_html( sprintf( __( 'Checked %s ago', 'sellaigo-for-woocommerce' ), $checked ) );
						?>
					</div>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/* ── Orders list column ──────────────────────────────────────────────── */

	public function add_column( $columns ) {
		$label = __( 'Courier', 'sellaigo-for-woocommerce' );
		$out   = array();
		foreach ( $columns as $key => $value ) {
			$out[ $key ] = $value;
			if ( 'order_status' === $key ) {
				$out['sellaigo_courier'] = $label;
			}
		}
		if ( ! isset( $out['sellaigo_courier'] ) ) {
			$out['sellaigo_courier'] = $label;
		}
		return $out;
	}

	public function render_column_legacy( $column, $post_id ) {
		if ( 'sellaigo_courier' === $column ) {
			$order = wc_get_order( $post_id );
			if ( $order ) {
				echo $this->cell( $order ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
		}
	}

	public function render_column_hpos( $column, $order ) {
		if ( 'sellaigo_courier' === $column && $order instanceof WC_Order ) {
			echo $this->cell( $order ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}

	/**
	 * The palette entries assets() seeds and then paints with.
	 *
	 * A constant rather than a literal at the call site so the list is one
	 * greppable thing and tests/test-palette-drift.php can hold it against the
	 * `var(--sellaigo-*)` uses in the block below: a name that is used but not
	 * seeded resolves to nothing and the colour disappears, which is precisely
	 * the regression this whole arrangement exists to make impossible.
	 *
	 * Six of these are WordPress's own colours, not SellAIGo's — the icons
	 * belong to wp-admin's table. See SellAIGo_Palette::WP.
	 */
	const STYLE_COLOURS = array(
		// Chips.
		'info-wash',
		'chip-blue-ink',
		'ok-wash',
		'chip-green-ink',
		'chip-red-bed',
		'chip-red-ink',
		'chip-violet-bed',
		'chip-violet-ink',
		'wp-grey-40',
		// Ratio bar.
		'track',
		'wp-border',
		'bar-ok',
		'bar-err',
		'bar-ink',
		'wp-fg',
		// Breakdown table + prose.
		'sunk-2',
		'num-ok',
		'num-err',
		'note-warn',
		'wp-muted',
		// Icon buttons — wp-admin's link colours, deliberately.
		'wp-link',
		'wp-link-wash',
		'wp-link-hover',
		// Modal.
		'card',
	);

	/**
	 * Styles and the click handler, only on screens that show a cell.
	 */
	public function assets() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? $screen->id : '';
		if ( ! in_array( $id, array( 'edit-shop_order', 'woocommerce_page_wc-orders', 'shop_order' ), true ) ) {
			return;
		}
		SellAIGo_Admin_Shell::enqueue_style( 'admin-courier', SellAIGo_Palette::vars( self::STYLE_COLOURS, 'body' ) );
		SellAIGo_Admin_Shell::enqueue_script(
			'admin-courier',
			'SellAIGoCourier',
			array(
				'nonce' => wp_create_nonce( self::NONCE ),
				'busy' => __( 'Checking…', 'sellaigo-for-woocommerce' ),
				'failed' => __( 'Check failed', 'sellaigo-for-woocommerce' ),
				'loading' => __( 'Loading…', 'sellaigo-for-woocommerce' ),
				'close' => __( 'Close', 'sellaigo-for-woocommerce' ),
			)
		);
	}

	/* ── AJAX ────────────────────────────────────────────────────────────── */

	public function ajax_recheck() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'edit_shop_orders' ) && ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'sellaigo-for-woocommerce' ) ), 403 );
		}
		if ( ! $this->settings->is_active() ) {
			wp_send_json_error( array( 'message' => __( 'Connection is paused. Activate it first.', 'sellaigo-for-woocommerce' ) ) );
		}

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'sellaigo-for-woocommerce' ) ) );
		}

		$phone = trim( (string) $order->get_billing_phone() );
		if ( '' === $phone ) {
			wp_send_json_error( array( 'message' => __( 'No phone on this order.', 'sellaigo-for-woocommerce' ) ) );
		}

		// Forced: the operator pressed Recheck, so they must get a fresh answer
		// rather than the one they are trying to replace. Still routed through
		// the shared lookup, which keeps the number out of the request URL and
		// refreshes the cache the automatic paths read.
		$res = self::cached_lookup( $this->api, $phone, true );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		$this->save( $order, $phone, is_array( $res ) ? $res : array() );

		$fresh = wc_get_order( $order_id );
		if ( ! $fresh || null === $this->snapshot( $fresh ) ) {
			wp_send_json_error( array( 'message' => __( 'Looked it up, but the result could not be saved.', 'sellaigo-for-woocommerce' ) ) );
		}

		$detailed = ! empty( $_POST['detailed'] );
		wp_send_json_success( array( 'html' => $this->cell( $fresh, $detailed ) ) );
	}

	/**
	 * The stored detail, for the eye button's popup.
	 *
	 * Deliberately does NOT look anything up: every BDCourier call is billed,
	 * and opening a panel to read a number you already paid for must not buy it
	 * again. Recheck is the only thing that spends money, and it is a separate,
	 * explicit press.
	 */
	public function ajax_detail() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'edit_shop_orders' ) && ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'sellaigo-for-woocommerce' ) ), 403 );
		}
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'sellaigo-for-woocommerce' ) ) );
		}
		wp_send_json_success(
			array(
				'html'  => $this->cell( $order, true ),
				/* translators: %s: order number */
				'title' => sprintf( __( 'Order #%s — courier history', 'sellaigo-for-woocommerce' ), $order->get_order_number() ),
			)
		);
	}

	/**
	 * How this customer has behaved at THIS shop, alongside their behaviour
	 * across the courier network.
	 *
	 * The BDCourier ratio describes a phone number nationally; it says nothing
	 * about whether this particular shop has been paid by this particular
	 * person before. A 55% national ratio reads very differently when the
	 * customer has taken four parcels from you and refused none — which is
	 * exactly the call an operator is making when they look at a COD order.
	 *
	 * Matched on billing e-mail first (stable, and what WooCommerce indexes),
	 * falling back to the phone, so guest checkouts still resolve. The current
	 * order is excluded — it is not part of its own history.
	 */
	/**
	 * Are orders stored in WooCommerce's own tables (HPOS) rather than posts?
	 *
	 * Public because the duplicate-order guard in SellAIGo_Fraud has to ask the
	 * same question and get the same answer — two copies of this drift the
	 * moment one of them is taught about a new storage mode.
	 */
	public static function hpos_enabled() {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Order ids carrying this billing phone, on the legacy post store.
	 *
	 * Direct SQL because that store rejects both `billing_phone` and
	 * `meta_query`, and there is no other way to ask it the question. Bounded
	 * and prepared; the phone is the only input.
	 *
	 * Public for the same reason as `hpos_enabled()` — the duplicate-order
	 * guard needs this exact query, and the legacy store's refusal to accept
	 * `billing_phone` is not a fact worth learning twice.
	 *
	 * @param string $phone
	 * @param int    $exclude_id Order to leave out (0 = none, e.g. pre-checkout).
	 */
	public static function order_ids_by_phone( $phone, $exclude_id ) {
		global $wpdb;
		// Match every plausible WRITTEN form of the same number, not the exact
		// bytes the shopper happened to type. `_billing_phone` is stored
		// verbatim, so `01712-345678` and `01712345678` are different strings
		// and an exact comparison both misses real repeat customers and lets a
		// duplicate through to anyone who adds a dash. An IN() over a short
		// candidate list stays sargable on the meta_value index.
		$variants = self::phone_variants( $phone );
		if ( ! $variants ) {
			return array();
		}
		$placeholders = implode( ', ', array_fill( 0, count( $variants ), '%s' ) );
		$params       = $variants;
		$params[]     = (int) $exclude_id;

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT pm.post_id
				   FROM {$wpdb->postmeta} pm
				   JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				  WHERE pm.meta_key = '_billing_phone'
				    AND pm.meta_value IN ({$placeholders})
				    AND p.post_type = 'shop_order'
				    AND p.ID <> %d
				  ORDER BY p.post_date DESC
				  LIMIT 100", // phpcs:ignore WordPress.DB.PreparedSQL
				$params
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * The written forms one phone number is plausibly stored as.
	 *
	 * Bangladesh mobile numbers are eleven digits beginning `01`, and shoppers
	 * type them with dashes, spaces, a `+880` or a bare `880`. Everything is
	 * reduced to the eleven-digit national form and then expanded back into the
	 * handful of shapes WooCommerce may already hold, so the comparison is
	 * about the NUMBER rather than its punctuation.
	 *
	 * @param string $phone Raw input.
	 * @return string[] Unique candidates, empty when there is nothing to match.
	 */
	/**
	 * The canonical national form of a phone number, or '' if there isn't one.
	 *
	 * Bangladesh mobile numbers are eleven digits beginning `01`; shoppers type
	 * them with dashes, spaces, a `+880` or a bare `880`. Reducing to one form
	 * is what lets two spellings of the same number share a single paid lookup.
	 *
	 * @param string $phone
	 * @return string
	 */
	public static function normalize_phone( $phone ) {
		$digits = preg_replace( '/\D+/', '', (string) $phone );
		if ( '' === $digits ) {
			return '';
		}
		if ( 0 === strpos( $digits, '880' ) ) {
			$digits = substr( $digits, 3 );
		}
		if ( '' === $digits ) {
			return '';
		}
		return ( '0' === $digits[0] ) ? $digits : '0' . $digits;
	}

	/**
	 * One paid courier lookup, shared.
	 *
	 * Every call to /connect/courier is billed to the merchant, and three
	 * separate paths asked for the same number within seconds of each other:
	 * the checkout gate, the queued per-order check, and the admin recheck. A
	 * short transient keyed on the NORMALISED number collapses them onto one
	 * answer, so a shopper placing an order costs one lookup rather than three.
	 *
	 * Failures are deliberately NOT cached — every caller fails open on an
	 * error, and caching that would extend an outage into a window where the
	 * gate silently does nothing.
	 *
	 * `$force` is for the one case the cache must never serve: an operator
	 * pressing Recheck. They are asking BECAUSE they think the stored answer is
	 * wrong, so handing back the cached copy would make the button do nothing
	 * visible. A forced call still refreshes the cache for everyone else.
	 *
	 * @param SellAIGo_Api_Client $api
	 * @param string             $phone
	 * @param bool               $force Skip the cached answer (operator-initiated).
	 * @return array|WP_Error|null Null when there is no number to look up.
	 */
	public static function cached_lookup( SellAIGo_Api_Client $api, $phone, $force = false ) {
		$norm = self::normalize_phone( $phone );
		if ( '' === $norm ) {
			return null;
		}
		$key = 'sellaigo_cr_' . md5( $norm );
		if ( ! $force ) {
			$hit = get_transient( $key );
			if ( is_array( $hit ) ) {
				return $hit;
			}
		}

		// POST, so the number travels in the BODY.
		//
		// As a query parameter the customer's phone number is written into the
		// access log of every hop between here and the platform — this server,
		// any reverse proxy, any CDN — and those logs are retained, shipped and
		// backed up far outside the store's own data handling. A request body is
		// not logged that way.
		//
		// Older platform builds only expose the GET form, so a 404/405 falls
		// back to it rather than silently disabling the courier gate on a store
		// that has not been updated yet.
		$res = $api->post( '/connect/courier', array( 'phone' => $phone ) );
		if ( is_wp_error( $res ) ) {
			/*
			 * `get_error_data()` takes an error CODE, not a data key. Asking it
			 * for 'status' looked up an error code that never exists — the code
			 * here is `sellaigo_http_404` — so it returned null, `(int) null` is 0,
			 * 0 is not in the list, and the fallback never ran.
			 *
			 * The platform exposes this route as GET only, so the POST always
			 * 404s and the retry is not a legacy path at all: it is the only path
			 * that works. Every courier check surfaced the 404 and the gate was
			 * dead in the field while looking correct in review.
			 *
			 * Read the whole array and index it, the way every other caller in
			 * this plugin already does.
			 */
			$data   = $res->get_error_data();
			$status = ( is_array( $data ) && isset( $data['status'] ) ) ? (int) $data['status'] : 0;
			if ( in_array( $status, array( 404, 405 ), true ) ) {
				$res = $api->get( '/connect/courier?phone=' . rawurlencode( $phone ) );
			}
		}
		if ( is_wp_error( $res ) || ! is_array( $res ) ) {
			return $res;
		}
		set_transient( $key, $res, self::LOOKUP_TTL );
		return $res;
	}

	public static function phone_variants( $phone ) {
		$raw      = trim( (string) $phone );
		$national = self::normalize_phone( $raw );
		if ( '' === $national ) {
			return array();
		}
		$digits = preg_replace( '/\D+/', '', $raw );

		$candidates = array( $raw, $digits, $national );
		if ( strlen( $national ) > 1 ) {
			$bare         = substr( $national, 1 );  // drop the leading 0
			$candidates[] = '880' . $bare;
			$candidates[] = '+880' . $bare;
		}
		return array_values( array_unique( array_filter( $candidates, 'strlen' ) ) );
	}

	/**
	 * How many past orders this customer has here — the number alone.
	 *
	 * Split out from customer_history() because the orders LIST now shows it on
	 * every row, and hydrating up to 100 WC_Order objects per row to arrive at
	 * one integer would be the single most expensive thing on that screen.
	 * `return => 'ids'` keeps the same query and the same HPOS/legacy handling
	 * without instantiating anything.
	 *
	 * Memoised per request: the list renders one cell per row, and a shop where
	 * the same customer has several pending orders would otherwise repeat an
	 * identical query for each of them.
	 *
	 * @return int|null null when the order carries neither e-mail nor phone.
	 */
	public function customer_order_count( WC_Order $order ) {
		static $memo = array();

		$args = $this->history_query_args( $order, 'ids' );
		if ( null === $args ) {
			return null;
		}
		// The memo has to be keyed on the CUSTOMER, not on the row.
		//
		// `exclude` holds the current order id, so including it in the key gave
		// every row its own key and the memo never once hit — the orders list
		// ran a wc_get_orders (plus, off HPOS, a raw postmeta scan) for every
		// single row, which is exactly the cost this memo exists to avoid.
		// Query the customer's orders WITHOUT the exclusion, cache that, and
		// subtract the current order if it is in the set.
		$this_id = $order->get_id();
		unset( $args['exclude'] );

		$key = md5( wp_json_encode( $args ) );
		if ( ! array_key_exists( $key, $memo ) ) {
			if ( array() === $args ) {
				$memo[ $key ] = array();
			} else {
				$ids          = wc_get_orders( $args );
				$memo[ $key ] = is_array( $ids ) ? array_map( 'intval', $ids ) : array();
			}
		}

		$ids = $memo[ $key ];
		return count( $ids ) - ( in_array( (int) $this_id, $ids, true ) ? 1 : 0 );
	}

	/**
	 * The `wc_get_orders` arguments that mean "this customer's other orders".
	 *
	 * Shared by the count and the full history so the two can never disagree
	 * about who the customer is — they were written apart once and the list
	 * would have said "2 orders" next to a panel listing three.
	 *
	 * @param string $return 'objects' or 'ids'.
	 * @return array|null Empty array = definitively no past orders (skip the
	 *                    query); null = no identifier to match on at all.
	 */
	private function history_query_args( WC_Order $order, $return = 'objects' ) {
		$email = trim( (string) $order->get_billing_email() );
		$phone = trim( (string) $order->get_billing_phone() );
		if ( '' === $email && '' === $phone ) {
			return null;
		}

		$args = array(
			'limit'   => 100,
			'return'  => $return,
			'exclude' => array( $order->get_id() ),
			'status'  => array_keys( wc_get_order_statuses() ),
			'orderby' => 'date',
			'order'   => 'DESC',
		);

		if ( '' !== $email ) {
			$args['billing_email'] = $email;
			return $args;
		}

		// Phone-only is the common case here, not an edge: Bangladeshi
		// checkouts frequently collect no e-mail at all.
		//
		// How to ask depends on where orders live. HPOS understands
		// `billing_phone`; the legacy post store does NOT, and does not accept
		// `meta_query` either — it answers a _doing_it_wrong notice and then
		// returns EVERY order, which would report a first-time buyer as a
		// regular. So that store is queried by id, resolved from postmeta first.
		if ( self::hpos_enabled() ) {
			$args['billing_phone'] = $phone;
			return $args;
		}

		$ids = self::order_ids_by_phone( $phone, $order->get_id() );
		if ( ! $ids ) {
			return array();
		}
		$args['include'] = $ids;
		return $args;
	}

	public function customer_history( WC_Order $order ) {
		$args = $this->history_query_args( $order, 'objects' );
		if ( null === $args ) {
			return null;
		}
		if ( array() === $args ) {
			return array( 'total' => 0, 'completed' => 0, 'cancelled' => 0, 'spent' => 0.0 );
		}

		$orders = wc_get_orders( $args );
		if ( ! is_array( $orders ) || ! $orders ) {
			return array( 'total' => 0, 'completed' => 0, 'cancelled' => 0, 'spent' => 0.0 );
		}

		$out = array( 'total' => 0, 'completed' => 0, 'cancelled' => 0, 'spent' => 0.0 );
		foreach ( $orders as $o ) {
			if ( ! is_a( $o, 'WC_Order' ) ) {
				continue;
			}
			$out['total']++;
			$status = $o->get_status();
			if ( in_array( $status, array( 'completed', 'processing' ), true ) ) {
				$out['completed']++;
				$out['spent'] += (float) $o->get_total();
			} elseif ( in_array( $status, array( 'cancelled', 'refunded', 'failed' ), true ) ) {
				$out['cancelled']++;
			}
		}
		return $out;
	}
}
