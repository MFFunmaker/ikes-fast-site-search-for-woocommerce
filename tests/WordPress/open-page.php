<?php

/**
 * Opens a page of the test site as a web server does, in a process of its own: page_alone() in helpers.php runs this file.
 * The last line that it writes is JSON with the page's HTML and what the page took.
 */

PHP_SAPI === 'cli' || exit;

[ , $site, $address, $without, $versions ] = $argv;

$path     = (string) parse_url( $address, PHP_URL_PATH );
$is_admin = str_starts_with( $path, '/wp-admin/' );
$without  = json_decode( $without );
$_SERVER  = array( 'HTTP_HOST' => 'example.test', 'REMOTE_ADDR' => '127.0.0.1', 'REQUEST_METHOD' => 'GET', 'SERVER_PROTOCOL' => 'HTTP/1.1', 'REQUEST_URI' => $address, 'PHP_SELF' => $path, 'SCRIPT_NAME' => $path ) + $_SERVER;
parse_str( (string) parse_url( $address, PHP_URL_QUERY ), $_GET );
$_REQUEST = $_GET;

define( 'SAVEQUERIES', true );
define( 'DISABLE_WP_CRON', true );

// The plugins can't define them again. PHP warns about that, and they keep these.
foreach ( json_decode( $versions, true ) as $constant => $version ) {
	define( $constant, $version );
}

/**
 * Whoever opens a page of the admin here is logged in.
 */
function auth_redirect(): void {}

/**
 * What a theme for shops shows, with all kinds of filters.
 */
function show_page(): never {
	wp_head();

	if ( class_exists( 'WooCommerce' ) ) {
		is_woocommerce() ? woocommerce_content() : array_map( fn ( WP_Post $post ) => print( apply_filters( 'the_content', $post->post_content ) ), $GLOBALS['wp_query']->posts );
		the_widget( 'WC_Widget_Layered_Nav', array( 'attribute' => 'color' ) );
		the_widget( 'WC_Widget_Brand_Nav' );
		the_widget( 'WC_Widget_Price_Filter' );
		the_widget( 'WC_Widget_Rating_Filter' );
		echo do_blocks( '<!-- wp:woocommerce/product-filters --><div><!-- wp:woocommerce/product-filter-price --><div></div><!-- /wp:woocommerce/product-filter-price --></div><!-- /wp:woocommerce/product-filters --><!-- wp:woocommerce/price-filter --><div></div><!-- /wp:woocommerce/price-filter -->' );
	}

	wp_footer();
	exit;
}

// WordPress takes over what is here when it loads.
$add = static function ( string $hook, callable $listener, int $priority = 10 ) use ( &$wp_filter ): void {
	$wp_filter[ $hook ][ $priority ][] = array( 'function' => $listener, 'accepted_args' => 3 );
};
$add( 'after_setup_theme', static fn () => add_theme_support( 'woocommerce' ) );
$add( 'template_redirect', show_page( ... ), PHP_INT_MAX );
// The site may have another address.
$add( 'redirect_canonical', static fn () => false );
$add( 'determine_current_user', static fn ( mixed $user ) => $is_admin ? 1 : $user, PHP_INT_MAX );
$add( 'option_active_plugins', static fn ( array $plugins ) => array_values( array_diff( $plugins, $without ) ) );
$add( 'site_option_active_sitewide_plugins', static fn ( array $plugins ) => array_diff_key( $plugins, array_flip( $without ) ) );
// Where the test names a version of WooCommerce that is not there, this is all that one from before 7.1 does here.
$add( 'init', static fn () => defined( 'WC_VERSION' ) && ! class_exists( 'WooCommerce', false ) && do_action( 'before_woocommerce_init' ), 0 );
// WooCommerce starts its background work from a page of the admin, but at most once a minute. So only some pages would show it.
$add( 'init', static fn () => class_exists( 'ActionScheduler', false ) && ActionScheduler::runner()->unhook_dispatch_async_request(), PHP_INT_MAX );
// WordPress notes who works on a post, but not twice in a second.
$add( 'update_post_metadata', static fn ( mixed $done, int $id, string $key ) => $key === '_edit_lock' ? true : $done );

$html = '';
ob_start(
	static function ( string $part ) use ( &$html ): string {
		$html .= $part;
		return '';
	}
);
register_shutdown_function(
	static function () use ( &$html ): void {
		// This one comes after all that WordPress does at the end.
		register_shutdown_function(
			static function () use ( &$html ): void {
				echo "\n", json_encode(
					array(
						'html'    => $html,
						'files'   => get_included_files(),
						'queries' => array_column( $GLOBALS['wpdb']->queries, 0 ),
						// Another add-on can be on this site too.
						'fields'  => array_values( preg_grep( '/^product_/', array_keys( apply_filters( 'ikes_fast_site_search_added_fields', array() ) ) ) ),
					)
				);
			}
		);
	}
);

require rtrim( $site, '/' ) . ( $path === '/' ? '/index.php' : $path );
