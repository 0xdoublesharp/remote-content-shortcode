<?php
/** Run with WordPress loaded via wp eval-file. Requires the source.rcs.test fixture. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
function rcs_ab_assert( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }
rcs_ab_assert( class_exists( 'Remote_Content_Shortcode_Admin' ), 'Admin diagnostics module is missing.' );
rcs_ab_assert( class_exists( 'Remote_Content_Shortcode_Block' ), 'Dynamic block module is missing.' );
$block = WP_Block_Type_Registry::get_instance()->get_registered( 'remote-content-shortcode/remote-content' );
rcs_ab_assert( $block && $block->is_dynamic(), 'Dynamic block is not registered.' );
foreach ( array( 'params' => '', 'find' => '', 'replace' => '', 'htmlentities' => false, 'stripTags' => false ) as $key => $default ) {
	$schema = $block->attributes[ $key ] ?? array();
	$type = is_bool( $default ) ? 'boolean' : 'string';
	rcs_ab_assert( $type === ( $schema['type'] ?? null ) && $default === ( $schema['default'] ?? null ), "Missing or incorrect block attribute schema for $key." );
}
$attrs = array( 'url' => '', 'fallback' => '<strong>offline</strong><script>alert(1)</script>', 'cache' => false );
$rendered = render_block( array( 'blockName' => 'remote-content-shortcode/remote-content', 'attrs' => $attrs, 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) );
$shortcode = RemoteContentShortcode::get_instance()->remote_content_shortcode( array( 'url' => '', 'fallback' => $attrs['fallback'], 'cache' => 'false' ) );
rcs_ab_assert( $rendered === $shortcode, 'Block differs from shared shortcode renderer.' );
rcs_ab_assert( ! str_contains( $rendered, '<script' ), 'Block returned executable fallback HTML.' );
rcs_ab_assert( is_string( Remote_Content_Shortcode_Block::render( array( 'url' => array( 'bad' ), 'cacheTtl' => array() ) ) ), 'Malformed block attributes failed safely.' );
$fixture_attrs = array( 'url' => 'http://source.rcs.test/ok', 'selector' => 'p', 'cache' => false, 'rewriteUrls' => true );
$fixture_shortcode_attrs = array( 'url' => $fixture_attrs['url'], 'selector' => 'p', 'cache' => 'false', 'rewrite_urls' => 'true' );
$transforms = array( 'params' => 'rcs_block_feature=forwarded', 'find' => '/fixture success/', 'replace' => 'replacement marker' );
$seen_urls = array();
$capture_url = static function ( $url ) use ( &$seen_urls ) {
	$seen_urls[] = $url;
	return $url;
};
add_filter( 'remote_content_shortcode_url', $capture_url );
try {
	foreach ( array( 'htmlentities' => 'htmlentities', 'stripTags' => 'strip_tags' ) as $block_key => $shortcode_key ) {
		$serialized = serialize_block( array( 'blockName' => 'remote-content-shortcode/remote-content', 'attrs' => $fixture_attrs + $transforms + array( $block_key => true ), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) );
		$fixture_block = do_blocks( $serialized );
		$fixture_shortcode = RemoteContentShortcode::get_instance()->remote_content_shortcode( $fixture_shortcode_attrs + $transforms + array( $shortcode_key => 'true' ) );
		$expected = 'htmlentities' === $block_key ? '&lt;p&gt;replacement marker&lt;/p&gt;' : 'replacement marker';
		rcs_ab_assert( $expected === trim( $fixture_block ) && $fixture_block === $fixture_shortcode, "Saved block and shortcode differed for $block_key." );
	}
	rcs_ab_assert( array_fill( 0, 4, $fixture_attrs['url'] . '?rcs_block_feature=forwarded' ) === $seen_urls, 'Block and shortcode did not forward the same query parameter.' );
	$malformed = array( 'params' => array( 'bad' ), 'find' => 123, 'replace' => array(), 'htmlentities' => 'true', 'stripTags' => 1 );
	$fixture_block = Remote_Content_Shortcode_Block::render( $fixture_attrs + $malformed );
	$fixture_shortcode = RemoteContentShortcode::get_instance()->remote_content_shortcode( $fixture_shortcode_attrs );
	rcs_ab_assert( '<p>fixture success</p>' === trim( $fixture_block ) && $fixture_block === $fixture_shortcode, 'Malformed block attributes did not preserve the shortcode defaults.' );
} finally {
	remove_filter( 'remote_content_shortcode_url', $capture_url );
}
$save = static function ( $attrs ) {
	Remote_Content_Shortcode_Budget::reset();
	return do_blocks( serialize_block( array( 'blockName' => 'remote-content-shortcode/remote-content', 'attrs' => $attrs, 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) ) );
};
$plain = $save( $fixture_attrs );
foreach ( array( array( 'className' => 'news-import' ), array( 'style' => array( 'color' => array( 'text' => 'red' ) ) ), array( 'metadata' => array( 'blockVisibility' => array( 'viewport' => array( 'mobile' => false ) ) ) ) ) as $settings ) {
	$html = $save( $fixture_attrs + $settings );
	rcs_ab_assert( preg_match( '~^<div class="[^"]*wp-block-remote-content-shortcode-remote-content[^"]*">(.*)</div>$~s', trim( $html ), $match ) && trim( $plain ) === trim( $match[1] ), 'A block setting has no element to apply to: ' . key( $settings ) );
}
rcs_ab_assert( ( new WP_HTML_Tag_Processor( $save( $fixture_attrs + array( 'className' => 'news-import' ) ) ) )->next_tag( array( 'class_name' => 'news-import' ) ), 'The published block lost its CSS class.' );
rcs_ab_assert( $plain === $save( $fixture_attrs + array( 'metadata' => array( 'name' => 'News' ) ) ) && '' === $save( array( 'url' => '', 'className' => 'news-import' ) ), 'Renaming a block changed the page, or an empty import left an empty element.' );
$old_user = get_current_user_id();
$author = wp_insert_user( array( 'user_login' => 'rcs-author-' . wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'author' ) );
rcs_ab_assert( ! is_wp_error( $author ), 'Could not create author fixture.' );
try {
	wp_set_current_user( $author );
	$preview = static function ( $attributes, $route = '/wp/v2/block-renderer/remote-content-shortcode/remote-content' ) {
		Remote_Content_Shortcode_Budget::reset();
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_param( 'context', 'edit' ); $request->set_param( 'attributes', $attributes );
		$response = rest_do_request( $request );
		rcs_ab_assert( 200 === $response->get_status(), 'An author could not preview a block.' );
		return $response->get_data();
	};
	rcs_ab_assert( array( 'rendered' ) === array_keys( $preview( $fixture_attrs ) ), 'A working preview reported a problem.' );
	$data = $preview( array( 'selector' => '.missing' ) + $fixture_attrs );
	rcs_ab_assert( '' === $data['rendered'] && 'selector_no_matches' === $data['rcs_code'] && str_contains( $data['rcs_message'], 'No matching content' ), 'An empty preview does not say why.' );
	$private = array( 'url' => 'http://127.0.0.1/?token=private-marker' );
	$data = $preview( $private + array( 'fallback' => '<b>Offline</b>' ) );
	rcs_ab_assert( 'invalid_url' === $data['rcs_code'] && str_contains( $data['rendered'], 'This is your fallback content.' ) && str_ends_with( $data['rendered'], '<b>Offline</b>' ) && ! str_contains( wp_json_encode( $data ), 'private-marker' ), 'A fallback hid the problem, or the message disclosed an address.' );
	rcs_ab_assert( '<b>Offline</b>' === $save( $private + array( 'fallback' => '<b>Offline</b>' ) ), 'Visitors received the editor message.' );
	$data = $preview( array( 'find' => '/(/', 'replace' => 'x', 'fallback' => str_repeat( 'f', 4097 ) ) + $fixture_attrs );
	rcs_ab_assert( '' === $data['rendered'] && 'invalid_fallback' === $data['rcs_code'], 'A refused setting was not explained.' );
	register_block_type( 'rcs-test/other', array( 'api_version' => 3, 'render_callback' => static fn() => 'other' ) );
	rcs_ab_assert( array( 'rendered' => 'other' ) === $preview( array(), '/wp/v2/block-renderer/rcs-test/other' ), 'Another block received this plugin\'s message.' );
	unregister_block_type( 'rcs-test/other' );
	// Malformed or error REST responses pass through explain_preview() untouched.
	$req = new WP_REST_Request( 'POST', '/wp/v2/block-renderer/remote-content-shortcode/remote-content' );
	$err = new WP_Error( 'rest_err' );
	rcs_ab_assert( $err === Remote_Content_Shortcode_Block::explain_preview( $err, array(), $req ), 'WP_Error was altered by explain_preview().' );
	$scalar = new WP_REST_Response( 'plain' );
	rcs_ab_assert( 'plain' === Remote_Content_Shortcode_Block::explain_preview( $scalar, array(), $req )->get_data(), 'Non-array REST payload was altered.' );
	RemoteContentShortcode::get_instance()->remote_content_shortcode( array( 'url' => 'file:///none' ) );
	$empty_data = Remote_Content_Shortcode_Block::explain_preview( new WP_REST_Response( array() ), array(), $req )->get_data();
	rcs_ab_assert( 'invalid_url' === ( $empty_data['rcs_code'] ?? '' ), 'Missing rendered key was not explained.' );
} finally {
	wp_set_current_user( $old_user );
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $author );
}
wp_set_current_user( 0 );
rcs_ab_assert( is_wp_error( Remote_Content_Shortcode_Admin::process_action( array( 'rcs_action' => 'test' ) ) ), 'Anonymous admin action accepted.' );
rcs_ab_assert( is_wp_error( RemoteContentShortcode::get_instance()->diagnose( array() ) ), 'Anonymous diagnostics accepted.' );
$request = new WP_REST_Request( 'POST', '/wp/v2/block-renderer/remote-content-shortcode/remote-content' );
$request->set_param( 'context', 'edit' );
$response = rest_do_request( $request );
rcs_ab_assert( in_array( $response->get_status(), array( 401, 403 ), true ), 'Anonymous core block renderer accepted.' );
$handle = 'remote-content-shortcode-remote-content-editor-script';
$editor_data = static function () use ( $handle ) {
	wp_scripts()->add_data( $handle, 'data', '' );
	Remote_Content_Shortcode_Block::localize_editor();
	preg_match( '/^var rcsBlockEditor = (.*);$/m', (string) wp_scripts()->get_data( $handle, 'data' ), $match );
	return json_decode( $match[1] ?? '', true );
};
$credentials = static fn() => array( 'docs_api' => array( 'type' => 'constant' ), 'bad alias' => array(), 7 => array() );
$broken = static fn() => 'malformed';
$unsafe = static fn() => 'javascript:alert(1)';
add_filter( 'remote_content_shortcode_credentials', $credentials );
try {
	$data = $editor_data();
	rcs_ab_assert( array() === $data['aliases'] && '' === $data['toolsUrl'], 'Logged-out visitors received connection names or administrator links.' );
	wp_set_current_user( 1 );
	$data = $editor_data();
	rcs_ab_assert( array( 'docs_api', '7' ) === $data['aliases'], 'The editor must suggest valid connection names only.' );
	rcs_ab_assert( str_contains( $data['toolsUrl'], 'tools.php?page=remote-content-shortcode' ) && $data['showProHint'] && str_starts_with( $data['proUrl'], 'https://' ), 'Administrator editor links are missing.' );
	add_filter( 'remote_content_shortcode_credentials', $broken, 99 );
	add_filter( 'remote_content_shortcode_pro_url', $unsafe );
	add_filter( 'remote_content_shortcode_show_pro_overview', '__return_false' );
	$data = $editor_data();
	rcs_ab_assert( array() === $data['aliases'] && '' === $data['proUrl'] && ! $data['showProHint'], 'Malformed filter values reached the editor.' );
	add_filter( 'remote_content_shortcode_pro_url', '__return_empty_array', 20 );
	rcs_ab_assert( '' === $editor_data()['proUrl'], 'A non-string Pro link reached the editor.' );
	Remote_Content_Shortcode_Admin::assets( 'edit.php' );
	rcs_ab_assert( ! wp_style_is( 'remote-content-shortcode-editor' ), 'Plugin styles loaded on another admin page.' );
	Remote_Content_Shortcode_Admin::assets( 'tools_page_remote-content-shortcode' );
	rcs_ab_assert( wp_style_is( 'remote-content-shortcode-editor' ), 'Plugin styles are missing from its own page.' );
} finally {
	remove_filter( 'remote_content_shortcode_credentials', $broken, 99 );
	remove_filter( 'remote_content_shortcode_credentials', $credentials );
	remove_filter( 'remote_content_shortcode_pro_url', $unsafe );
	remove_filter( 'remote_content_shortcode_show_pro_overview', '__return_false' );
	remove_filter( 'remote_content_shortcode_pro_url', '__return_empty_array', 20 );
	wp_scripts()->add_data( $handle, 'data', '' );
	wp_dequeue_style( 'remote-content-shortcode-editor' );
	wp_set_current_user( 0 );
}
$subscriber = wp_insert_user( array( 'user_login' => 'rcs-test-' . wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
rcs_ab_assert( ! is_wp_error( $subscriber ), 'Could not create subscriber fixture.' );
try {
	wp_set_current_user( $subscriber );
	$nonce = wp_create_nonce( 'rcs_tools' );
	foreach ( array( 'test', 'clear' ) as $action ) {
		rcs_ab_assert( is_wp_error( Remote_Content_Shortcode_Admin::process_action( array( 'rcs_action' => $action, '_wpnonce' => $nonce ) ) ), 'Subscriber admin action accepted.' );
	}
	rcs_ab_assert( is_wp_error( RemoteContentShortcode::get_instance()->diagnose( array() ) ), 'Subscriber diagnostics accepted.' );
} finally {
	wp_set_current_user( $old_user );
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $subscriber );
}
wp_set_current_user( 1 );
rcs_ab_assert( is_wp_error( Remote_Content_Shortcode_Admin::process_action( array( 'rcs_action' => 'clear', '_wpnonce' => 'invalid' ) ) ), 'Invalid nonce accepted.' );
$diag = RemoteContentShortcode::get_instance()->diagnose( array( 'url' => 'http://user:secret@127.0.0.1/?token=sensitive', 'cache' => 'false' ) );
$encoded = wp_json_encode( $diag );
rcs_ab_assert( ! str_contains( $encoded, 'secret' ) && ! str_contains( $encoded, 'sensitive' ), 'Diagnostics exposed URL secrets.' );
$saved_post = $_POST;
$saved_request = $_REQUEST;
$saved_method = $_SERVER['REQUEST_METHOD'] ?? null;
$page_user = get_current_user_id();
$buffer_level = ob_get_level();
try {
	wp_set_current_user( 1 );
	$_POST = array( 'rcs_action' => 'test', '_wpnonce' => wp_create_nonce( 'rcs_tools' ), 'url' => 'http://name:page-private-password@127.0.0.1/?token=private-marker', 'cache' => 'false' );
	$_REQUEST = $_POST;
	$_SERVER['REQUEST_METHOD'] = 'POST';
	ob_start();
	Remote_Content_Shortcode_Admin::page();
	$page_html = ob_get_clean();
	rcs_ab_assert( preg_match( '/name="cache_ttl"/', $page_html ) && str_contains( $page_html, 'value="generate"' ), 'Builder must include cache settings for the generated shortcode.' );
	rcs_ab_assert( str_contains( $page_html, esc_html__( 'Test requests fetch fresh content and bypass visitor caching. Cache settings belong in the shortcode or block.', 'remote-content-shortcode' ) ), 'Administrator test form does not explain cache bypass.' );
	rcs_ab_assert( ! str_contains( $page_html, 'page-private-password' ) && ! str_contains( $page_html, 'private-marker' ) && ! str_contains( $page_html, '127.0.0.1' ), 'Admin page echoed source URL secrets.' );
	foreach ( array( 'Successful import', 'Error code', 'HTTP status', 'Cache', 'Matching elements', 'Elapsed time (ms)', 'Not available' ) as $label ) {
		rcs_ab_assert( str_contains( $page_html, esc_html( __( $label, 'remote-content-shortcode' ) ) ), 'Admin page omitted readable diagnostic label.' );
	}
	rcs_ab_assert( str_contains( $page_html, '<dd>' . esc_html__( 'No', 'remote-content-shortcode' ) . '</dd>' ), 'Admin page did not display failed import as No.' );
} finally {
	while ( ob_get_level() > $buffer_level ) { ob_end_clean(); }
	$_POST = $saved_post;
	$_REQUEST = $saved_request;
	if ( null === $saved_method ) { unset( $_SERVER['REQUEST_METHOD'] ); } else { $_SERVER['REQUEST_METHOD'] = $saved_method; }
	wp_set_current_user( $page_user );
}
set_transient( 'rcs_admin_unrelated', 'safe', 60 );
$result = Remote_Content_Shortcode_Admin::process_action( array( 'rcs_action' => 'clear', '_wpnonce' => wp_create_nonce( 'rcs_tools' ), 'url' => 'https://example.com/one' ) );
rcs_ab_assert( ! is_wp_error( $result ) && 'safe' === get_transient( 'rcs_admin_unrelated' ), 'Targeted clear affected unrelated transient.' );
delete_transient( 'rcs_admin_unrelated' );
wp_set_current_user( $old_user );
echo "PASS dynamic block equivalence, safe attributes, admin permissions, nonce and redaction\n";
