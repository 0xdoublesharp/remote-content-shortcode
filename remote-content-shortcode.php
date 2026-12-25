<?php
/**
 * Plugin Name: Remote Content Shortcode
 * Plugin URI: https://www.doublesharp.com/
 * Description: Embed remote content with a shortcode or block, CSS selectors, persistent caching, and safe HTML output.
 * Author: Justin Silver
 * Version: 2.0.0
 * Author URI: https://doublesharp.com/
 * Requires at least: 6.6
 * Requires PHP: 8.2
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: remote-content-shortcode
 *
 * @package RemoteContentShortcode
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( version_compare( PHP_VERSION, '8.2', '<' ) || ! extension_loaded( 'dom' ) || ! extension_loaded( 'curl' ) || ! defined( 'CURLOPT_CONNECT_TO' ) ) {
	add_action( 'admin_notices', function () {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Remote Content Shortcode requires PHP 8.2 or later, DOM, and cURL 7.49 or later.', 'remote-content-shortcode' ) . '</p></div>';
	} );
	return;
}

if ( ! class_exists( 'RemoteContentShortcode' ) ) {
	require_once __DIR__ . '/inc/class-remote-content-cache.php';
	require_once __DIR__ . '/inc/class-remote-content-budget.php';
	require_once __DIR__ . '/inc/class-remote-content-dns.php';
	require_once __DIR__ . '/inc/class-remote-content-output.php';
	require_once __DIR__ . '/inc/class-remote-content-secrets.php';
	require_once __DIR__ . '/inc/class-remote-content-connections.php';
	require_once __DIR__ . '/inc/class-remote-content-credentials.php';
	require_once __DIR__ . '/inc/class-remote-content-admin.php';
	require_once __DIR__ . '/inc/class-remote-content-block.php';
	/** Fetch public remote content and render only allowed post HTML. */
	class RemoteContentShortcode {
		private static $instance;
		private const MAX_BYTES = 1048576;
		/** The forms WordPress uses for an ampersand in saved content. */
		private const AMPERSANDS = array( '&amp;', '&#038;', '&#38;' );
		private const ENTITIES = array( '&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;', "'" => '&#039;' );
		private $last_result = array( 'error_code' => '' );

		private function __construct() {}

		public static function init() {
			if ( ! self::$instance ) {
				self::$instance = new self();
				self::$instance->add_shortcode();
				self::$instance->add_filters();
				Remote_Content_Shortcode_Connections::register();
				Remote_Content_Shortcode_Admin::register();
				Remote_Content_Shortcode_Block::register();
				// WP-Cron runs every due Pro refresh in one process. Each one needs its own fetch budget.
				add_action( 'rcs_pro_refresh_source', array( 'Remote_Content_Shortcode_Budget', 'reset' ), 1, 0 );
			}
		}

		public static function get_instance() {
			self::init();
			return self::$instance;
		}

		/** Capability checks also protect calls outside the administrator screen. */
		public function clear_cache( $url = '' ) {
			if ( ! current_user_can( 'manage_options' ) ) { return new WP_Error( 'forbidden' ); }
			if ( ! is_string( $url ) ) { return new WP_Error( 'invalid_url' ); }
			$canonical = '' === $url ? '' : $this->canonical_url( $url );
			if ( '' !== $url && '' === $canonical ) { return new WP_Error( 'invalid_url' ); }
			$result = Remote_Content_Shortcode_Cache::clear( '' === $canonical ? null : hash( 'sha256', $canonical ) );
			return false === $result ? new WP_Error( 'cache_busy' ) : $result;
		}

		/** Return bounded, redacted diagnostics, never raw request errors or URLs. */
		public function diagnose( $atts, $content = null ) {
			if ( ! current_user_can( 'manage_options' ) ) { return new WP_Error( 'forbidden' ); }
			if ( ! is_array( $atts ) ) { return new WP_Error( 'invalid_attributes' ); }
			$atts['cache'] = 'false';
			$atts['timeout'] = max( 1, min( 5, is_scalar( $atts['timeout'] ?? 5 ) ? (int) ( $atts['timeout'] ?? 5 ) : 5 ) );
			$html = $this->remote_content_shortcode( $atts, $content );
			return $this->last_result + array( 'html' => $html );
		}

		/** The fixed code of the last import when it failed, or an empty string. */
		public function last_error() { return (string) $this->last_result['error_code']; }

		public function add_shortcode() {
			add_shortcode( 'remote_content', array( $this, 'remote_content_shortcode' ) );
		}

		public function add_filters() {
			add_filter( 'syntaxhighlighter_htmlresult', array( $this, 'process_shortcodes_in_syntaxhighlighter' ) );
			add_filter( 'the_content', array( $this, 'protect_shortcodes' ), 9 );
			add_filter( 'widget_text_content', array( $this, 'protect_shortcodes' ), 9 );
			add_filter( 'widget_block_content', array( $this, 'protect_shortcodes' ), 9 );
			add_filter( 'register_block_type_args', array( $this, 'protect_shortcode_block' ), 10, 2 );
		}

		/** The Shortcode block adds paragraphs and line breaks to its text before any content filter runs. */
		public function protect_shortcode_block( $args, $name ) {
			$render = $args['render_callback'] ?? null;
			if ( 'core/shortcode' === $name && is_callable( $render ) ) {
				$args['render_callback'] = fn( $attributes, $content, $block = null ) => $render( $attributes, $this->protect_shortcodes( $content ), $block );
			}
			return $args;
		}

		/**
		 * WordPress adds <br /> to a shortcode that spans lines and curls the quotes of one that
		 * contains a bare ">", as in "main > p". WordPress 7 also turns the address of a shortcode
		 * pasted as text into a link. Each of these loses the attributes. An unpaired "<", as in
		 * "(?<=Price)", hides the rest of the tag, and a POST body gets both the <br /> and the quotes.
		 */
		public function protect_shortcodes( $content ) {
			if ( ! is_string( $content ) || ! str_contains( $content, '[remote_content' ) ) { return $content; }
			$result = preg_replace_callback( '~(\[?)(\[remote_content(?=[\s<])[^\[\]]*\](?:</a>)?)(?:([^\[]*+(?:\[(?!/?remote_content\b)[^\[]*+)*+)\[/remote_content\])?~', static function ( $match ) {
				$tag = str_replace( array( "<br />\r\n", "<br />\n", "\r\n", "\n" ), ' ', $match[2] );
				$tag = preg_replace( '~(\surl=["\'](?:&quot;)?)<a\s[^<>]*>([^<]*)</a>~', '$1$2', $tag );
				$tag = preg_replace_callback( '/\s(?:selector|remove)=(?:"[^"]*"|\'[^\']*\')/', static fn( $attribute ) => str_replace( '>', '&gt;', $attribute[0] ), $tag );
				$body = $match[3] ?? null;
				// "[[remote_content]]" shows the shortcode as text, so keep that readable.
				$encoded = '' === $match[1] ? self::encode_shortcode( $tag, $body ) : null;
				return $match[1] . ( $encoded ?? $tag . ( null === $body ? '' : $body . '[/remote_content]' ) );
			}, $content );
			return is_string( $result ) ? $result : $content;
		}

		/** Encode a tag as the Builder does if WordPress would damage it, or return null. Every value decodes to what the author wrote. */
		private static function encode_shortcode( $tag, $body ) {
			if ( ! preg_match( '~^\[remote_content((?:\s+[\w-]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'<>\]]+))+)(\s*/?\](?:</a>)?)$~D', $tag, $parts ) ) { return null; }
			$attributes = $parts[1];
			$post = null !== $body && '' !== $body && ! str_contains( strtok( $parts[2], ']' ), '/' ) && preg_match( '/\smethod\s*=\s*["\']?(?:&quot;)?post\b/i', $attributes );
			// WordPress leaves inline elements in an attribute alone, but moves block elements and unpaired brackets.
			if ( ! $post && false === strpbrk( preg_replace( '~</?(?:a|abbr|b|code|em|i|span|strong)(?=[\s>])[^<>]*>~i', '', $attributes ), '<>' ) ) { return null; }
			if ( ! preg_match( '/\sdecode_atts\s*=\s*["\']?(?:&quot;)?true\b/i', $attributes ) ) {
				$attributes = ' decode_atts="true"' . preg_replace_callback( '/=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\']+))/', static function ( $value ) {
					return '="&quot;' . strtr( $value[3] ?? $value[2] ?? $value[1], self::ENTITIES ) . '&quot;"';
				}, preg_replace( '/\sdecode_atts\s*=\s*(?:"[^"]*"|\'[^\']*\'|\S+)/i', '', $attributes ) );
			}
			if ( $post ) {
				$attributes .= ' body="&quot;' . strtr( $body, self::ENTITIES + array( '\\' => '&#92;', '[' => '&#91;', ']' => '&#93;', "\r\n" => '&#10;', "\n" => '&#10;' ) ) . '&quot;"';
			}
			return '[remote_content' . $attributes . $parts[2] . ( $post || null === $body ? '' : $body . '[/remote_content]' );
		}

		public function process_shortcodes_in_syntaxhighlighter( $content ) {
			if ( ! is_string( $content ) ) { return ''; }
			if ( false === stripos( $content, 'remote_content' ) ) { return $content; }
			if ( strlen( $content ) > 262144 ) { return ''; }
			$content = preg_replace( '/&#x5B;(?=\/?remote_content(?:[\s\]\/]))/', '[', $content );
			// Limit this integration to our shortcode, rather than executing every registered shortcode.
			$pattern = '/(*LIMIT_MATCH=10000)(*LIMIT_DEPTH=128)' . get_shortcode_regex( array( 'remote_content' ) ) . '/s';
			$count = 0;
			$result = preg_replace_callback( $pattern, static function ( $match ) use ( &$count ) {
				if ( ++$count > 4 ) { return ''; }
				if ( '[' === $match[1] && ']' === $match[6] ) { return substr( $match[0], 1, -1 ); }
				global $shortcode_tags;
				$tag = $match[2];
				if ( ! is_callable( $shortcode_tags[ $tag ] ?? null ) ) { return $match[0]; }
				$atts = shortcode_parse_atts( $match[3] );
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Preserve the core shortcode pre-render filter.
				$output = apply_filters( 'pre_do_shortcode_tag', false, $tag, $atts, $match );
				if ( false !== $output ) { return $output; }
				$output = $match[1] . call_user_func( $shortcode_tags[ $tag ], $atts, $match[5] ?? null, $tag ) . $match[6];
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Preserve the core shortcode output filter.
				return apply_filters( 'do_shortcode_tag', $output, $tag, $atts, $match );
			}, $content, 5 );
			return is_string( $result ) && $count <= 4 && strlen( $result ) <= self::MAX_BYTES ? wp_kses_post( $result ) : '';
		}

		public function remote_content_shortcode( $atts, $content = null ) {
			$start = microtime( true );
			$this->last_result = array( 'ok' => false, 'error_code' => '', 'http_status' => null, 'cache_status' => 'disabled', 'selector_matches' => null, 'duration_ms' => 0, 'content_type' => '' );
			$admitted = Remote_Content_Shortcode_Budget::render();
			$fallback = is_array( $atts ) && is_string( $atts['fallback'] ?? null ) ? $atts['fallback'] : '';
			$atts = $this->normalize_attributes( $atts );
			if ( is_array( $atts ) ) { $fallback = is_string( $atts['fallback'] ?? null ) ? $atts['fallback'] : ''; }
			if ( strlen( $fallback ) > 4096 ) { return $this->fail( 'invalid_fallback' ); }
			$output = $admitted ? $this->render_shortcode( $atts, $content ) : $this->fail( 'render_budget_exceeded' );
			if ( '' === trim( $output ) ) { $output = ''; }
			if ( '' === $output && '' === $this->last_result['error_code'] ) { $this->last_result['error_code'] = 'empty_output'; }
			if ( '' === $output && '' !== $fallback ) { $output = Remote_Content_Shortcode_Output::finish( $fallback ); }
			if ( ! Remote_Content_Shortcode_Budget::output( $output ) ) { return $this->fail( 'output_too_large' ); }
			$this->last_result['ok'] = '' === $this->last_result['error_code'];
			$this->last_result['duration_ms'] = round( ( microtime( true ) - $start ) * 1000, 2 );
			return $output;
		}

		private function normalize_attributes( $atts ) {
			$atts = is_array( $atts ) ? $atts : array();
			foreach ( $atts as $value ) {
				if ( ! is_scalar( $value ) ) {
					return new WP_Error( 'invalid_attributes' );
				}
			}
			if ( isset( $atts['decode_atts'] ) && 'true' === strtolower( trim( html_entity_decode( (string) $atts['decode_atts'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ), '"' ) ) ) {
				foreach ( $atts as &$value ) {
					$value = html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
					// The Classic editor encodes a pasted shortcode once more.
					if ( str_starts_with( $value, '&quot;' ) && str_ends_with( $value, '&quot;' ) ) { $value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ); }
					if ( strlen( $value ) >= 2 && '"' === $value[0] && '"' === substr( $value, -1 ) ) {
						$value = substr( $value, 1, -1 );
					}
				}
				unset( $value );
			}
			return $atts;
		}


		/** Shared public transport for add-ons: all destinations and credentials use the core policy. */
		public function fetch_source( $attributes, $content = null, $content_filters = true ) {
			$atts = $this->normalize_attributes( $attributes );
			if ( is_wp_error( $atts ) ) { return $atts; }
			$request = $this->prepare( $this->attributes( $atts ), $content, $content_filters );
			return is_wp_error( $request ) ? $request : $this->request( ...$request );
		}

		/** Check the settings and build the request as its URL and arguments. $url is set once it is valid, so errors can name it. */
		private function prepare( $atts, $content, $filters, &$url = '', $render = false ) {
			$url = '';
			$method = strtoupper( (string) $atts['method'] );
			if ( ! in_array( $method, array( 'GET', 'POST' ), true ) ) { return new WP_Error( 'invalid_method' ); }
			$target = (string) $atts['url'];
			if ( $filters ) {
				$target = $this->forward_params( str_replace( self::AMPERSANDS, '&', $target ), (string) $atts['params'] );
				if ( is_wp_error( $target ) ) { return $target; }
				$target = apply_filters( 'remote_content_shortcode_url', $target );
			}
			$url = $this->canonical_url( $target );
			if ( '' === $url ) { return new WP_Error( 'invalid_url' ); }
			// A stored POST is replayed by previews, public visits and REST. Only trusted code can grant repeat-safe rendering.
			if ( $render && 'POST' === $method && true !== apply_filters( 'remote_content_shortcode_allow_post_render', false, $url, (string) $atts['userpwd'] ) ) { return new WP_Error( 'post_render_not_allowed' ); }
			$body = 'POST' === $method && ( null === $content || '' === $content ) ? (string) $atts['body'] : $content;
			if ( $filters ) { $body = apply_filters( 'remote_content_shortcode_postfields', $body, $url ); }
			if ( null !== $body && ! is_string( $body ) ) { return new WP_Error( 'invalid_post_body' ); }
			if ( strlen( (string) $body ) > self::MAX_BYTES ) { return new WP_Error( 'post_body_too_large' ); }
			$args = array( 'method' => $method, 'timeout' => max( 1, min( 30, (int) $atts['timeout'] ) ), 'sslverify' => true, 'redirection' => 0, 'limit_response_size' => self::MAX_BYTES, 'cookies' => array() );
			if ( 'POST' === $method ) { $args['body'] = (string) $body; }
			if ( '' !== $atts['userpwd'] ) {
				$headers = $this->credential( $atts['userpwd'], $url, $method );
				if ( is_wp_error( $headers ) ) { return $headers; }
				$args['headers'] = $headers;
			}
			return array( $url, $args );
		}

		/** Render a previously verified response through the same bounded output pipeline. */
		public function render_fetched( $response, $attributes, $preserve_markup = false ) {
			$this->last_result = array( 'ok' => false, 'error_code' => '', 'http_status' => null, 'cache_status' => 'snapshot', 'selector_matches' => null, 'duration_ms' => 0, 'content_type' => '' );
			if ( ! Remote_Content_Shortcode_Budget::render() ) { return $this->fail( 'render_budget_exceeded' ); }
			$atts = $this->normalize_attributes( $attributes );
			if ( is_wp_error( $atts ) ) { return $this->fail( $atts ); }
			$atts = $this->attributes( $atts );
			if ( ! is_array( $response ) || ! is_string( $response['body'] ?? null ) || strlen( $response['body'] ) >= self::MAX_BYTES || ! is_string( $response['url'] ?? null ) ) { return $this->fail( 'invalid_output' ); }
			$url = $this->canonical_url( $response['url'] );
			if ( '' === $url ) { return $this->fail( 'invalid_url_base' ); }
			$response['url'] = $url;
			$output = $this->transform_response( $response, $atts, $url, (bool) $preserve_markup );
			return Remote_Content_Shortcode_Budget::output( $output ) ? $output : $this->fail( 'output_too_large' );
		}

		private function attributes( $atts ) {
			$defaults = array(
				'userpwd' => '', 'method' => 'GET', 'timeout' => 10, 'url' => '',
				'selector' => '', 'remove' => '', 'find' => '', 'replace' => '',
				'htmlentities' => 'false', 'params' => '', 'strip_tags' => 'false',
				'body' => '', 'cache' => 'true', 'cache_ttl' => 3600, 'stale_ttl' => 0,
				'rewrite_urls' => 'false', 'fallback' => '',
			);
			$atts = shortcode_atts( $defaults, $atts );
			// Also accept yes, no, on, off, 1 and 0. An unclear value keeps the documented default.
			foreach ( array( 'cache', 'htmlentities', 'strip_tags', 'rewrite_urls' ) as $name ) {
				$value = '' === $atts[ $name ] ? null : filter_var( $atts[ $name ], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
				$atts[ $name ] = null === $value ? $defaults[ $name ] : ( $value ? 'true' : 'false' );
			}
			foreach ( array( 'timeout', 'cache_ttl', 'stale_ttl' ) as $name ) {
				if ( ! is_numeric( $atts[ $name ] ) ) { $atts[ $name ] = $defaults[ $name ]; }
			}
			// A pasted address or alias often carries a space at either end.
			foreach ( array( 'url', 'userpwd' ) as $name ) { $atts[ $name ] = trim( (string) $atts[ $name ] ); }
			// WordPress stores "main > p" as "main &gt; p" for authors without unfiltered_html.
			foreach ( array( 'selector', 'remove' ) as $name ) { $atts[ $name ] = wp_specialchars_decode( (string) $atts[ $name ], ENT_QUOTES ); }
			return $atts;
		}

		private function render_shortcode( $atts, $content ) {
			if ( is_wp_error( $atts ) ) { return $this->fail( $atts ); }
			$atts = $this->attributes( $atts );
			$request = $this->prepare( $atts, $content, true, $url, true );
			if ( is_wp_error( $request ) ) { return $this->fail( $request, $url ); }
			$args = $request[1];
			// Cache raw public GET responses only. All transformations and output filters run on every render.
			$cacheable = 'true' === $atts['cache'] && 'GET' === $args['method'] && empty( $args['headers'] );
			$visitor = 0 === get_current_user_id();
			// Signed-in page views show the visitors' copy but never store one, so they and editor previews cannot evict it.
			$cache = $cacheable && ( $visitor || ( ! is_admin() && ! wp_is_rest_endpoint() && ! is_preview() ) );
			$ttl = max( 1, min( DAY_IN_SECONDS, (int) $atts['cache_ttl'] ) );
			$stale_ttl = max( 0, min( DAY_IN_SECONDS, (int) $atts['stale_ttl'] ) );
			$source = wp_json_encode( array( $url, $args, get_current_blog_id() ) );
			$key = 'v3_' . hash( 'sha256', $source . ':' . $ttl . ':' . $stale_ttl );
			$response = $cache ? Remote_Content_Shortcode_Cache::get( $key ) : false;
			$this->last_result['cache_status'] = $cache ? ( false === $response ? 'miss' : 'hit' ) : 'disabled';
			if ( false === $response ) {
				// WordPress renders a post several times while the editor opens or saves it. Fetch each source once.
				$response = $cacheable && ! $visitor
					? Remote_Content_Shortcode_Cache::page_response( hash( 'sha256', $source ), fn() => $this->request( $url, $args ) )
					: $this->request( $url, $args, $cache ? array( $key, $ttl, $stale_ttl ) : null );
			}
			if ( is_wp_error( $response ) ) {
				$this->fail( $response, $url );
				$stale = $cache && $stale_ttl > 0 ? Remote_Content_Shortcode_Cache::get( $key, true ) : false;
				if ( false === $stale ) { return ''; }
				$response = $stale;
				$this->last_result['cache_status'] = 'stale';
			}
			return $this->transform_response( $response, $atts, $url );
		}

		private function transform_response( $response, $atts, $url, $preserve_markup = false ) {
			$base = $response['url'];
			if ( 'stale' !== $this->last_result['cache_status'] ) { $this->last_result['http_status'] = $response['status'] ?? 200; }
			$this->last_result['content_type'] = $this->media_type( $response['content_type'] ?? '' );
			$response = $response['body'];
			// Selecting part of the page drops its base element, so read that first.
			if ( false !== stripos( $response, '<base' ) ) {
				require_once __DIR__ . '/inc/class-remote-content-urls.php';
				$base = Remote_Content_Shortcode_URLs::base( $response, $base );
			}
			if ( $atts['selector'] || $atts['remove'] ) {
				$response = apply_filters( 'remote_content_shortcode_phpQuery', $response, $url, $atts['selector'], $atts['remove'] );
				if ( ! is_string( $response ) || strlen( $response ) > self::MAX_BYTES || strlen( (string) $atts['selector'] ) > 2048 || strlen( (string) $atts['remove'] ) > 2048 ) {
					return $this->fail( 'invalid_html_input', $url );
				}
				require_once __DIR__ . '/inc/class-remote-content-html.php';
				$selection = array();
				$response = Remote_Content_Shortcode_HTML::transform( $response, (string) $atts['selector'], (string) $atts['remove'], $selection );
				$this->last_result['selector_matches'] = $selection['matches'] ?? null;
				if ( is_wp_error( $response ) ) {
					return $this->fail( $response, $url );
				}
				if ( '' !== (string) $atts['selector'] && 0 === ( $selection['matches'] ?? null ) ) { return $this->fail( 'selector_no_matches', $url ); }
			}
			if ( '' !== (string) $atts['find'] ) {
				// The second form is how WordPress stores a lookbehind for those authors. It is not valid in a pattern otherwise.
				$find = str_replace( array( '%QUOT%', '(?&lt;' ), array( '"', '(?<' ), (string) $atts['find'] );
				$replace = str_replace( '%QUOT%', '"', (string) $atts['replace'] );
				if ( strlen( $find ) > 1024 || strlen( $replace ) > 4096 ) {
					return $this->fail( 'invalid_regex', $url );
				}
				require_once __DIR__ . '/inc/class-remote-content-regex.php';
				$response = Remote_Content_Shortcode_Regex::replace( $find, $replace, $response );
				if ( is_wp_error( $response ) ) {
					return $this->fail( $response, $url );
				}
			}
			if ( 'true' === $atts['rewrite_urls'] ) {
				require_once __DIR__ . '/inc/class-remote-content-urls.php';
				$response = Remote_Content_Shortcode_URLs::rewrite( $response, $base );
				if ( is_wp_error( $response ) ) { return $this->fail( $response, $url ); }
			}
			if ( 'true' === $atts['strip_tags'] ) {
				$response = Remote_Content_Shortcode_Output::text( $response );
			}
			if ( 'true' === $atts['htmlentities'] ) {
				$response = htmlentities( $response, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
			}
			$response = apply_filters( 'remote_content_shortcode_return', $response, $url );
			$response = Remote_Content_Shortcode_Output::sanitize( $response, $base, $preserve_markup );
			return is_wp_error( $response ) ? $this->fail( $response, $url ) : $response;
		}

		private function forward_params( $url, $params ) {
			if ( strlen( $params ) > 4096 || substr_count( $params, ',' ) >= 64 ) { return new WP_Error( 'invalid_query_parameter' ); }
			$query = array();
			foreach ( array_filter( array_map( 'trim', explode( ',', $params ) ), 'strlen' ) as $param ) {
				$parts = explode( '=', $param, 2 );
				$key = trim( $parts[0] );
				if ( '' === $key ) {
					return new WP_Error( 'invalid_query_parameter' );
				}
				$encoded_key = rawurlencode( $key );
				if ( array_key_exists( $encoded_key, $query ) ) { continue; }
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Check this public read-only input's type and size before unslashing and URL encoding.
				$value = $_GET[ $key ] ?? $_GET[ strtr( $key, '. ', '__' ) ] ?? null; // PHP renames dots and spaces.
				if ( null !== $value ) {
					if ( ! is_string( $value ) || strlen( $value ) > 4096 ) {
						return new WP_Error( 'invalid_query_parameter' );
					}
					$query[ $encoded_key ] = rawurlencode( wp_unslash( $value ) );
				} elseif ( isset( $parts[1] ) ) {
					$query[ $encoded_key ] = rawurlencode( trim( $parts[1] ) );
				}
			}
			if ( ! $query ) { return $url; }
			// add_query_arg() would merge repeated names and rename dotted ones in the source's own query.
			$parts = explode( '?', explode( '#', $url, 2 )[0], 2 );
			$pairs = array_filter( explode( '&', $parts[1] ?? '' ), static fn( $pair ) => '' !== $pair && ! isset( $query[ rawurlencode( urldecode( explode( '=', $pair, 2 )[0] ) ) ] ) );
			foreach ( $query as $name => $value ) { $pairs[] = $name . '=' . $value; }
			return $parts[0] . '?' . implode( '&', $pairs );
		}

		private function canonical_url( $url ) {
			if ( ! is_string( $url ) || strlen( $url ) > 8192 ) {
				return '';
			}
			$parts = wp_parse_url( $url );
			if ( ! $parts || empty( $parts['host'] ) || ! in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
				return '';
			}
			// Match the normalization Requests performs before its transport hooks run.
			try {
				$iri = new WpOrg\Requests\Iri( $url );
				$iri->host = WpOrg\Requests\IdnaEncoder::encode( $iri->ihost );
				return (string) $iri->uri;
			} catch ( Throwable $error ) {
				return '';
			}
		}

		private function public_address( $url, $deadline = null ) {
			// The caller supplies canonical_url()'s string; encoding can still expand its length.
			if ( strlen( $url ) > 8192 ) {
				return false;
			}
			$parts = wp_parse_url( $url );
			if ( ! $parts || ! in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || empty( $parts['host'] ) || ! in_array( $parts['port'] ?? ( 'https' === $parts['scheme'] ? 443 : 80 ), array( 80, 443, 8080 ), true ) ) {
				return false;
			}
			$host = trim( $parts['host'], '[]' );
			if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
				return filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ? filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE ) : false;
			}
			// Decimal, octal and hexadecimal IP aliases must not be treated as DNS names.
			if ( preg_match( '/^(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+)){0,3}$/iD', $host ) ) { return false; }
			if ( ! Remote_Content_Shortcode_DNS::is_hostname( $host ) ) { return false; }
			// WordPress allows some same-site/private-host exceptions. This shortcode does not.
			$addresses = Remote_Content_Shortcode_DNS::resolve( $host, $deadline ?? microtime( true ) + 10 );
			if ( ! $addresses ) {
				return Remote_Content_Shortcode_DNS::has_resolvers() ? false : new WP_Error( 'dns_unavailable' );
			}
			foreach ( $addresses as $address ) {
				if ( ! filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE ) ) {
					return false;
				}
			}
			foreach ( $addresses as $address ) { if ( filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) { return $address; } }
			return false;
		}

		private function request( $url, $args, $cache = null ) {
			$full = microtime( true ) + $args['timeout'];
			$deadline = Remote_Content_Shortcode_Budget::fetch( $args['timeout'] );
			if ( false === $deadline || $deadline <= microtime( true ) ) { return new WP_Error( 'request_budget_exceeded' ); }
			$key = hash( 'sha256', wp_json_encode( array( $url, $args ) ) );
			$in_flight = false;
			$lease = Remote_Content_Shortcode_Cache::acquire_fetch( $key, $in_flight );
			if ( false === $lease ) {
				// Coalesce simultaneous cold-cache public GET visitors onto the in-flight worker without blocking stale hits.
				if ( $in_flight && is_array( $cache ) && ( 0 === $cache[2] || false === Remote_Content_Shortcode_Cache::get( $cache[0], true ) ) ) {
					$response = Remote_Content_Shortcode_Cache::wait_for( $cache[0], min( $deadline, microtime( true ) + 1.0 ) );
					if ( false !== $response ) {
						$this->last_result['cache_status'] = 'hit';
						return $response;
					}
				}
				return new WP_Error( 'request_busy' );
			}
			try {
				// Recheck after acquiring admission; a prior owner may have just committed the response.
				if ( is_array( $cache ) ) {
					$response = Remote_Content_Shortcode_Cache::fresh_get( $cache[0] );
					if ( false !== $response ) {
						$this->last_result['cache_status'] = 'hit';
						return $response;
					}
				}
				$response = $this->request_until( $url, $args, $deadline );
				// A page that ran out of its own time says nothing about the source, so let the next visitor try it.
				$cut_short = $deadline < $full && is_wp_error( $response ) && 'request_timeout' === $response->get_error_code();
				if ( is_array( $cache ) && ! $cut_short ) { Remote_Content_Shortcode_Cache::set( $cache[0], $response, is_wp_error( $response ) ? min( 60, $cache[1] ) : $cache[1], $cache[2], hash( 'sha256', $url ) ); }
				return $response;
			} finally { Remote_Content_Shortcode_Cache::release_fetch( $lease ); }
		}

		private function request_until( $url, $args, $deadline ) {
			// The redirect guard below returns on the fourth attempt, so this loop cannot fall through.
			for ( $redirects = 0; ; ++$redirects ) {
				$url = $this->canonical_url( $url );
				$address = $this->public_address( $url, $deadline );
				if ( microtime( true ) >= $deadline ) { return new WP_Error( 'request_timeout' ); }
				if ( is_wp_error( $address ) ) { return $address; }
				if ( ! $address ) {
					return new WP_Error( 'invalid_url' );
				}
				$remaining = $deadline - microtime( true );
				if ( $remaining <= 0 ) {
					return new WP_Error( 'request_timeout' );
				}
				$args['timeout'] = min( $args['timeout'], $remaining );
				$response = $this->pinned_request( $url, $args, $address, $deadline );
				if ( is_wp_error( $response ) ) {
					// cURL enforces the same deadline and reports it only in its message.
					return str_starts_with( $response->get_error_message(), 'cURL error 28:' ) ? new WP_Error( 'request_timeout', $response->get_error_message() ) : $response;
				}
				$status = wp_remote_retrieve_response_code( $response );
				$this->last_result['http_status'] = $status;
				if ( in_array( $status, array( 301, 302, 303, 307, 308 ), true ) ) {
					if ( 3 === $redirects || 'GET' !== $args['method'] || ! empty( $args['headers'] ) ) {
						return new WP_Error( 'redirect_not_allowed' );
					}
					$location = wp_remote_retrieve_header( $response, 'location' );
					if ( ! is_string( $location ) || '' === $location ) {
						return new WP_Error( 'invalid_redirect' );
					}
					$url = WP_Http::make_absolute_url( $location, $url );
					continue;
				}
				if ( $status < 200 || $status >= 300 ) {
					return new WP_Error( 'http_status_error' );
				}
				$body = wp_remote_retrieve_body( $response );
				// Reject potentially truncated responses rather than displaying incomplete content.
				if ( strlen( $body ) >= self::MAX_BYTES ) {
					return new WP_Error( 'response_too_large' );
				}
				$header = wp_remote_retrieve_header( $response, 'content-type' );
				$content_type = $this->media_type( $header );
				$this->last_result['content_type'] = $content_type;
				$is_text = '' === $content_type ? ( ! is_string( $header ) || '' === trim( $header ) ) : (bool) preg_match( '~^text/|[/+](?:xml|json)$~D', $content_type );
				if ( ( str_starts_with( $body, "\xEF\xBB\xBF" ) || str_contains( $body, "\0" ) || ! preg_match( '//u', $body ) ) && $is_text ) {
					require_once __DIR__ . '/inc/class-remote-content-charset.php';
					$body = Remote_Content_Shortcode_Charset::to_utf8( $body, $header );
					if ( strlen( $body ) >= self::MAX_BYTES ) { return new WP_Error( 'response_too_large' ); }
				}
				return array( 'body' => $body, 'url' => $url, 'status' => $status, 'content_type' => $content_type );
			}
		}

		private function media_type( $header ) {
			if ( ! is_string( $header ) ) { return ''; }
			$type = strtolower( trim( explode( ';', $header, 2 )[0] ) );
			return strlen( $type ) <= 64 && preg_match( '/^[a-z0-9][a-z0-9!#$&^_.+-]*\/[a-z0-9][a-z0-9!#$&^_.+-]*$/D', $type ) ? $type : '';
		}

		private function pinned_request( $url, $args, $address, $deadline ) {
			$proxy = new WP_HTTP_Proxy();
			if ( $proxy->is_enabled() && $proxy->send_through_proxy( $url ) ) {
				return new WP_Error( 'proxy_not_supported' );
			}
			$host = trim( wp_parse_url( $url, PHP_URL_HOST ), '[]' );
			$port = wp_parse_url( $url, PHP_URL_PORT ) ?: ( 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) ? 443 : 80 );
			$prepared = false;
			$pinned = false;
			$preempted = false;
			$expected_handle = null;
			$capture = static function ( $handle ) use ( &$expected_handle ) { $expected_handle = $handle; };
			$pin = static function ( $handle ) use ( $url, $host, $port, $address, $deadline, &$expected_handle, &$pinned ) {
				if ( $handle !== $expected_handle ) {
					return;
				}
				$remaining = $deadline - microtime( true );
				if ( $remaining <= 0 ) { throw new WpOrg\Requests\Exception( 'Request deadline exceeded.', 'remote_content_request_timeout' ); }
				// Use the checked address while retaining the original Host header, SNI, and certificate name.
				// WordPress rejects IPv6 literals; hostname resolution selects an IPv4 address.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- Configure WordPress's own cURL transport for DNS pinning.
				$configured = curl_setopt_array( $handle, array(
					CURLOPT_URL => $url,
					// Requests rounds subsecond timeouts up. Enforce the shared deadline after its setup and hooks.
					CURLOPT_TIMEOUT_MS => max( 1, (int) floor( $remaining * 1000 ) ),
					CURLOPT_RESOLVE => array( $host . ':' . $port . ':' . $address ),
					CURLOPT_CONNECT_TO => array( '::' . $address . ':' . $port ),
					CURLOPT_PROXY => '',
					CURLOPT_FOLLOWLOCATION => false,
					CURLOPT_MAXFILESIZE_LARGE => self::MAX_BYTES - 1,
					CURLOPT_NOPROGRESS => false,
					// Returning nonzero aborts cURL itself, including unknown-length bodies on older versions.
					CURLOPT_XFERINFOFUNCTION => static function ( $curl, $download_total, $downloaded, $upload_total, $uploaded ) {
						return $downloaded >= self::MAX_BYTES ? 1 : 0;
					},
					CURLOPT_SSL_VERIFYHOST => 2,
					CURLOPT_SSL_VERIFYPEER => true,
					CURLOPT_HTTP_CONTENT_DECODING => false,
					CURLOPT_ENCODING => 'identity',
				) );
				if ( ! $configured ) {
					throw new WpOrg\Requests\Exception( 'Unable to pin remote address.', 'remote_content_pin_failed' );
				}
				$pinned = true;
			};
			$reject_encoding = static function ( &$raw, $request_url ) use ( $url ) {
				if ( $request_url !== $url ) {
					throw new WpOrg\Requests\Exception( 'Request URL changed.', 'remote_content_url_changed' );
				}
				$end = strpos( $raw, "\r\n\r\n" );
				if ( false === $end ) { return; }
				$headers = substr( $raw, 0, $end );
				$headers = preg_replace_callback( '/\r?\n[ \t]*content-encoding[ \t]*:([^\r\n]*(?:\r?\n[ \t]+[^\r\n]*)*)/i', static function ( $match ) {
					if ( 0 !== strcasecmp( trim( $match[1], " \t\r\n" ), 'identity' ) ) {
						throw new WpOrg\Requests\Exception( 'Encoded responses are not supported.', 'remote_content_encoded_response' );
					}
					// Requests sniffs the body for compression whenever this header is present.
					return '';
				}, $headers );
				$raw = $headers . substr( $raw, $end );
			};
			$check_peer = static function ( &$headers, $info = array() ) use ( $address ) {
				if ( empty( $info['primary_ip'] ) || inet_pton( $info['primary_ip'] ) !== inet_pton( $address ) ) {
					throw new WpOrg\Requests\Exception( 'Unexpected remote address.', 'remote_content_peer_mismatch' );
				}
			};
			$prepare = static function ( &$request_url, &$headers, &$data, &$type, &$options ) use ( $url, $args, $capture, $reject_encoding, $check_peer, &$prepared ) {
				// WordPress's bridge retains the original URL even if another hook mutates
				// request_url. Use that context to leave unrelated nested requests alone.
				$hooks = $options['hooks'] ?? null;
				if ( $hooks instanceof WP_HTTP_Requests_Hooks && ( new ReflectionProperty( WP_HTTP_Requests_Hooks::class, 'url' ) )->getValue( $hooks ) !== $url ) { return; }
				if ( $request_url !== $url || $type !== $args['method'] ) {
					throw new WpOrg\Requests\Exception( 'Request URL or method changed.', 'remote_content_request_changed' );
				}
				require_once __DIR__ . '/inc/class-remote-content-transport.php';
				$options['transport'] = new Remote_Content_Shortcode_Transport();
				$options['verify'] = ABSPATH . WPINC . '/certificates/ca-bundle.crt';
				$options['verifyname'] = true;
				$options['follow_redirects'] = false;
				$options['max_bytes'] = self::MAX_BYTES;
				$options['hooks']->register( 'curl.before_send', $capture );
				$options['hooks']->register( 'curl.after_request', $check_peer );
				$options['hooks']->register( 'requests.before_parse', $reject_encoding );
				$prepared = true;
			};
			$observe_preemption = static function ( $pre, $request_args, $request_url ) use ( $url, &$preempted ) {
				if ( $request_url === $url ) {
					$preempted = false !== $pre;
				}
				return $pre;
			};
			add_filter( 'pre_http_request', $observe_preemption, PHP_INT_MAX, 3 );
			add_action( 'requests-requests.before_request', $prepare, PHP_INT_MAX, 5 );
			// Apply the pin after the legacy http_api_curl action and other normal cURL callbacks.
			add_action( 'requests-curl.before_send', $pin, PHP_INT_MAX );
			try {
				// Our deadline-bound validator has already checked every address. Core's safe wrapper
				// repeats a blocking system DNS lookup, so bypass only that duplicate validator.
				$args['reject_unsafe_urls'] = false;
				$response = wp_remote_request( $url, $args );
				return ! is_wp_error( $response ) && ! $preempted && ( ! $prepared || ! $pinned ) ? new WP_Error( 'transport_not_pinned' ) : $response;
			} finally {
				remove_filter( 'pre_http_request', $observe_preemption, PHP_INT_MAX );
				remove_action( 'requests-requests.before_request', $prepare, PHP_INT_MAX );
				remove_action( 'requests-curl.before_send', $pin, PHP_INT_MAX );
			}
		}

		private function credential( $alias, $url, $method ) {
			$sources = apply_filters( 'remote_content_shortcode_credentials', array() );
			$source = is_array( $sources ) ? ( $sources[ $alias ] ?? null ) : null;
			return Remote_Content_Shortcode_Credentials::headers( $source, $url, $method );
		}

		private function fail( $error, $url = '' ) {
			$error = is_wp_error( $error ) ? $error : new WP_Error( $error );
			$code = $error->get_error_code();
			$known = array( 'invalid_attributes', 'invalid_fallback', 'invalid_method', 'invalid_url', 'invalid_query_parameter', 'invalid_post_body', 'post_body_too_large', 'unconfigured_credentials', 'credential_origin_mismatch', 'credential_endpoint_mismatch', 'invalid_credentials', 'invalid_html_input', 'html_too_complex', 'selector_too_complex', 'invalid_selector', 'selector_no_matches', 'invalid_regex', 'invalid_output', 'request_timeout', 'redirect_not_allowed', 'invalid_redirect', 'http_status_error', 'response_too_large', 'http_request_failed', 'proxy_not_supported', 'transport_not_pinned', 'html_too_large', 'invalid_html', 'invalid_url_base', 'output_too_large', 'regex_input_too_complex', 'regex_output_too_large' );
			$known = array_merge( $known, array( 'render_budget_exceeded', 'request_budget_exceeded', 'request_busy', 'post_render_not_allowed', 'dns_unavailable', 'secret_unavailable' ) );
			$this->last_result['error_code'] = in_array( $code, $known, true ) ? $code : 'request_failed';
			/** Diagnostic listeners receive details; visitors receive no internal error text. */
			do_action( 'remote_content_shortcode_error', $error, $url );
			return '';
		}
	}
	RemoteContentShortcode::init();
}
