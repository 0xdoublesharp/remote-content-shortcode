<?php
/** Tiny numeric-address DNS fixture; run only inside the isolated audit namespace. */
$socket = stream_socket_server( 'udp://127.0.0.1:53', $errno, $error, STREAM_SERVER_BIND );
if ( ! $socket ) { throw new RuntimeException( 'DNS fixture bind failed.' ); }
$silent = stream_socket_server( 'udp://[::1]:53', $errno, $error, STREAM_SERVER_BIND );
if ( ! $silent ) { throw new RuntimeException( 'Silent DNS fixture bind failed.' ); }
$tcp = stream_socket_server( 'tcp://127.0.0.1:53', $errno, $error );
if ( ! $tcp ) { throw new RuntimeException( 'TCP DNS fixture bind failed.' ); }
$self = "\xc0\x0c"; // Compressed pointer to the question's own name.
$a = pack( 'nnNn', 1, 1, 0, 4 ) . "\x08\x08\x08\x08";
$addresses = '';
for ( $i = 1; $i <= 65; ++$i ) { $addresses .= $self . pack( 'nnNn', 1, 1, 0, 4 ) . pack( 'N', 0x08080000 + $i ); }
$chain = ''; $owner = $self;
foreach ( range( 'a', 'i' ) as $label ) { $chain .= $owner . pack( 'nnNn', 5, 1, 0, 3 ) . "\x01" . $label . "\x00"; $owner = "\x01" . $label . "\x00"; }
// Each reply keeps a valid header and question, so only the named defect can reject it.
$replies = array(
	'bad-owner.rcs.test'       => array( 1, "\x41" ),
	'short-record.rcs.test'    => array( 1, $self . "\x00\x01" ),
	'long-record.rcs.test'     => array( 1, $self . pack( 'nnNn', 1, 1, 0, 40 ) . 'abcd' ),
	'wrong-class.rcs.test'     => array( 1, $self . pack( 'nnNn', 1, 3, 0, 4 ) . 'abcd' ),
	'wrong-length.rcs.test'    => array( 1, $self . pack( 'nnNn', 1, 1, 0, 3 ) . 'abc' ),
	'bad-alias.rcs.test'       => array( 1, $self . pack( 'nnNn', 5, 1, 0, 1 ) . "\x41" ),
	'trailing-alias.rcs.test'  => array( 1, $self . pack( 'nnNn', 5, 1, 0, 3 ) . $self . 'x' ),
	'two-aliases.rcs.test'     => array( 2, str_repeat( $self . pack( 'nnNn', 5, 1, 0, 2 ) . $self, 2 ) ),
	'too-many-records.rcs.test' => array( 129, str_repeat( $self . $a, 129 ) ),
	'other-record.rcs.test'    => array( 2, $self . pack( 'nnNn', 16, 1, 0, 1 ) . 'x' . $self . $a ),
	'alias-loop.rcs.test'      => array( 1, $self . pack( 'nnNn', 5, 1, 0, 2 ) . $self ),
	'alias-chain.rcs.test'     => array( 9, $chain ),
	'too-many-addresses.rcs.test' => array( 65, $addresses ),
);
$lost = 0; stream_set_timeout( $socket, 8 ); echo "READY\n"; fflush( STDOUT );
for ( $request = 0; $request < 512; ++$request ) {
	$read = array( $socket, $tcp ); $write = array(); $except = array();
	if ( ! stream_select( $read, $write, $except, 8 ) ) { break; }
	$client = null; $peer = '';
	if ( in_array( $tcp, $read, true ) ) {
		$client = stream_socket_accept( $tcp, 1 ); stream_set_timeout( $client, 2 );
		$length = unpack( 'n', fread( $client, 2 ) )[1]; $query = '';
		while ( strlen( $query ) < $length ) { $part = fread( $client, $length - strlen( $query ) ); if ( ! $part ) { break; } $query .= $part; }
	} else { $query = stream_socket_recvfrom( $socket, 4096, 0, $peer ); }
	if ( ! $query || strlen( $query ) < 17 ) { break; }
	$offset = 12; $labels = array();
	while ( isset( $query[ $offset ] ) && ord( $query[ $offset ] ) ) {
		$size = ord( $query[ $offset++ ] ); $labels[] = substr( $query, $offset, $size ); $offset += $size;
	}
	$name = implode( '.', $labels ); $type = unpack( 'n', substr( $query, $offset + 1, 2 ) )[1];
	if ( 'lost-packet.rcs.test' === $name && 1 === ++$lost ) { continue; }
	if ( 'timeout.rcs.test' === $name ) { usleep( 1500000 ); }
	$address = 'private.rcs.test' === $name ? '127.0.0.1' : '8.8.8.8';
	if ( 28 === $type && in_array( $name, array( 'mixed-stack.rcs.test', 'dual-stack.rcs.test', 'ipv6-only.rcs.test' ), true ) ) { $address = 'mixed-stack.rcs.test' === $name ? '::1' : '2606:4700:4700::1111'; }
	$has_answer = ( 1 === $type && 'ipv6-only.rcs.test' !== $name ) || ( 28 === $type && str_contains( $address, ':' ) );
	$answer = $has_answer ? "\xc0\x0c" . pack( 'nnNn', $type, 1, 0, strlen( inet_pton( $address ) ) ) . inet_pton( $address ) : '';
	$flags = 'aaaa-failure.rcs.test' === $name && 28 === $type ? 33154 : 33152;
	$count = $has_answer ? 1 : 0;
	if ( 'cname.rcs.test' === $name || 'cname-chain.rcs.test' === $name ) {
		$alias = "\x06source\x03rcs\x04test\x00";
		$answer = "\xc0\x0c" . pack( 'nnNn', 5, 1, 0, strlen( $alias ) ) . $alias;
		$count = 1;
		if ( 'cname.rcs.test' === $name && 1 === $type ) { $answer .= $alias . pack( 'nnNn', 1, 1, 0, 4 ) . inet_pton( $address ); ++$count; }
	}
	if ( isset( $replies[ $name ] ) ) { list( $count, $answer ) = $replies[ $name ]; }
	// Every hop of this chain needs another query.
	if ( preg_match( '/^hop-([0-9])\.rcs\.test$/', $name, $hop ) ) { $count = 1; $answer = $self . pack( 'nnNn', 5, 1, 0, 8 ) . "\x05hop-" . ( $hop[1] + 1 ) . "\xc0\x12"; }
	if ( str_starts_with( $name, 'tcp' ) && ( ! $client || 'tcp-truncated.rcs.test' === $name ) ) { $flags |= 512; $answer = ''; $count = 0; }
	$packet = substr( $query, 0, 2 ) . pack( 'nnnnn', $flags, 1, $count, 0, 0 ) . substr( $query, 12 ) . $answer;
	if ( 'wrong-id.rcs.test' === $name || ( $client && 'tcp-wrong-id.rcs.test' === $name ) ) { $packet[0] = chr( ord( $packet[0] ) ^ 1 ); }
	if ( 'two-questions.rcs.test' === $name || ( $client && 'tcp-two-questions.rcs.test' === $name ) ) { $packet[5] = "\x02"; }
	if ( 'other-question.rcs.test' === $name ) { $packet[13] = 'x'; }
	if ( 'other-type.rcs.test' === $name ) { $packet[ $offset + 2 ] = "\x02"; }
	if ( 'short-header.rcs.test' === $name ) { $packet = substr( $packet, 0, 11 ); }
	$lengths = array( 'tcp-closed.rcs.test' => null, 'tcp-short.rcs.test' => 5, 'tcp-long.rcs.test' => 17000 );
	if ( $client && array_key_exists( $name, $lengths ) ) { fwrite( $client, null === $lengths[ $name ] ? '' : pack( 'n', $lengths[ $name ] ) ); fclose( $client ); }
	elseif ( $client ) { fwrite( $client, pack( 'n', strlen( $packet ) ) . $packet ); fclose( $client ); }
	else { stream_socket_sendto( $socket, $packet, 0, $peer ); }
}
fclose( $socket ); fclose( $tcp ); fclose( $silent );
