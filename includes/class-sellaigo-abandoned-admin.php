<?php
/**
 * "Abandoned carts" admin screen: a submenu under SellAIGo that turns the
 * local capture table ({@see SellAIGo_Abandoned_Sync::table_name()}) into
 * a full operator worklist — headline analytics, a recovery funnel, AJAX
 * search + filters (status / product / date range), and per-row actions:
 * check courier ratio, convert to a WooCommerce order, cancel, mark fake,
 * view details, delete, and (re)sync.
 *
 * Data source is the LOCAL table (no platform round-trip to render). An
 * abandoned cart IS an incomplete order: cancel / fake only flip a local
 * status, delete removes the local row, and none of those touch the platform —
 * the cart was already mirrored there when it was captured. Only Resync (push)
 * and the courier-ratio lookup call the platform API.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Abandoned_Admin {

	const CAPABILITY  = 'manage_woocommerce';
	const PAGE_SLUG   = 'sellaigo-abandoned';
	const PARENT_SLUG = SellAIGo_Settings::PAGE_SLUG;
	const NONCE       = 'sellaigo_abandoned';

	/** Cached headline aggregates for the worklist screen. */
	const STATS_TRANSIENT = 'sellaigo_ab_stats';
	const STATS_TTL       = 120;

	/** Cached product filter options. */
	const PRODUCTS_TRANSIENT = 'sellaigo_ab_products';
	const PRODUCTS_TTL       = 600;
	const PER_PAGE    = 100;

	/** @var SellAIGo_Settings */
	private $settings;
	/** @var SellAIGo_Abandoned_Sync */
	private $abandoned;
	/** @var SellAIGo_Logger */
	private $logger;

	public function __construct( SellAIGo_Settings $settings, SellAIGo_Abandoned_Sync $abandoned, SellAIGo_Logger $logger ) {
		$this->settings  = $settings;
		$this->abandoned = $abandoned;
		$this->logger    = $logger;
	}

	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'wp_ajax_sellaigo_abandoned_resync', array( $this, 'ajax_resync' ) );
		add_action( 'wp_ajax_sellaigo_abandoned_query', array( $this, 'ajax_query' ) );
		add_action( 'wp_ajax_sellaigo_abandoned_courier', array( $this, 'ajax_courier' ) );
		add_action( 'wp_ajax_sellaigo_abandoned_action', array( $this, 'ajax_action' ) );
		add_action( 'wp_ajax_sellaigo_abandoned_bulk', array( $this, 'ajax_bulk' ) );
		add_action( 'wp_ajax_sellaigo_abandoned_details', array( $this, 'ajax_details' ) );
	}

	public function add_menu() {
		add_submenu_page(
			self::PARENT_SLUG,
			__( 'Abandoned carts', 'sellaigo-for-woocommerce' ),
			// Dashicon in the submenu label (WP renders menu titles with markup).
			'<span class="dashicons dashicons-cart" style="font-size:17px;width:17px;height:17px;vertical-align:-3px;"></span> ' . __( 'Abandoned carts', 'sellaigo-for-woocommerce' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/** True once the capture table exists (i.e. the plugin has activated once). */
	private function table_ready() {
		global $wpdb;
		$t = SellAIGo_Abandoned_Sync::table_name();
		return $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ); // phpcs:ignore WordPress.DB
	}

	private function reachable_sql() {
		return "( ( email IS NOT NULL AND email <> '' ) OR ( phone IS NOT NULL AND phone <> '' ) )";
	}

	/**
	 * Headline analytics from cheap aggregates over the local table.
	 *
	 * @return array<string,mixed>
	 */
	private function stats() {
		// These are two unindexed aggregates over the WHOLE table, run before a
		// single row of the worklist is drawn. On a busy store the table grows
		// with traffic, so the screen got slower the more successful the shop
		// was. Cache briefly and invalidate on any write, so the numbers stay
		// honest without being recomputed on every page view and every filter.
		$cached = get_transient( self::STATS_TRANSIENT );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		$t         = SellAIGo_Abandoned_Sync::table_name();
		$reachable = $this->reachable_sql();

		// All analytics are scoped to contactful carts — the same population the
		// worklist shows — so the KPIs and the table always agree.
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB
			"SELECT
				COUNT(*) AS total,
				SUM(CASE WHEN status = 'converted' THEN 1 ELSE 0 END) AS recovered,
				SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled,
				SUM(CASE WHEN status = 'fake' THEN 1 ELSE 0 END) AS fake,
				SUM(CASE WHEN status = 'active' AND synced = 1 THEN 1 ELSE 0 END) AS pushed,
				SUM(CASE WHEN status = 'active' AND synced = 0 THEN 1 ELSE 0 END) AS pending,
				SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS open_count,
				SUM(CASE WHEN status = 'active' THEN subtotal ELSE 0 END) AS open_value,
				SUM(CASE WHEN status = 'converted' THEN subtotal ELSE 0 END) AS recovered_value
			FROM {$t} WHERE {$reachable}",
			ARRAY_A
		);
		$row = is_array( $row ) ? $row : array();

		$funnel = $wpdb->get_results( // phpcs:ignore WordPress.DB
			"SELECT COALESCE(NULLIF(furthest_step, ''), 'unknown') AS step, COUNT(*) AS n
			 FROM {$t} WHERE status = 'active' AND {$reachable} GROUP BY step",
			ARRAY_A
		);
		// Sort by the order a shopper actually moves through checkout, not by
		// size. Ordered by count it is not a funnel at all — it was rendering
		// "Address, Payment, Contact, Review", which is nobody's journey and is
		// why the panel read as meaningless.
		$funnel = self::order_funnel( $funnel );

		$total     = (int) ( $row['total'] ?? 0 );
		$recovered = (int) ( $row['recovered'] ?? 0 );
		$open      = (int) ( $row['open_count'] ?? 0 );
		$open_val  = (float) ( $row['open_value'] ?? 0 );

		$stats = array(
			'total'           => $total,
			'open'            => $open,
			'recovered'       => $recovered,
			'cancelled'       => (int) ( $row['cancelled'] ?? 0 ),
			'fake'            => (int) ( $row['fake'] ?? 0 ),
			'pushed'          => (int) ( $row['pushed'] ?? 0 ),
			'pending'         => (int) ( $row['pending'] ?? 0 ),
			'open_value'      => $open_val,
			'recovered_value' => (float) ( $row['recovered_value'] ?? 0 ),
			'avg_open'        => $open > 0 ? $open_val / $open : 0,
			'recovery_rate'   => $total > 0 ? $recovered / $total : 0,
			'funnel'          => is_array( $funnel ) ? $funnel : array(),
		);
		set_transient( self::STATS_TRANSIENT, $stats, self::STATS_TTL );
		return $stats;
	}

	/**
	 * Drop the cached aggregates. Called after anything that changes a row, so
	 * an operator never acts on a number their own click just invalidated.
	 */
	public static function flush_stats_cache() {
		delete_transient( self::STATS_TRANSIENT );
		delete_transient( self::PRODUCTS_TRANSIENT );
	}

	/**
	 * Build the WHERE clause + prepared args for the current filter set.
	 *
	 * @param array $f status|search|product|from|to
	 * @return array{0:string,1:array}
	 */
	private function build_where( $f ) {
		$reachable = $this->reachable_sql();
		// Base requirement: a worklist entry is an incomplete order, so it must
		// have contact. No-contact rows (legacy captures) never show.
		$clauses   = array( $reachable );
		$args      = array();

		switch ( isset( $f['status'] ) ? $f['status'] : 'active' ) {
			case 'active':
				$clauses[] = "status = 'active'";
				break;
			case 'pending':
				$clauses[] = "status = 'active' AND synced = 0";
				break;
			case 'recovered':
				$clauses[] = "status = 'converted'";
				break;
			case 'cancelled':
				$clauses[] = "status = 'cancelled'";
				break;
			case 'fake':
				$clauses[] = "status = 'fake'";
				break;
			case 'all':
			default:
				break;
		}

		if ( ! empty( $f['search'] ) ) {
			global $wpdb;
			$like      = '%' . $wpdb->esc_like( $f['search'] ) . '%';
			$clauses[] = '( customer_name LIKE %s OR email LIKE %s OR phone LIKE %s OR cart_json LIKE %s )';
			$args[]    = $like;
			$args[]    = $like;
			$args[]    = $like;
			$args[]    = $like;
		}

		if ( ! empty( $f['product'] ) ) {
			// product_id is the first key of each captured line, always followed
			// by a comma, so this can't confuse 123 with 1234.
			$clauses[] = 'cart_json LIKE %s';
			$args[]    = '%"product_id":' . (int) $f['product'] . ',%';
		}

		$date_col = 'COALESCE(created_at, updated_at)';
		if ( ! empty( $f['from'] ) ) {
			$clauses[] = "{$date_col} >= %s";
			$args[]    = $f['from'] . ' 00:00:00';
		}
		if ( ! empty( $f['to'] ) ) {
			$clauses[] = "{$date_col} <= %s";
			$args[]    = $f['to'] . ' 23:59:59';
		}

		return array( implode( ' AND ', $clauses ), $args );
	}

	/** Fetch a filtered page of rows. */
	private function rows( $f ) {
		global $wpdb;
		$t = SellAIGo_Abandoned_Sync::table_name();
		list( $where, $args ) = $this->build_where( $f );
		$args[] = self::PER_PAGE;
		$sql    = "SELECT * FROM {$t} WHERE {$where} ORDER BY updated_at DESC LIMIT %d";
		return (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Distinct products seen across captured carts, for the product filter.
	 * Scans a bounded window of carts (worklist is GC'd to 30 days).
	 *
	 * @return array<int,string> product_id => label
	 */
	private function product_options() {
		// Building this dropdown reads a thousand longtext blobs off disk and
		// JSON-decodes every one of them, on every render of the page, purely to
		// populate a filter most visits never touch. Cached for the same reason
		// as stats(), and invalidated by the same writes.
		$cached = get_transient( self::PRODUCTS_TRANSIENT );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		$t    = SellAIGo_Abandoned_Sync::table_name();
		$rows = (array) $wpdb->get_col( "SELECT cart_json FROM {$t} ORDER BY updated_at DESC LIMIT 1000" ); // phpcs:ignore WordPress.DB
		$out  = array();
		foreach ( $rows as $json ) {
			$lines = json_decode( (string) $json, true );
			if ( ! is_array( $lines ) ) {
				continue;
			}
			foreach ( $lines as $l ) {
				if ( empty( $l['product_id'] ) ) {
					continue;
				}
				$pid = (int) $l['product_id'];
				if ( ! isset( $out[ $pid ] ) ) {
					$out[ $pid ] = ! empty( $l['title'] ) ? (string) $l['title'] : ( '#' . $pid );
				}
			}
		}
		natcasesort( $out );
		set_transient( self::PRODUCTS_TRANSIENT, $out, self::PRODUCTS_TTL );
		return $out;
	}

	/** Currency-format a number using the store's WooCommerce currency symbol. */
	/**
	 * Checkout steps, in the order a shopper meets them.
	 *
	 * `furthest_step` records the last one a cart got to, so read down the list
	 * to see how far people get before they stop.
	 */
	public static function funnel_steps() {
		return array(
			'contact' => array(
				'label' => __( 'Stopped at contact', 'sellaigo-for-woocommerce' ),
				'hint'  => __( 'Started checkout, nothing else filled in', 'sellaigo-for-woocommerce' ),
			),
			'address' => array(
				'label' => __( 'Stopped at address', 'sellaigo-for-woocommerce' ),
				'hint'  => __( 'Knows where it should go — worth a call', 'sellaigo-for-woocommerce' ),
			),
			'payment' => array(
				'label' => __( 'Stopped at payment', 'sellaigo-for-woocommerce' ),
				'hint'  => __( 'One tap from ordering', 'sellaigo-for-woocommerce' ),
			),
			'review'  => array(
				'label' => __( 'Stopped at review', 'sellaigo-for-woocommerce' ),
				'hint'  => __( 'Everything filled in and still stopped', 'sellaigo-for-woocommerce' ),
			),
			'unknown' => array(
				'label' => __( 'Never checked out', 'sellaigo-for-woocommerce' ),
				'hint'  => __( 'Cart built, checkout never opened', 'sellaigo-for-woocommerce' ),
			),
		);
	}

	/** Reorder a funnel result set into checkout order. */
	public static function order_funnel( $rows ) {
		$rows  = is_array( $rows ) ? $rows : array();
		$order = array_keys( self::funnel_steps() );
		$by    = array();
		foreach ( $rows as $r ) {
			$by[ (string) $r['step'] ] = $r;
		}
		$out = array();
		foreach ( $order as $step ) {
			if ( isset( $by[ $step ] ) ) {
				$out[] = $by[ $step ];
				unset( $by[ $step ] );
			}
		}
		// Anything the plugin does not know about keeps its place at the end
		// rather than being dropped — a future checkout step must not vanish.
		return array_merge( $out, array_values( $by ) );
	}

	private function money( $n, $currency = '' ) {
		$symbol = '';
		if ( function_exists( 'get_woocommerce_currency_symbol' ) ) {
			$symbol = html_entity_decode( get_woocommerce_currency_symbol( $currency ? $currency : null ) );
		}
		return $symbol . number_format_i18n( (float) $n, 0 );
	}

	/** Classify a row into a status label + tone for the badge. */
	private function row_status( $row ) {
		$reachable = ( ! empty( $row->email ) || ! empty( $row->phone ) );
		switch ( $row->status ) {
			case 'converted':
				return array( 'recovered', __( 'Recovered', 'sellaigo-for-woocommerce' ), 'ok' );
			case 'cancelled':
				return array( 'cancelled', __( 'Cancelled', 'sellaigo-for-woocommerce' ), 'muted' );
			case 'fake':
				return array( 'fake', __( 'Fake', 'sellaigo-for-woocommerce' ), 'err' );
		}
		if ( ! $reachable ) {
			return array( 'unreachable', __( 'Unreachable', 'sellaigo-for-woocommerce' ), 'muted' );
		}
		if ( (int) $row->synced === 1 ) {
			return array( 'pushed', __( 'Pushed', 'sellaigo-for-woocommerce' ), 'info' );
		}
		return array( 'pending', __( 'Pending push', 'sellaigo-for-woocommerce' ), 'warn' );
	}

	/** Tone class for a delivery-success percent, matching the platform's bands. */
	private function ratio_tone( $pct ) {
		return $pct >= 80 ? 'g' : ( $pct >= 60 ? 'a' : 'r' );
	}

	/**
	 * The courier cell for one cart: either an unchecked "Check ratio" button,
	 * or the saved result — headline badge, per-courier breakdown, and when it
	 * was last checked.
	 *
	 * Rendered here rather than in JS so that the cell an operator sees the
	 * instant a check returns is byte-identical to the one they see after a
	 * reload or a filter change. {@see ajax_courier()} returns this same markup.
	 *
	 * @param object $row
	 * @param bool   $active Connection is live (a lookup can actually be made).
	 * @return string
	 */
	private function courier_cell( $row, $active ) {
		if ( empty( $row->phone ) ) {
			return '';
		}
		$snap = $this->abandoned->courier_snapshot( $row );

		// A disabled button with no explanation on it reads as broken. The
		// lookup needs a live platform connection, so when the connection is
		// paused the control says so on itself rather than relying on the
		// operator connecting it to the notice at the top of the screen.
		$why = $active
			? __( 'Look up this number\'s courier delivery history (BDCourier, via the platform)', 'sellaigo-for-woocommerce' )
			: __( 'Connection is paused — activate it in SellAIGo → Settings to check courier history', 'sellaigo-for-woocommerce' );

		ob_start();
		?>
		<div class="sellaigo-courier" data-phone="<?php echo esc_attr( $row->phone ); ?>">
			<?php if ( null === $snap ) : ?>
				<button type="button" class="button-link sellaigo-check-courier" title="<?php echo esc_attr( $why ); ?>" <?php disabled( ! $active ); ?>><span class="dashicons dashicons-search"></span> <?php esc_html_e( 'Check ratio', 'sellaigo-for-woocommerce' ); ?></button>
				<?php if ( ! $active ) : ?>
					<span class="sellaigo-courier-why"><?php esc_html_e( 'connection paused', 'sellaigo-for-woocommerce' ); ?></span>
				<?php endif; ?>
			<?php else : ?>
				<?php
				$checked = $snap['checked_at'] ? human_time_diff( strtotime( $snap['checked_at'] . ' UTC' ) ) : '';
				$rows    = $snap['couriers'];
				?>
				<?php
				/*
				 * Same shape as the orders list, deliberately: an operator moves
				 * between the two screens all day and a delivery ratio that is a
				 * pill here and a segmented bar there reads as two different
				 * measurements. The bar is rendered by the orders-list class so
				 * there is one implementation of the green/red split, not two
				 * that drift.
				 */
				?>
				<div class="sellaigo-courier-head">
					<?php if ( null !== $snap['parcels'] || null !== $snap['success'] || null !== $snap['cancelled'] ) : ?>
						<span class="sellaigo-courier-counts">
							<?php if ( null !== $snap['parcels'] ) : ?>
								<span class="sellaigo-pill total" title="<?php esc_attr_e( 'Parcels this number has been sent, across all couriers', 'sellaigo-for-woocommerce' ); ?>"><?php echo esc_html( number_format_i18n( $snap['parcels'] ) ); ?></span>
							<?php endif; ?>
							<?php if ( null !== $snap['success'] ) : ?>
								<span class="sellaigo-pill ok" title="<?php esc_attr_e( 'Delivered', 'sellaigo-for-woocommerce' ); ?>"><?php echo esc_html( number_format_i18n( $snap['success'] ) ); ?></span>
							<?php endif; ?>
							<?php if ( null !== $snap['cancelled'] ) : ?>
								<span class="sellaigo-pill err" title="<?php esc_attr_e( 'Returned / refused', 'sellaigo-for-woocommerce' ); ?>"><?php echo esc_html( number_format_i18n( $snap['cancelled'] ) ); ?></span>
							<?php endif; ?>
						</span>
					<?php endif; ?>

					<?php if ( null === $snap['ratio'] ) : ?>
						<span class="sellaigo-dim" title="<?php esc_attr_e( 'No BDCourier history for this number, or BDCourier is not configured for this store on the platform.', 'sellaigo-for-woocommerce' ); ?>"><?php esc_html_e( 'No data', 'sellaigo-for-woocommerce' ); ?></span>
					<?php else : ?>
						<?php
						echo SellAIGo_Order_Courier::ratio_bar( $snap['ratio'], $snap['parcels'], $snap['success'], $snap['cancelled'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ratio_bar() escapes.
						?>
					<?php endif; ?>

					<div class="sellaigo-courier-actions">
					<?php if ( $rows ) : ?>
						<button type="button" class="button-link sellaigo-courier-toggle sellaigo-icon-btn"
							aria-expanded="false"
							title="<?php esc_attr_e( 'Show the per-courier breakdown', 'sellaigo-for-woocommerce' ); ?>"
							aria-label="<?php esc_attr_e( 'Breakdown', 'sellaigo-for-woocommerce' ); ?>">
							<?php echo SellAIGo_Icons::svg( 'eye' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						</button>
					<?php endif; ?>
					<button type="button" class="button-link sellaigo-check-courier sellaigo-icon-btn"
						title="<?php echo esc_attr( $why ); ?>"
						aria-label="<?php esc_attr_e( 'Recheck courier history', 'sellaigo-for-woocommerce' ); ?>"
						<?php disabled( ! $active ); ?>>
						<?php echo SellAIGo_Icons::svg( 'arrow-clockwise' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</button>
					<?php if ( ! $active ) : ?>
						<span class="sellaigo-courier-why"><?php esc_html_e( 'connection paused', 'sellaigo-for-woocommerce' ); ?></span>
					<?php endif; ?>
					</div>
				</div>
				<?php if ( $rows ) : ?>
					<div class="sellaigo-courier-detail" hidden>
						<table class="sellaigo-courier-tbl">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Courier', 'sellaigo-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Total', 'sellaigo-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Delivered', 'sellaigo-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Returned', 'sellaigo-for-woocommerce' ); ?></th>
									<th><?php esc_html_e( 'Rate', 'sellaigo-for-woocommerce' ); ?></th>
								</tr>
							</thead>
							<tbody>
							<?php foreach ( $rows as $c ) : ?>
								<tr>
									<td><?php echo esc_html( '' !== $c['name'] ? $c['name'] : $c['slug'] ); ?></td>
									<td class="sellaigo-mono"><?php echo esc_html( $c['total'] ); ?></td>
									<td class="sellaigo-mono"><?php echo esc_html( $c['success'] ); ?></td>
									<td class="sellaigo-mono"><?php echo esc_html( $c['cancelled'] ); ?></td>
									<td class="sellaigo-mono">
										<?php if ( null === $c['ratio'] ) : ?>
											<span class="sellaigo-dim">—</span>
										<?php else : ?>
											<span class="sellaigo-ratio <?php echo esc_attr( $this->ratio_tone( $c['ratio'] ) ); ?>"><?php echo esc_html( round( $c['ratio'] ) . '%' ); ?></span>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
							</tbody>
							<?php if ( null !== $snap['success'] && null !== $snap['cancelled'] ) : ?>
							<tfoot>
								<tr>
									<td><?php esc_html_e( 'All couriers', 'sellaigo-for-woocommerce' ); ?></td>
									<td class="sellaigo-mono"><?php echo esc_html( null === $snap['parcels'] ? '—' : $snap['parcels'] ); ?></td>
									<td class="sellaigo-mono"><?php echo esc_html( $snap['success'] ); ?></td>
									<td class="sellaigo-mono"><?php echo esc_html( $snap['cancelled'] ); ?></td>
									<td class="sellaigo-mono"><?php echo esc_html( null === $snap['ratio'] ? '—' : round( $snap['ratio'] ) . '%' ); ?></td>
								</tr>
							</tfoot>
							<?php endif; ?>
						</table>
					</div>
				<?php endif; ?>
				<?php if ( $checked ) : ?>
					<div class="sellaigo-dim sellaigo-courier-when">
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

	/** HPOS-safe order edit URL. */
	private function order_edit_url( $order_id ) {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'get_order_admin_edit_url' ) ) {
			return \Automattic\WooCommerce\Utilities\OrderUtil::get_order_admin_edit_url( $order_id );
		}
		return admin_url( 'post.php?post=' . (int) $order_id . '&action=edit' );
	}

	/** Render the <tbody> rows for a set of carts (shared by page + AJAX). */
	private function render_rows( $rows, $currency, $active ) {
		if ( empty( $rows ) ) {
			return '<tr><td colspan="9"><div class="sellaigo-empty">' . esc_html__( 'No carts match this filter.', 'sellaigo-for-woocommerce' ) . '</div></td></tr>';
		}
		ob_start();
		foreach ( $rows as $row ) {
			$lines = json_decode( (string) $row->cart_json, true );
			$lines = is_array( $lines ) ? $lines : array();
			$count = 0;
			foreach ( $lines as $l ) {
				$count += isset( $l['qty'] ) ? (int) $l['qty'] : 1;
			}
			$first = ! empty( $lines[0]['title'] ) ? (string) $lines[0]['title'] : '';
			$addr  = json_decode( (string) $row->address_json, true );
			$addr  = is_array( $addr ) ? $addr : array();
			$addr_bits = array_filter( array(
				isset( $addr['address1'] ) ? $addr['address1'] : '',
				isset( $addr['city'] ) ? $addr['city'] : '',
				isset( $addr['province'] ) ? $addr['province'] : '',
			) );
			list( $status_key, $status_label, $status_tone ) = $this->row_status( $row );
			$is_active   = ( 'active' === $row->status );
			$reachable   = ( ! empty( $row->email ) || ! empty( $row->phone ) );
			
			$updated_ts = $row->updated_at ? strtotime( $row->updated_at . ' UTC' ) : 0;
			if ( ! $updated_ts ) {
				$updated_display = '<span class="sellaigo-td-val">—</span>';
			} else {
				$now = time();
				$diff = $now - $updated_ts;
				$t_time = date_i18n( __( 'Y/m/d g:i:s A', 'sellaigo-for-woocommerce' ), $updated_ts );
				
				if ( $diff < DAY_IN_SECONDS ) {
					/* translators: %s: a human-readable interval, e.g. "3 hours". */
					$h_time = sprintf( __( '%s ago', 'sellaigo-for-woocommerce' ), human_time_diff( $updated_ts, $now ) );
				} elseif ( gmdate( 'Y-m-d', $updated_ts ) === gmdate( 'Y-m-d', strtotime( '-1 day', $now ) ) ) {
					$h_time = __( 'yesterday', 'sellaigo-for-woocommerce' );
				} else {
					$h_time = date_i18n( __( 'jS F Y', 'sellaigo-for-woocommerce' ), $updated_ts );
				}
				$updated_display = '<abbr title="' . esc_attr( $t_time ) . '">' . esc_html( ucfirst( $h_time ) ) . '</abbr>';
			}
?>
			<tr data-key="<?php echo esc_attr( $row->session_key ); ?>" data-status="<?php echo esc_attr( $row->status ); ?>">
				<td class="sellaigo-cb-cell"><input type="checkbox" class="sellaigo-cb" value="<?php echo esc_attr( $row->session_key ); ?>" aria-label="<?php esc_attr_e( 'Select cart', 'sellaigo-for-woocommerce' ); ?>" /></td>
				<td class="sellaigo-cust-cell" data-label="<?php esc_attr_e( 'Customer', 'sellaigo-for-woocommerce' ); ?>">
					<div class="sellaigo-td-val">
						<div class="sellaigo-cust"><?php echo esc_html( $row->customer_name ? $row->customer_name : __( 'Anonymous', 'sellaigo-for-woocommerce' ) ); ?></div>
						<div class="sellaigo-contact">
							<?php if ( $row->phone ) : ?><span><?php echo SellAIGo_Icons::svg( 'phone', array( 'size' => 13 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php echo esc_html( $row->phone ); ?></span><br /><?php endif; ?>
							<?php if ( $row->email ) : ?><span><?php echo SellAIGo_Icons::svg( 'envelope-simple', array( 'size' => 13 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php echo esc_html( $row->email ); ?></span><?php endif; ?>
						</div>
						<?php echo $this->courier_cell( $row, $active ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					</div>
				</td>
				<td class="sellaigo-dim sellaigo-updated-cell" data-label="<?php esc_attr_e( 'Last seen', 'sellaigo-for-woocommerce' ); ?>"><span class="sellaigo-td-val"><?php echo $updated_display; // phpcs:ignore WordPress.Security.EscapeOutput ?></span></td>
				<td class="sellaigo-addr" data-label="<?php esc_attr_e( 'Address', 'sellaigo-for-woocommerce' ); ?>">
					<span class="sellaigo-td-val"><?php echo $addr_bits ? esc_html( implode( ', ', $addr_bits ) ) : '<span class="sellaigo-dim">—</span>'; ?></span>
				</td>
				<td class="sellaigo-cart-cell" data-label="<?php esc_attr_e( 'Cart', 'sellaigo-for-woocommerce' ); ?>">
					<div class="sellaigo-td-val">
						<div class="sellaigo-mono"><?php /* translators: %d: number of items in the cart. */ echo esc_html( sprintf( _n( '%d item', '%d items', $count, 'sellaigo-for-woocommerce' ), $count ) ); ?></div>
						<?php if ( $first ) : ?><div class="sellaigo-contact"><?php echo esc_html( wp_html_excerpt( $first, 42, '…' ) ); ?></div><?php endif; ?>
					</div>
				</td>
				<td class="sellaigo-mono sellaigo-value-cell" data-label="<?php esc_attr_e( 'Value', 'sellaigo-for-woocommerce' ); ?>"><span class="sellaigo-td-val"><?php echo esc_html( $this->money( $row->subtotal, $row->currency ? $row->currency : $currency ) ); ?></span></td>
				<td class="sellaigo-step-cell" data-label="<?php esc_attr_e( 'Step', 'sellaigo-for-woocommerce' ); ?>"><span class="sellaigo-td-val"><?php echo esc_html( $row->furthest_step ? ucfirst( (string) $row->furthest_step ) : '—' ); ?></span></td>
				<td class="sellaigo-status-cell" data-label="<?php esc_attr_e( 'Status', 'sellaigo-for-woocommerce' ); ?>">
					<span class="sellaigo-td-val">
						<span class="sellaigo-badge <?php echo esc_attr( $status_tone ); ?>"><?php echo esc_html( $status_label ); ?></span>
						<?php if ( 'converted' === $row->status && $row->wc_order_id ) : ?>
							<a class="sellaigo-dim" href="<?php echo esc_url( $this->order_edit_url( $row->wc_order_id ) ); ?>">#<?php echo (int) $row->wc_order_id; ?> →</a>
						<?php endif; ?>
					</span>
				</td>
				<td class="sellaigo-actions-cell" data-label="<?php esc_attr_e( 'Actions', 'sellaigo-for-woocommerce' ); ?>">
					<div class="sellaigo-menu-wrap">
						<button type="button" class="button button-small sellaigo-menu-btn" aria-haspopup="true" aria-expanded="false"><?php esc_html_e( 'Actions', 'sellaigo-for-woocommerce' ); ?> <span class="sellaigo-caret">▾</span></button>
						<div class="sellaigo-menu" hidden>
							<button type="button" class="sellaigo-act" data-op="details"><?php echo SellAIGo_Icons::svg( 'eye' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Details', 'sellaigo-for-woocommerce' ); ?></button>
							<?php if ( $is_active ) : ?>
								<button type="button" class="sellaigo-act sellaigo-primary" data-op="convert"><?php echo SellAIGo_Icons::svg( 'shopping-cart' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Convert to order', 'sellaigo-for-woocommerce' ); ?></button>
								<button type="button" class="sellaigo-act" data-op="resync" <?php disabled( ! $active ); ?>><?php echo SellAIGo_Icons::svg( 'arrow-clockwise' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Resync', 'sellaigo-for-woocommerce' ); ?></button>
								<button type="button" class="sellaigo-act" data-op="cancel"><?php echo SellAIGo_Icons::svg( 'prohibit' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Cancel', 'sellaigo-for-woocommerce' ); ?></button>
								<button type="button" class="sellaigo-act" data-op="fake"><?php echo SellAIGo_Icons::svg( 'warning-circle' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Mark fake', 'sellaigo-for-woocommerce' ); ?></button>
							<?php elseif ( 'cancelled' === $row->status || 'fake' === $row->status ) : ?>
								<button type="button" class="sellaigo-act" data-op="reopen"><?php echo SellAIGo_Icons::svg( 'arrow-counter-clockwise' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Reopen', 'sellaigo-for-woocommerce' ); ?></button>
							<?php endif; ?>
							<button type="button" class="sellaigo-act sellaigo-danger" data-op="delete"><?php echo SellAIGo_Icons::svg( 'trash' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Delete', 'sellaigo-for-woocommerce' ); ?></button>
						</div>
					</div>
				</td>
			</tr>
			<?php
		}
		return ob_get_clean();
	}

	// ── AJAX ────────────────────────────────────────────────────────────────

	private function require_access( $need_connection = false ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'sellaigo-for-woocommerce' ) ), 403 );
		}
		if ( $need_connection && ! $this->settings->is_active() ) {
			wp_send_json_error( array( 'message' => __( 'Connection is paused. Activate it first.', 'sellaigo-for-woocommerce' ) ) );
		}
	}

	private function read_filters() {
		return array(
			'status'  => isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : 'active', // phpcs:ignore WordPress.Security.NonceVerification
			'search'  => isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification
			'product' => isset( $_POST['product'] ) ? absint( wp_unslash( $_POST['product'] ) ) : 0, // phpcs:ignore WordPress.Security.NonceVerification
			'from'    => isset( $_POST['from'] ) ? preg_replace( '/[^0-9\-]/', '', sanitize_text_field( wp_unslash( $_POST['from'] ) ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification
			'to'      => isset( $_POST['to'] ) ? preg_replace( '/[^0-9\-]/', '', sanitize_text_field( wp_unslash( $_POST['to'] ) ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification
		);
	}

	/** Filtered table rows (AJAX search / filter). */
	public function ajax_query() {
		check_ajax_referer( self::NONCE, 'nonce' );
		$this->require_access();
		$f        = $this->read_filters();
		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'BDT';
		$rows     = $this->rows( $f );
		wp_send_json_success( array(
			'html'  => $this->render_rows( $rows, $currency, $this->settings->is_active() && $this->settings->get( 'enable_abandoned' ) ),
			'count' => count( $rows ),
		) );
	}

	/**
	 * Per-row courier delivery history (platform `GET /connect/courier`).
	 *
	 * Saves the answer onto the cart row before responding, then renders the
	 * cell from what was actually stored — so the screen shows exactly what a
	 * reload will show, and can't advertise a result that isn't really there.
	 *
	 * If the write doesn't stick (most likely: the schema upgrade that adds the
	 * courier columns hasn't run yet) this reports a failure rather than quietly
	 * handing back a "Check ratio" button. Silently reverting would invite the
	 * operator to click again, and every click is another billed BDCourier
	 * lookup — the exact waste this whole feature exists to stop.
	 */
	public function ajax_courier() {
		check_ajax_referer( self::NONCE, 'nonce' );
		$this->require_access( true );
		SellAIGo_Abandoned_Admin::flush_stats_cache();
		$key = isset( $_POST['session_key'] ) ? sanitize_text_field( wp_unslash( $_POST['session_key'] ) ) : '';
		$row = $this->abandoned->get_row( $key );
		if ( ! $row ) {
			wp_send_json_error( array( 'message' => __( 'Cart not found.', 'sellaigo-for-woocommerce' ) ) );
		}
		// Always look the number up off the stored row, never off the request:
		// the phone in the DOM can be a stale render, and this call costs the
		// merchant a paid BDCourier lookup.
		$phone = (string) $row->phone;
		if ( '' === $phone ) {
			wp_send_json_error( array( 'message' => __( 'No phone on this cart.', 'sellaigo-for-woocommerce' ) ) );
		}

		// Shared with the order-side checks: same number, same paid answer, and
		// the phone stays out of the request URL (and therefore out of every
		// access log between here and the platform).
		// Forced: this handler only runs because an operator clicked Check on a
		// row, so the stored answer is exactly what they are replacing.
		$res = class_exists( 'SellAIGo_Order_Courier' )
			? SellAIGo_Order_Courier::cached_lookup( SellAIGo_Plugin::instance()->api(), $phone, true )
			: SellAIGo_Plugin::instance()->api()->get( '/connect/courier?phone=' . rawurlencode( $phone ) );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		$res = is_array( $res ) ? $res : array();

		// Persist even a "no history" answer, so a number BDCourier has never
		// seen isn't re-queried on every visit to the worklist.
		$this->abandoned->save_courier( $key, $phone, $res );

		// Read back rather than trusting the write: this is the same path a page
		// reload takes, so if the round-trip is broken we find out here.
		$fresh = $this->abandoned->get_row( $key );
		if ( ! $fresh || null === $this->abandoned->courier_snapshot( $fresh ) ) {
			$this->logger->error( 'Courier lookup for cart ' . $key . ' did not persist — run the plugin upgrade so the courier_* columns exist.' );
			$ratio = isset( $res['successRatio'] ) && is_numeric( $res['successRatio'] ) ? round( (float) $res['successRatio'] ) . '%' : __( 'no data', 'sellaigo-for-woocommerce' );
			wp_send_json_error( array(
				/* translators: %s: the delivery-success ratio just looked up, e.g. "76%" */
				'message' => sprintf( __( 'Looked up %s, but it could not be saved — it would be lost on reload. Deactivate and reactivate SellAIGo for WooCommerce to finish the database upgrade, then try again.', 'sellaigo-for-woocommerce' ), $ratio ),
			) );
		}

		wp_send_json_success( array(
			'html'         => $this->courier_cell( $fresh, $this->settings->is_active() && $this->settings->get( 'enable_abandoned' ) ),
			'successRatio' => isset( $res['successRatio'] ) ? $res['successRatio'] : null,
			'totalParcel'  => isset( $res['totalParcel'] ) ? $res['totalParcel'] : null,
		) );
	}

	/** Row action: convert | cancel | fake | reopen | delete. */
	public function ajax_action() {
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		check_ajax_referer( self::NONCE, 'nonce' );
		$this->require_access( 'resync' === $op );
		SellAIGo_Abandoned_Admin::flush_stats_cache();
		$key = isset( $_POST['session_key'] ) ? sanitize_text_field( wp_unslash( $_POST['session_key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( '' === $key ) {
			wp_send_json_error( array( 'message' => __( 'Missing cart reference.', 'sellaigo-for-woocommerce' ) ) );
		}

		switch ( $op ) {
			case 'convert':
				$res = $this->abandoned->convert_to_wc_order( $key );
				if ( is_wp_error( $res ) ) {
					wp_send_json_error( array( 'message' => $res->get_error_message() ) );
				}
				wp_send_json_success( array(
					/* translators: %d: the WooCommerce order number just created. */
					'message'  => sprintf( __( 'Order #%d created', 'sellaigo-for-woocommerce' ), $res ),
					'orderId'  => (int) $res,
					'orderUrl' => $this->order_edit_url( $res ),
					'reload'   => true,
				) );
				break;
			case 'cancel':
				$this->abandoned->set_status( $key, 'cancelled' );
				wp_send_json_success( array( 'message' => __( 'Cancelled', 'sellaigo-for-woocommerce' ), 'reload' => true ) );
				break;
			case 'fake':
				$this->abandoned->set_status( $key, 'fake' );
				wp_send_json_success( array( 'message' => __( 'Marked fake', 'sellaigo-for-woocommerce' ), 'reload' => true ) );
				break;
			case 'reopen':
				$this->abandoned->set_status( $key, 'active' );
				wp_send_json_success( array( 'message' => __( 'Reopened', 'sellaigo-for-woocommerce' ), 'reload' => true ) );
				break;
			case 'delete':
				$this->abandoned->delete_cart( $key );
				wp_send_json_success( array( 'message' => __( 'Deleted', 'sellaigo-for-woocommerce' ), 'removeRow' => true ) );
				break;
			default:
				wp_send_json_error( array( 'message' => __( 'Unknown action.', 'sellaigo-for-woocommerce' ) ) );
		}
	}

	/**
	 * Apply one action to many selected carts: resync | convert | cancel | fake
	 * | delete. Iterates so one bad row never aborts the batch; returns done /
	 * failed counts (+ created order ids for convert).
	 */
	public function ajax_bulk() {
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		check_ajax_referer( self::NONCE, 'nonce' );
		$this->require_access( 'resync' === $op );
		SellAIGo_Abandoned_Admin::flush_stats_cache();
		if ( 'resync' === $op && ! $this->settings->get( 'enable_abandoned' ) ) {
			wp_send_json_error( array( 'message' => __( 'Abandoned-cart sync is turned off in settings.', 'sellaigo-for-woocommerce' ) ) );
		}
		$allowed = array( 'resync', 'convert', 'cancel', 'fake', 'delete' );
		if ( ! in_array( $op, $allowed, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown bulk action.', 'sellaigo-for-woocommerce' ) ) );
		}
		$keys = isset( $_POST['keys'] ) && is_array( $_POST['keys'] ) // phpcs:ignore WordPress.Security.NonceVerification
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['keys'] ) )
			: array();
		$keys = array_values( array_filter( array_unique( $keys ) ) );
		if ( empty( $keys ) ) {
			wp_send_json_error( array( 'message' => __( 'No carts selected.', 'sellaigo-for-woocommerce' ) ) );
		}
		// Bound the batch so a runaway selection can't tie up the request.
		$keys = array_slice( $keys, 0, self::PER_PAGE );

		$done   = 0;
		$fail   = 0;
		$orders = array();
		foreach ( $keys as $key ) {
			switch ( $op ) {
				case 'resync':
					$this->abandoned->resync( $key ) ? $done++ : $fail++;
					break;
				case 'convert':
					$r = $this->abandoned->convert_to_wc_order( $key );
					if ( is_wp_error( $r ) ) {
						$fail++;
					} else {
						$done++;
						$orders[] = (int) $r;
					}
					break;
				case 'cancel':
					$this->abandoned->set_status( $key, 'cancelled' ) ? $done++ : $fail++;
					break;
				case 'fake':
					$this->abandoned->set_status( $key, 'fake' ) ? $done++ : $fail++;
					break;
				case 'delete':
					$this->abandoned->delete_cart( $key ) ? $done++ : $fail++;
					break;
			}
		}

		$msg = sprintf(
			/* translators: 1: succeeded count, 2: failed count */
			__( '%1$d done, %2$d skipped.', 'sellaigo-for-woocommerce' ),
			$done,
			$fail
		);
		wp_send_json_success( array( 'op' => $op, 'done' => $done, 'fail' => $fail, 'orders' => $orders, 'message' => $msg ) );
	}

	/** Full cart detail (modal body). */
	public function ajax_details() {
		check_ajax_referer( self::NONCE, 'nonce' );
		$this->require_access();
		$key = isset( $_POST['session_key'] ) ? sanitize_text_field( wp_unslash( $_POST['session_key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$row = $this->abandoned->get_row( $key );
		if ( ! $row ) {
			wp_send_json_error( array( 'message' => __( 'Cart not found.', 'sellaigo-for-woocommerce' ) ) );
		}
		$currency = $row->currency ? $row->currency : ( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'BDT' );
		$lines    = json_decode( (string) $row->cart_json, true );
		$lines    = is_array( $lines ) ? $lines : array();
		$addr     = json_decode( (string) $row->address_json, true );
		$addr     = is_array( $addr ) ? $addr : array();
		$reachable = ( ! empty( $row->email ) || ! empty( $row->phone ) );
		list( , $status_label, $status_tone ) = $this->row_status( $row );

		// Best-effort match to a real WooCommerce customer (by email).
		$wc_user = ( $row->email && function_exists( 'get_user_by' ) ) ? get_user_by( 'email', $row->email ) : false;
		$order_count = 0;
		if ( $wc_user && function_exists( 'wc_get_customer_order_count' ) ) {
			$order_count = (int) wc_get_customer_order_count( $wc_user->ID );
		}

		$item_count = 0;
		foreach ( $lines as $l ) {
			$item_count += isset( $l['qty'] ) ? (int) $l['qty'] : 1;
		}
		$cap  = $row->created_at ? human_time_diff( strtotime( $row->created_at . ' UTC' ) ) . ' ' . __( 'ago', 'sellaigo-for-woocommerce' ) : '—';
		$seen = $row->updated_at ? human_time_diff( strtotime( $row->updated_at . ' UTC' ) ) . ' ' . __( 'ago', 'sellaigo-for-woocommerce' ) : '—';

		$addr_bits = array_filter( array(
			isset( $addr['address1'] ) ? $addr['address1'] : '',
			isset( $addr['address2'] ) ? $addr['address2'] : '',
			isset( $addr['city'] ) ? $addr['city'] : '',
			isset( $addr['province'] ) ? $addr['province'] : '',
			isset( $addr['zip'] ) ? $addr['zip'] : '',
			isset( $addr['country'] ) ? $addr['country'] : '',
		) );

		ob_start();
		?>
		<div class="sellaigo-dl">
			<div class="sellaigo-dl-head">
				<div>
					<h3><?php echo esc_html( $row->customer_name ? $row->customer_name : __( 'Anonymous shopper', 'sellaigo-for-woocommerce' ) ); ?></h3>
					<div class="sellaigo-dl-sub"><?php /* translators: %d: number of items in the cart. */ echo esc_html( sprintf( _n( '%d item', '%d items', $item_count, 'sellaigo-for-woocommerce' ), $item_count ) . ' · ' . $this->money( $row->subtotal, $currency ) ); ?></div>
				</div>
				<span class="sellaigo-badge <?php echo esc_attr( $status_tone ); ?>"><?php echo esc_html( $status_label ); ?></span>
			</div>

			<div class="sellaigo-dl-grid">
				<div class="sellaigo-dl-sec">
					<div class="sellaigo-dl-label"><?php esc_html_e( 'Contact', 'sellaigo-for-woocommerce' ); ?></div>
					<?php if ( $row->phone ) : ?><div><?php echo SellAIGo_Icons::svg( 'phone', array( 'size' => 14 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <a href="tel:<?php echo esc_attr( $row->phone ); ?>"><?php echo esc_html( $row->phone ); ?></a></div><?php endif; ?>
					<?php if ( $row->email ) : ?><div><?php echo SellAIGo_Icons::svg( 'envelope-simple', array( 'size' => 14 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <a href="mailto:<?php echo esc_attr( $row->email ); ?>"><?php echo esc_html( $row->email ); ?></a></div><?php endif; ?>
					<?php if ( ! $reachable ) : ?><div class="sellaigo-dim"><?php esc_html_e( 'No contact captured', 'sellaigo-for-woocommerce' ); ?></div><?php endif; ?>
					<?php if ( $wc_user ) : ?>
						<div class="sellaigo-dl-cust">
							<?php echo SellAIGo_Icons::svg( 'user', array( 'size' => 14 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<a href="<?php echo esc_url( get_edit_user_link( $wc_user->ID ) ); ?>"><?php echo esc_html( $wc_user->display_name ); ?></a>
							<?php /* translators: %d: number of orders. */ if ( $order_count ) : ?><span class="sellaigo-dim">· <?php echo esc_html( sprintf( _n( '%d order', '%d orders', $order_count, 'sellaigo-for-woocommerce' ), $order_count ) ); ?></span><?php endif; ?>
						</div>
					<?php endif; ?>
				</div>
				<div class="sellaigo-dl-sec">
					<div class="sellaigo-dl-label"><?php esc_html_e( 'Address', 'sellaigo-for-woocommerce' ); ?></div>
					<?php echo $addr_bits ? esc_html( implode( ', ', $addr_bits ) ) : '<span class="sellaigo-dim">—</span>'; ?>
				</div>
			</div>

			<div class="sellaigo-dl-label"><?php esc_html_e( 'Cart', 'sellaigo-for-woocommerce' ); ?></div>
			<table class="sellaigo-tbl sellaigo-dl-cart">
				<tbody>
				<?php
				foreach ( $lines as $l ) :
					$qty   = isset( $l['qty'] ) ? (int) $l['qty'] : 1;
					$price = isset( $l['price'] ) ? (float) $l['price'] : 0;
					$thumb = '';
					if ( ! empty( $l['product_id'] ) && function_exists( 'wc_get_product' ) ) {
						$p = wc_get_product( (int) $l['product_id'] );
						if ( $p ) {
							$thumb = $p->get_image( array( 40, 40 ), array( 'class' => 'sellaigo-thumb' ) );
						}
					}
					?>
					<tr>
						<td class="sellaigo-dl-thumb"><?php echo $thumb ? $thumb : '<span class="sellaigo-thumb sellaigo-thumb--ph"></span>'; // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
						<td>
							<div><?php echo esc_html( ! empty( $l['title'] ) ? $l['title'] : '—' ); ?></div>
							<?php if ( ! empty( $l['sku'] ) ) : ?><div class="sellaigo-dim" style="font-size:11px;">SKU: <?php echo esc_html( $l['sku'] ); ?></div><?php endif; ?>
						</td>
						<td class="sellaigo-mono" style="white-space:nowrap;"><?php echo esc_html( $qty . ' × ' . $this->money( $price, $currency ) ); ?></td>
						<td class="sellaigo-mono" style="text-align:right;white-space:nowrap;"><?php echo esc_html( $this->money( $price * $qty, $currency ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
				<tfoot>
					<tr>
						<td colspan="3" style="text-align:right;font-weight:600;"><?php esc_html_e( 'Subtotal', 'sellaigo-for-woocommerce' ); ?></td>
						<td class="sellaigo-mono" style="text-align:right;font-weight:600;"><?php echo esc_html( $this->money( $row->subtotal, $currency ) ); ?></td>
					</tr>
				</tfoot>
			</table>

			<div class="sellaigo-dl-grid sellaigo-dl-meta">
				<div><span class="sellaigo-dl-label"><?php esc_html_e( 'Furthest step', 'sellaigo-for-woocommerce' ); ?></span><?php echo esc_html( $row->furthest_step ? ucfirst( (string) $row->furthest_step ) : '—' ); ?></div>
				<div><span class="sellaigo-dl-label"><?php esc_html_e( 'Captured', 'sellaigo-for-woocommerce' ); ?></span><?php echo esc_html( $cap ); ?></div>
				<div><span class="sellaigo-dl-label"><?php esc_html_e( 'Last activity', 'sellaigo-for-woocommerce' ); ?></span><?php echo esc_html( $seen ); ?></div>
				<?php if ( 'converted' === $row->status && $row->wc_order_id ) : ?>
					<div><span class="sellaigo-dl-label"><?php esc_html_e( 'Order', 'sellaigo-for-woocommerce' ); ?></span><a href="<?php echo esc_url( $this->order_edit_url( $row->wc_order_id ) ); ?>">#<?php echo (int) $row->wc_order_id; ?></a></div>
				<?php endif; ?>
			</div>
			<div class="sellaigo-dl-foot sellaigo-dim"><?php echo esc_html( __( 'Cart ref', 'sellaigo-for-woocommerce' ) . ': ' . $row->session_key ); ?></div>
		</div>
		<?php
		wp_send_json_success( array( 'html' => ob_get_clean() ) );
	}

	public function ajax_resync() {
		check_ajax_referer( self::NONCE, 'nonce' );
		$this->require_access( true );
		SellAIGo_Abandoned_Admin::flush_stats_cache();
		if ( ! $this->settings->get( 'enable_abandoned' ) ) {
			wp_send_json_error( array( 'message' => __( 'Abandoned-cart sync is turned off in settings.', 'sellaigo-for-woocommerce' ) ) );
		}
		$scope = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : 'one';
		if ( 'all' === $scope ) {
			$sent = $this->abandoned->resync_pending( self::PER_PAGE );
			wp_send_json_success( array(
				'sent'    => $sent,
				/* translators: %d: number of carts */
				'message' => sprintf( _n( 'Resynced %d cart.', 'Resynced %d carts.', $sent, 'sellaigo-for-woocommerce' ), $sent ),
			) );
		}
		$key = isset( $_POST['session_key'] ) ? sanitize_text_field( wp_unslash( $_POST['session_key'] ) ) : '';
		if ( '' === $key ) {
			wp_send_json_error( array( 'message' => __( 'Missing cart reference.', 'sellaigo-for-woocommerce' ) ) );
		}
		$ok = $this->abandoned->resync( $key );
		if ( $ok ) {
			wp_send_json_success( array( 'message' => __( 'Resynced', 'sellaigo-for-woocommerce' ) ) );
		}
		wp_send_json_error( array( 'message' => __( 'Could not resync — no contact captured, or the API rejected it. Check the logs.', 'sellaigo-for-woocommerce' ) ) );
	}

	// ── Page ────────────────────────────────────────────────────────────────

	public function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$f = array(
			'status'  => isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'active', // phpcs:ignore WordPress.Security.NonceVerification
			'search'  => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification
			'product' => isset( $_GET['product'] ) ? absint( wp_unslash( $_GET['product'] ) ) : 0, // phpcs:ignore WordPress.Security.NonceVerification
			'from'    => isset( $_GET['from'] ) ? preg_replace( '/[^0-9\-]/', '', sanitize_text_field( wp_unslash( $_GET['from'] ) ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification
			'to'      => isset( $_GET['to'] ) ? preg_replace( '/[^0-9\-]/', '', sanitize_text_field( wp_unslash( $_GET['to'] ) ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification
		);
		$allowed = array( 'all', 'active', 'pending', 'recovered', 'cancelled', 'fake' );
		if ( ! in_array( $f['status'], $allowed, true ) ) {
			$f['status'] = 'active';
		}

		if ( ! $this->table_ready() ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Abandoned carts', 'sellaigo-for-woocommerce' ) . '</h1>';
			echo '<p>' . esc_html__( 'No capture table yet. Enable "Abandoned carts" in SellAIGo settings, then re-save to create it.', 'sellaigo-for-woocommerce' ) . '</p></div>';
			return;
		}

		$k        = $this->stats();
		$rows     = $this->rows( $f );
		$products = $this->product_options();
		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'BDT';
		$active   = $this->settings->is_active() && $this->settings->get( 'enable_abandoned' );
		$max_step = 0;
		foreach ( $k['funnel'] as $ff ) {
			$max_step = max( $max_step, (int) $ff['n'] );
		}

		$labels = array(
			'active'    => __( 'Active', 'sellaigo-for-woocommerce' ),
			'pending'   => __( 'Pending', 'sellaigo-for-woocommerce' ),
			'recovered' => __( 'Recovered', 'sellaigo-for-woocommerce' ),
			'cancelled' => __( 'Cancelled', 'sellaigo-for-woocommerce' ),
			'fake'      => __( 'Fake', 'sellaigo-for-woocommerce' ),
			'all'       => __( 'All', 'sellaigo-for-woocommerce' ),
		);
		$icons = array(
			'active'    => 'basket',
			'pending'   => 'hourglass',
			'recovered' => 'seal-check',
			'cancelled' => 'prohibit',
			'fake'      => 'warning-circle',
			'all'       => 'list-checks',
		);

		SellAIGo_Admin_Shell::open( array(
			'slug'     => self::PAGE_SLUG,
			'legacy'   => 'sellaigo-ab',
			'title'    => __( 'Abandoned carts', 'sellaigo-for-woocommerce' ),
			'settings' => $this->settings,
			'nav'      => function () use ( $labels, $icons, $f ) {
				$items = array();
				foreach ( $labels as $key => $label ) {
					$items[] = array(
						'url'    => add_query_arg( array( 'page' => self::PAGE_SLUG, 'status' => $key ), admin_url( 'admin.php' ) ),
						'icon'   => $icons[ $key ],
						'label'  => $label,
						'active' => $f['status'] === $key,
					);
				}
				SellAIGo_Admin_Shell::link_nav( $items, __( 'Filter carts by status', 'sellaigo-for-woocommerce' ) );
			},
		) );
		?>
			<div class="sellaigo-rowline">
				<h2 class="sellaigo-tabtitle"><?php esc_html_e( 'Abandoned carts', 'sellaigo-for-woocommerce' ); ?></h2>
				<button type="button" id="sellaigo-resync-all" class="sellaigo-btn sellaigo-btn--primary" <?php disabled( ! $active || $k['pending'] < 1 ); ?>>
					<?php echo SellAIGo_Icons::svg( 'arrow-clockwise' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php
					/* translators: %d: number of carts awaiting push */
					echo esc_html( sprintf( __( 'Resync all pending (%d)', 'sellaigo-for-woocommerce' ), $k['pending'] ) );
					?>
				</button>
				<span id="sellaigo-resync-msg" class="sellaigo-msg" role="status" aria-live="polite"></span>
			</div>

			<p class="description"><?php esc_html_e( 'Incomplete orders captured on this store and mirrored to SellAIGo. Convert to a WooCommerce order, check courier ratio, or dispose locally — cancel / fake / delete stay on this site.', 'sellaigo-for-woocommerce' ); ?></p>

			<?php if ( ! $active ) : ?>
				<?php
				SellAIGo_Admin_Shell::note(
					'warning-circle',
					__( 'Abandoned-cart sync is paused or disabled. Resync + courier check need an active connection; the rest of the worklist still works.', 'sellaigo-for-woocommerce' ),
					'warn'
				);
				?>
			<?php endif; ?>

			<?php
			SellAIGo_Admin_Shell::stats( array(
				array( 'icon' => 'shopping-cart-simple', 'label' => __( 'Total', 'sellaigo-for-woocommerce' ),     'value' => number_format_i18n( $k['total'] ),     'sub' => __( 'Carts captured', 'sellaigo-for-woocommerce' ), 'tone' => '' ),
				array( 'icon' => 'basket',               'label' => __( 'Open', 'sellaigo-for-woocommerce' ),      'value' => number_format_i18n( $k['open'] ),      'sub' => __( 'Incomplete orders', 'sellaigo-for-woocommerce' ), 'tone' => $k['open'] > 0 ? 'is-warn' : '' ),
				array(
					'icon'  => 'paper-plane-tilt',
					'label' => __( 'Pushed', 'sellaigo-for-woocommerce' ),
					'value' => number_format_i18n( $k['pushed'] ),
					/* translators: %s: formatted count of carts not yet pushed. */
					'sub'   => sprintf( __( '%s pending', 'sellaigo-for-woocommerce' ), number_format_i18n( $k['pending'] ) ),
					'tone'  => '',
				),
				array(
					'icon'  => 'seal-check',
					'label' => __( 'Recovered', 'sellaigo-for-woocommerce' ),
					'value' => number_format_i18n( $k['recovered'] ),
					/* translators: %s: recovery rate as a percentage. */
					'sub'   => sprintf( __( '%s rate', 'sellaigo-for-woocommerce' ), number_format_i18n( $k['recovery_rate'] * 100, 1 ) . '%' ),
					'tone'  => '',
				),
				array( 'icon' => 'prohibit', 'label' => __( 'Cancelled / Fake', 'sellaigo-for-woocommerce' ), 'value' => number_format_i18n( $k['cancelled'] + $k['fake'] ), 'sub' => __( 'Disposed locally', 'sellaigo-for-woocommerce' ), 'tone' => '' ),
				array(
					'icon'  => 'currency-circle-dollar',
					'label' => __( 'Open value', 'sellaigo-for-woocommerce' ),
					'value' => $this->money( $k['open_value'], $currency ),
					/* translators: %s: average cart value, already money-formatted. */
					'sub'   => sprintf( __( 'avg %s', 'sellaigo-for-woocommerce' ), $this->money( $k['avg_open'], $currency ) ),
					'tone'  => '',
				),
			) );
			?>

			<?php
			if ( ! empty( $k['funnel'] ) ) :
				$steps    = self::funnel_steps();
				$open_tot = 0;
				foreach ( $k['funnel'] as $ff ) {
					$open_tot += (int) $ff['n'];
				}
				$worst = null;
				foreach ( $k['funnel'] as $ff ) {
					if ( null === $worst || (int) $ff['n'] > (int) $worst['n'] ) {
						$worst = $ff;
					}
				}
				?>
				<?php // Where open carts stopped, in checkout order. The worklist below is
				      // the working surface of this screen; this is context, and context
				      // does not get to push the work below the fold. ?>
				<div class="sellaigo-card">
					<span class="sellaigo-card__label"><?php esc_html_e( 'Where open carts stopped', 'sellaigo-for-woocommerce' ); ?></span>
					<div class="sellaigo-funnel">
						<?php
						foreach ( $k['funnel'] as $ff ) :
							$step = (string) $ff['step'];
							$n    = (int) $ff['n'];
							$pct  = $open_tot > 0 ? round( $n / $open_tot * 100 ) : 0;
							$meta = isset( $steps[ $step ] ) ? $steps[ $step ] : array( 'label' => ucfirst( $step ), 'hint' => '' );
							?>
							<div class="sellaigo-funnel__step<?php echo ( $worst && $step === (string) $worst['step'] ) ? ' is-worst' : ''; ?>" title="<?php echo esc_attr( $meta['hint'] ); ?>">
								<span class="sellaigo-funnel__label"><?php echo esc_html( $meta['label'] ); ?></span>
								<span class="sellaigo-funnel__num"><?php echo esc_html( number_format_i18n( $n ) ); ?></span>
								<span class="sellaigo-funnel__bar" aria-hidden="true"><span style="width:<?php echo esc_attr( $pct ); ?>%"></span></span>
								<span class="sellaigo-funnel__pct">
									<?php
									/* translators: %s: percentage of open carts */
									echo esc_html( sprintf( __( '%s%% of open', 'sellaigo-for-woocommerce' ), number_format_i18n( $pct ) ) );
									?>
								</span>
							</div>
						<?php endforeach; ?>
					</div>
				</div>
			<?php endif; ?>

			<div class="sellaigo-card sellaigo-card--rows">
				<div class="sellaigo-toolbar">
					<div class="sellaigo-search">
						<span class="sellaigo-search__icon" aria-hidden="true"><?php echo SellAIGo_Icons::svg( 'magnifying-glass' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
						<label class="screen-reader-text" for="sellaigo-search"><?php esc_html_e( 'Search carts', 'sellaigo-for-woocommerce' ); ?></label>
						<input type="search" id="sellaigo-search" value="<?php echo esc_attr( $f['search'] ); ?>" placeholder="<?php esc_attr_e( 'Name, phone, email, product…', 'sellaigo-for-woocommerce' ); ?>" />
					</div>

					<label class="screen-reader-text" for="sellaigo-product"><?php esc_html_e( 'Product', 'sellaigo-for-woocommerce' ); ?></label>
					<select id="sellaigo-product">
						<option value="0"><?php esc_html_e( 'Any product', 'sellaigo-for-woocommerce' ); ?></option>
						<?php foreach ( $products as $pid => $label ) : ?>
							<option value="<?php echo (int) $pid; ?>" <?php selected( $f['product'], $pid ); ?>><?php echo esc_html( wp_html_excerpt( $label, 48, '…' ) ); ?></option>
						<?php endforeach; ?>
					</select>

					<?php
					SellAIGo_Admin_Shell::date_range( array(
						'from_id' => 'sellaigo-from',
						'to_id'   => 'sellaigo-to',
						'from'    => $f['from'],
						'to'      => $f['to'],
						'label'   => __( 'Filter carts by date', 'sellaigo-for-woocommerce' ),
					) );
					?>

					<button type="button" class="sellaigo-btn sellaigo-btn--ghost" id="sellaigo-clear"><?php esc_html_e( 'Clear', 'sellaigo-for-woocommerce' ); ?></button>
					<span class="spinner" id="sellaigo-spin"></span>
					<span class="sellaigo-toolbar__spacer"></span>
					<span id="sellaigo-count" class="sellaigo-dim" aria-live="polite"></span>
					<span id="sellaigo-query-error" class="sellaigo-msg is-err" role="alert" hidden></span>
				</div>

				<div class="sellaigo-toolbar sellaigo-toolbar--bulk">
					<label class="screen-reader-text" for="sellaigo-bulk-op"><?php esc_html_e( 'Bulk action', 'sellaigo-for-woocommerce' ); ?></label>
					<select id="sellaigo-bulk-op">
						<option value=""><?php esc_html_e( 'Bulk actions', 'sellaigo-for-woocommerce' ); ?></option>
						<option value="resync"><?php esc_html_e( 'Resync', 'sellaigo-for-woocommerce' ); ?></option>
						<option value="convert"><?php esc_html_e( 'Convert to order', 'sellaigo-for-woocommerce' ); ?></option>
						<option value="cancel"><?php esc_html_e( 'Cancel', 'sellaigo-for-woocommerce' ); ?></option>
						<option value="fake"><?php esc_html_e( 'Mark fake', 'sellaigo-for-woocommerce' ); ?></option>
						<option value="delete"><?php esc_html_e( 'Delete', 'sellaigo-for-woocommerce' ); ?></option>
					</select>
					<button type="button" class="sellaigo-btn sellaigo-btn--secondary" id="sellaigo-bulk-apply"><?php esc_html_e( 'Apply', 'sellaigo-for-woocommerce' ); ?></button>
					<span id="sellaigo-bulk-count" class="sellaigo-dim"></span>
					<span id="sellaigo-bulk-msg" class="sellaigo-msg" role="status" aria-live="polite"></span>
				</div>

				<div class="sellaigo-tablewrap">
					<table class="sellaigo-table">
						<thead>
							<tr>
								<th class="sellaigo-table__pick"><input type="checkbox" id="sellaigo-cb-all" aria-label="<?php esc_attr_e( 'Select all', 'sellaigo-for-woocommerce' ); ?>" /></th>
								<th><?php esc_html_e( 'Customer', 'sellaigo-for-woocommerce' ); ?></th>
								<th><?php esc_html_e( 'Last seen', 'sellaigo-for-woocommerce' ); ?></th>
								<th><?php esc_html_e( 'Address', 'sellaigo-for-woocommerce' ); ?></th>
								<th><?php esc_html_e( 'Cart', 'sellaigo-for-woocommerce' ); ?></th>
								<th><?php esc_html_e( 'Value', 'sellaigo-for-woocommerce' ); ?></th>
								<th><?php esc_html_e( 'Step', 'sellaigo-for-woocommerce' ); ?></th>
								<th><?php esc_html_e( 'Status', 'sellaigo-for-woocommerce' ); ?></th>
								<th class="sellaigo-table__actions"><?php esc_html_e( 'Actions', 'sellaigo-for-woocommerce' ); ?></th>
							</tr>
						</thead>
						<tbody id="sellaigo-rows">
							<?php echo $this->render_rows( $rows, $currency, $active ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
						</tbody>
					</table>
				</div>
			</div>

			<div id="sellaigo-modal-root"></div>

			<?php SellAIGo_Admin_Shell::close( array( 'slug' => self::PAGE_SLUG ) ); ?>

		<?php
		SellAIGo_Admin_Shell::enqueue_script(
			'admin-abandoned',
			'SellAIGoAbandoned',
			array(
				'nonce' => wp_create_nonce( self::NONCE ),
				'strings' => array(
					'syncing'    => __( 'Resyncing…', 'sellaigo-for-woocommerce' ),
					'failed'     => __( 'Failed', 'sellaigo-for-woocommerce' ),
					'confirmDel' => __( 'Delete this cart from the worklist? (Does not affect the platform.)', 'sellaigo-for-woocommerce' ),
					'confirmFake'=> __( 'Mark this cart as fake?', 'sellaigo-for-woocommerce' ),
					'working'    => __( 'Working…', 'sellaigo-for-woocommerce' ),
					/* translators: %d: number of rows currently listed. */
					'count'      => __( '%d shown', 'sellaigo-for-woocommerce' ),
					'queryFailed' => __( 'Could not refresh the list — the page may have expired. Reload and try again.', 'sellaigo-for-woocommerce' ),
					/* translators: %d: number of rows the operator has ticked. */
					'selected'   => __( '%d selected', 'sellaigo-for-woocommerce' ),
					'pickOp'     => __( 'Choose a bulk action first.', 'sellaigo-for-woocommerce' ),
					'pickRows'   => __( 'Select at least one cart.', 'sellaigo-for-woocommerce' ),
					/* translators: 1: the bulk action's label, 2: number of selected carts. */
					'confirmBulk'=> __( 'Apply "%1$s" to %2$d selected cart(s)?', 'sellaigo-for-woocommerce' ),
					'detailsTitle'=> __( 'Cart details', 'sellaigo-for-woocommerce' ),
					'close'      => __( 'Close', 'sellaigo-for-woocommerce' ),
				),
				'status' => $f['status'],
			)
		);
	}
}
