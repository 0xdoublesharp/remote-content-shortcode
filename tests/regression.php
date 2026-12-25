<?php
/** Run inside a disposable WordPress site: wp eval-file tests/regression.php. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once getenv( 'RCS_PLUGIN_FILE' ) ?: dirname( __DIR__ ) . '/remote-content-shortcode.php';

global $rcs_failures, $rcs_count, $rcs_requests, $rcs_response;
$rcs_failures = 0;
$rcs_count    = 0;
$rcs_requests = array();
$rcs_response = '<p>Hello</p>';

function rcs_assert( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function rcs_render( $atts = array(), $content = null ) {
	global $shortcode_tags;
	return call_user_func( $shortcode_tags['remote_content'], array_merge( array( 'url' => 'https://example.com/content', 'cache' => 'false' ), $atts ), $content );
}

function rcs_case( $name, $test ) {
	Remote_Content_Shortcode_Budget::reset();
	global $rcs_count, $rcs_failures, $rcs_requests, $rcs_response;
	++$rcs_count;
	$rcs_requests = array();
	$rcs_response = '<p>Hello</p>';
	$_GET = array();
	$_REQUEST = array();
	wp_cache_flush();
	if ( class_exists( 'Remote_Content_Shortcode_Cache' ) ) { Remote_Content_Shortcode_Cache::clear(); }
	foreach ( array( 'remote_content_shortcode_allow_post_render', 'remote_content_shortcode_credentials', 'remote_content_shortcode_return', 'remote_content_shortcode_phpQuery', 'remote_content_shortcode_url', 'remote_content_shortcode_postfields', 'remote_content_shortcode_error' ) as $hook ) {
		remove_all_filters( $hook );
	}
	try {
		$test();
		echo "PASS $name\n";
	} catch ( Throwable $e ) {
		++$rcs_failures;
		echo "FAIL $name: " . $e->getMessage() . "\n";
	}
}

add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	global $rcs_requests, $rcs_response;
	$rcs_requests[] = array( 'url' => $url, 'args' => $args );
	if ( is_callable( $rcs_response ) ) {
		return $rcs_response( $args, $url );
	}
	if ( is_wp_error( $rcs_response ) ) {
		return $rcs_response;
	}
	return array( 'headers' => array(), 'body' => $rcs_response, 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array() );
}, 10, 3 );

rcs_case( 'WordPress listing example selects the article and removes ads', function () {
	$file = getenv( 'RCS_PLUGIN_FILE' ) ?: dirname( __DIR__ ) . '/remote-content-shortcode.php';
	$readme = file_get_contents( dirname( $file ) . '/readme.txt' );
	rcs_assert( 1 === preg_match( '/^`(\[remote_content [^\r\n]+\])`\r?$/m', $readme, $example ), 'Missing shortcode example in readme.txt' );
	$GLOBALS['rcs_response'] = '<p>Outside</p><main><p>Article</p><span class="advertisement">Advert</span></main>';
	$out = do_shortcode( $example[1] );
	rcs_assert( str_contains( $out, 'Article' ) && ! str_contains( $out, 'Outside' ) && ! str_contains( $out, 'Advert' ), 'Listing example did not isolate the article' );
} );
rcs_case( 'remote scripts and event handlers are removed', function () {
	$GLOBALS['rcs_response'] = '<p>Keep</p><script>alert(1)</script><img src="x" onerror="alert(1)"><a href="javascript:alert(1)">link</a>';
	$out = rcs_render();
	rcs_assert( str_contains( $out, '<p>Keep</p>' ) && ! str_contains( $out, '<script' ) && ! str_contains( $out, 'onerror' ) && ! str_contains( $out, 'javascript:' ), 'unsafe remote HTML survived' );
} );
rcs_case( 'regex output is sanitized', function () {
	$out = rcs_render( array( 'find' => '~Hello~', 'replace' => '<script>alert(1)</script><b>Changed</b>' ) );
	rcs_assert( ! str_contains( $out, '<script' ) && str_contains( $out, '<b>Changed</b>' ), 'unsafe regex replacement survived' );
} );
rcs_case( 'return filter output is sanitized', function () {
	add_filter( 'remote_content_shortcode_return', fn() => '<img src="x" onerror="alert(1)">' );
	rcs_assert( ! str_contains( rcs_render(), 'onerror' ), 'unsafe return filter survived' );
} );
rcs_case( 'entity encoding displays source safely', function () {
	$GLOBALS['rcs_response'] = '<script>alert(1)</script>';
	$out = rcs_render( array( 'htmlentities' => 'true' ) );
	rcs_assert( str_contains( $out, '&lt;script&gt;' ) && ! str_contains( $out, '<script>' ), 'encoded source was lost' );
} );
rcs_case( 'strip_tags retains text', function () {
	rcs_assert( 'Hello' === rcs_render( array( 'strip_tags' => 'true' ) ), 'text transformation changed' );
} );
rcs_case( 'CSS selection and removal work', function () {
	$GLOBALS['rcs_response'] = '<html><body><main><p class="keep">Café</p><p class="omit">remove</p></main><aside>ignore</aside></body></html>';
	$out = rcs_render( array( 'selector' => 'main > p:first-child', 'remove' => '.omit' ) );
	rcs_assert( str_contains( $out, 'Café' ) && ! str_contains( $out, 'ignore' ) && ! str_contains( $out, 'remove' ), 'CSS selection failed' );
} );
rcs_case( 'removal without selector preserves document content', function () {
	$GLOBALS['rcs_response'] = '<div>Keep<span>remove</span></div>';
	$out = rcs_render( array( 'remove' => 'span' ) );
	rcs_assert( str_contains( $out, 'Keep' ) && ! str_contains( $out, 'remove' ), 'remove-only output failed' );
} );
rcs_case( 'invalid selector fails quietly', function () {
	rcs_assert( '' === rcs_render( array( 'selector' => '[' ) ), 'invalid selector did not return empty output' );
} );
rcs_case( 'invalid XPath selector does not raise PHP warnings', function () {
	$warnings = array();
	set_error_handler( function ( $level, $message ) use ( &$warnings ) { $warnings[] = $message; return true; } );
	try {
		rcs_assert( '' === rcs_render( array( 'selector' => 'foo|a' ) ) && ! $warnings, 'invalid namespace selector raised a warning' );
	} finally {
		restore_error_handler();
	}
} );
rcs_case( 'overlapping selectors cannot amplify output beyond one MiB', function () {
	$error = null;
	add_action( 'remote_content_shortcode_error', function ( $failure ) use ( &$error ) { $error = $failure; } );
	$GLOBALS['rcs_response'] = str_repeat( '<div>', 26 ) . str_repeat( 'x', 40000 ) . str_repeat( '</div>', 26 );
	$within_limit = rcs_render( array( 'selector' => 'div' ) );
	rcs_assert( strlen( $within_limit ) > 1000000 && null === $error, 'positive control did not reach selector serialization' );
	$GLOBALS['rcs_response'] = str_repeat( '<div>', 27 ) . str_repeat( 'x', 40000 ) . str_repeat( '</div>', 27 );
	rcs_assert( '' === rcs_render( array( 'selector' => 'div' ) ) && 'output_too_large' === $error?->get_error_code(), 'overlapping matches did not reach the output budget' );
} );
rcs_case( 'deep documents fail before selector evaluation', function () {
	$error = null;
	add_action( 'remote_content_shortcode_error', function ( $failure ) use ( &$error ) { $error = $failure; } );
	$GLOBALS['rcs_response'] = str_repeat( '<div>', 200 ) . str_repeat( 'x', 40000 ) . str_repeat( '</div>', 200 );
	rcs_assert( '' === rcs_render( array( 'selector' => 'div' ) ) && 'html_too_complex' === $error?->get_error_code(), 'deep document did not reach the depth budget' );
} );
rcs_case( 'remove-only serialization respects the output limit', function () {
	$GLOBALS['rcs_response'] = '<p>' . str_repeat( '&', 300000 ) . '</p>';
	rcs_assert( '' === rcs_render( array( 'remove' => '.absent' ) ), 'whole-document serialization exceeded the output budget' );
} );
rcs_case( 'regex expansion has a bounded replacement count', function () {
	$GLOBALS['rcs_response'] = str_repeat( 'x', 2000 );
	rcs_assert( '' === rcs_render( array( 'find' => '~x~', 'replace' => 'y' ) ), 'replacement limit was ignored' );
} );
rcs_case( 'replacement backreferences preserve PHP semantics', function () {
	$GLOBALS['rcs_response'] = 'abc';
	foreach ( array( '$1', '${2}', '\\3', '$0', '\\0', '\\$1', '\\\\1', '${99}', 'x$99y', '$12', '${1}2', '$$1' ) as $replacement ) {
		Remote_Content_Shortcode_Budget::reset();
		$expected = preg_replace( '~(a)(b)(c)~', $replacement, 'abc' );
		$actual = rcs_render( array( 'find' => '~(a)(b)(c)~', 'replace' => $replacement ) );
		rcs_assert( $expected === $actual, 'replacement differs from PHP: ' . $replacement );
	}
} );
rcs_case( 'invalid regex fails quietly', function () {
	rcs_assert( '' === rcs_render( array( 'find' => '[' ) ), 'invalid regex did not return empty output' );
} );
rcs_case( 'zero response is preserved', function () {
	$GLOBALS['rcs_response'] = '0';
	rcs_assert( '0' === rcs_render(), 'zero response was lost' );
} );
rcs_case( 'HTTP errors return strings and expose diagnostic action', function () {
	$GLOBALS['rcs_response'] = new WP_Error( 'http_failure', 'private diagnostic' );
	$seen = null;
	add_action( 'remote_content_shortcode_error', function ( $error ) use ( &$seen ) { $seen = $error; } );
	rcs_assert( '' === rcs_render() && is_wp_error( $seen ), 'HTTP error was returned or not reported' );
} );
rcs_case( 'HTTP status failures are not rendered', function () {
	$GLOBALS['rcs_response'] = fn() => array( 'headers' => array(), 'body' => 'private error page', 'response' => array( 'code' => 403 ) );
	rcs_assert( '' === rcs_render(), 'error response was rendered' );
} );
rcs_case( 'failed public GET requests are cached briefly', function () {
	$GLOBALS['rcs_response'] = new WP_Error( 'http_failure', 'private diagnostic' );
	rcs_render( array( 'cache' => 'true' ) );
	rcs_render( array( 'cache' => 'true' ) );
	rcs_assert( 1 === count( $GLOBALS['rcs_requests'] ), 'failed request was repeated' );
} );
rcs_case( 'cache=false still retries failures', function () {
	$GLOBALS['rcs_response'] = new WP_Error( 'http_failure', 'private diagnostic' );
	rcs_render();
	rcs_render();
	rcs_assert( 2 === count( $GLOBALS['rcs_requests'] ), 'disabled cache suppressed a request' );
} );
rcs_case( 'cache varies with forwarded parameters', function () {
	$GLOBALS['rcs_response'] = fn( $args, $url ) => array( 'headers' => array(), 'body' => $url, 'response' => array( 'code' => 200 ) );
	$_GET['id'] = $_REQUEST['id'] = 'one';
	$a = rcs_render( array( 'params' => 'id', 'cache' => 'true' ) );
	$_GET['id'] = $_REQUEST['id'] = 'two';
	$b = rcs_render( array( 'params' => 'id', 'cache' => 'true' ) );
	rcs_assert( $a !== $b && str_contains( $b, 'two' ), 'different parameters reused cached data' );
} );
rcs_case( 'identical public GET requests are cached', function () {
	rcs_render( array( 'cache' => 'true' ) );
	rcs_render( array( 'cache' => 'true' ) );
	rcs_assert( 1 === count( $GLOBALS['rcs_requests'] ), 'public GET cache missed' );
} );
rcs_case( 'cached responses still apply each requested transformation', function () {
	$GLOBALS['rcs_response'] = '<p>First</p><div>Second</div>';
	$a = rcs_render( array( 'cache' => 'true', 'selector' => 'p' ) );
	$b = rcs_render( array( 'cache' => 'true', 'selector' => 'div' ) );
	rcs_assert( str_contains( $a, 'First' ) && str_contains( $b, 'Second' ) && 1 === count( $GLOBALS['rcs_requests'] ), 'cache bypassed transformations or reused transformed data' );
} );
rcs_case( 'responses fetched for signed-in users never reach the visitor cache', function () {
	wp_set_current_user( 1 );
	rcs_render( array( 'cache' => 'true' ) );
	wp_set_current_user( 0 );
	$GLOBALS['rcs_response'] = '<p>Public</p>';
	$visitor = rcs_render( array( 'cache' => 'true' ) );
	Remote_Content_Shortcode_Budget::reset();
	$GLOBALS['rcs_response'] = '<p>Later</p>';
	wp_set_current_user( 1 );
	$signed_in = rcs_render( array( 'cache' => 'true' ) );
	wp_set_current_user( 0 );
	rcs_assert( '<p>Public</p>' === $visitor && $visitor === $signed_in && 2 === count( $GLOBALS['rcs_requests'] ), 'a signed-in response was stored, or the public copy was ignored' );
} );
rcs_case( 'cache hits rerun the return filter', function () {
	$count = 0;
	add_filter( 'remote_content_shortcode_return', function ( $response ) use ( &$count ) { ++$count; return $response; } );
	rcs_render( array( 'cache' => 'true' ) );
	rcs_render( array( 'cache' => 'true' ) );
	rcs_assert( 2 === $count && 1 === count( $GLOBALS['rcs_requests'] ), 'cache skipped a return filter' );
} );
rcs_case( 'encoded shortcode attributes and quote placeholders still work', function () {
	$GLOBALS['rcs_response'] = '<p title="old">Hello</p>';
	$out = rcs_render( array( 'decode_atts' => '&quot;true&quot;', 'find' => '&quot;~%QUOT%old%QUOT%~&quot;', 'replace' => '&quot;%QUOT%new%QUOT%&quot;' ) );
	rcs_assert( str_contains( $out, 'title="new"' ), 'attribute decoding or quote placeholder failed' );
} );
rcs_case( 'POST responses are not shared through cache', function () {
	add_filter( 'remote_content_shortcode_allow_post_render', '__return_true' );
	rcs_render( array( 'cache' => 'true', 'method' => 'POST' ), 'first' );
	rcs_render( array( 'cache' => 'true', 'method' => 'POST' ), 'second' );
	remove_filter( 'remote_content_shortcode_allow_post_render', '__return_true' );
	rcs_assert( 2 === count( $GLOBALS['rcs_requests'] ) && 'second' === $GLOBALS['rcs_requests'][1]['args']['body'], 'POST response reused' );
} );
rcs_case( 'forwarded values cannot inject query arguments', function () {
	$_GET['id'] = $_REQUEST['id'] = 'value&admin=true';
	rcs_render( array( 'params' => 'id' ) );
	parse_str( wp_parse_url( $GLOBALS['rcs_requests'][0]['url'], PHP_URL_QUERY ), $query );
	rcs_assert( array( 'id' => 'value&admin=true' ) === $query, 'query value injected an argument' );
} );
rcs_case( 'missing query values do not inherit previous defaults', function () {
	rcs_render( array( 'params' => 'first=default,missing' ) );
	parse_str( wp_parse_url( $GLOBALS['rcs_requests'][0]['url'], PHP_URL_QUERY ), $query );
	rcs_assert( array( 'first' => 'default' ) === $query, 'missing value inherited a previous value' );
} );
rcs_case( 'array query parameters fail quietly', function () {
	$_GET['id'] = $_REQUEST['id'] = array( 'bad' );
	rcs_assert( '' === rcs_render( array( 'params' => 'id' ) ) && ! $GLOBALS['rcs_requests'], 'array parameter reached HTTP client' );
} );
rcs_case( 'array shortcode attributes fail quietly', function () {
	rcs_assert( '' === rcs_render( array( 'url' => array( 'bad' ) ) ) && ! $GLOBALS['rcs_requests'], 'array attribute was accepted' );
} );
foreach ( array( '', 'not a url', 'https://', 'https:///example.com', 'https://example.com:abc/', 'file:///etc/passwd', 'http://127.0.0.1/', 'http://[::1]/', 'http://169.254.169.254/latest/meta-data/', 'http://10.0.0.1/', 'https://user:pass@example.com/', 'http://100.64.0.1/', 'http://2130706433/' ) as $unsafe_url ) {
	rcs_case( 'reject unsafe URL ' . $unsafe_url, function () use ( $unsafe_url ) {
		rcs_assert( '' === rcs_render( array( 'url' => $unsafe_url ) ) && ! $GLOBALS['rcs_requests'], 'unsafe URL reached HTTP client' );
	} );
}
rcs_case( 'URL filters cannot introduce private destinations', function () {
	add_filter( 'remote_content_shortcode_url', fn() => 'http://127.0.0.1/' );
	rcs_assert( '' === rcs_render() && ! $GLOBALS['rcs_requests'], 'URL filter bypassed validation' );
} );
rcs_case( 'redirect to private destination is rejected', function () {
	$GLOBALS['rcs_response'] = fn() => array( 'headers' => array( 'location' => 'http://127.0.0.1/private' ), 'body' => '', 'response' => array( 'code' => 302 ) );
	rcs_assert( '' === rcs_render() && 1 === count( $GLOBALS['rcs_requests'] ) && 0 === $GLOBALS['rcs_requests'][0]['args']['redirection'], 'private redirect was delegated to HTTP transport' );
} );
rcs_case( 'public GET redirects are followed', function () {
	$GLOBALS['rcs_response'] = function ( $args, $url ) {
		return str_ends_with( $url, '/content' ) ? array( 'headers' => array( 'location' => '/next' ), 'body' => '', 'response' => array( 'code' => 302 ) ) : array( 'headers' => array(), 'body' => 'redirected', 'response' => array( 'code' => 200 ) );
	};
	rcs_assert( 'redirected' === rcs_render() && 2 === count( $GLOBALS['rcs_requests'] ), 'safe redirect failed' );
} );
rcs_case( 'requests bound time and response size', function () {
	rcs_render( array( 'timeout' => '99999' ) );
	$args = $GLOBALS['rcs_requests'][0]['args'];
	rcs_assert( $args['timeout'] <= 30 && isset( $args['limit_response_size'] ) && $args['limit_response_size'] <= 1048576 && true === $args['sslverify'], 'request limits missing' );
} );
rcs_case( 'oversized remote responses are rejected', function () {
	$GLOBALS['rcs_response'] = str_repeat( 'x', 1048576 );
	rcs_assert( '' === rcs_render(), 'oversized body was accepted' );
} );
rcs_case( 'POST redirects are refused', function () {
	add_filter( 'remote_content_shortcode_allow_post_render', '__return_true' );
	$GLOBALS['rcs_response'] = fn() => array( 'headers' => array( 'location' => 'https://example.org/next' ), 'body' => '', 'response' => array( 'code' => 302 ) );
	rcs_assert( '' === rcs_render( array( 'method' => 'POST' ), 'private body' ) && 1 === count( $GLOBALS['rcs_requests'] ), 'POST redirect was allowed' );
} );
rcs_case( 'unconfigured credentials are rejected', function () {
	update_option( 'rcs_test_secret', 'alice:secret' );
	rcs_assert( '' === rcs_render( array( 'userpwd' => 'rcs_test_secret' ) ) && ! $GLOBALS['rcs_requests'], 'unconfigured credential name was accepted' );
} );
function rcs_auth( $type = 'option', $key = 'rcs_test_secret', $post_id = 0 ) {
	add_filter( 'remote_content_shortcode_credentials', fn() => array( 'api' => array( 'origin' => 'https://example.com', 'path' => '/content', 'type' => $type, 'key' => $key, 'post_id' => $post_id ) ) );
}
rcs_case( 'configured option credentials work', function () {
	update_option( 'rcs_test_secret', 'alice:secret' );
	rcs_auth();
	rcs_render( array( 'userpwd' => 'api' ) );
	rcs_assert( 'Basic ' . base64_encode( 'alice:secret' ) === ( $GLOBALS['rcs_requests'][0]['args']['headers']['Authorization'] ?? null ), 'option credentials not resolved' );
} );
rcs_case( 'configured post metadata uses the correct post and key', function () {
	$id = wp_insert_post( array( 'post_title' => 'Credential test', 'post_status' => 'draft' ) );
	$GLOBALS['post'] = get_post( $id );
	update_post_meta( $id, '_rcs_test_secret', 'bob:secret' );
	rcs_auth( 'post_meta', '_rcs_test_secret', $id );
	rcs_render( array( 'userpwd' => 'api' ) );
	rcs_assert( 'Basic ' . base64_encode( 'bob:secret' ) === ( $GLOBALS['rcs_requests'][0]['args']['headers']['Authorization'] ?? null ), 'post metadata credentials not resolved' );
	wp_delete_post( $id, true );
	unset( $GLOBALS['post'] );
} );
rcs_case( 'configured constant credentials work', function () {
	define( 'RCS_TEST_SECRET', 'carol:secret' );
	rcs_auth( 'constant', 'RCS_TEST_SECRET' );
	rcs_render( array( 'userpwd' => 'api' ) );
	rcs_assert( 'Basic ' . base64_encode( 'carol:secret' ) === ( $GLOBALS['rcs_requests'][0]['args']['headers']['Authorization'] ?? null ), 'constant credentials not resolved' );
} );
rcs_case( 'credentials cannot be sent to another origin', function () {
	rcs_auth();
	rcs_assert( '' === rcs_render( array( 'url' => 'https://example.org/content', 'userpwd' => 'api' ) ) && ! $GLOBALS['rcs_requests'], 'credentials sent to another origin' );
} );
rcs_case( 'credentials cannot be sent over HTTP', function () {
	rcs_auth();
	rcs_assert( '' === rcs_render( array( 'url' => 'http://example.com/content', 'userpwd' => 'api' ) ) && ! $GLOBALS['rcs_requests'], 'credentials sent without HTTPS' );
} );
rcs_case( 'credentials cannot be used at another endpoint', function () {
	rcs_auth();
	rcs_assert( '' === rcs_render( array( 'url' => 'https://example.com/echo', 'userpwd' => 'api' ) ) && ! $GLOBALS['rcs_requests'], 'credential endpoint restriction was ignored' );
} );
rcs_case( 'credential aliases default to GET only', function () {
	update_option( 'rcs_test_secret', 'alice:secret' );
	rcs_auth();
	rcs_assert( '' === rcs_render( array( 'method' => 'POST', 'userpwd' => 'api' ), 'operation' ) && ! $GLOBALS['rcs_requests'], 'credential alias allowed an unconfigured POST' );
} );
rcs_case( 'authenticated responses are not shared through cache', function () {
	update_option( 'rcs_test_secret', 'alice:secret' );
	rcs_auth();
	rcs_render( array( 'userpwd' => 'api', 'cache' => 'true' ) );
	rcs_render( array( 'userpwd' => 'api', 'cache' => 'true' ) );
	rcs_assert( 2 === count( $GLOBALS['rcs_requests'] ), 'authenticated data cached' );
} );
rcs_case( 'authenticated redirects are refused', function () {
	update_option( 'rcs_test_secret', 'alice:secret' );
	rcs_auth();
	$GLOBALS['rcs_response'] = fn() => array( 'headers' => array( 'location' => 'https://example.org/steal' ), 'body' => '', 'response' => array( 'code' => 302 ) );
	rcs_assert( '' === rcs_render( array( 'userpwd' => 'api' ) ) && 1 === count( $GLOBALS['rcs_requests'] ) && 0 === $GLOBALS['rcs_requests'][0]['args']['redirection'], 'authenticated redirect was allowed' );
} );
rcs_case( 'SyntaxHighlighter integration does not execute unrelated shortcodes', function () {
	$body = '<span title="[rcs_unrelated]">Body</span>';
	$unrelated_calls = 0;
	$received = array();
	$filter = static function ( $output, $tag ) {
		return 'remote_content' === $tag ? '<b>' . $output . '</b>' : $output;
	};
	add_shortcode( 'rcs_unrelated', static function () use ( &$unrelated_calls ) { ++$unrelated_calls; return 'executed'; } );
	add_shortcode( 'remote_content', static function ( $atts, $content, $tag ) use ( &$received ) {
		$received[] = array( $atts, $content, $tag );
		return 'Rendered';
	} );
	add_filter( 'do_shortcode_tag', $filter, 10, 2 );
	try {
		$input = '&#x5B;rcs_unrelated] &#x5B;remote_content method="POST"]' . $body . '[/remote_content]';
		$out = apply_filters( 'syntaxhighlighter_htmlresult', $input );
		rcs_assert( wp_kses_post( '&#x5B;rcs_unrelated] <b>Rendered</b>' ) === $out, 'highlighter output or output filter changed' );
		rcs_assert( '[remote_content]' === apply_filters( 'syntaxhighlighter_htmlresult', '[[remote_content]]' ), 'escaped shortcode was not preserved' );
		rcs_assert( array( array( array( 'method' => 'POST' ), $body, 'remote_content' ) ) === $received, 'registered callback did not receive the original shortcode attributes and body' );
		rcs_assert( 0 === $unrelated_calls, 'unrelated shortcode executed' );
	} finally {
		remove_filter( 'do_shortcode_tag', $filter, 10 );
		remove_shortcode( 'rcs_unrelated' );
		RemoteContentShortcode::get_instance()->add_shortcode();
	}
} );

/** A response with its own content type, for the encoding cases. */
function rcs_typed_response( $type, $body ) {
	return static fn() => array( 'headers' => $type ? array( 'content-type' => $type ) : array(), 'body' => $body, 'response' => array( 'code' => 200 ) );
}
rcs_case( 'imported text and fallbacks never run as local shortcodes', function () {
	$ran = 0;
	$block = static fn( $atts ) => '<!-- wp:remote-content-shortcode/remote-content ' . wp_json_encode( $atts + array( 'cache' => false ) ) . ' /-->';
	$GLOBALS['rcs_response'] = '<p>Type [rcs_unrelated] or &#91;rcs_unrelated&#93; here</p>';
	add_shortcode( 'rcs_unrelated', static function () use ( &$ran ) { ++$ran; return 'executed'; } );
	try {
		$out = apply_filters( 'the_content', $block( array( 'url' => 'https://example.com/content' ) ) );
		rcs_assert( 1 === count( $GLOBALS['rcs_requests'] ) && 2 === substr_count( html_entity_decode( $out ), '[rcs_unrelated]' ), 'the block lost imported brackets' );
		apply_filters( 'the_content', $block( array( 'url' => 'file:///none', 'fallback' => '[rcs_unrelated]' ) ) );
		// A post shown inside another page passes through do_shortcode() twice.
		do_shortcode( do_shortcode( '[remote_content url="https://example.com/content" cache="false"]' ) );
		rcs_assert( 0 === $ran, 'remote text ran a local shortcode' );
	} finally { remove_shortcode( 'rcs_unrelated' ); }
} );
rcs_case( 'child selectors and shortcodes on several lines survive WordPress formatting', function () {
	$GLOBALS['rcs_response'] = '<main><p>Kept</p></main><p>Other</p>';
	$code = "[remote_content\n  url=\"https://example.com/content\"\n  selector=\"main > p\"\n  remove='div > p'\n  cache=\"false\"]";
	foreach ( array(
		'Classic editor' => $code,
		'Classic editor with Windows line ends' => str_replace( "\n", "\r\n", $code ),
		'Classic editor as an author' => str_replace( '>', '&gt;', $code ),
		'Shortcode block' => "<!-- wp:shortcode -->\n$code\n<!-- /wp:shortcode -->",
		'Remote content block as an author' => '<!-- wp:remote-content-shortcode/remote-content {"url":"https://example.com/content","selector":"main &gt; p","cache":false} /-->',
	) as $place => $content ) {
		$out = apply_filters( 'the_content', $content );
		rcs_assert( str_contains( $out, '<p>Kept</p>' ) && ! str_contains( $out, 'Other' ), "the import was lost in: $place" );
	}
	rcs_assert( str_contains( apply_filters( 'widget_text_content', $code ), '<p>Kept</p>' ), 'the import was lost in a Text widget' );
	foreach ( array( '[remote_contents a="x > y"] text', '<a href="/news">[remote_content url="https://example.com/content"]</a>', '[remote_content fallback=\'<a href="https://example.com/">Read it there</a>\']' ) as $other ) {
		rcs_assert( $other === RemoteContentShortcode::get_instance()->protect_shortcodes( $other ), "unrelated content changed: $other" );
	}
	rcs_assert( null === RemoteContentShortcode::get_instance()->protect_shortcodes( null ), 'a malformed content filter was not passed on' );
} );
rcs_case( 'every attribute and POST body reaches the import as the author wrote it', function () {
	add_filter( 'remote_content_shortcode_allow_post_render', '__return_true' );
	$GLOBALS['rcs_response'] = '<main>Price -> 42</main>';
	$places = array(
		'Classic editor' => static fn( $code ) => apply_filters( 'the_content', $code ),
		'Shortcode block' => static fn( $code ) => apply_filters( 'the_content', "<!-- wp:shortcode -->\n$code\n<!-- /wp:shortcode -->" ),
		'nested Shortcode block' => static fn( $code ) => apply_filters( 'the_content', "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:shortcode -->\n$code\n<!-- /wp:shortcode --></div>\n<!-- /wp:group -->" ),
		'Text widget' => static fn( $code ) => apply_filters( 'widget_text_content', $code ),
		'Block widget' => static fn( $code ) => apply_filters( 'widget_block_content', "<!-- wp:shortcode -->\n$code\n<!-- /wp:shortcode -->" ),
	);
	$tag = '[remote_content url="https://example.com/content" cache=false';
	foreach ( array(
		$tag . ' find="~ -> ~" replace=": "]' => 'Price: 42', $tag . ' find="~42~" replace="43 > 42"/]' => '43 &gt; 42', $tag . ' find="~(?<=Price)~" replace="!"]' => 'Price! ',
		$tag . " find=\"~42~\" replace='<p>\"One\"</p>']" => '<p>"One"</p>', $tag . ' find="~42~" replace="&amp;lt; > 1"]' => '&amp;lt; &gt; 1',
		$tag . ' selector=".none" fallback="<p>None</p>"]' => '<p>None</p>', "[remote_content\n url=\"https://example.com/content\"\n cache=\"false\"]" => 'Price',
		$tag . ' decode_atts="false" find="~42~" replace="a > b"]' => 'a &gt; b', $tag . ' replace="a > b"][/remote_content]' => 'Price', $tag . ' fallback="a > b"]ignored[/remote_content]' => 'Price',
	) as $code => $expected ) {
		foreach ( $places as $place => $render ) {
			Remote_Content_Shortcode_Budget::reset();
			$out = $render( $code );
			rcs_assert( str_contains( $out, $expected ) && ! str_contains( $out, 'remote_content' ) && ! str_contains( $out, 'ignored' ), "$place changed $code into $out" );
		}
	}
	$encoded = '[remote_content decode_atts="true" url="&quot;https://example.com/content&quot;" method="&quot;POST&quot;" cache="&quot;false&quot;"]';
	foreach ( array( $tag . ' method="post"]', $encoded ) as $open ) {
		foreach ( array( '{"it\'s": [1, "a -- b"]}', "{\n\"q\": \"c\\d\"\n\n}", 'a=1&b=<b>2</b>' ) as $body ) {
			foreach ( $places as $place => $render ) {
				Remote_Content_Shortcode_Budget::reset();
				$GLOBALS['rcs_requests'] = array();
				$render( $open . $body . '[/remote_content]' );
				rcs_assert( $body === ( $GLOBALS['rcs_requests'][0]['args']['body'] ?? null ), "$place sent " . wp_json_encode( $GLOBALS['rcs_requests'][0]['args']['body'] ?? null ) );
			}
		}
	}
	$example = '[' . $tag . ' replace="a > b"]]';
	rcs_assert( $example === RemoteContentShortcode::get_instance()->protect_shortcodes( $example ), 'an example shown as text was encoded' );
	$other = array( 'render_callback' => 'strtoupper' );
	rcs_assert( $other === RemoteContentShortcode::get_instance()->protect_shortcode_block( $other, 'core/html' ), 'another block was changed' );
} );
rcs_case( 'a shortcode pasted as text works although WordPress turned its address into a link', function () {
	$GLOBALS['rcs_response'] = '<main><p>Kept</p></main><p>Other</p>';
	$link = static fn( $href, $text ) => '<a href="' . $href . '">' . $text . '</a>';
	$url = 'https://example.com/content?a=1&amp;b=2';
	foreach ( array(
		'more attributes follow' => '[remote_content url="' . $link( $url, $url ) . '" selector="main" cache="false"]',
		'the address is last' => '<p>[remote_content cache="false" selector="main" url="' . $link( 'https://example.com/content?a=1&amp;b=2%22%5D', $url . '"]' ) . '</p>',
		'encoded values' => '[remote_content decode_atts="true" url="&quot;' . $link( $url, $url ) . '&quot;" selector="&quot;main&quot;" cache="&quot;false&quot;"]',
		'several lines' => "<!-- wp:shortcode -->\n[remote_content\nurl=\"" . $link( $url, $url ) . "\"\nselector=\"main\"\ncache=\"false\"\n]\n<!-- /wp:shortcode -->",
	) as $case => $content ) {
		$out = apply_filters( 'the_content', $content );
		rcs_assert( str_contains( $out, '<p>Kept</p>' ) && ! str_contains( $out, 'Other' ) && 'https://example.com/content?a=1&b=2' === end( $GLOBALS['rcs_requests'] )['url'], "the pasted import was lost when $case" );
	}
} );
rcs_case( 'text in other encodings reaches every mode as UTF-8', function () {
	$text = 'Café “x” – 20 €';
	$latin = "Caf\xE9 \x93x\x94 \x96 20 \x80";
	$page = static fn( $content, $meta = '' ) => '<html><head>' . $meta . '<title>T</title></head><body><main><p>' . $content . '</p><nav>N</nav></main></body></html>';
	foreach ( array(
		'header' => array( 'text/html; charset=windows-1252', $page( $latin ), $text ),
		'Latin 1 label' => array( 'text/html; charset="ISO-8859-1"', $page( $latin ), $text ),
		'meta element' => array( 'text/html', $page( $latin, '<meta charset=windows-1252>' ), $text ),
		'no label' => array( '', $page( $latin ), $text ),
		'unknown label' => array( 'text/html; charset=HTML-ENTITIES', $page( $latin ), $text ),
		'undefined byte' => array( 'text/html; charset=windows-1252', $page( $latin . "\x81" ), $text . "\u{FFFD}" ),
		'UTF-8 with an old meta element' => array( 'text/html; charset=iso-8859-1', $page( $text, '<meta http-equiv="Content-Type" content="text/html; charset=iso-8859-1">' ), $text ),
		'UTF-8 byte order mark' => array( 'text/html', "\xEF\xBB\xBF" . $page( $text ), $text ),
		'UTF-16 little endian' => array( 'text/html', "\xFF\xFE" . iconv( 'UTF-8', 'UTF-16LE', $page( $text ) ), $text ),
		'UTF-16 big endian' => array( 'text/html', "\xFE\xFF" . iconv( 'UTF-8', 'UTF-16BE', $page( $text ) ), $text ),
		'UTF-16LE without BOM' => array( 'text/html; charset=utf-16le', iconv( 'UTF-8', 'UTF-16LE', $page( 'Town' ) ), 'Town' ),
		'UTF-16BE without BOM' => array( 'text/html; charset=utf-16be', iconv( 'UTF-8', 'UTF-16BE', $page( 'Town' ) ), 'Town' ),
		'Cyrillic' => array( 'text/html; charset=windows-1251', $page( iconv( 'UTF-8', 'CP1251', 'Привет' ) ), 'Привет' ),
		'Cyrillic after charset comment' => array( 'text/html', '<!-- charset=utf-8 -->' . $page( iconv( 'UTF-8', 'CP1251', 'Привет' ), '<meta charset="windows-1251">' ), 'Привет' ),
		'disabled meta tag' => array( 'text/html', $page( iconv( 'UTF-8', 'CP1251', 'Привет' ), "<!-- old setting\n<meta charset=utf-8> --><meta charset=windows-1251>" ), 'Привет' ),
		'Polish' => array( 'application/xhtml+xml', $page( iconv( 'UTF-8', 'ISO-8859-2', 'Łódź' ), '<?xml version="1.0" encoding="iso-8859-2"?>' ), 'Łódź' ),
		'Central European with an invalid byte' => array( 'text/html; charset=windows-1250', $page( iconv( 'UTF-8', 'CP1250', 'Łódź' ) . "\x81" ), 'Łódź' ),
		'non-string content type header' => array( array( 'text/html; charset=windows-1252' ), $page( $latin ), $text ),
		'Japanese' => array( 'text/html; charset=Shift_JIS', $page( iconv( 'UTF-8', 'CP932', '日本語' ) ), '日本語' ),
		'Japanese with a broken character' => array( 'text/html; charset=Shift_JIS', $page( iconv( 'UTF-8', 'CP932', '日本語' ) . "\xFF" ), '日本語' ),
		'cut UTF-8' => array( 'text/html; charset=utf-8', $page( $text . "\xC3" ), $text . "\u{FFFD}" ),
		'cut UTF-8 without a label' => array( '', $page( $text . "\xC3" ), $text . "\u{FFFD}" ),
	) as $source => list( $type, $body, $expected ) ) {
		$GLOBALS['rcs_response'] = rcs_typed_response( $type, $body );
		foreach ( array( 'unchanged' => array(), 'selected' => array( 'selector' => 'p' ), 'reduced' => array( 'remove' => 'nav' ), 'rewritten' => array( 'rewrite_urls' => 'true' ), 'plain' => array( 'strip_tags' => 'true' ) ) as $mode => $atts ) {
			Remote_Content_Shortcode_Budget::reset();
			$out = rcs_render( $atts );
			rcs_assert( str_contains( $out, $expected ), "$source, $mode: " . substr( wp_json_encode( $out, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE ), 0, 200 ) );
		}
	}
} );
rcs_case( 'only text is converted, it stays within the size limit, and it can be cached', function () {
	$fetch = static function ( $type, $body ) {
		$GLOBALS['rcs_response'] = rcs_typed_response( $type, $body );
		return RemoteContentShortcode::get_instance()->fetch_source( array( 'url' => 'https://example.com/content' ) );
	};
	rcs_assert( '{"city":"Orléans"}' === $fetch( 'application/json; charset=iso-8859-1', "{\"city\":\"Orl\xE9ans\"}" )['body'], 'JSON stayed unreadable' );
	rcs_assert( "\x89PNG\xFF" === $fetch( 'image/png', "\x89PNG\xFF" )['body'], 'an image was changed' );
	rcs_assert( "PK\x03\x04\x80" === $fetch( 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', "PK\x03\x04\x80" )['body'], 'a long binary media type was altered' );
	$large = $fetch( 'text/html; charset=windows-1252', str_repeat( "\x80", 400000 ) );
	rcs_assert( is_wp_error( $large ) && 'response_too_large' === $large->get_error_code(), 'converted text passed the size limit' );
	$GLOBALS['rcs_requests'] = array();
	$GLOBALS['rcs_response'] = rcs_typed_response( 'text/html; charset=windows-1252', "<p>Caf\xE9</p>" );
	rcs_assert( '<p>Café</p>' === rcs_render( array( 'cache' => 'true' ) ) && '<p>Café</p>' === rcs_render( array( 'cache' => 'true' ) ) && 1 === count( $GLOBALS['rcs_requests'] ), 'the converted response was not cached' );
} );
rcs_case( 'rewriting a full page keeps the body without the source title', function () {
	$GLOBALS['rcs_response'] = '<!doctype html><html><head><title>Page title</title></head><body><a href="article">Read more</a></body></html>';
	$atts = array( 'rewrite_urls' => 'true' );
	rcs_assert( '<a href="https://example.com/article">Read more</a>' === trim( rcs_render( $atts ) ), 'rewriting included metadata or lost the link' );
	rcs_assert( 'Read more' === rcs_render( $atts + array( 'strip_tags' => 'true' ) ), 'plain text included the source title' );
} );
rcs_case( 'code, comments and the document head are not shown as text', function () {
	$GLOBALS['rcs_response'] = "<html><HEAD><title>Title</title><style>a>b{color:red}</style></HEAD><body><!-- old <b>promo</b>\n--><script type=\"application/ld+json\">{\"a\":\"</p>\"}</script><p>Text</p><template><p>Later</p></template><noscript>Kept</noscript><!--[if lt IE 9]><p>Upgrade</p><![endif]--><!----><script>track('a>b')</script ></body></html>";
	rcs_assert( '<p>Text</p>Kept' === trim( rcs_render() ), 'hidden source text is visible: ' . rcs_render() );
	rcs_assert( "Text\nKept" === trim( rcs_render( array( 'strip_tags' => 'true' ) ) ), 'plain text includes hidden source text' );
	$GLOBALS['rcs_response'] = '<head><title>Title</title><body><p>Text</p><header>Top</header>';
	rcs_assert( str_contains( rcs_render(), '<p>Text</p><header>Top</header>' ), 'a head without an end tag removed the page' );
	$GLOBALS['rcs_response'] = '<p>Text</p><script>var unfinished = "<p>No</p>"';
	rcs_assert( '<p>Text</p>' === rcs_render(), 'an unfinished script was shown' );
	$GLOBALS['rcs_response'] = '<p>Keep</p><template><template>A</template><p>Hidden</p></template><p>After</p><template><p>Unclosed</p>';
	rcs_assert( '<p>Keep</p><p>After</p>' === rcs_render(), 'nested or unclosed template content leaked: ' . rcs_render() );
	foreach ( array(
		'<title>Hidden</title><p>Text</p>', '<svg><title>Hidden</title></svg><p>Text</p>', '<svg><title/></svg><p>Text</p>', '<iframe src="/x">Hidden</iframe><p>Text</p>', '<iframe src="/x"/><p>Text</p>',
		'<noembed><p>Hidden</p></noembed><p>Text</p>', '<noframes><p>Hidden</p></noframes><p>Text</p>', '<iframe src="/x"><p>Text</p>',
	) as $html ) {
		Remote_Content_Shortcode_Budget::reset();
		$GLOBALS['rcs_response'] = $html;
		rcs_assert( '<p>Text</p>' === rcs_render() && 'Text' === trim( rcs_render( array( 'strip_tags' => 'true' ) ) ), 'hidden text was shown or the page was lost: ' . $html . ' became ' . rcs_render() );
	}
} );
rcs_case( 'a site that allows iframes keeps imported ones from trusted origins', function () {
	add_filter( 'wp_kses_allowed_html', $allow = static fn( $tags ) => $tags + array( 'iframe' => array( 'src' => true ) ) );
	add_filter( 'remote_content_shortcode_resource_origins', $trust = static fn() => array( 'https://video.example.com' ) );
	try {
		$GLOBALS['rcs_response'] = '<iframe src="https://video.example.com/1"></iframe><iframe src="https://evil.test/"></iframe><p>Text</p>';
		rcs_assert( '<iframe src="https://video.example.com/1"></iframe><iframe></iframe><p>Text</p>' === rcs_render(), 'an allowed iframe was lost: ' . rcs_render() );
	} finally { remove_filter( 'wp_kses_allowed_html', $allow ); remove_filter( 'remote_content_shortcode_resource_origins', $trust ); }
} );
rcs_case( 'noscript tags and malformed drawings do not hide the rest of the page', function () {
	foreach ( array( '<noscript><i>In</i></noscript>', '<svg viewBox="0 0 1 1"><path d="M0 0"><i>In</i></svg>', '<svg><foreignObject><i>In</i></foreignObject></svg>' ) as $html ) {
		$GLOBALS['rcs_response'] = '<p>Before</p>' . $html . '<p>After</p>';
		rcs_assert( '<p>Before</p><i>In</i><p>After</p>' === rcs_render(), 'the page was cut short: ' . rcs_render() );
	}
} );
rcs_case( 'a page that spent its own time does not report the source as down', function () {
	$deadline = new ReflectionProperty( Remote_Content_Shortcode_Budget::class, 'deadline' );
	$atts = array( 'cache' => 'true', 'timeout' => 10 );
	$GLOBALS['rcs_response'] = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
	$deadline->setValue( null, microtime( true ) + 2 );
	rcs_assert( '' === rcs_render( $atts ) && 'request_timeout' === RemoteContentShortcode::get_instance()->last_error(), 'the late import did not time out' );
	Remote_Content_Shortcode_Budget::reset();
	$GLOBALS['rcs_response'] = '<p>Healthy</p>';
	rcs_assert( '<p>Healthy</p>' === rcs_render( $atts ), 'the next visitor was served the timeout of another page' );
	// A source that uses its full time is remembered, so visitors do not queue behind it.
	$atts['url'] = 'https://example.com/slow';
	$GLOBALS['rcs_response'] = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
	rcs_render( $atts );
	$requests = count( $GLOBALS['rcs_requests'] );
	rcs_render( $atts );
	rcs_assert( $requests === count( $GLOBALS['rcs_requests'] ), 'a slow source was asked again at once' );
} );
rcs_case( 'relative addresses follow the base element of the source', function () {
	$rewrite = array( 'rewrite_urls' => 'true', 'selector' => 'a' );
	foreach ( array(
		'<base href="/root/">' => 'https://example.com/root/next', '<base target="_blank"><base href="/a/"><base href="/b/">' => 'https://example.com/a/next',
		'<base href="https://evil.test/">' => 'https://example.com/next', '<base href="http://example.com/x/">' => 'https://example.com/next', '<base href="#x">' => 'https://example.com/next', '<base>' => 'https://example.com/next',
		'<!-- <base href="/no/"> -->' => 'https://example.com/next',
	) as $base => $expected ) {
		Remote_Content_Shortcode_Budget::reset();
		$GLOBALS['rcs_response'] = '<html><head>' . $base . '</head><body><a href="next">Next</a></body></html>';
		rcs_assert( '<a href="' . $expected . '">Next</a>' === rcs_render( $rewrite ), $base . ' gave ' . rcs_render( $rewrite ) );
	}
	add_filter( 'remote_content_shortcode_resource_origins', $trust = static fn() => array( 'https://example.com' ) );
	try {
		$GLOBALS['rcs_response'] = '<head><base href="/media/"></head><body><img src="a.png" alt="a"></body>';
		rcs_assert( str_contains( rcs_render(), 'src="https://example.com/media/a.png"' ), 'an image ignored the base element' );
	} finally { remove_filter( 'remote_content_shortcode_resource_origins', $trust ); }
} );
rcs_case( 'Interactivity directives and reassembled block comments are stripped', function () {
	$GLOBALS['rcs_response'] = '<div data-wp-interactive="core/image" data-wp-context=\'{"x":1}\' data-wp-style--position="fixed" data-wp-class--overlay="state.on" data-keep="ok"><img data-wp-bind--src="state.img" alt="a"><p>Safe</p></div>'
		. '<!<script></script>-- wp:latest-posts /-->'
		. '<!<!--x-->-- wp:rss {"feedURL":"https://evil.example/x"} /-->'
		. "<!\0-- wp:paragraph --><p>Ok</p>";
	$out = rcs_render();
	rcs_assert( ! str_contains( $out, 'data-wp-' ) && str_contains( $out, 'data-keep="ok"' ), 'Interactivity attributes survived or safe data-* was lost: ' . $out );
	rcs_assert( ! str_contains( $out, '<!--' ) && str_contains( $out, '<p>Safe</p>' ) && str_contains( $out, '<p>Ok</p>' ), 'reassembled HTML comment survived: ' . $out );
	// In a block template or template part, do_shortcode() runs before do_blocks().
	$ran_block = 0;
	register_block_type( 'rcs-test/remote-block', array( 'api_version' => 3, 'render_callback' => static function () use ( &$ran_block ) { ++$ran_block; return 'EXECUTED'; } ) );
	try {
		$GLOBALS['rcs_response'] = '<!-- wp:rcs-test/remote-block /--><!<script></script>-- wp:rcs-test/remote-block /--><p>Visible</p>';
		$template_out = do_blocks( do_shortcode( '[remote_content url="https://example.com/content" cache="false"]' ) );
		rcs_assert( 0 === $ran_block && '<p>Visible</p>' === $template_out, 'remote block comment executed in template: ' . $template_out );
	} finally {
		unregister_block_type( 'rcs-test/remote-block' );
	}
	$fallback = rcs_render( array( 'url' => 'file:///none', 'fallback' => '<p>Down</p><!-- wp:latest-posts /--><!-- unclosed' ) );
	rcs_assert( ! str_contains( $fallback, '<!--' ) && str_starts_with( $fallback, '<p>Down</p>' ) && ! str_contains( $fallback, 'wp:latest-posts' ), 'HTML comment survived in fallback: ' . $fallback );
	// Expanding '[' to '&#091;' can push sanitized output past 1 MiB.
	$error = null;
	add_action( 'remote_content_shortcode_error', function ( $failure ) use ( &$error ) { $error = $failure; } );
	$GLOBALS['rcs_response'] = str_repeat( '[', 200000 );
	rcs_assert( '' === rcs_render() && 'output_too_large' === $error?->get_error_code(), 'post-sanitization output size limit was not enforced' );
} );
rcs_case( 'author-saved blocks decode escaped selectors and lookbehind patterns', function () {
	$old_user = get_current_user_id();
	$author = wp_insert_user( array( 'user_login' => 'rcs-reg-author-' . wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'author' ) );
	rcs_assert( ! is_wp_error( $author ), 'could not create author fixture' );
	$post_id = 0;
	try {
		wp_set_current_user( $author );
		$block = serialize_block( array(
			'blockName' => 'remote-content-shortcode/remote-content',
			'attrs' => array(
				'url' => 'https://example.com/content',
				'selector' => 'main > a[href*="?x&y"]',
				'remove' => 'aside > span',
				'find' => '~(?<=Price: )\d+~',
				'replace' => '99',
				'cache' => false,
			),
			'innerBlocks' => array(),
			'innerHTML' => '',
			'innerContent' => array(),
		) );
		$post_id = wp_insert_post( array( 'post_title' => 'Author selector test', 'post_status' => 'publish', 'post_content' => wp_slash( $block ) ), true );
		rcs_assert( ! is_wp_error( $post_id ), 'could not save author post' );
		wp_set_current_user( 0 );
		$GLOBALS['rcs_response'] = '<main><a href="https://example.com/?x&amp;y">Price: 42</a><aside><span>Drop</span></aside></main>';
		$rendered = apply_filters( 'the_content', get_post_field( 'post_content', $post_id ) );
		rcs_assert( str_contains( $rendered, 'Price: 99' ) && ! str_contains( $rendered, 'Drop' ), 'author-saved selector or lookbehind failed: ' . $rendered );
	} finally {
		if ( $post_id ) { wp_delete_post( $post_id, true ); }
		wp_set_current_user( $old_user );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $author );
	}
} );
rcs_case( 'addresses that cannot work are removed, not broken', function () {
	add_filter( 'remote_content_shortcode_resource_origins', $trust = static fn() => array( 'https://example.com' ) );
	try {
		$GLOBALS['rcs_response'] = '<a href="javascript:void(0)">Menu</a><a href="java&#9;script:x">Tab</a><a href="data:text/html,x">Data</a><img src="data:image/gif;base64,R0lG" alt="a"><img alt="b" src="/b c.png">';
		rcs_assert( '<a>Menu</a><a>Tab</a><a>Data</a><img alt="a"><img alt="b" src="https://example.com/b%20c.png">' === rcs_render(), 'an unusable address was rewritten: ' . rcs_render() );
	} finally { remove_filter( 'remote_content_shortcode_resource_origins', $trust ); }
	$GLOBALS['rcs_response'] = '<p data-a="1  2" data-wp-x="1" data-wp-y="2" title="b  c">a  b  </p><p data-b="1" data-wp-z="3">x</p>';
	$out = rcs_render();
	rcs_assert( str_contains( $out, 'title="b  c">a  b  </p>' ) && str_contains( $out, '<p data-b="1">' ) && ! preg_match( '~  (?:title|data)|" +>~', $out ), 'removed attributes left gaps or changed a value: ' . $out );
	// KSES in WordPress 7.2 keeps the escaping of a value, so a scheme can stay encoded.
	foreach ( array( '"javascript:x(\'1\')"', "'javascript:x'", 'javascript:x', '" JaVaScRiPt :x"', '"java&#115;cript:x"', '"javascript&colon;x"', '"&#x6a;avascript:x"', '"&#100;ata:text/html,x"', '"blob:x"' ) as $address ) {
		Remote_Content_Shortcode_Budget::reset();
		foreach ( array( 'href' => 'a', 'cite' => 'q' ) as $attribute => $name ) {
			$GLOBALS['rcs_response'] = "<$name title=\"t\" $attribute=$address>Text</$name>";
			$out = rcs_render();
			$tag = new WP_HTML_Tag_Processor( $out );
			rcs_assert( $tag->next_tag( $name ) && ! preg_match( '/^\s*(?:javascript|data|blob)\s*:/i', (string) $tag->get_attribute( $attribute ) ), 'an unsafe address survived: ' . $out );
			// Before WordPress 7.2, KSES did not know this entity and made the address relative.
			rcs_assert( 'cite' === $attribute || str_contains( $address, '&colon;' ) || '<a title="t">Text</a>' === $out, 'a link without a usable address kept it: ' . $out );
		}
	}
	$GLOBALS['rcs_response'] = '<code>&lt;a href="javascript:x"&gt;</code>';
	rcs_assert( str_contains( html_entity_decode( rcs_render() ), '<a href="javascript:x">' ), 'visible sample code was changed' );
} );
rcs_case( 'several matches and text blocks stay apart', function () {
	$GLOBALS['rcs_response'] = '<ul><li>One</li><li>Two<br>Three</li></ul>';
	rcs_assert( "<li>One</li>\n<li>Two<br>Three</li>" === rcs_render( array( 'selector' => 'li' ) ), 'matches run together' );
	rcs_assert( array( 'One', 'Two', 'Three' ) === preg_split( '/\s+/', rcs_render( array( 'strip_tags' => 'true' ) ) ), 'words of separate blocks run together' );
} );
rcs_case( 'common spellings of true and false work, and unclear values keep the default', function () {
	foreach ( array( 'yes' => 'Hello', 'On' => 'Hello', '1' => 'Hello', 'no' => '<p>Hello</p>', 'maybe' => '<p>Hello</p>', '' => '<p>Hello</p>' ) as $value => $expected ) {
		rcs_assert( $expected === rcs_render( array( 'strip_tags' => (string) $value ) ), "strip_tags=\"$value\" was misread" );
	}
	$GLOBALS['rcs_requests'] = array();
	Remote_Content_Shortcode_Budget::reset();
	foreach ( array( 'no', 'off', '0' ) as $value ) { rcs_render( array( 'cache' => $value ) ); rcs_render( array( 'cache' => $value ) ); }
	rcs_assert( 6 === count( $GLOBALS['rcs_requests'] ), 'an import with caching turned off was cached' );
	$GLOBALS['rcs_requests'] = array();
	Remote_Content_Shortcode_Budget::reset();
	foreach ( array( '1h', '', '3600' ) as $value ) { rcs_render( array( 'cache' => 'true', 'cache_ttl' => $value, 'stale_ttl' => 'none', 'timeout' => 'long' ) ); }
	rcs_assert( 1 === count( $GLOBALS['rcs_requests'] ) && 9 < $GLOBALS['rcs_requests'][0]['args']['timeout'], 'an unclear number did not keep its default' );
} );
rcs_case( 'forwarded parameters leave the source query alone', function () {
	$_GET = array( 'page' => '2', 'user_name' => 'ann lee' );
	foreach ( array(
		array( 'https://example.com/p?fq=a&fq=b&user.name=x&flag&page=1#part', 'page', 'https://example.com/p?fq=a&fq=b&user.name=x&flag&page=2' ),
		array( 'https://example.com/p?user.name=x', 'user.name', 'https://example.com/p?user.name=ann%20lee' ),
		array( 'https://example.com/p', 'page,missing', 'https://example.com/p?page=2' ),
		array( 'https://example.com/p?fq=a&fq=b', 'missing', 'https://example.com/p?fq=a&fq=b' ),
		array( 'https://example.com/p?a=1&#038;b=2&#38;c=3&amp;d=4', '', 'https://example.com/p?a=1&b=2&c=3&d=4' ),
	) as list( $url, $params, $expected ) ) {
		$GLOBALS['rcs_requests'] = array();
		rcs_render( array( 'url' => $url, 'params' => $params ) );
		rcs_assert( $expected === $GLOBALS['rcs_requests'][0]['url'], 'requested ' . $GLOBALS['rcs_requests'][0]['url'] );
	}
} );
rcs_case( 'output without content shows the fallback', function () {
	$error = null;
	add_action( 'remote_content_shortcode_error', function ( $failure ) use ( &$error ) { $error = $failure; } );
	$GLOBALS['rcs_response'] = " \r\n";
	rcs_assert( '<p>None</p>' === rcs_render( array( 'fallback' => '<p>None</p>' ) ) && '' === rcs_render(), 'an empty response hid the fallback' );
	$GLOBALS['rcs_response'] = "<main>Gone</main>\n";
	rcs_assert( 'None' === rcs_render( array( 'find' => '~<main>.*</main>~', 'fallback' => 'None' ) ), 'empty output hid the fallback' );
	rcs_assert( null === $error, 'empty output was reported as a failed request' );
} );
rcs_case( 'a transfer that runs out of time is reported as a timeout', function () {
	$error = null;
	add_action( 'remote_content_shortcode_error', function ( $failure ) use ( &$error ) { $error = $failure; } );
	$GLOBALS['rcs_response'] = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 5001 milliseconds with 0 bytes received' );
	rcs_assert( '' === rcs_render() && 'request_timeout' === $error?->get_error_code(), 'a timeout was reported as another failure' );
} );

delete_option( 'rcs_test_secret' );
echo sprintf( "%d tests, %d failures\n", $rcs_count, $rcs_failures );
if ( $rcs_failures ) {
	exit( 1 );
}
