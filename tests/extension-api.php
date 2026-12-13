<?php
/** Shared Free services used by independent add-ons. Run in disposable WordPress. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
function ea_assert( $condition, $message ) { if ( ! $condition ) { throw new RuntimeException( $message ); } }
$plugin = RemoteContentShortcode::get_instance();
ea_assert( method_exists( $plugin, 'fetch_source' ) && method_exists( $plugin, 'render_fetched' ), 'Shared protected fetch and rendering services are missing.' );
$requests = array();
$offline = static function ( $pre, $args, $url ) use ( &$requests ) {
	$requests[] = array( $url, $args );
	return array( 'headers' => array(), 'body' => '<main><a href="next">safe</a><script>bad()</script></main>', 'response' => array( 'code' => 200 ) );
};
add_filter( 'pre_http_request', $offline, 10, 3 );
try {
	$response = $plugin->fetch_source( array( 'url' => 'https://source.rcs.test/page' ) );
	ea_assert( is_array( $response ) && 200 === $response['status'] && 'https://source.rcs.test/page' === $response['url'], 'Fetch did not return the verified response envelope.' );
	ea_assert( true === $requests[0][1]['sslverify'] && 0 === $requests[0][1]['redirection'] && array() === $requests[0][1]['cookies'], 'Add-on fetch weakened transport policy.' );
	$before = count( $requests );
	$html = $plugin->render_fetched( $response, array( 'selector' => 'main', 'remove' => 'script', 'rewrite_urls' => 'true' ) );
	ea_assert( str_contains( $html, 'https://source.rcs.test/next' ) && ! str_contains( $html, '<script' ) && $before === count( $requests ), 'Snapshot rendering fetched again or skipped the safe transformation pipeline.' );
	$template = array(
		'url'  => 'https://source.rcs.test/api',
		'body' => '<div class="rcs-card" id="card-1" style="color:red" data-wp-interactive="core/image" background="https://evil.example/b"><p style="background:url(https://evil.example/x)">Hi [gallery]</p><img src="https://evil.example/a.png" srcset="https://evil.example/a.png 2x" alt="a"><a href="https://source.rcs.test/go" ping="https://evil.example/p">Go</a><!-- wp:paragraph --><script>bad()</script></div>',
	);
	$default_html = $plugin->render_fetched( $template, array() );
	foreach ( array( 'class=', 'id=', 'style=', 'data-wp-', 'src=', 'srcset=', 'background=', 'ping=', '<script', '<!--', '[gallery]' ) as $stripped ) {
		ea_assert( ! str_contains( $default_html, $stripped ), 'Default render_fetched retained forbidden markup: ' . $stripped );
	}
	$preserved_html = $plugin->render_fetched( $template, array(), preserve_markup: true );
	foreach ( array( 'class="rcs-card"', 'id="card-1"', 'style="color:red"', '&#091;gallery]' ) as $kept ) {
		ea_assert( str_contains( $preserved_html, $kept ), 'Preserved-markup render_fetched dropped safe template markup: ' . $kept );
	}
	foreach ( array( 'evil.example', 'data-wp-', 'src=', 'srcset=', 'background=', 'ping=', '<script', '<!--', '[gallery]' ) as $stripped ) {
		ea_assert( ! str_contains( $preserved_html, $stripped ), 'Preserved-markup render_fetched leaked unsafe markup: ' . $stripped );
	}
	$inject = static fn() => '<img src=x onerror=alert(1)><script>bad()</script><p>filtered</p>';
	add_filter( 'remote_content_shortcode_return', $inject );
	try { $html = $plugin->render_fetched( $response, array() ); }
	finally { remove_filter( 'remote_content_shortcode_return', $inject ); }
	ea_assert( str_contains( $html, 'filtered' ) && ! str_contains( $html, 'onerror' ) && ! str_contains( $html, '<script' ), 'Add-on output filters bypassed final sanitization.' );
	foreach ( array( 'file:///etc/passwd', 'http://169.254.169.254/metadata', 'http://private.rcs.test/' ) as $url ) {
		$before = count( $requests );
		ea_assert( is_wp_error( $plugin->fetch_source( array( 'url' => $url ) ) ) && $before === count( $requests ), 'Add-on fetch reached an unsafe URL.' );
	}
	ea_assert( is_wp_error( $plugin->fetch_source( array( 'url' => 'https://source.rcs.test/', 'method' => 'DELETE' ) ) ), 'Unsupported method reached add-on fetch.' );
	ea_assert( is_wp_error( $plugin->fetch_source( array( 'url' => array() ) ) ), 'Nonscalar fetch attributes were accepted.' );
	ea_assert( is_wp_error( $plugin->fetch_source( array( 'url' => 'https://source.rcs.test/', 'userpwd' => 'missing' ) ) ), 'Unknown credentials reached add-on fetch.' );
	ea_assert( is_wp_error( $plugin->fetch_source( array( 'url' => 'https://source.rcs.test/' ), str_repeat( 'x', 1048577 ) ) ), 'Oversized add-on POST body was accepted.' );
	$response = $plugin->fetch_source( array( 'url' => 'https://source.rcs.test/', 'method' => 'POST' ), 'key=value' );
	$last = end( $requests );
	ea_assert( is_array( $response ) && 'POST' === $last[1]['method'] && 'key=value' === $last[1]['body'], 'Add-on POST did not preserve its explicit body.' );
	foreach ( array( array(), array( 'url' => 'https://source.rcs.test/', 'body' => array() ), array( 'url' => 'file:///etc/passwd', 'body' => 'content' ), array( 'url' => 'https://source.rcs.test/', 'body' => str_repeat( 'x', 1048576 ) ) ) as $invalid ) {
		ea_assert( '' === $plugin->render_fetched( $invalid, array() ), 'Invalid snapshot data reached output.' );
	}
	$user = get_current_user_id();
	wp_set_current_user( get_user_by( 'login', 'rcs_admin' )->ID );
	add_filter( 'remote_content_shortcode_allow_post_render', '__return_true' );
	try { $diagnosis = $plugin->diagnose( array( 'url' => 'https://source.rcs.test/', 'method' => 'POST' ), 'diagnostic=body' ); }
	finally { remove_filter( 'remote_content_shortcode_allow_post_render', '__return_true' ); wp_set_current_user( $user ); }
	$last = end( $requests );
	ea_assert( is_array( $diagnosis ) && 'diagnostic=body' === $last[1]['body'], 'Diagnostics dropped the builder POST body.' );

	// WP-Cron can run several events in one process. Items share one event's budget.
	$event = static function ( $count ) use ( $plugin ) {
		Remote_Content_Shortcode_Budget::reset();
		$saved = array( 'url' => 'https://source.rcs.test/saved/', 'params' => 'edition', 'selector' => 'a', 'rewrite_urls' => 'true' );
		$results = array();
		for ( $i = 0; $i < $count; ++$i ) {
			$response = $plugin->fetch_source( $saved, content_filters: false );
			$results[] = is_wp_error( $response ) ? $response->get_error_code() : $plugin->render_fetched( $response, $saved );
		}
		return $results;
	};
	$query = $_GET;
	$_GET['edition'] = 'visitor';
	$override = static fn() => 'https://source.rcs.test/visitor/';
	add_filter( 'remote_content_shortcode_url', $override );
	try {
		$before = count( $requests );
		$link = '<a href="https://source.rcs.test/saved/next">safe</a>';
		$batch = $event( 9 );
		ea_assert( array_pop( $batch ) === 'request_budget_exceeded' && array_fill( 0, 8, $link ) === $batch, 'Saved GETs did not share the event budget or render with their saved URL.' );
		ea_assert( array( $link ) === $event( 1 ), 'A later event inherited exhausted counters.' );
		ea_assert( array_fill( 0, 9, 'https://source.rcs.test/saved/' ) === array_column( array_slice( $requests, $before ), 0 ), 'Visitor input or a content filter changed a saved GET.' );
	} finally {
		$_GET = $query;
		remove_filter( 'remote_content_shortcode_url', $override );
	}
} finally { remove_filter( 'pre_http_request', $offline, 10 ); }
echo "PASS protected add-on fetch, shared sanitization, snapshot bounds and POST diagnostics\n";
