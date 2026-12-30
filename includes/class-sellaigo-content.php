<?php
/**
 * Shortcodes that show the platform's headless-CMS content on WordPress pages:
 *
 *   [sellaigo_content type="faq" handle="shipping" fields="question,answer" locale="bn" market="12"]
 *   [sellaigo_content_list type="faq" take="10" sort="position:asc" filter="topic=delivery"]
 *
 * Everything the platform sends is treated as untrusted and escaped here. An
 * attribute that does not pass its rule renders nothing and sends nothing.
 *
 * The delivery API answers values without field types, so the shape of a value
 * decides how it is shown. References, JSON objects, components, blocks, videos
 * and files are skipped.
 *
 * @package SellAIGo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SellAIGo_Content {

	const CLEAR_ACTION = 'sellaigo_clear_content';

	/** Most conditions one `filter` may carry (the platform's own limit). */
	const MAX_FILTERS = 10;

	/** @var SellAIGo_Content_Cache */
	private $cache;

	public function __construct( SellAIGo_Content_Cache $cache ) {
		$this->cache = $cache;
	}

	public function register() {
		$this->cache->register();
		add_shortcode( 'sellaigo_content', array( $this, 'entry_shortcode' ) );
		add_shortcode( 'sellaigo_content_list', array( $this, 'list_shortcode' ) );
		// The names from before 3.0, still on published pages.
		add_shortcode( 'aisooq_content', array( $this, 'entry_shortcode' ) );
		add_shortcode( 'aisooq_content_list', array( $this, 'list_shortcode' ) );
		add_action( 'admin_post_' . self::CLEAR_ACTION, array( $this, 'handle_clear' ) );
		add_action( 'admin_notices', array( $this, 'cleared_notice' ) );
	}

	/* ── Shortcodes ─────────────────────────────────────────────────────── */

	public function entry_shortcode( $atts ) {
		$atts  = shortcode_atts(
			array(
				'type'   => '',
				'handle' => '',
				'fields' => '',
				'locale' => '',
				'market' => '',
			),
			(array) $atts,
			'sellaigo_content'
		);
		$query = $this->common_query( $atts );
		$path  = $this->path( $atts['type'], $atts['handle'] );
		if ( null === $query || null === $path ) {
			return $this->editor_note( __( 'A shortcode attribute is not valid.', 'sellaigo-for-woocommerce' ) );
		}

		$res = $this->cache->get( $path, $query );
		if ( ! isset( $res['body'] ) ) {
			return $this->failure_note( $res['reason'] );
		}
		$entry = $res['body'];
		if ( ! isset( $entry['fields'] ) || ! is_array( $entry['fields'] ) ) {
			return $this->editor_note( __( 'This type is a collection: give the shortcode a handle, or use the list shortcode.', 'sellaigo-for-woocommerce' ) );
		}

		$template = $this->template( 'sellaigo/content-entry.php', array( 'entry' => $entry, 'atts' => $atts ) );
		if ( null !== $template ) {
			return $template;
		}

		$inner = $this->render_fields( $entry['fields'], $atts['fields'] );
		$html  = '' === $inner ? '' : '<div class="sellaigo-content sellaigo-content-entry sellaigo-type-' . esc_attr( sanitize_html_class( $atts['type'] ) ) . '">' . $inner . '</div>';
		$html = apply_filters( 'sellaigo_content_html', $html, $entry, $atts );
		return (string) SellAIGo_Compat::old_filter( 'content_html', $html, $entry, $atts );
	}

	public function list_shortcode( $atts ) {
		$atts  = shortcode_atts(
			array(
				'type'   => '',
				'take'   => '10',
				'sort'   => '',
				'filter' => '',
				'fields' => '',
				'locale' => '',
				'market' => '',
			),
			(array) $atts,
			'sellaigo_content_list'
		);
		$query = $this->common_query( $atts );
		$path  = $this->path( $atts['type'], '' );
		$extra = $this->list_query( $atts );
		if ( null === $query || null === $path || null === $extra ) {
			return $this->editor_note( __( 'A shortcode attribute is not valid.', 'sellaigo-for-woocommerce' ) );
		}

		$res = $this->cache->get( $path, $query + $extra );
		if ( ! isset( $res['body'] ) ) {
			return $this->failure_note( $res['reason'] );
		}
		$list = $res['body'];
		if ( ! isset( $list['items'] ) || ! is_array( $list['items'] ) ) {
			return $this->editor_note( __( 'This type holds one entry: use the single entry shortcode.', 'sellaigo-for-woocommerce' ) );
		}

		$template = $this->template( 'sellaigo/content-list.php', array( 'list' => $list, 'atts' => $atts ) );
		if ( null !== $template ) {
			return $template;
		}

		$items = '';
		foreach ( $list['items'] as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['fields'] ) || ! is_array( $item['fields'] ) ) {
				continue;
			}
			$inner = $this->render_fields( $item['fields'], $atts['fields'] );
			if ( '' !== $inner ) {
				$items .= '<div class="sellaigo-item">' . $inner . '</div>';
			}
		}
		$html = '' === $items ? '' : '<div class="sellaigo-content sellaigo-content-list sellaigo-type-' . esc_attr( sanitize_html_class( $atts['type'] ) ) . '">' . $items . '</div>';
		$html = apply_filters( 'sellaigo_content_html', $html, $list, $atts );
		return (string) SellAIGo_Compat::old_filter( 'content_html', $html, $list, $atts );
	}

	/* ── Attribute rules ────────────────────────────────────────────────── */

	/** @return string|null Null when the type or handle is not acceptable. */
	private function path( $type, $handle ) {
		$type   = (string) $type;
		$handle = trim( (string) $handle );
		if ( ! preg_match( '/^[a-z][a-z0-9_-]{0,63}$/D', $type ) ) {
			return null;
		}
		if ( '' === $handle ) {
			return '/content/' . $type;
		}
		if ( '.' === $handle || '..' === $handle || strlen( $handle ) > 480 || preg_match( '/[\x00-\x1f\/\\\\]/', $handle ) ) {
			return null;
		}
		return '/content/' . $type . '/' . rawurlencode( $handle );
	}

	/** `fields`, `locale` and `market`, shared by both shortcodes. */
	private function common_query( array $atts ) {
		$query  = array();
		$fields = str_replace( ' ', '', (string) $atts['fields'] );
		if ( '' !== $fields ) {
			if ( ! preg_match( '/^[a-zA-Z0-9_,]{1,500}$/D', $fields ) ) {
				return null;
			}
			$query['fields'] = $fields;
		}

		$locale = (string) $atts['locale'];
		if ( '' === $locale ) {
			// bn_BD → bn. A locale that does not fit is left out: the store's own.
			$locale = strtolower( strtok( (string) determine_locale(), '_' ) );
			if ( preg_match( '/^[a-z]{2,3}$/D', $locale ) ) {
				$query['locale'] = $locale;
			}
		} elseif ( preg_match( '/^[a-z]{2,3}(-[A-Za-z]{2,4})?$/D', $locale ) ) {
			$query['locale'] = $locale;
		} else {
			return null;
		}

		$market = (string) $atts['market'];
		if ( '' !== $market ) {
			// The platform refuses "03", so a leading zero is refused here too.
			if ( ! preg_match( '/^[1-9][0-9]{0,9}$/D', $market ) ) {
				return null;
			}
			$query['market'] = $market;
		}
		return $query;
	}

	/** `take`, `sort` and `filter`. */
	private function list_query( array $atts ) {
		$take = '' === (string) $atts['take'] ? '10' : (string) $atts['take'];
		if ( ! preg_match( '/^[0-9]{1,2}$/D', $take ) || (int) $take < 1 || (int) $take > 20 ) {
			return null;
		}
		$query = array( 'take' => (int) $take );

		$sort = (string) $atts['sort'];
		if ( '' !== $sort ) {
			if ( ! preg_match( '/^[a-zA-Z][a-zA-Z0-9_]{0,63}:(asc|desc)$/D', $sort ) ) {
				return null;
			}
			$query['sort'] = $sort;
		}

		$filters = array_filter( array_map( 'trim', explode( ';', (string) $atts['filter'] ) ), 'strlen' );
		if ( count( $filters ) > self::MAX_FILTERS ) {
			return null;
		}
		foreach ( $filters as $filter ) {
			$parts = array_map( 'trim', explode( '=', $filter, 2 ) );
			if ( 2 !== count( $parts ) || ! preg_match( '/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/D', $parts[0] ) || '' === $parts[1] || strlen( $parts[1] ) > 500 ) {
				return null;
			}
			$query[ 'where[' . $parts[0] . '][eq]' ] = $parts[1];
		}
		return $query;
	}

	/* ── Rendering ──────────────────────────────────────────────────────── */

	private function render_fields( array $fields, $wanted ) {
		$wanted = array_filter( array_map( 'trim', explode( ',', (string) $wanted ) ), 'strlen' );
		$keys   = $wanted ? $wanted : array_keys( $fields );

		$out = '';
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $fields ) ) {
				continue;
			}
			$value = $this->render_value( $fields[ $key ] );
			if ( '' !== $value ) {
				$out .= '<div class="sellaigo-field sellaigo-field-' . esc_attr( sanitize_html_class( (string) $key ) ) . '">' . $value . '</div>';
			}
		}
		// Remote text must never be read as a shortcode by a later pass.
		return str_replace( '[', '&#91;', $out );
	}

	private function render_value( $value, $in_list = false ) {
		if ( is_bool( $value ) ) {
			return esc_html( $value ? __( 'Yes', 'sellaigo-for-woocommerce' ) : __( 'No', 'sellaigo-for-woocommerce' ) );
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return esc_html( (string) $value );
		}
		if ( is_string( $value ) ) {
			if ( '' === trim( $value ) ) {
				return '';
			}
			if ( preg_match( '#^https?://\S+$#iD', $value ) ) {
				return '<a href="' . esc_url( $value ) . '">' . esc_html( $value ) . '</a>';
			}
			return false === strpos( $value, "\n" ) ? esc_html( $value ) : wpautop( esc_html( $value ) );
		}
		if ( ! is_array( $value ) ) {
			return '';
		}

		// Rich text: the platform's HTML, filtered again by WordPress.
		if ( isset( $value['doc'], $value['html'] ) && is_string( $value['html'] ) ) {
			return wp_kses_post( $value['html'] );
		}
		if ( isset( $value['kind'] ) ) {
			return 'image' === $value['kind'] ? $this->render_picture( $value ) : '';
		}
		// A list of plain values, pictures or rich text. Anything else (a
		// reference, a component, a JSON object) is skipped.
		if ( $in_list || array_values( $value ) !== $value ) {
			return '';
		}
		$items = '';
		foreach ( $value as $item ) {
			$html = $this->render_value( $item, true );
			if ( '' !== $html ) {
				$items .= '<li>' . $html . '</li>';
			}
		}
		return '' === $items ? '' : '<ul>' . $items . '</ul>';
	}

	private function render_picture( array $picture ) {
		$url = isset( $picture['url'] ) && is_string( $picture['url'] ) ? $picture['url'] : '';
		if ( 0 !== stripos( $url, 'https://' ) ) {
			return '';
		}
		$alt  = isset( $picture['alt'] ) && is_string( $picture['alt'] ) ? $picture['alt'] : '';
		$size = '';
		foreach ( array( 'width', 'height' ) as $side ) {
			if ( isset( $picture[ $side ] ) && is_int( $picture[ $side ] ) && $picture[ $side ] > 0 ) {
				$size .= ' ' . $side . '="' . esc_attr( (string) $picture[ $side ] ) . '"';
			}
		}
		return '<img src="' . esc_url( $url ) . '" alt="' . esc_attr( $alt ) . '"' . $size . ' loading="lazy" />';
	}

	/**
	 * A theme's own template, which escapes its own output.
	 *
	 * @return string|null Null when the theme has none.
	 */
	private function template( $name, array $args ) {
		$file = locate_template( $name );
		if ( '' === $file ) {
			return null;
		}
		ob_start();
		load_template( $file, false, $args );
		return (string) ob_get_clean();
	}

	/* ── Why nothing shows (editors only) ───────────────────────────────── */

	private function failure_note( $reason ) {
		$notes = array(
			'not_configured' => __( 'Set the store SID and the API address in SellAIGo settings.', 'sellaigo-for-woocommerce' ),
			'not_found'      => __( 'The platform has no such public, published content.', 'sellaigo-for-woocommerce' ),
			'bad_request'    => __( 'The platform could not read this request: check fields, sort and filter.', 'sellaigo-for-woocommerce' ),
			'denied'         => __( 'The platform refused the request: check the storefront token.', 'sellaigo-for-woocommerce' ),
			'unavailable'    => __( 'The platform could not be reached.', 'sellaigo-for-woocommerce' ),
		);
		return $this->editor_note( isset( $notes[ $reason ] ) ? $notes[ $reason ] : $notes['unavailable'] );
	}

	private function editor_note( $why ) {
		return current_user_can( 'edit_posts' ) ? '<!-- SellAIGo content: ' . esc_html( $why ) . ' -->' : '';
	}

	/* ── "Clear content cache" ──────────────────────────────────────────── */

	public function handle_clear() {
		if ( ! current_user_can( SellAIGo_Settings::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'sellaigo-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::CLEAR_ACTION );
		$this->cache->flush();
		wp_safe_redirect( admin_url( 'admin.php?page=' . SellAIGo_Settings::PAGE_SLUG . '&sellaigo_content_cleared=1' ) );
		exit;
	}

	public function cleared_notice() {
		// Display only; the change itself was nonce-checked in handle_clear().
		if ( empty( $_GET['sellaigo_content_cleared'] ) || ! current_user_can( SellAIGo_Settings::CAPABILITY ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Content cache cleared.', 'sellaigo-for-woocommerce' ) . '</p></div>';
	}
}
