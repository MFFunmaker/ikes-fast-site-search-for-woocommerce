<?php

/**
 * The Store API finds what the shop finds, in the same order. Its pages, other conditions and numbers stay as they are.
 */

beforeEach( function () {
	empty_shop();
	wp_set_current_user( 0 );
	unset( $_SERVER['HTTP_REFERER'] );
} );

/**
 * @param array<string, mixed> $params What is in the address, or in the body of a POST request.
 */
function ask( string $route, array $params = array(), string $method = 'GET', bool $with_this_plugin = true ): WP_REST_Response {
	new_shop_request( $with_this_plugin );
	$request = new WP_REST_Request( $method, $route );

	if ( $method === 'GET' ) {
		$request->set_query_params( $params );
	} else {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $params ) );
	}

	return rest_do_request( $request );
}

/**
 * @return list<int> The products that the Store API gives for a request.
 */
function store( array $params, bool $with_this_plugin = true ): array {
	$response = ask( '/wc/store/v1/products', $params, 'GET', $with_this_plugin );
	expect( $response->get_status() )->toBe( 200 );

	return array_column( $response->get_data(), 'id' );
}

/**
 * Four chairs, which are the category "Seating", and a table that they share something with.
 *
 * @return array<string, int>
 */
function rooms(): array {
	$make = function ( string $name, string $color, string $brand, array $props ): int {
		$id = a_product( $name, $props, array( 'pa_color' => array( $color ) ) );
		wp_set_object_terms( $id, a_term( $brand, 'product_brand' ), 'product_brand' );

		return $id;
	};
	$ids  = array(
		'blue'  => $make( 'Walnut Chair', 'Blue', 'Acme', array( 'sku' => 'WCH-1', 'regular_price' => '20', 'date_created' => '2020-01-04', 'total_sales' => 5 ) ),
		'sale'  => $make( 'Walnut Chair with arms', 'Blue', 'Birchwood', array( 'sku' => 'WCH-2', 'regular_price' => '60', 'sale_price' => '30', 'date_created' => '2020-01-03', 'total_sales' => 9, 'featured' => true ) ),
		'red'   => $make( 'Chair', 'Red', 'Acme', array( 'description' => 'Made of walnut.', 'regular_price' => '40', 'date_created' => '2020-01-05', 'stock_status' => 'outofstock' ) ),
		'green' => $make( 'Walnut Chair for children', 'Green', 'Acme', array( 'regular_price' => '10', 'date_created' => '2020-01-02', 'average_rating' => '4', 'rating_counts' => array( 4 => 1 ), 'review_count' => 1 ) ),
	);

	foreach ( $ids as $id ) {
		wp_set_object_terms( $id, a_term( 'Seating', 'product_cat' ), 'product_cat' );
	}

	$ids['table'] = $make( 'Oak Table', 'Blue', 'Acme', array( 'regular_price' => '20', 'featured' => true ) );
	shop_request_ends();

	return $ids;
}

it( 'finds what the shop finds, the best first', function ( string $words ) {
	rooms();
	$found = products( $words );

	expect( $found )->not->toBe( array() );
	expect( store( array( 'search' => $words ) ) )->toBe( $found );
	expect( store( array( 'search' => " $words " ) ) )->toBe( $found );
	expect( array_column( ask( '/wc/store/products', array( 'search' => $words ) )->get_data(), 'id' ) )->toBe( $found );
} )->with( array( 'walnut chair', 'a typo' => 'walnt', 'a category' => 'seating', 'an attribute' => 'green', 'a brand' => 'birchwood', 'a code' => 'wch-2' ) );

it( 'finds a product by the code of a variation', function () {
	[ $shirt ] = a_variable_product( 'Shirt', array( 'Crimson' => array( 'sku' => 'quartz' ) ) );

	expect( store( array( 'search' => 'quartz' ) ) )->toBe( array( $shirt ) );
} );

it( 'finds a code with a backslash', function () {
	$bolt = a_product( 'Bolt', array( 'sku' => 'M8\20' ) );
	$nut  = a_product( 'Nut' );
	// WooCommerce 10.3 loses a backslash in a description.
	wp_update_post( wp_slash( array( 'ID' => $nut, 'post_content' => 'It fits M8\20.' ) ) );
	shop_request_ends();

	expect( store( array( 'search' => 'M8\20' ) ) )->toBe( array( $bolt, $nut ) );
	expect( store( array( 'search' => 'M8\20', 'min_price' => '1' ) ) )->toBe( array( $bolt, $nut ) );
	expect( store( array( 'search' => '"fits M8\20"' ) ) )->toBe( array( $nut ) );
} );

it( 'does not give away what a visitor can not find', function ( array $props, array $more = array() ) {
	$lamp    = a_product( 'Zanzibar Lamp + Shade', $props );
	$counted = array( 'calculate_price_range' => true ) + $more;

	foreach ( array( 0, wp_create_user( 'sam', 'secret' ) ) as $customer ) {
		wp_set_current_user( $customer );

		foreach ( array( 'zanzibar', '"zanzibar lamp"', '+' ) as $words ) {
			expect( store( array( 'search' => $words ) + $more ) )->toBe( array() );
			expect( ask( '/wc/store/v1/products', array( 'search' => $words ) + $more )->get_headers()['X-WP-Total'] )->toBe( 0 );
			expect( store( array( 'search' => $words, 'include' => array( $lamp ) ) + $more ) )->toBe( array() );
			expect( ask( '/wc/store/v1/products/collection-data', array( 'search' => $words ) + $counted )->get_data()['price_range']->min_price ?? null )->toBeNull();
		}
	}
} )->with( array(
	'hidden'                         => array( array( 'catalog_visibility' => 'hidden' ) ),
	'hidden, when somebody asks for' => array( array( 'catalog_visibility' => 'hidden' ), array( 'catalog_visibility' => 'hidden' ) ),
	'only for the shop pages'        => array( array( 'catalog_visibility' => 'catalog' ) ),
	'a draft'                        => array( array( 'status' => 'draft' ) ),
	'with a password'                => array( array( 'post_password' => 'secret' ) ),
) );

// The index is behind for some minutes when many products are hidden at once, and when this plugin has just been turned on.
it( 'does not give away hidden products that are still in the index', function () {
	$shown  = a_product( 'Zanzibar Lamp' );
	$hidden = a_product( 'Zanzibar Lamp', array( 'catalog_visibility' => 'hidden', 'regular_price' => '900' ) );
	index_anyway( $hidden );
	expect( products( 'zanzibar' ) )->toContain( $hidden );

	foreach ( array( array(), array( 'min_price' => '1' ), array( 'orderby' => 'price' ), array( 'catalog_visibility' => 'hidden' ) ) as $more ) {
		$response = ask( '/wc/store/v1/products', array( 'search' => 'zanzibar' ) + $more );

		expect( array_column( $response->get_data(), 'id' ) )->toBe( isset( $more['catalog_visibility'] ) ? array() : array( $shown ) );
		expect( $response->get_headers()['X-WP-Total'] )->toBe( isset( $more['catalog_visibility'] ) ? 0 : 1 );
	}

	expect( (int) ask( '/wc/store/v1/products/collection-data', array( 'search' => 'zanzibar', 'calculate_price_range' => true ) )->get_data()['price_range']->max_price )->toBe( 1000 );
} );

it( 'gives pages and totals', function () {
	rooms();
	$all  = products( 'walnut' );
	$page = function ( array $more ): array {
		$response = ask( '/wc/store/v1/products', array( 'search' => 'walnt', 'per_page' => 3 ) + $more );

		return array( array_column( $response->get_data(), 'id' ), $response->get_headers() );
	};

	[ $first, $headers ] = $page( array() );
	expect( $first )->toBe( array_slice( $all, 0, 3 ) );
	expect( $headers )->toMatchArray( array( 'X-WP-Total' => 4, 'X-WP-TotalPages' => 2 ) );
	expect( $headers['Link'] )->toContain( 'search=walnt' )->toContain( 'page=2' )->not->toContain( 'include' );

	[ $second, $headers ] = $page( array( 'page' => 2 ) );
	expect( $second )->toBe( array_slice( $all, 3 ) )->and( $headers )->toMatchArray( array( 'X-WP-Total' => 4, 'X-WP-TotalPages' => 2 ) );

	[ $beyond, $headers ] = $page( array( 'page' => 9 ) );
	expect( $beyond )->toBe( array() )->and( $headers )->toMatchArray( array( 'X-WP-Total' => 4, 'X-WP-TotalPages' => 2 ) );
	expect( $page( array( 'offset' => 1 ) )[0] )->toBe( array_slice( $all, 1 ) );
} );

it( 'keeps to the order that is asked for', function ( array $order, array $expected ) {
	$ids = rooms();

	expect( store( array( 'search' => 'walnt' ) + $order ) )->toBe( array_map( fn ( string $name ) => $ids[ $name ], $expected ) );
} )->with( array(
	'price'                  => array( array( 'orderby' => 'price', 'order' => 'asc' ), array( 'green', 'blue', 'sale', 'red' ) ),
	'price, the highest'     => array( array( 'orderby' => 'price', 'order' => 'desc' ), array( 'red', 'sale', 'blue', 'green' ) ),
	'date'                   => array( array( 'orderby' => 'date' ), array( 'red', 'blue', 'sale', 'green' ) ),
	'the oldest'             => array( array( 'order' => 'asc' ), array( 'green', 'sale', 'blue', 'red' ) ),
	'popularity'             => array( array( 'orderby' => 'popularity' ), array( 'sale', 'blue', 'green', 'red' ) ),
	'title'                  => array( array( 'orderby' => 'title', 'order' => 'asc' ), array( 'red', 'blue', 'green', 'sale' ) ),
) );

/** Conditions that a request can have. */
$conditions = array(
	'none'                   => array( array(), 4 ),
	'prices'                 => array( array( 'min_price' => '1500', 'max_price' => '3500' ), 2 ),
	'a color'                => array( array( 'attributes' => array( array( 'attribute' => 'pa_color', 'slug' => array( 'blue' ) ) ) ), 2 ),
	'two colors'             => array( array( 'attributes' => array( array( 'attribute' => 'pa_color', 'slug' => array( 'blue', 'red' ), 'operator' => 'in' ) ) ), 3 ),
	'a brand'                => array( array( 'brand' => 'acme' ), 3 ),
	'on sale'                => array( array( 'on_sale' => true ), 1 ),
	'not on sale'            => array( array( 'on_sale' => false ), 3 ),
	'sold out'               => array( array( 'stock_status' => array( 'outofstock' ) ), 1 ),
	'featured'               => array( array( 'featured' => true ), 1 ),
	'rated'                  => array( array( 'rating' => array( 4 ) ), 1 ),
	'a type'                 => array( array( 'type' => 'simple' ), 4 ),
	'before a day'           => array( array( 'before' => '2020-01-03T12:00:00' ), 2 ),
	'visible in the shop'    => array( array( 'catalog_visibility' => 'catalog' ), 4 ),
);

it( 'sorts and filters where another plugin shows sold-out products last', function () {
	$ids = rooms();

	with_sold_out_last( fn () => expect( store( array( 'search' => 'walnt', 'min_price' => '1500', 'orderby' => 'date' ) ) )->toBe( array( $ids['blue'], $ids['sale'], $ids['red'] ) ) );
} );

it( 'counts where another plugin shows sold-out products last', function () {
	rooms();
	$numbers = array( 'calculate_price_range' => true, 'calculate_stock_status_counts' => true, 'calculate_rating_counts' => true );
	$count   = fn ( array $products ) => json_decode( wp_json_encode( ask( '/wc/store/v1/products/collection-data', $products + $numbers )->get_data() ), true );

	with_sold_out_last( fn () => expect( $count( array( 'search' => 'walnt' ) ) )->toBe( $count( array( 'category' => 'seating' ) ) ) );
} );

it( 'keeps to the other conditions of a request', function ( array $condition, int $count, string $lookup_table ) {
	rooms();
	update_option( 'woocommerce_attribute_lookup_enabled', $lookup_table );
	$of_the_category = store( array( 'category' => 'seating' ) + $condition );

	expect( $of_the_category )->toHaveCount( $count );
	expect( store( array( 'search' => 'walnt' ) + $condition ) )->toEqualCanonicalizing( $of_the_category );
} )->with( $conditions )->with( array( 'with the lookup table' => 'yes', 'without it' => 'no' ) );

it( 'counts for filters as for a category with the same products', function ( array $condition, int $count, string $lookup_table ) {
	rooms();
	update_option( 'woocommerce_attribute_lookup_enabled', $lookup_table );
	$numbers = array(
		'calculate_price_range'         => true,
		'calculate_stock_status_counts' => true,
		'calculate_rating_counts'       => true,
		'calculate_attribute_counts'    => array( array( 'taxonomy' => 'pa_color', 'query_type' => 'or' ) ),
		'calculate_taxonomy_counts'     => array( 'product_brand' ),
	) + $condition;
	$count   = function ( array $products ) use ( $numbers ): array {
		$kinds = json_decode( wp_json_encode( ask( '/wc/store/v1/products/collection-data', $products + $numbers )->get_data() ), true );

		// WooCommerce gives the numbers of a kind in the order in which the database finds them. That can be any.
		foreach ( array( 'attribute_counts', 'taxonomy_counts', 'stock_status_counts' ) as $kind ) {
			sort( $kinds[ $kind ] );
		}

		return $kinds;
	};

	$of_the_category = $count( array( 'category' => 'seating' ) );
	expect( $of_the_category['attribute_counts'] )->not->toBe( array() );
	expect( $count( array( 'search' => 'walnt' ) ) )->toBe( $of_the_category );
} )->with( $conditions )->with( array( 'with the lookup table' => 'yes', 'without it' => 'no' ) );

it( 'counts for filters under both addresses of the Store API', function ( string $api ) {
	rooms();
	$numbers = ask( "$api/products/collection-data", array( 'search' => 'walnt', 'calculate_price_range' => true ) )->get_data();

	expect( (int) $numbers['price_range']->max_price )->toBe( 4000 );
} )->with( array( '/wc/store', '/wc/store/v1' ) );

// The older filter blocks tell the category of their page, and anybody can write something else into such a request.
it( 'takes no other conditions from the address than terms', function ( mixed $within ) {
	rooms();
	$count = fn ( array $more ) => ask( '/wc/store/v1/products/collection-data', array( 'search' => 'walnt', 'calculate_price_range' => true, 'calculate_rating_counts' => true ) + $more )->get_data();

	expect( $count( array( 'ikes_fast_site_search_within' => $within ) ) )->toEqual( $count( array() ) );
} )->with( array(
	'a custom field' => array( array( 'meta_key' => '_sku', 'meta_value' => 'WCH-1' ) ),
	'an author'      => array( array( 'author' => '999' ) ),
	'posts'          => array( array( 'post__in' => array( '1' ), 'p' => '1' ) ),
	'a text'         => array( 'seating' ),
) );

// WooCommerce keeps the numbers of attributes for a day, but not where WP_DEBUG is on, as it is in the tests.
it( 'counts anew when something else is found', function () {
	a_product( 'Walnut Lamp', array(), array( 'pa_color' => array( 'Blue' ) ) );
	$chair = a_product( 'Chair', array(), array( 'pa_color' => array( 'Blue' ) ) );
	$count = function (): string {
		$page = page_alone( '/?rest_route=/wc/store/v1/products/collection-data&search=walnut&calculate_attribute_counts[0][taxonomy]=pa_color', versions: array( 'WP_DEBUG' => false ) );
		return preg_match( '/"count":(\d+)/', $page['html'], $count ) ? $count[1] : $page['html'];
	};

	expect( $count() )->toBe( '1' );
	// WooCommerce doesn't notice this, so it doesn't throw its numbers away.
	update_post_meta( $chair, '_product_attributes', array( 'material' => array( 'name' => 'Material', 'value' => 'Walnut', 'is_visible' => 1 ) ) );
	shop_request_ends();
	expect( $count() )->toBe( '2' );
} );

it( 'counts anew for the next request when a product has got another name', function () {
	$stool = array_map( fn ( string $price ) => a_product( 'Walnut Chair', array( 'regular_price' => $price ) ), array( '20', '90' ) )[1];
	$count = function (): string {
		$request = new WP_REST_Request( 'GET', '/wc/store/v1/products/collection-data' );
		$request->set_query_params( array( 'search' => '"walnut chair"', 'calculate_price_range' => 'true' ) );
		$range = rest_do_request( $request )->get_data()['price_range'];

		return "$range->min_price-$range->max_price";
	};

	expect( $count() )->toBe( '2000-9000' );
	wp_update_post( array( 'ID' => $stool, 'post_title' => 'Oak Stool' ) );
	expect( $count() )->toBe( '2000-2000' );
} );

it( 'answers each of several requests for itself, and leaves other searches alone', function () {
	[ $shirt, $variations ] = a_variable_product( 'Shirt', array( 'Crimson' => array( 'sku' => 'quartz' ) ) );
	$ask                    = function ( array $params ): array {
		$request = new WP_REST_Request( 'GET', '/wc/store/v1/products' );
		$request->set_query_params( $params );

		return array_column( rest_do_request( $request )->get_data(), 'id' );
	};

	expect( $ask( array( 'search' => 'quartz' ) ) )->toBe( array( $shirt ) );
	expect( $ask( array( 'search' => 'quartz', 'type' => 'variation' ) ) )->toBe( array( $variations['Crimson'] ) );
	expect( $ask( array( 'search' => 'quartz' ) ) )->toBe( array( $shirt ) );
	expect( $ask( array( 'search' => '"quartz shirt"' ) ) )->toBe( array() );
	expect( $ask( array( 'search' => 'quartz' ) ) )->toBe( array( $shirt ) );

	foreach ( array( 'product', 'post' ) as $type ) {
		$other = new WP_Query( array( 'post_type' => $type, 'search' => 'quartz' ) );
		expect( $other->get( 'search' ) )->toBe( 'quartz' )->and( $other->get( 's' ) )->toBe( '' );
	}
} );

// For a search by WordPress another plugin may have to look up thousands of posts that nobody should find.
it( 'does not have other plugins prepare a search by WordPress that never runs', function ( string $route ) {
	rooms();
	$prepared = array();
	$prepare  = function ( array $clauses, WP_Query $query ) use ( &$prepared ): array {
		if ( $query->get( 's' ) !== '' && str_contains( $clauses['where'], ' LIKE ' ) ) {
			$prepared[] = $query->get( 's' );
		}

		return $clauses;
	};
	$prepared_for = function ( string $words ) use ( &$prepared, $prepare, $route ): array {
		$prepared = array();
		with_filter( 'posts_clauses_request', $prepare, fn () => ask( $route, array( 'search' => $words, 'calculate_price_range' => true ) ), PHP_INT_MAX );

		return $prepared;
	};

	expect( $prepared_for( 'walnut chair' ) )->toBe( array() )->and( $prepared_for( '"walnut chair"' ) )->toBe( array( '"walnut chair"' ) );
} )->with( array( 'products' => '/wc/store/v1/products', 'numbers' => '/wc/store/v1/products/collection-data' ) );

it( 'answers a request also when another one is asked within it', function () {
	$ids    = rooms();
	$others = array();
	$ask    = function ( string $words, int $min_price ): array {
		$request = new WP_REST_Request( 'GET', '/wc/store/v1/products' );
		$request->set_query_params( array( 'search' => $words, 'min_price' => (string) $min_price ) );

		return array_column( rest_do_request( $request )->get_data(), 'id' );
	};
	$within = function ( mixed $args ) use ( $ask, &$others ) {
		if ( ! $others ) {
			$others = array( new WP_Query( array( 'post_type' => 'post', 'search' => 'walnt' ) ) );
			$others = array( $others[0]->get( 'search' ), $ask( 'oak', 1000 ), $ask( 'walnt', 3500 ) );
		}

		return $args;
	};

	// WooCommerce asks for this while it makes its query.
	$found = with_filter( 'woocommerce_get_catalog_ordering_args', $within, fn () => $ask( 'walnt', 2500 ) );

	expect( $others )->toBe( array( 'walnt', array( $ids['table'] ), array( $ids['red'] ) ) );
	expect( $found )->toEqualCanonicalizing( array( $ids['sale'], $ids['red'] ) );
} );

it( 'gives only what is asked for among the products that it finds', function () {
	$ids = rooms();

	expect( store( array( 'search' => 'walnt', 'include' => array( $ids['table'], $ids['red'] ) ) ) )->toBe( array( $ids['red'] ) );
	expect( store( array( 'search' => 'walnt', 'include' => array( $ids['table'] ) ) ) )->toBe( array() );
	expect( store( array( 'search' => 'walnt', 'exclude' => array( $ids['red'], $ids['blue'] ) ) ) )->toEqualCanonicalizing( array( $ids['sale'], $ids['green'] ) );
} );

it( 'gives the products that are asked for in the order of the request', function () {
	$ids    = rooms();
	$wanted = array( $ids['green'], $ids['blue'], $ids['table'], $ids['red'], $ids['sale'] );
	$found  = array_values( array_diff( $wanted, array( $ids['table'] ) ) );

	expect( store( array( 'search' => 'walnt', 'include' => $wanted, 'orderby' => 'include' ) ) )->toBe( $found );
	expect( store( array( 'search' => 'walnt', 'include' => array_reverse( $wanted ), 'orderby' => 'include' ) ) )->toBe( array_reverse( $found ) );
	expect( store( array( 'search' => 'oak', 'include' => array( $ids['blue'] ), 'orderby' => 'include' ) ) )->toBe( array() );
} );

it( 'gives only related products among those that it finds', function () {
	$ids = rooms();

	expect( store( array( 'search' => 'walnt', 'related' => $ids['blue'] ) ) )->toEqualCanonicalizing( array( $ids['sale'], $ids['red'], $ids['green'] ) );
	expect( store( array( 'search' => 'birchwood', 'related' => $ids['blue'] ) ) )->toBe( array( $ids['sale'] ) );
	expect( store( array( 'search' => 'oak', 'related' => $ids['blue'] ) ) )->toBe( array() );
} )->skip( version_compare( WC_VERSION, '10.7', '<' ), 'WooCommerce has this since 10.7.' );

/**
 * As many walnut chairs as are enough for a page, the first of which costs more, and another chair for the same price.
 */
function many_chairs(): void {
	foreach ( range( 1, 30 ) as $number ) {
		a_product( "Walnut Chair $number", array( 'regular_price' => $number === 1 ? '99' : '10' ) );
	}

	a_product( 'Garden Chair', array( 'regular_price' => '99' ) );
}

it( 'does not add products because of a filter', function () {
	many_chairs();

	expect( store( array( 'search' => 'walnut chair', 'per_page' => 100 ) ) )->toHaveCount( 30 );
	expect( store( array( 'search' => 'walnut chair', 'min_price' => '9000' ) ) )->toHaveCount( 1 );
	expect( (int) ask( '/wc/store/v1/products/collection-data', array( 'search' => 'walnut chair', 'calculate_price_range' => true ) )->get_data()['price_range']->min_price )->toBe( 1000 );
} );

it( 'does not have WordPress search as well', function () {
	rooms();
	$slow = 0;

	with_filter(
		'query',
		function ( string $sql ) use ( &$slow ) {
			$slow += (int) preg_match( '/post_title LIKE/', $sql );
			return $sql;
		},
		function () {
			expect( store( array( 'search' => 'walnt' ) ) )->toHaveCount( 4 );
			expect( store( array( 'search' => 'walnt', 'min_price' => '1500' ) ) )->toHaveCount( 3 );
			ask( '/wc/store/v1/products/collection-data', array( 'search' => 'walnt', 'calculate_price_range' => true ) );
		}
	);
	expect( $slow )->toBe( 0 );
} );

// Such as one that limits how often somebody may ask.
it( 'does not search for a request that another plugin refuses', function () {
	rooms();
	$searches = 0;
	$count    = function ( bool $answers ) use ( &$searches ) {
		++$searches;
		return $answers;
	};
	$ask      = fn () => with_filter( 'ikes_fast_site_search_answers', $count, fn () => ask( '/wc/store/v1/products', array( 'search' => 'walnt', 'min_price' => '1500' ) )->get_status() );

	expect( $ask() )->toBe( 200 );
	expect( $searches )->toBeGreaterThan( 0 );

	$searches = 0;
	expect( with_filter( 'rest_request_before_callbacks', fn () => new WP_Error( 'too_often', 'Too often.', array( 'status' => 429 ) ), $ask, 1 ) )->toBe( 429 );
	expect( $searches )->toBe( 0 );
} );

// The database would look up each product in the whole list. For a search that finds 100,000 products that takes 17 seconds.
it( 'does not have the products sorted by a list of all that were found', function ( string $words ) {
	rooms();
	$lists = 0;

	with_filter(
		'query',
		function ( string $sql ) use ( &$lists ) {
			$lists += (int) preg_match( '/FIELD\(\s*[\w.]+\s*,\s*\d+\s*,\s*\d/', $sql );
			return $sql;
		},
		fn () => expect( store( array( 'search' => $words, 'min_price' => '1', 'per_page' => 1 ) ) )->toHaveCount( 1 )
	);
	expect( $lists )->toBe( 0 );
} )->with( array( 'words' => 'walnt', 'a phrase' => '"walnut chair"' ) );

it( 'filters a search that finds very many products without taking much memory', function ( array $params ) {
	$ids  = rooms();
	$look = fn () => expect( store( $params + array( 'min_price' => '2500' ) ) )->toEqualCanonicalizing( array( $ids['sale'], $ids['red'] ) );
	$look();

	expect( memory_with_very_many_found( $look ) )->toBeLessThan( 60 );
} )->with( array(
	'the best first'           => array( array( 'search' => 'walnut chair' ) ),
	'by price'                 => array( array( 'search' => 'walnut chair', 'orderby' => 'price' ) ),
	'without a word'           => array( array( 'search' => 'chair -children' ) ),
	'without a word, by price' => array( array( 'search' => 'chair -children', 'orderby' => 'price' ) ),
) );

// Such as WP Engine, for statements with more than 16,384 bytes.
it( 'filters and counts very many products where the host throws long statements away', function ( string $words ) {
	$chairs = array_map( fn ( int $number ) => a_product( 'Walnut Chair', array( 'regular_price' => $number > 7 ? '30' : '20' ) ), range( 1, 14 ) );

	// So many that one list of them is not too long for a statement, but two are.
	foreach ( array_slice( $chairs, 0, 7 ) as $chair ) {
		wp_set_object_terms( $chair, a_term( 'Seating', 'product_cat' ), 'product_cat' );
	}

	copy_products( $chairs, 8 );
	$total  = fn ( array $more ) => (int) ask( '/wc/store/v1/products', array( 'search' => $words ) + $more )->get_headers()['X-WP-Total'];
	$prices = function ( array $more ) use ( $words ): string {
		$range = ask( '/wc/store/v1/products/collection-data', array( 'search' => $words, 'calculate_price_range' => true ) + $more )->get_data()['price_range'];
		return "$range->min_price-$range->max_price";
	};

	[ , $thrown_away ] = without_long_selects(
		function () use ( $total, $prices ) {
			expect( $total( array() ) )->toBe( 3584 )
				->and( $total( array( 'min_price' => '2500' ) ) )->toBe( 1792 )
				->and( $total( array( 'min_price' => '2500', 'orderby' => 'price' ) ) )->toBe( 1792 );
			expect( $total( array( 'min_price' => '1000', 'per_page' => 100, 'page' => 30 ) ) )->toBe( 3584 )
				->and( $total( array( 'min_price' => '1000', 'per_page' => 100, 'page' => 30, 'orderby' => 'price' ) ) )->toBe( 3584 );
			expect( $prices( array() ) )->toBe( '2000-3000' )
				->and( with_sold_out_last( fn () => $prices( array() ) ) )->toBe( '2000-3000' )
				->and( $prices( array( 'ikes_fast_site_search_within' => array( 'product_cat' => 'seating' ) ) ) )->toBe( '2000-2000' );
		}
	);

	expect( $thrown_away )->toBe( array() );
} )->with( array( 'words' => 'walnut chair', 'a phrase' => '"walnut chair"' ) );

it( 'counts the products with some of the words as well where the host throws long statements away', function () {
	copy_products( array( a_product( 'Walnut Shelf', array( 'regular_price' => '10' ) ), a_product( 'Garden Chair', array( 'regular_price' => '90' ) ) ), 9 );
	a_product( 'Walnut Chair', array( 'regular_price' => '20' ) );

	[ , $thrown_away ] = without_long_selects(
		function () {
			expect( ask( '/wc/store/v1/products', array( 'search' => 'walnut chair' ) )->get_headers()['X-WP-Total'] )->toEqual( 1025 );
			$range = ask( '/wc/store/v1/products/collection-data', array( 'search' => 'walnut chair', 'calculate_price_range' => true ) )->get_data()['price_range'];
			expect( "$range->min_price-$range->max_price" )->toBe( '1000-9000' );
		}
	);

	expect( $thrown_away )->toBe( array() );
} );

it( 'gives only what is asked for among very many products where the host throws long statements away', function () {
	$first = a_product( 'Walnut Chair' );
	copy_products( array( $first ), 12 );
	$params = array( 'search' => 'walnut', 'include' => array( $first + 7, $first + 2, $first + 5 ), 'exclude' => array( $first + 2 ), 'orderby' => 'include' );

	[ $found, $thrown_away ] = without_long_selects( fn () => store( $params ) );

	expect( $found )->toBe( array( $first + 7, $first + 5 ) )->and( $thrown_away )->toBe( array() );
} );

it( 'finds sold-out products only where the shop shows them', function () {
	$ids = rooms();
	update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );

	expect( store( array( 'search' => 'walnt' ) ) )->toHaveCount( 3 )->not->toContain( $ids['red'] );
	expect( store( array( 'search' => 'walnt', 'min_price' => '1' ) ) )->toHaveCount( 3 )->not->toContain( $ids['red'] );
	expect( store( array( 'search' => 'walnt', 'stock_status' => array( 'outofstock' ) ) ) )->toBe( array( $ids['red'] ) );
} );

// The sold-out ones don't count as enough, so the shelf with only one of the words is found too.
it( 'finds what the shop finds where most products are sold out and hidden', function () {
	foreach ( range( 1, 30 ) as $number ) {
		a_product( "Walnut Chair $number", array( 'stock_status' => 'outofstock' ) );
	}

	$ids = array( a_product( 'Walnut Chair' ), a_product( 'Walnut Shelf' ) );
	update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );

	expect( array_map( intval( ... ), wp_list_pluck( results_page( 'walnut chair' )->posts, 'ID' ) ) )->toBe( $ids );
	expect( store( array( 'search' => 'walnut chair' ) ) )->toBe( $ids );
	expect( store( array( 'search' => 'walnut chair', 'min_price' => '1' ) ) )->toBe( $ids );
} );

it( 'leaves to WooCommerce what is not in the index', function ( array $params, bool $answers = true ) {
	rooms();
	a_variable_product( 'Shirt', array( 'Crimson' => array( 'sku' => 'quartz' ) ) );

	with_filter( 'ikes_fast_site_search_answers', fn ( bool $is_answered ) => $is_answered && $answers, function () use ( $params ) {
		$with    = ask( '/wc/store/v1/products', $params );
		$without = ask( '/wc/store/v1/products', $params, with_this_plugin: false );

		expect( $without->get_data() )->not->toBe( array() );
		expect( array_column( $with->get_data(), 'id' ) )->toBe( array_column( $without->get_data(), 'id' ) );
		expect( $with->get_headers() )->toBe( $without->get_headers() );
	} );
} )->with( array(
	'variations'                      => array( array( 'type' => 'variation', 'search' => 'quartz' ) ),
	'a code'                          => array( array( 'sku' => 'quartz' ) ),
	'a code and words'                => array( array( 'sku' => 'quartz', 'search' => 'shirt' ) ),
	'a slug and words'                => array( array( 'slug' => 'shirt-crimson', 'search' => 'shirt' ) ),
	'no words'                        => array( array( 'min_price' => '1500' ) ),
	'only a space'                    => array( array( 'search' => ' ' ) ),
	'where it is turned off'          => array( array( 'search' => 'wch-1' ), false ),
	'where it is off, with a filter'  => array( array( 'search' => 'walnut', 'min_price' => '1500' ), false ),
) );

// The index can't answer these. On the pages of the shop, WordPress does.
it( 'finds what the shop finds for a phrase, and without a word', function ( string $words, int $count ) {
	rooms();
	a_product( 'Walnut Chair', array( 'catalog_visibility' => 'hidden' ) );
	a_product( 'Walnut Chair', array( 'post_password' => 'secret' ) );
	$found = array_map( intval( ... ), wp_list_pluck( results_page( $words )->posts, 'ID' ) );

	expect( $found )->toHaveCount( $count );
	expect( store( array( 'search' => $words ) ) )->toBe( $found );
	expect( store( array( 'search' => $words, 'per_page' => 1, 'page' => 2 ) ) )->toBe( array_slice( $found, 1, 1 ) );
	expect( store( array( 'search' => $words, 'min_price' => '99900' ) ) )->toBe( array() );
	expect( store( array( 'search' => $words, 'orderby' => 'price', 'order' => 'asc' ) ) )->toEqualCanonicalizing( $found );
	expect( array_sum( array_column( (array) ask( '/wc/store/v1/products/collection-data', array( 'search' => $words, 'calculate_stock_status_counts' => true ) )->get_data()['stock_status_counts'], 'count' ) ) )->toBe( $count );
} )->with( array(
	'a phrase'       => array( '"walnut chair"', 3 ),
	'without a word' => array( 'chair -arms', 3 ),
) );

it( 'finds all products without a word when nothing else is typed', function ( string $words ) {
	$ids = rooms();
	unset( $ids['sale'] );

	expect( store( array( 'search' => $words ) ) )->toEqualCanonicalizing( array_values( $ids ) );
	expect( store( array( 'search' => $words, 'min_price' => '3500' ) ) )->not->toBe( array() );
} )->with( array(
	'one'                                 => '-arms',
	'several'                             => '-arms -zanzibar',
	'with a word that nobody searches by' => 'the -arms',
) );

it( 'finds nothing for a text that is too long to search for', function ( string $words ) {
	rooms();

	expect( store( array( 'search' => $words ) ) )->toBe( array() );
	expect( ask( '/wc/store/v1/products/collection-data', array( 'search' => $words, 'calculate_price_range' => true ) )->get_data()['price_range']->max_price ?? null )->toBeNull();
} )->with( array(
	'many words'                                 => trim( str_repeat( 'walnut ', 300 ) ),
	'many signs that WordPress adds a slash to' => 'walnut ' . str_repeat( "'", 900 ),
) );

it( 'counts as WooCommerce does where Fast Site Search does not answer', function () {
	rooms();
	$count = fn ( bool $with ) => ask( '/wc/store/v1/products/collection-data', array( 'search' => 'walnut', 'calculate_price_range' => true ), with_this_plugin: $with )->get_data();

	with_filter( 'ikes_fast_site_search_answers', '__return_false', fn () => expect( $count( true ) )->toEqual( $count( false ) ) );
} );

/**
 * What an AI agent gets from the shop's catalog.
 *
 * @return array{list<int>, array<string, mixed>} The products, and what it says about pages.
 */
function agent( array $body ): array {
	update_option( 'woocommerce_feature_ucp_enabled', 'yes' );
	// The routes are made with the server.
	$GLOBALS['wp_rest_server'] = null;
	$data                      = ask( '/wc/ucp/v1/catalog/search', $body, 'POST' )->get_data();

	return array( array_map( fn ( array $product ) => (int) preg_replace( '/\D/', '', $product['id'] ), $data['products'] ), $data['pagination'] );
}

it( 'searches for AI agents', function () {
	$ids   = rooms();
	$found = products( 'walnut chair' );

	expect( agent( array( 'query' => 'walnt chair' ) )[0] )->toBe( $found );
	expect( agent( array( 'query' => 'walnt chair', 'filters' => array( 'price' => array( 'min' => 1500, 'max' => 3500 ) ) ) )[0] )->toEqualCanonicalizing( array( $ids['blue'], $ids['sale'] ) );
	expect( agent( array( 'query' => 'walnt chair', 'filters' => array( 'categories' => array( 'seating' ) ) ) )[0] )->toBe( $found );

	[ $first, $pages ] = agent( array( 'query' => 'walnt chair', 'pagination' => array( 'limit' => 3 ) ) );
	expect( $first )->toBe( array_slice( $found, 0, 3 ) )->and( $pages['has_next_page'] )->toBeTrue();
	[ $second, $pages ] = agent( array( 'query' => 'walnt chair', 'pagination' => array( 'limit' => 3, 'cursor' => $pages['cursor'] ) ) );
	expect( $second )->toBe( array_slice( $found, 3 ) )->and( $pages['has_next_page'] )->toBeFalse();

	expect( agent( array( 'query' => 'voucher' ) )[0] )->toBe( array() );
	a_product( 'Voucher', array( 'catalog_visibility' => 'hidden' ) );
	expect( agent( array( 'query' => 'voucher' ) )[0] )->toBe( array() );
} )->skip( version_compare( WC_VERSION, '11.3', '<' ), 'WooCommerce has this since 11.3.' );

it( 'does not add products because of the filter of an AI agent', function () {
	many_chairs();
	$first = products( 'walnut chair 1' )[0];

	expect( agent( array( 'query' => 'walnut chair', 'filters' => array( 'price' => array( 'min' => 9000 ) ) ) )[0] )->toBe( array( $first ) );
} )->skip( version_compare( WC_VERSION, '11.3', '<' ), 'WooCommerce has this since 11.3.' );

it( 'lets those who manage the shop find hidden products', function ( string $route, array $params ) {
	$voucher = a_product( 'Voucher', array( 'catalog_visibility' => 'hidden' ) );
	wp_set_current_user( 1 );

	expect( array_column( ask( $route, array( 'search' => 'voucher' ) + $params )->get_data(), 'id' ) )->toBe( array( $voucher ) );
} )->with( array(
	'in an app'                        => array( '/wc/v3/products', array() ),
	'in an app that asks for a status' => array( '/wc/v3/products', array( 'status' => 'publish' ) ),
	'in an older app'                  => array( '/wc/v2/products', array( 'status' => 'publish' ) ),
	'in the oldest app'                => array( '/wc/v1/products', array( 'status' => 'publish' ) ),
) );

it( 'lets the AI assistant of an owner find hidden products', function () {
	$voucher = a_product( 'Voucher', array( 'catalog_visibility' => 'hidden' ) );
	wp_set_current_user( 1 );
	$answer = wp_get_ability( 'woocommerce/products-query' )->execute( array( 'search' => 'voucher', 'status' => 'publish' ) );

	expect( array_column( $answer['products'], 'id' ) )->toBe( array( $voucher ) );
} )->skip( version_compare( WC_VERSION, '10.9', '<' ), 'WooCommerce has this since 10.9.' );

it( 'lets editors find hidden products in the block editor', function () {
	$voucher = a_product( 'Voucher', array( 'catalog_visibility' => 'hidden' ) );
	expect( store( array( 'search' => 'voucher' ) ) )->toBe( array() );

	wp_set_current_user( 1 );
	$_SERVER['HTTP_REFERER'] = admin_url( 'post.php?post=1&action=edit' );
	// Fast Site Search treats Ajax requests and those to the REST API alike, and the tests can't be one of the latter.
	with_filter( 'wp_doing_ajax', '__return_true', fn () => expect( store( array( 'search' => 'voucher' ) ) )->toBe( array( $voucher ) ) );
} );
