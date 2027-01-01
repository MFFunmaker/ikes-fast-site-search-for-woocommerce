<?php

/**
 * The dependency rule: Domain and Application know nothing of WordPress or of the outer layers.
 *
 * Every class they name must be PHP's own or belong to an allowed layer, and every function they call must be PHP's own.
 */

const ROOT_NAMESPACE = 'IkesFastSiteSearchForWoocommerce';

const ALLOWED_LAYERS = array(
	'Domain'      => array( 'Domain' ),
	'Application' => array( 'Domain', 'Application' ),
);

function is_native( string $name ): bool {
	if ( in_array( strtolower( $name ), get_defined_functions()['internal'], true ) ) {
		return true;
	}

	return ( class_exists( $name, false ) || interface_exists( $name, false ) ) && ( new ReflectionClass( $name ) )->isInternal();
}

/**
 * @return list<string> What a file of this layer uses and must not.
 */
function forbidden_uses( string $code, string $layer ): array {
	$tokens = array_values( array_filter( PhpToken::tokenize( $code ), fn ( PhpToken $token ) => ! $token->isIgnorable() ) );
	$layers = implode( '|', ALLOWED_LAYERS[ $layer ] );
	$names  = array();

	// Imports of global names. Those with a namespace are found below.
	preg_match_all( '/^use\s+(?:function\s+|const\s+)?(\w+)(?:\s+as\s+\w+)?\s*;/m', $code, $imports );

	foreach ( $imports[1] as $name ) {
		$names[] = $name;
	}

	foreach ( $tokens as $i => $token ) {
		$before = $tokens[ $i - 1 ] ?? null;
		$after  = $tokens[ $i + 1 ] ?? null;

		if ( $token->is( array( T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED ) ) && ! $before?->is( T_NAMESPACE ) ) {
			$names[] = ltrim( $token->text, '\\' );
		} elseif ( $token->is( T_GLOBAL ) || $token->text === '$GLOBALS' ) {
			$names[] = $token->text;
		} elseif (
			$token->is( T_STRING ) && $after?->text === '('
			&& ! $before?->is( array( T_FUNCTION, T_NEW, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_ATTRIBUTE ) )
		) {
			$names[] = $token->text;
		}
	}

	return array_values(
		array_filter(
			array_unique( $names ),
			fn ( string $name ) => ! is_native( $name ) && ! preg_match( '/^' . ROOT_NAMESPACE . '\\\\\w+\\\\(' . $layers . ')\\\\/', $name ),
		)
	);
}

it( 'keeps WordPress and the outer layers out of the inner ones', function () {
	$root  = dirname( __DIR__ );
	$found = array();

	foreach ( array_keys( ALLOWED_LAYERS ) as $layer ) {
		foreach ( glob( "$root/src/*/$layer", GLOB_ONLYDIR ) as $directory ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
				foreach ( forbidden_uses( file_get_contents( $file->getPathname() ), $layer ) as $name ) {
					$found[] = substr( $file->getPathname(), strlen( "$root/" ) ) . " uses $name";
				}
			}
		}
	}

	expect( $found )->toBe( array() );
} );

it( 'notices what an inner layer must not use', function ( string $layer, string $code, array $expected ) {
	$code = "<?php\nnamespace " . ROOT_NAMESPACE . "\\Any\\$layer;\n" . str_replace( 'Root\\', ROOT_NAMESPACE . '\\', $code );

	expect( forbidden_uses( $code, $layer ) )->toBe( str_replace( 'Root\\', ROOT_NAMESPACE . '\\', $expected ) );
} )->with( array(
	'a WordPress function'         => array( 'Domain', 'get_post( 1 );', array( 'get_post' ) ),
	'a WordPress class by name'    => array( 'Domain', '$q = new \WP_Query();', array( 'WP_Query' ) ),
	'a WordPress class by import'  => array( 'Domain', "use WP_Query;\n", array( 'WP_Query' ) ),
	'the global $wpdb'             => array( 'Application', 'function f() { global $wpdb; }', array( 'global' ) ),
	'Infrastructure'               => array( 'Application', "use Root\\Any\\Infrastructure\\Table;\n", array( 'Root\\Any\\Infrastructure\\Table' ) ),
	'Application from Domain'      => array( 'Domain', "use Root\\Any\\Application\\Find;\n", array( 'Root\\Any\\Application\\Find' ) ),
	'nothing in clean Application' => array( 'Application', "use Closure;\nuse Root\\Other\\Domain\\Id;\nfinal class A { function f( Id \$id ) { return \\count( array( trim( \$id->text() ) ) ); } }", array() ),
) );

it( 'starts no script from tests in a browser', function () {
	$scripts = array_filter(
		glob( __DIR__ . '/WordPress/*.php' ),
		// The others only have functions or tests, or are a page for one of these scripts.
		fn ( string $file ) => ! preg_match( '~(?:Test|/helpers|/template)\.php$~', $file )
	);

	expect( $scripts )->not->toBeEmpty();

	foreach ( $scripts as $script ) {
		expect( file_get_contents( $script ) )->toContain( "\nPHP_SAPI === 'cli' || exit;\n" );
	}
} );

it( 'releases with nothing that could be other code tomorrow', function () {
	foreach ( glob( dirname( __DIR__ ) . '/.github/workflows/*.yml' ) as $file ) {
		preg_match_all( '~^\s*(?:- )?uses: (.*)$~m', file_get_contents( $file ), $actions );
		expect( $actions[1] )->not->toBeEmpty()->each->toMatch( '~^[\w./-]+@[0-9a-f]{40} # [\d.]+$~' );
	}

	// The job that has the password runs nobody's packages.
	[ , $release ] = explode( "\n  release:\n", file_get_contents( dirname( __DIR__ ) . '/.github/workflows/release.yml' ) );
	expect( $release )->toContain( 'secrets.SVN_PASSWORD' )->not->toContain( 'composer' )->not->toContain( 'setup-' );
} );
