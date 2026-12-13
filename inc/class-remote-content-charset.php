<?php
/** Convert a source's text to UTF-8, which the parser, sanitizer, cache and database all expect. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
class Remote_Content_Shortcode_Charset {
	/** Other labels a source may use. The names work in both iconv and mbstring. */
	private const NAMES = array(
		'utf-16' => 'UTF-16LE', 'utf-16le' => 'UTF-16LE', 'utf-16be' => 'UTF-16BE', 'koi8-r' => 'KOI8-R', 'koi8-u' => 'KOI8-U',
		'shift-jis' => 'CP932', 'sjis' => 'CP932', 'x-sjis' => 'CP932', 'windows-31j' => 'CP932', 'euc-jp' => 'EUC-JP',
		'gb2312' => 'GB18030', 'gbk' => 'GB18030', 'gb18030' => 'GB18030', 'big5' => 'BIG5', 'euc-kr' => 'CP949', 'ks-c-5601-1987' => 'CP949',
	);

	public static function to_utf8( $body, $content_type ) {
		if ( str_starts_with( $body, "\xEF\xBB\xBF" ) ) { $body = substr( $body, 3 ); }
		if ( preg_match( '/^(?:\xFF\xFE|\xFE\xFF)/', $body, $mark ) ) { return self::convert( substr( $body, 2 ), "\xFF\xFE" === $mark[0] ? 'UTF-16LE' : 'UTF-16BE' ); }
		// Text that already is UTF-8 (without NUL bytes that could be BOM-less UTF-16) stays as it is.
		if ( ! str_contains( $body, "\0" ) && preg_match( '//u', $body ) ) { return $body; }
		$header_label = '/charset\s*=\s*["\']?\s*([a-z0-9_-]{1,40})/i';
		// A commented-out declaration is not the document's encoding. Skip it even if the comment crosses the scan limit.
		$body_label   = '/<!--.*?(?:-->|\z)(*SKIP)(*F)|<(?:meta|\?xml)\b[^>]{0,200}\b(?:charset|encoding)\s*=\s*["\']?\s*([a-z0-9_-]{1,40})/is';
		if ( preg_match( $header_label, is_string( $content_type ) ? $content_type : '', $match ) || preg_match( $body_label, substr( $body, 0, 1024 ), $match ) ) {
			$label = strtr( strtolower( $match[1] ), '_', '-' );
			if ( in_array( $label, array( 'utf-8', 'utf8' ), true ) ) { return self::scrub( $body ); }
			if ( preg_match( '/^(?:windows-|x-cp|cp)(125[0-8])$/D', $label, $match ) ) { return self::convert( $body, 'CP' . $match[1] ); }
			if ( preg_match( '/^iso-?8859-([2-9]|1[0-6])$/D', $label, $match ) ) { return self::convert( $body, 'ISO-8859-' . $match[1] ); }
			return self::convert( $body, self::NAMES[ $label ] ?? 'CP1252' );
		}
		// Without a label, a few broken characters in UTF-8 text do not make it another encoding.
		$text = self::scrub( $body );
		return 2 * substr_count( $text, "\u{FFFD}" ) < preg_match_all( '/[^\x00-\x7F]/u', $text ) ? $text : self::convert( $body, 'CP1252' );
	}

	/** The name always comes from this class, never from the source. */
	private static function convert( $body, $name ) {
		if ( 'CP1252' === $name ) {
			// Browsers also read ISO-8859-1, ASCII and unknown labels this way, and it needs no extension.
			$map = array_combine( str_split( "\x80\x82\x83\x84\x85\x86\x87\x88\x89\x8A\x8B\x8C\x8E\x91\x92\x93\x94\x95\x96\x97\x98\x99\x9A\x9B\x9C\x9E\x9F" ), preg_split( '//u', '€‚ƒ„…†‡ˆ‰Š‹ŒŽ‘’“”•–—˜™š›œžŸ', -1, PREG_SPLIT_NO_EMPTY ) );
			for ( $byte = 0xA0; $byte <= 0xFF; ++$byte ) { $map[ chr( $byte ) ] = $byte < 0xC0 ? "\xC2" . chr( $byte ) : "\xC3" . chr( $byte - 0x40 ); }
			return self::scrub( strtr( $body, $map ) );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- iconv reports invalid bytes as a notice as well as false.
		$text = function_exists( 'iconv' ) ? @iconv( $name, 'UTF-8//IGNORE', $body ) : false;
		if ( ! is_string( $text ) && function_exists( 'mb_convert_encoding' ) ) {
			try { $text = mb_convert_encoding( $body, 'UTF-8', $name ); } catch ( Throwable $error ) { $text = false; }
		}
		return self::scrub( is_string( $text ) ? $text : $body );
	}

	/** Replace only the bytes that are not valid UTF-8. */
	private static function scrub( $text ) {
		return htmlspecialchars_decode( htmlspecialchars( $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' ), ENT_NOQUOTES );
	}
}
