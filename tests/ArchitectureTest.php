<?php

/**
 * The dependency rule: Domain and Application know nothing of WordPress or of the outer layers.
 *
 * Every class they name must be PHP's own or belong to an allowed layer, and every function they call must be PHP's own.
 */

const ROOT_NAMESPACE = 'IkesFastSiteSearchForWoocommerce';

const ALLOWED_LAYERS = array(
	'Domain'         => array( 'Domain' ),
	'Application'    => array( 'Domain', 'Application' ),
	'Infrastructure' => array( 'Domain', 'Application', 'Infrastructure' ),
);

const SUPERGLOBALS = array( '$_GET', '$_POST', '$_COOKIE', '$_REQUEST', '$_SERVER', '$_FILES', '$_ENV', '$_SESSION' );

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
	$tokens   = array_values( array_filter( PhpToken::tokenize( $code ), fn ( PhpToken $token ) => ! $token->isIgnorable() ) );
	$layers   = implode( '|', ALLOWED_LAYERS[ $layer ] );
	$is_inner = $layer === 'Domain' || $layer === 'Application';
	$names    = array();

	// Imports of global names and group-use statements. Single qualified imports are found below.
	preg_match_all( '/^use\s+(?:function\s+|const\s+)?(\w+)(?:\s+as\s+\w+)?\s*;/m', $code, $imports );

	foreach ( $imports[1] as $name ) {
		$names[] = $name;
	}

	preg_match_all( '/^use\s+(?:function\s+|const\s+)?([\\\\\w]+)\\\\\{([^}]+)\}\s*;/m', $code, $groups, PREG_SET_ORDER );

	foreach ( $groups as $group ) {
		$prefix = ltrim( $group[1], '\\' );

		foreach ( explode( ',', $group[2] ) as $member ) {
			$member = preg_replace( '/\s+as\s+\w+$/i', '', trim( preg_replace( '/^(?:function|const)\s+/i', '', trim( $member ) ) ) );

			if ( $member !== '' ) {
				$names[] = "$prefix\\$member";
			}
		}
	}

	foreach ( $tokens as $i => $token ) {
		$before = $tokens[ $i - 1 ] ?? null;
		$after  = $tokens[ $i + 1 ] ?? null;

		if ( $token->is( array( T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED ) ) && ! $before?->is( T_NAMESPACE ) && $after?->text !== '\\' && $after?->text !== '{' ) {
			$names[] = ltrim( $token->text, '\\' );
		} elseif ( $is_inner && ( $token->is( array( T_GLOBAL, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE ) ) || $token->text === '$GLOBALS' || in_array( $token->text, SUPERGLOBALS, true ) ) ) {
			$names[] = $token->text;
		} elseif (
			$is_inner && $token->is( T_STRING ) && $after?->text === '('
			&& ! $before?->is( array( T_FUNCTION, T_NEW, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_ATTRIBUTE ) )
		) {
			$names[] = $token->text;
		}
	}

	return array_values(
		array_filter(
			array_unique( $names ),
			static function ( string $name ) use ( $layers, $is_inner ): bool {
				if ( str_starts_with( $name, ROOT_NAMESPACE . '\\' ) ) {
					return ! preg_match( '/^' . ROOT_NAMESPACE . '\\\\\w+\\\\(' . $layers . ')\\\\/', $name );
				}

				return $is_inner && ! is_native( $name );
			},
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
	'a superglobal'                => array( 'Domain', '$x = $_GET["s"];', array( '$_GET' ) ),
	'another file'                 => array( 'Domain', 'require "x.php";', array( 'require' ) ),
	'Infrastructure'               => array( 'Application', "use Root\\Any\\Infrastructure\\Table;\n", array( 'Root\\Any\\Infrastructure\\Table' ) ),
	'WordPress from Infrastructure' => array( 'Infrastructure', "use Root\\Any\\WordPress\\Hook;\n", array( 'Root\\Any\\WordPress\\Hook' ) ),
	'group use from Infrastructure' => array( 'Infrastructure', "use Root\\Any\\{Domain\\Id, WordPress\\Hook};\n", array( 'Root\\Any\\WordPress\\Hook' ) ),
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
		$yaml = file_get_contents( $file );
		preg_match_all( '~^\s*(?:- )?uses: (.*)$~m', $yaml, $actions );
		expect( $actions[1] )->not->toBeEmpty()->each->toMatch( '~^[\w./-]+@[0-9a-f]{40} # [\d.]+$~' );

		$checkouts = substr_count( $yaml, 'uses: actions/checkout@' );
		expect( substr_count( $yaml, 'persist-credentials: false' ) )->toBe( $checkouts );
	}

	$workflow = file_get_contents( dirname( __DIR__ ) . '/.github/workflows/release.yml' );
	expect( $workflow )->toContain( "tags: ['[0-9]*.[0-9]*.[0-9]*']" );

	// The job that has the password runs nobody's packages.
	[ , $release ] = explode( "\n  release:\n", $workflow );
	expect( $release )->toContain( 'secrets.SVN_PASSWORD' )->not->toContain( 'composer' )->not->toContain( 'setup-' );

	$build = file_get_contents( dirname( __DIR__ ) . '/bin/build' );
	expect( $build )->not->toContain( 'npm ' )->not->toContain( 'composer ' );
} );
