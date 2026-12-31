<?php

/**
 * A page without a search loads two files of this plugin and makes no query for it.
 */

/**
 * @param list<string> $queries
 *
 * @return list<string> Without the numbers and times, which are never twice the same.
 */
function kinds( array $queries ): array {
	$kinds = array_map( fn ( string $query ) => (string) preg_replace( array( '/\d+/', '/\s+/' ), array( '0', ' ' ), $query ), $queries );
	sort( $kinds );

	return $kinds;
}

/**
 * @return array<string, string> The addresses of pages of a small shop.
 */
function pages(): array {
	empty_shop();
	update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );
	$product  = a_product( 'Walnut Chair', array( 'regular_price' => '20' ), array( 'pa_color' => array( 'Blue' ), 'Material' => array( 'Walnut' ) ) );
	[ $shirt ] = a_variable_product( 'Shirt', array( 'Blue' => array( 'sku' => 'quartz', 'regular_price' => '30' ), 'Red' => array() ) );
	a_review( $product, 'Comfortable.' );
	$cart  = a_post( 'Cart', '[woocommerce_cart]', array( 'post_type' => 'page' ) );
	$block = a_post( 'Cart', '<!-- wp:woocommerce/cart --><div class="wp-block-woocommerce-cart"></div><!-- /wp:woocommerce/cart -->', array( 'post_type' => 'page' ) );
	shop_request_ends();

	return array(
		'the front page'            => '/',
		'the shop'                  => '/?post_type=product',
		'the shop with a filter'    => '/?post_type=product&filter_color=blue',
		'a product'                 => "/?post_type=product&p=$product",
		'a product with variations' => "/?post_type=product&p=$shirt",
		'the cart'                  => "/?page_id=$cart",
		'the cart as a block'       => "/?page_id=$block",
		'the Store API'             => '/?rest_route=/wc/store/v1/products',
		'the dashboard'             => '/wp-admin/index.php',
		'the products in the admin' => '/wp-admin/edit.php?post_type=product',
		'a product in the admin'    => "/wp-admin/post.php?post=$product&action=edit",
	);
}

it( 'takes two files and no query on a page without a search', function () {
	$plugin = dirname( __DIR__, 2 );
	// In the admin, WooCommerce reads what active plugins say they are compatible with. One such plugin is enough for that. Then it
	// loads this file, and older versions look whether this feature is on.
	$of_woocommerce = array( WC_ABSPATH . 'src/Utilities/ArrayUtil.php' );
	$queries        = fn ( array $page ) => kinds( array_filter( $page['queries'], fn ( string $query ) => ! str_contains( $query, "option_name = 'woocommerce_feature_cart_checkout_blocks_enabled'" ) ) );

	$pages = pages();
	// WooCommerce sets some things up on the first visits, and keeps others from then on.
	array_map( page_alone( ... ), $pages );

	foreach ( $pages as $name => $address ) {
		page_alone( $address );
		$with    = page_alone( $address );
		$without = page_alone( $address, array( THIS_PLUGIN ) );

		expect( array_values( array_diff( $with['files'], $without['files'], $of_woocommerce ) ) )->toBe( array( "$plugin/ikes-fast-site-search-for-woocommerce.php", "$plugin/src/Plugin.php" ), $name );
		expect( array_diff( $without['files'], $with['files'] ) )->toBe( array(), $name );
		expect( $queries( $with ) )->toBe( $queries( $without ), $name );
		// Any request may work on the index, so all have to know the same fields.
		expect( $with['fields'] )->toBe( array( 'product_variation_codes', 'product_barcodes', 'product_attributes', 'product_variation_descriptions', 'product_reviews' ), $name );
	}
} );

it( 'would notice more', function () {
	pages();
	$with    = page_alone( '/?s=walnut&post_type=product' );
	$without = page_alone( '/?s=walnut&post_type=product', array( THIS_PLUGIN ) );

	expect( implode( "\n", $with['files'] ) )->toContain( 'src/Searching/WordPress/FoundProducts.php' );
	expect( kinds( $with['queries'] ) )->not->toBe( kinds( $without['queries'] ) );
} );
