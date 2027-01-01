<?php

/**
 * Loads a site that has Fast Site Search, WooCommerce and this plugin.
 */

PHP_SAPI === 'cli' || exit;

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

// PHPUnit loads this file inside a function, and WordPress expects to be loaded outside of one.
global $wpdb, $wp, $wp_query, $wp_rewrite, $wp_the_query, $shortcode_tags, $wp_theme_directories, $wp_filter;

/**
 * Tests that could not run must not look like tests that passed.
 */
$give_up = static function ( string $why ): never {
	fwrite( STDERR, "$why\n" );
	exit( 1 );
};

$site = (string) getenv( 'WP_TESTS_PATH' );

if ( ! is_file( "$site/wp-load.php" ) ) {
	$give_up( 'Set WP_TESTS_PATH to the folder of a WordPress site for tests.' );
}

define( 'DISABLE_WP_CRON', true );
define( 'WP_DEBUG', true );
$_SERVER['HTTP_HOST']   = 'example.test';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

/**
 * WooCommerce remembers the IDs of its own terms for a whole process, unless its test suite runs. Every test here makes
 * them anew.
 */
class WC_Unit_Tests_Bootstrap {}

// The site may have no theme. Without one that is made for shops, WooCommerce has no pages with results.
$wp_filter['after_setup_theme'][10][] = array(
	'function'      => static fn () => add_theme_support( 'woocommerce' ),
	'accepted_args' => 0,
);

require "$site/wp-load.php";
require_once ABSPATH . 'wp-admin/includes/admin.php';

if ( ! str_contains( DB_NAME, 'test' ) ) {
	$give_up( 'The tests empty the database, and "' . DB_NAME . '" is not one for tests.' );
}

foreach ( array( 'ikes-fast-site-search/ikes-fast-site-search.php', 'woocommerce/woocommerce.php', 'ikes-fast-site-search-for-woocommerce/ikes-fast-site-search-for-woocommerce.php' ) as $plugin ) {
	if ( ! is_plugin_active( $plugin ) ) {
		$give_up( "The site in $site does not have $plugin, or it is not active." );
	}
}

if ( realpath( WP_PLUGIN_DIR . '/ikes-fast-site-search-for-woocommerce' ) !== dirname( __DIR__, 2 ) ) {
	$give_up( "The site in $site has another copy of this plugin." );
}

// The tests end requests of their own, and this would end PHPUnit's output with them.
remove_action( 'shutdown', 'wp_ob_end_flush_all', 1 );

$helpers = WP_PLUGIN_DIR . '/ikes-fast-site-search/tests/WordPress/helpers.php';

if ( ! is_file( $helpers ) ) {
	$give_up( 'The tests need a clone of Fast Site Search, with its tests. The version on wordpress.org comes without them.' );
}

require $helpers;
require __DIR__ . '/helpers.php';
