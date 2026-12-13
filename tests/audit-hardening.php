<?php
/** Focused security-boundary regressions; run in disposable WordPress. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once getenv( 'RCS_PLUGIN_FILE' ) ?: dirname( __DIR__ ) . '/remote-content-shortcode.php';

$plugin = RemoteContentShortcode::get_instance();
$cases = array();
function ah_assert( $condition, $message ) { if ( ! $condition ) { throw new RuntimeException( $message ); } }
function ah_render( $extra = array(), $body = null ) {
	return RemoteContentShortcode::get_instance()->remote_content_shortcode( $extra + array( 'url' => 'https://8.8.8.8/content', 'cache' => 'false' ), $body );
}
$body = '<p>Fixture</p>';
$requests = 0;
$transport = static function () use ( &$body, &$requests ) {
	++$requests;
	return array( 'headers' => array(), 'body' => $body, 'response' => array( 'code' => 200 ) );
};
add_filter( 'pre_http_request', $transport );
$cases['POST rendering requires a server-side grant'] = static function () use ( &$requests ) {
	ah_assert( '' === ah_render( array( 'method' => 'POST' ), 'fixed' ) && 0 === $requests, 'Ungranted POST reached transport.' );
	$id = wp_insert_post( array( 'post_title' => 'Inert POST fixture', 'post_status' => 'publish', 'post_content' => '[remote_content url="https://8.8.8.8/content" method="POST"]fixed[/remote_content]' ) );
	try {
		$reply = rest_do_request( '/wp/v2/posts/' . $id );
		ah_assert( 200 === $reply->get_status() && 0 === $requests, 'Anonymous REST rendering replayed an ungranted POST.' );
	} finally { wp_delete_post( $id, true ); }
};
$cases['granted POST uses the body attribute and reports a sanitized media type'] = static function () use ( $plugin ) {
	$grant = static fn() => true;
	$bodies = array();
	$reply = static function ( $pre, $args ) use ( &$bodies ) {
		$bodies[] = $args['body'];
		return array( 'headers' => array( 'content-type' => ' Application/JSON ; charset=UTF-8' ), 'body' => '{}', 'response' => array( 'code' => 200 ) );
	};
	$old_user = get_current_user_id();
	wp_set_current_user( 1 );
	add_filter( 'remote_content_shortcode_allow_post_render', $grant );
	add_filter( 'pre_http_request', $reply, 20, 2 );
	try {
		$atts = array( 'url' => 'https://8.8.8.8/content', 'method' => 'POST', 'body' => 'foo=bar' );
		$result = $plugin->diagnose( $atts );
		ah_assert( $result['ok'] && 'application/json' === $result['content_type'], 'Diagnostics lost the media type or exposed parameters.' );
		ah_assert( '{}' === $plugin->remote_content_shortcode( $atts, '' ), 'Empty enclosed body failed to render.' );
		ah_assert( '{}' === $plugin->remote_content_shortcode( $atts, 'enclosed' ), 'Enclosed body failed to render.' );
		$source = $plugin->fetch_source( $atts );
		ah_assert( 'application/json' === $source['content_type'], 'Fetched source lost the media type.' );
		ah_assert( array( 'foo=bar', 'foo=bar', 'enclosed', 'foo=bar' ) === $bodies, 'POST body fallback ignored the attribute or overrode enclosed content.' );
	} finally {
		remove_filter( 'pre_http_request', $reply, 20 );
		remove_filter( 'remote_content_shortcode_allow_post_render', $grant );
		wp_set_current_user( $old_user );
	}
};
$cases['remote styling and subresources are inert by default'] = static function () use ( &$body ) {
	$body = '<div id="overlay" class="overlay" style="position:fixed;top:0;z-index:99999"><img src="/marker" srcset="http://127.0.0.1/a 1x"><video poster="https://8.8.8.8/p"></video>Text</div>';
	$html = ah_render();
	foreach ( array( 'style=', 'class=', 'id=', 'src=', 'srcset=', 'poster=' ) as $attribute ) {
		ah_assert( ! str_contains( $html, $attribute ), 'Remote authority survived: ' . $attribute );
	}
	ah_assert( str_contains( $html, 'Text' ), 'Ordinary content was lost.' );
};
$cases['forwarded parameter input is bounded before processing'] = static function () use ( &$requests ) {
	$_GET['v'] = str_repeat( 'x', 4097 );
	ah_assert( '' === ah_render( array( 'params' => 'v' ) ) && 0 === $requests, 'Oversized query value reached transport.' );
	$_GET['v'] = 'x';
	ah_assert( '' === ah_render( array( 'params' => str_repeat( 'v,', 2049 ) ) ) && 0 === $requests, 'Oversized params list reached transport.' );
};
$cases['entity expansion has a final output ceiling'] = static function () use ( &$body ) {
	$body = str_repeat( '&', 300000 );
	ah_assert( '' === ah_render( array( 'htmlentities' => 'true' ) ), 'Entity expansion exceeded the output ceiling.' );
};
$cases['render count and aggregate output are bounded on cache hits'] = static function () use ( &$body, &$requests ) {
	$body = str_repeat( 'x', 600000 );
	for ( $i = 0; $i < 6; ++$i ) { ah_assert( '' !== ah_render( array( 'cache' => 'true' ) ), 'Output budget rejected an in-budget fragment.' ); }
	ah_assert( '' === ah_render( array( 'cache' => 'true' ) ) && 1 === $requests, 'Cache hits bypassed aggregate output accounting.' );
	Remote_Content_Shortcode_Budget::reset(); $body = 'x';
	for ( $i = 0; $i < 32; ++$i ) { ah_assert( '' !== ah_render( array( 'url' => 'https://8.8.8.8/count', 'cache' => 'true' ) ), 'Render count rejected an in-budget fragment.' ); }
	ah_assert( '' === ah_render( array( 'url' => 'https://8.8.8.8/count', 'cache' => 'true' ) ), 'Render count was unbounded.' );
};
$cases['a post-lease cache hit preserves its expiry and is recorded as a hit'] = static function () use ( $plugin, &$requests ) {
	$key = 'post-lease-hit';
	$url = 'https://8.8.8.8/content';
	$value = array( 'body' => 'prepared by another request', 'url' => $url );
	ah_assert( Remote_Content_Shortcode_Cache::set( $key, $value, 60 ), 'Could not prepare the cached response.' );
	$index = get_option( Remote_Content_Shortcode_Cache::INDEX );
	$request = new ReflectionMethod( $plugin, 'request' );
	$status = new ReflectionProperty( $plugin, 'last_result' );
	$response = $request->invoke( $plugin, $url, array( 'method' => 'GET', 'timeout' => 1 ), array( $key, 3600, 0 ) );
	ah_assert( $value === $response && 0 === $requests, 'Cached response reached HTTP.' );
	ah_assert( $index === get_option( Remote_Content_Shortcode_Cache::INDEX ), 'Cache hit wrote a new token or expiry.' );
	ah_assert( 'hit' === $status->getValue( $plugin )['cache_status'], 'Cache hit was recorded as a miss.' );
};
$cases['signed-in imports share only successful public GETs within the page'] = static function () use ( &$requests, &$body, $plugin ) {
	$previous = get_current_user_id();
	wp_set_current_user( 1 );
	try {
		$body = '<h2>Title</h2><p>Body</p>';
		$atts = array( 'cache' => 'true' );
		for ( $i = 0; $i < 9; ++$i ) {
			$html = ah_render( $atts + array( 'selector' => $i % 2 ? 'h2' : 'p' ) );
			ah_assert( trim( $html ) === ( $i % 2 ? '<h2>Title</h2>' : '<p>Body</p>' ), 'Repeated import lost its own selection.' );
		}
		ah_assert( 1 === $requests && ! get_option( Remote_Content_Shortcode_Cache::INDEX ), 'Signed-in page must fetch once without storing visitor data.' );
		$body = 'Changed';
		ah_assert( 'Changed' === ah_render() && 'Changed' === ah_render() && 3 === $requests, 'Explicit cache bypass reused a response.' );
		$diagnostic = $plugin->diagnose( array( 'url' => 'https://8.8.8.8/content', 'timeout' => 5 ) );
		$body = 'Latest';
		$again = $plugin->diagnose( array( 'url' => 'https://8.8.8.8/content', 'timeout' => 5 ) );
		ah_assert( 'Changed' === $diagnostic['html'] && 'Latest' === $again['html'] && 5 === $requests, 'Diagnostics must always fetch fresh content.' );
		Remote_Content_Shortcode_Budget::reset();
		ah_assert( 'Latest' === ah_render( $atts ) && 6 === $requests, 'A new request reused a signed-in response.' );
	} finally { wp_set_current_user( $previous ); }
};
$cases['signed-in requests try a failing source once, but remember no busy moment'] = static function () use ( &$body, &$requests ) {
	$previous = get_current_user_id();
	wp_set_current_user( 1 );
	$atts = array( 'cache' => 'true' );
	$failure = static fn() => new WP_Error( 'http_request_failed' );
	try {
		add_filter( 'pre_http_request', $failure, 20 );
		try { ah_assert( '' === ah_render( $atts ), 'The failing response should be empty.' ); }
		finally { remove_filter( 'pre_http_request', $failure, 20 ); }
		ah_assert( '' === ah_render( $atts ) && 1 === $requests, 'The page asked a failing source again.' );
		Remote_Content_Shortcode_Budget::reset();
		$body = 'Recovered';
		add_option( Remote_Content_Shortcode_Cache::LOCK, ( time() + 60 ) . ':held', '', false );
		ah_assert( '' === ah_render( $atts ) && 1 === $requests, 'A request ran without admission.' );
		delete_option( Remote_Content_Shortcode_Cache::LOCK );
		ah_assert( 'Recovered' === ah_render( $atts ) && 2 === $requests, 'The page remembered a busy moment as a failed source.' );
	} finally { wp_set_current_user( $previous ); delete_option( Remote_Content_Shortcode_Cache::LOCK ); }
};
$cases['signed-in page views show the visitors\' copy, and previews stay fresh'] = static function () use ( &$body, &$requests ) {
	$previous = get_current_user_id();
	$atts = array( 'cache' => 'true', 'cache_ttl' => '60', 'stale_ttl' => '60' );
	$failure = static fn() => new WP_Error( 'http_request_failed' );
	try {
		wp_set_current_user( 0 );
		$body = 'Stored';
		ah_assert( 'Stored' === ah_render( $atts ) && 1 === $requests, 'The visitor import was not fetched.' );
		wp_set_current_user( 1 );
		$index = get_option( Remote_Content_Shortcode_Cache::INDEX );
		$body = 'Newer';
		ah_assert( 'Stored' === ah_render( $atts ) && 1 === $requests, 'A signed-in page view fetched what visitors already have.' );
		foreach ( array( 'wp_is_rest_endpoint', 'is_admin', 'is_preview' ) as $number => $context ) {
			Remote_Content_Shortcode_Budget::reset();
			$screen = $GLOBALS['current_screen'] ?? null;
			if ( 'is_admin' === $context ) { $GLOBALS['current_screen'] = WP_Screen::get( 'front' ); $GLOBALS['current_screen'] = new class() { public function in_admin() { return true; } }; }
			if ( 'is_preview' === $context ) { $GLOBALS['wp_query']->is_preview = true; }
			if ( 'wp_is_rest_endpoint' === $context ) { add_filter( $context, '__return_true' ); }
			try { ah_assert( 'Newer' === ah_render( $atts ) && 'Newer' === ah_render( $atts ) && $number + 2 === $requests, 'A preview did not fetch once: ' . $context ); }
			finally { $GLOBALS['current_screen'] = $screen; $GLOBALS['wp_query']->is_preview = false; remove_filter( 'wp_is_rest_endpoint', '__return_true' ); }
		}
		ah_assert( $index === get_option( Remote_Content_Shortcode_Cache::INDEX ), 'Signed-in traffic changed the visitor cache.' );
	} finally { wp_set_current_user( $previous ); }
};
$cases['opening a post for editing asks each source once'] = static function () use ( &$requests ) {
	$previous = get_current_user_id();
	wp_set_current_user( 1 );
	$id = wp_insert_post( array( 'post_title' => 'Editor fixture', 'post_status' => 'publish', 'post_content' => '[remote_content url="https://8.8.8.8/content"][remote_content url="https://8.8.8.8/content" cache_ttl="60" selector="p"]' ) );
	try {
		$request = new WP_REST_Request( 'GET', '/wp/v2/posts/' . $id );
		$request->set_param( 'context', 'edit' );
		ah_assert( str_contains( rest_do_request( $request )->get_data()['content']['rendered'] ?? '', 'Fixture' ) && 1 === $requests, 'The editor fetched one source ' . $requests . ' times.' );
	} finally { wp_delete_post( $id, true ); wp_set_current_user( $previous ); }
};
$cases['an import waits for the short cache lock of another import'] = static function () use ( &$requests ) {
	global $wpdb;
	$attempts = 0;
	// Release the other import's lock once this one has found it twice.
	$watch = static function ( $sql ) use ( &$attempts, $wpdb, &$watch ) {
		if ( str_starts_with( $sql, 'INSERT IGNORE' ) && str_contains( $sql, "VALUES ('" . Remote_Content_Shortcode_Cache::LOCK ) && 3 === ++$attempts ) {
			remove_filter( 'query', $watch );
			$wpdb->delete( $wpdb->options, array( 'option_name' => Remote_Content_Shortcode_Cache::LOCK ) );
			add_filter( 'query', $watch );
		}
		return $sql;
	};
	wp_cache_set( 'notoptions', array( 'rcs_unrelated_option' => true ), 'options' );
	$wpdb->insert( $wpdb->options, array( 'option_name' => Remote_Content_Shortcode_Cache::LOCK, 'option_value' => ( time() + 60 ) . ':other', 'autoload' => 'off' ) );
	add_filter( 'query', $watch );
	try { ah_assert( str_contains( ah_render(), 'Fixture' ) && 1 === $requests && 3 <= $attempts, 'A short cache lock made an unrelated import blank.' ); }
	finally { remove_filter( 'query', $watch ); $wpdb->delete( $wpdb->options, array( 'option_name' => Remote_Content_Shortcode_Cache::LOCK ) ); }
	ah_assert( isset( wp_cache_get( 'notoptions', 'options' )['rcs_unrelated_option'] ), 'A fetch dropped the shared list of missing options.' );
};
$cases['the fallback appears when the page has spent its budget'] = static function () use ( &$requests ) {
	for ( $i = 0; $i < 33; ++$i ) { Remote_Content_Shortcode_Budget::render(); }
	ah_assert( 'Later' === ah_render( array( 'fallback' => 'Later' ) ) && 0 === $requests, 'A spent page budget hid the fallback.' );
	do_action( 'rcs_pro_refresh_source', 'none' );
	ah_assert( str_contains( ah_render( array( 'fallback' => 'Later' ) ), 'Fixture' ), 'A scheduled refresh kept the budget of the previous one.' );
};
$cases['empty imports never verify fallback content as a successful preview'] = static function () use ( &$body, $plugin ) {
	$previous = get_current_user_id();
	wp_set_current_user( 1 );
	try {
		$atts = array( 'url' => 'https://8.8.8.8/content', 'fallback' => 'Offline' );
		$body = '';
		$result = $plugin->diagnose( $atts );
		ah_assert( ! $result['ok'] && 'empty_output' === $result['error_code'] && 'Offline' === $result['html'], 'Empty HTTP 200 verified the fallback.' );
		$body = '0';
		$result = $plugin->diagnose( $atts );
		ah_assert( $result['ok'] && '0' === $result['html'], 'A literal zero is valid content.' );
	} finally { wp_set_current_user( $previous ); }
};
$cases['outbound request count is bounded independently of output'] = static function () use ( &$requests ) {
	for ( $i = 0; $i < 8; ++$i ) { ah_assert( '' !== ah_render(), 'An in-budget fetch was rejected.' ); }
	ah_assert( '' === ah_render() && 8 === $requests, 'Ninth outbound fetch was admitted.' );
};
$cases['resource grants are scoped, canonical and cardinality bounded'] = static function () use ( &$body ) {
	$grant = static fn() => array( 'https://images.example.com', 'https://127.0.0.1', 'https://fixture.invalid' );
	add_filter( 'remote_content_shortcode_resource_origins', $grant );
	try {
		$body = '<img src="https://127.0.0.1/inert"><img src="https://fixture.invalid/inert"><img src="/relative"><img src="http://images.example.com/inert">' . str_repeat( '<img src="https://images.example.com/inert">', 40 );
		$html = ah_render();
		ah_assert( 32 === substr_count( $html, 'src=' ) && ! str_contains( $html, '127.0.0.1' ) && ! str_contains( $html, '/relative' ) && ! str_contains( $html, 'http:' ), 'Resource grant escaped its policy.' );
	} finally { remove_filter( 'remote_content_shortcode_resource_origins', $grant ); }
};
$cases['image origins are normalized before they are trusted'] = static function () {
	$home = static fn() => 'https://own.example.com';
	add_filter( 'home_url', $home );
	$expected = array(
		' https://IMAGES.example.com:443/ ' => 'https://images.example.com', 'https://images.example.com.' => 'https://images.example.com',
		'https://images.example.com:8080' => 'https://images.example.com:8080', 'https://bücher.example.com' => 'https://xn--bcher-kva.example.com',
		'https://8.8.8.8' => 'https://8.8.8.8', 'https://[2606:4700:4700:0::1111]' => 'https://[2606:4700:4700::1111]',
		'https://images.example.com:8443' => false, 'http://images.example.com' => false, 'https://user@images.example.com' => false, 'https://:secret@images.example.com' => false,
		'https://images.example.com/path' => false, 'https://images.example.com?size=1' => false, 'https://images.example.com#top' => false, 'https://images.example.com\\' => false, 'https:///' => false,
		'https://[::1]' => false, 'https://[ff02::1]' => false, 'https://[images]' => false, 'https://[images.example.com' => false, 'https://10.0.0.1' => false, 'https://239.1.1.1' => false,
		'https://localhost' => false, 'https://images' => false, 'https://images.local' => false, 'https://-images.example.com' => false, "https://\xff.example.com" => false, 'https://' . str_repeat( 'é', 64 ) . '.example.com' => false,
		'https://own.example.com' => false, 'https://' . str_repeat( 'a.', 256 ) . 'example.com' => false,
	);
	try {
		foreach ( $expected as $origin => $normalized ) { ah_assert( $normalized === Remote_Content_Shortcode_Output::normalize_origin( $origin ), 'Wrong trusted origin for ' . $origin ); }
		ah_assert( false === Remote_Content_Shortcode_Output::normalize_origin( array() ), 'A malformed origin was accepted.' );
	} finally { remove_filter( 'home_url', $home ); }
};
$cases['saved image origins need an administrator, a valid list and working storage'] = static function () {
	$previous = get_current_user_id();
	$code = static fn( $origins ) => is_wp_error( $result = Remote_Content_Shortcode_Output::save_origins( $origins ) ) ? $result->get_error_code() : $result;
	$numbered = array_map( static fn( $i ) => 'https://images-' . $i . '.example.com', range( 1, 17 ) );
	$lose = static fn( $new, $old ) => $old;
	try {
		wp_set_current_user( 0 );
		ah_assert( 'forbidden' === $code( 'https://images.example.com' ), 'A visitor trusted an image origin.' );
		wp_set_current_user( 1 );
		foreach ( array( 7, array( array() ), 'http://images.example.com' ) as $origins ) { ah_assert( 'invalid_resource_origin' === $code( $origins ), 'A malformed origin list was saved.' ); }
		ah_assert( 'resource_origin_limit' === $code( $numbered ) && array() === Remote_Content_Shortcode_Output::stored_origins(), 'Seventeen origins were saved.' );
		$saved = array( 'https://images.example.com', 'https://cdn.example.com' );
		ah_assert( $saved === $code( "https://images.example.com\n\nhttps://cdn.example.com, https://IMAGES.example.com/" ) && $saved === $code( $saved ), 'Origins were not saved once each, or an unchanged save failed.' );
		add_filter( 'pre_update_option_' . Remote_Content_Shortcode_Output::ORIGINS_OPTION, $lose, 10, 2 );
		ah_assert( 'resource_origin_storage_failed' === $code( 'https://other.example.com' ), 'A lost save was reported as successful.' );
	} finally {
		remove_filter( 'pre_update_option_' . Remote_Content_Shortcode_Output::ORIGINS_OPTION, $lose, 10 );
		delete_option( Remote_Content_Shortcode_Output::ORIGINS_OPTION );
		wp_set_current_user( $previous );
	}
};
$cases['trusted images keep their query and fragment, and output stays bounded'] = static function () {
	$base = 'https://images.example.com/articles/';
	$grant = static fn() => array( 'https://images.example.com' );
	$resource = new ReflectionMethod( Remote_Content_Shortcode_Output::class, 'resource' );
	$trusted = array( 'https://images.example.com' );
	foreach ( array( 'photo.jpg?size=2#top' => $base . 'photo.jpg?size=2#top', 'https://images.example.com' => 'https://images.example.com/', '/ph oto.jpg' => 'https://images.example.com/ph%20oto.jpg', "/ph\toto.jpg" => false, 'https://cdn.example.com/photo.jpg' => false, str_repeat( 'a', 8193 ) => false, str_repeat( 'a', 8180 ) => false, str_repeat( 'é', 3000 ) => false ) as $value => $url ) {
		ah_assert( $url === $resource->invoke( null, $value, $base, $trusted ), 'Wrong image address for ' . substr( $value, 0, 40 ) );
	}
	ah_assert( false === $resource->invoke( null, 'photo.jpg', 'not-an-address', $trusted ), 'An image was resolved without a valid page address.' );
	add_filter( 'remote_content_shortcode_resource_origins', $grant );
	try {
		ah_assert( '<img alt="x">' === Remote_Content_Shortcode_Output::sanitize( '<img src alt="x">', $base ), 'An empty image address survived.' );
		ah_assert( '<img src="' . $base . 'a.jpg">' === Remote_Content_Shortcode_Output::sanitize( '<img src="a.jpg">', $base ), 'A trusted relative image was lost.' );
	} finally { remove_filter( 'remote_content_shortcode_resource_origins', $grant ); }
	foreach ( array( 'invalid_output' => null, 'output_too_large' => str_repeat( 'x', 1048577 ), 'html_too_complex' => str_repeat( '<br>', 20001 ) ) as $error => $html ) {
		$result = Remote_Content_Shortcode_Output::sanitize( $html, $base );
		ah_assert( is_wp_error( $result ) && $error === $result->get_error_code(), 'Output was not refused: ' . $error );
	}
};
$cases['SyntaxHighlighter rejects oversized subjects'] = static function () use ( $plugin ) {
	$large = str_repeat( 'x', 262145 );
	ah_assert( '' === $plugin->process_shortcodes_in_syntaxhighlighter( $large . '[remote_content]' ) && '' === $plugin->process_shortcodes_in_syntaxhighlighter( array() ), 'Oversized or malformed compatibility subject accepted.' );
	ah_assert( $large === $plugin->process_shortcodes_in_syntaxhighlighter( $large ), 'A large code block without the shortcode was removed.' );
};
$cases['SyntaxHighlighter keeps the core shortcode filters and bounds their output'] = static function () use ( $plugin ) {
	$subject = '&#x5B;remote_content url="file:///inert"]';
	$replace = static fn() => 'Replaced';
	$expand = static fn() => str_repeat( 'x', 1048577 );
	add_filter( 'pre_do_shortcode_tag', $replace );
	try { ah_assert( 'Replaced' === $plugin->process_shortcodes_in_syntaxhighlighter( $subject ), 'The pre-render filter was ignored.' ); }
	finally { remove_filter( 'pre_do_shortcode_tag', $replace ); }
	add_filter( 'do_shortcode_tag', $expand );
	try { ah_assert( '' === $plugin->process_shortcodes_in_syntaxhighlighter( $subject ), 'Filtered output was unbounded.' ); }
	finally { remove_filter( 'do_shortcode_tag', $expand ); }
	$callback = $GLOBALS['shortcode_tags']['remote_content'];
	remove_shortcode( 'remote_content' );
	try { ah_assert( '[remote_content url="file:///inert"]' === $plugin->process_shortcodes_in_syntaxhighlighter( $subject ), 'An unregistered shortcode was rendered or removed.' ); }
	finally { add_shortcode( 'remote_content', $callback ); }
};
$cases['requests that cannot be sent are explained without reaching HTTP'] = static function () use ( $plugin, &$requests ) {
	$_GET['v'] = 'x';
	$urls = array(); $leases = array();
	$observe = static function ( $url ) use ( &$urls ) { $urls[] = $url; return $url; };
	$malformed = static fn() => array( 'not', 'a', 'body' );
	add_filter( 'remote_content_shortcode_url', $observe );
	try { ah_render( array( 'params' => 'v=1,v=2' ) ); }
	finally { remove_filter( 'remote_content_shortcode_url', $observe ); }
	ah_assert( array( 'https://8.8.8.8/content?v=x' ) === $urls && 1 === $requests, 'A repeated parameter was forwarded twice.' );
	add_filter( 'remote_content_shortcode_postfields', $malformed );
	try { ah_assert( 'invalid_post_body' === $plugin->fetch_source( array( 'url' => 'https://8.8.8.8/content' ) )->get_error_code(), 'A malformed request body was sent.' ); }
	finally { remove_filter( 'remote_content_shortcode_postfields', $malformed ); }
	ah_assert( 'invalid_url' === $plugin->fetch_source( array( 'url' => 'https://bad_host.example.com/' ) )->get_error_code(), 'An invalid host name was resolved.' );
	try {
		for ( $i = 0; $i < 4; ++$i ) { $leases[] = Remote_Content_Shortcode_Cache::acquire_fetch( 'busy-' . $i ); }
		ah_assert( 'request_busy' === $plugin->fetch_source( array( 'url' => 'https://8.8.8.8/content' ) )->get_error_code(), 'A fifth request was admitted.' );
	} finally { foreach ( $leases as $lease ) { Remote_Content_Shortcode_Cache::release_fetch( $lease ); } }
	foreach ( array( array( 'id' => '0' ), array( 'id' => -1 ), array( 'id' => 4 ) ) as $lease ) { Remote_Content_Shortcode_Cache::release_fetch( $lease ); }
	ah_assert( 1 === $requests, 'A refused request reached HTTP.' );
};
$cases['saved responses are checked before they are shown'] = static function () use ( $plugin ) {
	$error = static fn() => ( new ReflectionProperty( $plugin, 'last_result' ) )->getValue( $plugin )['error_code'];
	$response = array( 'body' => '<p>Saved</p>', 'url' => 'https://8.8.8.8/content' );
	ah_assert( '<p>Saved</p>' === $plugin->render_fetched( $response, array() ), 'A valid saved response was lost.' );
	foreach ( array( 'invalid_output' => array( null, array( 'body' => 7 ) + $response, array( 'body' => str_repeat( 'x', 1048576 ) ) + $response, array( 'body' => 'x' ) ), 'invalid_url_base' => array( array( 'url' => 'file:///inert' ) + $response ) ) as $code => $responses ) {
		foreach ( $responses as $broken ) { ah_assert( '' === $plugin->render_fetched( $broken, array() ) && $code === $error(), 'A malformed saved response was shown.' ); }
	}
	ah_assert( '' === $plugin->render_fetched( $response, array( 'url' => array() ) ) && 'invalid_attributes' === $error(), 'Malformed settings were accepted.' );
	$large = array( 'body' => str_repeat( 'x', 1048575 ) ) + $response;
	for ( $i = 0; $i < 4; ++$i ) { $plugin->render_fetched( $large, array() ); }
	ah_assert( '' === $plugin->render_fetched( $large, array() ) && 'output_too_large' === $error(), 'Saved responses bypassed the page output budget.' );
	for ( $i = 0; $i < 32; ++$i ) { $plugin->render_fetched( $response, array() ); }
	ah_assert( '' === $plugin->render_fetched( $response, array() ) && 'render_budget_exceeded' === $error(), 'Saved responses bypassed the page render budget.' );
};
$cases['only well-formed media types are reported'] = static function () use ( $plugin ) {
	$type = new ReflectionMethod( $plugin, 'media_type' );
	foreach ( array( ' Text/HTML ; charset=utf-8' => 'text/html', '<script>' => '', 'text/' . str_repeat( 'x', 64 ) => '' ) as $header => $expected ) { ah_assert( $expected === $type->invoke( $plugin, $header ), 'Wrong media type for ' . $header ); }
	ah_assert( '' === $type->invoke( $plugin, array( 'text/html', 'text/plain' ) ), 'Repeated media types were joined.' );
};
$cases['SyntaxHighlighter limits callbacks and preserves unrelated delimiters'] = static function () use ( $plugin ) {
	$count = 0;
	$observe = static function ( $pre ) use ( &$count ) { ++$count; return $pre; };
	add_filter( 'pre_do_shortcode_tag', $observe );
	try {
		$html = $plugin->process_shortcodes_in_syntaxhighlighter( str_repeat( '&#x5B;remote_content url="file:///inert"]', 5 ) );
		ah_assert( '' === $html && 4 === $count, 'Compatibility integration exceeded its callback budget.' );
		$unrelated = '<custom-element>&#x5B;unrelated]</custom-element>';
		ah_assert( $unrelated === $plugin->process_shortcodes_in_syntaxhighlighter( $unrelated ), 'Unrelated highlighter markup was changed.' );
	} finally { remove_filter( 'pre_do_shortcode_tag', $observe ); }
};
$cases['regex uses its own match budget and preserves ambient settings'] = static function () {
	require_once dirname( __DIR__ ) . '/inc/class-remote-content-regex.php';
	$before = ini_get( 'pcre.backtrack_limit' );
	$result = Remote_Content_Shortcode_Regex::replace( '~(*NO_JIT)^(a+)+$~', '', str_repeat( 'a', 17 ) . '!' );
	ah_assert( is_wp_error( $result ), 'Match work used the larger ambient budget.' );
	$result = Remote_Content_Shortcode_Regex::replace( '~(*LIMIT_MATCH=1000000)(*NO_JIT)^(a+)+$~', '', str_repeat( 'a', 17 ) . '!' );
	ah_assert( is_wp_error( $result ), 'Pattern raised the local match budget.' );
	ah_assert( ini_get( 'pcre.backtrack_limit' ) === $before, 'Ambient PCRE setting changed.' );
};
$cases['fetch admission coalesces and bounds distinct in-flight keys'] = static function () {
	ah_assert( method_exists( Remote_Content_Shortcode_Cache::class, 'acquire_fetch' ), 'Fetch admission is missing.' );
	$leases = array();
	try {
		for ( $i = 0; $i < 4; ++$i ) {
			$leases[] = Remote_Content_Shortcode_Cache::acquire_fetch( 'key-' . $i );
			ah_assert( is_array( end( $leases ) ), 'Available fetch slot was refused.' );
		}
		ah_assert( false === Remote_Content_Shortcode_Cache::acquire_fetch( 'key-0' ), 'Duplicate key was admitted.' );
		ah_assert( false === Remote_Content_Shortcode_Cache::acquire_fetch( 'fifth' ), 'Fifth in-flight request was admitted.' );
		add_option( Remote_Content_Shortcode_Cache::LOCK, ( time() + 60 ) . ':other-cache-writer', '', false );
	} finally {
		foreach ( $leases as $lease ) { if ( is_array( $lease ) ) { Remote_Content_Shortcode_Cache::release_fetch( $lease ); } }
		delete_option( Remote_Content_Shortcode_Cache::LOCK );
		foreach ( $leases as $lease ) { ah_assert( false === get_option( Remote_Content_Shortcode_Cache::FETCH_SLOTS . $lease['id'], false ), 'Cache-lock contention prevented slot release.' ); }
	}
};
$cases['fetch admission reads all four slots once and refuses a failed read'] = static function () {
	global $wpdb;
	$reads = 0;
	$inspect = static function ( $sql ) use ( &$reads ) {
		if ( str_starts_with( $sql, 'SELECT' ) && str_contains( $sql, Remote_Content_Shortcode_Cache::FETCH_SLOTS ) ) {
			++$reads;
			if ( 2 === $reads ) { return 'SELECT missing_column_for_test'; }
		}
		return $sql;
	};
	add_filter( 'query', $inspect );
	$previous = $wpdb->suppress_errors();
	try {
		$lease = Remote_Content_Shortcode_Cache::acquire_fetch( 'one' );
		ah_assert( is_array( $lease ) && 1 === $reads, 'Fetch admission needs one slot query.' );
		ah_assert( false === Remote_Content_Shortcode_Cache::acquire_fetch( 'other' ) && 2 === $reads, 'An unavailable slot index admitted another request.' );
	} finally {
		$wpdb->suppress_errors( $previous );
		remove_filter( 'query', $inspect );
		if ( is_array( $lease ) ) { Remote_Content_Shortcode_Cache::release_fetch( $lease ); }
	}
};
$cases['fetch admission is refused when its lock or slot cannot be written'] = static function () {
	global $wpdb;
	$previous = $wpdb->suppress_errors();
	try {
		foreach ( array( Remote_Content_Shortcode_Cache::LOCK, "SELECT '" . Remote_Content_Shortcode_Cache::FETCH_SLOTS ) as $statement ) {
			$break = static fn( $sql ) => str_contains( $sql, 'INSERT' ) && str_contains( $sql, $statement ) ? 'SELECT missing_column_for_test' : $sql;
			add_filter( 'query', $break );
			try { ah_assert( false === Remote_Content_Shortcode_Cache::acquire_fetch( 'unwritable' ), 'A request was admitted without a lease.' ); }
			finally { remove_filter( 'query', $break ); }
		}
	} finally { $wpdb->suppress_errors( $previous ); }
	$lease = Remote_Content_Shortcode_Cache::acquire_fetch( 'unwritable' );
	ah_assert( is_array( $lease ), 'A failed admission kept the lock.' );
	Remote_Content_Shortcode_Cache::release_fetch( $lease );
};
$cases['repeated failures keep no stale response'] = static function () {
	for ( $i = 0; $i < 2; ++$i ) { ah_assert( Remote_Content_Shortcode_Cache::set( 'failing', new WP_Error( 'request_timeout' ), 60 ), 'A failure could not be cached.' ); }
	ah_assert( is_wp_error( Remote_Content_Shortcode_Cache::get( 'failing' ) ), 'A repeated failure turned into content.' );
};
$cases['expired fetch leases recover without stale-owner release'] = static function () {
	$old = Remote_Content_Shortcode_Cache::acquire_fetch( 'old' );
	ah_assert( is_array( $old ), 'Initial lease failed.' );
	$expired = $old; $expired['expires'] = time() - 1;
	update_option( Remote_Content_Shortcode_Cache::FETCH_SLOTS . $old['id'], $expired, false );
	$new = Remote_Content_Shortcode_Cache::acquire_fetch( 'replacement' );
	ah_assert( is_array( $new ), 'Expired lease could not be recovered.' );
	try {
		Remote_Content_Shortcode_Cache::release_fetch( $old );
		ah_assert( false === Remote_Content_Shortcode_Cache::acquire_fetch( 'replacement' ), 'Stale owner released a replacement lease.' );
	} finally { Remote_Content_Shortcode_Cache::release_fetch( $new ); }
};
$cases['output budgets, origin caps, KSES edge tags, and provider credentials fail closed'] = static function () use ( &$body ) {
	ah_assert( false === Remote_Content_Shortcode_Budget::output( null ) && false === Remote_Content_Shortcode_Budget::output( str_repeat( 'x', 1048577 ) ), 'Budget accepted non-string or oversized output.' );
	$saved_origins = get_option( Remote_Content_Shortcode_Output::ORIGINS_OPTION, null );
	update_option( Remote_Content_Shortcode_Output::ORIGINS_OPTION, 'corrupt', false );
	try {
		ah_assert( array() === Remote_Content_Shortcode_Output::stored_origins(), 'Corrupt stored origins option was not ignored.' );
	} finally { null === $saved_origins ? delete_option( Remote_Content_Shortcode_Output::ORIGINS_OPTION ) : update_option( Remote_Content_Shortcode_Output::ORIGINS_OPTION, $saved_origins, false ); }
	$many = static function () {
		$list = array();
		for ( $i = 1; $i <= 18; ++$i ) { $list[] = 'https://cdn' . $i . '.example.org'; }
		return $list;
	};
	$extra_kses = static fn( $tags ) => $tags + array( 'rcs_non_array_tag' => true );
	add_filter( 'remote_content_shortcode_resource_origins', $many );
	add_filter( 'wp_kses_allowed_html', $extra_kses );
	try {
		$body = '<img src="https://cdn1.example.org/a.png"><img src="https://cdn17.example.org/b.png">';
		$out = RemoteContentShortcode::get_instance()->remote_content_shortcode( array( 'url' => 'https://example.com/ok', 'cache' => 'false' ) );
		ah_assert( str_contains( $out, 'cdn1.example.org' ) && ! str_contains( $out, 'cdn17.example.org' ), 'Resource origin cap of 16 was not enforced.' );
	} finally {
		remove_filter( 'remote_content_shortcode_resource_origins', $many );
		remove_filter( 'wp_kses_allowed_html', $extra_kses );
	}
	$provider_source = array( 'origin' => 'https://example.com', 'path' => '/ok', 'type' => 'provider', 'key' => 'oauth_ext', 'auth' => 'bearer' );
	$provider_val = static fn() => 'oauth-secret-token';
	add_filter( 'remote_content_shortcode_credential_value', $provider_val );
	try {
		$headers = Remote_Content_Shortcode_Credentials::headers( $provider_source, 'https://example.com/ok', 'GET' );
		ah_assert( array( 'Authorization' => 'Bearer oauth-secret-token' ) === $headers, 'Provider credential hook did not resolve.' );
	} finally {
		remove_filter( 'remote_content_shortcode_credential_value', $provider_val );
	}
};
$cases['cold in-flight requests coalesce briefly, skip waiting when stale exists, and bound busy waits'] = static function () use ( $plugin, &$requests ) {
	$url = 'https://8.8.8.8/coalesce';
	$args = array( 'method' => 'GET', 'timeout' => 1 );
	$fetch_key = hash( 'sha256', wp_json_encode( array( $url, $args ) ) );
	$request = new ReflectionMethod( $plugin, 'request' );
	$status = new ReflectionProperty( $plugin, 'last_result' );
	$value = array( 'body' => '<p>Coalesced</p>', 'url' => $url );
	$lease = Remote_Content_Shortcode_Cache::acquire_fetch( $fetch_key );
	ah_assert( is_array( $lease ), 'Could not hold the in-flight fetch lease.' );
	try {
		$target = '_transient_timeout_rcs_v2_' . hash( 'sha256', 'coalesce-hit' );
		$polls = 0;
		$commit = static function ( $sql ) use ( &$polls, $target, $value ) {
			if ( str_contains( $sql, "'" . $target . "'" ) && 2 === ++$polls ) {
				Remote_Content_Shortcode_Cache::set( 'coalesce-hit', $value, 60 );
			}
			return $sql;
		};
		add_filter( 'query', $commit );
		try {
			$response = $request->invoke( $plugin, $url, $args, array( 'coalesce-hit', 60, 0 ) );
		} finally { remove_filter( 'query', $commit ); }
		ah_assert( $value === $response && 0 === $requests && 'hit' === $status->getValue( $plugin )['cache_status'], 'In-flight cold visitor did not coalesce onto the new cache entry.' );

		Remote_Content_Shortcode_Cache::set( 'coalesce-stale', $value, 1, 60 );
		$id = 'rcs_v2_' . hash( 'sha256', 'coalesce-stale' );
		$entry = get_transient( $id );
		$entry['fresh_until'] = time() - 1;
		set_transient( $id, $entry, 120 );
		$started = microtime( true );
		$stale_busy = $request->invoke( $plugin, $url, $args, array( 'coalesce-stale', 60, 60 ) );
		ah_assert( is_wp_error( $stale_busy ) && 'request_busy' === $stale_busy->get_error_code() && ( microtime( true ) - $started ) < 0.5, 'Stale-capable request waited instead of serving stale immediately.' );

		$cold_busy = $request->invoke( $plugin, $url, $args, array( 'coalesce-miss', 60, 0 ) );
		ah_assert( is_wp_error( $cold_busy ) && 'request_busy' === $cold_busy->get_error_code() && 0 === $requests, 'Unfulfilled cold wait did not fail busy.' );
	} finally { Remote_Content_Shortcode_Cache::release_fetch( $lease ); }
};
$failures = 0;
foreach ( $cases as $name => $case ) {
	$requests = 0; $body = '<p>Fixture</p>'; $_GET = array();
	Remote_Content_Shortcode_Cache::clear();
	if ( class_exists( 'Remote_Content_Shortcode_Budget' ) ) { Remote_Content_Shortcode_Budget::reset(); }
	try { $case(); echo "PASS $name\n"; }
	catch ( Throwable $error ) { ++$failures; echo "FAIL $name: " . $error->getMessage() . "\n"; }
}
remove_filter( 'pre_http_request', $transport );
if ( $failures ) { throw new RuntimeException( "$failures audit regressions failed." ); }
