<?php
/** Crypto, storage and admin dependency faults. Run with wp eval-file and uopz enabled. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
if ( ! extension_loaded( 'uopz' ) ) { WP_CLI::error( 'Free platform fault tests require uopz.' ); }
function rcs_ff_assert( $condition, $message ) { if ( ! $condition ) { throw new RuntimeException( $message ); } }
function rcs_ff_error( $value, $code ) {
	rcs_ff_assert( is_wp_error( $value ) && $code === $value->get_error_code(), 'Expected contained error ' . $code . '.' );
	rcs_ff_assert( '' === $value->get_error_message(), 'Dependency exception details escaped the vault.' );
}
function rcs_ff_override( $function, $replacement, $execute, $case ) {
	rcs_ff_assert( uopz_set_return( $function, $replacement, $execute ), 'Could not install fault for ' . $function . '.' );
	try { $case(); } finally { uopz_unset_return( $function ); }
}
function rcs_ff_missing( $names, $case ) {
	$defined = get_defined_functions(); $functions = array_fill_keys( array_map( 'strtolower', array_merge( $defined['internal'], $defined['user'] ) ), true );
	$missing = array_fill_keys( $names, true );
	rcs_ff_override( 'function_exists', static function ( $name ) use ( $functions, $missing ) { $key = strtolower( $name ); return ! isset( $missing[ $key ] ) && isset( $functions[ $key ] ); }, true, $case );
}
function rcs_ff_page( $tab ) {
	$saved = array( $_GET, $_POST, $_REQUEST, $_SERVER['REQUEST_METHOD'] ?? null ); $level = ob_get_level();
	try { $_GET = array( 'tab' => $tab ); $_POST = array(); $_REQUEST = $_GET; $_SERVER['REQUEST_METHOD'] = 'GET'; ob_start(); Remote_Content_Shortcode_Admin::page(); return ob_get_clean(); }
	finally { while ( ob_get_level() > $level ) { ob_end_clean(); } list( $_GET, $_POST, $_REQUEST, $method ) = $saved; if ( null === $method ) { unset( $_SERVER['REQUEST_METHOD'] ); } else { $_SERVER['REQUEST_METHOD'] = $method; } }
}
function rcs_ff_fixture() { return array( '_wpnonce' => wp_create_nonce( 'rcs_connections' ), 'alias' => 'failure-fixture', 'auth' => 'bearer', 'origin' => 'https://example.com', 'path' => '/endpoint', 'methods' => array( 'GET' ), 'secret' => 'fault-fixture-value' ); }
$tests = array();
$tests['vault rejects malformed envelopes before cryptographic operations'] = static function () {
	foreach ( array( null, array(), str_repeat( 'a', 1400001 ), 'v1:sodium:Zh==', 'v1:sodium:@@@', 'v1:unknown:Zg==', 'v1:sodium:' . base64_encode( str_repeat( 'a', 40 ) ), 'v1:gcm:' . base64_encode( str_repeat( 'a', 28 ) ) ) as $bad ) { rcs_ff_error( Remote_Content_Shortcode_Secrets::open( $bad ), 'secret_unavailable' ); }
	foreach ( array( null, array(), '', str_repeat( 'a', 1048577 ) ) as $bad ) { rcs_ff_error( Remote_Content_Shortcode_Secrets::seal( $bad ), 'invalid_secret' ); }
};
$tests['randomness and sodium encryption exceptions fail closed'] = static function () {
	foreach ( array( 'random_bytes', 'sodium_crypto_secretbox', 'wp_salt' ) as $function ) {
		rcs_ff_override( $function, static function () { throw new RuntimeException( 'private-provider-secret' ); }, true, static function () { rcs_ff_error( Remote_Content_Shortcode_Secrets::seal( 'private-value' ), 'secret_storage_unavailable' ); } );
	}
};
$tests['OpenSSL fallback uses authenticated encryption when sodium is unavailable'] = static function () {
	rcs_ff_missing( array( 'sodium_crypto_secretbox' ), static function () {
		$sealed = Remote_Content_Shortcode_Secrets::seal( 'openssl-fallback-fixture' );
		rcs_ff_assert( is_string( $sealed ) && str_starts_with( $sealed, 'v1:gcm:' ) && 'openssl-fallback-fixture' === Remote_Content_Shortcode_Secrets::open( $sealed ), 'Real AES-GCM fallback failed.' );
		$bytes = base64_decode( explode( ':', $sealed )[2], true ); $bytes[12] = chr( ord( $bytes[12] ) ^ 1 );
		rcs_ff_error( Remote_Content_Shortcode_Secrets::open( 'v1:gcm:' . base64_encode( $bytes ) ), 'secret_unavailable' );
	} );
};
$tests['no crypto and unsupported ciphers cannot store plaintext'] = static function () {
	rcs_ff_missing( array( 'sodium_crypto_secretbox', 'openssl_encrypt' ), static function () { rcs_ff_error( Remote_Content_Shortcode_Secrets::seal( 'private-value' ), 'secret_storage_unavailable' ); } );
	rcs_ff_missing( array( 'sodium_crypto_secretbox' ), static function () {
		rcs_ff_override( 'openssl_get_cipher_methods', array(), false, static function () { rcs_ff_error( Remote_Content_Shortcode_Secrets::seal( 'private-value' ), 'secret_storage_unavailable' ); } );
		foreach ( array( false, 'ciphertext-without-a-tag' ) as $result ) { rcs_ff_override( 'openssl_encrypt', $result, false, static function () { rcs_ff_error( Remote_Content_Shortcode_Secrets::seal( 'private-value' ), 'secret_storage_unavailable' ); } ); }
		rcs_ff_override( 'openssl_encrypt', static function () { throw new RuntimeException( 'private-provider-secret' ); }, true, static function () { rcs_ff_error( Remote_Content_Shortcode_Secrets::seal( 'private-value' ), 'secret_storage_unavailable' ); } );
	} );
};
$tests['missing decryptors corrupted ciphertext and decryptor exceptions stay private'] = static function () {
	$sodium = Remote_Content_Shortcode_Secrets::seal( 'decrypt-fixture' );
	rcs_ff_assert( is_string( $sodium ) && str_starts_with( $sodium, 'v1:sodium:' ), 'Baseline sodium fixture unavailable.' );
	rcs_ff_missing( array( 'sodium_crypto_secretbox_open' ), static function () use ( $sodium ) { rcs_ff_error( Remote_Content_Shortcode_Secrets::open( $sodium ), 'secret_unavailable' ); } );
	foreach ( array( false, '', str_repeat( 'a', 1048577 ) ) as $result ) { rcs_ff_override( 'sodium_crypto_secretbox_open', $result, false, static function () use ( $sodium ) { rcs_ff_error( Remote_Content_Shortcode_Secrets::open( $sodium ), 'secret_unavailable' ); } ); }
	rcs_ff_override( 'sodium_crypto_secretbox_open', static function () { throw new RuntimeException( 'private-provider-secret' ); }, true, static function () use ( $sodium ) { rcs_ff_error( Remote_Content_Shortcode_Secrets::open( $sodium ), 'secret_unavailable' ); } );
	rcs_ff_missing( array( 'sodium_crypto_secretbox' ), static function () {
		$gcm = Remote_Content_Shortcode_Secrets::seal( 'decrypt-fixture' );
		rcs_ff_missing( array( 'sodium_crypto_secretbox', 'openssl_decrypt' ), static function () use ( $gcm ) { rcs_ff_error( Remote_Content_Shortcode_Secrets::open( $gcm ), 'secret_unavailable' ); } );
		rcs_ff_override( 'openssl_decrypt', static function () { throw new RuntimeException( 'private-provider-secret' ); }, true, static function () use ( $gcm ) { rcs_ff_error( Remote_Content_Shortcode_Secrets::open( $gcm ), 'secret_unavailable' ); } );
	} );
};
$tests['connection encryption and durable write failures preserve existing state'] = static function () {
	$input = rcs_ff_fixture();
	rcs_ff_assert( 'failure-fixture' === Remote_Content_Shortcode_Connections::save( $input ), 'Could not seed durable state.' );
	$old = get_option( Remote_Content_Shortcode_Connections::OPTION ); $input['secret'] = 'replacement-value';
	rcs_ff_override( 'random_bytes', static function () { throw new RuntimeException( 'private-randomness-error' ); }, true, static function () use ( $input ) { rcs_ff_error( Remote_Content_Shortcode_Connections::save( $input ), 'secret_storage_unavailable' ); } );
	rcs_ff_assert( $old === get_option( Remote_Content_Shortcode_Connections::OPTION ), 'Encryption failure changed durable state.' );
	$prevent = static fn( $value, $old ) => $old;
	add_filter( 'pre_update_option_' . Remote_Content_Shortcode_Connections::OPTION, $prevent, 10, 2 );
	try {
		rcs_ff_error( Remote_Content_Shortcode_Connections::save( $input ), 'connection_storage_failed' );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'rcs_connections' ); rcs_ff_error( Remote_Content_Shortcode_Connections::delete( 'failure-fixture' ), 'connection_storage_failed' );
		rcs_ff_assert( $old === get_option( Remote_Content_Shortcode_Connections::OPTION ), 'Failed storage lost an existing secret.' );
	} finally { remove_filter( 'pre_update_option_' . Remote_Content_Shortcode_Connections::OPTION, $prevent, 10 ); }
};
$tests['lost database writes never report a connection as saved'] = static function () {
	global $wpdb;
	$input = rcs_ff_fixture(); $previous = $wpdb->suppress_errors();
	$break = static function ( $statement, $nth, $expected ) use ( $input ) {
		$seen = 0;
		$filter = static function ( $sql ) use ( $statement, $nth, &$seen ) { return str_contains( $sql, $statement ) && ++$seen === $nth ? 'SELECT missing_column_for_test' : $sql; };
		add_filter( 'query', $filter );
		try { rcs_ff_error( Remote_Content_Shortcode_Connections::save( $input ), $expected ); }
		finally { remove_filter( 'query', $filter ); }
		rcs_ff_assert( $seen >= $nth, 'The write fault was not reached.' );
	};
	try {
		$break( 'INSERT IGNORE INTO', 1, 'connection_busy' );
		add_option( Remote_Content_Shortcode_Connections::LOCK, ( time() - 1 ) . ':abandoned', '', false );
		$break( 'INSERT IGNORE INTO', 2, 'connection_busy' );
		$break( 'AS inventory INNER JOIN', 1, 'connection_storage_failed' );
		rcs_ff_assert( array() === Remote_Content_Shortcode_Connections::all(), 'A failed write published a connection.' );
		rcs_ff_assert( 'failure-fixture' === Remote_Content_Shortcode_Connections::save( $input ), 'A failed write left the connection list locked.' );
	} finally { $wpdb->suppress_errors( $previous ); delete_option( Remote_Content_Shortcode_Connections::LOCK ); }
};
$tests['malformed scopes and replaced credential sources stay private'] = static function () {
	foreach ( array( 'invalid_scope' => array( 'auth' => array() ), 'invalid_origin' => array( 'origin' => 'https://' . str_repeat( 'é', 64 ) . '.example.com' ) ) as $code => $change ) { rcs_ff_error( Remote_Content_Shortcode_Connections::save( $change + rcs_ff_fixture() ), $code ); }
	rcs_ff_assert( 'failure-fixture' === Remote_Content_Shortcode_Connections::save( rcs_ff_fixture() ), 'Could not seed connection.' );
	rcs_ff_error( Remote_Content_Shortcode_Connections::secret( 'failure-fixture', 'malformed' ), 'secret_unavailable' );
	$code = static fn( $sources ) => array( 'failure-fixture' => array( 'type' => 'constant', 'key' => 'RCS_FAULT_FIXTURE' ) ) + $sources;
	$broken = static fn() => null;
	add_filter( 'remote_content_shortcode_credentials', $code, 1 );
	try {
		rcs_ff_assert( array( 'failure-fixture' => array( 'read_only' => true ) ) === Remote_Content_Shortcode_Connections::all(), 'A saved connection replaced the one configured in code.' );
		rcs_ff_error( Remote_Content_Shortcode_Connections::secret( 'failure-fixture' ), 'secret_unavailable' );
	} finally { remove_filter( 'remote_content_shortcode_credentials', $code, 1 ); }
	add_filter( 'remote_content_shortcode_credentials', $broken, 99 );
	try { rcs_ff_assert( array() === Remote_Content_Shortcode_Connections::all() && 'failure-fixture' === Remote_Content_Shortcode_Connections::save( rcs_ff_fixture() ), 'A malformed credential filter broke connection storage.' ); }
	finally { remove_filter( 'remote_content_shortcode_credentials', $broken, 99 ); }
};
$tests['broken scope parsing cannot publish or resolve saved connections'] = static function () {
	rcs_ff_assert( 'failure-fixture' === Remote_Content_Shortcode_Connections::save( rcs_ff_fixture() ), 'Could not seed connection.' );
	rcs_ff_override( 'wp_parse_url', false, false, static function () {
		rcs_ff_assert( array() === Remote_Content_Shortcode_Connections::definitions( array() ) && array() === Remote_Content_Shortcode_Connections::all(), 'Invalid parsed scope reached metadata.' );
		rcs_ff_error( Remote_Content_Shortcode_Connections::secret( 'failure-fixture' ), 'secret_unavailable' );
	} );
};
$tests['support copy remains available without crypto DOM curl or an internal object cache'] = static function () {
	$extensions = array_fill_keys( array_map( 'strtolower', get_loaded_extensions() ), true );
	rcs_ff_missing( array( 'sodium_crypto_secretbox', 'openssl_encrypt' ), static function () use ( $extensions ) {
		rcs_ff_override( 'extension_loaded', static function ( $name ) use ( $extensions ) { return ! in_array( strtolower( $name ), array( 'dom', 'curl' ), true ) && isset( $extensions[ strtolower( $name ) ] ); }, true, static function () {
			rcs_ff_override( 'wp_using_ext_object_cache', true, false, static function () {
				$html = rcs_ff_page( 'help' );
				rcs_ff_assert( str_contains( $html, 'Authenticated encryption: unavailable' ) && str_contains( $html, 'DOM: no' ) && str_contains( $html, 'cURL: no' ) && str_contains( $html, 'External object cache: yes' ), 'Support copy broke under unavailable dependencies.' );
			} );
		} );
	} );
	rcs_ff_missing( array( 'sodium_crypto_secretbox' ), static function () { rcs_ff_assert( str_contains( rcs_ff_page( 'help' ), 'Authenticated encryption: available' ), 'OpenSSL-only support capability was missed.' ); } );
	rcs_ff_override( 'file_get_contents', '', false, static function () {
		rcs_ff_assert( str_contains( rcs_ff_page( 'help' ), 'DNS resolvers: unavailable' ), 'Missing DNS resolvers were not reported in support copy.' );
	} );
};
$tests['usage database failure renders an empty bounded scan'] = static function () {
	rcs_ff_assert( uopz_set_return( wpdb::class, 'get_results', null ), 'Could not inject usage query failure.' );
	try { $html = rcs_ff_page( 'usage' ); rcs_ff_assert( str_contains( $html, 'Usage pagination' ) && ! str_contains( $html, 'data-rcs-usage=' ), 'Database failure did not produce an empty safe usage list.' ); }
	finally { uopz_unset_return( wpdb::class, 'get_results' ); }
};
$tests['dismissing the upgrade notice saves the choice, then returns to the page it came from'] = static function () {
	$option = 'rcs_v2_upgrade_notice_dismissed'; $dismissed = get_option( $option, null ); $exit = ini_get( 'uopz.exit' );
	$page = admin_url( 'tools.php?page=remote-content-shortcode&tab=builder' ); $sent = array();
	delete_option( $option );
	uopz_allow_exit( false );
	rcs_ff_assert( uopz_set_return( 'wp_safe_redirect', static function ( $location ) use ( &$sent ) { $sent[] = $location; return true; }, true ), 'Could not observe the redirect.' );
	try {
		foreach ( array( $page, '' ) as $referer ) {
			$_REQUEST = array( 'rcs_upgrade_nonce' => wp_create_nonce( 'rcs_dismiss_upgrade_notice' ), '_wp_http_referer' => $referer );
			Remote_Content_Shortcode_Admin::dismiss_upgrade_notice();
		}
		rcs_ff_assert( '1' === get_option( $option ) && array( $page, admin_url( 'tools.php?page=remote-content-shortcode&tab=usage' ) ) === $sent, 'Dismissal was not saved or did not return to the previous page.' );
	} finally {
		uopz_unset_return( 'wp_safe_redirect' );
		uopz_allow_exit( (bool) $exit );
		null === $dismissed ? delete_option( $option ) : update_option( $option, $dismissed, false );
	}
};
$tests['charset conversion degrades cleanly when iconv or mbstring is unavailable'] = static function () {
	require_once dirname( getenv( 'RCS_PLUGIN_FILE' ) ?: dirname( __DIR__ ) . '/remote-content-shortcode.php' ) . '/inc/class-remote-content-charset.php';
	$sjis = iconv( 'UTF-8', 'CP932', '日本語' );
	$cp1250 = iconv( 'UTF-8', 'CP1250', 'Łódź' );
	rcs_ff_missing( array( 'iconv' ), static function () use ( $sjis, $cp1250 ) {
		rcs_ff_assert( '日本語' === Remote_Content_Shortcode_Charset::to_utf8( $sjis, 'text/html; charset=Shift_JIS' ), 'mbstring fallback failed for Shift_JIS.' );
		$scrubbed = Remote_Content_Shortcode_Charset::to_utf8( $cp1250, 'text/html; charset=windows-1250' );
		rcs_ff_assert( preg_match( '//u', $scrubbed ) && str_contains( $scrubbed, "\u{FFFD}" ), 'Unsupported mbstring encoding did not fall back to UTF-8 scrubbing.' );
	} );
	rcs_ff_missing( array( 'iconv', 'mb_convert_encoding' ), static function () use ( $sjis ) {
		$scrubbed = Remote_Content_Shortcode_Charset::to_utf8( $sjis, 'text/html; charset=Shift_JIS' );
		rcs_ff_assert( preg_match( '//u', $scrubbed ) && str_contains( $scrubbed, "\u{FFFD}" ), 'No-extension fallback did not scrub invalid bytes.' );
	} );
};
$tests['upgrade notice skips saving state when the post scan fails'] = static function () {
	global $wpdb;
	$dismissed = 'rcs_v2_upgrade_notice_dismissed'; $checked = 'rcs_v2_upgrade_notice_checked';
	$old = array( $dismissed => get_option( $dismissed, null ), $checked => get_option( $checked, null ) );
	$previous = $wpdb->suppress_errors();
	$break = static fn( $sql ) => str_contains( $sql, "FROM {$wpdb->posts}" ) ? 'SELECT missing_column_for_upgrade_test' : $sql;
	delete_option( $dismissed ); delete_option( $checked );
	add_filter( 'query', $break );
	try {
		ob_start();
		Remote_Content_Shortcode_Admin::upgrade_notice();
		$out = ob_get_clean();
		rcs_ff_assert( '' === $out && false === get_option( $checked ), 'Database error during upgrade check persisted a false result.' );
	} finally {
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $previous );
		foreach ( $old as $option => $value ) { null === $value ? delete_option( $option ) : update_option( $option, $value, false ); }
	}
};
$old = get_option( Remote_Content_Shortcode_Connections::OPTION, null ); $old_user = get_current_user_id(); $request = $_REQUEST; $failures = 0;
$admin = get_user_by( 'login', 'rcs_admin' ); $admin_id = $admin ? $admin->ID : 1;
try {
	foreach ( $tests as $name => $test ) {
		wp_set_current_user( $admin_id ); delete_option( Remote_Content_Shortcode_Connections::OPTION );
		try { $test(); echo "PASS $name\n"; } catch ( Throwable $error ) { ++$failures; echo "FAIL $name: " . $error->getMessage() . "\n"; }
	}
} finally { null === $old ? delete_option( Remote_Content_Shortcode_Connections::OPTION ) : update_option( Remote_Content_Shortcode_Connections::OPTION, $old, false ); wp_set_current_user( $old_user ); $_REQUEST = $request; }
if ( $failures ) { WP_CLI::error( "$failures Free platform dependency failures" ); }
echo count( $tests ) . " Free platform dependency groups passed\n";
