<?php

/**
 * Without Fast Site Search and WooCommerce there is nothing to do. Then the site goes on, and who manages plugins reads why.
 */

const WHAT_IS_MISSING = 'Fast Site Search for WooCommerce does nothing yet.';

beforeEach( fn () => empty_shop() );

it( 'does nothing without what it needs, and says so on the Plugins screen', function ( array $without, array $versions ) {
	$screen = page_alone( '/wp-admin/plugins.php', $without, $versions );
	expect( substr_count( $screen['html'], WHAT_IS_MISSING ) )->toBe( 1 );
	expect( $screen['fields'] )->toBe( array() );

	foreach ( array( '/wp-admin/index.php', '/', '/?s=walnut&post_type=product' ) as $address ) {
		$page = page_alone( $address, $without, $versions );
		expect( $page['html'] )->toContain( '</' )->not->toContain( WHAT_IS_MISSING )->not->toContain( 'critical error' );
		expect( implode( ' ', $page['files'] ) )->not->toContain( 'ikes-fast-site-search-for-woocommerce/src/Searching' );
	}
} )->with( array(
	'no Fast Site Search'     => array( array( 'ikes-fast-site-search/ikes-fast-site-search.php' ), array() ),
	'an old Fast Site Search' => array( array(), array( 'IkesFastSiteSearch\VERSION' => '0.0.9' ) ),
	'no WooCommerce'          => array( array( 'woocommerce/woocommerce.php' ), array() ),
	'an old WooCommerce'      => array( array(), array( 'WC_VERSION' => '9.0.0' ) ),
	'a very old WooCommerce'  => array( array( 'woocommerce/woocommerce.php' ), array( 'WC_VERSION' => '7.0.1' ) ),
	'neither of them'         => array( array( 'ikes-fast-site-search/ikes-fast-site-search.php', 'woocommerce/woocommerce.php' ), array() ),
) );

it( 'says nothing when all is there', function () {
	$screen = page_alone( '/wp-admin/plugins.php' );

	expect( $screen['html'] )->toContain( 'Fast Site Search for WooCommerce' )->not->toContain( WHAT_IS_MISSING );
	expect( $screen['fields'] )->toBe( array( 'product_variation_codes', 'product_barcodes', 'product_attributes', 'product_variation_descriptions', 'product_reviews' ) );
} );

it( 'works with the newer ways of WooCommerce to keep orders and to show the cart', function () {
	$file = plugin_basename( WP_PLUGIN_DIR . '/ikes-fast-site-search-for-woocommerce/ikes-fast-site-search-for-woocommerce.php' );

	foreach ( array( 'custom_order_tables', 'cart_checkout_blocks' ) as $feature ) {
		expect( Automattic\WooCommerce\Utilities\FeaturesUtil::get_compatible_plugins_for_feature( $feature )['compatible'] )->toContain( $file );
	}
} );
