<?php
/**
 * The order form: what it charges, what it refuses, and the order it makes.
 *
 * Driven through SellAIGo_Order_Form::place(), the one path an order is made
 * on, with real WooCommerce products, zones and orders.
 *
 * @package SellAIGo
 */

class Test_Order_Form extends WP_UnitTestCase {

	/** @var array<int,array{0:string,1:string}> Codes "sent" by the shop's own SMS plugin. */
	private $texts = array();

	public static function set_up_before_class() {
		parent::set_up_before_class();
		SellAIGo_Install::create_table();
	}

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded.' );
		}
		update_option( 'woocommerce_default_country', 'BD:BD-13' );
		update_option( 'woocommerce_currency', 'BDT' );
		update_option( 'woocommerce_manage_stock', 'yes' );
		update_option( SELLAIGO_OPTION, array( 'active' => 0, 'dup_order_block' => 0 ) );
		$this->choose( array() );
		// Creating the tables commits, so what another suite listed may still be there.
		$GLOBALS['wpdb']->query( 'DELETE FROM ' . SellAIGo_Blocklist::table_name() ); // phpcs:ignore WordPress.DB
		SellAIGo_Blocklist::flush_caches();
		// Any call out of the site in here would be a mistake.
		add_filter( 'pre_http_request', function () {
			return new WP_Error( 'offline', 'no network in tests' );
		} );
	}

	public function tear_down() {
		foreach ( WC_Shipping_Zones::get_zones() as $zone ) {
			WC_Shipping_Zones::delete_zone( $zone['id'] );
		}
		parent::tear_down();
	}

	private function choose( array $choices ) {
		update_option( SellAIGo_Order_Form_Options::OPTION, array_merge( SellAIGo_Order_Form_Options::defaults(), array( 'enabled' => 1, 'language' => 'en' ), $choices ) );
	}

	private function form() {
		$settings = new SellAIGo_Settings();
		$logger   = new SellAIGo_Logger( $settings );
		$api      = new SellAIGo_Api_Client( $settings, $logger );
		return new SellAIGo_Order_Form( new SellAIGo_Order_Builder(), new SellAIGo_Fraud( $settings, $api, $logger ), new SellAIGo_Order_Confirm( $settings, $api, new SellAIGo_Sms( $settings, $api ) ), $logger );
	}

	private function product( $price = 500, $stock = null, $name = 'Attar 6 ml' ) {
		$product = new WC_Product_Simple();
		$product->set_name( $name );
		$product->set_regular_price( $price );
		$product->set_status( 'publish' );
		if ( null !== $stock ) {
			$product->set_manage_stock( true );
			$product->set_stock_quantity( $stock );
		}
		$product->save();
		return $product;
	}

	/** @param string[] $states e.g. BD:BD-13; empty for the whole country. */
	private function zone( $name, array $states, $cost, $free_over = null ) {
		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( $name );
		$zone->set_locations( $states
			? array_map( function ( $code ) { return array( 'code' => $code, 'type' => 'state' ); }, $states )
			: array( array( 'code' => 'BD', 'type' => 'country' ) )
		);
		$zone->save();
		$id = $zone->add_shipping_method( 'flat_rate' );
		update_option( "woocommerce_flat_rate_{$id}_settings", array( 'title' => 'Home delivery', 'tax_status' => 'none', 'cost' => (string) $cost ) );
		if ( null !== $free_over ) {
			$free = $zone->add_shipping_method( 'free_shipping' );
			update_option( "woocommerce_free_shipping_{$free}_settings", array( 'title' => 'Free', 'requires' => 'min_amount', 'min_amount' => (string) $free_over ) );
		}
		WC_Cache_Helper::get_transient_version( 'shipping', true );
	}

	private function input( array $over = array() ) {
		return array_merge(
			array(
				'product_id'   => 0,
				'variation_id' => 0,
				'qty'          => 1,
				'upsell'       => false,
				'rate'         => '',
				'name'         => 'Karim Rahman',
				'phone'        => '01712345678',
				'address'      => 'House 4, Road 7, Dhanmondi, Dhaka',
				'note'         => '',
				'token'        => '',
				'challenge'    => '',
				'code'         => '',
			),
			$over
		);
	}

	private function latest() {
		$orders = wc_get_orders( array( 'limit' => 1, 'orderby' => 'ID', 'order' => 'DESC' ) );
		return $orders ? $orders[0] : null;
	}

	private function count_orders() {
		return count( wc_get_orders( array( 'limit' => -1, 'return' => 'ids', 'status' => 'any' ) ) );
	}

	/* ── The order ───────────────────────────────────────────────────────── */

	public function test_it_makes_an_ordinary_cash_on_delivery_order() {
		$this->zone( 'Dhaka', array( 'BD:BD-13' ), 60 );
		$this->zone( 'Outside', array(), 120 );
		$product = $this->product( 500, 10 );

		$answer = $this->form()->place( $this->input( array( 'product_id' => $product->get_id(), 'qty' => 2, 'note' => 'After 5 pm' ) ) );

		$this->assertIsArray( $answer );
		$this->assertStringContainsString( 'order-received', $answer['redirect'] );
		$order = $this->latest();
		$this->assertSame( 'cod', $order->get_payment_method() );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame( 'sellaigo_form', $order->get_created_via() );
		$this->assertSame( 'Karim Rahman', $order->get_billing_first_name() );
		$this->assertSame( '01712345678', $order->get_billing_phone() );
		$this->assertSame( 'BD-13', $order->get_shipping_state() );
		$this->assertSame( 'After 5 pm', $order->get_customer_note() );
		$this->assertEquals( 60, $order->get_shipping_total() );
		$this->assertEquals( 1060, $order->get_total() );
		$this->assertSame( 8, wc_get_product( $product->get_id() )->get_stock_quantity(), 'Stock goes down as it does for any order.' );
	}

	public function test_the_delivery_charge_follows_the_district_in_the_address() {
		$this->zone( 'Dhaka', array( 'BD:BD-13' ), 60 );
		$this->zone( 'Outside', array(), 120 );
		$product = $this->product();
		$this->form()->place( $this->input( array( 'product_id' => $product->get_id(), 'address' => 'ঢাকা রোড, যশোর সদর, যশোর' ) ) );
		$this->assertSame( 'BD-22', $this->latest()->get_shipping_state() );
		$this->assertEquals( 120, $this->latest()->get_shipping_total() );
	}

	public function test_it_asks_for_the_area_only_when_no_zone_answers() {
		$this->zone( 'Dhaka', array( 'BD:BD-13' ), 60 );
		$this->zone( 'Chattogram', array( 'BD:BD-10' ), 130 );
		$product = $this->product();
		$input   = $this->input( array( 'product_id' => $product->get_id(), 'address' => 'House 4, Mirpur 10' ) );

		$answer = $this->form()->place( $input );
		$this->assertWPError( $answer );
		$this->assertSame( 'rate', $answer->get_error_code() );

		$priced = ( new SellAIGo_Order_Builder() )->price( $input );
		$this->assertCount( 2, $priced['delivery']['rates'] );
		$answer = $this->form()->place( array_merge( $input, array( 'rate' => array_keys( $priced['delivery']['rates'] )[0] ) ) );
		$this->assertIsArray( $answer );
		$this->assertEquals( 60, $this->latest()->get_shipping_total() );
	}

	/** "Free over" reads the ordinary cart, which is empty here. */
	public function test_free_delivery_over_an_amount_counts_this_order() {
		$this->zone( 'Bangladesh', array(), 100, 1000 );
		$product = $this->product( 500 );
		$builder = new SellAIGo_Order_Builder();
		$one     = $builder->price( $this->input( array( 'product_id' => $product->get_id() ) ) );
		$two     = $builder->price( $this->input( array( 'product_id' => $product->get_id(), 'qty' => 2 ) ) );
		$this->assertEquals( 600, $one['total'] );
		$this->assertEquals( 1000, $two['total'] );
	}

	public function test_the_ordinary_cart_is_left_alone() {
		$product = $this->product();
		WC()->initialize_cart();
		WC()->cart->add_to_cart( $this->product( 90, null, 'Other' )->get_id() );
		$this->form()->place( $this->input( array( 'product_id' => $product->get_id() ) ) );
		$this->assertCount( 1, WC()->cart->get_cart() );
		WC()->cart->empty_cart();
	}

	public function test_the_same_token_gets_the_same_order() {
		$product = $this->product();
		$input   = $this->input( array( 'product_id' => $product->get_id(), 'token' => 'abc123' ) );
		$first   = $this->form()->place( $input );
		$before  = $this->count_orders();
		$this->assertEquals( $first, $this->form()->place( $input ) );
		$this->assertSame( $before, $this->count_orders() );
	}

	/* ── What it refuses ─────────────────────────────────────────────────── */

	public function test_it_never_sells_what_is_not_there() {
		$product = $this->product( 500, 1 );
		$answer  = $this->form()->place( $this->input( array( 'product_id' => $product->get_id(), 'qty' => 2 ) ) );
		$this->assertSame( 'quantity', $answer->get_error_code() );

		$draft = $this->product();
		$draft->set_status( 'draft' );
		$draft->save();
		$answer = $this->form()->place( $this->input( array( 'product_id' => $draft->get_id() ) ) );
		$this->assertSame( 'product', $answer->get_error_code() );
	}

	public function test_a_variation_must_belong_to_the_product() {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Attar' );
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'size' );
		$attribute->set_options( array( '3 ml', '6 ml' ) );
		$attribute->set_variation( true );
		$parent->set_attributes( array( $attribute ) );
		$parent->set_status( 'publish' );
		$parent->save();
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_attributes( array( 'size' => '6 ml' ) );
		$variation->set_regular_price( 700 );
		$variation->save();
		$other = $this->product();

		$form = $this->form();
		$this->assertSame( 'variation', $form->place( $this->input( array( 'product_id' => $parent->get_id() ) ) )->get_error_code() );
		$this->assertSame( 'variation', $form->place( $this->input( array( 'product_id' => $parent->get_id(), 'variation_id' => $other->get_id() ) ) )->get_error_code() );
		$this->assertIsArray( $form->place( $this->input( array( 'product_id' => $parent->get_id(), 'variation_id' => $variation->get_id() ) ) ) );
		$this->assertEquals( 700, $this->latest()->get_total() );
	}

	public function test_the_shops_own_block_list_and_repeat_guard_hold() {
		$product = $this->product();
		SellAIGo_Blocklist::add( 'phone', '01812345678', 'block' );
		$answer = $this->form()->place( $this->input( array( 'product_id' => $product->get_id(), 'phone' => '01812345678' ) ) );
		$this->assertWPError( $answer );
		$this->assertNotSame( '', $answer->get_error_message() );

		update_option( SELLAIGO_OPTION, array( 'active' => 0, 'dup_order_block' => 1, 'dup_order_window_hours' => 24 ) );
		$input = $this->input( array( 'product_id' => $product->get_id(), 'phone' => '01912345678' ) );
		$this->assertIsArray( $this->form()->place( $input ) );
		$this->assertWPError( $this->form()->place( $input ), 'A second order from the same number inside the window.' );
	}

	public function test_limits_hold() {
		$this->choose( array( 'max_qty' => 3, 'min_total' => 900 ) );
		$product = $this->product( 500 );
		$form    = $this->form();
		$this->assertSame( 'quantity', $form->place( $this->input( array( 'product_id' => $product->get_id(), 'qty' => 4 ) ) )->get_error_code() );
		$this->assertSame( 'quantity', $form->place( $this->input( array( 'product_id' => $product->get_id() ) ) )->get_error_code() );
		$this->assertIsArray( $form->place( $this->input( array( 'product_id' => $product->get_id(), 'qty' => 2 ) ) ) );
	}

	/** @dataProvider numbers */
	public function test_numbers_are_read_as_people_type_them( $typed, $expected ) {
		$this->assertSame( $expected, SellAIGo_Order_Form::phone( $typed ) );
	}

	public function numbers() {
		return array(
			array( '01712345678', '01712345678' ),
			array( '+880 1712-345678', '01712345678' ),
			array( '০১৭১২৩৪৫৬৭৮', '01712345678' ),
			array( '0171234567', '' ),
			array( '01212345678', '' ),
			array( 'karim', '' ),
		);
	}

	/* ── Offers ──────────────────────────────────────────────────────────── */

	public function test_a_quantity_offer_lowers_the_order_and_can_free_the_delivery() {
		$this->zone( 'Bangladesh', array(), 100 );
		$this->choose( array( 'tiers' => SellAIGo_Order_Form_Options::clean_tiers( array(
			array( 'qty' => 3, 'type' => 'fixed', 'value' => 300, 'free_delivery' => 1 ),
			array( 'qty' => 2, 'type' => 'percent', 'value' => 10 ),
			array( 'qty' => 1, 'type' => 'percent', 'value' => 50 ),
		) ) ) );
		$product = $this->product( 500 );
		$builder = new SellAIGo_Order_Builder();
		$total   = function ( $qty ) use ( $builder, $product ) {
			return $builder->price( $this->input( array( 'product_id' => $product->get_id(), 'qty' => $qty ) ) )['total'];
		};
		$this->assertEquals( 600, $total( 1 ), 'An "offer" on one piece is a price, not an offer.' );
		$this->assertEquals( 1000, $total( 2 ) );
		$this->assertEquals( 1200, $total( 3 ) );

		$this->form()->place( $this->input( array( 'product_id' => $product->get_id(), 'qty' => 3 ) ) );
		$this->assertEquals( 1200, $this->latest()->get_total() );
		$this->assertEquals( 300, $this->latest()->get_total_discount() );

		update_post_meta( $product->get_id(), SellAIGo_Offers::META, array( 'offers' => SellAIGo_Offers::NONE ) );
		$this->assertEquals( 1100, $total( 2 ), 'A product can stay out of the offers.' );
	}

	public function test_the_add_on_is_priced_by_the_shop() {
		$extra = $this->product( 200, 1, 'Gift box' );
		$this->choose( array( 'upsell_id' => $extra->get_id(), 'upsell_percent' => 25 ) );
		$product = $this->product( 500 );
		$this->form()->place( $this->input( array( 'product_id' => $product->get_id(), 'upsell' => true ) ) );
		$this->assertEquals( 650, $this->latest()->get_total() );
		$this->assertCount( 2, $this->latest()->get_items() );
		$this->assertNull( SellAIGo_Offers::upsell( wc_get_product( $product->get_id() ) ), 'Sold out: no longer offered.' );
	}

	/* ── A code before the order ─────────────────────────────────────────── */

	public function test_without_an_sms_sender_the_order_goes_on() {
		$this->choose( array( 'confirm' => 'code' ) );
		$this->assertArrayHasKey( 'redirect', $this->form()->place( $this->input( array( 'product_id' => $this->product()->get_id() ) ) ) );
	}

	public function test_a_code_is_asked_for_and_works_once() {
		$this->choose( array( 'confirm' => 'code' ) );
		add_filter( 'sellaigo_send_sms', function ( $sent, $phone, $text ) {
			$this->texts[] = array( $phone, $text );
			return true;
		}, 10, 3 );
		$product = $this->product();
		$input   = $this->input( array( 'product_id' => $product->get_id(), 'phone' => '01512345678' ) );
		$before  = $this->count_orders();

		$answer = $this->form()->place( $input );
		$this->assertArrayHasKey( 'challenge', $answer );
		$this->assertStringNotContainsString( '01512345678', $answer['text'] );
		$this->assertSame( $before, $this->count_orders(), 'Nothing is made before the code.' );
		preg_match( '/\d{6}/', $this->texts[0][1], $code );

		$wrong = $this->form()->place( array_merge( $input, array( 'challenge' => $answer['challenge'], 'code' => '000000' ) ) );
		$this->assertSame( 'code', $wrong->get_error_code() );
		$other = $this->form()->place( array_merge( $input, array( 'phone' => '01612345678', 'challenge' => $answer['challenge'], 'code' => $code[0] ) ) );
		$this->assertSame( 'code', $other->get_error_code(), 'A code belongs to the number it was sent to.' );

		$right = array_merge( $input, array( 'challenge' => $answer['challenge'], 'code' => $code[0] ) );
		$this->assertArrayHasKey( 'redirect', $this->form()->place( $right ) );
		$this->assertSame( 'code', $this->form()->place( $right )->get_error_code(), 'Used up.' );
	}

	/**
	 * A shop connected to SellAIGo, which answers as told.
	 *
	 * @param array $answers Path ending => status and body; filled as the test goes on.
	 * @param array $calls   Path ending => bodies received.
	 */
	private function connect( array &$answers, array &$calls ) {
		update_option( SELLAIGO_OPTION, array( 'active' => 1, 'dup_order_block' => 0, 'api_base' => 'https://api.example.test', 'sid' => 's1', 'client_id' => 'c', 'client_secret' => 's' ) );
		set_transient( SELLAIGO_TOKEN_TRANSIENT, 'wat_test', 3600 );
		SellAIGo_Sms::forget();
		add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$answers, &$calls ) {
			$path = preg_replace( '#^.*/api/v1#', '', (string) wp_parse_url( $url, PHP_URL_PATH ) );
			if ( ! isset( $answers[ $path ] ) ) {
				return $pre;
			}
			$calls[ $path ][] = isset( $args['body'] ) ? json_decode( $args['body'], true ) : null;
			return array( 'response' => array( 'code' => $answers[ $path ][0], 'message' => '' ), 'headers' => array(), 'body' => wp_json_encode( $answers[ $path ][1] ) );
		}, 20, 3 );
	}

	public function test_sellaigo_sends_and_checks_the_code_where_the_site_has_no_sms_plugin() {
		$this->choose( array( 'confirm' => 'code' ) );
		$calls   = array();
		$answers = array(
			'/connect/sms'               => array( 200, array( 'configured' => true ) ),
			'/connect/order-codes'       => array( 200, array( 'sent' => true ) ),
			'/connect/order-codes/check' => array( 200, array( 'correct' => false, 'message' => 'No.' ) ),
		);
		$this->connect( $answers, $calls );
		$input  = $this->input( array( 'product_id' => $this->product()->get_id(), 'phone' => '01512345678' ) );
		$before = $this->count_orders();

		$asked = $this->form()->place( $input );
		$this->assertArrayHasKey( 'challenge', $asked );
		$this->assertSame( array( 'externalSource' => 'woocommerce', 'phone' => '01512345678', 'language' => 'en' ), $calls['/connect/order-codes'][0] );

		$typed = array_merge( $input, array( 'challenge' => $asked['challenge'], 'code' => '123456' ) );
		$this->assertSame( 'code', $this->form()->place( $typed )->get_error_code() );
		$this->assertSame( 'code', $this->form()->place( array_merge( $typed, array( 'code' => '12' ) ) )->get_error_code() );
		$this->assertCount( 1, $calls['/connect/order-codes/check'], 'Half a code is not worth a try.' );
		$this->assertSame( $before, $this->count_orders(), 'Nothing is made before the code.' );

		// A refusal there is not a way past the code.
		$answers['/connect/order-codes/check'] = array( 429, array( 'message' => 'Slow down.' ) );
		$this->assertSame( 'code', $this->form()->place( $typed )->get_error_code() );

		$answers['/connect/order-codes/check'] = array( 200, array( 'correct' => true ) );
		$this->assertArrayHasKey( 'redirect', $this->form()->place( $typed ) );
		$this->assertSame( '123456', end( $calls['/connect/order-codes/check'] )['code'] );
		$this->assertSame( 'code', $this->form()->place( $typed )->get_error_code(), 'Used up.' );
	}

	/** Only a number that has had its share is held back; a shop that cannot send never loses a sale. */
	public function test_a_code_sellaigo_cannot_send_or_check_never_costs_the_order() {
		$this->choose( array( 'confirm' => 'code' ) );
		$calls   = array();
		$answers = array( '/connect/sms' => array( 200, array( 'configured' => false ) ) );
		$this->connect( $answers, $calls );
		$place = function ( $last, array $more = array() ) {
			return $this->form()->place( $this->input( $more + array( 'product_id' => $this->product()->get_id(), 'phone' => '0161234567' . $last ) ) );
		};
		$this->assertArrayHasKey( 'redirect', $place( 0 ) );
		$this->assertArrayNotHasKey( '/connect/order-codes', $calls, 'No SMS account: nothing is asked of SellAIGo.' );

		$answers['/connect/sms'] = array( 200, array( 'configured' => true ) );
		SellAIGo_Sms::forget();
		foreach ( array( array( 200, array( 'sent' => false, 'reason' => 'not_sent', 'message' => 'x' ) ), array( 404, array( 'message' => 'x' ) ), array( 500, array() ) ) as $i => $answer ) {
			$answers['/connect/order-codes'] = $answer;
			$this->assertArrayHasKey( 'redirect', $place( $i + 1 ) );
		}
		foreach ( array( 'wait', 'too_many' ) as $reason ) {
			$answers['/connect/order-codes'] = array( 200, array( 'sent' => false, 'reason' => $reason, 'message' => 'Wait a minute.' ) );
			$this->assertSame( 'Wait a minute.', $place( 5 )->get_error_message() );
		}
		$answers['/connect/order-codes']       = array( 200, array( 'sent' => true ) );
		$answers['/connect/order-codes/check'] = array( 503, array( 'message' => 'x' ) );
		$asked = $place( 6 );
		$this->assertArrayHasKey( 'redirect', $place( 6, array( 'challenge' => $asked['challenge'], 'code' => '123456' ) ) );
	}

	/**
	 * Confirmation is the merchant's choice. Until it is made the form carries no
	 * trace of it, even where the site could send an SMS, and nothing is sent.
	 */
	public function test_confirmation_is_off_and_absent_until_it_is_chosen() {
		$this->assertSame( 'off', SellAIGo_Order_Form_Options::defaults()['confirm'] );
		$this->assertSame( 0, SellAIGo_Parcel_Options::defaults()['sms_placed'] );
		add_filter( 'sellaigo_send_sms', function ( $sent, $phone, $text ) {
			$this->texts[] = array( $phone, $text );
			return true;
		}, 10, 3 );
		$product = $this->product();
		$draw    = function () use ( $product ) {
			wp_dequeue_script( 'sellaigo-order-form' );
			wp_deregister_script( 'sellaigo-order-form' );
			$html = $this->form()->shortcode( array( 'product' => $product->get_id() ) );
			return $html . wp_scripts()->get_data( 'sellaigo-order-form', 'data' );
		};
		$traces  = '/one-time-code|codestep|codetext|codeButton|name="code"|sms/i';

		foreach ( array( 'en', 'bn' ) as $language ) {
			$this->choose( array( 'language' => $language ) );
			$this->assertDoesNotMatchRegularExpression( $traces, $draw() );
			$this->assertStringNotContainsString( SellAIGo_Order_Form_Options::text( 'code' ), wp_strip_all_tags( $draw() ) );
		}
		$this->assertArrayHasKey( 'redirect', $this->form()->place( $this->input( array( 'product_id' => $product->get_id() ) ) ) );
		$this->assertSame( array(), $this->texts );
		// Nor does a connected shop, with an SMS account there, ask SellAIGo for anything.
		$calls   = array();
		$answers = array_fill_keys( array( '/connect/sms', '/connect/order-codes' ), array( 200, array( 'configured' => true, 'sent' => true ) ) );
		$this->connect( $answers, $calls );
		$this->assertArrayHasKey( 'redirect', $this->form()->place( $this->input( array( 'product_id' => $product->get_id(), 'phone' => '01912345678' ) ) ) );
		$this->assertSame( array(), $calls );
		$id = $this->latest()->get_id();
		$this->assertFalse( as_has_scheduled_action( SellAIGo_Order_Confirm::ASK_ACTION, array( $id, 1 ) ) );
		$this->assertFalse( as_has_scheduled_action( SellAIGo_Sms::PLACED_ACTION, array( $id, 1 ) ) );

		// Chosen, the box still comes only with the answer that a code was sent.
		$this->choose( array( 'confirm' => 'code' ) );
		$this->assertDoesNotMatchRegularExpression( $traces, $draw() );
		$answer = $this->form()->place( $this->input( array( 'product_id' => $product->get_id(), 'phone' => '01412345678' ) ) );
		$this->assertSame( array( 'challenge', 'label', 'button', 'text' ), array_keys( $answer ) );
		$this->assertCount( 1, $this->texts );
	}

	/** Asking for too many codes must not become the way around them. */
	public function test_running_out_of_codes_does_not_let_the_order_through() {
		$this->choose( array( 'confirm' => 'code' ) );
		add_filter( 'sellaigo_send_sms', '__return_true' );
		$input = $this->input( array( 'product_id' => $this->product()->get_id(), 'phone' => '01312345678' ) );
		for ( $i = 0; $i < SellAIGo_Order_Confirm::CODES_PER_HOUR; $i++ ) {
			$this->assertArrayHasKey( 'challenge', $this->form()->place( $input ) );
		}
		$this->assertWPError( $this->form()->place( $input ) );
	}

	/* ── On the page ─────────────────────────────────────────────────────── */

	public function test_the_form_asks_for_four_things_and_draws_once() {
		$product = $this->product();
		$form    = $this->form();
		$html    = $form->shortcode( array( 'product' => $product->get_id() ) );
		preg_match_all( '/<(?:input|textarea|select)[^>]*\sname="([^"]+)"/', $html, $found );
		$this->assertSame( array( 'product_id', 'qty', 'name', 'phone', 'address', 'note', 'website' ), $found[1] );
		$this->assertSame( '', $form->shortcode( array( 'product' => $product->get_id() ) ) );

		$this->choose( array( 'enabled' => 0 ) );
		$this->assertSame( '', $this->form()->shortcode( array( 'product' => $product->get_id() ) ) );
	}

	public function test_bangla_covers_every_sentence() {
		$read = function ( $name ) {
			$method = new ReflectionMethod( 'SellAIGo_Order_Form_Options', $name );
			$method->setAccessible( true );
			return $method->invoke( null );
		};
		$english = $read( 'english' );
		$bangla  = $read( 'bangla' );
		$this->assertSame( array_keys( $english ), array_keys( $bangla ) );
		foreach ( $english as $key => $text ) {
			preg_match_all( '/%(?:\d\$)?[ds]/', $text, $a );
			preg_match_all( '/%(?:\d\$)?[ds]/', $bangla[ $key ], $b );
			$this->assertSame( $a[0], $b[0], $key );
		}
	}

	public function test_every_district_is_read_in_both_languages() {
		$states = WC()->countries->get_states( 'BD' );
		$this->assertSame( array(), array_diff( array_keys( $states ), array_keys( SellAIGo_Districts::NAMES ) ) );
		foreach ( SellAIGo_Districts::NAMES as $code => $names ) {
			foreach ( $names as $name ) {
				$this->assertSame( $code, SellAIGo_Districts::from_address( 'House 7, ' . $name ), $name );
			}
			$this->assertSame( $code, SellAIGo_Districts::from_address( $states[ $code ] ), $states[ $code ] );
		}
		$this->assertSame( '', SellAIGo_Districts::from_address( 'House 7, Road 3' ) );
	}

	public function test_saved_choices_are_cleaned() {
		$clean = SellAIGo_Order_Form_Options::sanitize( array(
			'enabled'        => '1',
			'placement'      => 'everywhere',
			'accent'         => 'red;}body{display:none',
			'title'          => '<b>Order</b>',
			'upsell_percent' => '400',
			'confirm'        => 'code',
		) );
		$this->assertSame( array_keys( SellAIGo_Order_Form_Options::defaults() ), array_keys( $clean ) );
		$this->assertSame( 'inline', $clean['placement'] );
		$this->assertSame( '#1d2327', $clean['accent'] );
		$this->assertSame( 'Order', $clean['title'] );
		$this->assertEquals( 100, $clean['upsell_percent'] );
	}
}
