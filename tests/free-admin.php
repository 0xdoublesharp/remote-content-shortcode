<?php
/** Free admin boundary cases. Run with wp eval-file on a disposable WordPress site. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
function rcs_free_assert( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }
rcs_free_assert( class_exists( 'Remote_Content_Shortcode_Secrets' ), 'Authenticated secret storage is missing.' );
rcs_free_assert( class_exists( 'Remote_Content_Shortcode_Connections' ), 'Scoped UI connections are missing.' );
$tests = array();
$fixture = static fn( $alias = 'free-test' ) => array( '_wpnonce' => wp_create_nonce( 'rcs_connections' ), 'alias' => $alias, 'auth' => 'bearer', 'origin' => 'https://example.com', 'path' => '/endpoint', 'methods' => array( 'GET' ), 'header' => 'X-API-Key', 'secret' => 'test-secret-unique' );
$tests['vault authenticates and rejects tampering'] = static function () {
	$sealed = Remote_Content_Shortcode_Secrets::seal( 'secret-value' );
	rcs_free_assert( is_string( $sealed ) && ! str_contains( $sealed, 'secret-value' ) && 'secret-value' === Remote_Content_Shortcode_Secrets::open( $sealed ), 'Vault round trip failed.' );
	foreach ( array( '', 'v9:broken', $sealed . '!', substr_replace( $sealed, 'AAAA', -8, 4 ) ) as $bad ) { rcs_free_assert( is_wp_error( Remote_Content_Shortcode_Secrets::open( $bad ) ), 'Corrupt envelope opened.' ); }
	$change = static fn() => 'changed-salt'; add_filter( 'salt', $change );
	try { rcs_free_assert( is_wp_error( Remote_Content_Shortcode_Secrets::open( $sealed ) ), 'Changed salts opened old secret.' ); } finally { remove_filter( 'salt', $change ); }
};
$tests['vault supports bounded encrypted payloads independently of credential limits'] = static function () {
	$value = str_repeat( 'a', 1048576 ); $sealed = Remote_Content_Shortcode_Secrets::seal( $value );
	rcs_free_assert( is_string( $sealed ) && $value === Remote_Content_Shortcode_Secrets::open( $sealed ), 'One MiB authenticated payload failed.' );
	rcs_free_assert( is_wp_error( Remote_Content_Shortcode_Secrets::seal( $value . 'a' ) ) && is_wp_error( Remote_Content_Shortcode_Secrets::open( str_repeat( 'x', 1400001 ) ) ), 'Vault exceeded payload bounds.' );
};
$tests['connections require permission and nonce'] = static function () use ( $fixture ) {
	wp_set_current_user( 0 );
	rcs_free_assert( is_wp_error( Remote_Content_Shortcode_Connections::save( $fixture() ) ) && is_wp_error( Remote_Content_Shortcode_Connections::delete( 'free-test' ) ), 'Anonymous mutation allowed.' );
	wp_set_current_user( 1 ); $data = $fixture(); $data['_wpnonce'] = 'bad';
	rcs_free_assert( is_wp_error( Remote_Content_Shortcode_Connections::save( $data ) ), 'Bad save nonce accepted.' );
	$_REQUEST['_wpnonce'] = 'bad'; rcs_free_assert( is_wp_error( Remote_Content_Shortcode_Connections::delete( 'free-test' ) ), 'Bad delete nonce accepted.' );
};
$tests['connections retain replace and delete encrypted secrets'] = static function () use ( $fixture ) {
	$data = $fixture(); rcs_free_assert( 'free-test' === Remote_Content_Shortcode_Connections::save( $data ), 'Save failed.' );
	$data['secret'] = ''; rcs_free_assert( 'free-test' === Remote_Content_Shortcode_Connections::save( $data ) && 'test-secret-unique' === Remote_Content_Shortcode_Connections::secret( 'free-test' ), 'Blank secret did not retain.' );
	$data['secret'] = 'replacement'; rcs_free_assert( 'free-test' === Remote_Content_Shortcode_Connections::save( $data ) && 'replacement' === Remote_Content_Shortcode_Connections::secret( 'free-test' ), 'Replacement failed.' );
	rcs_free_assert( ! str_contains( wp_json_encode( Remote_Content_Shortcode_Connections::all() ), 'replacement' ) && ! str_contains( wp_json_encode( get_option( 'rcs_connections_v1' ) ), 'replacement' ), 'Secret leaked into metadata or option.' );
	$data['delete_secret'] = '1'; rcs_free_assert( 'free-test' === Remote_Content_Shortcode_Connections::save( $data ) && is_wp_error( Remote_Content_Shortcode_Connections::secret( 'free-test' ) ), 'Explicit secret removal failed.' );
	$_REQUEST['_wpnonce'] = wp_create_nonce( 'rcs_connections' ); rcs_free_assert( true === Remote_Content_Shortcode_Connections::delete( 'free-test' ) && true === Remote_Content_Shortcode_Connections::delete( 'free-test' ), 'Delete is not idempotent.' );
};
foreach ( array( 'remove secret', 'delete connection' ) as $mutation ) {
	$tests[ 'expired connection writers cannot undo ' . $mutation ] = static function () use ( $fixture, $mutation ) {
		rcs_free_assert( 'alpha' === Remote_Content_Shortcode_Connections::save( $fixture( 'alpha' ) ) && 'beta' === Remote_Content_Shortcode_Connections::save( $fixture( 'beta' ) ), 'Could not seed expired writer fixture.' );
		$concurrent = null;
		$interleave = static function ( $value ) use ( &$interleave, &$concurrent, $fixture, $mutation ) {
			remove_filter( 'pre_update_option_' . Remote_Content_Shortcode_Connections::OPTION, $interleave );
			// Simulate the first writer stalling until its lease expires, then a second writer taking over.
			update_option( Remote_Content_Shortcode_Connections::LOCK, ( time() - 1 ) . ':expired-writer', false );
			if ( 'delete connection' === $mutation ) {
				$_REQUEST['_wpnonce'] = wp_create_nonce( 'rcs_connections' );
				$concurrent = Remote_Content_Shortcode_Connections::delete( 'alpha' );
			} else {
				$data = $fixture( 'alpha' ); $data['secret'] = ''; $data['delete_secret'] = '1';
				$concurrent = Remote_Content_Shortcode_Connections::save( $data );
			}
			return $value;
		};
		add_filter( 'pre_update_option_' . Remote_Content_Shortcode_Connections::OPTION, $interleave );
		try { $beta = $fixture( 'beta' ); $beta['path'] = '/edited'; $result = Remote_Content_Shortcode_Connections::save( $beta ); }
		finally { remove_filter( 'pre_update_option_' . Remote_Content_Shortcode_Connections::OPTION, $interleave ); }
		rcs_free_assert( null !== $concurrent && ! is_wp_error( $concurrent ), 'The replacement writer did not complete its removal.' );
		rcs_free_assert( is_wp_error( $result ) && 'connection_storage_failed' === $result->get_error_code() && is_wp_error( Remote_Content_Shortcode_Connections::secret( 'alpha' ) ), 'An expired writer restored deleted credentials.' );
		rcs_free_assert( 'beta' === Remote_Content_Shortcode_Connections::save( $beta ) && is_wp_error( Remote_Content_Shortcode_Connections::secret( 'alpha' ) ), 'Retrying the expired edit lost the successful removal.' );
	};
	$tests[ 'connection edits preserve concurrent ' . $mutation ] = static function () use ( $fixture, $mutation ) {
		rcs_free_assert( 'alpha' === Remote_Content_Shortcode_Connections::save( $fixture( 'alpha' ) ) && 'beta' === Remote_Content_Shortcode_Connections::save( $fixture( 'beta' ) ), 'Could not seed concurrent connections.' );
		$remove = static function () use ( $fixture, $mutation ) {
			if ( 'delete connection' === $mutation ) {
				$_REQUEST['_wpnonce'] = wp_create_nonce( 'rcs_connections' );
				return Remote_Content_Shortcode_Connections::delete( 'alpha' );
			}
			$data = $fixture( 'alpha' ); $data['secret'] = ''; $data['delete_secret'] = '1';
			return Remote_Content_Shortcode_Connections::save( $data );
		};
		$concurrent = null;
		$interleave = static function ( $value ) use ( &$interleave, &$concurrent, $remove ) {
			remove_filter( 'pre_update_option_' . Remote_Content_Shortcode_Connections::OPTION, $interleave );
			$concurrent = $remove();
			return $value;
		};
		add_filter( 'pre_update_option_' . Remote_Content_Shortcode_Connections::OPTION, $interleave );
		try {
			$beta = $fixture( 'beta' ); $beta['path'] = '/edited';
			rcs_free_assert( 'beta' === Remote_Content_Shortcode_Connections::save( $beta ), 'Outer connection edit failed.' );
		} finally { remove_filter( 'pre_update_option_' . Remote_Content_Shortcode_Connections::OPTION, $interleave ); }
		if ( is_wp_error( $concurrent ) ) {
			rcs_free_assert( 'connection_busy' === $concurrent->get_error_code() && ! is_wp_error( $remove() ), 'Contended connection removal could not be retried.' );
		}
		rcs_free_assert( is_wp_error( Remote_Content_Shortcode_Connections::secret( 'alpha' ) ), 'A concurrent edit restored a removed secret.' );
		rcs_free_assert( '/edited' === Remote_Content_Shortcode_Connections::all()['beta']['path'], 'Concurrent removal lost another connection edit.' );
	};
}
$tests['late option cache repopulation cannot restore removed credentials'] = static function () use ( $fixture ) {
	global $wpdb;
	rcs_free_assert( 'alpha' === Remote_Content_Shortcode_Connections::save( $fixture( 'alpha' ) ) && 'beta' === Remote_Content_Shortcode_Connections::save( $fixture( 'beta' ) ), 'Could not seed delayed reader fixture.' );
	$stale = get_option( Remote_Content_Shortcode_Connections::OPTION );
	$_REQUEST['_wpnonce'] = wp_create_nonce( 'rcs_connections' );
	rcs_free_assert( true === Remote_Content_Shortcode_Connections::delete( 'alpha' ), 'Could not remove the delayed reader secret.' );
	$pending = false; $poisoned = false;
	$repopulate = static function ( $sql ) use ( &$pending, &$poisoned, $stale ) {
		if ( str_starts_with( $sql, 'INSERT IGNORE INTO' ) && str_contains( $sql, "'" . Remote_Content_Shortcode_Connections::LOCK . "'" ) ) {
			$pending = true;
			wp_cache_delete( 'alloptions', 'options' );
		} elseif ( $pending && str_starts_with( $sql, 'SELECT' ) ) {
			// Resume an older reader after the new writer has invalidated the option cache.
			$pending = false; $poisoned = true;
			wp_cache_set( Remote_Content_Shortcode_Connections::OPTION, maybe_serialize( $stale ), 'options' );
		}
		return $sql;
	};
	add_filter( 'query', $repopulate );
	try { $beta = $fixture( 'beta' ); $beta['path'] = '/edited'; $result = Remote_Content_Shortcode_Connections::save( $beta ); }
	finally { remove_filter( 'query', $repopulate ); }
	$stored = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Remote_Content_Shortcode_Connections::OPTION ) ) );
	rcs_free_assert( $poisoned && 'beta' === $result && ! isset( $stored['alpha'] ) && '/edited' === ( $stored['beta']['path'] ?? null ), 'A delayed option cache reader restored removed credentials.' );
};
$tests['connection mutations respect active locks and recover expired locks'] = static function () use ( $fixture ) {
	rcs_free_assert( 'alpha' === Remote_Content_Shortcode_Connections::save( $fixture( 'alpha' ) ), 'Could not seed locked inventory.' );
	$old = get_option( Remote_Content_Shortcode_Connections::OPTION );
	$owner = ( time() + 60 ) . ':active-owner';
	rcs_free_assert( add_option( Remote_Content_Shortcode_Connections::LOCK, $owner, '', false ), 'Could not reserve connection lock.' );
	try {
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'rcs_connections' );
		foreach ( array( Remote_Content_Shortcode_Connections::save( $fixture( 'beta' ) ), Remote_Content_Shortcode_Connections::delete( 'alpha' ) ) as $result ) {
			rcs_free_assert( is_wp_error( $result ) && 'connection_busy' === $result->get_error_code(), 'Active connection mutation lock was ignored.' );
		}
		rcs_free_assert( $old === get_option( Remote_Content_Shortcode_Connections::OPTION ) && $owner === get_option( Remote_Content_Shortcode_Connections::LOCK ), 'Contended mutation changed the inventory or lock owner.' );
		update_option( Remote_Content_Shortcode_Connections::LOCK, ( time() - 1 ) . ':expired-owner', false );
		rcs_free_assert( 'beta' === Remote_Content_Shortcode_Connections::save( $fixture( 'beta' ) ), 'Expired connection lock was not recovered.' );
		rcs_free_assert( false === get_option( Remote_Content_Shortcode_Connections::LOCK, false ), 'Successful mutation leaked its connection lock.' );
	} finally { delete_option( Remote_Content_Shortcode_Connections::LOCK ); }
};
$tests['connection mutation exceptions release the lock without changing secrets'] = static function () use ( $fixture ) {
	rcs_free_assert( 'alpha' === Remote_Content_Shortcode_Connections::save( $fixture( 'alpha' ) ), 'Could not seed exception fixture.' );
	$old = get_option( Remote_Content_Shortcode_Connections::OPTION );
	$throw = static function () { throw new RuntimeException( 'connection write interrupted' ); };
	add_filter( 'pre_update_option_' . Remote_Content_Shortcode_Connections::OPTION, $throw );
	$caught = false;
	try { Remote_Content_Shortcode_Connections::save( $fixture( 'beta' ) ); }
	catch ( RuntimeException $error ) { $caught = 'connection write interrupted' === $error->getMessage(); }
	finally { remove_filter( 'pre_update_option_' . Remote_Content_Shortcode_Connections::OPTION, $throw ); }
	rcs_free_assert( $caught && $old === get_option( Remote_Content_Shortcode_Connections::OPTION ) && false === get_option( Remote_Content_Shortcode_Connections::LOCK, false ), 'Interrupted mutation changed secrets or retained its lock.' );
	rcs_free_assert( 'beta' === Remote_Content_Shortcode_Connections::save( $fixture( 'beta' ) ), 'Interrupted mutation blocked the next edit.' );
};
$tests['numeric aliases survive storage and remain usable credentials'] = static function () use ( $fixture ) {
	foreach ( array( '0', '123', '-123', '00123' ) as $alias ) {
		$data = $fixture( $alias );
		rcs_free_assert( $alias === Remote_Content_Shortcode_Connections::save( $data ), 'Numeric alias could not be saved.' );
		$sources = apply_filters( 'remote_content_shortcode_credentials', array() );
		rcs_free_assert( $alias === ( $sources[ $alias ]['key'] ?? null ), 'Numeric alias disappeared or its credential key changed type.' );
		rcs_free_assert( array( 'Authorization' => 'Bearer test-secret-unique' ) === Remote_Content_Shortcode_Credentials::headers( $sources[ $alias ], 'https://example.com/endpoint', 'GET' ), 'Stored numeric alias could not authenticate.' );
		$all = Remote_Content_Shortcode_Connections::all();
		rcs_free_assert( isset( $all[ $alias ] ) && false === $all[ $alias ]['read_only'] && true === $all[ $alias ]['has_secret'], 'Numeric connection was hidden from administrators.' );
		$data['secret'] = '';
		rcs_free_assert( $alias === Remote_Content_Shortcode_Connections::save( $data ) && 'test-secret-unique' === Remote_Content_Shortcode_Connections::secret( $alias ), 'Editing a numeric alias lost its saved secret.' );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'rcs_connections' );
		rcs_free_assert( true === Remote_Content_Shortcode_Connections::delete( $alias ) && ! isset( Remote_Content_Shortcode_Connections::all()[ $alias ] ), 'Numeric alias could not be deleted.' );
	}
};
$tests['connection listing reads its inventory a constant number of times'] = static function () use ( $fixture ) {
	global $wpdb;
	rcs_free_assert( 'inventory' === Remote_Content_Shortcode_Connections::save( $fixture( 'inventory' ) ), 'Could not create inventory fixture.' );
	$row = get_option( Remote_Content_Shortcode_Connections::OPTION )['inventory'];
	$rows = array();
	for ( $i = 0; $i < Remote_Content_Shortcode_Connections::LIMIT; ++$i ) { $rows[ 'inventory-' . $i ] = $row; }
	update_option( Remote_Content_Shortcode_Connections::OPTION, $rows, false );
	$reads = 0;
	$lookup = $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Remote_Content_Shortcode_Connections::OPTION );
	$observe = static function ( $sql ) use ( &$reads, $lookup ) { if ( $lookup === $sql ) { ++$reads; } return $sql; };
	add_filter( 'query', $observe );
	try { $all = Remote_Content_Shortcode_Connections::all(); }
	finally { remove_filter( 'query', $observe ); }
	rcs_free_assert( count( $rows ) === count( $all ) && true === $all['inventory-0']['has_secret'], 'Listing lost connection metadata.' );
	rcs_free_assert( $reads > 0 && $reads <= 3, 'Listing repeatedly loaded and validated the full inventory: ' . $reads . ' reads.' );
};
$tests['connections reject malformed scopes and reserved headers'] = static function () use ( $fixture ) {
	foreach ( array( 'alias' => array( '', 'bad alias', str_repeat( 'a', 65 ), array() ), 'auth' => array( 'oauth', array() ), 'origin' => array( 'http://example.com', 'https://user:pass@example.com', 'https://example.com/a', 'https://example.com?key=secret' ), 'path' => array( '', 'endpoint', '/a?b', '/a\\b', '/a/../b', '/%2e%2e/b', '/a b' ), 'methods' => array( array(), array( 'DELETE' ), array( array( 'GET' ) ), array( new stdClass() ), 'GET' ), 'secret' => array( "bad\nvalue", str_repeat( 'a', 8193 ), array() ) ) as $field => $values ) {
		foreach ( $values as $value ) { $data = $fixture(); $data[ $field ] = $value; rcs_free_assert( is_wp_error( Remote_Content_Shortcode_Connections::save( $data ) ), "Invalid $field accepted." ); }
	}
	foreach ( array( 'Authorization', 'X-Forwarded-For', 'X-Original-URL', 'X-HTTP-Method-Override', 'X-Host', "X-Key\r\nBad" ) as $header ) { $data = $fixture(); $data['auth'] = 'api_key'; $data['header'] = $header; rcs_free_assert( is_wp_error( Remote_Content_Shortcode_Connections::save( $data ) ), 'Unsafe header accepted.' ); }
	foreach ( array( 'basic' => 'user:password', 'bearer' => 'token', 'api_key' => 'value' ) as $auth => $secret ) { $data = $fixture(); $data['auth'] = $auth; $data['secret'] = $secret; rcs_free_assert( 'free-test' === Remote_Content_Shortcode_Connections::save( $data ), 'Supported authentication rejected.' ); }
};
$tests['code aliases win and are read only'] = static function () use ( $fixture ) {
	$code = static function ( $sources ) { $source = array( 'type' => 'constant', 'key' => 'CODE_KEY', 'origin' => 'https://example.com', 'path' => '/endpoint', 'methods' => array( 'GET' ) ); $sources['configured'] = $source; $sources['123'] = $source; return $sources; };
	add_filter( 'remote_content_shortcode_credentials', $code, 10 );
	try {
		foreach ( array( 'configured', '123' ) as $alias ) {
			rcs_free_assert( is_wp_error( Remote_Content_Shortcode_Connections::save( $fixture( $alias ) ) ), 'Code alias overwritten.' );
			$_REQUEST['_wpnonce'] = wp_create_nonce( 'rcs_connections' ); rcs_free_assert( is_wp_error( Remote_Content_Shortcode_Connections::delete( $alias ) ), 'Code alias deleted.' );
			$all = Remote_Content_Shortcode_Connections::all(); rcs_free_assert( array( 'read_only' => true ) === ( $all[ $alias ] ?? null ), 'Code metadata unsafe or a numeric code alias was hidden.' );
		}
	} finally { remove_filter( 'remote_content_shortcode_credentials', $code, 10 ); }
};
$tests['connections have a bounded inventory and emit scoped definitions'] = static function () use ( $fixture ) {
	delete_option( 'rcs_connections_v1' );
	for ( $i = 0; $i < 32; ++$i ) { rcs_free_assert( 'limit-' . $i === Remote_Content_Shortcode_Connections::save( $fixture( 'limit-' . $i ) ), 'Inventory filled early.' ); }
	rcs_free_assert( is_wp_error( Remote_Content_Shortcode_Connections::save( $fixture( 'overflow' ) ) ), 'Inventory limit ignored.' );
	$sources = apply_filters( 'remote_content_shortcode_credentials', array() );
	rcs_free_assert( 'connection' === $sources['limit-0']['type'] && 'limit-0' === $sources['limit-0']['key'] && '/endpoint' === $sources['limit-0']['path'] && array( 'GET' ) === $sources['limit-0']['methods'], 'Scoped definition missing.' );
};
$page = static function ( $tab, $post = array() ) {
	$saved = array( $_GET, $_POST, $_REQUEST, $_SERVER['REQUEST_METHOD'] ?? null ); $level = ob_get_level();
	try { $_GET = array( 'tab' => $tab ); $_POST = $post; $_REQUEST = array_merge( $_GET, $post ); $_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET'; ob_start(); Remote_Content_Shortcode_Admin::page(); return ob_get_clean(); }
	finally { while ( ob_get_level() > $level ) { ob_end_clean(); } list( $_GET, $_POST, $_REQUEST, $_SERVER['REQUEST_METHOD'] ) = $saved; }
};
$tests['native tabs render escaped extensions and every built in page'] = static function () use ( $page ) {
	foreach ( array( 'builder', 'connections', 'cache', 'usage', 'help', 'unknown', array( 'bad' ) ) as $tab ) { $html = $page( $tab ); rcs_free_assert( str_contains( $html, 'nav-tab-wrapper' ) && str_contains( $html, 'Remote content' ), 'Tab did not render.' ); }
	$tabs = static function ( $tabs ) { $tabs['extension'] = '<script>bad</script>'; $tabs['bad/slug'] = 'ignored'; return $tabs; }; $render = static function () { echo 'extension content'; };
	add_filter( 'remote_content_shortcode_admin_tabs', $tabs ); add_action( 'remote_content_shortcode_admin_tab_extension', $render );
	try { $html = $page( 'extension' ); rcs_free_assert( str_contains( $html, 'extension content' ) && ! str_contains( $html, '<script>bad' ) && ! str_contains( $html, 'bad/slug' ), 'Unsafe extension tabs.' ); } finally { remove_filter( 'remote_content_shortcode_admin_tabs', $tabs ); remove_action( 'remote_content_shortcode_admin_tab_extension', $render ); }
};
$tests['builder encodes shortcode delimiters and rejects inline secrets'] = static function () use ( $page ) {
	$input = array( '_wpnonce' => wp_create_nonce( 'rcs_tools' ), 'rcs_action' => 'generate', 'url' => 'https://example.com/?x="[evil]"&y=1', 'selector' => '[title="hi"]', 'fallback' => '</textarea><script>alert(1)</script>', 'body' => '[remote_content url="https://evil.invalid"]', 'method' => 'POST' );
	$blocked = Remote_Content_Shortcode_Admin::process_action( $input ); rcs_free_assert( is_wp_error( $blocked ), 'Nested shortcode body accepted.' ); $input['body'] = 'field=value';
	$result = Remote_Content_Shortcode_Admin::process_action( $input ); rcs_free_assert( is_string( $result ) && str_contains( $result, 'decode_atts="true"' ) && str_contains( $result, '&#91;' ) && ! str_contains( $result, '[evil]' ) && ! str_contains( $result, 'evil.invalid' ), 'Unsafe shortcode generation.' );
	$html = $page( 'builder', $input ); rcs_free_assert( ! str_contains( $html, '<script>alert' ) && str_contains( $html, 'Generated shortcode' ), 'Builder output escaped its textarea.' );
	$input['userpwd'] = 'raw:password'; rcs_free_assert( is_wp_error( Remote_Content_Shortcode_Admin::process_action( $input ) ), 'Inline credentials accepted.' );
};
$tests['builder preserves quoted edge values through the real parser'] = static function () {
	$input = array( '_wpnonce' => wp_create_nonce( 'rcs_tools' ), 'rcs_action' => 'generate', 'url' => 'http://source.rcs.test/ok', 'selector' => '.no-such-element', 'fallback' => '"quoted [edge]"' );
	$generated = Remote_Content_Shortcode_Admin::process_action( $input );
	rcs_free_assert( is_string( $generated ) && '"quoted &#091;edge]"' === do_shortcode( $generated ), 'Builder lost literal edge quotes or brackets.' );
	rcs_free_assert( '"quoted &#091;edge]"' === do_shortcode( str_replace( '&', '&amp;', $generated ) ), 'A shortcode pasted into the Classic editor lost its values.' );
};
$tests['builder preserves regex backslashes through the real parser'] = static function () {
	$input = array( '_wpnonce' => wp_create_nonce( 'rcs_tools' ), 'rcs_action' => 'generate', 'url' => 'http://source.rcs.test/ok', 'cache' => 'false' );
	$offline = static fn() => array( 'headers' => array(), 'body' => 'Version 123', 'response' => array( 'code' => 200 ) );
	add_filter( 'pre_http_request', $offline );
	try {
		foreach ( array(
			array( 'find' => '~\\d+~', 'replace' => 'X', 'expected' => 'Version X' ),
			array( 'find' => '~(Version) ([0-9]+)~', 'replace' => '\\2 \\1', 'expected' => '123 Version' ),
		) as $case ) {
			$atts = array_merge( $input, $case );
			$direct = RemoteContentShortcode::get_instance()->remote_content_shortcode( $atts );
			$generated = Remote_Content_Shortcode_Admin::process_action( $atts );
			rcs_free_assert( $case['expected'] === $direct && is_string( $generated ) && $direct === do_shortcode( $generated ), 'Generated shortcode changed a regex escape or replacement backreference.' );
		}
	} finally { remove_filter( 'pre_http_request', $offline ); }
};
$document = static function ( $html ) {
	$document = new DOMDocument();
	$previous = libxml_use_internal_errors( true );
	try { $document->loadHTML( '<?xml encoding="utf-8" ?>' . $html ); }
	finally { libxml_clear_errors(); libxml_use_internal_errors( $previous ); }
	return new DOMXPath( $document );
};
$tests['builder omits shortcode defaults and only encloses a POST body'] = static function () use ( $page, $document ) {
	$input = array( '_wpnonce' => wp_create_nonce( 'rcs_tools' ), 'rcs_action' => 'generate', 'url' => 'https://example.com/', 'method' => 'GET', 'timeout' => '10', 'cache' => 'true', 'cache_ttl' => '3600', 'stale_ttl' => '0', 'rewrite_urls' => 'false', 'strip_tags' => 'false', 'htmlentities' => 'false', 'body' => 'field=value' );
	$minimal = '[remote_content url="https://example.com/"]';
	rcs_free_assert( $minimal === Remote_Content_Shortcode_Admin::process_action( $input ), 'The default GET emitted redundant attributes or an enclosed body.' );
	$xpath = $document( $page( 'builder' ) );
	rcs_free_assert( '10' === $xpath->evaluate( 'string(//input[@name="timeout"]/@value)' ), 'Builder timeout differs from the shortcode default.' );
	$input['method'] = 'POST'; $input['timeout'] = '0'; $input['cache_ttl'] = '1.5'; $input['stale_ttl'] = '1e100';
	$code = Remote_Content_Shortcode_Admin::process_action( $input );
	foreach ( array( 'method' => 'POST', 'timeout' => '1', 'cache_ttl' => '1', 'stale_ttl' => '86400' ) as $name => $value ) {
		rcs_free_assert( str_contains( $code, $name . '="' . $value . '"' ), "Builder did not normalize $name." );
	}
	rcs_free_assert( str_ends_with( $code, ']field=value[/remote_content]' ), 'POST lost its enclosed body.' );
};
$tests['builder encodes values only when WordPress could change them'] = static function () {
	$input = array( '_wpnonce' => wp_create_nonce( 'rcs_tools' ), 'rcs_action' => 'generate', 'url' => ' http://source.rcs.test/ok ', 'selector' => 'p', 'userpwd' => ' ' );
	$plain = Remote_Content_Shortcode_Admin::process_action( $input );
	rcs_free_assert( '[remote_content url="http://source.rcs.test/ok" selector="p"]' === $plain, 'A simple shortcode was encoded, or kept the spaces around a pasted address.' );
	rcs_free_assert( str_contains( do_shortcode( $plain ), 'fixture success' ), 'The plain shortcode imports nothing.' );
	foreach ( array( '&', '"', "'", '<', '>', '[', ']', '\\', "\xFF" ) as $character ) {
		$code = Remote_Content_Shortcode_Admin::process_action( array( 'fallback' => 'a' . $character . 'b' ) + $input );
		rcs_free_assert( is_string( $code ) && str_starts_with( $code, '[remote_content decode_atts="true" url="&quot;http://source.rcs.test/ok&quot;" selector="&quot;p&quot;"' ), 'A special character was left unencoded: ' . bin2hex( $character ) );
	}
};
$tests['a pasted alias or address may have spaces around it and a Basic password keeps its own'] = static function () use ( $page, $document, $fixture ) {
	$input = $fixture( ' spaced ' ); $input['origin'] = ' https://example.com '; $input['path'] = ' /endpoint '; $input['secret'] = ' pasted-token ';
	rcs_free_assert( 'spaced' === Remote_Content_Shortcode_Connections::save( $input ) && 'pasted-token' === Remote_Content_Shortcode_Connections::secret( 'spaced' ), 'A pasted connection value was rejected or kept its spaces.' );
	rcs_free_assert( 'https://example.com' === Remote_Content_Shortcode_Connections::all()['spaced']['origin'] && '/endpoint' === Remote_Content_Shortcode_Connections::all()['spaced']['path'], 'Spaces changed the saved scope.' );
	$input = $fixture( 'keyed' ); $input['auth'] = 'api_key'; $input['header'] = ' X-API-Key '; $input['secret'] = ' key ';
	rcs_free_assert( 'keyed' === Remote_Content_Shortcode_Connections::save( $input ) && 'key' === Remote_Content_Shortcode_Connections::secret( 'keyed' ) && 'X-API-Key' === Remote_Content_Shortcode_Connections::all()['keyed']['header'], 'A pasted header or API key kept its spaces.' );
	$input = $fixture( 'basic' ); $input['auth'] = 'basic'; $input['secret'] = 'user: secret ';
	rcs_free_assert( 'basic' === Remote_Content_Shortcode_Connections::save( $input ) && 'user: secret ' === Remote_Content_Shortcode_Connections::secret( 'basic' ), 'A Basic password lost a space that may belong to it.' );
	$input = $fixture( ' draft ' ) + array( 'connection_action' => 'save', 'new_connection' => '1' ); $input['origin'] = 'http://example.com';
	rcs_free_assert( 'draft' === $document( $page( 'connections', $input ) )->evaluate( 'string(//form[input[@name="new_connection"]]//input[@name="alias"]/@value)' ), 'A rejected connection lost its pasted alias.' );
};
$tests['a different authentication type needs its own secret'] = static function () use ( $fixture ) {
	rcs_free_assert( 'free-test' === Remote_Content_Shortcode_Connections::save( $fixture() ), 'Could not save the Bearer connection.' );
	$input = $fixture(); $input['auth'] = 'basic'; $input['secret'] = '';
	$result = Remote_Content_Shortcode_Connections::save( $input );
	rcs_free_assert( is_wp_error( $result ) && 'missing_secret' === $result->get_error_code() && 'bearer' === Remote_Content_Shortcode_Connections::all()['free-test']['auth'], 'A Bearer token was kept for Basic authentication.' );
	rcs_free_assert( 'free-test' === Remote_Content_Shortcode_Connections::save( array( 'delete_secret' => '1' ) + $input ) && ! Remote_Content_Shortcode_Connections::all()['free-test']['has_secret'], 'The type could not be changed while removing the secret.' );
	$input['auth'] = 'bearer';
	rcs_free_assert( 'free-test' === Remote_Content_Shortcode_Connections::save( $input ), 'A connection without a secret could not change its type.' );
};
$tests['a failed test names the setting to correct'] = static function () use ( $page, $document, $fixture ) {
	$connection = $fixture(); $connection['origin'] = 'https://other.rcs.test';
	rcs_free_assert( 'free-test' === Remote_Content_Shortcode_Connections::save( $connection ), 'Could not save the connection for another website.' );
	$respond = static fn() => array( 'headers' => array( 'content-type' => 'text/html' ), 'body' => '<p>Import</p>', 'response' => array( 'code' => 200 ) );
	$refuse = static fn() => new WP_Error( 'http_request_failed', 'cURL error 7: private detail' );
	$cases = array(
		'unconfigured_credentials'   => array( array( 'userpwd' => 'missing' ), 'No saved connection has this alias.', $respond ),
		'credential_origin_mismatch' => array( array( 'userpwd' => 'free-test' ), 'belongs to a different website', $respond ),
		'invalid_regex'              => array( array( 'find' => 'no delimiters' ), 'Check the find pattern.', $respond ),
		'invalid_query_parameter'    => array( array( 'params' => '=en' ), 'Check the forwarded query parameters.', $respond ),
		'selector_no_matches'        => array( array( 'selector' => '.missing' ), 'No matching content.', $respond ),
		'http_request_failed'        => array( array(), 'could not connect to the source', $refuse ),
	);
	foreach ( $cases as $code => list( $settings, $hint, $transport ) ) {
		Remote_Content_Shortcode_Budget::reset();
		add_filter( 'pre_http_request', $transport );
		try { $html = $page( 'builder', $settings + array( '_wpnonce' => wp_create_nonce( 'rcs_tools' ), 'rcs_action' => 'test', 'url' => 'https://source.rcs.test/ok' ) ); }
		finally { remove_filter( 'pre_http_request', $transport ); }
		$xpath = $document( $html );
		rcs_free_assert( str_contains( $xpath->evaluate( 'string(//*[@id="rcs-editor-feedback"])' ), $hint ) && $code === $xpath->evaluate( 'string(//dt[.="Error code"]/following-sibling::dd[1])' ), "$code has no useful message." );
		rcs_free_assert( ! str_contains( $html, 'private detail' ), 'A transport error was disclosed.' );
	}
	$xpath = $document( $page( 'builder', array( '_wpnonce' => wp_create_nonce( 'rcs_tools' ), 'rcs_action' => 'test', 'url' => 'https://source.rcs.test/ok', 'userpwd' => 'two words' ) ) );
	rcs_free_assert( str_contains( $xpath->evaluate( 'string(//*[@id="rcs-editor-feedback"])' ), 'An alias has no spaces.' ) && 'empty' === $xpath->evaluate( 'string(//*[@id="rcs-preview-panel"]/@data-state)' ) && 'Not tested' === $xpath->evaluate( 'string(//*[@id="rcs-preview-status"])' ), 'Refused settings looked like a failed test.' );
	// Tested POST with an unencodable body shows the generation error in the shortcode panel.
	$xpath = $document( $page( 'builder', array( '_wpnonce' => wp_create_nonce( 'rcs_tools' ), 'rcs_action' => 'test', 'url' => 'https://source.rcs.test/ok', 'method' => 'POST', 'body' => '[/remote_content]' ) ) );
	rcs_free_assert( 1 === $xpath->query( '//*[@id="rcs-shortcode-content"]//div[contains(@class,"notice-error")]' )->length, 'Shortcode panel did not show generation failure after test.' );
	rcs_free_assert( 'Custom fallback.' === Remote_Content_Shortcode_Admin::guidance( 'unknown_code', 'Custom fallback.' ), 'Custom guidance default was ignored.' );
};
$tests['the Cache tab keeps the address after clearing'] = static function () use ( $page, $document ) {
	$input = array( '_wpnonce' => wp_create_nonce( 'rcs_tools' ), 'rcs_action' => 'clear' );
	foreach ( array( 'https://example.com/typo' => 'https://example.com/typo', ' ftp://example.com ' => 'ftp://example.com', 'https://user:inline-password@example.com/' => '' ) as $typed => $kept ) {
		$html = $page( 'cache', $input + array( 'url' => $typed ) );
		rcs_free_assert( $kept === $document( $html )->evaluate( 'string(//input[@id="rcs-cache-url"]/@value)' ) && ! str_contains( $html, 'inline-password' ), 'Clearing one address emptied the field, so the next click would clear everything.' );
	}
};
$tests['successful JSON preview shows the full response and honors promotion suppression'] = static function () use ( $page, $document ) {
	$input = array( '_wpnonce' => wp_create_nonce( 'rcs_tools' ), 'rcs_action' => 'test', 'url' => 'http://source.rcs.test/ok' );
	$respond = static fn() => array( 'headers' => array( 'content-type' => 'application/problem+json; charset=utf-8' ), 'body' => '{"status":"ok"}', 'response' => array( 'code' => 200 ) );
	add_filter( 'pre_http_request', $respond );
	try {
		$xpath = $document( $page( 'builder', $input ) );
		$preview = '//*[@id="rcs-preview-content"]';
		rcs_free_assert( 1 === $xpath->query( $preview . '//div[@class="rcs-preview-meta"]/span[.="Full response"]' )->length, 'A preview without a selector should say Full response.' );
		$tip = $xpath->query( $preview . '//p[@class="rcs-pro-tip"]' )->item( 0 );
		rcs_free_assert( $tip && str_contains( $tip->textContent, 'escaped JSON templates' ) && str_contains( $tip->textContent, 'bounded loops' ) && 1 === $xpath->query( './/a', $tip )->length, 'Successful JSON test omitted the contextual Pro tip.' );
		add_filter( 'remote_content_shortcode_show_pro_overview', '__return_false' );
		try { rcs_free_assert( ! str_contains( $page( 'builder', $input ), 'class="rcs-pro-tip"' ), 'Suppression did not hide the JSON Pro tip.' ); }
		finally { remove_filter( 'remote_content_shortcode_show_pro_overview', '__return_false' ); }
	} finally { remove_filter( 'pre_http_request', $respond ); }
	$input['url'] = 'http://127.0.0.1/private';
	$xpath = $document( $page( 'builder', $input ) );
	rcs_free_assert( 'unverified' === $xpath->evaluate( 'string(//*[@id="rcs-shortcode-panel"]/@data-state)' ) && 0 === $xpath->query( $preview . '//p[@class="rcs-pro-tip"]' )->length, 'A failed test presented a verified shortcode or a JSON tip.' );
};
$tests['diagnostic previews isolate remote styles and landmarks'] = static function () use ( $document ) {
	$render = new ReflectionMethod( Remote_Content_Shortcode_Admin::class, 'result' );
	ob_start();
	$render->invoke( null, array( 'html' => '<main><div id="preview-overlay" style="position:fixed;top:0;left:0;width:100vw;height:100vh;z-index:2147483647">Remote preview</div><script>alert(1)</script></main>' ), 'builder' );
	$html = ob_get_clean(); $xpath = $document( $html ); $frame = $xpath->query( '//iframe' )->item( 0 );
	rcs_free_assert( $frame instanceof DOMElement && $frame->hasAttribute( 'sandbox' ) && '' === $frame->getAttribute( 'sandbox' ), 'Preview must use an iframe without sandbox permissions.' );
	rcs_free_assert( '' !== $frame->getAttribute( 'title' ) && 'no-referrer' === $frame->getAttribute( 'referrerpolicy' ), 'Preview needs an accessible title and referrer protection.' );
	rcs_free_assert( 0 === $xpath->query( '//main|//*[@id="preview-overlay"]|//script' )->length, 'Remote markup escaped into the admin document.' );
	$preview = $document( $frame->getAttribute( 'srcdoc' ) );
	rcs_free_assert( 1 === $preview->query( '//*[@id="preview-overlay"]' )->length && 0 === $preview->query( '//script' )->length, 'Isolated preview lost its content or bypassed sanitization.' );
	rcs_free_assert( '_blank' === $preview->evaluate( 'string(//head/base/@target)' ), 'A link would replace the preview with another page.' );
};
$tests['the Builder preview displays escaped source as literal text'] = static function () use ( $page, $document ) {
	$source = '<strong>Tea &amp; coffee</strong>';
	$respond = static fn() => array( 'headers' => array(), 'body' => $source, 'response' => array( 'code' => 200 ) );
	add_filter( 'pre_http_request', $respond );
	try {
		$page_html = $page( 'builder', array( '_wpnonce' => wp_create_nonce( 'rcs_tools' ), 'rcs_action' => 'test', 'url' => 'http://source.rcs.test/ok', 'htmlentities' => 'true' ) );
		$frame = $document( $page_html )->evaluate( 'string(//iframe/@srcdoc)' );
		rcs_free_assert( $source === $document( $frame )->evaluate( 'string(//body)' ), 'The preview rendered markup instead of showing its source.' );
	} finally { remove_filter( 'pre_http_request', $respond ); }
};
$tests['sanitized diagnostic HTML has an accessible name'] = static function () use ( $document ) {
	$render = new ReflectionMethod( Remote_Content_Shortcode_Admin::class, 'result' );
	ob_start(); $render->invoke( null, array( 'html' => '<p>Preview</p>' ), 'builder' ); $xpath = $document( ob_get_clean() );
	$field = $xpath->query( '//details/textarea' )->item( 0 );
	rcs_free_assert( $field instanceof DOMElement && __( 'Sanitized HTML', 'remote-content-shortcode' ) === $field->getAttribute( 'aria-label' ), 'Sanitized HTML textarea is unlabeled.' );
};
$tests['builder retains public fields after generation and errors'] = static function () use ( $page, $document ) {
	$input = array( '_wpnonce' => wp_create_nonce( 'rcs_tools' ), 'rcs_action' => 'generate', 'url' => 'http://source.rcs.test/ok?language=en', 'selector' => '[title="example"]', 'remove' => 'aside', 'userpwd' => 'public_alias', 'fallback' => '</textarea><b>Offline</b>', 'timeout' => '30', 'method' => 'POST', 'find' => '/old/', 'replace' => 'new', 'params' => 'language=en', 'htmlentities' => 'true', 'strip_tags' => 'true', 'cache' => 'false', 'cache_ttl' => '300', 'stale_ttl' => '600', 'rewrite_urls' => 'true', 'body' => 'q=hello&limit=5' );
	foreach ( array( 'generate', 'test' ) as $action ) {
		$input['rcs_action'] = $action; $xpath = $document( $page( 'builder', wp_slash( $input ) ) );
		foreach ( $input as $name => $value ) {
			if ( in_array( $name, array( '_wpnonce', 'rcs_action' ), true ) ) { continue; }
			$field = $xpath->query( '//*[@name="' . $name . '"]' )->item( 0 );
			$actual = $field instanceof DOMElement ? ( 'textarea' === $field->tagName ? $field->textContent : ( 'select' === $field->tagName ? $xpath->evaluate( 'string(option[@selected]/@value)', $field ) : $field->getAttribute( 'value' ) ) ) : null;
			rcs_free_assert( $value === $actual, "Builder lost $name after $action." );
		}
	}
};
$tests['failed connection creation retains scope but never the secret'] = static function () use ( $page, $document, $fixture ) {
	$input = $fixture( 'draft-connection' ); $input['connection_action'] = 'save'; $input['origin'] = 'http://example.com'; $input['path'] = '/draft'; $input['auth'] = 'api_key'; $input['header'] = 'X-Draft-Key'; $input['methods'] = array( 'POST' );
	$html = $page( 'connections', $input ); $xpath = $document( $html );
	foreach ( array( 'alias', 'origin', 'path', 'header' ) as $name ) { rcs_free_assert( $input[ $name ] === $xpath->evaluate( 'string(//input[@name="' . $name . '"]/@value)' ), "Connection lost $name after validation." ); }
	rcs_free_assert( 'api_key' === $xpath->evaluate( 'string(//select[@name="auth"]/option[@selected]/@value)' ) && 'POST' === $xpath->evaluate( 'string(//input[@name="methods[]"][@checked]/@value)' ), 'Connection lost its authentication or method selection.' );
	rcs_free_assert( ! str_contains( $html, $input['secret'] ) && '' === $xpath->evaluate( 'string(//input[@name="secret"]/@value)' ), 'Failed save echoed the connection secret.' );
};
$tests['failed connection edits retain only the submitted form'] = static function () use ( $page, $document, $fixture ) {
	$original = $fixture(); rcs_free_assert( 'free-test' === Remote_Content_Shortcode_Connections::save( $original ), 'Could not create edit fixture.' );
	$input = $original; $input['connection_action'] = 'save'; $input['origin'] = 'http://edited.example.com'; $input['path'] = '/edited'; unset( $input['methods'] );
	$xpath = $document( $page( 'connections', $input ) ); $form = $xpath->query( '//form[.//input[@name="alias"][@value="free-test"]]' )->item( 0 );
	rcs_free_assert( $form instanceof DOMElement && $input['origin'] === $xpath->evaluate( 'string(.//input[@name="origin"]/@value)', $form ) && '/edited' === $xpath->evaluate( 'string(.//input[@name="path"]/@value)', $form ), 'Failed edit did not retain the submitted scope.' );
	rcs_free_assert( 0 === $xpath->query( './/input[@name="methods[]"][@checked]', $form )->length, 'Failed edit restored a method the user unchecked.' );
	rcs_free_assert( 'https://example.com' === Remote_Content_Shortcode_Connections::all()['free-test']['origin'], 'Failed edit changed the saved connection.' );
	rcs_free_assert( '' === $xpath->evaluate( 'string(//form[.//input[@name="alias"][@value=""]]//input[@name="origin"]/@value)' ), 'Failed edit also populated the add form.' );
};
$tests['connection errors mark one field and say how to fix it'] = static function () use ( $page, $document, $fixture ) {
	$code_alias = static fn( $sources ) => $sources + array( 'from-code' => array( 'type' => 'constant', 'key' => 'PRIVATE_CONSTANT_NAME' ) );
	add_filter( 'remote_content_shortcode_credentials', $code_alias );
	try {
		rcs_free_assert( 'free-test' === Remote_Content_Shortcode_Connections::save( $fixture() ), 'Could not create the connection to protect.' );
		$before = Remote_Content_Shortcode_Connections::all()['free-test'];
		$cases = array(
			'invalid_alias'   => array( 'alias', array( 'alias' => 'two words' ), 'letters, numbers' ),
			'read_only_alias' => array( 'alias', array( 'alias' => 'from-code' ), 'Code or an add-on' ),
			'duplicate_alias' => array( 'alias', array( 'alias' => 'free-test', 'origin' => 'https://other.example.com' ), 'already uses this alias' ),
			'invalid_origin'  => array( 'origin', array( 'origin' => 'http://example.com' ), 'HTTPS origin' ),
			'invalid_path'    => array( 'path', array( 'path' => 'endpoint' ), 'starts with /' ),
			'invalid_header'  => array( 'header', array( 'auth' => 'api_key', 'header' => 'Authorization' ), 'X-API-Key' ),
			'missing_secret'  => array( 'secret', array( 'secret' => '' ), 'Enter the secret' ),
			'invalid_secret'  => array( 'secret', array( 'auth' => 'basic', 'secret' => 'without-a-separator' ), 'username:password' ),
			'invalid_methods' => array( 'methods', array( 'methods' => array() ), 'at least one' ),
		);
		foreach ( $cases as $code => list( $name, $changes, $hint ) ) {
			$input = array_merge( $fixture( 'added' ), array( 'connection_action' => 'save', 'new_connection' => '1' ), $changes );
			$html = $page( 'connections', $input ); $xpath = $document( $html );
			rcs_free_assert( 1 === $xpath->query( '//*[contains(@class,"notice-error")]' )->length && str_contains( $xpath->evaluate( 'string(//*[contains(@class,"notice-error")])' ), 'Correct the highlighted field.' ) && $code === $xpath->evaluate( 'string(//*[contains(@class,"notice-error")]//code)' ), "Unexpected notice for $code." );
			$error = $xpath->query( '//*[@class="rcs-field-error"]' );
			$field = 'methods' === $name ? '//form[input[@name="new_connection"]]//fieldset' : '//form[input[@name="new_connection"]]//*[@name="' . $name . '"]';
			rcs_free_assert( 1 === $error->length && str_contains( $error->item( 0 )->textContent, $hint ), "$code did not explain the correction once, in the form that was submitted." );
			rcs_free_assert( str_contains( $xpath->evaluate( 'string(' . $field . '/ancestor-or-self::*[self::td][1])' ), $hint ), "$code was not shown with its field." );
			if ( 'methods' !== $name ) {
				$marked = $xpath->query( '//*[@aria-invalid="true"]' );
				rcs_free_assert( 1 === $marked->length && $name === $marked->item( 0 )->getAttribute( 'name' ) && $marked->item( 0 )->hasAttribute( 'autofocus' ) && in_array( $error->item( 0 )->getAttribute( 'id' ), explode( ' ', $marked->item( 0 )->getAttribute( 'aria-describedby' ) ), true ), "$code did not mark, describe and focus its field." );
			}
			rcs_free_assert( ! str_contains( $html, 'PRIVATE_CONSTANT_NAME' ) && ( '' === $input['secret'] || ! str_contains( $html, $input['secret'] ) ), "$code disclosed a secret or a constant name." );
			rcs_free_assert( $before === Remote_Content_Shortcode_Connections::all()['free-test'] && ! isset( Remote_Content_Shortcode_Connections::all()['added'] ), "$code changed the saved connections." );
		}
		rcs_free_assert( 'test-secret-unique' === Remote_Content_Shortcode_Connections::secret( 'free-test' ), 'Adding a connection replaced another connection\'s secret.' );
		// Trusted callers that do not say the connection is new keep replacing it.
		$replacement = $fixture(); $replacement['path'] = '/replaced';
		rcs_free_assert( 'free-test' === Remote_Content_Shortcode_Connections::save( $replacement ) && '/replaced' === Remote_Content_Shortcode_Connections::all()['free-test']['path'], 'An existing connection could not be edited.' );
	} finally { remove_filter( 'remote_content_shortcode_credentials', $code_alias ); }
};
$tests['saved connections are summarized and only the active one is open'] = static function () use ( $page, $document, $fixture ) {
	foreach ( array( 'first', 'second' ) as $alias ) { rcs_free_assert( $alias === Remote_Content_Shortcode_Connections::save( $fixture( $alias ) ), 'Could not create connection fixtures.' ); }
	$closed = $document( $page( 'connections' ) );
	rcs_free_assert( 2 === $closed->query( '//details[@class="rcs-connection"]' )->length && 0 === $closed->query( '//details[@class="rcs-connection"][@open]' )->length, 'Saved connections were not listed as closed summaries.' );
	$summary = $closed->evaluate( 'string(//details[@class="rcs-connection"][1]/summary)' );
	foreach ( array( 'first', 'Bearer token', 'GET', 'https://example.com/endpoint' ) as $part ) { rcs_free_assert( str_contains( $summary, $part ), "Connection summary omits $part." ); }
	$delete = $closed->query( '//button[@value="delete"]' );
	rcs_free_assert( 2 === $delete->length && str_contains( $delete->item( 1 )->getAttribute( 'data-rcs-confirm' ), 'second' ), 'Deleting a connection does not ask which one.' );
	$input = $fixture( 'second' ) + array( 'connection_action' => 'save' );
	foreach ( array( 'https://example.com', 'http://example.com' ) as $origin ) {
		$input['origin'] = $origin;
		$open = $document( $page( 'connections', $input ) )->query( '//details[@class="rcs-connection"][@open]' );
		rcs_free_assert( 1 === $open->length && str_contains( $open->item( 0 )->textContent, 'second' ), 'The connection that was just edited is not the open one.' );
	}
};
$tests['connection storage problems explain the next step'] = static function () use ( $page, $document, $fixture ) {
	$notice = static fn( $action = 'save' ) => $document( $page( 'connections', $fixture( 'added' ) + array( 'connection_action' => $action, 'new_connection' => '1' ) ) )->evaluate( 'string(//*[contains(@class,"notice-error")])' );
	rcs_free_assert( add_option( Remote_Content_Shortcode_Connections::LOCK, ( time() + 60 ) . ':other', '', false ), 'Could not hold the connection lock.' );
	try { $busy = $notice(); } finally { delete_option( Remote_Content_Shortcode_Connections::LOCK ); }
	rcs_free_assert( str_contains( $busy, 'Another connection change is in progress.' ) && str_contains( $busy, 'connection_busy' ), 'A busy inventory did not say when to retry.' );
	$fail = static fn( $value, $old ) => $old;
	add_filter( 'pre_update_option_' . Remote_Content_Shortcode_Connections::OPTION, $fail, 10, 2 );
	try { $failed = $notice(); } finally { remove_filter( 'pre_update_option_' . Remote_Content_Shortcode_Connections::OPTION, $fail ); }
	rcs_free_assert( str_contains( $failed, 'could not save the connection' ) && ! str_contains( $failed, 'highlighted' ), 'A failed write looked like a mistake in the form.' );
	$unknown = $notice( 'unknown' );
	rcs_free_assert( str_contains( $unknown, 'could not be completed' ) && str_contains( $unknown, 'invalid_action' ), 'An unknown error had no general guidance.' );
};
$tests['Help lists every shortcode attribute and a support summary to copy'] = static function () use ( $page, $document ) {
	$xpath = $document( $page( 'help' ) );
	$names = array();
	foreach ( $xpath->query( '//dl[@class="rcs-attributes"]/dt/code' ) as $name ) { $names[] = $name->textContent; }
	$builder = array();
	foreach ( $document( $page( 'builder' ) )->query( '//form[contains(@class,"rcs-builder")]//*[@name][not(@type="hidden")][not(self::button)]' ) as $field ) { $builder[] = $field->getAttribute( 'name' ); }
	$builder = array_values( array_diff( array_unique( $builder ), array( 'body' ) ) ); $sorted = $names; sort( $sorted ); sort( $builder );
	rcs_free_assert( $builder === $sorted && 'url' === $names[0], 'Help and the Builder describe different attributes.' );
	foreach ( $xpath->query( '//dl[@class="rcs-attributes"]/dd' ) as $description ) { rcs_free_assert( '' !== trim( $description->textContent ), 'An attribute has no description.' ); }
	rcs_free_assert( str_contains( $xpath->evaluate( 'string(//dt[code="cache_ttl"]/following-sibling::dd[1])' ), 'Default: 3600.' ) && ! str_contains( $xpath->evaluate( 'string(//dt[code="selector"]/following-sibling::dd[1])' ), 'Default:' ), 'Help states a wrong default.' );
	$button = $xpath->query( '//button[@data-rcs-copy]' )->item( 0 );
	rcs_free_assert( $button && 'textarea' === $xpath->query( '//*[@id="' . $button->getAttribute( 'aria-controls' ) . '"]' )->item( 0 )->nodeName && 1 === $xpath->query( '//*[@id="' . $button->getAttribute( 'data-status' ) . '"][@role="status"]' )->length, 'The support summary cannot be copied or announced.' );
};
$tests['numeric connection edits retain public values in their own form'] = static function () use ( $page, $document, $fixture ) {
	$input = $fixture( '123' );
	rcs_free_assert( '123' === Remote_Content_Shortcode_Connections::save( $input ), 'Could not prepare numeric connection.' );
	$before = $document( $page( 'connections' ) );
	rcs_free_assert( 1 === $before->query( '//input[@name="alias"][@value="123"][@readonly]' )->length, 'Saved numeric alias was not rendered as an existing connection.' );
	$input['connection_action'] = 'save'; $input['origin'] = 'http://edited.example.com'; $input['secret'] = '';
	$xpath = $document( $page( 'connections', $input ) );
	$form = $xpath->query( '//form[.//input[@name="alias"][@value="123"]]' )->item( 0 );
	rcs_free_assert( $form instanceof DOMElement && 'http://edited.example.com' === $xpath->evaluate( 'string(.//input[@name="origin"]/@value)', $form ), 'Numeric alias edit lost the submitted origin.' );
	$add_form = $xpath->query( '//form[.//input[@name="alias"][@value=""]]' );
	rcs_free_assert( 1 === $add_form->length && '' === $xpath->evaluate( 'string(.//input[@name="origin"]/@value)', $add_form->item( 0 ) ), 'Numeric alias edit populated or removed the add form.' );
};
$tests['retained forms exclude inline credentials and malformed values'] = static function () use ( $page ) {
	$html = $page( 'builder', array( '_wpnonce' => wp_create_nonce( 'rcs_tools' ), 'rcs_action' => 'test', 'url' => 'https://user:inline-password@example.com/?token=private-query', 'userpwd' => 'raw:inline-password', 'body' => array( 'bad' ), 'selector' => array( 'bad' ) ) );
	rcs_free_assert( ! str_contains( $html, 'inline-password' ) && ! str_contains( $html, 'private-query' ), 'Builder retained inline credentials.' );
	$html = $page( 'connections', array( '_wpnonce' => wp_create_nonce( 'rcs_connections' ), 'connection_action' => 'save', 'alias' => 'raw:inline-password', 'origin' => 'https://user:inline-password@example.com/?token=private-query', 'path' => array(), 'secret' => 'private-secret' ) );
	rcs_free_assert( ! str_contains( $html, 'inline-password' ) && ! str_contains( $html, 'private-query' ) && ! str_contains( $html, 'private-secret' ), 'Connection form retained credentials or secrets.' );
};
$tests['retained form fields stay bounded and use supported choices'] = static function () use ( $page, $document ) {
	$input = array( '_wpnonce' => wp_create_nonce( 'rcs_tools' ), 'rcs_action' => 'generate', 'url' => 'https://example.com/', 'fallback' => str_repeat( 'f', 4096 ), 'body' => str_repeat( 'b', 65536 ) );
	$xpath = $document( $page( 'builder', $input ) );
	rcs_free_assert( $input['fallback'] === $xpath->evaluate( 'string(//input[@name="fallback"]/@value)' ) && $input['body'] === $xpath->evaluate( 'string(//textarea[@name="body"])' ), 'Bounded public fields were truncated.' );
	$input['fallback'] .= 'f'; $input['body'] .= 'b'; $input['cache'] = 'INVALID'; $input['method'] = 'DELETE'; $input['url'] = 'http://example.com:invalid';
	$xpath = $document( $page( 'builder', $input ) );
	foreach ( array( 'fallback', 'url' ) as $name ) { rcs_free_assert( '' === $xpath->evaluate( 'string(//input[@name="' . $name . '"]/@value)' ), 'Oversized or malformed field was retained.' ); }
	rcs_free_assert( '' === $xpath->evaluate( 'string(//textarea[@name="body"])' ) && 'true' === $xpath->evaluate( 'string(//select[@name="cache"]/option[@selected]/@value)' ) && 'GET' === $xpath->evaluate( 'string(//select[@name="method"]/option[@selected]/@value)' ), 'Oversized body or unsupported choice was retained.' );
	$html = $page( 'connections', array( '_wpnonce' => wp_create_nonce( 'rcs_connections' ), 'connection_action' => 'save', 'alias' => 'public-alias', 'origin' => 'https://example.com/?token=private-query', 'auth' => 'oauth', 'methods' => array( array( 'POST' ), 'DELETE' ) ) );
	rcs_free_assert( ! str_contains( $html, 'private-query' ), 'Invalid origin query was reflected.' );
	$xpath = $document( $html );
	rcs_free_assert( 'bearer' === $xpath->evaluate( 'string(//select[@name="auth"]/option[@selected]/@value)' ) && 0 === $xpath->query( '//input[@name="methods[]"][@checked]' )->length, 'Malformed authentication or methods reached the form.' );
};
$tests['builder allows full shortcode timeouts while diagnostics stay bounded'] = static function () use ( $page, $document ) {
	$xpath = $document( $page( 'builder' ) );
	rcs_free_assert( '30' === $xpath->evaluate( 'string(//input[@name="timeout"]/@max)' ), 'Builder still limits generated shortcodes to five seconds.' );
	$seen = array(); $observe = static function ( $preempt, $args ) use ( &$seen ) { $seen[] = $args['timeout']; return new WP_Error( 'timeout-probe' ); };
	add_filter( 'pre_http_request', $observe, PHP_INT_MAX, 2 );
	try { Remote_Content_Shortcode_Admin::process_action( array( '_wpnonce' => wp_create_nonce( 'rcs_tools' ), 'rcs_action' => 'test', 'url' => 'http://source.rcs.test/ok', 'timeout' => '30' ) ); }
	finally { remove_filter( 'pre_http_request', $observe, PHP_INT_MAX ); }
	rcs_free_assert( $seen && max( $seen ) <= 5, 'Diagnostic requests exceeded five seconds.' );
};
$tests['connection text fields use WordPress control styling'] = static function () use ( $page, $document ) {
	$xpath = $document( $page( 'connections' ) );
	$fields = $xpath->query( '//input[contains(@class,"regular-text")]' );
	rcs_free_assert( 4 === $fields->length, 'Connection form omitted its public text fields.' );
	foreach ( $fields as $field ) { rcs_free_assert( 'text' === $field->getAttribute( 'type' ), 'Connection field omits its text input type.' ); }
};
$tests['connection forms have unique labeled controls and reveal secret presence only'] = static function () use ( $page, $document, $fixture ) {
	$with_secret = $fixture( 'has-secret' );
	$without_secret = $fixture( 'no-secret' ); $without_secret['delete_secret'] = '1';
	foreach ( array( $with_secret, $without_secret ) as $input ) {
		rcs_free_assert( $input['alias'] === Remote_Content_Shortcode_Connections::save( $input ), 'Could not save connection fixture.' );
	}
	$html = $page( 'connections' ); $xpath = $document( $html );
	rcs_free_assert( 0 === $xpath->query( '//*[@id="_wpnonce"]' )->length && 4 === $xpath->query( '//form/input[@type="hidden"][@name="_wpnonce"]' )->length, 'Connection and origins forms must submit nonces without duplicate IDs.' );
	foreach ( array( 'alias' => 'Alias', 'origin' => 'HTTPS origin', 'path' => 'Exact endpoint path', 'header' => 'API key header', 'auth' => 'Authentication', 'secret' => 'Secret' ) as $name => $label ) {
		foreach ( $xpath->query( '//*[@name="' . $name . '"]' ) as $field ) {
			$id = $field->getAttribute( 'id' );
			rcs_free_assert( '' !== $id && 1 === $xpath->query( '//*[@id="' . $id . '"]' )->length && $label === $xpath->evaluate( 'string(//label[@for="' . $id . '"])' ), "Missing unique accessible label for $name." );
		}
	}
	foreach ( array( 'has-secret' => 'Saved secret present', 'no-secret' => 'No secret saved' ) as $alias => $status ) {
		$form = $xpath->query( '//form[.//input[@name="alias"][@value="' . $alias . '"]]' )->item( 0 );
		rcs_free_assert( $form && $status === $xpath->evaluate( 'string(.//*[@class="rcs-secret-status"])', $form ), 'Connection does not report its saved secret status.' );
		rcs_free_assert( (int) ( 'has-secret' === $alias ) === $xpath->query( './/input[@name="delete_secret"]', $form )->length, 'Secret removal was shown for a connection without a secret or missing for one with a secret.' );
	}
	$builder = $document( $page( 'builder' ) );
	$list = '//*[@id="rcs-connection-aliases"]';
	rcs_free_assert( 'rcs-connection-aliases' === $builder->evaluate( 'string(//input[@id="rcs-userpwd"]/@list)' ) && 2 === $builder->query( $list . '/option[@value="has-secret" or @value="no-secret"]' )->length && 2 === $builder->query( $list . '/option' )->length, 'Builder suggestions must contain only configured aliases.' );
	rcs_free_assert( ! str_contains( $html, $with_secret['secret'] ), 'Connection form leaked its saved secret.' );
};
$tests['trusted image origins save and retain invalid drafts safely'] = static function () use ( $page, $document ) {
	$option = Remote_Content_Shortcode_Output::ORIGINS_OPTION;
	$old = get_option( $option, null );
	$input = array( '_wpnonce' => wp_create_nonce( 'rcs_connections' ), 'connection_action' => 'save_origins', 'resource_origins' => "https://images.example.com/\nhttps://cdn.example.com" );
	try {
		$html = $page( 'connections', $input ); $xpath = $document( $html );
		$expected = array( 'https://images.example.com', 'https://cdn.example.com' );
		$field = '//textarea[@name="resource_origins"][@class="large-text code"]';
		rcs_free_assert( $expected === Remote_Content_Shortcode_Output::stored_origins() && implode( "\n", $expected ) === $xpath->evaluate( 'string(' . $field . ')' ) && str_contains( $html, 'Trusted image origins saved.' ), 'Origin save did not persist, normalize, and acknowledge the list.' );
		$input['resource_origins'] = "http://images.example.com\n</textarea><script>alert(1)</script>";
		$html = $page( 'connections', $input ); $xpath = $document( $html );
		rcs_free_assert( $expected === Remote_Content_Shortcode_Output::stored_origins() && $input['resource_origins'] === $xpath->evaluate( 'string(' . $field . ')' ) && 0 === $xpath->query( '//script' )->length && str_contains( $html, 'notice-error' ), 'Invalid origin draft was lost, persisted, or rendered as markup.' );
		$summary = $document( $page( 'help' ) )->evaluate( 'string(//textarea[@aria-label="Support summary"])' );
		$dns = Remote_Content_Shortcode_DNS::has_resolvers() ? 'detected' : 'unavailable';
		rcs_free_assert( str_contains( $summary, 'Plugin: 2.0.0' ) && str_contains( $summary, 'DNS resolvers: ' . $dns ) && str_contains( $summary, 'Trusted image origins: 2' ) && ! str_contains( $summary, 'example.com' ), 'Support summary omitted runtime configuration status or exposed an origin.' );
	} finally { null === $old ? delete_option( $option ) : update_option( $option, $old, false ); }
};
$tests['usage is paginated and support copy omits content and secrets'] = static function () use ( $page ) {
	$ids = array();
	try {
		for ( $i = 0; $i < 23; ++$i ) { $ids[] = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Usage <unsafe> ' . $i, 'post_content' => '[remote_content url="https://example.com/?private=unique-query-secret"]' ) ); }
		$html = $page( 'usage' ); rcs_free_assert( 20 === substr_count( $html, 'data-rcs-usage=' ) && str_contains( $html, 'usage_page=2' ) && ! str_contains( $html, 'unique-query-secret' ), 'Usage is unbounded or disclosed content.' );
		$html = $page( 'help' ); rcs_free_assert( str_contains( $html, 'Support summary' ) && ! str_contains( $html, 'unique-query-secret' ) && ! str_contains( $html, 'test-secret-unique' ), 'Support copy leaked secrets.' );
	} finally { foreach ( $ids as $id ) { wp_delete_post( $id, true ); } }
};
$tests['Pro overview is restrained, accurate and makes no background requests'] = static function () use ( $page ) {
	$requests = 0; $block = static function () use ( &$requests ) { ++$requests; return new WP_Error( 'unexpected_promotion_request' ); };
	add_filter( 'pre_http_request', $block );
	try {
		foreach ( array( 'builder', 'connections', 'cache', 'usage', 'help' ) as $tab ) {
			$html = $page( $tab );
			rcs_free_assert( 1 === substr_count( $html, 'id="rcs-pro-overview"' ) && str_contains( $html, 'aria-labelledby="rcs-pro-heading"' ), 'Expected one accessible Pro overview on the plugin page.' );
			rcs_free_assert( str_contains( $html, 'OAuth' ) && str_contains( $html, 'Scheduled refreshes' ) && str_contains( $html, 'JSON templates' ) && str_contains( $html, 'remain included in Free' ), 'Pro overview obscures the Free/Pro feature boundary.' );
			rcs_free_assert( str_contains( $html, 'No telemetry' ) && str_contains( $html, 'keep working without renewal' ), 'Pro overview omitted its telemetry and renewal behavior.' );
			rcs_free_assert( str_contains( $html, 'https://www.doublesharp.com/remote-content-shortcode-pro/' ) && str_contains( $html, 'button button-secondary' ), 'Pro details do not have a quiet, working destination.' );
			if ( in_array( $tab, array( 'builder', 'connections', 'cache' ), true ) ) { rcs_free_assert( strpos( $html, 'id="rcs-pro-overview"' ) > strrpos( $html, '</form>' ), 'Promotion interrupted the Free controls.' ); }
		}
		rcs_free_assert( 0 === $requests, 'Pro overview phoned home while rendering.' );
	} finally { remove_filter( 'pre_http_request', $block ); }
};
$tests['usage includes public custom content and synced patterns'] = static function () use ( $page, $document ) {
	global $wpdb;
	register_post_type( 'rcs_test_public', array( 'public' => true ) );
	$ids = array();
	try {
		foreach ( array( 'rcs_test_public', 'wp_block', 'wp_template', 'wp_template_part', 'attachment' ) as $type ) {
			$id = wp_insert_post( array( 'post_type' => $type, 'post_status' => 'publish', 'post_title' => 'Remote import in ' . $type, 'post_content' => '[remote_content url="https://example.com/"]' ), true );
			rcs_free_assert( ! is_wp_error( $id ), 'Could not save Usage fixture.' );
			$ids[ $type ] = $id;
		}
		$xpath = $document( $page( 'usage' ) );
		foreach ( $ids as $type => $id ) {
			rcs_free_assert( (int) ( 'attachment' !== $type ) === $xpath->query( '//tr[@data-rcs-usage="' . $id . '"]' )->length, "Unexpected Usage visibility for $type." );
		}
		rcs_free_assert( 0 === $xpath->query( '//tr[@data-rcs-usage]//a[@href=""]' )->length && 1 === $xpath->query( '//p[@class="rcs-pro-tip"]' )->length, 'Usage displayed an empty action link or omitted its contextual Pro tip.' );
		// Pro's saved source block, and text that only looks similar.
		foreach ( array( 'saved source' => '<!-- wp:remote-content/source {"id":"news"} /-->', 'capital letters' => '[REMOTE_CONTENT url="https://example.com/"]' ) as $title => $content ) { $ids[ $title ] = wp_insert_post( array( 'post_status' => 'publish', 'post_title' => $title, 'post_content' => $content ) ); }
		wp_cache_flush();
		$reads = array();
		$observe = static function ( $sql ) use ( &$reads, $wpdb ) { if ( str_contains( $sql, "FROM {$wpdb->posts}" ) && ! str_contains( $sql, 'CAST(' ) ) { $reads[] = $sql; } return $sql; };
		add_filter( 'query', $observe );
		try { $xpath = $document( $page( 'usage' ) ); } finally { remove_filter( 'query', $observe ); }
		rcs_free_assert( 1 === $xpath->query( '//tr[@data-rcs-usage="' . $ids['saved source'] . '"]' )->length && 0 === $xpath->query( '//tr[@data-rcs-usage="' . $ids['capital letters'] . '"]' )->length, 'Usage missed a saved source block or listed text WordPress does not run.' );
		rcs_free_assert( 1 === count( $reads ), 'Usage loaded its rows one by one: ' . count( $reads ) . ' queries.' );
	} finally {
		foreach ( $ids as $id ) { wp_delete_post( $id, true ); }
		unregister_post_type( 'rcs_test_public' );
	}
};
$tests['legacy shortcode usage triggers a protected administrator notice'] = static function () use ( $page ) {
	global $wpdb;
	$dismissed = 'rcs_v2_upgrade_notice_dismissed'; $checked = 'rcs_v2_upgrade_notice_checked';
	$old = array( $dismissed => get_option( $dismissed, null ), $checked => get_option( $checked, null ) );
	$notice = static function () {
		ob_start();
		Remote_Content_Shortcode_Admin::upgrade_notice();
		return ob_get_clean();
	};
	$id = wp_insert_post( array( 'post_title' => 'Legacy import', 'post_status' => 'publish', 'post_content' => '[remote_content url="https://example.com/"]' ), true );
	rcs_free_assert( ! is_wp_error( $id ), 'Could not save a legacy Usage fixture.' );
	try {
		delete_option( $dismissed ); delete_option( $checked );
		wp_set_current_user( 0 );
		rcs_free_assert( '' === $notice() && false === get_option( $checked ), 'Upgrade notice detected content without administrator access.' );
		wp_set_current_user( 1 );
		$html = $notice();
		rcs_free_assert( str_contains( $html, 'tab=usage' ) && str_contains( $html, 'tab=help' ) && str_contains( $html, 'rcs_upgrade_nonce' ) && has_action( 'admin_post_rcs_dismiss_upgrade_notice' ), 'Upgrade notice omitted its review links or protected dismissal.' );
		rcs_free_assert( str_contains( $notice(), 'tab=usage' ), 'Second render of found upgrade notice disappeared before dismissal.' );
		$previous_request = $_REQUEST;
		$_REQUEST = array( 'rcs_upgrade_nonce' => wp_create_nonce( 'rcs_dismiss_upgrade_notice' ), '_wp_http_referer' => admin_url( 'tools.php?page=remote-content-shortcode&tab=usage' ) );
		$redirect = static function ( $location ) { throw new RuntimeException( $location ); };
		// Capture the original target before WP-CLI's own redirect handler runs.
		add_filter( 'wp_redirect', $redirect, 1 );
		$location = '';
		try { Remote_Content_Shortcode_Admin::dismiss_upgrade_notice(); }
		catch ( RuntimeException $error ) { $location = $error->getMessage(); }
		finally { remove_filter( 'wp_redirect', $redirect, 1 ); $_REQUEST = $previous_request; }
		rcs_free_assert( str_contains( $location, 'tab=usage' ) && '1' === get_option( $dismissed ) && '' === $notice(), 'Protected dismissal did not hide the notice.' );
		// The check covers every content type that Usage lists, and costs no query once it is finished.
		register_post_type( 'rcs_test_public', array( 'public' => true ) );
		foreach ( array( 'found' => 'rcs_test_public', 'none' => 'attachment' ) as $expected => $type ) {
			wp_update_post( array( 'ID' => $id, 'post_type' => $type ) );
			delete_option( $dismissed ); delete_option( $checked );
			rcs_free_assert( ( 'found' === $expected ) === ( '' !== $notice() ) && $expected === get_option( $checked ), "Upgrade check was wrong for $type." );
		}
		rcs_free_assert( '' === Remote_Content_Shortcode_Admin::field_help( 'unknown_key' ), 'Unknown field_help key did not return empty string.' );
		// Non-admin dismissal is blocked by wp_die.
		wp_set_current_user( 0 );
		$die_handler = static fn() => static function ( $msg ) { throw new RuntimeException( (string) $msg ); };
		add_filter( 'wp_die_handler', $die_handler );
		$denied = false;
		try { Remote_Content_Shortcode_Admin::dismiss_upgrade_notice(); }
		catch ( RuntimeException $e ) { $denied = str_contains( $e->getMessage(), 'Administrator access required' ); }
		finally { remove_filter( 'wp_die_handler', $die_handler ); wp_set_current_user( 1 ); }
		rcs_free_assert( $denied, 'Non-admin upgrade notice dismissal was not blocked.' );
		// Non-string resource_origins POST, POST to Help tab, and corrupt cache index degrade safely.
		$bad_origins = $page( 'connections', array( '_wpnonce' => wp_create_nonce( 'rcs_connections' ), 'connection_action' => 'save_origins', 'resource_origins' => array( 'bad' ) ) );
		rcs_free_assert( str_contains( $bad_origins, 'invalid_resource_origin' ), 'Non-string resource_origins was not rejected.' );
		rcs_free_assert( str_contains( $page( 'help', array( 'ignored' => '1' ) ), 'Support summary' ), 'POST to Help tab broke rendering.' );
		$saved_idx = get_option( Remote_Content_Shortcode_Cache::INDEX, null );
		update_option( Remote_Content_Shortcode_Cache::INDEX, 'corrupt', false );
		try { rcs_free_assert( str_contains( $page( 'cache' ), 'Cache' ), 'Corrupt cache index broke Cache tab.' ); }
		finally { null === $saved_idx ? delete_option( Remote_Content_Shortcode_Cache::INDEX ) : update_option( Remote_Content_Shortcode_Cache::INDEX, $saved_idx, false ); }
		// Usage handles draft posts and posts the user cannot edit without broken links.
		$draft_id = wp_insert_post( array( 'post_title' => 'Uneditable draft import', 'post_status' => 'draft', 'post_content' => '[remote_content url="https://example.com/"]' ), true );
		$deny_edit = static function ( $caps, $cap, $args ) use ( $draft_id ) {
			if ( isset( $args[0], $args[2] ) && 'edit_post' === $args[0] && (int) $args[2] === $draft_id ) { return array(); }
			return $caps;
		};
		add_filter( 'user_has_cap', $deny_edit, 10, 3 );
		try {
			$usage_html = $page( 'usage' );
			rcs_free_assert( str_contains( $usage_html, 'Uneditable draft import' ), 'Draft usage row was omitted.' );
		} finally { remove_filter( 'user_has_cap', $deny_edit, 10 ); wp_delete_post( $draft_id, true ); }
		wp_cache_flush(); wp_load_alloptions(); get_userdata( 1 );
		$queries = $wpdb->num_queries;
		rcs_free_assert( '' === $notice() && $queries === $wpdb->num_queries, 'A finished upgrade check still reads the database on every page.' );
	} finally {
		wp_set_current_user( 1 ); wp_delete_post( $id, true );
		if ( post_type_exists( 'rcs_test_public' ) ) { unregister_post_type( 'rcs_test_public' ); }
		foreach ( $old as $option => $value ) { null === $value ? delete_option( $option ) : update_option( $option, $value, false ); }
	}
};
$tests['Pro overview respects suppression and extension pages'] = static function () use ( $page ) {
	$hide = '__return_false'; add_filter( 'remote_content_shortcode_show_pro_overview', $hide );
	try { rcs_free_assert( ! str_contains( $page( 'builder' ), 'id="rcs-pro-overview"' ), 'Site owner could not suppress the Pro overview.' ); }
	finally { remove_filter( 'remote_content_shortcode_show_pro_overview', $hide ); }
	$tab = static function ( $tabs ) { $tabs['extension'] = 'Extension'; return $tabs; }; add_filter( 'remote_content_shortcode_admin_tabs', $tab );
	try { rcs_free_assert( ! str_contains( $page( 'extension' ), 'id="rcs-pro-overview"' ), 'Pro overview appeared on an extension page.' ); }
	finally { remove_filter( 'remote_content_shortcode_admin_tabs', $tab ); }
};
$tests['active Pro customers do not see an upgrade pitch'] = static function () use ( $page ) {
	define( 'RCS_PRO_VERSION', '2.0' );
	foreach ( array( 'builder', 'connections', 'help' ) as $tab ) {
		$html = $page( $tab );
		rcs_free_assert( ! str_contains( $html, 'id="rcs-pro-overview"' ) && ! str_contains( $html, 'class="rcs-pro-tip"' ), 'Active Pro customer received an upgrade pitch.' );
	}
};
$old = get_option( 'rcs_connections_v1', null ); $old_user = get_current_user_id(); $request = $_REQUEST; $failures = 0;
try { foreach ( $tests as $name => $test ) { Remote_Content_Shortcode_Budget::reset(); wp_set_current_user( 1 ); delete_option( 'rcs_connections_v1' ); try { $test(); echo "PASS $name\n"; } catch ( Throwable $error ) { ++$failures; echo "FAIL $name: " . $error->getMessage() . "\n"; } } }
finally { null === $old ? delete_option( 'rcs_connections_v1' ) : update_option( 'rcs_connections_v1', $old, false ); wp_set_current_user( $old_user ); $_REQUEST = $request; }
if ( $failures ) { WP_CLI::error( "$failures Free admin failures" ); }
echo count( $tests ) . " Free admin cases passed\n";
