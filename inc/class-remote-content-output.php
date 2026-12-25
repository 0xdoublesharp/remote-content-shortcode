<?php
/** Remove remote presentation authority and require an administrator asset grant. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
class Remote_Content_Shortcode_Output {
	const ORIGINS_OPTION = 'rcs_resource_origins_v1';
	const MAX_ORIGINS = 16;
	/** Remote content never controls these. */
	private const NETWORK_ATTRIBUTES = array( 'srcset' => true, 'background' => true, 'ping' => true );
	/** Remote HTML never controls styling or DOM identifiers; locally authored templates may keep KSES-safe values. */
	private const STYLE_ATTRIBUTES = array( 'style' => true, 'class' => true, 'id' => true );
	/** Media loads only from trusted origins, so without any there is nothing to check. */
	private const RESOURCE_ATTRIBUTES = array( 'src' => true, 'poster' => true );

	public static function normalize_origin( $origin ) {
		if ( ! is_string( $origin ) ) { return false; }
		$origin = trim( $origin, " \t\n\r\v\f" );
		if ( strlen( $origin ) > 512 || preg_match( '/[\x00-\x20\x7f\\\\]/', $origin ) ) { return false; }
		$parts = wp_parse_url( $origin );
		if ( ! $parts || isset( $parts['query'] ) || isset( $parts['fragment'] ) || ! in_array( $parts['path'] ?? '', array( '', '/' ), true ) ) { return false; }
		return self::origin_from_parts( $parts );
	}

	public static function stored_origins() {
		return self::valid_origins( get_option( self::ORIGINS_OPTION, array() ) );
	}

	public static function save_origins( $origins ) {
		if ( ! current_user_can( 'manage_options' ) ) { return new WP_Error( 'forbidden' ); }
		if ( is_string( $origins ) ) { $origins = preg_split( '/[,\r\n]/', $origins ); }
		if ( ! is_array( $origins ) ) { return new WP_Error( 'invalid_resource_origin' ); }
		$saved = array();
		foreach ( $origins as $entry ) {
			if ( is_string( $entry ) && '' === trim( $entry, " \t\n\r\v\f" ) ) { continue; }
			$origin = self::normalize_origin( $entry );
			if ( false === $origin ) { return new WP_Error( 'invalid_resource_origin' ); }
			$saved[ $origin ] = true;
		}
		if ( count( $saved ) > self::MAX_ORIGINS ) { return new WP_Error( 'resource_origin_limit' ); }
		$saved = array_keys( $saved );
		if ( ! update_option( self::ORIGINS_OPTION, $saved, false ) && $saved !== get_option( self::ORIGINS_OPTION ) ) {
			return new WP_Error( 'resource_origin_storage_failed' );
		}
		return $saved;
	}

	private static function valid_origins( $input, $origins = array() ) {
		if ( ! is_array( $input ) ) { return $origins; }
		foreach ( $input as $entry ) {
			if ( count( $origins ) >= self::MAX_ORIGINS ) { break; }
			$origin = self::normalize_origin( $entry );
			if ( false !== $origin && ! in_array( $origin, $origins, true ) ) { $origins[] = $origin; }
		}
		return $origins;
	}

	private static function canonical_host( $host ) {
		if ( str_starts_with( $host, '[' ) && str_ends_with( $host, ']' ) ) {
			$address = inet_pton( substr( $host, 1, -1 ) );
			return false !== $address && 16 === strlen( $address ) ? '[' . inet_ntop( $address ) . ']' : '';
		}
		if ( ! preg_match( '//u', $host ) ) { return ''; }
		if ( str_ends_with( $host, '.' ) ) { $host = substr( $host, 0, -1 ); }
		try { return WpOrg\Requests\IdnaEncoder::encode( strtolower( $host ) ); }
		catch ( Throwable $error ) { return ''; }
	}

	private static function origin_from_parts( $parts ) {
		$port = $parts['port'] ?? 443;
		if ( 'https' !== strtolower( $parts['scheme'] ?? '' ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || ! in_array( $port, array( 443, 8080 ), true ) ) { return false; }
		$host = self::canonical_host( $parts['host'] ?? '' );
		$address = trim( $host, '[]' );
		if ( filter_var( $address, FILTER_VALIDATE_IP ) ) {
			$multicast = str_contains( $address, ':' ) ? str_starts_with( $address, 'ff' ) : (int) $address >= 224;
			if ( $multicast || ! filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE ) ) { return false; }
		} elseif ( ! str_contains( $host, '.' ) || ! filter_var( $host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) || preg_match( '/(?:^|\.)(?:localhost|local|internal|test|invalid|onion|home\.arpa|[0-9]+|0x[0-9a-f]*)$/D', $host ) ) {
			return false;
		}
		if ( $host === self::canonical_host( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) { return false; }
		return 'https://' . $host . ( 443 === $port ? '' : ':' . $port );
	}

	/** Drop what a browser never shows as text. KSES removes these tags but would print their contents. */
	private static function visible( $html, $names = 'script|style|template|head|title|noembed|noframes|iframe' ) {
		$lower = strtolower( $html );
		$output = ''; $position = 0;
		while ( preg_match( '~<(?:!--|(' . $names . ')(?=[\s/>]))~', $lower, $match, PREG_OFFSET_CAPTURE, $position ) ) {
			$start = $match[0][1]; $name = $match[1][0] ?? '';
			if ( 'template' === $name ) {
				$depth = 1; $scan = $start + 9;
				while ( $depth > 0 && preg_match( '~<(/?)template(?=[\s/>])[^>]*>~', $lower, $end, PREG_OFFSET_CAPTURE, $scan ) ) {
					$depth += '' === $end[1][0] ? 1 : -1;
					$scan = $end[0][1] + strlen( $end[0][0] );
				}
				$closed = 0 === $depth;
			} else {
				// An SVG title can close itself. Some pages write an iframe the same way.
				$closed = in_array( $name, array( 'title', 'iframe' ), true ) && preg_match( '~\G<[^>]*/>~', $lower, $end, PREG_OFFSET_CAPTURE, $start );
				$closed = $closed || preg_match( '' === $name ? '~-->~' : '~</' . $name . '(?=[\s/>])[^>]*>~', $lower, $end, PREG_OFFSET_CAPTURE, $start + 2 );
			}
			// The end tag of a head is optional. For the others, show the rest of the page rather than nothing.
			if ( ! $closed && ! in_array( $name, array( '', 'script', 'style', 'template' ), true ) ) { $names = str_replace( '|' . $name, '', $names ); continue; }
			$output .= substr( $html, $position, $start - $position );
			if ( ! $closed ) { return $output; }
			$position = $end[0][1] + strlen( $end[0][0] );
		}
		return $output . substr( $html, $position );
	}

	/** Plain text. Elements that start a new line keep their words apart. */
	public static function text( $html ) {
		return wp_strip_all_tags( preg_replace( '~<(?=/?(?:address|article|aside|blockquote|br|dd|div|dl|dt|fieldset|figcaption|figure|footer|form|h[1-6]|header|hr|li|main|nav|ol|option|p|pre|section|table|td|th|tr|ul)[\s/>])~i', "\n<", self::visible( $html ) ) );
	}

	/** Sanitize, drop any remaining HTML comments, and encode '[' so a later do_shortcode() or do_blocks() cannot run imported text. */
	public static function finish( $html ) {
		$html = wp_kses_post( $html );
		if ( str_contains( $html, '<!--' ) ) {
			$html = wp_kses_post( str_replace( '<!--', '&lt;!--', preg_replace( '/<!--[^-]*+(?:-(?!->)[^-]*+)*+-->/', '', $html ) ) );
		}
		return self::encode_brackets( $html );
	}
	/** do_shortcode() turns "&#91;" back into a bracket, but not this form. KSES in WordPress 7.2 keeps the first. */
	private static function encode_brackets( $html ) { return str_replace( array( '[', '&#91;' ), '&#091;', $html ); }

	public static function sanitize( $html, $base, $preserve_markup = false ) {
		if ( ! is_string( $html ) ) { return new WP_Error( 'invalid_output' ); }
		if ( strlen( $html ) > 1048576 ) { return new WP_Error( 'output_too_large' ); }
		$filtered_origins = apply_filters( 'remote_content_shortcode_resource_origins', array(), $base );
		$origins = self::valid_origins( $filtered_origins, self::stored_origins() );
		$stripped = self::NETWORK_ATTRIBUTES + ( $preserve_markup ? array() : self::STYLE_ATTRIBUTES ) + ( $origins ? array() : self::RESOURCE_ATTRIBUTES );
		$allowed = array_map( static fn( $attributes ) => is_array( $attributes ) ? array_diff_key( $attributes, $stripped ) : $attributes, wp_kses_allowed_html( 'post' ) );
		$hidden = implode( '|', array( 'title', 'noembed', 'noframes', ...array_diff( array( 'iframe' ), array_keys( $allowed ) ) ) );
		$html = self::visible( $html, 'script|style|template|head|' . $hidden );
		// WordPress 7.2 drops the rest of the page after a noscript tag, a malformed drawing or a hidden element
		// without an end tag. Older versions drop only the tag.
		$hidden .= '|' . implode( '|', array( 'noscript', ...array_diff( array( 'svg', 'math' ), array_keys( $allowed ) ) ) );
		$html = preg_replace( '~<(?:' . $hidden . ')(?=[\s/>])[^<>]*+>?~i', '', $html );
		// KSES cuts a scheme that it does not allow and leaves a broken relative address, so drop those links first.
		// This only tidies up. If the page still seems to use such a scheme, perhaps encoded, let it stay
		// recognizable until check_attributes() removes the link, then run KSES once more.
		$names = $origins ? '(?:href|src|poster)' : 'href';
		$pattern = '/' . $names . '\s*=\s*["\']?\s*(?:(?:data|blob|javascript)\s*:|[a-z]*+&(?:#|colon|tab|newline))/i';
		$schemes = 1 === preg_match( $pattern, $html );
		if ( $schemes ) {
			$html = preg_replace( '/(<[a-z][^<>]*\s)' . $names . '\s*=\s*(?:"\s*(?:data|blob|javascript)\s*:[^"<>]*"|\'\s*(?:data|blob|javascript)\s*:[^\'<>]*\')/i', '$1', $html ) ?? $html;
			$schemes = 1 === preg_match( $pattern, $html );
		}
		// KSES runs before the processor, which then sees only post-safe tags and normalized attributes.
		// Removing attributes here is several times faster than one processor edit each.
		$html = wp_kses( $html, $allowed, array_merge( wp_allowed_protocols(), $schemes ? array( 'data', 'blob', 'javascript' ) : array() ) );
		if ( substr_count( $html, '<' ) - substr_count( $html, '</' ) > 20000 ) { return new WP_Error( 'html_too_complex' ); }
		if ( $origins || $preserve_markup || $schemes || false !== stripos( $html, 'data-wp-' ) ) { $html = self::check_attributes( $html, $base, $origins ); }
		$html = $schemes || str_contains( $html, '<!--' ) ? self::finish( $html ) : self::encode_brackets( $html );
		return strlen( $html ) <= 1048576 ? $html : new WP_Error( 'output_too_large' );
	}
	/** Apply the rules that KSES cannot express to its output. */
	private static function check_attributes( $html, $base, $origins ) {
		$processor = new WP_HTML_Tag_Processor( $html );
		$resources = 0;
		while ( $processor->next_tag() ) {
			foreach ( $processor->get_attribute_names_with_prefix( 'data-wp-' ) as $attribute ) {
				$processor->remove_attribute( $attribute );
			}
			$style = $processor->get_attribute( 'style' );
			if ( is_string( $style ) && preg_match( '/(?:\\\\|url\s*\(|image-set\s*\(|@import|position\s*:)/i', $style ) ) { $processor->remove_attribute( 'style' ); }
			$link = $processor->get_attribute( 'href' );
			if ( is_string( $link ) && preg_match( '/^\s*(?:data|blob|javascript):/i', $link ) ) { $processor->remove_attribute( 'href' ); }
			foreach ( $origins ? array( 'src', 'poster' ) : array() as $attribute ) {
				$value = $processor->get_attribute( $attribute );
				if ( null === $value ) { continue; }
				$url = is_string( $value ) && $resources < 32 ? self::resource( $value, $base, $origins ) : false;
				if ( false === $url ) { $processor->remove_attribute( $attribute ); }
				else { ++$resources; $processor->set_attribute( $attribute, $url ); }
			}
		}
		// A removed attribute leaves its space behind. Quoted values keep theirs.
		return preg_replace_callback( '~<[a-z][^<>]*? (?=[ >])[^<>]*+>~i', static fn( $tag ) => preg_replace( '~("[^"]*"|\'[^\']*\')| +(?=[ >])~', '$1', $tag[0] ), $processor->get_updated_html() );
	}
	private static function resource( $value, $base, $origins ) {
		$value = str_replace( ' ', '%20', trim( $value ) );
		if ( ! $origins || strlen( $value ) > 8192 || preg_match( '/[\x00-\x20\x7f\\\\]/', $value ) ) { return false; }
		try { $resolved = WpOrg\Requests\Iri::absolutize( $base, $value ); $url = $resolved ? (string) $resolved->uri : ''; }
		catch ( Throwable $error ) { return false; }
		$parts = wp_parse_url( $url );
		if ( strlen( $url ) > 8192 || empty( $parts['host'] ) ) { return false; }
		// Requests percent-encodes Unicode hosts when serializing an IRI to a URI.
		$parts['host'] = rawurldecode( $parts['host'] );
		$origin = self::origin_from_parts( $parts );
		if ( ! in_array( $origin, $origins, true ) ) { return false; }
		$url = $origin . ( $parts['path'] ?? '' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' ) . ( isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '' );
		return strlen( $url ) <= 8192 ? $url : false;
	}
}
