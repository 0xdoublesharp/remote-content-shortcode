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
	private static function visible( $html ) {
		$lower = strtolower( $html );
		$output = ''; $position = 0; $names = 'script|style|template|head';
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
				$closed = preg_match( '' === $name ? '~-->~' : '~</' . $name . '(?=[\s/>])[^>]*>~', $lower, $end, PREG_OFFSET_CAPTURE, $start + 2 );
			}
			if ( ! $closed && 'head' === $name ) { $names = 'script|style|template'; continue; } // Its end tag is optional.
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
		return str_replace( '[', '&#091;', $html );
	}

	public static function sanitize( $html, $base, $preserve_markup = false ) {
		if ( ! is_string( $html ) ) { return new WP_Error( 'invalid_output' ); }
		if ( strlen( $html ) > 1048576 ) { return new WP_Error( 'output_too_large' ); }
		// KSES first: the processor sees only post-safe tags and normalized attributes. Removing attributes
		// here is several times faster than one processor edit each. The extra schemes stay recognizable
		// until the loop below removes them; KSES would cut the scheme and leave a broken relative address.
		$stripped = $preserve_markup ? self::NETWORK_ATTRIBUTES : self::NETWORK_ATTRIBUTES + self::STYLE_ATTRIBUTES;
		$allowed = array_map( static fn( $attributes ) => is_array( $attributes ) ? array_diff_key( $attributes, $stripped ) : $attributes, wp_kses_allowed_html( 'post' ) );
		$html = wp_kses( self::visible( $html ), $allowed, array_merge( wp_allowed_protocols(), array( 'data', 'blob', 'javascript' ) ) );
		$processor = new WP_HTML_Tag_Processor( $html );
		$filtered_origins = apply_filters( 'remote_content_shortcode_resource_origins', array(), $base );
		$origins = self::valid_origins( $filtered_origins, self::stored_origins() );
		$resources = 0; $tags = 0;
		while ( $processor->next_tag() ) {
			if ( ++$tags > 20000 ) { return new WP_Error( 'html_too_complex' ); }
			foreach ( $processor->get_attribute_names_with_prefix( 'data-wp-' ) as $attribute ) {
				$processor->remove_attribute( $attribute );
			}
			$style = $processor->get_attribute( 'style' );
			if ( is_string( $style ) && preg_match( '/(?:\\\\|url\s*\(|image-set\s*\(|@import|position\s*:)/i', $style ) ) { $processor->remove_attribute( 'style' ); }
			$link = $processor->get_attribute( 'href' );
			if ( is_string( $link ) && preg_match( '/^\s*(?:data|blob|javascript):/i', $link ) ) { $processor->remove_attribute( 'href' ); }
			foreach ( array( 'src', 'poster' ) as $attribute ) {
				$value = $processor->get_attribute( $attribute );
				if ( null === $value ) { continue; }
				$url = is_string( $value ) ? self::resource( $value, $base, $origins ) : false;
				if ( false === $url || ++$resources > 32 ) { $processor->remove_attribute( $attribute ); }
				else { $processor->set_attribute( $attribute, $url ); }
			}
		}
		$html = self::finish( $processor->get_updated_html() );
		return strlen( $html ) <= 1048576 ? $html : new WP_Error( 'output_too_large' );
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
