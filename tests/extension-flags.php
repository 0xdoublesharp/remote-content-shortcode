<?php
/** Lint literal boolean switches on the two extension APIs. */
function rcs_positional_flags( string $php ): array {
	$flags = array( 'fetch_source' => 'content_filters', 'render_fetched' => 'preserve_markup' );
	$tokens = array_values( array_filter( PhpToken::tokenize( $php ), static fn( $t ) => ! $t->isIgnorable() ) );
	$errors = array();
	foreach ( $tokens as $i => $token ) {
		if ( ! isset( $flags[ $token->text ] ) || ! $i || ! $tokens[ $i - 1 ]->is( array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR ) ) ) { continue; }
		$depth = 0;
		$argument = 1;
		for ( $j = $i + 1; isset( $tokens[ $j ] ); ++$j ) {
			$t = $tokens[ $j ];
			if ( $t->is( array( '(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ) ) ) { ++$depth; }
			if ( $t->is( array( ')', ']', '}' ) ) ) { --$depth; }
			if ( ! $depth ) { break; }
			if ( 1 === $depth && $t->is( ',' ) && 3 === ++$argument ) {
				$value = strtolower( $tokens[ $j + 1 ]->text ?? '' );
				if ( in_array( $value, array( 'true', 'false' ), true ) ) {
					$errors[] = "{$token->line} use {$flags[ $token->text ]}: $value";
				}
				break;
			}
		}
	}
	return $errors;
}

$example = <<<'PHP'
<?php
$api->fetch_source( array( 'extra' => array( 1, 2 ) ), null, /* skip filters */ false );
$api->render_fetched( $page, make_atts( 1, 2 ), true );
$api->fetch_source( $settings, content_filters: false );
$api->render_fetched( $page, array( 'x' => false ), preserve_markup: true );
PHP;
if ( array( '2 use content_filters: false', '3 use preserve_markup: true' ) !== rcs_positional_flags( $example ) ) {
	throw new RuntimeException( 'Extension flag detection failed.' );
}

$errors = array();
foreach ( array_slice( $argv, 1 ) as $path ) {
	foreach ( rcs_positional_flags( file_get_contents( $path ) ) as $error ) { $errors[] = "$path:$error"; }
}
if ( $errors ) { fwrite( STDERR, implode( "\n", $errors ) . "\n" ); exit( 1 ); }
