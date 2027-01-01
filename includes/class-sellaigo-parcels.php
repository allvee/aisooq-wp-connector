<?php
/**
 * Courier parcels: book one order or many, see where each parcel is, take one
 * back, and print labels and invoices.
 *
 * SellAIGo holds the shop's courier accounts and does the booking. This asks,
 * keeps the answer on the order, and reads news of every parcel on a timer.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Parcels {

	/** The parcel of an order, as SellAIGo last described it. */
	const META        = '_sellaigo_parcel';
	const CURSOR      = 'sellaigo_parcel_cursor';
	const BOOK_ACTION = 'sellaigo_book_parcel';
	const COURIERS    = 'sellaigo_couriers';

	const PAGE_SIZE   = 100;
	/** Pages of news read in one run; the rest waits for the next. */
	const MAX_PAGES   = 5;
	/** SellAIGo draws at most this many orders into one PDF. */
	const MAX_PRINTED = 50;

	/** What may be kept of SellAIGo's answer. */
	const FIELDS = array( 'id', 'partnerSlug', 'consignmentId', 'trackingCode', 'trackingUrl', 'status', 'statusText', 'deliveryFee', 'codAmount', 'updatedAt' );

	/** @var SellAIGo_Settings */
	private $settings;
	/** @var SellAIGo_Api_Client */
	private $api;
	/** @var SellAIGo_Order_Sync */
	private $orders;
	/** @var SellAIGo_Logger */
	private $logger;

	public function __construct( SellAIGo_Settings $settings, SellAIGo_Api_Client $api, SellAIGo_Order_Sync $orders, SellAIGo_Logger $logger ) {
		$this->settings = $settings;
		$this->api      = $api;
		$this->orders   = $orders;
		$this->logger   = $logger;
	}

	public function register() {
		add_action( self::BOOK_ACTION, array( $this, 'book_queued' ), 10, 2 );
		if ( SellAIGo_Parcel_Options::get( 'enabled' ) ) {
			add_action( SELLAIGO_POLL_CRON, array( $this, 'poll' ), 30 );
		}
		if ( SellAIGo_Parcel_Options::get( 'enabled' ) && SellAIGo_Parcel_Options::get( 'show_tracking' ) ) {
			add_action( 'woocommerce_order_details_after_order_table', array( $this, 'show_tracking' ) );
			add_action( 'woocommerce_email_after_order_table', array( $this, 'email_tracking' ), 10, 3 );
		}
	}

	/* ── Reading ─────────────────────────────────────────────────────────── */

	/** @return array The parcel of an order, or empty. */
	public static function parcel( WC_Order $order ) {
		$kept = $order->get_meta( self::META );
		return is_array( $kept ) ? $kept : array();
	}

	/** Whether the order has a parcel that still counts: a cancelled one may be booked again. */
	public static function is_booked( array $parcel ) {
		return ! empty( $parcel['id'] ) && 'cancelled' !== ( isset( $parcel['status'] ) ? $parcel['status'] : '' );
	}

	/** @return array<string,string> Parcel status => words. */
	public static function statuses() {
		return array(
			'in_review'         => __( 'Waiting for the courier', 'sellaigo-for-woocommerce' ),
			'pending'           => __( 'Booked', 'sellaigo-for-woocommerce' ),
			'consigned'         => __( 'With the courier', 'sellaigo-for-woocommerce' ),
			'in_transit'        => __( 'On the way', 'sellaigo-for-woocommerce' ),
			'out_for_delivery'  => __( 'Out for delivery', 'sellaigo-for-woocommerce' ),
			'delivered'         => __( 'Delivered', 'sellaigo-for-woocommerce' ),
			'partial_delivered' => __( 'Partly delivered', 'sellaigo-for-woocommerce' ),
			'cancelled'         => __( 'Parcel cancelled', 'sellaigo-for-woocommerce' ),
			'returned'          => __( 'Returned', 'sellaigo-for-woocommerce' ),
			'hold'              => __( 'On hold at the courier', 'sellaigo-for-woocommerce' ),
		);
	}

	public static function status_text( array $parcel ) {
		$status = isset( $parcel['status'] ) ? (string) $parcel['status'] : '';
		$words  = self::statuses();
		return isset( $words[ $status ] ) ? $words[ $status ] : ( isset( $parcel['statusText'] ) ? (string) $parcel['statusText'] : '' );
	}

	/** The courier's name; a name is all there is, no logo is bundled. */
	public static function courier_name( array $parcel ) {
		$slug = isset( $parcel['partnerSlug'] ) ? (string) $parcel['partnerSlug'] : '';
		return 'redx' === $slug ? 'RedX' : ucfirst( $slug );
	}

	public static function tracking_code( array $parcel ) {
		foreach ( array( 'trackingCode', 'consignmentId' ) as $key ) {
			if ( ! empty( $parcel[ $key ] ) ) {
				return (string) $parcel[ $key ];
			}
		}
		return '';
	}

	/**
	 * The couriers the shop can book with.
	 *
	 * @param bool $fresh Ask SellAIGo again.
	 * @return array|WP_Error Rows of slug, name, connected, isActive, isDefault.
	 */
	public function couriers( $fresh = false ) {
		$kept = $fresh ? false : get_transient( self::COURIERS );
		if ( is_array( $kept ) ) {
			return $kept;
		}
		if ( ! $this->settings->is_active() || ! $this->settings->is_configured() ) {
			return new WP_Error( 'sellaigo_paused', __( 'Connect the shop to SellAIGo first.', 'sellaigo-for-woocommerce' ) );
		}
		$res = $this->api->get( '/connect/couriers', 8 );
		if ( is_wp_error( $res ) ) {
			// The orders list asks on every load: it must not wait each time SellAIGo is away.
			set_transient( self::COURIERS, array(), MINUTE_IN_SECONDS );
			return $res;
		}
		$list = isset( $res['couriers'] ) && is_array( $res['couriers'] ) ? $res['couriers'] : array();
		set_transient( self::COURIERS, $list, 10 * MINUTE_IN_SECONDS );
		return $list;
	}

	/** @return array<string,string> Slug => name of the couriers that can be booked now. */
	public function bookable() {
		$couriers = $this->couriers();
		$out      = array();
		foreach ( is_wp_error( $couriers ) ? array() : $couriers as $courier ) {
			if ( ! empty( $courier['isActive'] ) && ! empty( $courier['slug'] ) ) {
				$out[ (string) $courier['slug'] ] = isset( $courier['name'] ) ? (string) $courier['name'] : (string) $courier['slug'];
			}
		}
		return $out;
	}

	/* ── Booking ─────────────────────────────────────────────────────────── */

	/**
	 * Book a parcel now.
	 *
	 * @param WC_Order $order
	 * @param string   $partner Courier slug; '' for the shop's default.
	 * @return true|WP_Error
	 */
	public function book( WC_Order $order, $partner = '' ) {
		if ( ! $this->settings->is_active() || ! $this->settings->is_configured() ) {
			return new WP_Error( 'sellaigo_paused', __( 'Connect the shop to SellAIGo first.', 'sellaigo-for-woocommerce' ) );
		}
		if ( self::is_booked( self::parcel( $order ) ) ) {
			return new WP_Error( 'sellaigo_booked', __( 'This order has a parcel already.', 'sellaigo-for-woocommerce' ) );
		}
		if ( $order->has_status( array( 'cancelled', 'refunded', 'failed', 'trash' ) ) ) {
			return new WP_Error( 'sellaigo_closed', __( 'This order is closed, so no parcel can be booked for it.', 'sellaigo-for-woocommerce' ) );
		}
		// The address and the amount the courier gets are SellAIGo's copy of the
		// order, so that copy is brought up to date first.
		$synced = $this->orders->sync_one( $order->get_id() );
		if ( ! $synced['ok'] ) {
			return new WP_Error( 'sellaigo_sync', $synced['message'] );
		}
		$body = array( 'externalSource' => 'woocommerce' );
		if ( '' !== $partner ) {
			$body['partner'] = $partner;
		}
		if ( '' !== $order->get_customer_note() ) {
			$body['note'] = mb_substr( $order->get_customer_note(), 0, 500 );
		}
		$res = $this->api->post( '/connect/orders/' . $order->get_id() . '/ship', $body );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		// Read again: the sync above wrote to the same order.
		$order = wc_get_order( $order->get_id() );
		$this->keep( $order, $res );
		return true;
	}

	/** Take a booked parcel back. */
	public function cancel( WC_Order $order ) {
		if ( ! self::is_booked( self::parcel( $order ) ) ) {
			return new WP_Error( 'sellaigo_no_parcel', __( 'This order has no parcel.', 'sellaigo-for-woocommerce' ) );
		}
		$res = $this->api->post( '/connect/orders/' . $order->get_id() . '/cancel-parcel', array( 'externalSource' => 'woocommerce' ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$this->keep( $order, array_merge( self::parcel( $order ), $res, array( 'status' => 'cancelled' ) ) );
		return true;
	}

	/**
	 * Book many orders in the background, so that the orders list answers at once.
	 *
	 * @param int[]  $order_ids
	 * @param string $partner
	 * @return int How many were queued: those with a live parcel are left out.
	 */
	public function queue( array $order_ids, $partner = '' ) {
		$queued = 0;
		foreach ( $order_ids as $id ) {
			$order = wc_get_order( $id );
			$args  = array( (int) $id, (string) $partner );
			if ( ! $order || self::is_booked( self::parcel( $order ) ) || as_has_scheduled_action( self::BOOK_ACTION, $args, SELLAIGO_AS_GROUP ) ) {
				continue;
			}
			as_enqueue_async_action( self::BOOK_ACTION, $args, SELLAIGO_AS_GROUP );
			++$queued;
		}
		return $queued;
	}

	/** One of a bulk run. A refusal is written on the order, where the merchant will look. */
	public function book_queued( $order_id, $partner = '' ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$res = $this->book( $order, (string) $partner );
		if ( is_wp_error( $res ) && 'sellaigo_booked' !== $res->get_error_code() ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: why the courier or SellAIGo refused. */
					__( 'No parcel was booked: %s', 'sellaigo-for-woocommerce' ),
					$res->get_error_message()
				)
			);
		}
	}

	/** Keep what SellAIGo says of a parcel, and tell the order when something changed. */
	private function keep( WC_Order $order, array $news ) {
		$before = self::parcel( $order );
		$parcel = array();
		foreach ( self::FIELDS as $field ) {
			if ( isset( $news[ $field ] ) && is_scalar( $news[ $field ] ) ) {
				$parcel[ $field ] = 'trackingUrl' === $field ? esc_url_raw( $news[ $field ] ) : sanitize_text_field( (string) $news[ $field ] );
			}
		}
		if ( empty( $parcel['id'] ) ) {
			return;
		}
		$parcel += array( 'status' => '' );
		$moved   = ! isset( $before['id'], $before['status'] ) || array( $before['id'], $before['status'] ) !== array( $parcel['id'], $parcel['status'] );
		$order->update_meta_data( self::META, $parcel );
		if ( $moved ) {
			$order->add_order_note(
				trim(
					sprintf(
						/* translators: 1: courier, 2: parcel status, 3: tracking code. */
						__( 'Parcel, %1$s: %2$s. %3$s', 'sellaigo-for-woocommerce' ),
						self::courier_name( $parcel ),
						self::status_text( $parcel ),
						self::tracking_code( $parcel )
					)
				)
			);
		}
		$order->save();
		if ( $moved && 'delivered' === $parcel['status'] && SellAIGo_Parcel_Options::get( 'complete' ) && $order->has_status( array( 'pending', 'processing', 'on-hold' ) ) ) {
			$order->update_status( 'completed', __( 'The courier delivered the parcel.', 'sellaigo-for-woocommerce' ) );
		}
	}

	/** News of every parcel since the last run, whoever booked it. */
	public function poll() {
		if ( ! $this->settings->is_active() ) {
			return;
		}
		$since = (string) get_option( self::CURSOR, '' );
		if ( '' === $since ) {
			// From now on: a shop that switches this on does not want a year of old parcels.
			$since = gmdate( 'Y-m-d\TH:i:s\Z', time() - 7 * DAY_IN_SECONDS );
		}
		for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
			$res = $this->api->get( '/connect/shipments?source=woocommerce&limit=' . self::PAGE_SIZE . '&updatedSince=' . rawurlencode( $since ) );
			if ( is_wp_error( $res ) ) {
				$this->logger->error( 'Parcel poll failed: ' . $res->get_error_message() );
				return;
			}
			foreach ( isset( $res['shipments'] ) && is_array( $res['shipments'] ) ? $res['shipments'] : array() as $row ) {
				$this->take_news( is_array( $row ) ? $row : array() );
			}
			$next = isset( $res['nextSince'] ) && is_string( $res['nextSince'] ) ? $res['nextSince'] : '';
			if ( '' !== $next && $next !== $since ) {
				$since = $next;
				update_option( self::CURSOR, $since, false );
			}
			if ( empty( $res['more'] ) || '' === $next ) {
				return;
			}
		}
	}

	private function take_news( array $row ) {
		$order = empty( $row['externalId'] ) ? null : wc_get_order( (int) $row['externalId'] );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$kept  = self::parcel( $order );
		$same  = function ( $field ) use ( $kept, $row ) {
			return isset( $kept[ $field ] ) ? isset( $row[ $field ] ) && (string) $row[ $field ] === $kept[ $field ] : empty( $row[ $field ] );
		};
		$older = isset( $kept['updatedAt'], $row['updatedAt'] ) && $row['updatedAt'] < $kept['updatedAt'];
		// An order that went to a second courier has two parcels. The end of the
		// first must not hide the one that is on its way.
		$ended = ! $same( 'id' ) && self::is_booked( $kept ) && ! self::is_booked( $row );
		if ( $older || $ended || ( $same( 'id' ) && $same( 'updatedAt' ) && $same( 'trackingUrl' ) ) ) {
			return;
		}
		$this->keep( $order, $row );
	}

	/* ── Printing ────────────────────────────────────────────────────────── */

	/**
	 * Labels, invoices or packing slips of some orders, drawn by SellAIGo with
	 * the shop's own template.
	 *
	 * @param int[]  $order_ids
	 * @param string $document label, invoice or packing.
	 * @return string|WP_Error The PDF.
	 */
	public function pdf( array $order_ids, $document ) {
		$orders = array();
		foreach ( array_slice( array_unique( array_map( 'intval', $order_ids ) ), 0, self::MAX_PRINTED ) as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			if ( '' === (string) $order->get_meta( SELLAIGO_META_ID ) ) {
				$synced = $this->orders->sync_one( $id );
				if ( ! $synced['ok'] ) {
					return new WP_Error( 'sellaigo_sync', '#' . $order->get_order_number() . ': ' . $synced['message'] );
				}
			}
			$orders[] = array(
				'externalId' => (string) $id,
				'printedAs'  => mb_substr( '#' . $order->get_order_number(), 0, 64 ),
			);
		}
		if ( ! $orders ) {
			return new WP_Error( 'sellaigo_nothing', __( 'Choose at least one order.', 'sellaigo-for-woocommerce' ) );
		}
		return $this->api->download(
			'/connect/orders/print',
			array(
				'externalSource' => 'woocommerce',
				'orders'         => $orders,
				'document'       => $document,
				'paper'          => (string) SellAIGo_Parcel_Options::get( 'label' === $document ? 'label_paper' : 'invoice_paper' ),
			)
		);
	}

	/* ── For the customer ────────────────────────────────────────────────── */

	/** @param WC_Order $order */
	public function show_tracking( $order ) {
		$parcel = $order instanceof WC_Order ? self::parcel( $order ) : array();
		if ( ! self::is_booked( $parcel ) ) {
			return;
		}
		echo '<p class="sellaigo-tracking">' . esc_html( self::courier_name( $parcel ) . ': ' . self::status_text( $parcel ) . ' ' );
		$code = self::tracking_code( $parcel );
		if ( ! empty( $parcel['trackingUrl'] ) ) {
			echo '<a href="' . esc_url( $parcel['trackingUrl'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $code ? $code : __( 'Track the parcel', 'sellaigo-for-woocommerce' ) ) . '</a>';
		} else {
			echo esc_html( $code );
		}
		echo '</p>';
	}

	public function email_tracking( $order, $to_admin, $plain ) {
		if ( $to_admin || $plain ) {
			return;
		}
		$this->show_tracking( $order );
	}
}
