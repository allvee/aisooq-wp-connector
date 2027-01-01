<?php
/**
 * Parcels, printing, texts, confirmation links and the sheet, against a
 * SellAIGo that answers from this file.
 *
 * @package SellAIGo
 */

class Test_Parcels extends WP_UnitTestCase {

	/** @var array<int,array{method:string,url:string,body:mixed}> */
	private $calls = array();
	/** @var array<string,array{0:int,1:mixed}> Path ending => status and body. */
	private $answers = array();

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded.' );
		}
		update_option( SELLAIGO_OPTION, array(
			'active'        => 1,
			'api_base'      => 'https://api.example.test',
			'sid'           => 'store1',
			'client_id'     => 'cid',
			'client_secret' => 'csecret',
		) );
		set_transient( SELLAIGO_TOKEN_TRANSIENT, 'wat_test', 3600 );
		update_option( SellAIGo_Parcel_Options::OPTION, array( 'enabled' => 1 ) );
		$this->answers = array( '/connect/orders' => array( 200, array( 'id' => 900 ) ) );
		add_filter( 'pre_http_request', array( $this, 'answer' ), 10, 3 );
	}

	public function answer( $pre, $args, $url ) {
		$this->calls[] = array(
			'method' => $args['method'],
			'url'    => $url,
			'body'   => isset( $args['body'] ) && is_string( $args['body'] ) ? json_decode( $args['body'], true ) : null,
		);
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		foreach ( $this->answers as $ending => $answer ) {
			if ( substr( $path, -strlen( $ending ) ) === $ending ) {
				return array(
					'response' => array( 'code' => $answer[0], 'message' => '' ),
					'headers'  => isset( $answer[2] ) ? $answer[2] : array(),
					'body'     => is_string( $answer[1] ) ? $answer[1] : wp_json_encode( $answer[1] ),
				);
			}
		}
		return new WP_Error( 'unexpected', $url );
	}

	private function api() {
		$settings = new SellAIGo_Settings();
		return new SellAIGo_Api_Client( $settings, new SellAIGo_Logger( $settings ) );
	}

	private function parcels() {
		$settings = new SellAIGo_Settings();
		$logger   = new SellAIGo_Logger( $settings );
		return new SellAIGo_Parcels( $settings, $this->api(), new SellAIGo_Order_Sync( $settings, $this->api(), $logger ), $logger );
	}

	private function order( $status = 'processing' ) {
		$order = new WC_Order();
		$order->set_billing_first_name( 'Karim' );
		$order->set_billing_phone( '01712345678' );
		$order->set_billing_address_1( 'House 4, Dhaka' );
		$order->set_payment_method( 'cod' );
		$order->set_status( $status );
		$order->save();
		return $order;
	}

	private function shipment( array $over = array() ) {
		return array_merge(
			array(
				'id'            => 5,
				'partnerSlug'   => 'steadfast',
				'consignmentId' => '1001',
				'trackingCode'  => 'SF1001',
				'status'        => 'pending',
				'updatedAt'     => '2027-01-01T08:00:00.000Z',
				'trackingUrl'   => null,
			),
			$over
		);
	}

	private function notes( WC_Order $order ) {
		return implode( "\n", wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ) );
	}

	private function last_body( $ending ) {
		foreach ( array_reverse( $this->calls ) as $call ) {
			if ( false !== strpos( $call['url'], $ending ) ) {
				return $call['body'];
			}
		}
		return null;
	}

	/* ── Booking ─────────────────────────────────────────────────────────── */

	public function test_booking_sends_the_newest_order_first_and_keeps_the_parcel() {
		$order = $this->order();
		$this->answers[ '/connect/orders/' . $order->get_id() . '/ship' ] = array( 200, $this->shipment() );

		$this->assertTrue( $this->parcels()->book( $order, 'steadfast' ) );

		$paths = array_map( function ( $call ) { return basename( $call['url'] ); }, $this->calls );
		$this->assertSame( array( 'orders', 'ship' ), $paths );
		$this->assertSame( array( 'externalSource' => 'woocommerce', 'partner' => 'steadfast' ), $this->last_body( '/ship' ) );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'SF1001', SellAIGo_Parcels::tracking_code( SellAIGo_Parcels::parcel( $order ) ) );
		$this->assertSame( '900', (string) $order->get_meta( SELLAIGO_META_ID ), 'What the sync wrote is still there.' );
		$this->assertStringContainsString( 'SF1001', $this->notes( $order ) );

		$again = $this->parcels()->book( $order );
		$this->assertSame( 'sellaigo_booked', $again->get_error_code() );
	}

	public function test_a_refusal_of_a_bulk_run_is_written_on_its_order() {
		$order = $this->order();
		$this->answers[ '/connect/orders/' . $order->get_id() . '/ship' ] = array( 400, array( 'message' => 'The address has no thana.' ) );
		$this->parcels()->book_queued( $order->get_id() );
		$this->assertStringContainsString( 'The address has no thana.', $this->notes( $order ) );
		$this->assertSame( array(), SellAIGo_Parcels::parcel( wc_get_order( $order->get_id() ) ) );
	}

	public function test_only_open_orders_are_queued_and_once() {
		$order   = $this->order();
		$parcels = $this->parcels();
		$this->assertSame( 1, $parcels->queue( array( $order->get_id(), 999999 ) ) );
		$this->assertSame( 0, $parcels->queue( array( $order->get_id() ) ) );
	}

	public function test_a_closed_order_gets_no_parcel() {
		$this->assertSame( 'sellaigo_closed', $this->parcels()->book( $this->order( 'cancelled' ) )->get_error_code() );
		$this->assertSame( array(), $this->calls );
	}

	/* ── News ────────────────────────────────────────────────────────────── */

	public function test_news_reaches_the_order_and_a_delivered_one_is_completed_when_chosen() {
		$order = $this->order();
		$row   = $this->shipment( array( 'externalId' => (string) $order->get_id(), 'status' => 'delivered', 'trackingUrl' => 'https://track.example.test/SF1001' ) );
		$this->answers['/connect/shipments'] = array( 200, array( 'shipments' => array( $row ), 'nextSince' => '2027-01-01T08:00:00.000Z', 'more' => false ) );

		$this->parcels()->poll();
		$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status(), 'Left alone until the merchant wants it.' );
		$this->assertSame( '2027-01-01T08:00:00.000Z', get_option( SellAIGo_Parcels::CURSOR ) );
		$notes = $this->notes( $order );
		$this->parcels()->poll();
		$this->assertSame( $notes, $this->notes( $order ), 'The same news twice is written once.' );

		update_option( SellAIGo_Parcel_Options::OPTION, array( 'enabled' => 1, 'complete' => 1 ) );
		$second          = $this->order();
		$row['externalId'] = (string) $second->get_id();
		$this->answers['/connect/shipments'][1]['shipments'] = array( $row );
		$this->parcels()->poll();
		$this->assertSame( 'completed', wc_get_order( $second->get_id() )->get_status() );
	}

	/** Two couriers, one order: the end of the first parcel must not hide the second. */
	public function test_the_end_of_an_earlier_parcel_does_not_replace_the_live_one() {
		$order = $this->order();
		$order->update_meta_data( SellAIGo_Parcels::META, array( 'id' => '6', 'partnerSlug' => 'pathao', 'status' => 'in_transit', 'updatedAt' => '2027-01-01T07:00:00.000Z' ) );
		$order->save();
		$row = $this->shipment( array( 'externalId' => (string) $order->get_id(), 'status' => 'cancelled' ) );
		$this->answers['/connect/shipments'] = array( 200, array( 'shipments' => array( $row ), 'nextSince' => '2027-01-01T08:00:00.000Z' ) );
		$this->parcels()->poll();
		$this->assertSame( 'pathao', SellAIGo_Parcels::parcel( wc_get_order( $order->get_id() ) )['partnerSlug'] );
	}

	/* ── Printing ────────────────────────────────────────────────────────── */

	public function test_printing_asks_for_the_chosen_paper_and_hands_back_the_pdf() {
		update_option( SellAIGo_Parcel_Options::OPTION, array( 'enabled' => 1, 'label_paper' => '75x100mm' ) );
		$order = $this->order();
		$this->answers['/connect/orders/print'] = array( 200, '%PDF-1.7 test' );
		$this->assertSame( '%PDF-1.7 test', $this->parcels()->pdf( array( $order->get_id() ), 'label' ) );
		$body = $this->last_body( '/connect/orders/print' );
		$this->assertSame( '75x100mm', $body['paper'] );
		$this->assertSame( array( array( 'externalId' => (string) $order->get_id(), 'printedAs' => '#' . $order->get_order_number() ) ), $body['orders'] );
		$this->assertSame( 'sellaigo_nothing', $this->parcels()->pdf( array(), 'label' )->get_error_code() );
	}

	/* ── Texts and the confirmation link ─────────────────────────────────── */

	public function test_the_placed_text_names_the_order_and_no_phone_number() {
		$order = $this->order();
		update_option( SellAIGo_Parcel_Options::OPTION, array( 'sms_placed' => 1, 'sms_placed_text' => '{name}, we have {order}.' ) );
		$path = '/connect/orders/' . $order->get_id() . '/sms';
		$this->answers[ $path ] = array( 200, array( 'queued' => true ) );
		$this->sms()->text_placed( $order->get_id() );
		$body = $this->last_body( $path );
		$this->assertSame( 'placed', $body['stage'] );
		$this->assertSame( 'Karim, we have #' . $order->get_order_number() . '.', $body['text'] );
		$this->assertArrayNotHasKey( 'to', $body );
	}

	/** A new order brings the customer one message. */
	public function test_the_confirmation_sms_takes_the_place_of_the_placed_text() {
		update_option( SellAIGo_Parcel_Options::OPTION, array( 'sms_placed' => 1 ) );
		update_option( SellAIGo_Order_Form_Options::OPTION, array( 'confirm' => 'link' ) );
		$this->answers['/sms'] = array( 200, array( 'queued' => true ) );
		$texts = function () {
			return count( array_filter( $this->calls, function ( $call ) {
				return '/sms' === substr( $call['url'], -4 );
			} ) );
		};
		$order = $this->order();
		$this->sms()->text_placed( $order->get_id() );
		$this->assertSame( 0, $texts(), 'Not settled yet.' );
		$this->assertTrue( as_has_scheduled_action( SellAIGo_Sms::PLACED_ACTION, array( $order->get_id(), 2 ) ) );

		$this->answers['/confirmation'] = array( 200, array( 'asked' => true, 'status' => 'pending' ) );
		$this->confirm()->ask( $order->get_id() );
		$this->sms()->text_placed( $order->get_id(), 2 );
		$this->assertSame( 0, $texts() );

		$known = $this->order();
		$this->answers['/confirmation'] = array( 200, array( 'asked' => false, 'reason' => 'known_number' ) );
		$this->confirm()->ask( $known->get_id() );
		$this->sms()->text_placed( $known->get_id(), 2 );
		$this->assertSame( 1, $texts(), 'Nobody was asked, so the order is acknowledged as usual.' );
	}

	private function sms() {
		return new SellAIGo_Sms( new SellAIGo_Settings(), $this->api() );
	}

	private function confirm() {
		return new SellAIGo_Order_Confirm( new SellAIGo_Settings(), $this->api(), $this->sms() );
	}

	public function test_a_customer_who_cancels_from_the_link_cancels_the_order() {
		$order = $this->order();
		$this->answers[ '/connect/orders/' . $order->get_id() . '/confirmation' ] = array( 200, array( 'asked' => true, 'status' => 'pending' ) );
		$this->confirm()->ask( $order->get_id() );
		$this->assertSame( 'waiting', wc_get_order( $order->get_id() )->get_meta( SellAIGo_Order_Confirm::META_STATE ) );

		$this->answers['/connect/confirmations'] = array( 200, array( 'confirmations' => array(
			array( 'externalId' => (string) $order->get_id(), 'status' => 'cancelled', 'order' => 'cancelled', 'answeredBy' => 'link' ),
		) ) );
		$this->confirm()->poll();
		$this->assertSame( 'cancelled', wc_get_order( $order->get_id() )->get_status() );
	}

	public function test_an_answer_for_an_order_nobody_was_asked_about_changes_nothing() {
		$asked = $this->order();
		$asked->update_meta_data( SellAIGo_Order_Confirm::META_STATE, 'waiting' );
		$asked->save();
		$other = $this->order();
		$this->answers['/connect/confirmations'] = array( 200, array( 'confirmations' => array(
			array( 'externalId' => (string) $other->get_id(), 'status' => 'cancelled', 'order' => 'cancelled', 'answeredBy' => 'link' ),
			array( 'externalId' => (string) $asked->get_id(), 'status' => 'confirmed', 'order' => 'confirmed', 'answeredBy' => 'link' ),
		) ) );
		$this->confirm()->poll();
		$this->assertSame( 'processing', wc_get_order( $other->get_id() )->get_status() );
		$this->assertSame( 'confirmed', wc_get_order( $asked->get_id() )->get_meta( SellAIGo_Order_Confirm::META_STATE ) );
	}

	/** SellAIGo refuses a shop that has its delivery module off, and one on an older server. */
	public function test_where_the_link_is_not_offered_the_order_goes_on() {
		$order = $this->order();
		$this->answers[ '/connect/orders/' . $order->get_id() . '/confirmation' ] = array( 403, array( 'message' => 'Delivery is switched off.' ) );
		$this->confirm()->ask( $order->get_id() );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame( 'not_asked', $order->get_meta( SellAIGo_Order_Confirm::META_STATE ) );
		$this->assertStringContainsString( 'The order goes on as usual', $this->notes( $order ) );
	}

	/* ── The sheet ───────────────────────────────────────────────────────── */

	public function test_a_row_goes_only_to_a_published_google_script() {
		$this->assertTrue( SellAIGo_Sheet::is_script_url( 'https://script.google.com/macros/s/AKfycbx_0123456789/exec' ) );
		foreach ( array(
			'http://script.google.com/macros/s/AKfycbx_0123456789/exec',
			'https://script.google.com.evil.test/macros/s/AKfycbx_0123456789/exec',
			'https://evil.test/https://script.google.com/macros/s/AKfycbx_0123456789/exec',
			'https://script.google.com/macros/s/AKfycbx_0123456789/dev',
		) as $url ) {
			$this->assertFalse( SellAIGo_Sheet::is_script_url( $url ), $url );
		}
	}

	public function test_a_sheet_row_is_keyed_and_holds_no_formula() {
		update_option( SellAIGo_Sheet::OPTION, array( 'enabled' => 1, 'url' => 'https://script.google.com/macros/s/AKfycbx_0123456789/exec', 'key' => 'k1' ) );
		$this->answers['/exec'] = array( 302, '', array( 'location' => 'https://script.googleusercontent.com/macros/echo?x=1' ) );
		$this->answers['/echo'] = array( 200, array( 'ok' => true ) );
		$order = $this->order();
		$order->set_customer_note( '=IMPORTXML("https://evil.test")' );
		$order->save();
		$settings = new SellAIGo_Settings();
		( new SellAIGo_Sheet( new SellAIGo_Logger( $settings ) ) )->send_order( $order->get_id() );
		$body = $this->last_body( '/exec' );
		$this->assertSame( 'k1', $body['key'] );
		$this->assertCount( count( SellAIGo_Sheet::columns() ), $body['row'] );
		$this->assertSame( '#' . $order->get_order_number(), $body['row'][0] );
		foreach ( $body['row'] as $cell ) {
			$this->assertDoesNotMatchRegularExpression( '/^[=+\-@]/', $cell );
		}
		$this->assertStringContainsString( "const KEY = 'k1'", SellAIGo_Sheet::script() );

		$this->answers['/exec'] = array( 302, '', array( 'location' => 'https://accounts.google.com/signin' ) );
		$this->answers['/signin'] = array( 200, '<html>Sign in</html>' );
		$this->assertWPError( ( new SellAIGo_Sheet( new SellAIGo_Logger( $settings ) ) )->test(), 'A script that is not open to this site.' );
	}
}
