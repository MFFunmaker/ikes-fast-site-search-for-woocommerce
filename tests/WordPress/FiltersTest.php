<?php

/**
 * The filters next to the results count what the page has found, and a chosen one shows as many products as it said.
 */

beforeEach( fn () => empty_shop() );

/**
 * Three chairs, which are the category "Seating", and a table that shares its color, brand and rating with some of them.
 *
 * @return array{list<int>, int} The chairs and the table.
 */
function furniture(): array {
	$chairs = array(
		furnishing( 'Walnut Chair', array( 'Blue' ), 'Acme', 20, 5, array( 'sku' => 'WCH-1' ) ),
		furnishing( 'Walnut Chair', array( 'Blue', 'Red' ), 'Birchwood', 30, 4, array( 'sku' => 'WCH-2' ) ),
		furnishing( 'Walnut Chair', array( 'Red' ), 'Acme', 40, 4, array( 'sku' => 'WCH-3', 'stock_status' => 'outofstock' ) ),
	);

	foreach ( $chairs as $id ) {
		wp_set_object_terms( $id, a_term( 'Seating', 'product_cat' ), 'product_cat' );
	}

	$table = furnishing( 'Oak Table', array( 'Blue' ), 'Acme', 500, 5 );
	shop_request_ends();

	return array( $chairs, $table );
}

/**
 * @param list<string> $colors
 */
function furnishing( string $name, array $colors, string $brand, int $price, int $rating, array $more = array() ): int {
	$product = new WC_Product_Simple();
	$product->set_props( $more + array( 'name' => $name, 'regular_price' => (string) $price, 'average_rating' => (string) $rating, 'rating_counts' => array( $rating => 1 ), 'review_count' => 1 ) );
	$product->set_attributes( attributes( array( 'pa_color' => $colors ) ) );
	$product->save();
	wp_set_object_terms( $product->get_id(), a_term( $brand, 'product_brand' ), 'product_brand' );

	return $product->get_id();
}

/**
 * What a visitor reads in WooCommerce's older widgets on this page.
 *
 * @return array<string, string>
 */
function widgets(): array {
	$ratings = preg_match_all( '/Rated (\d) out of 5 (\(\d+\))/', text_of( widget( 'WC_Widget_Rating_Filter' ) ), $found, PREG_SET_ORDER ) ? $found : array();

	return array(
		'colors'  => text_of( widget( 'WC_Widget_Layered_Nav', array( 'attribute' => 'color', 'query_type' => 'or', 'display_type' => 'list' ) ) ),
		'brands'  => text_of( widget( 'WC_Widget_Brand_Nav', array( 'display_type' => 'list' ) ) ),
		'ratings' => implode( ' ', array_map( fn ( array $rating ) => "$rating[1] $rating[2]", $ratings ) ),
		'prices'  => preg_match( '/data-min="(\d+)".*data-max="(\d+)"/s', widget( 'WC_Widget_Price_Filter' ), $prices ) ? "$prices[1]-$prices[2]" : '',
	);
}

/**
 * What the newer blocks show on this page.
 *
 * @return array<string, string>
 */
function blocks(): array {
	$filters = array(
		'attribute' => array( 'attributeId' => wc_attribute_taxonomy_id_by_name( 'color' ), 'showCounts' => true ),
		'taxonomy'  => array( 'taxonomy' => 'product_brand', 'showCounts' => true ),
		'rating'    => array( 'showCounts' => true ),
		'price'     => array(),
		'status'    => array( 'showCounts' => true ),
	);
	$list    = get_comment_delimited_block_content( 'woocommerce/product-filter-checkbox-list', array(), '<div></div>' );
	$inside  = '';

	foreach ( $filters as $name => $settings ) {
		$inside .= get_comment_delimited_block_content( "woocommerce/product-filter-$name", $settings, "<div>$list</div>" );
	}

	$html  = do_blocks( get_comment_delimited_block_content( 'woocommerce/product-filters', array(), "<div>$inside</div>" ) );
	$names = array( 'attribute/color' => 'colors', 'taxonomy/product_brand' => 'brands', 'rating' => 'ratings', 'price' => 'prices', 'status' => 'stock' );
	$shown = array_fill_keys( $names, '' );
	preg_match_all( '/data-wp-context=(["\'])(.*?)\1/s', $html, $contexts );

	foreach ( $contexts[2] as $context ) {
		$context = json_decode( html_entity_decode( $context, ENT_QUOTES ), true );
		$item    = $context['item'] ?? null;

		if ( $item ) {
			$name           = $names[ $item['type'] ];
			$shown[ $name ] = trim( "$shown[$name] " . $item[ $name === 'ratings' ? 'value' : 'label' ] . " ($item[count])" );
		} elseif ( ( $context['filterType'] ?? '' ) === 'price' ) {
			$shown['prices'] = (int) $context['minRange'] . '-' . (int) $context['maxRange'];
		}
	}

	return $shown;
}

/**
 * What this page adds to the requests of the older blocks, which count in the browser.
 *
 * @return array<string, mixed>
 */
function added_conditions(): array {
	wp_enqueue_scripts();
	$script = implode( "\n", (array) wp_scripts()->get_data( 'wp-api-fetch', 'after' ) );

	return preg_match( '/\.\.\.(\{.+?\}), \.\.\.wp\.url/', $script, $found ) ? json_decode( $found[1], true, flags: JSON_THROW_ON_ERROR ) : array();
}

/**
 * What the older blocks show on this page.
 *
 * @return array<string, string>
 */
function older_blocks(): array {
	$numbers = array( 'calculate_price_range' => 'true', 'calculate_rating_counts' => 'true', 'calculate_attribute_counts' => array( array( 'taxonomy' => 'pa_color', 'query_type' => 'or' ) ) );
	parse_str( http_build_query( added_conditions() + $numbers ), $address );
	$request = new WP_REST_Request( 'GET', '/wc/store/v1/products/collection-data' );
	$request->set_query_params( $address );
	$counted = json_decode( wp_json_encode( rest_do_request( $request )->get_data() ), true );
	$colors  = array_map( fn ( array $color ) => get_term( $color['term'] )->name . " ($color[count])", $counted['attribute_counts'] );
	sort( $colors );

	return array(
		'colors'  => implode( ' ', $colors ),
		'ratings' => implode( ' ', array_map( fn ( array $rating ) => "$rating[rating] ($rating[count])", array_reverse( $counted['rating_counts'] ) ) ),
		'prices'  => $counted['price_range']['min_price'] / 100 . '-' . $counted['price_range']['max_price'] / 100,
	);
}

it( 'counts what the page has found', function ( string $words, string $lookup_table ) {
	furniture();
	update_option( 'woocommerce_attribute_lookup_enabled', $lookup_table );
	$chairs = array( 'colors' => 'Blue (2) Red (2)', 'brands' => 'Acme (2) Birchwood (1)', 'ratings' => '5 (1) 4 (2)', 'prices' => '20-40' );

	expect( results_page( $words )->found_posts )->toBe( 3 );
	expect( widgets() )->toBe( $chairs );
	expect( blocks() )->toBe( $chairs + array( 'stock' => 'In stock (2) Out of stock (1)' ) );
} )->with( array( 'walnut chair', 'a typo' => 'walnt chiar', 'a category' => 'seating', 'a part of their codes' => 'wch' ) )
	->with( array( 'with the lookup table' => 'yes', 'without it' => 'no' ) );

it( 'filters and counts as on the page of a category with the same products', function ( array $filter, int $found, string $lookup_table ) {
	furniture();
	update_option( 'woocommerce_attribute_lookup_enabled', $lookup_table );

	expect( open_page( array( 'product_cat' => 'seating' ) + $filter )->found_posts )->toBe( $found );
	$widgets = widgets();
	$blocks  = blocks();

	expect( results_page( 'walnt chair', $filter )->found_posts )->toBe( $found );
	expect( widgets() )->toBe( $widgets );
	expect( blocks() )->toBe( $blocks );
} )->with( array(
	'a color'                 => array( array( 'filter_color' => 'blue', 'query_type_color' => 'or' ), 2 ),
	'one of two colors'       => array( array( 'filter_color' => 'blue,red', 'query_type_color' => 'or' ), 3 ),
	'both colors'             => array( array( 'filter_color' => 'blue,red' ), 1 ),
	'a brand in the block'    => array( array( 'brands' => 'acme' ), 2 ),
	'a rating'                => array( array( 'rating_filter' => '4' ), 2 ),
	'prices'                  => array( array( 'min_price' => '25', 'max_price' => '45' ), 2 ),
	'what is in stock'        => array( array( 'filter_stock_status' => 'instock' ), 2 ),
	'a color, by price'       => array( array( 'filter_color' => 'red', 'orderby' => 'price' ), 2 ),
	'nothing that it has'     => array( array( 'filter_color' => 'green' ), 0 ),
) )->with( array( 'with the lookup table' => 'yes', 'without it' => 'no' ) );

// WooCommerce's price widget forgets the category of the page when this is chosen, so there is nothing to compare with.
it( 'filters and counts when a brand is chosen in the older widget', function () {
	furniture();

	expect( results_page( 'walnt chair', array( 'filter_product_brand' => (string) a_term( 'Acme', 'product_brand' ), 'filtering' => '1' ) )->found_posts )->toBe( 2 );
	expect( widgets() )->toBe( array( 'colors' => 'Blue (1) Red (1)', 'brands' => 'Acme (2) Birchwood (1)', 'ratings' => '5 (1) 4 (1)', 'prices' => '20-40' ) );
} );

// A search for the best products first adds those with some of the words, when few have all of them.
it( 'counts the products with some of the words only where the page shows them', function () {
	furniture();
	furnishing( 'Walnut Shelf', array( 'Green' ), 'Birchwood', 60, 3 );
	shop_request_ends();

	expect( results_page( 'walnut chair' )->found_posts )->toBe( 4 );
	expect( widgets() )->toMatchArray( array( 'colors' => 'Blue (2) Green (1) Red (2)', 'prices' => '20-60' ) );
	expect( blocks() )->toMatchArray( array( 'colors' => 'Blue (2) Red (2) Green (1)', 'prices' => '20-60' ) );

	expect( results_page( 'walnut chair', array( 'orderby' => 'price' ) )->found_posts )->toBe( 3 );
	expect( widgets() )->toMatchArray( array( 'colors' => 'Blue (2) Red (2)', 'prices' => '20-40' ) );
	expect( blocks() )->toMatchArray( array( 'colors' => 'Blue (2) Red (2)', 'prices' => '20-40' ) );
} );

it( 'counts what a code finds', function () {
	furniture();

	expect( results_page( 'WCH-2' )->found_posts )->toBe( 1 );
	expect( widgets() )->toMatchArray( array( 'colors' => 'Blue (1) Red (1)', 'brands' => 'Birchwood (1)', 'ratings' => '4 (1)' ) );
	expect( blocks() )->toMatchArray( array( 'colors' => 'Blue (1) Red (1)', 'brands' => 'Birchwood (1)', 'ratings' => '4 (1)' ) );
	expect( older_blocks() )->toBe( array( 'colors' => 'Blue (1) Red (1)', 'ratings' => '4 (1)', 'prices' => '30-30' ) );
} );

it( 'shows no products for a filter that were not there without it', function () {
	foreach ( range( 1, 30 ) as $number ) {
		furnishing( "Walnut Chair $number", array( $number === 1 ? 'Green' : 'Blue' ), 'Acme', 20, 5 );
	}

	furnishing( 'Garden Chair', array( 'Green' ), 'Acme', 20, 5 );
	shop_request_ends();
	background_work();

	expect( results_page( 'walnut chair' )->found_posts )->toBe( 30 );
	expect( widgets()['colors'] )->toBe( 'Blue (29) Green (1)' );
	expect( results_page( 'walnut chair', array( 'filter_color' => 'green' ) )->found_posts )->toBe( 1 );
} );

it( 'counts only within the category of the page', function () {
	list( $chairs ) = furniture();
	$other          = furnishing( 'Walnut Chair', array( 'Green' ), 'Birchwood', 70, 3 );
	wp_set_object_terms( $other, a_term( 'Garden', 'product_cat' ), 'product_cat' );
	shop_request_ends();

	expect( open_page( array( 'product_cat' => 'seating', 's' => 'walnt' ) )->found_posts )->toBe( count( $chairs ) );
	expect( widgets() )->toMatchArray( array( 'colors' => 'Blue (2) Red (2)', 'brands' => 'Acme (2) Birchwood (1)', 'prices' => '20-40' ) );
	expect( blocks() )->toMatchArray( array( 'colors' => 'Blue (2) Red (2)', 'brands' => 'Acme (2) Birchwood (1)', 'prices' => '20-40' ) );
} );

// With plain links, the address of the shop has the ID of its page.
it( 'counts where the front page is the shop', function () {
	furniture();
	$shop = a_post( 'Shop', '', array( 'post_type' => 'page' ) );

	foreach ( array( 'woocommerce_shop_page_id' => $shop, 'page_on_front' => $shop, 'show_on_front' => 'page' ) as $option => $value ) {
		update_option( $option, $value );
	}

	$chairs = array( 'colors' => 'Blue (2) Red (2)', 'ratings' => '5 (1) 4 (2)', 'prices' => '20-40' );
	expect( open_page( array( 'page_id' => (string) $shop, 's' => 'walnt chair', 'post_type' => 'product' ) )->found_posts )->toBe( 3 );
	expect( widgets() )->toMatchArray( $chairs );
	expect( blocks() )->toMatchArray( $chairs );
	expect( older_blocks() )->toBe( $chairs );
} );

// For an address such as /search/tür/, WordPress decodes the words only when it searches.
it( 'filters and counts where the words are in the path of the address', function () {
	furnishing( 'Tür', array( 'Blue' ), 'Acme', 90, 5 );
	furnishing( 'Tisch', array( 'Blue' ), 'Acme', 50, 5 );
	shop_request_ends();

	with_filter(
		'request',
		fn ( array $address ) => array( 's' => 't%C3%BCr' ) + $address,
		function () {
			expect( open_page( array( 'post_type' => 'product', 'filter_color' => 'blue' ) )->found_posts )->toBe( 1 );
			expect( widgets() )->toMatchArray( array( 'colors' => 'Blue (1)', 'brands' => 'Acme (1)' ) );
		}
	);
} );

// A page shows products with some of the words when few products there have all. The others don't count for that.
it( 'counts what the page shows, however many others have all of the words', function ( array $others, string $hide_sold_out, array $address, int $found, array $shown ) {
	foreach ( range( 1, 30 ) as $number ) {
		furnishing( "Walnut Chair $number", array( 'Green' ), 'Acme', 10, 5, $others );
	}

	$shelf = furnishing( 'Walnut Shelf', array( 'Blue' ), 'Birchwood', 60, 3 );
	wp_set_object_terms( $shelf, a_term( 'Seating', 'product_cat' ), 'product_cat' );
	furniture();
	background_work();
	update_option( 'woocommerce_hide_out_of_stock_items', $hide_sold_out );

	expect( open_page( $address + array( 's' => 'walnut chair', 'post_type' => 'product' ) )->found_posts )->toBe( $found );
	expect( widgets() )->toMatchArray( $shown );
	expect( blocks() )->toMatchArray( $shown );
	expect( older_blocks() )->toBe( $shown );
} )->with( array(
	'in another category' => array( array(), 'no', array( 'product_cat' => 'seating' ), 4, array( 'colors' => 'Blue (3) Red (2)', 'ratings' => '5 (1) 4 (2) 3 (1)', 'prices' => '20-60' ) ),
	'sold out and hidden' => array( array( 'stock_status' => 'outofstock' ), 'yes', array(), 3, array( 'colors' => 'Blue (3) Red (1)', 'ratings' => '5 (1) 4 (1) 3 (1)', 'prices' => '20-60' ) ),
) );

it( 'does not count sold-out products that the shop hides', function () {
	furniture();
	update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );

	expect( results_page( 'walnt chair' )->found_posts )->toBe( 2 );
	expect( widgets() )->toBe( array( 'colors' => 'Blue (2) Red (1)', 'brands' => 'Acme (1) Birchwood (1)', 'ratings' => '5 (1) 4 (1)', 'prices' => '20-30' ) );
	expect( blocks() )->toMatchArray( array( 'colors' => 'Blue (2) Red (1)', 'brands' => 'Acme (1) Birchwood (1)', 'ratings' => '5 (1) 4 (1)', 'prices' => '20-30' ) );
} );

it( 'does not count what a visitor cannot find', function ( array $props ) {
	furniture();
	furnishing( 'Walnut Chair', array( 'Green' ), 'Birchwood', 900, 1, $props );
	shop_request_ends();

	expect( results_page( 'walnut chair' )->found_posts )->toBe( 3 );
	expect( widgets() )->toBe( array( 'colors' => 'Blue (2) Red (2)', 'brands' => 'Acme (2) Birchwood (1)', 'ratings' => '5 (1) 4 (2)', 'prices' => '20-40' ) );
	expect( blocks() )->toMatchArray( array( 'colors' => 'Blue (2) Red (2)', 'brands' => 'Acme (2) Birchwood (1)', 'ratings' => '5 (1) 4 (2)', 'prices' => '20-40' ) );
} )->with( array(
	'hidden'                  => array( array( 'catalog_visibility' => 'hidden' ) ),
	'only for the shop pages' => array( array( 'catalog_visibility' => 'catalog' ) ),
	'a draft'                 => array( array( 'status' => 'draft' ) ),
	'private'                 => array( array( 'status' => 'private' ) ),
	'with a password'         => array( array( 'post_password' => 'secret' ) ),
) );

it( 'does not count hidden products that are still in the index', function () {
	furniture();
	$hidden = furnishing( 'Walnut Chair', array( 'Green' ), 'Birchwood', 900, 1, array( 'catalog_visibility' => 'hidden' ) );
	index_anyway( $hidden );
	expect( products( 'walnut chair' ) )->toContain( $hidden );

	expect( results_page( 'walnut chair' )->found_posts )->toBe( 3 );
	expect( widgets() )->toBe( array( 'colors' => 'Blue (2) Red (2)', 'brands' => 'Acme (2) Birchwood (1)', 'ratings' => '5 (1) 4 (2)', 'prices' => '20-40' ) );
	expect( blocks() )->toMatchArray( array( 'colors' => 'Blue (2) Red (2)', 'brands' => 'Acme (2) Birchwood (1)', 'ratings' => '5 (1) 4 (2)', 'prices' => '20-40' ) );
	expect( older_blocks() )->toBe( array( 'colors' => 'Blue (2) Red (2)', 'ratings' => '5 (1) 4 (2)', 'prices' => '20-40' ) );
} );

it( 'keeps to what another plugin allows on the page', function ( string $hook, Closure $allow ) {
	list( $chairs ) = furniture();

	with_filter( $hook, fn ( mixed $value ) => $allow( $value, $chairs ), function () {
		expect( results_page( 'walnt chair' )->found_posts )->toBe( 2 );
		expect( widgets() )->toBe( array( 'colors' => 'Blue (1) Red (1)', 'brands' => 'Acme (2)', 'ratings' => '5 (1) 4 (1)', 'prices' => '20-40' ) );
		expect( blocks() )->toMatchArray( array( 'colors' => 'Blue (1) Red (1)', 'prices' => '20-40' ) );
		expect( results_page( 'walnt chair', array( 'filter_color' => 'red' ) )->found_posts )->toBe( 1 );
		expect( widgets()['colors'] )->toBe( 'Red (1)' );
	} );
} )->with( array(
	'a list'                    => array( 'loop_shop_post_in', fn ( array $ids, array $chairs ) => array( $chairs[0], $chairs[2] ) ),
	'all but some on this page' => array( 'pre_get_posts', fn ( WP_Query $query, array $chairs ) => $query->is_main_query() ? $query->set( 'post__not_in', array( $chairs[1] ) ) : null ),
) );

// Such as "discontinued", for products that a shop still shows.
it( 'filters and counts products with a public status of another plugin', function () {
	register_post_status( 'discontinued', array( 'public' => true ) );

	try {
		empty_shop();
		furniture();
		$old = furnishing( 'Walnut Chair', array( 'Green' ), 'Acme', 90, 3, array( 'status' => 'discontinued' ) );
		shop_request_ends();

		expect( results_page( 'walnut chair' )->found_posts )->toBe( 4 );
		expect( blocks() )->toMatchArray( array( 'brands' => 'Acme (3) Birchwood (1)', 'ratings' => '5 (1) 4 (2) 3 (1)', 'prices' => '20-90' ) );
		expect( array_column( results_page( 'walnut chair', array( 'filter_color' => 'green' ) )->posts, 'ID' ) )->toBe( array( $old ) );
	} finally {
		unset( $GLOBALS['wp_post_statuses']['discontinued'] );
	}
} );

it( 'filters and counts where another plugin shows sold-out products last', function () {
	list( $chairs ) = furniture();

	with_sold_out_last( function () use ( $chairs ) {
		results_page( 'walnt chair', array( 'orderby' => 'date' ) );
		expect( widgets() )->toBe( array( 'colors' => 'Blue (2) Red (2)', 'brands' => 'Acme (2) Birchwood (1)', 'ratings' => '5 (1) 4 (2)', 'prices' => '20-40' ) );

		$page = results_page( 'walnt chair', array( 'orderby' => 'date', 'filter_color' => 'red' ) );
		expect( array_map( intval( ... ), wp_list_pluck( $page->posts, 'ID' ) ) )->toBe( array( $chairs[1], $chairs[2] ) );
	} );
} );

// With the 128 MB that PHP has by default, a page that takes more ends in an error.
it( 'filters and counts very many products without taking much memory', function ( array $order ) {
	furniture();
	$open = function () use ( $order ) {
		$page = results_page( 'walnut chair', array( 'filter_color' => 'red' ) + $order );
		return array( wp_list_pluck( $page->posts, 'ID' ), widgets(), blocks(), older_blocks() );
	};
	$few  = $open();

	expect( $few[0] )->toHaveCount( 2 );
	expect( memory_with_very_many_found( fn () => expect( $open() )->toBe( $few ) ) )->toBeLessThan( 60 );
} )->with( array(
	'the best first' => array( array() ),
	'by price'       => array( array( 'orderby' => 'price' ) ),
) );

// Such as WP Engine, for statements with more than 16,384 bytes. WordPress then gives the rows of the statement before. WooCommerce
// itself writes such statements when its blocks count attributes, so there is nothing to see there.
it( 'filters and counts very many products where the host throws long statements away', function ( string $words, string $remark ) {
	[ $chairs, $table ] = furniture();
	copy_products( array( ...$chairs, $table ), 10 );

	[ , $thrown_away ] = without_long_selects(
		function () use ( $words ) {
			expect( results_page( $words )->found_posts )->toBe( 3072 );
			expect( widgets() )->toBe( array( 'colors' => 'Blue (2048) Red (2048)', 'brands' => 'Acme (2048) Birchwood (1024)', 'ratings' => '5 (1024) 4 (2048)', 'prices' => '20-40' ) );

			$page = results_page( $words, array( 'filter_color' => 'red' ) );
			expect( $page->found_posts )->toBe( 2048 );
			expect( array_unique( wp_list_pluck( $page->posts, 'post_title' ) ) )->toBe( array( 'Walnut Chair' ) );
			expect( widgets()['colors'] )->toBe( 'Blue (1024) Red (2048)' );
		},
		$remark
	);

	expect( $thrown_away )->toBe( array() );
} )->with( array( 'words' => 'walnut chair', 'a phrase' => '"walnut chair"' ) )->with( array( 'and nothing is left' => '', 'and a remark is left' => '/* From [example.test/] */' ) );

// WooCommerce's widget writes all terms of the attribute into its statement.
it( 'counts for an attribute with very many terms where the host throws long statements away', function () {
	[ $chairs, $table ] = furniture();
	copy_products( array( ...$chairs, $table ), 8 );
	update_option( 'woocommerce_attribute_lookup_enabled', 'no' );
	$very_many = function ( array $query ): array {
		$query['where'] .= ' AND terms.term_id NOT IN (' . implode( ',', range( 1_000_001, 1_001_700 ) ) . ')';
		return $query;
	};

	[ , $thrown_away ] = without_long_selects(
		function () use ( $very_many ) {
			expect( results_page( '"walnut chair"' )->found_posts )->toBe( 768 );
			with_filter( 'woocommerce_get_filtered_term_product_counts_query', $very_many, fn () => expect( widgets()['colors'] )->toBe( 'Blue (512) Red (512)' ), 1 );
		}
	);

	expect( $thrown_away )->toBe( array() );
} );

it( 'counts for the last one when a page is made for two searches', function ( string $first, string $second, bool $is_same_query ) {
	furniture();
	results_page( $first, array( 'rating_filter' => '4,5' ) );
	widgets();

	if ( $is_same_query ) {
		$_GET = array( 's' => wp_slash( $second ), 'post_type' => 'product' );
		$GLOBALS['wp_the_query']->query( $_GET );
	} else {
		change_page( array( 's' => $second, 'post_type' => 'product' ) );
	}

	$chairs = array( 'colors' => 'Blue (2) Red (2)', 'brands' => 'Acme (2) Birchwood (1)', 'ratings' => '5 (1) 4 (2)', 'prices' => '20-40' );
	expect( widgets() )->toBe( $chairs );
	expect( blocks() )->toMatchArray( $chairs );
	expect( older_blocks()['prices'] )->toBe( '20-40' );
} )->with( array(
	'phrases' => array( '"oak table"', '"walnut chair"' ),
	'words'   => array( 'oak table', 'walnt chair' ),
) )->with( array( 'each with a query of its own' => false, 'with the same query' => true ) );

it( 'leaves other searches on a page with filters alone', function ( string $words ) {
	furniture();
	$table = array_map( intval( ... ), wp_list_pluck( results_page( $words )->posts, 'ID' ) );
	expect( blocks()['prices'] )->toBe( '500-500' );
	expect( $table )->toHaveCount( 1 );

	expect( products( 'walrus', array( 'post__in' => $table, 'orderby' => 'relevance' ) ) )->toBe( array() );
	expect( products( 'walrus', array( 's' => 'walrus', 'orderby' => 'relevance' ) + $GLOBALS['wp_query']->query_vars ) )->toBe( array() );
} )->with( array( 'words' => 'oak table', 'a phrase' => '"oak table"' ) );

it( 'changes nothing where Fast Site Search is turned off', function ( string $words, array $address ) {
	furniture();
	$address = array( 's' => $words, 'post_type' => 'product' ) + $address;
	$look    = fn ( WP_Query $page ) => array( $page->found_posts, widgets(), blocks() );

	with_filter( 'ikes_fast_site_search_answers', '__return_false', function () use ( $address, $look ) {
		$without = $look( open_page( $address, with_this_plugin: false ) );

		expect( $without[0] )->toBeGreaterThan( 0 );
		expect( $without[1]['colors'] )->not->toBe( '' );
		expect( $look( open_page( $address ) ) )->toBe( $without );
	} );
} )->with( array(
	'a word'                 => array( 'walnut', array() ),
	'a word with a filter'   => array( 'walnut', array( 'filter_color' => 'blue' ) ),
	'a phrase'               => array( '"Walnut Chair"', array() ),
	'a phrase with a filter' => array( '"Walnut Chair"', array( 'filter_color' => 'blue' ) ),
	'without a word'         => array( 'walnut -shelf', array() ),
) );

// WordPress answers these itself. The page shows neither the products that the owner has left out nor what only members may read.
it( 'counts what WordPress has found', function ( string $words, Closure $keep_back, array $order ) {
	furniture();
	$keep_back( fn () => furnishing( 'Stool', array( 'Green' ), 'Birchwood', 900, 1, array( 'description' => 'As good as a walnut chair.' ) ) );
	$chairs = array( 'colors' => 'Blue (2) Red (2)', 'brands' => 'Acme (2) Birchwood (1)', 'ratings' => '5 (1) 4 (2)', 'prices' => '20-40' );

	expect( results_page( $words, $order )->found_posts )->toBe( 3 );
	expect( widgets() )->toBe( $chairs );
	expect( blocks() )->toMatchArray( $chairs );
	expect( older_blocks() )->toBe( array_diff_key( $chairs, array( 'brands' => '' ) ) );

	// The chairs are all that this category has.
	open_page( array( 'product_cat' => 'seating', 'filter_color' => 'red' ) + $order );
	$red = widgets();
	expect( results_page( $words, array( 'filter_color' => 'red' ) + $order )->found_posts )->toBe( 2 );
	expect( widgets() )->toBe( $red );
	expect( results_page( $words, array( 'filter_color' => 'green' ) + $order )->found_posts )->toBe( 0 );
} )->with( array( 'a phrase' => '"walnut chair"', 'without a word' => 'walnut -shelf' ) )->with( array(
	'one that the owner has left out'  => function ( Closure $make ) {
		$id = $make();
		shop_request_ends();
		leave_out( $id );
	},
	'one that only members may read'   => function ( Closure $make ) {
		with_filter(
			'ikes_fast_site_search_members_only',
			fn ( array $members_only, array $post_ids ) => array( ...$members_only, ...array_filter( $post_ids, fn ( int $id ) => get_the_title( $id ) === 'Stool' ) ),
			function () use ( $make ) {
				$make();
				shop_request_ends();
			}
		);
	},
	'one that another plugin hides'    => fn ( Closure $make ) => with_filter(
		'ikes_fast_site_search_post_ids',
		fn ( array $post_ids ) => array_filter( $post_ids, fn ( int $id ) => get_the_title( $id ) !== 'Stool' ),
		function () use ( $make ) {
			$make();
			shop_request_ends();
		}
	),
) )->with( array( 'the best first' => array( array() ), 'by price' => array( array( 'orderby' => 'price' ) ) ) );

it( 'counts what WordPress has found where a visitor only says what it should not be', function () {
	furniture();

	// Sorted by relevance, WordPress itself writes a broken statement for this.
	expect( results_page( '-oak', array( 'orderby' => 'date' ) )->found_posts )->toBe( 3 );
	expect( widgets() )->toBe( array( 'colors' => 'Blue (2) Red (2)', 'brands' => 'Acme (2) Birchwood (1)', 'ratings' => '5 (1) 4 (2)', 'prices' => '20-40' ) );
} );

it( 'searches once for all filters of a page', function ( string $words, array $chosen, int $before ) {
	furniture();
	$searches = 0;

	with_filter(
		'ikes_fast_site_search_answers',
		function ( bool $answers ) use ( &$searches ) {
			++$searches;
			return $answers;
		},
		function () use ( $words, $chosen, $before, &$searches ) {
			results_page( $words, $chosen );
			expect( $searches )->toBe( $before );
			expect( widgets()['prices'] )->toBe( '20-40' );
			blocks();
			expect( $searches )->toBe( 2 );
		}
	);
} )->with( array(
	'none is chosen'                    => array( 'walnt chair', array(), 1 ),
	'one is chosen'                     => array( 'walnt chair', array( 'rating_filter' => '4,5' ), 2 ),
	'one is chosen, with an apostrophe' => array( "walnt 'chair'", array( 'rating_filter' => '4,5' ), 2 ),
	'one is chosen, with a backslash'   => array( 'walnt\chair', array( 'rating_filter' => '4,5' ), 2 ),
) );

// Each of these searches reads the texts of all products.
it( 'has WordPress search once for all filters of a page', function () {
	furniture();
	results_page( '"walnut chair"' );
	$searches = 0;
	$count    = function ( string $sql ) use ( &$searches ): string {
		$searches += (int) str_contains( $sql, 'post_content LIKE' );
		return $sql;
	};

	with_filter( 'query', $count, function () {
		expect( widgets()['prices'] )->toBe( '20-40' );
		expect( blocks()['prices'] )->toBe( '20-40' );
	} );
	expect( $searches )->toBe( 1 );
} );

it( 'lets the older blocks count what the page has found', function ( array $address, string $prices ) {
	list( $chairs ) = furniture();
	$shelf          = furnishing( 'Walnut Shelf', array( 'Green' ), 'Birchwood', 60, 3 );

	foreach ( array( $chairs[1], $chairs[2], $shelf ) as $id ) {
		wp_set_object_terms( $id, a_term( 'Winter', 'pa_season' ), 'pa_season' );
	}

	shop_request_ends();
	open_page( $address );
	$widgets = widgets();

	expect( $widgets['prices'] )->toBe( $prices );
	expect( older_blocks() )->toBe( array_diff_key( $widgets, array( 'brands' => '' ) ) );
} )->with( array(
	'the best first'     => array( array( 's' => 'walnt chair', 'post_type' => 'product' ), '20-60' ),
	'the cheapest first' => array( array( 's' => 'walnt chair', 'post_type' => 'product', 'orderby' => 'price' ), '20-40' ),
	'in a category'      => array( array( 's' => 'walnt', 'product_cat' => 'seating' ), '20-40' ),
	'with an attribute'  => array( array( 's' => 'walnt', 'pa_season' => 'winter' ), '30-60' ),
	'a phrase'           => array( array( 's' => '"Walnut Chair"', 'post_type' => 'product' ), '20-40' ),
	'one, and both'      => array( array( 's' => '"Walnut Chair"', 'pa_season' => 'winter' ), '30-40' ),
) );

it( 'gives the browser no script of a visitor', function ( string $words ) {
	results_page( $words );
	expect( added_conditions()['search'] )->toBe( $words );
	expect( implode( "\n", wp_scripts()->get_data( 'wp-api-fetch', 'after' ) ) )->not->toContain( '<' );
} )->with( array( '</script><script>alert(1)</script>', '<!--<script>', "'+alert(1)+'", '"}+alert(1)+{"', "line\u{2028}break" ) );

it( 'adds nothing to a page without a search', function () {
	furniture();
	open_page( array( 'post_type' => 'product' ) );
	expect( added_conditions() )->toBe( array() );
	open_page( array( 's' => 'walnut' ) );
	expect( added_conditions() )->toBe( array() );
} );
