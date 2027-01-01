<?php
/**
 * WordPress personal-data exporter and eraser.
 *
 * This plugin stores shopper PII that WordPress core knows nothing about: the
 * abandoned-carts table holds a name, e-mail, phone, address and cart contents
 * for people who never completed an order (so there is no WC_Order for core to
 * find), and orders carry attribution and courier meta of our own.
 *
 * Without these callbacks a store could not honour a GDPR access or erasure
 * request without hand-editing the database, and the plugin was quietly
 * undermining the site's compliance for every one of its users.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Privacy {

	/** Rows handled per exporter/eraser page. */
	const PER_PAGE = 50;

	const GROUP = 'sellaigo-abandoned-carts';

	public function register() {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
		add_action( 'admin_init', array( $this, 'add_policy_content' ) );
	}

	public function register_exporter( $exporters ) {
		$exporters['sellaigo-for-woocommerce'] = array(
			'exporter_friendly_name' => __( 'SellAIGo for WooCommerce — abandoned carts', 'sellaigo-for-woocommerce' ),
			'callback'               => array( $this, 'export' ),
		);
		// The refused-checkout log holds a name, e-mail, phone and IP for every
		// checkout the fraud gate turned away. It was never registered here, so a
		// data-subject request came back looking complete while silently omitting
		// the one table that records a person being refused service.
		$exporters['sellaigo-for-woocommerce-refusals'] = array(
			'exporter_friendly_name' => __( 'SellAIGo for WooCommerce — refused checkouts', 'sellaigo-for-woocommerce' ),
			'callback'               => array( $this, 'export_refusals' ),
		);
		return $exporters;
	}

	public function register_eraser( $erasers ) {
		$erasers['sellaigo-for-woocommerce'] = array(
			'eraser_friendly_name' => __( 'SellAIGo for WooCommerce — abandoned carts', 'sellaigo-for-woocommerce' ),
			'callback'             => array( $this, 'erase' ),
		);
		$erasers['sellaigo-for-woocommerce-refusals'] = array(
			'eraser_friendly_name' => __( 'SellAIGo for WooCommerce — refused checkouts', 'sellaigo-for-woocommerce' ),
			'callback'             => array( $this, 'erase_refusals' ),
		);
		return $erasers;
	}

	/** True when a plugin table exists — a fresh install may not have activated yet. */
	private static function table_exists( $table ) {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB
	}

	/** The billing phone of the registered customer with this e-mail, or ''. */
	private static function known_phone( $email ) {
		$user = get_user_by( 'email', $email );
		return $user ? trim( (string) get_user_meta( $user->ID, 'billing_phone', true ) ) : '';
	}

	/**
	 * Refused-checkout rows for one person, one page at a time.
	 *
	 * Matched on e-mail — the key WordPress hands a privacy request — and also on
	 * the billing phone of a registered customer with that e-mail. In this market
	 * a refusal is very often recorded against a phone number alone, so matching
	 * e-mail only would still leave most of a person's refusals behind.
	 */
	private function refusal_rows( $email, $page ) {
		global $wpdb;
		$table = SellAIGo_Blocklist::log_table_name();
		if ( ! self::table_exists( $table ) ) {
			return array();
		}
		$where = 'email = %s';
		$args  = array( $email );
		// A log row keeps the phone as the caller passed it, so match both the
		// raw billing phone and the store's normalised form — '+8801712…' and
		// '01712…' are the same person and must both be found.
		$phones = self::phone_forms( self::known_phone( $email ) );
		if ( $phones ) {
			$where .= ' OR phone IN (' . implode( ',', array_fill( 0, count( $phones ), '%s' ) ) . ')';
			$args   = array_merge( $args, $phones );
		}
		$args[] = self::PER_PAGE;
		$args[] = max( 0, ( (int) $page - 1 ) * self::PER_PAGE );

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare( "SELECT * FROM {$table} WHERE {$where} ORDER BY id ASC LIMIT %d OFFSET %d", $args ) // phpcs:ignore WordPress.DB
		);
	}

	/** Entries on the store's own block/allow list that name this person. */
	private function list_entries( $email ) {
		global $wpdb;
		$table = SellAIGo_Blocklist::table_name();
		if ( ! self::table_exists( $table ) ) {
			return array();
		}
		// Entries are stored NORMALISED by SellAIGo_Blocklist::add(), so a raw
		// e-mail or phone would miss them. Normalise with the same function, and
		// pair each value with its type so a phone never matches an e-mail row.
		$norm_email = SellAIGo_Blocklist::normalize( 'email', $email );
		$norm_phone = SellAIGo_Blocklist::normalize( 'phone', self::known_phone( $email ) );

		$where = array();
		$args  = array();
		if ( '' !== $norm_email ) {
			$where[] = '( type = %s AND value = %s )';
			array_push( $args, 'email', $norm_email );
		}
		if ( '' !== $norm_phone ) {
			$where[] = '( type = %s AND value = %s )';
			array_push( $args, 'phone', $norm_phone );
		}
		if ( ! $where ) {
			return array();
		}
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare( "SELECT * FROM {$table} WHERE " . implode( ' OR ', $where ), $args ) // phpcs:ignore WordPress.DB
		);
	}

	/** The raw phone plus its normalised form, de-duplicated; empty for no phone. */
	private static function phone_forms( $phone ) {
		if ( '' === $phone ) {
			return array();
		}
		return array_values( array_unique( array_filter( array( $phone, SellAIGo_Blocklist::normalize( 'phone', $phone ) ), 'strlen' ) ) );
	}

	public function export_refusals( $email, $page = 1 ) {
		$rows = $this->refusal_rows( $email, $page );
		$out  = array();

		foreach ( $rows as $row ) {
			$out[] = array(
				'group_id'    => 'sellaigo-refused-checkouts',
				'group_label' => __( 'Refused checkouts', 'sellaigo-for-woocommerce' ),
				'item_id'     => 'sellaigo-refusal-' . (int) $row->id,
				'data'        => self::non_empty(
					array(
						array( 'name' => __( 'Refused at', 'sellaigo-for-woocommerce' ), 'value' => $row->created_at ),
						array( 'name' => __( 'Refused by', 'sellaigo-for-woocommerce' ), 'value' => $row->gate ),
						array( 'name' => __( 'Reason', 'sellaigo-for-woocommerce' ), 'value' => $row->reason ),
						array( 'name' => __( 'Name', 'sellaigo-for-woocommerce' ), 'value' => $row->name ),
						array( 'name' => __( 'Email', 'sellaigo-for-woocommerce' ), 'value' => $row->email ),
						array( 'name' => __( 'Phone', 'sellaigo-for-woocommerce' ), 'value' => $row->phone ),
						array( 'name' => __( 'IP address', 'sellaigo-for-woocommerce' ), 'value' => $row->ip ),
					)
				),
			);
		}

		// The block list is exported on page 1 only: it is short, and repeating
		// it on every page would duplicate it in the archive.
		if ( 1 === (int) $page ) {
			foreach ( $this->list_entries( $email ) as $entry ) {
				$out[] = array(
					'group_id'    => 'sellaigo-block-list',
					'group_label' => __( 'Store block list', 'sellaigo-for-woocommerce' ),
					'item_id'     => 'sellaigo-list-' . (int) $entry->id,
					'data'        => self::non_empty(
						array(
							array( 'name' => __( 'Matched on', 'sellaigo-for-woocommerce' ), 'value' => $entry->type ),
							array( 'name' => __( 'Value', 'sellaigo-for-woocommerce' ), 'value' => $entry->value ),
							array( 'name' => __( 'Action', 'sellaigo-for-woocommerce' ), 'value' => $entry->mode ),
							array( 'name' => __( 'Note', 'sellaigo-for-woocommerce' ), 'value' => $entry->reason ),
							array( 'name' => __( 'Added at', 'sellaigo-for-woocommerce' ), 'value' => $entry->created_at ),
						)
					),
				);
			}
		}

		return array(
			'data' => $out,
			'done' => count( $rows ) < self::PER_PAGE,
		);
	}

	/**
	 * Erase the refusal log; keep — and say so — the store's block list.
	 *
	 * A refusal record is history about a person and goes on request. The block
	 * list is different: it is the store's fraud control, and deleting an entry
	 * because the person it blocks asked would switch that control off for the
	 * exact customer it was added to stop. WordPress's eraser has a first-class
	 * way to report that — items_retained plus a message — so the operator sees
	 * what was kept and why, instead of assuming the erasure was complete.
	 */
	public function erase_refusals( $email, $page = 1 ) {
		global $wpdb;
		$messages = array();
		$removed  = false;

		// Always page 1: each pass deletes what it found.
		$rows = $this->refusal_rows( $email, 1 );
		if ( $rows ) {
			$table = SellAIGo_Blocklist::log_table_name();
			foreach ( $rows as $row ) {
				if ( $wpdb->delete( $table, array( 'id' => (int) $row->id ), array( '%d' ) ) ) { // phpcs:ignore WordPress.DB
					$removed = true;
				}
			}
			$messages[] = sprintf(
				/* translators: %d: number of refused-checkout records removed. */
				__( 'Removed %d refused-checkout record(s) held by SellAIGo for WooCommerce.', 'sellaigo-for-woocommerce' ),
				count( $rows )
			);
		}

		$retained = false;
		if ( 1 === (int) $page && $this->list_entries( $email ) ) {
			$retained   = true;
			$messages[] = __( 'Kept this person\'s entry on the store block list. It is a fraud-prevention control, and removing it at their request would lift the block. Remove it under SellAIGo → Blocked if that is intended.', 'sellaigo-for-woocommerce' );
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $messages,
			'done'           => count( $rows ) < self::PER_PAGE,
		);
	}

	/** Drop empty fields so an export does not list blank rows. */
	private static function non_empty( array $fields ) {
		return array_values(
			array_filter(
				$fields,
				function ( $f ) {
					return null !== $f['value'] && '' !== (string) $f['value'];
				}
			)
		);
	}

	/**
	 * Rows for one e-mail address, one page at a time.
	 *
	 * @param string $email
	 * @param int    $page 1-based.
	 * @return array Raw rows.
	 */
	private function rows( $email, $page ) {
		global $wpdb;
		$table = SellAIGo_Abandoned_Sync::table_name();
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) { // phpcs:ignore WordPress.DB
			return array();
		}
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				'SELECT * FROM %i WHERE email = %s ORDER BY created_at ASC LIMIT %d OFFSET %d',
				$table,
				$email,
				self::PER_PAGE,
				max( 0, ( (int) $page - 1 ) * self::PER_PAGE )
			)
		);
	}

	/**
	 * @param string $email
	 * @param int    $page
	 * @return array
	 */
	public function export( $email, $page = 1 ) {
		$rows = $this->rows( $email, $page );
		$out  = array();

		foreach ( $rows as $row ) {
			$data = array(
				array( 'name' => __( 'Captured at', 'sellaigo-for-woocommerce' ), 'value' => $row->created_at ),
				array( 'name' => __( 'Name', 'sellaigo-for-woocommerce' ), 'value' => $row->customer_name ),
				array( 'name' => __( 'Email', 'sellaigo-for-woocommerce' ), 'value' => $row->email ),
				array( 'name' => __( 'Phone', 'sellaigo-for-woocommerce' ), 'value' => $row->phone ),
				array( 'name' => __( 'Address', 'sellaigo-for-woocommerce' ), 'value' => $row->address_json ),
				array( 'name' => __( 'Cart contents', 'sellaigo-for-woocommerce' ), 'value' => $row->cart_json ),
				array( 'name' => __( 'Subtotal', 'sellaigo-for-woocommerce' ), 'value' => $row->subtotal . ' ' . $row->currency ),
				array( 'name' => __( 'Referrer', 'sellaigo-for-woocommerce' ), 'value' => $row->referrer ),
				array( 'name' => __( 'Landing page', 'sellaigo-for-woocommerce' ), 'value' => $row->landing_path ),
				array( 'name' => __( 'Campaign', 'sellaigo-for-woocommerce' ), 'value' => $row->utm_campaign ),
			);
			$out[] = array(
				'group_id'    => self::GROUP,
				'group_label' => __( 'Abandoned carts', 'sellaigo-for-woocommerce' ),
				'item_id'     => 'sellaigo-cart-' . md5( $row->session_key ),
				'data'        => array_values(
					array_filter(
						$data,
						function ( $f ) {
							return '' !== (string) $f['value'] && null !== $f['value'];
						}
					)
				),
			);
		}

		return array(
			'data' => $out,
			'done' => count( $rows ) < self::PER_PAGE,
		);
	}

	/**
	 * @param string $email
	 * @param int    $page
	 * @return array
	 */
	public function erase( $email, $page = 1 ) {
		global $wpdb;
		$removed  = false;
		$messages = array();

		// Always page 1: each pass deletes what it finds, so the next pass sees
		// the next batch at the same offset.
		$rows = $this->rows( $email, 1 );
		if ( $rows ) {
			$table = SellAIGo_Abandoned_Sync::table_name();
			foreach ( $rows as $row ) {
				$deleted = $wpdb->delete( $table, array( 'session_key' => $row->session_key ) ); // phpcs:ignore WordPress.DB
				if ( $deleted ) {
					$removed = true;
				}
			}
			$messages[] = sprintf(
				/* translators: %d: number of abandoned-cart records removed. */
				__( 'Removed %d abandoned-cart record(s) held by SellAIGo for WooCommerce.', 'sellaigo-for-woocommerce' ),
				count( $rows )
			);
			// The platform holds its own copy; erasing here cannot reach it.
			$messages[] = __( 'Carts already mirrored to the SellAIGo platform must be erased there separately.', 'sellaigo-for-woocommerce' );
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => $messages,
			'done'           => count( $rows ) < self::PER_PAGE,
		);
	}

	/** Suggested privacy-policy text, per the WordPress.org requirement. */
	public function add_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content = '<p>' . __(
			'This site uses SellAIGo for WooCommerce, which sends order, customer, cart and analytics data to the SellAIGo platform so the store can be managed from there. That includes names, e-mail addresses, phone numbers, delivery addresses and cart contents — for incomplete checkouts as well as completed orders. Analytics events may be forwarded on to third-party advertising platforms. If parcels are booked with it, the name, phone number, address and amount go to the courier. If orders are written to a Google Sheet, the same details go to Google.',
			'sellaigo-for-woocommerce'
		) . '</p>';
		wp_add_privacy_policy_content( __( 'SellAIGo for WooCommerce', 'sellaigo-for-woocommerce' ), wp_kses_post( $content ) );
	}
}
