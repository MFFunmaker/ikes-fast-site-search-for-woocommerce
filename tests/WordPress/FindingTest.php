<?php

/**
 * What a visitor of a shop finds, and what nobody may find.
 */

beforeEach( fn () => empty_shop() );

it( 'finds a product by what the core does not know of', function ( string $words ) {
	a_product( 'Oak Chair' );
	[ $shirt ] = a_variable_product(
		'Trail Shirt',
		array(
			'Crimson' => array( 'sku' => 'TRS-CRM-S', 'global_unique_id' => '4006381333931', 'description' => 'Embroidered by a sailor.' ),
			'Teal'    => array( 'sku' => 'TRS-TEA-M' ),
		)
	);

	expect( products( $words ) )->toBe( array( $shirt ) );
} )->with( array( 'TRS-CRM-S', 'trs-tea-m', '4006381333931', 'embroidered', 'crimson', 'teal shirt' ) );

it( 'finds a product by its barcode, attributes and reviews', function ( string $words ) {
	a_product( 'Oak Chair' );
	$layer = a_product( 'Base Layer', array( 'global_unique_id' => '0012345678905' ), array( 'Material' => array( 'Merino wool', 'Nylon' ), 'Machine washable' => array( 'Yes' ), 'pa_season' => array( 'Winter' ) ) );
	a_review( $layer, 'Kept me warm on a glacier.' );

	expect( products( $words ) )->toBe( array( $layer ) );
} )->with( array( '0012345678905', 'merino', 'nylon', 'washable', 'winter', 'glacier', 'warm merino layer' ) );

// WordPress's own REST API and imports add reviews as comments. WooCommerce shows and counts those too.
it( 'finds a product by a review that is a comment', function () {
	$lamp = a_product( 'Lamp' );
	a_review( $lamp, 'It stood on a glacier.', array( 'comment_type' => 'comment' ) );

	expect( products( 'glacier' ) )->toBe( array( $lamp ) );
} );

/**
 * Something of another plugin that does what it does as soon as PHP makes it out of a text.
 */
final class Something_That_Acts {
	public static int $times = 0;

	public function __wakeup(): void {
		++self::$times;
	}
}

it( 'makes no objects out of what an import has written as attributes', function ( string $written, array $found ) {
	$lamp = a_product( 'Lamp', array(), array( 'Material' => array( 'Brass' ) ) );
	$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->postmeta, array( 'meta_value' => $written ), array( 'post_id' => $lamp, 'meta_key' => '_product_attributes' ) );
	Something_That_Acts::$times = 0;

	do_action( 'ikes_fast_site_search_reindex', $lamp );
	shop_request_ends();

	expect( Something_That_Acts::$times )->toBe( 0 )
		->and( products( 'quartz' ) )->toBe( $found ? array( $lamp ) : array() )
		->and( products( 'lamp' ) )->toBe( array( $lamp ) )
		->and( index()->failures )->toBe( array() );
} )->with( function () {
	$stone = array( 'name' => 'Stone', 'value' => 'Quartz', 'is_visible' => 1, 'is_variation' => 0, 'is_taxonomy' => 0 );

	return array(
		'an object'                       => array( serialize( new Something_That_Acts() ), array() ),
		'an object among the attributes'  => array( serialize( array( 'odd' => new Something_That_Acts(), 'stone' => $stone ) ), array( 'quartz' ) ),
		'an object in an attribute'       => array( serialize( array( 'odd' => array( 'value' => new Something_That_Acts() ) + $stone, 'stone' => $stone ) ), array( 'quartz' ) ),
		'an object as the name of one'    => array( serialize( array( 'odd' => array( 'name' => new Something_That_Acts() ) + $stone, 'stone' => $stone ) ), array( 'quartz' ) ),
		'data that is cut off'            => array( substr( serialize( array( 'stone' => $stone ) ), 0, 60 ), array() ),
		'a text'                          => array( 'Quartz', array() ),
		'data with spaces around it'      => array( ' ' . serialize( array( 'stone' => $stone ) ) . "\n", array( 'quartz' ) ),
	);
} );

// Before WooCommerce 11.4, an import registers the attributes that it makes as if they had pages.
it( 'finds the values of an attribute without pages, however it is registered', function () {
	register_taxonomy( 'pa_color', 'product' );
	$lamp = a_product( 'Lamp', array(), array( 'pa_color' => array( 'Crimson' ) ) );
	background_work();

	expect( products( 'crimson' ) )->toBe( array( $lamp ) );
} );

it( 'does not find what a visitor can not see', function ( Closure $make ) {
	$make();
	expect( products( 'zanzibar' ) )->toBe( array() );

	// Also not when the products are read again for something else.
	do_action( 'ikes_fast_site_search_reindex', get_posts( array( 'post_type' => 'product', 'post_status' => 'any', 'fields' => 'ids' ) ) );
	shop_request_ends();
	expect( products( 'zanzibar' ) )->toBe( array() );
	expect( found( 'zanzibar', array( 'post_type' => 'any' ) ) )->toBe( array() );
} )->with( array(
	'a hidden product'                     => fn () => a_product( 'Zanzibar Lamp', array( 'catalog_visibility' => 'hidden' ) ),
	'a product only for the shop pages'    => fn () => a_product( 'Zanzibar Lamp', array( 'catalog_visibility' => 'catalog' ) ),
	'a draft'                              => fn () => a_product( 'Zanzibar Lamp', array( 'status' => 'draft' ) ),
	'a product with a password'            => fn () => a_product( 'Zanzibar Lamp', array( 'post_password' => 'secret' ) ),
	'a variation that is turned off'       => fn () => a_variable_product( 'Lamp', array( 'Red' => array( 'sku' => 'zanzibar', 'status' => 'private' ), 'Blue' => array() ) ),
	'a variation without a price'          => fn () => a_variable_product( 'Lamp', array( 'Red' => array( 'sku' => 'zanzibar', 'regular_price' => '' ), 'Blue' => array() ) ),
	'a review that nobody has approved'    => fn () => a_review( a_product( 'Lamp' ), 'Zanzibar', array( 'comment_approved' => 0 ) ),
	'spam'                                 => fn () => a_review( a_product( 'Lamp' ), 'Zanzibar', array( 'comment_approved' => 'spam' ) ),
	'a review of a product without them'   => fn () => a_review( a_product( 'Lamp', array( 'reviews_allowed' => false ) ), 'Zanzibar' ),
	'an answer to a review'                => fn () => a_review( $lamp = a_product( 'Lamp' ), 'Zanzibar', array( 'comment_parent' => a_review( $lamp, 'Fine.' ) ) ),
	'a note about a product'               => fn () => a_review( a_product( 'Lamp' ), 'Zanzibar', array( 'comment_type' => 'note' ) ),
	'the name of a reviewer'               => fn () => a_review( a_product( 'Lamp' ), 'Fine.', array( 'comment_author' => 'Zanzibar' ) ),
	'the address of a link in a review'    => fn () => a_review( a_product( 'Lamp' ), 'As <a href="https://example.test/zanzibar">here</a>.' ),
	'the code of a description'            => fn () => a_variable_product( 'Lamp', array( 'Red' => array( 'description' => '<p class="zanzibar">Fine.</p><!-- zanzibar -->' ) ) ),
	'an attribute that is not shown'       => fn () => a_product( 'Lamp', array(), array( hidden_attribute( 'Supplier', array( 'Zanzibar' ) ) ) ),
	'an attribute with terms, not shown'   => fn () => a_product( 'Lamp', array(), array( hidden_attribute( 'pa_color', array( 'Zanzibar' ) ) ) ),
	'one that only another product shows'  => fn () => array( a_product( 'Lamp', array(), array( hidden_attribute( 'pa_color', array( 'Zanzibar' ) ) ) ), a_product( 'Chair', array(), array( 'pa_color' => array( 'Red' ) ) ) ),
) );

function hidden_attribute( string $name, array $values ): WC_Product_Attribute {
	[ $attribute ] = attributes( array( $name => $values ) );
	$attribute->set_visible( false );

	return $attribute;
}

it( 'gives the owner a name and a usual weight for each place that it adds', function () {
	$places = array_map( fn ( array $field ) => $field['label']() . ": $field[weight]", apply_filters( 'ikes_fast_site_search_added_fields', array() ) );
	$ours   = array_filter( $places, fn ( string $name ) => str_starts_with( $name, 'product_' ), ARRAY_FILTER_USE_KEY );

	expect( $ours )->toBe( array(
		'product_variation_codes'        => 'Codes of variations (SKU): 5',
		'product_barcodes'               => 'Barcodes (GTIN, UPC, EAN, ISBN): 5',
		'product_attributes'             => 'Product attributes: 3',
		'product_variation_descriptions' => 'Descriptions of variations: 1',
		'product_reviews'                => 'Product reviews: 1',
	) );
} );

it( 'shows products with a word in an attribute before those that have it in a review', function () {
	$attribute = a_product( 'Lamp', array(), array( 'Material' => array( 'Quartz' ) ) );
	$review    = a_product( 'Lamp' );
	a_review( $review, 'Quartz.' );

	expect( products( 'quartz' ) )->toBe( array( $attribute, $review ) );
} );

it( 'shows products with a word in their name before those that have it in a code', function () {
	$bag = a_variable_product( 'Down sleeping bag for cold nights', array( 'Red' => array( 'sku' => 'DWN-201' ) ) )[0];
	// The codes of many variations add up.
	$pad = a_variable_product( 'Sleeping pad', array_combine( array_map( fn ( int $i ) => "Color $i", range( 1, 24 ) ), array_map( fn ( int $i ) => array( 'sku' => "BAG-104-C$i" ), range( 1, 24 ) ) ) )[0];
	a_review( $pad, 'Goes under any sleeping bag.' );

	expect( products( 'sleeping bag' ) )->toBe( array( $bag, $pad ) )
		->and( products( 'bag' ) )->toBe( array( $bag, $pad ) )
		->and( products( 'bag-104' ) )->toBe( array( $pad, $bag ) )
		->and( products( '104' ) )->toBe( array( $pad ) );
} );

it( 'forgets reviews when the shop turns them off', function () {
	$lamp = a_product( 'Lamp' );
	a_review( $lamp, 'It stood on a glacier.' );
	expect( products( 'glacier' ) )->toBe( array( $lamp ) );

	update_option( 'woocommerce_enable_reviews', 'no' );
	new_shop_request();
	hourly_check();
	expect( products( 'glacier' ) )->toBe( array() )->and( products( 'lamp' ) )->toBe( array( $lamp ) );
	expect( apply_filters( 'ikes_fast_site_search_added_fields', array() ) )->not->toHaveKey( 'product_reviews' );
} );

it( 'finds a product that is only for searches', function () {
	$lamp = a_product( 'Clearance Lamp', array( 'catalog_visibility' => 'search' ) );

	expect( products( 'clearance' ) )->toBe( array( $lamp ) );
} );

it( 'does not index prices and stock numbers', function () {
	a_product( 'Lamp', array( 'regular_price' => '7391', 'manage_stock' => true, 'stock_quantity' => 8642 ) );

	expect( products( '7391' ) )->toBe( array() )->and( products( '8642' ) )->toBe( array() );
} );

it( 'shows the product with exactly this code first', function () {
	$ids = array();

	foreach ( array( 'WCB-10', 'WCB-100', 'WCB-1000', 'WCB-1001', '00042', '42', 'AB 1234 C', 'AB 1234', '12.500.7', '12.500', 'x.55-A', 'X.55' ) as $code ) {
		$ids[ $code ] = a_variable_product( 'Bracket', array( 'Red' => array( 'sku' => "V-$code" ), 'Blue' => array( 'sku' => $code ), 'Green' => array( 'sku' => "$code-G" ) ) )[0];
	}

	$typed = array( 'WCB-10' => 'WCB-10', 'wcb-100' => 'WCB-100', 'wcb100' => 'WCB-100', 'WCB-1000' => 'WCB-1000', '00042' => '00042', '42' => '42', 'ab 1234 c' => 'AB 1234 C', '12.500.7' => '12.500.7', 'x.55-a' => 'x.55-A' );
	$first = array_map( fn ( int|string $words ) => array_search( products( (string) $words )[0] ?? null, $ids, true ), array_combine( array_keys( $typed ), array_keys( $typed ) ) );

	expect( array_map( strval( ... ), $first ) )->toBe( $typed );
} );

// Spare parts have the code of the machine in their names, and at the start of their own codes.
it( 'shows the product with exactly this code before those that are named after it', function ( Closure $make, string $typed ) {
	$code    = strtoupper( $typed );
	$machine = $make( $code );
	$parts   = array_map( fn ( string $part ) => a_product( "$part for $code", array( 'sku' => "$code-$part" ) ), array( 'Filter', 'Hose', 'Brush', 'Belt' ) );
	$all     = array( $machine, ...array_reverse( $parts ) );

	expect( products( $typed ) )->toBe( $all );
	expect( found( $typed, array( 'post_type' => 'any' ) ) )->toBe( $all );
	expect( products( $typed, array( 'orderby' => 'title', 'order' => 'ASC' ) )[0] )->toBe( $parts[3] );

	with_filter( 'loop_shop_per_page', fn () => 2, function () use ( $typed, $all ) {
		$page = fn ( int $number ) => array_map( intval( ... ), wp_list_pluck( results_page( $typed, array( 'paged' => (string) $number ) )->posts, 'ID' ) );

		expect( array( ...$page( 1 ), ...$page( 2 ), ...$page( 3 ) ) )->toBe( $all );
		expect( $GLOBALS['wp_query']->found_posts )->toBe( 5 );
	} );
} )->with( array(
	'its own code'             => fn ( string $code ) => a_product( 'Floor Polisher', array( 'sku' => $code ) ),
	'its own, without a price' => fn ( string $code ) => a_product( 'Floor Polisher', array( 'sku' => $code, 'regular_price' => '' ) ),
	'its own, below another'   => function ( string $code ) {
		$id = a_product( 'Floor Polisher', array( 'sku' => $code ) );
		wp_update_post( array( 'ID' => $id, 'post_parent' => a_product( 'Everything for floors' ) ) );
		shop_request_ends();

		return $id;
	},
	'the code of a variation'  => fn ( string $code ) => a_variable_product( 'Floor Polisher', array( 'Red' => array( 'sku' => $code ), 'Blue' => array() ) )[0],
	'of a variation for free'  => fn ( string $code ) => a_variable_product( 'Floor Polisher', array( 'Red' => array( 'sku' => $code, 'regular_price' => '0' ), 'Blue' => array() ) )[0],
) )->with( array( 'PKR 450-A', 'pkr 450-a', 'only letters' => 'pkrda' ) );

it( 'shows the product with exactly this code first where another plugin changes the order of every search', function ( Closure $change ) {
	$machine = a_product( 'Floor Polisher', array( 'sku' => 'XK-900' ) );
	$filter  = a_product( 'Filter for XK-900' );

	$change( fn () => expect( products( 'XK-900' ) )->toBe( array( $machine, $filter ) ) );
} )->with( array(
	'it sets one'         => fn ( Closure $work ) => with_filter( 'pre_get_posts', fn ( WP_Query $query ) => $query->get( 's' ) === '' ? null : $query->set( 'orderby', 'relevance' ), $work ),
	'it adds to each one' => with_sold_out_last( ... ),
) );

it( 'leaves the order alone where nobody looks for a code', function ( Closure $make, string $words, string $type ) {
	$first = $make();

	expect( found( $words, array( 'post_type' => $type ) )[0] )->toBe( $first );
} )->with( array(
	'a search for posts, not products' => array( function () {
		a_product( 'Chair', array( 'sku' => 'XK-900' ) );
		$best = a_post( 'XK-900 XK-900', '', array( 'post_date' => '2019-01-01 00:00:00' ) );
		a_post( 'Something that has nothing much to do with it, but comes with an XK-900', '', array( 'post_date' => '2020-01-01 00:00:00' ) );

		return $best;
	}, 'XK-900', 'post' ),
	'only a space'                     => array( function () {
		a_product( 'Old Lamp without a code', array( 'date_created' => '2019-01-01 00:00:00' ) );

		return a_product( 'New Lamp without a code' );
	}, ' ', 'product' ),
	'on a page that is below another'  => array( function () {
		$above           = a_post( 'All that one has to know before one buys a lamp', '', array( 'post_type' => 'page' ) );
		$best            = a_post( 'Lamp', '', array( 'post_type' => 'page', 'post_date' => '2019-01-01 00:00:00' ) );
		$GLOBALS['post'] = get_post( a_post( 'Prices', '', array( 'post_type' => 'page', 'post_parent' => $above ) ) );

		return $best;
	}, 'lamp', 'any' ),
) );

it( 'does not even give away by the others that nobody can see the product with a code', function ( Closure $make ) {
	$best   = a_product( 'XK-900 XK-900', array( 'date_created' => '2019-01-01 00:00:00' ) );
	$newest = a_product( 'A cover that fits many of our machines, such as the XK-900' );
	$some   = a_product( 'A machine of the kind XK' );
	update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );
	expect( products( 'XK-900' ) )->toBe( array( $best, $newest, $some ) );

	$make();
	expect( products( 'XK-900' ) )->toBe( array( $best, $newest, $some ) );
} )->with( array(
	'a draft'                        => fn () => a_product( 'Polisher', array( 'sku' => 'XK-900', 'status' => 'draft' ) ),
	'a hidden product'               => fn () => a_product( 'Polisher', array( 'sku' => 'XK-900', 'catalog_visibility' => 'hidden' ) ),
	'a product with a password'      => fn () => a_product( 'Polisher', array( 'sku' => 'XK-900', 'post_password' => 'secret' ) ),
	'a variation that is turned off' => fn () => a_variable_product( 'Polisher', array( 'Red' => array( 'sku' => 'XK-900', 'status' => 'private' ), 'Blue' => array() ) ),
	'a variation without a price'    => fn () => a_variable_product( 'Polisher', array( 'Red' => array( 'sku' => 'XK-900', 'regular_price' => '' ), 'Blue' => array() ) ),
	'a variation without a product'  => function () {
		wp_update_post( array( 'ID' => a_variable_product( 'Polisher', array( 'Red' => array( 'sku' => 'XK-900' ) ) )[1]['Red'], 'post_parent' => 0 ) );
		shop_request_ends();
	},
	'a variation of a draft'         => fn () => a_variable_product( 'Polisher', array( 'Red' => array( 'sku' => 'XK-900' ) ), array( 'status' => 'draft' ) ),
	'a variation of a hidden one'    => fn () => a_variable_product( 'Polisher', array( 'Red' => array( 'sku' => 'XK-900' ) ), array( 'catalog_visibility' => 'catalog' ) ),
	'one that another plugin hides'  => fn () => with_filter( 'ikes_fast_site_search_post_ids', '__return_empty_array', fn () => a_product( 'Polisher', array( 'sku' => 'XK-900' ) ) ),
) );

// These products are found by another word of theirs, so only their place could tell.
it( 'does not give away by the place of a product that it has a code which nobody can see', function ( Closure $make, string $words = 'zircon' ) {
	$product = $make();
	$better  = a_product( strtoupper( $words ), array( 'date_created' => '2019-01-01 00:00:00' ) );

	expect( products( $words ) )->toBe( array( $better, $product ) );
} )->with( array(
	'of a variation that is turned off'       => fn () => a_variable_product( 'Polisher', array( 'Red' => array( 'sku' => 'zircon', 'status' => 'private' ), 'Blue' => array() ), array( 'description' => 'Works on zircon.' ) )[0],
	'of a variation without a price'          => fn () => a_variable_product( 'Polisher', array( 'Red' => array( 'sku' => 'zircon', 'regular_price' => '' ), 'Blue' => array() ), array( 'description' => 'Works on zircon.' ) )[0],
	'the barcode of one that is turned off'   => array( fn () => a_variable_product( 'Pen', array( 'Red' => array( 'global_unique_id' => '4006381333931', 'status' => 'private' ), 'Blue' => array() ), array( 'description' => 'Comes after the 4006381333931.' ) )[0], '4006381333931' ),
	'the start of the code of another one'    => array( fn () => a_variable_product( 'Polisher', array( 'Red' => array( 'sku' => 'XK-900', 'status' => 'private' ), 'Blue' => array( 'sku' => 'XK-9001' ) ) )[0], 'XK-900' ),
	'of a product that only members may read' => fn () => with_filter( 'ikes_fast_site_search_members_only', fn ( array $members_only, array $post_ids ) => $post_ids, fn () => a_product( 'A polisher for many kinds of stone, such as zircon', array( 'sku' => 'zircon' ) ) ),
) );

// WordPress only looks at names and texts, and finds these products by their names.
it( 'does not give away a code where WordPress answers', function ( string $code, string $name, Closure $search ) {
	$product = with_filter( 'ikes_fast_site_search_members_only', fn ( array $members_only, array $post_ids ) => $post_ids, fn () => a_product( "A polisher for many kinds of stone, such as $name", array( 'sku' => $code, 'date_created' => '2019-01-01 00:00:00' ) ) );
	$newest  = a_product( $name );

	expect( $search( fn () => products( $code ) ) )->toBe( array( $newest, $product ) );
} )->with( array(
	'because of quotation marks'    => array( '12" x 24"', '12" x 24"', fn ( Closure $work ) => $work() ),
	'because of a minus'            => array( 'zircon -900', 'zircon', fn ( Closure $work ) => $work() ),
	'because another plugin says so' => array( 'zircon', 'zircon', fn ( Closure $work ) => with_filter( 'ikes_fast_site_search_answers', '__return_false', $work ) ),
) );

it( 'does not put a product first because of its code where codes are not searched', function () {
	$polisher = a_product( 'Polisher', array( 'sku' => 'zircon', 'description' => 'Works on zircon.' ) );
	$ring     = a_product( 'Zircon', array( 'date_created' => '2019-01-01 00:00:00' ) );
	expect( products( 'zircon' ) )->toBe( array( $polisher, $ring ) );

	with_filter( 'ikes_fast_site_search_weights', fn ( array $weights ) => array( 'meta:_sku' => 0 ) + $weights, fn () => expect( products( 'zircon' ) )->toBe( array( $ring, $polisher ) ) );
} );

it( 'goes by what each kind of code is worth when it puts a product first', function ( array $weights, Closure $make, bool $is_first ) {
	$machine = $make();
	$other   = a_product( 'Zircon', array( 'date_created' => '2021-01-01' ) );

	with_filter( 'ikes_fast_site_search_weights', fn () => $weights + array( 'title' => 5 ), fn () => expect( products( 'zircon' ) )->toBe( $is_first ? array( $machine, $other ) : array( $other, $machine ) ) );
} )->with( array(
	'all custom fields'              => array( array( 'meta:*' => 1 ), fn () => a_product( 'Polisher', array( 'sku' => 'zircon' ) ), true ),
	'everything'                     => array( array( '*' => 1 ), fn () => a_product( 'Polisher', array( 'sku' => 'zircon' ) ), true ),
	'everything, for a variation'    => array( array( '*' => 1 ), fn () => a_variable_product( 'Polisher', array( 'Red' => array( 'sku' => 'zircon' ) ) )[0], true ),
	'only the codes of variations'   => array( array( 'product_variation_codes' => 1 ), fn () => a_variable_product( 'Polisher', array( 'Red' => array( 'sku' => 'zircon-red' ) ), array( 'sku' => 'zircon' ) )[0], false ),
	'only the codes of whole products' => array( array( 'meta:_sku' => 1 ), fn () => a_variable_product( 'Polisher', array( 'Red' => array( 'sku' => 'zircon' ) ), array( 'sku' => 'zircon-10' ) )[0], false ),
) );

// Such as one that looks for posts to go with every search.
it( 'lets another plugin search while it looks for a code', function () {
	$lamp    = a_product( 'Brass lamp' );
	$machine = a_product( 'Polisher', array( 'sku' => 'zircon' ) );
	$found   = array();
	$search  = function () use ( &$search, &$found ) {
		remove_action( 'pre_get_posts', $search );
		$found[] = products( 'brass' );
		add_action( 'pre_get_posts', $search );
	};

	add_action( 'pre_get_posts', $search );
	expect( products( 'zircon' ) )->toBe( array( $machine ) );
	remove_action( 'pre_get_posts', $search );

	expect( count( $found ) )->toBeGreaterThan( 1 );
	expect( array_unique( $found, SORT_REGULAR ) )->toBe( array( array( $lamp ) ) );
} );

// A shop can hide what is sold out. Then the others are shown as if there were no such code.
it( 'does not look for a code that only a hidden, sold-out product has', function () {
	a_product( 'Polisher', array( 'sku' => 'XK-900', 'stock_status' => 'outofstock' ) );
	a_product( 'A cover that fits many of our machines, such as the XK-900' );
	a_product( 'A machine of the kind XK' );

	update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );
	expect( results_page( 'XK-900' )->found_posts )->toBe( 2 );
} );

it( 'shows the product with exactly this barcode first', function () {
	$ids = array();

	foreach ( array( '4006381333931', '400638133393', '40063813339310', '40063813', '0400638133393', '012345678905', '12345678905', '0012345678905' ) as $barcode ) {
		$ids[ $barcode ] = a_product( 'Box', array( 'global_unique_id' => $barcode ) );
		// The one that comes last would be first if all were alike.
		$ids[ "1$barcode" ] = a_variable_product( 'Box', array( 'Red' => array( 'global_unique_id' => "1$barcode" ), 'Blue' => array( 'global_unique_id' => "1{$barcode}7" ) ) )[0];
	}

	$first = array_map( fn ( int|string $barcode ) => products( (string) $barcode )[0] ?? null, array_combine( array_keys( $ids ), array_keys( $ids ) ) );
	expect( $first )->toBe( $ids );
} );

// Refills have the barcode of the pen in their names and descriptions.
it( 'shows the product with exactly this barcode before those that are named after it', function ( Closure $make, string $barcode ) {
	$pen     = $make( $barcode );
	$refills = array_map( fn ( string $color ) => a_product( "$color refill for $barcode", array( 'description' => "Fits the pen $barcode." ) ), array( 'Blue', 'Red', 'Green' ) );

	expect( products( $barcode ) )->toBe( array( $pen, ...array_reverse( $refills ) ) );
} )->with( array(
	'its own'             => fn ( string $barcode ) => a_product( 'Pen', array( 'global_unique_id' => $barcode ) ),
	'that of a variation' => fn ( string $barcode ) => a_variable_product( 'Pen', array( 'Blue' => array(), 'Red' => array( 'global_unique_id' => $barcode ) ) )[0],
) )->with( array( '4006381333931', '40063812', '978-3-16-148410-0', ...( version_compare( WC_VERSION, '11.2', '>=' ) ? array( '316148410X' ) : array() ) ) );

it( 'finds a book by its ISBN with and without dashes', function ( string $typed ) {
	$book = a_product( 'Book', array( 'global_unique_id' => '978-3-16-148410-0' ) );
	a_product( 'Another Book', array( 'global_unique_id' => '978-3-16-148411-7' ) );

	expect( products( $typed )[0] ?? null )->toBe( $book );
} )->with( array( '978-3-16-148410-0', '978 3 16 148410 0', '9783161484100' ) );

/**
 * Gives a product a code that another one has. WooCommerce allows that for the translations of a product, for example.
 */
function same_code( int $product_id, string $key, string $code ): void {
	update_post_meta( $product_id, $key, $code );
	$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->wc_product_meta_lookup, array( ltrim( $key, '_' ) => $code ), array( 'product_id' => $product_id ) );
	do_action( 'ikes_fast_site_search_reindex', (int) ( wp_get_post_parent_id( $product_id ) ?: $product_id ) );
	shop_request_ends();
}

/**
 * Something that by its words alone comes before the product with this code.
 */
function a_part_for( string $code, string $name = 'Filter' ): int {
	return a_product( "$name for $code", array( 'sku' => "$code-1", 'description' => "Fits the $code. Nothing else fits the $code." ) );
}

it( 'shows a book first when its ISBN is typed with other dashes', function ( string $isbn, string $typed ) {
	$book     = a_product( 'Book', array( 'global_unique_id' => $isbn ) );
	$workbook = a_part_for( $typed, 'Workbook' );

	expect( products( $typed ) )->toBe( array( $book, $workbook ) );
} )->with( array(
	'typed with all of them'       => array( '0306406152', '0-306-40615-2' ),
	'typed with one'               => array( '9780306406157', '978-0306406157' ),
	'typed with one, kept with all' => array( '978-0-306-40615-7', '978-0306406157' ),
) );

it( 'shows the product with exactly this code first when another one has it that nobody finds', function ( Closure $make, string $key, string $code ) {
	$other    = $make();
	$polisher = a_product( 'Polisher' );
	$filter   = a_part_for( $code );
	same_code( $other, $key, $code );
	same_code( $polisher, $key, $code );

	expect( products( $code ) )->toBe( array( $polisher, $filter ) );
} )->with( array(
	'a draft'                        => fn () => a_product( 'Polisher', array( 'status' => 'draft' ) ),
	'a hidden product'               => fn () => a_product( 'Polisher', array( 'catalog_visibility' => 'hidden' ) ),
	'one in the trash'               => function () {
		$id = a_product( 'Polisher' );
		wp_trash_post( $id );
		return $id;
	},
	'a variation that is turned off' => fn () => a_variable_product( 'Broom', array( 'Red' => array( 'status' => 'private' ), 'Blue' => array() ) )[1]['Red'],
) )->with( array( 'a code' => array( '_sku', 'XK-900' ), 'a barcode' => array( '_global_unique_id', '4006381333931' ) ) );

// In a shop with several languages each product is there once for each. A plugin for that gives every search only those of its own.
it( 'shows the product with exactly this code first in every language', function () {
	$english = array( a_product( 'Polisher' ), a_part_for( 'XK-900' ) );
	$german  = array( a_product( 'Poliermaschine' ), a_part_for( 'XK-900', 'Ersatz' ) );
	same_code( $english[0], '_sku', 'XK-900' );
	same_code( $german[0], '_sku', 'XK-900' );

	foreach ( array( $english, $german ) as $language ) {
		$only = fn ( string $where ) => "$where AND {$GLOBALS['wpdb']->posts}.ID IN (" . implode( ',', $language ) . ')';
		with_filter( 'posts_where', $only, fn () => expect( products( 'XK-900' ) )->toBe( $language ) );
	}

	expect( array_slice( products( 'XK-900' ), 0, 2 ) )->toEqualCanonicalizing( array( $english[0], $german[0] ) );
} );

it( 'shows the product with exactly this barcode first when something hidden has it as its code', function () {
	a_product( 'Box', array( 'sku' => '4006381333931', 'status' => 'draft' ) );
	$pen    = a_product( 'Pen', array( 'global_unique_id' => '4006381333931' ) );
	$refill = a_part_for( '4006381333931' );

	expect( products( '4006381333931' ) )->toBe( array( $pen, $refill ) );
} );

it( 'shows the book with exactly this ISBN first, however its dashes are typed', function ( string $isbn ) {
	$typed    = str_replace( '-', '', $isbn );
	$book     = a_product( 'Book', array( 'global_unique_id' => $isbn ) );
	$workbook = a_part_for( $typed, 'Workbook' );

	expect( products( $typed ) )->toBe( array( $book, $workbook ) );
} )->with( array( '978-3-16-148410-0', '978-0-306-40615-7', '978-99921-58-10-4', '979-10-90636-07-1', '978-3161484100', '9783161484100', '0-306-40615-2', '3-598-21508-8' ) );

/**
 * @param array<string, mixed> $settings Those of the block.
 * @param array<string, mixed> $query    What the block has as its query, beside what is usual.
 *
 * @return list<string> The names of the products that a visitor sees in it on this page.
 */
function listed_by( string $block, array $settings, array $query ): array {
	$template = $block === 'woocommerce/product-collection' ? 'woocommerce/product-template' : 'core/post-template';
	$settings = $settings + array( 'queryId' => 1, 'query' => $query + array( 'postType' => 'product', 'perPage' => 9, 'order' => 'asc', 'orderBy' => 'title', 'inherit' => false ) );
	$html     = do_blocks( get_comment_delimited_block_content( $block, $settings, '<div>' . get_comment_delimited_block_content( $template, array(), '<!-- wp:post-title /-->' ) . '</div>' ) );

	return preg_match_all( '/<h2[^>]*>(.*?)<\/h2>/s', $html, $names ) ? $names[1] : array();
}

it( 'finds no hidden product through WordPress\'s own addresses for apps', function ( string $route, string $words, array $more, bool $is_edited ) {
	$lamp   = a_product( 'Zanzibar Lamp' );
	$hidden = array( a_product( 'Zanzibar Lamp', array( 'catalog_visibility' => 'hidden' ) ), a_product( 'Zanzibar Lamp', array( 'catalog_visibility' => 'catalog' ) ) );
	wp_set_current_user( $is_edited ? 1 : 0 );

	try {
		$request = new WP_REST_Request( 'GET', $route );
		$request->set_query_params( array( 'search' => $words ) + $more );
		$response = rest_do_request( $request );
	} finally {
		wp_set_current_user( 0 );
	}

	expect( $response->get_status() )->toBe( 200 );
	$found = array_map( intval( ... ), array_column( $response->get_data(), 'id' ) );
	sort( $found );
	expect( $found )->toBe( $is_edited ? array( $lamp, ...$hidden ) : array( $lamp ) )
		->and( (int) $response->get_headers()['X-WP-Total'] )->toBe( count( $found ) );
} )->with( array(
	'a word'                         => array( '/wp/v2/product', 'zanzibar', array(), false ),
	'a phrase'                       => array( '/wp/v2/product', '"zanzibar lamp"', array(), false ),
	'without a word'                 => array( '/wp/v2/product', 'zanzibar -oak', array(), false ),
	'a phrase, not in a category'    => array( '/wp/v2/product', '"zanzibar lamp"', array( 'product_cat_exclude' => array( 999999 ) ), false ),
	'a word among all posts'         => array( '/wp/v2/search', 'zanzibar', array(), false ),
	'a phrase among all posts'       => array( '/wp/v2/search', '"zanzibar lamp"', array(), false ),
	'a phrase among products'        => array( '/wp/v2/search', '"zanzibar lamp"', array( 'type' => 'post', 'subtype' => 'product' ), false ),
	'a word, for somebody who edits' => array( '/wp/v2/product', 'zanzibar', array( 'context' => 'edit' ), true ),
	'a phrase, for the same'         => array( '/wp/v2/product', '"zanzibar lamp"', array( 'context' => 'edit' ), true ),
) );

// With a keyword in the settings of these blocks, an owner chooses products for a page. That is no search.
it( 'shows what the editor shows where an owner has chosen products by a word', function ( string $block, array $settings, array $query ) {
	a_product( 'Gift Box', array( 'catalog_visibility' => 'catalog' ) );
	a_product( 'Gift Card' );
	a_review( a_product( 'Mug' ), 'A great gift.' );
	open_page( array() );

	expect( listed_by( $block, $settings, array( 'search' => 'gift' ) + $query ) )->toBe( array( 'Gift Box', 'Gift Card' ) );
} )->with( array(
	'Product Collection'      => array( 'woocommerce/product-collection', array(), array( 'isProductCollectionBlock' => true ) ),
	'Products (Beta)'         => array( 'core/query', array( 'namespace' => 'woocommerce/product-query' ), array() ),
	'Query Loop of WordPress' => array( 'core/query', array(), array() ),
) );

it( 'does not show there what the owner has left out of the search', function () {
	a_product( 'Gift Card' );
	leave_out( a_product( 'Gift Box' ) );
	open_page( array() );

	expect( listed_by( 'woocommerce/product-collection', array(), array( 'search' => 'gift', 'isProductCollectionBlock' => true ) ) )->toBe( array( 'Gift Card' ) );
} );

it( 'does not change what a list of posts shows', function () {
	a_post( 'Walnut Harvest', '' );
	open_page( array() );

	expect( listed_by( 'core/query', array(), array( 'postType' => 'post', 'search' => 'walnt' ) ) )->toBe( array( 'Walnut Harvest' ) );
} );
