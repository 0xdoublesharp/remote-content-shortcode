<?php
/** Test the transport's fail-closed boundaries when dependency contracts break. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
if ( ! extension_loaded( 'uopz' ) ) { WP_CLI::error( 'Transport dependency tests require uopz.' ); }
function td_assert( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }
$tests = array();
$tests['diagnostic previews omit null sanitizer output without losing the Tools page'] = static function () {
	$saved = array( $_POST, $_REQUEST, $_SERVER['REQUEST_METHOD'] ?? null, get_current_user_id() );
	$level = ob_get_level();
	wp_set_current_user( get_user_by( 'login', 'rcs_admin' )->ID );
	$_POST = array( 'rcs_action' => 'test', '_wpnonce' => wp_create_nonce( 'rcs_tools' ), 'url' => 'http://source.rcs.test/ok' );
	$_REQUEST = $_POST;
	$_SERVER['REQUEST_METHOD'] = 'POST';
	uopz_set_return( 'wp_kses_post', null );
	try {
		ob_start();
		Remote_Content_Shortcode_Admin::page();
		$html = ob_get_clean();
		td_assert( str_contains( $html, 'Diagnostics' ) && str_contains( $html, '<form' ) && ! str_contains( $html, '<h2>Preview</h2>' ), 'A null sanitizer result broke the page or was rendered as a preview.' );
	} finally {
		uopz_unset_return( 'wp_kses_post' );
		while ( ob_get_level() > $level ) { ob_end_clean(); }
		list( $_POST, $_REQUEST, $method, $user ) = $saved;
		if ( null === $method ) { unset( $_SERVER['REQUEST_METHOD'] ); } else { $_SERVER['REQUEST_METHOD'] = $method; }
		wp_set_current_user( $user );
	}
};
$tests['global IPv6 literal URLs are rejected before HTTP dispatch'] = static function () {
	$requests = 0;
	$observe = static function ( $pre ) use ( &$requests ) { ++$requests; return $pre; };
	add_filter( 'pre_http_request', $observe );
	try {
		$output = RemoteContentShortcode::get_instance()->remote_content_shortcode( array( 'url' => 'http://[2606:4700:4700::1111]/ok', 'cache' => 'false' ) );
		td_assert( '' === $output && 0 === $requests, 'An unsupported IPv6 literal reached HTTP dispatch.' );
	} finally { remove_filter( 'pre_http_request', $observe ); }
};
$tests['native download progress aborts exactly at the response limit'] = static function () {
	$callbacks = 0;
	$observe = static function ( $handle, $options ) use ( &$callbacks ) {
		if ( isset( $options[ CURLOPT_XFERINFOFUNCTION ] ) ) {
			++$callbacks;
			$progress = $options[ CURLOPT_XFERINFOFUNCTION ];
			foreach ( array( 0 => 0, 1048575 => 0, 1048576 => 1, 1048577 => 1 ) as $bytes => $expected ) {
				td_assert( $expected === $progress( $handle, 0, $bytes, 0, 0 ), 'Download progress failed at byte ' . $bytes );
			}
		}
		// uopz runs the native function for a call made inside its own hook.
		return curl_setopt_array( $handle, $options );
	};
	uopz_set_return( 'curl_setopt_array', $observe, true );
	try {
		$output = RemoteContentShortcode::get_instance()->remote_content_shortcode( array( 'url' => 'http://source.rcs.test/ok', 'cache' => 'false' ) );
		td_assert( 1 === $callbacks && str_contains( $output, 'fixture success' ), 'The native limit callback was not installed on a successful pinned request.' );
	} finally { uopz_unset_return( 'curl_setopt_array' ); }
};
$tests['URL canonicalization cannot expand beyond the request URL budget'] = static function () {
	$requests = 0;
	$observe = static function ( $pre ) use ( &$requests ) { ++$requests; return $pre; };
	add_filter( 'pre_http_request', $observe );
	try {
		$url = 'http://source.rcs.test/' . str_repeat( 'é', 1500 );
		td_assert( strlen( $url ) < 8192, 'The Unicode fixture was already oversized before normalization.' );
		$output = RemoteContentShortcode::get_instance()->remote_content_shortcode( array( 'url' => $url, 'cache' => 'false' ) );
		td_assert( '' === $output && 0 === $requests, 'An oversized canonical URL reached HTTP dispatch.' );
	} finally { remove_filter( 'pre_http_request', $observe ); }
};
foreach ( array( 'response limits' => array( CURLOPT_WRITEFUNCTION, 'Unable to bound' ), 'address pin' => array( CURLOPT_CONNECT_TO, 'Unable to pin' ) ) as $step => list( $option, $message ) ) {
	$tests[ 'a failed native ' . $step . ' configuration never returns imported content' ] = static function () use ( $option, $message ) {
		$errors = array();
		$observe = static function ( $error ) use ( &$errors ) { $errors[] = $error; };
		add_action( 'remote_content_shortcode_error', $observe );
		// The transport sets its response limits, then the address pin. Fail one step and keep the other native.
		uopz_set_return( 'curl_setopt_array', static fn( $handle, $options ) => ! isset( $options[ $option ] ) && curl_setopt_array( $handle, $options ), true );
		try {
			$output = RemoteContentShortcode::get_instance()->remote_content_shortcode( array( 'url' => 'http://source.rcs.test/ok', 'cache' => 'false', 'timeout' => 2 ) );
			td_assert( '' === $output && 1 === count( $errors ), 'Failed native configuration returned content or lost its diagnostic.' );
			td_assert( str_contains( $errors[0]->get_error_message(), $message ), 'The native configuration failure was not observed.' );
		} finally { uopz_unset_return( 'curl_setopt_array' ); remove_action( 'remote_content_shortcode_error', $observe ); }
		td_assert( false === has_action( 'requests-requests.before_request' ) && false === has_action( 'requests-curl.before_send' ), 'Failed native configuration left transport hooks installed.' );
	};
}
foreach ( array( false, array( 'user' => 'untrusted', 'host' => 'source.rcs.test' ), array( 'pass' => 'untrusted', 'host' => 'source.rcs.test' ), array( 'host' => '' ) ) as $i => $parts ) {
	$tests[ 'the destination check fails closed on an invalid URL parse ' . $i ] = static function () use ( $parts ) {
		// Canonicalization rejects these first. The check must not depend on that.
		$address = new ReflectionMethod( RemoteContentShortcode::class, 'public_address' );
		uopz_set_return( 'wp_parse_url', is_array( $parts ) ? $parts + array( 'scheme' => 'http' ) : $parts );
		try { td_assert( false === $address->invoke( RemoteContentShortcode::get_instance(), 'http://source.rcs.test/ok' ), 'A broken parser contract produced a destination address.' ); }
		finally { uopz_unset_return( 'wp_parse_url' ); }
	};
}
$tests['a header line that hides an encoding field is refused'] = static function () {
	$refused = 0;
	$blank_ok = false;
	$inspect = static function ( $handle, $options ) use ( &$refused, &$blank_ok ) {
		if ( isset( $options[ CURLOPT_HEADERFUNCTION ] ) ) {
			$fn = $options[ CURLOPT_HEADERFUNCTION ];
			try { $fn( $handle, "X-Inert: folded\n Content-Encoding: gzip\r\n" ); }
			catch ( WpOrg\Requests\Exception $error ) { $refused += 'remote_content_encoded_response' === $error->getType() ? 1 : 0; }
			// Exercise obs-fold continuation lines directly (libcurl 8.5+ unfolds them before this callback).
			$fn( $handle, "Content-Encoding: identity\r\n" );
			$blank_ok = 3 === $fn( $handle, " \r\n" );
			try { $fn( $handle, " gzip\r\n" ); }
			catch ( WpOrg\Requests\Exception $error ) { $refused += 'remote_content_encoded_response' === $error->getType() ? 1 : 0; }
			$fn( $handle, "HTTP/1.1 200 OK\r\n" );
		}
		return curl_setopt_array( $handle, $options );
	};
	uopz_set_return( 'curl_setopt_array', $inspect, true );
	try { RemoteContentShortcode::get_instance()->remote_content_shortcode( array( 'url' => 'http://source.rcs.test/ok', 'cache' => 'false' ) ); }
	finally { uopz_unset_return( 'curl_setopt_array' ); }
	td_assert( 2 === $refused && $blank_ok, 'An encoding hidden inside another header or continuation line was accepted.' );
};
$tests['an encoding reported by another transport is checked before parsing'] = static function () {
	require_once dirname( ( new ReflectionClass( RemoteContentShortcode::class ) )->getFileName() ) . '/inc/class-remote-content-transport.php';
	$plugin = RemoteContentShortcode::get_instance(); $request = new ReflectionMethod( $plugin, 'pinned_request' );
	foreach ( array( 'identity' => 'transport_not_pinned', 'gzip' => 'Encoded responses are not supported.' ) as $encoding => $expected ) {
		uopz_set_return( Remote_Content_Shortcode_Transport::class, 'request', "HTTP/1.1 200 OK\r\nContent-Encoding: $encoding\r\nContent-Length: 2\r\n\r\nok" );
		try { $result = $request->invoke( $plugin, 'http://source.rcs.test/ok', array( 'method' => 'GET', 'timeout' => 1 ), '11.231.47.10', microtime( true ) + 1 ); }
		finally { uopz_unset_return( Remote_Content_Shortcode_Transport::class, 'request' ); }
		td_assert( is_wp_error( $result ) && $expected === ( 'identity' === $encoding ? $result->get_error_code() : $result->get_error_message() ), 'A replaced transport bypassed the encoding or pinning check.' );
	}
};
$tests['missing DNS resolvers are reported instead of a wrong address'] = static function () {
	uopz_set_return( 'file_get_contents', '' );
	try { $result = ( new ReflectionMethod( RemoteContentShortcode::class, 'request_until' ) )->invoke( RemoteContentShortcode::get_instance(), 'http://source.rcs.test/ok', array( 'method' => 'GET', 'timeout' => 1 ), microtime( true ) + 1 ); }
	finally { uopz_unset_return( 'file_get_contents' ); }
	td_assert( is_wp_error( $result ) && 'dns_unavailable' === $result->get_error_code(), 'Missing resolvers were reported as a bad address.' );
};
$tests['a deadline that passes after the address check stops the request'] = static function () {
	$times = array( 999.0, 1000.0 ); $requests = 0;
	$observe = static function ( $pre ) use ( &$requests ) { ++$requests; return $pre; };
	add_filter( 'pre_http_request', $observe );
	uopz_set_return( 'microtime', static function () use ( &$times ) { return array_shift( $times ) ?? 1001.0; }, true );
	try { $result = ( new ReflectionMethod( RemoteContentShortcode::class, 'request_until' ) )->invoke( RemoteContentShortcode::get_instance(), 'https://8.8.8.8/', array( 'method' => 'GET', 'timeout' => 1 ), 1000.0 ); }
	finally { uopz_unset_return( 'microtime' ); remove_filter( 'pre_http_request', $observe ); }
	td_assert( is_wp_error( $result ) && 'request_timeout' === $result->get_error_code() && 0 === $requests, 'A request started after its deadline.' );
};
$failures = 0;
foreach ( $tests as $name => $test ) {
	Remote_Content_Shortcode_Budget::reset();
	try { $test(); echo "PASS $name\n"; }
	catch ( Throwable $error ) { ++$failures; echo "FAIL $name: " . $error->getMessage() . "\n"; }
}
if ( $failures ) { WP_CLI::error( "$failures transport dependency failures" ); }
echo count( $tests ) . " transport dependency cases passed\n";
