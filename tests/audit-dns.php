<?php
/** Real UDP DNS and end-to-end deadline regressions in the isolated local fixture. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
if ( ! defined( 'REMOTE_CONTENT_DNS_SERVERS' ) ) { define( 'REMOTE_CONTENT_DNS_SERVERS', array( '::1', '127.0.0.1' ) ); }
require_once getenv( 'RCS_PLUGIN_FILE' ) ?: dirname( __DIR__ ) . '/remote-content-shortcode.php';
$process = proc_open( array( PHP_BINARY, __DIR__ . '/fixtures/audit-dns-server.php' ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => STDERR ), $pipes );
if ( ! is_resource( $process ) ) { throw new RuntimeException( 'DNS fixture failed to start.' ); }
try {
	stream_set_timeout( $pipes[1], 3 );
	if ( "READY\n" !== fgets( $pipes[1] ) ) { throw new RuntimeException( 'DNS fixture was not ready.' ); }
	$parse = new ReflectionMethod( Remote_Content_Shortcode_DNS::class, 'parse_resolv_conf' );
	$config = "nameserver fe80::1%eth0\nnameserver 1.1.1.1junk\nnameserver 192.0.2.1 junk\nnameserver 192.0.2.2 # local\n\tnameserver 2001:db8::53\nnameserver 192.0.2.3\nnameserver 192.0.2.4\n";
	if ( array( '192.0.2.2', '2001:db8::53', '192.0.2.3' ) !== $parse->invoke( null, $config ) || ! Remote_Content_Shortcode_DNS::has_resolvers() ) { throw new RuntimeException( 'Resolver filtering or availability failed.' ); }
	if ( array( '8.8.8.8' ) !== Remote_Content_Shortcode_DNS::resolve( 'source.rcs.test', microtime( true ) + 1 ) ) { throw new RuntimeException( 'Failover from a silent resolver failed.' ); }
	echo "PASS resolver validation and failover from a silent resolver\n";
	$plugin = RemoteContentShortcode::get_instance(); $address = new ReflectionMethod( $plugin, 'public_address' );
	foreach ( array( 'source.rcs.test' => '8.8.8.8', 'private.rcs.test' => false, 'mixed-stack.rcs.test' => false, 'aaaa-failure.rcs.test' => false, 'dual-stack.rcs.test' => '8.8.8.8', 'ipv6-only.rcs.test' => false, 'tcp.rcs.test' => '8.8.8.8', 'cname.rcs.test' => '8.8.8.8', 'cname-chain.rcs.test' => '8.8.8.8', 'wrong-id.rcs.test' => false ) as $host => $expected ) {
		if ( $address->invoke( $plugin, 'http://' . $host . '/', microtime( true ) + 1 ) !== $expected ) { throw new RuntimeException( 'DNS validation failed: ' . $host ); }
		echo "PASS DNS address policy $host\n";
	}
	$name = new ReflectionMethod( Remote_Content_Shortcode_DNS::class, 'name' );
	foreach ( array( "\xc0\x00", "\xc0\xff", "\x40", "\x03ab" ) as $malformed ) {
		$offset = 0; $args = array( $malformed, &$offset );
		if ( false !== $name->invokeArgs( null, $args ) ) { throw new RuntimeException( 'Malformed or cyclic name was accepted.' ); }
	}
	$pointers = '';
	for ( $i = 1; $i <= 128; ++$i ) { $pointers .= pack( 'n', 0xc000 | ( 2 * $i ) ); }
	foreach ( array( 'pointer past the end' => "\xc0", 'forbidden character' => "\x01!\x00", 'oversized name' => str_repeat( "\x3f" . str_repeat( 'a', 63 ), 5 ) . "\x00", 'endless pointers' => $pointers . "\x00" ) as $defect => $malformed ) {
		$offset = 0; $args = array( $malformed, &$offset );
		if ( false !== $name->invokeArgs( null, $args ) ) { throw new RuntimeException( 'A DNS name was accepted with ' . $defect ); }
	}
	echo "PASS malformed and cyclic compressed DNS names\n";
	foreach ( array( array(), str_repeat( 'a.', 127 ) . 'example', 'exa mple.com', '-example.com' ) as $host ) {
		if ( false !== Remote_Content_Shortcode_DNS::resolve( $host, microtime( true ) + 1 ) ) { throw new RuntimeException( 'An invalid host name was resolved.' ); }
	}
	$query = new ReflectionMethod( Remote_Content_Shortcode_DNS::class, 'query' );
	foreach ( array( 'bad-owner', 'short-record', 'long-record', 'wrong-class', 'wrong-length', 'bad-alias', 'trailing-alias', 'two-aliases', 'too-many-records', 'wrong-id', 'two-questions', 'other-question', 'other-type', 'short-header', 'tcp-closed', 'tcp-short', 'tcp-long', 'tcp-wrong-id', 'tcp-two-questions', 'tcp-truncated' ) as $defect ) {
		if ( false !== $query->invoke( null, $defect . '.rcs.test', 1, '127.0.0.1', microtime( true ) + 1 ) ) { throw new RuntimeException( 'A malformed DNS reply was accepted: ' . $defect ); }
	}
	echo "PASS malformed UDP and TCP replies are refused\n";
	$reply = $query->invoke( null, 'other-record.rcs.test', 1, '127.0.0.1', microtime( true ) + 1 );
	if ( array( 'other-record.rcs.test' => array( '8.8.8.8' ) ) !== ( $reply['addresses'] ?? null ) ) { throw new RuntimeException( 'An unrelated record hid the address.' ); }
	foreach ( array( 'alias-loop', 'alias-chain', 'hop-0', 'too-many-addresses' ) as $defect ) {
		if ( false !== Remote_Content_Shortcode_DNS::resolve( $defect . '.rcs.test', microtime( true ) + 3 ) ) { throw new RuntimeException( 'An unbounded DNS answer was accepted: ' . $defect ); }
	}
	echo "PASS alias chains and address counts are bounded\n";
	$exchange = new ReflectionMethod( Remote_Content_Shortcode_DNS::class, 'exchange' );
	if ( false !== $exchange->invoke( null, '127.0.0.1', 'query', microtime( true ) - 1, false ) || false !== $exchange->invoke( null, '2001:db8::1', 'query', microtime( true ) + 0.2, false ) ) { throw new RuntimeException( 'An expired deadline or unreachable resolver returned data.' ); }
	$start = microtime( true );
	$reply = $query->invoke( null, 'lost-packet.rcs.test', 1, '127.0.0.1', $start + 8 );
	if ( array( 'lost-packet.rcs.test' => array( '8.8.8.8' ) ) !== ( $reply['addresses'] ?? null ) || microtime( true ) - $start > 2 ) { throw new RuntimeException( 'A lost DNS packet used up the request.' ); }
	echo "PASS a lost DNS packet is sent again\n";
	echo "PASS an expired deadline and an unreachable resolver return no data\n";
	$codes = array(); $calls = 0;
	add_action( 'remote_content_shortcode_error', static function ( $e ) use ( &$codes ) { $codes[] = $e->get_error_code(); } );
	add_filter( 'pre_http_request', static function ( $pre ) use ( &$calls ) { ++$calls; return $pre; } );
	$start = microtime( true );
	$output = $plugin->remote_content_shortcode( array( 'url' => 'http://timeout.rcs.test/', 'timeout' => 1, 'cache' => 'false' ) );
	$elapsed = microtime( true ) - $start;
	if ( '' !== $output || 0 !== $calls || ! in_array( 'request_timeout', $codes, true ) || $elapsed > 1.25 ) { throw new RuntimeException( 'DNS exceeded the request deadline: ' . $elapsed ); }
	echo "PASS one-second deadline includes delayed DNS; no HTTP request was dispatched\n";
} finally { foreach ( $pipes as $pipe ) { fclose( $pipe ); } proc_terminate( $process ); proc_close( $process ); }
