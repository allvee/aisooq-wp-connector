<?php
/**
 * What the shortcodes print, and that nothing hostile survives.
 *
 * @package SellAIGo
 */

require_once __DIR__ . '/content-testcase.php';

class Test_Content_Render extends SellAIGo_Content_TestCase {

	private function fields( array $fields ) {
		$this->answers( 200, array( 'fields' => $fields ) );
		return $this->entry();
	}

	public function test_an_entry_renders_through_the_shortcode() {
		$this->content();
		$this->answers( 200, array( 'fields' => array( 'question' => 'ডেলিভারি কবে?', 'answer' => "Two days.\nReally." ) ) );
		$html = do_shortcode( '[sellaigo_content type="faq" handle="shipping"]' );

		$this->assertStringContainsString( 'sellaigo-content-entry sellaigo-type-faq', $html );
		$this->assertStringContainsString( 'sellaigo-field-question">ডেলিভারি কবে?', $html );
		$this->assertStringContainsString( '<p>Two days.<br />', $html );
	}

	public function test_a_list_renders_every_item_and_nothing_when_empty() {
		$this->content();
		$this->answers(
			200,
			array(
				'items' => array(
					array( 'fields' => array( 'question' => 'One' ) ),
					array( 'fields' => array( 'question' => 'Two' ) ),
				),
			)
		);
		$html = do_shortcode( '[sellaigo_content_list type="faq"]' );
		$this->assertSame( 2, substr_count( $html, 'class="sellaigo-item"' ) );

		$this->answers( 200, array( 'items' => array() ) );
		$this->assertSame( '', do_shortcode( '[sellaigo_content_list type="faq" take="3"]' ) );
	}

	public function test_fields_picks_and_orders() {
		$this->answers( 200, array( 'fields' => array( 'a' => 'first', 'b' => 'second', 'c' => 'third' ) ) );
		$html = $this->entry( array( 'fields' => 'c,a' ) );
		$this->assertStringNotContainsString( 'second', $html );
		$this->assertLessThan( strpos( $html, 'first' ), strpos( $html, 'third' ) );
		$this->assertStringContainsString( 'fields=c%2Ca', $this->last_url() );
	}

	public function test_plain_text_is_escaped() {
		$html = $this->fields( array( 'title' => '<script>alert(1)</script>', 'note' => "a\n<img src=x onerror=alert(1)>" ) );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}

	public function test_rich_text_is_filtered_again() {
		$html = $this->fields(
			array(
				'body' => array(
					'doc'  => array(),
					'html' => '<p>ok</p><script>alert(1)</script><img src="x" onerror="alert(1)"><a href="javascript:alert(1)">go</a>',
				),
			)
		);
		$this->assertStringContainsString( '<p>ok</p>', $html );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( 'onerror', $html );
		$this->assertStringNotContainsString( 'javascript:', $html );
	}

	public function test_remote_text_cannot_run_a_shortcode() {
		$html = $this->fields( array( 'title' => '[gallery ids="1"]' ) );
		$this->assertStringNotContainsString( '[gallery', $html );
		$this->assertStringContainsString( '&#91;gallery', $html );
	}

	public function test_only_https_pictures_are_shown_and_attributes_are_escaped() {
		$picture = array( 'kind' => 'image', 'url' => 'https://cdn.example.test/a.webp', 'alt' => '" onload="alert(1)', 'width' => 10, 'height' => '"><b>' );
		$html    = $this->fields( array( 'photo' => $picture ) );
		$this->assertStringContainsString( 'src="https://cdn.example.test/a.webp"', $html );
		$this->assertStringContainsString( 'width="10"', $html );
		$this->assertStringContainsString( 'loading="lazy"', $html );
		$this->assertStringNotContainsString( '" onload=', $html );
		$this->assertStringNotContainsString( '<b>', $html );
	}

	public function test_an_insecure_picture_is_dropped() {
		foreach ( array( 'http://cdn.example.test/a.webp', 'javascript:alert(1)', 'data:image/svg+xml,<svg>' ) as $url ) {
			$this->configure( array( 'storefront_token' => $url ) );
			$this->assertSame( '', $this->fields( array( 'photo' => array( 'kind' => 'image', 'url' => $url ) ) ) );
		}
	}

	public function test_unknown_shapes_are_skipped_and_lists_and_scalars_shown() {
		$html = $this->fields(
			array(
				'author' => array( 'kind' => 'entry', 'id' => 31 ),
				'video'  => array( 'kind' => 'video', 'url' => 'https://cdn.example.test/v.mp4' ),
				'json'   => array( 'secretish' => 'hidden-value' ),
				'blocks' => array( array( 'blockType' => 'x', 'fields' => array( 'a' => 'nested-value' ) ) ),
				'deep'   => array( array( 'too-deep' ) ),
				'tags'   => array( 'red', '<i>blue</i>' ),
				'stock'  => false,
				'count'  => 4,
				'link'   => 'https://example.test/?a=1&b="2"',
			)
		);
		$this->assertStringNotContainsString( 'sellaigo-field-author', $html );
		$this->assertStringNotContainsString( 'sellaigo-field-video', $html );
		$this->assertStringNotContainsString( 'hidden-value', $html );
		$this->assertStringNotContainsString( 'nested-value', $html );
		$this->assertStringNotContainsString( 'too-deep', $html );
		$this->assertStringContainsString( '<li>red</li><li>&lt;i&gt;blue&lt;/i&gt;</li>', $html );
		$this->assertStringContainsString( 'sellaigo-field-stock">No<', $html );
		$this->assertStringContainsString( 'sellaigo-field-count">4<', $html );
		$this->assertStringContainsString( '<a href="https://example.test/?a=1&#038;b=2">', $html );
	}

	public function test_hostile_field_keys_do_not_break_out_of_the_class() {
		$html = $this->fields( array( 'a"><script>' => 'x' ) );
		$this->assertStringNotContainsString( '<script', $html );
	}

	public function test_the_filter_sees_the_sanitised_output() {
		add_filter( 'sellaigo_content_html', function ( $html, $entry, $atts ) {
			return $atts['type'] . ':' . strlen( $html ) . ':' . $entry['fields']['title'];
		}, 10, 3 );
		$this->assertStringStartsWith( 'faq:', $this->entry() );
	}

	public function test_a_theme_template_takes_over() {
		$dir = get_temp_dir() . 'sellaigo-theme-' . wp_generate_password( 8, false );
		wp_mkdir_p( $dir . '/sellaigo' );
		file_put_contents( $dir . '/sellaigo/content-entry.php', '<?php echo "THEME:" . esc_html( $args["entry"]["fields"]["title"] );' );
		file_put_contents( $dir . '/sellaigo/content-list.php', '<?php echo "LIST:" . count( $args["list"]["items"] );' );
		$swap = function () use ( $dir ) {
			return $dir;
		};
		add_filter( 'stylesheet_directory', $swap );
		add_filter( 'template_directory', $swap );
		// locate_template() reads these globals, not the filters, from WP 6.4.
		$before = array( $GLOBALS['wp_stylesheet_path'] ?? null, $GLOBALS['wp_template_path'] ?? null );
		$GLOBALS['wp_stylesheet_path'] = $dir;
		$GLOBALS['wp_template_path']   = $dir;

		$entry = $this->entry();
		$this->answers( 200, array( 'items' => array( array(), array() ) ) );
		$list = $this->content()->list_shortcode( array( 'type' => 'faq' ) );

		list( $GLOBALS['wp_stylesheet_path'], $GLOBALS['wp_template_path'] ) = $before;
		$this->assertSame( 'THEME:Hello', $entry );
		$this->assertSame( 'LIST:2', $list );
	}

	public function test_only_an_editor_is_told_why_nothing_shows() {
		foreach ( array( 404, 401, 403, 500 ) as $code ) {
			$this->configure( array( 'storefront_token' => 'n' . $code ) );
			delete_transient( $this->down_key() );
			$this->answers( $code );
			$this->assertSame( '', $this->entry(), "visitor, HTTP {$code}" );
		}
		$this->as_editor();
		$this->configure( array( 'storefront_token' => 'editor' ) );
		delete_transient( $this->down_key() );
		$this->answers( 401 );
		$html = $this->entry();
		$this->assertStringStartsWith( '<!-- SellAIGo content:', $html );
		$this->assertStringContainsString( 'storefront token', $html );
	}

	private function down_key() {
		$m = new ReflectionMethod( 'SellAIGo_Content_Cache', 'down_key' );
		$m->setAccessible( true );
		return $m->invoke( $this->cache() );
	}

	public function test_a_collection_without_a_handle_is_not_an_entry() {
		$this->answers( 200, array( 'items' => array() ) );
		$this->assertSame( '', $this->content()->entry_shortcode( array( 'type' => 'faq' ) ) );
		$this->assertStringEndsWith( '/api/v1/content/faq?locale=en', $this->last_url() );
	}
}
