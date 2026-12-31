<?php

/**
 * What an owner does with WooCommerce's own tools reaches the index: imports, and apps that use the REST API.
 */

beforeEach( fn () => empty_shop() );

/**
 * Imports products as WooCommerce's own importer does.
 *
 * @param list<array<string, string|int>> $rows What WooCommerce calls the columns, and what is in them.
 */
function import( array $rows, bool $update = false ): void {
	$file    = wp_upload_dir()['basedir'] . '/products.csv';
	$columns = array_keys( array_merge( ...$rows ) );
	$csv     = fopen( $file, 'w' );
	fputcsv( $csv, $columns, escape: '' );

	foreach ( $rows as $row ) {
		fputcsv( $csv, array_map( fn ( string $column ) => $row[ $column ] ?? '', $columns ), escape: '' );
	}

	fclose( $csv );
	require_once WC_ABSPATH . 'includes/import/class-wc-product-csv-importer.php';
	require_once WC_ABSPATH . 'includes/admin/importers/class-wc-product-csv-importer-controller.php';
	$done = ( new WC_Product_CSV_Importer( $file, array( 'parse' => true, 'prevent_timeouts' => false, 'update_existing' => $update, 'mapping' => array_combine( $columns, $columns ) ) ) )->import();
	expect( $done['failed'] )->toBe( array() )->and( $done['skipped'] )->toBe( array() );
	shop_request_ends();
}

/**
 * Trousers with an attribute that the shop doesn't have yet, and a variation for each of two fabrics.
 *
 * @return list<array<string, string|int>>
 */
function trousers(): array {
	$fabric = array( 'attributes:name1' => 'Fabric', 'attributes:taxonomy1' => 1, 'attributes:visible1' => 1 );

	return array(
		array( 'type' => 'variable', 'sku' => 'TRO', 'name' => 'Trousers', 'published' => 1, 'attributes:value1' => 'Corduroy, Denim' ) + $fabric,
		array( 'type' => 'variation', 'sku' => 'TRO-CDY', 'published' => 1, 'parent_id' => 'TRO', 'regular_price' => 50, 'global_unique_id' => '4006381333931', 'attributes:value1' => 'Corduroy' ) + $fabric,
		array( 'type' => 'variation', 'sku' => 'TRO-DNM', 'published' => 1, 'parent_id' => 'TRO', 'regular_price' => 60, 'attributes:value1' => 'Denim' ) + $fabric,
	);
}

it( 'follows an import with an attribute that the shop did not have', function () {
	import( trousers() );
	// WooCommerce 10.3 registers such an attribute in another way until the request ends. Then the product waits for the background.
	wp_next_scheduled( 'ikes_fast_site_search_work' ) && background_work();
	$trousers = array( wc_get_product_id_by_sku( 'TRO' ) );

	foreach ( array( 'corduroy', 'denim', 'tro-cdy', '4006381333931' ) as $words ) {
		expect( products( $words ) )->toBe( $trousers );
	}
} );

it( 'follows an import of many products', function () {
	$rows = array();

	foreach ( range( 1, 12 ) as $number ) {
		$rows[] = array( 'type' => 'simple', 'sku' => "LMP-$number", 'name' => "Lamp $number", 'published' => 1, 'regular_price' => 10, 'attributes:name1' => 'Material', 'attributes:value1' => $number === 12 ? 'Pewter' : 'Brass', 'attributes:visible1' => 1 );
	}

	import( $rows );
	background_work();
	expect( products( 'brass' ) )->toHaveCount( 11 )->and( products( 'pewter' ) )->toBe( array( wc_get_product_id_by_sku( 'LMP-12' ) ) );
} );

it( 'reads nothing again for an import of prices and stock', function () {
	import( trousers() );
	$list = array_map( fn ( string $code ) => array( 'sku' => $code, 'regular_price' => 99, 'sale_price' => 89, 'stock_quantity' => 7 ), array( 'TRO-CDY', 'TRO-DNM' ) );

	expect( read_again( fn () => import( $list, update: true ) ) )->toBe( array() );
	expect( wc_get_product( wc_get_product_id_by_sku( 'TRO-CDY' ) )->get_price() )->toBe( '89' );
	expect( products( 'tro-cdy' ) )->toBe( array( wc_get_product_id_by_sku( 'TRO' ) ) );
} );

it( 'follows apps that use the REST API', function () {
	wp_set_current_user( 1 );
	$color = wc_attribute_taxonomy_id_by_name( 'color' );
	$ask   = function ( string $method, string $route, array $data ): int {
		$request = new WP_REST_Request( $method, "/wc/v3/products$route" );
		$request->set_body_params( $data );
		$response = rest_do_request( $request );
		expect( $response->is_error() )->toBeFalse();
		shop_request_ends();

		return (int) $response->get_data()['id'];
	};

	$shirt     = $ask( 'POST', '', array( 'name' => 'Shirt', 'type' => 'variable', 'attributes' => array( array( 'id' => $color, 'visible' => true, 'variation' => true, 'options' => array( 'Crimson' ) ) ) ) );
	$variation = $ask( 'POST', "/$shirt/variations", array( 'sku' => 'quartz', 'regular_price' => '10', 'attributes' => array( array( 'id' => $color, 'option' => 'Crimson' ) ) ) );
	expect( products( 'quartz' ) )->toBe( array( $shirt ) )->and( products( 'crimson' ) )->toBe( array( $shirt ) );

	$ask( 'PUT', "/$shirt/variations/$variation", array( 'global_unique_id' => '9780201379624', 'sku' => 'bramble' ) );
	expect( products( '9780201379624' ) )->toBe( array( $shirt ) )->and( products( 'bramble' ) )->toBe( array( $shirt ) )->and( products( 'quartz' ) )->toBe( array() );

	$ask( 'PUT', "/attributes/$color/terms/" . a_term( 'Crimson', 'pa_color' ), array( 'name' => 'Scarlet' ) );
	expect( products( 'scarlet' ) )->toBe( array( $shirt ) );

	$review = $ask( 'POST', '/reviews', array( 'product_id' => $shirt, 'review' => 'Shrinks.', 'reviewer' => 'Sam', 'reviewer_email' => 'sam@example.test', 'rating' => 2 ) );
	expect( products( 'shrinks' ) )->toBe( array( $shirt ) );
	$ask( 'PUT', "/reviews/$review", array( 'status' => 'spam' ) );
	expect( products( 'shrinks' ) )->toBe( array() );

	$ask( 'PUT', "/$shirt", array( 'catalog_visibility' => 'hidden' ) );
	expect( products( 'shirt' ) )->toBe( array() );
} );
