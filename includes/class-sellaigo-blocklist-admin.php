<?php
/**
 * The "Blocked" screen: who this plugin turned away, and the operator's own
 * block / allow list.
 *
 * The two halves belong on one screen because they answer each other. The log
 * tells you a number was refused four times last night; the list is where you
 * decide that number is a genuine customer and should never be refused again,
 * or that it is an abuser and should never get through. Splitting them would
 * mean copying identifiers between screens by hand.
 *
 * Registered even while the connection is paused: the local list still runs at
 * checkout when the platform is unreachable, so it must stay manageable.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Blocklist_Admin {

	/**
	 * The menu this screen hangs under.
	 *
	 * Taken from the settings screen's own constant rather than repeated as
	 * a literal: the top-level slug is `sellaigo-for-woocommerce`, and a submenu
	 * registered under a parent that does not exist is still reachable by
	 * URL but never appears in the menu — so it looks like it works right up
	 * until someone tries to find it.
	 */
	const PARENT_SLUG = SellAIGo_Settings::PAGE_SLUG;
	const PAGE_SLUG   = 'sellaigo-blocked';
	const CAPABILITY  = 'manage_woocommerce';
	const NONCE       = 'sellaigo_blocked';
	const PER_PAGE    = 50;

	/** @var SellAIGo_Logger */
	private $logger;

	/**
	 * @var SellAIGo_Settings Not for reading settings — this screen has none of
	 * its own. It is what the shared app bar reads to draw the connection pill,
	 * which every SellAIGo screen shows.
	 */
	private $settings;

	public function __construct( SellAIGo_Logger $logger, SellAIGo_Settings $settings ) {
		$this->logger   = $logger;
		$this->settings = $settings;
	}

	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'wp_ajax_sellaigo_block_add', array( $this, 'ajax_add' ) );
		add_action( 'wp_ajax_sellaigo_block_remove', array( $this, 'ajax_remove' ) );
	}

	public function add_menu() {
		add_submenu_page(
			self::PARENT_SLUG,
			__( 'Blocked', 'sellaigo-for-woocommerce' ),
			'<span class="dashicons dashicons-shield-alt" style="font-size:17px;width:17px;height:17px;vertical-align:-3px;"></span> ' . __( 'Blocked', 'sellaigo-for-woocommerce' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	// ── Guards ──────────────────────────────────────────────────────────────

	private function require_capability() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'sellaigo-for-woocommerce' ) ), 403 );
		}
	}

	// ── Actions ─────────────────────────────────────────────────────────────

	public function ajax_add() {
		check_ajax_referer( self::NONCE, 'nonce' );
		$this->require_capability();

		$type  = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '';
		$value = isset( $_POST['value'] ) && is_scalar( $_POST['value'] ) ? sanitize_text_field( wp_unslash( $_POST['value'] ) ) : '';
		$mode  = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'block';
		$note  = isset( $_POST['reason'] ) && is_scalar( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : '';
		$days  = isset( $_POST['days'] ) ? absint( wp_unslash( $_POST['days'] ) ) : 0;

		// A temporary block is the safer default for a judgement call made in a
		// hurry: it expires on its own instead of quietly excluding a customer
		// forever because nobody remembered to review the list.
		$expires = $days > 0 ? gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS ) : null;

		$res = SellAIGo_Blocklist::add( $type, $value, $mode, $note, $expires );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}

		$this->logger->debug( sprintf( 'Blocklist %s added for %s.', $mode, $type ) );
		wp_send_json_success(
			array(
				'message' => ( 'allow' === $mode )
					? __( 'Added to the always-allow list.', 'sellaigo-for-woocommerce' )
					: __( 'Added to the block list.', 'sellaigo-for-woocommerce' ),
				'reload'  => true,
			)
		);
	}

	public function ajax_remove() {
		check_ajax_referer( self::NONCE, 'nonce' );
		$this->require_capability();
		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		if ( ! $id ) {
			wp_send_json_error( array( 'message' => __( 'Missing entry.', 'sellaigo-for-woocommerce' ) ) );
		}
		if ( ! SellAIGo_Blocklist::remove( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Could not remove that entry.', 'sellaigo-for-woocommerce' ) ) );
		}
		wp_send_json_success( array( 'message' => __( 'Removed.', 'sellaigo-for-woocommerce' ), 'reload' => true ) );
	}

	// ── Screen ──────────────────────────────────────────────────────────────

	private function tables_ready() {
		global $wpdb;
		$t = SellAIGo_Blocklist::table_name();
		return $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ); // phpcs:ignore WordPress.DB
	}

	/** Human label for a gate key. */
	private static function gate_label( $gate ) {
		$map = array(
			'manual'    => __( 'Your list', 'sellaigo-for-woocommerce' ),
			'duplicate' => __( 'Duplicate order', 'sellaigo-for-woocommerce' ),
			'fraud'     => __( 'Fraud screen', 'sellaigo-for-woocommerce' ),
			'courier'   => __( 'Courier history', 'sellaigo-for-woocommerce' ),
		);
		return isset( $map[ $gate ] ) ? $map[ $gate ] : $gate;
	}

	public function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'log'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $tab, array( 'log', 'list' ), true ) ) {
			$tab = 'log';
		}

		$ready = $this->tables_ready();
		$page  = max( 1, isset( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 1 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$summary = $ready ? SellAIGo_Blocklist::log_summary( 7 ) : array();
		$log     = ( $ready && 'log' === $tab )
			? SellAIGo_Blocklist::log_entries( array( 'per_page' => self::PER_PAGE, 'offset' => ( $page - 1 ) * self::PER_PAGE, 'search' => $search ) )
			: array( 'rows' => array(), 'total' => 0 );
		$list    = ( $ready && 'list' === $tab )
			? SellAIGo_Blocklist::entries( array( 'per_page' => self::PER_PAGE, 'offset' => ( $page - 1 ) * self::PER_PAGE, 'search' => $search ) )
			: array( 'rows' => array(), 'total' => 0 );

		SellAIGo_Admin_Shell::open( array(
			'slug'     => self::PAGE_SLUG,
			'legacy'   => 'sellaigo-bl',
			'title'    => __( 'Blocked checkouts', 'sellaigo-for-woocommerce' ),
			'settings' => $this->settings,
			'nav'      => function () use ( $tab, $search ) {
				$this->render_nav( $tab, $search );
			},
		) );

		echo '<h2 class="sellaigo-tabtitle">' . esc_html__( 'Blocked checkouts', 'sellaigo-for-woocommerce' ) . '</h2>';

		if ( ! $ready ) {
			SellAIGo_Admin_Shell::note(
				'warning-circle',
				__( 'The block list table is missing. Deactivate and reactivate the plugin to create it.', 'sellaigo-for-woocommerce' ),
				'err'
			);
			SellAIGo_Admin_Shell::close( array( 'slug' => self::PAGE_SLUG ) );
			return;
		}

		if ( 'log' === $tab ) {
			$this->render_summary( $summary );
			$this->render_log( $log, $page, $search );
		} else {
			$this->render_add_form();
			$this->render_list( $list, $page, $search );
		}

		$this->render_script();
		SellAIGo_Admin_Shell::close( array( 'slug' => self::PAGE_SLUG ) );
	}

	/**
	 * The sidebar's own nav: this screen's two halves.
	 *
	 * Links rather than tabs because each reloads the page with its own query
	 * string — they are navigation, and dressing them as a tablist would
	 * promise keyboard behaviour (arrow keys, roving focus) that is not there.
	 */
	private function render_nav( $tab, $search ) {
		$keep = ( '' === $search ) ? array() : array( 's' => $search );

		SellAIGo_Admin_Shell::link_nav(
			array(
				array(
					'url'    => add_query_arg( array( 'page' => self::PAGE_SLUG, 'tab' => 'log' ) + $keep, admin_url( 'admin.php' ) ),
					'icon'   => 'shield-slash',
					'label'  => __( 'Refused checkouts', 'sellaigo-for-woocommerce' ),
					'active' => 'log' === $tab,
				),
				array(
					'url'    => add_query_arg( array( 'page' => self::PAGE_SLUG, 'tab' => 'list' ) + $keep, admin_url( 'admin.php' ) ),
					'icon'   => 'key',
					'label'  => __( 'Your list', 'sellaigo-for-woocommerce' ),
					'active' => 'list' === $tab,
				),
			),
			__( 'Blocked checkouts sections', 'sellaigo-for-woocommerce' )
		);
	}

	/** Five figures: how much was refused in the last week, and by what. */
	private function render_summary( array $k ) {
		$tiles = array(
			'total'     => array( 'chart-bar',      __( 'Refused, 7 days', 'sellaigo-for-woocommerce' ), __( 'Every refusal in the last seven days', 'sellaigo-for-woocommerce' ) ),
			'manual'    => array( 'key',            __( 'By your list', 'sellaigo-for-woocommerce' ),    __( 'Matched an entry you added yourself', 'sellaigo-for-woocommerce' ) ),
			'duplicate' => array( 'copy',           __( 'Duplicates', 'sellaigo-for-woocommerce' ),      __( 'A repeat order inside the configured window', 'sellaigo-for-woocommerce' ) ),
			'fraud'     => array( 'shield-check',   __( 'Fraud screen', 'sellaigo-for-woocommerce' ),    __( 'Name, address, phone or IP checks', 'sellaigo-for-woocommerce' ) ),
			'courier'   => array( 'truck',          __( 'Courier history', 'sellaigo-for-woocommerce' ), __( 'Delivery-success rate below your gate', 'sellaigo-for-woocommerce' ) ),
		);

		$stats = array();
		foreach ( $tiles as $key => $conf ) {
			$stats[] = array(
				'icon'  => $conf[0],
				'label' => $conf[1],
				'value' => number_format_i18n( (int) ( isset( $k[ $key ] ) ? $k[ $key ] : 0 ) ),
				'sub'   => $conf[2],
				'tone'  => '',
			);
		}
		SellAIGo_Admin_Shell::stats( $stats );
	}

	/** The compose row: one new block-list entry. */
	private function render_add_form() {
		?>
		<div class="sellaigo-card">
			<span class="sellaigo-card__label">
				<?php echo SellAIGo_Icons::svg( 'plus-circle' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php esc_html_e( 'Add an entry', 'sellaigo-for-woocommerce' ); ?>
			</span>

			<div class="sellaigo-pair">
				<div class="sellaigo-field">
					<label class="h" for="sellaigo-b-type"><?php esc_html_e( 'Match on', 'sellaigo-for-woocommerce' ); ?></label>
					<select id="sellaigo-b-type">
						<option value="phone"><?php esc_html_e( 'Mobile number', 'sellaigo-for-woocommerce' ); ?></option>
						<option value="ip"><?php esc_html_e( 'IP address or range', 'sellaigo-for-woocommerce' ); ?></option>
						<option value="email"><?php esc_html_e( 'Email', 'sellaigo-for-woocommerce' ); ?></option>
					</select>
				</div>
				<div class="sellaigo-field">
					<label class="h" for="sellaigo-b-value"><?php esc_html_e( 'Value', 'sellaigo-for-woocommerce' ); ?></label>
					<input type="text" id="sellaigo-b-value" class="code" placeholder="01712345678 / 203.0.113.4 / 203.0.113.0/24" />
				</div>
			</div>

			<div class="sellaigo-pair">
				<div class="sellaigo-field">
					<label class="h" for="sellaigo-b-mode"><?php esc_html_e( 'Action', 'sellaigo-for-woocommerce' ); ?></label>
					<select id="sellaigo-b-mode">
						<option value="block"><?php esc_html_e( 'Always block', 'sellaigo-for-woocommerce' ); ?></option>
						<option value="allow"><?php esc_html_e( 'Always allow', 'sellaigo-for-woocommerce' ); ?></option>
					</select>
				</div>
				<div class="sellaigo-field">
					<label class="h" for="sellaigo-b-days">
						<?php esc_html_e( 'Expires in (days)', 'sellaigo-for-woocommerce' ); ?>
						<?php echo SellAIGo_Settings_Fields::hint( __( '0 means the entry never expires.', 'sellaigo-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</label>
					<input type="number" id="sellaigo-b-days" min="0" step="1" value="0" />
				</div>
			</div>

			<div class="sellaigo-field">
				<label class="h" for="sellaigo-b-reason"><?php esc_html_e( 'Note (only you see this)', 'sellaigo-for-woocommerce' ); ?></label>
				<input type="text" id="sellaigo-b-reason" />
			</div>

			<div class="sellaigo-rowline">
				<button type="button" class="sellaigo-btn sellaigo-btn--primary" id="sellaigo-b-add">
					<?php echo SellAIGo_Icons::svg( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php esc_html_e( 'Save', 'sellaigo-for-woocommerce' ); ?>
				</button>
				<span id="sellaigo-b-msg" class="sellaigo-msg" role="status" aria-live="polite"></span>
			</div>

			<p class="description"><?php esc_html_e( 'Always allow wins over every other check.', 'sellaigo-for-woocommerce' ); ?></p>
		</div>
		<?php
	}

	/** The entries you added yourself. */
	private function render_list( array $list, $page, $search ) {
		$pages = (int) ceil( max( 1, $list['total'] ) / self::PER_PAGE );
		?>
		<div class="sellaigo-card sellaigo-card--rows">
			<?php
			$this->render_toolbar(
				__( 'Your list entries', 'sellaigo-for-woocommerce' ),
				(int) $list['total'],
				'list',
				$search,
				__( 'Search value or note…', 'sellaigo-for-woocommerce' )
			);
			?>

			<?php if ( empty( $list['rows'] ) ) : ?>
				<?php
				SellAIGo_Admin_Shell::empty_state(
					'key',
					__( 'No entries yet', 'sellaigo-for-woocommerce' ),
					__( 'Anything you always block or always allow will appear here.', 'sellaigo-for-woocommerce' )
				);
				?>
			<?php else : ?>
				<div class="sellaigo-tablewrap">
					<table class="sellaigo-table">
						<thead><tr>
							<th><?php esc_html_e( 'Action', 'sellaigo-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Match on', 'sellaigo-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Value', 'sellaigo-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Note', 'sellaigo-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Times hit', 'sellaigo-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Expires', 'sellaigo-for-woocommerce' ); ?></th>
							<th class="sellaigo-table__actions"><?php esc_html_e( 'Manage', 'sellaigo-for-woocommerce' ); ?></th>
						</tr></thead>
						<tbody>
						<?php foreach ( $list['rows'] as $row ) : ?>
							<tr>
								<td>
									<?php if ( 'allow' === $row->mode ) : ?>
										<span class="sellaigo-tag sellaigo-tag--ok"><?php esc_html_e( 'Allow', 'sellaigo-for-woocommerce' ); ?></span>
									<?php else : ?>
										<span class="sellaigo-tag sellaigo-tag--err"><?php esc_html_e( 'Block', 'sellaigo-for-woocommerce' ); ?></span>
									<?php endif; ?>
								</td>
								<td><span class="sellaigo-tag sellaigo-tag--neutral"><?php echo esc_html( ucfirst( $row->type ) ); ?></span></td>
								<td><code><?php echo esc_html( $row->value ); ?></code></td>
								<td class="sellaigo-dim"><?php echo esc_html( (string) $row->reason ); ?></td>
								<td class="sellaigo-table__num"><?php echo esc_html( number_format_i18n( (int) $row->hits ) ); ?></td>
								<td>
									<?php if ( $row->expires_at ) : ?>
										<span class="sellaigo-tag sellaigo-tag--warn" title="<?php echo esc_attr( $row->expires_at ); ?>"><?php echo esc_html( human_time_diff( strtotime( $row->expires_at . ' UTC' ) ) ); ?></span>
									<?php else : ?>
										<span class="sellaigo-dim"><?php esc_html_e( 'Never', 'sellaigo-for-woocommerce' ); ?></span>
									<?php endif; ?>
								</td>
								<td class="sellaigo-table__actions">
									<button type="button" class="sellaigo-iconbtn sellaigo-iconbtn--err sellaigo-b-remove" data-id="<?php echo esc_attr( (int) $row->id ); ?>"
										aria-label="<?php echo esc_attr( sprintf( /* translators: %s: the blocked value, e.g. a phone number. */ __( 'Remove %s', 'sellaigo-for-woocommerce' ), $row->value ) ); ?>">
										<?php echo SellAIGo_Icons::svg( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
									</button>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>

			<?php $this->render_pager( $page, $pages ); ?>
		</div>
		<?php
	}

	/** Every checkout the plugin refused. */
	private function render_log( array $log, $page, $search ) {
		$pages = (int) ceil( max( 1, $log['total'] ) / self::PER_PAGE );
		?>
		<div class="sellaigo-card sellaigo-card--rows">
			<?php
			$this->render_toolbar(
				__( 'Refused checkouts record', 'sellaigo-for-woocommerce' ),
				(int) $log['total'],
				'log',
				$search,
				__( 'Search number, email…', 'sellaigo-for-woocommerce' )
			);
			?>

			<?php if ( empty( $log['rows'] ) ) : ?>
				<?php
				SellAIGo_Admin_Shell::empty_state(
					'shield-check',
					__( 'Nothing has been refused', 'sellaigo-for-woocommerce' ),
					__( 'Every checkout so far has passed your screening rules.', 'sellaigo-for-woocommerce' )
				);
				?>
			<?php else : ?>
				<div class="sellaigo-tablewrap">
					<table class="sellaigo-table">
						<thead><tr>
							<th><?php esc_html_e( 'When', 'sellaigo-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Refused by', 'sellaigo-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Customer', 'sellaigo-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Reason', 'sellaigo-for-woocommerce' ); ?></th>
							<th class="sellaigo-table__actions"><?php esc_html_e( 'Decide', 'sellaigo-for-woocommerce' ); ?></th>
						</tr></thead>
						<tbody>
						<?php foreach ( $log['rows'] as $row ) : ?>
							<tr>
								<td>
									<span class="sellaigo-table__num" title="<?php echo esc_attr( $row->created_at ); ?>">
										<?php
										printf(
											/* translators: %s: a human-readable interval, e.g. "3 hours". */
											esc_html__( '%s ago', 'sellaigo-for-woocommerce' ),
											esc_html( human_time_diff( strtotime( $row->created_at . ' UTC' ) ) )
										);
										?>
									</span>
								</td>
								<td><span class="sellaigo-tag sellaigo-tag--neutral"><?php echo esc_html( self::gate_label( $row->gate ) ); ?></span></td>
								<td>
									<div class="sellaigo-stack">
										<?php if ( $row->name ) : ?><span class="sellaigo-stack__lead"><?php echo esc_html( $row->name ); ?></span><?php endif; ?>
										<?php if ( $row->phone ) : ?><span><code><?php echo esc_html( $row->phone ); ?></code></span><?php endif; ?>
										<?php if ( $row->email ) : ?>
											<span class="sellaigo-stack__meta"><?php echo SellAIGo_Icons::svg( 'envelope-simple', array( 'size' => 13 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php echo esc_html( $row->email ); ?></span>
										<?php endif; ?>
										<?php if ( $row->ip ) : ?>
											<span class="sellaigo-stack__meta"><?php echo SellAIGo_Icons::svg( 'globe', array( 'size' => 13 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php echo esc_html( $row->ip ); ?></span>
										<?php endif; ?>
									</div>
								</td>
								<td class="sellaigo-dim"><?php echo esc_html( (string) $row->reason ); ?></td>
								<td class="sellaigo-table__actions">
									<span class="sellaigo-rowactions">
										<?php if ( $row->phone ) : ?>
											<button type="button" class="sellaigo-iconbtn sellaigo-iconbtn--ok sellaigo-b-quick" data-type="phone" data-value="<?php echo esc_attr( $row->phone ); ?>" data-mode="allow"
												aria-label="<?php echo esc_attr( sprintf( /* translators: %s: a phone number. */ __( 'Always allow %s', 'sellaigo-for-woocommerce' ), $row->phone ) ); ?>">
												<?php echo SellAIGo_Icons::svg( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
											</button>
											<button type="button" class="sellaigo-iconbtn sellaigo-iconbtn--err sellaigo-b-quick" data-type="phone" data-value="<?php echo esc_attr( $row->phone ); ?>" data-mode="block"
												aria-label="<?php echo esc_attr( sprintf( /* translators: %s: a phone number. */ __( 'Always block %s', 'sellaigo-for-woocommerce' ), $row->phone ) ); ?>">
												<?php echo SellAIGo_Icons::svg( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
											</button>
										<?php endif; ?>
										<?php if ( $row->ip ) : ?>
											<button type="button" class="sellaigo-iconbtn sellaigo-b-quick" data-type="ip" data-value="<?php echo esc_attr( $row->ip ); ?>" data-mode="block"
												aria-label="<?php echo esc_attr( sprintf( /* translators: %s: an IP address. */ __( 'Block IP %s', 'sellaigo-for-woocommerce' ), $row->ip ) ); ?>">
												<?php echo SellAIGo_Icons::svg( 'globe' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
											</button>
										<?php endif; ?>
									</span>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>

			<?php $this->render_pager( $page, $pages ); ?>
		</div>
		<?php
	}

	/** The heading and search that sit above each of this screen's two tables. */
	private function render_toolbar( $title, $total, $tab, $search, $placeholder ) {
		$id = 'sellaigo-bl-search-' . $tab;
		?>
		<div class="sellaigo-toolbar">
			<h3 class="sellaigo-toolbar__title">
				<?php echo esc_html( $title ); ?>
				<span class="sellaigo-toolbar__count"><?php echo esc_html( number_format_i18n( $total ) ); ?></span>
			</h3>
			<form method="get" class="sellaigo-search">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>" />
				<input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>" />
				<span class="sellaigo-search__icon" aria-hidden="true"><?php echo SellAIGo_Icons::svg( 'magnifying-glass' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
				<label class="screen-reader-text" for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $placeholder ); ?></label>
				<input type="search" id="<?php echo esc_attr( $id ); ?>" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php echo esc_attr( $placeholder ); ?>" />
			</form>
		</div>
		<?php
	}

	/** WordPress does the arithmetic; the stylesheet does the looks. */
	private function render_pager( $page, $pages ) {
		if ( $pages < 2 ) {
			return;
		}
		echo '<div class="sellaigo-pager tablenav-pages">';
		echo wp_kses_post(
			paginate_links(
				array(
					'base'      => add_query_arg( 'paged', '%#%' ),
					'format'    => '',
					'current'   => (int) $page,
					'total'     => (int) $pages,
					'prev_text' => '&laquo;',
					'next_text' => '&raquo;',
				)
			)
		);
		echo '</div>';
	}

	private function render_script() {
		SellAIGo_Admin_Shell::enqueue_script(
			'admin-blocklist',
			'SellAIGoBlocklist',
			array(
				'nonce' => wp_create_nonce( self::NONCE ),
				'strings' => array( 'failed' => __( 'Request failed.', 'sellaigo-for-woocommerce' ), 'confirm' => __( 'Remove this entry?', 'sellaigo-for-woocommerce' ) ),
			)
		);
	}
}
