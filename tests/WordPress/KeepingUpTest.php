<?php

/**
 * What changes in a shop changes in the index, and a product is only read again for something that is in it.
 */

use IkesFastSiteSearchForWoocommerce\Plugin;

beforeEach( fn () => empty_shop() );

/**
 * A shirt with a variation for each of two colors.
 *
 * @return array{int, int, int} The product and its variations, the first of which has all kinds of texts.
 */
function a_shirt(): array {
	[ $shirt, $variations ] = a_variable_product(
		'Shirt',
		array(
			'Crimson' => array( 'sku' => 'quartz', 'global_unique_id' => '4006381333931', 'description' => 'Embroidered.' ),
			'Teal'    => array( 'sku' => 'velvet' ),
		)
	);

	return array( $shirt, $variations['Crimson'], $variations['Teal'] );
}

/**
 * Saves something as WooCommerce does, in a request of its own.
 */
function save_product( int $id, array $props ): void {
	$product = wc_get_product( $id );
	$product->set_props( $props );
	$product->save();
	shop_request_ends();
}

it( 'follows a variation that WooCommerce saves', function () {
	[ $shirt, $crimson ] = a_shirt();
	expect( products( 'quartz' ) )->toBe( array( $shirt ) );

	save_product( $crimson, array( 'sku' => 'bramble', 'global_unique_id' => '9780201379624', 'description' => 'Handwoven.' ) );
	expect( products( 'bramble' ) )->toBe( array( $shirt ) )
		->and( products( '9780201379624' ) )->toBe( array( $shirt ) )
		->and( products( 'handwoven' ) )->toBe( array( $shirt ) )
		->and( products( 'quartz' ) )->toBe( array() )
		->and( products( 'embroidered' ) )->toBe( array() );

	save_product( $crimson, array( 'status' => 'private' ) );
	expect( products( 'bramble' ) )->toBe( array() );

	save_product( $crimson, array( 'status' => 'publish' ) );
	expect( products( 'bramble' ) )->toBe( array( $shirt ) );

	wc_get_product( $crimson )->delete( true );
	shop_request_ends();
	expect( products( 'bramble' ) )->toBe( array() )->and( products( 'velvet' ) )->toBe( array( $shirt ) );
} );

it( 'follows a variation that something else writes to the database', function ( Closure $change, string $words, bool $is_found ) {
	[ $shirt, $crimson ] = a_shirt();
	expect( (bool) products( $words ) )->toBe( ! $is_found );

	expect( read_again( fn () => $change( $crimson ) ) )->toBe( array( $shirt ) );
	shop_request_ends();
	expect( products( $words ) )->toBe( $is_found ? array( $shirt ) : array() );
} )->with( array(
	'another code'              => array( fn ( int $id ) => update_post_meta( $id, '_sku', 'bramble' ), 'bramble', true ),
	'another barcode'           => array( fn ( int $id ) => update_post_meta( $id, '_global_unique_id', '9780201379624' ), '9780201379624', true ),
	'another description'       => array( fn ( int $id ) => update_post_meta( $id, '_variation_description', 'Handwoven.' ), 'handwoven', true ),
	'no code any more'          => array( fn ( int $id ) => delete_post_meta( $id, '_sku' ), 'quartz', false ),
	// The database finds the same row by this name, and WordPress tells only the name that was asked for.
	'another description, asked for in capitals' => array( fn ( int $id ) => update_post_meta( $id, '_VARIATION_DESCRIPTION', 'Handwoven.' ), 'handwoven', true ),
	'no code any more, asked for in capitals'    => array( fn ( int $id ) => delete_post_meta( $id, '_SKU' ), 'quartz', false ),
	'no price any more'         => array( fn ( int $id ) => update_post_meta( $id, '_price', '' ), 'quartz', false ),
	'nothing as its price'      => array( fn ( int $id ) => update_post_meta( $id, '_price', null ), 'quartz', false ),
	'it is turned off'          => array( fn ( int $id ) => wp_update_post( array( 'ID' => $id, 'post_status' => 'private' ) ), 'quartz', false ),
	'it is in the trash'        => array( fn ( int $id ) => wp_trash_post( $id ), 'quartz', false ),
	'it is deleted'             => array( fn ( int $id ) => wp_delete_post( $id, true ), 'quartz', false ),
) );

it( 'follows a variation to another product', function () {
	[ $shirt, $crimson ] = a_shirt();
	$jacket              = a_variable_product( 'Jacket', array( 'Olive' => array() ) )[0];

	expect( read_again( fn () => wp_update_post( array( 'ID' => $crimson, 'post_parent' => $jacket ) ) ) )->toBe( array( $shirt, $jacket ) );
	shop_request_ends();
	expect( products( 'quartz' ) )->toBe( array( $jacket ) );
} );

it( 'follows a new variation', function () {
	[ $shirt ]  = a_shirt();
	$variation = new WC_Product_Variation();
	$variation->set_parent_id( $shirt );
	$variation->set_props( array( 'sku' => 'mosaic', 'regular_price' => '12', 'attributes' => array( 'pa_color' => 'crimson' ) ) );
	$variation->save();
	shop_request_ends();

	expect( products( 'mosaic' ) )->toBe( array( $shirt ) );
} );

it( 'follows which attributes of the shop a product shows', function () {
	$color = attributes( array( 'pa_color' => array( 'Crimson' ) ) )[0];
	wc_create_attribute( array( 'name' => 'Fabric', 'slug' => 'fabric' ) );
	new_shop_request();
	$fabric = attributes( array( 'pa_fabric' => array( 'Velvet' ) ) )[0];
	$fabric->set_visible( false );
	$lamp = a_product( 'Lamp', array(), array( $color, $fabric ) );
	expect( products( 'crimson' ) )->toBe( array( $lamp ) )->and( products( 'velvet' ) )->toBe( array() );

	// The one is hidden and the other is shown. The product has the same terms as before.
	$swapped = array_map( fn ( array $attribute ) => array( 'is_visible' => 1 - $attribute['is_visible'] ) + $attribute, get_post_meta( $lamp, '_product_attributes', true ) );
	expect( read_again( fn () => update_post_meta( $lamp, '_product_attributes', $swapped ) ) )->toBe( array( $lamp ) );
	shop_request_ends();
	expect( products( 'crimson' ) )->toBe( array() )->and( products( 'velvet' ) )->toBe( array( $lamp ) );
} );

it( 'follows a product that something else writes to the database', function ( Closure $change, string $words, bool $is_found ) {
	$lamp = a_product( 'Lamp', array( 'global_unique_id' => '4006381333931' ), array( 'Material' => array( 'Brass' ), 'pa_color' => array( 'Crimson' ) ) );
	a_term( 'Teal', 'pa_color' );
	shop_request_ends();
	expect( (bool) products( $words ) )->toBe( ! $is_found );

	expect( read_again( fn () => $change( $lamp ) ) )->toBe( array( $lamp ) );
	shop_request_ends();
	expect( products( $words ) )->toBe( $is_found ? array( $lamp ) : array() );
} )->with( array(
	'another barcode'              => array( fn ( int $id ) => update_post_meta( $id, '_global_unique_id', '9780201379624' ), '9780201379624', true ),
	'no barcode any more'          => array( fn ( int $id ) => delete_post_meta( $id, '_global_unique_id' ), '4006381333931', false ),
	'another attribute'            => array( fn ( int $id ) => update_post_meta( $id, '_product_attributes', array( 'finish' => array( 'name' => 'Finish', 'value' => 'Matte', 'is_visible' => 1, 'is_variation' => 0, 'is_taxonomy' => 0 ) ) ), 'matte', true ),
	'its attributes are hidden'    => array( fn ( int $id ) => update_post_meta( $id, '_product_attributes', array_map( fn ( array $attribute ) => array( 'is_visible' => 0 ) + $attribute, get_post_meta( $id, '_product_attributes', true ) ) ), 'brass', false ),
	'no attributes any more'       => array( fn ( int $id ) => delete_post_meta( $id, '_product_attributes' ), 'crimson', false ),
	'one more term'                => array( fn ( int $id ) => wp_set_object_terms( $id, 'teal', 'pa_color', true ), 'teal', true ),
	'no term any more'             => array( fn ( int $id ) => wp_set_object_terms( $id, array(), 'pa_color' ), 'crimson', false ),
	'the attribute is deleted'     => array( fn () => wc_delete_attribute( wc_attribute_taxonomy_id_by_name( 'color' ) ), 'crimson', false ),
	'it is hidden'                 => array( fn ( int $id ) => wp_set_object_terms( $id, array( 'exclude-from-search', 'exclude-from-catalog' ), 'product_visibility' ), 'lamp', false ),
) );

it( 'follows a custom field that is deleted from all products at once', function ( string $key, string $words, bool $is_in_lamp ) {
	[ $shirt ] = a_shirt();
	$lamp      = a_product( 'Lamp', array( 'sku' => 'lamp-1', 'global_unique_id' => '9780201379624' ), array( 'Material' => array( 'Brass' ) ) );
	$mug       = a_product( 'Mug' );
	$with_it   = $is_in_lamp ? array( $shirt, $lamp ) : array( $shirt );
	expect( products( $words ) )->toHaveCount( 1 );

	// WordPress tells no post then, and takes the one of the page where it is asked for that.
	$GLOBALS['post'] = get_post( $mug );
	expect( read_again( fn () => expect( delete_post_meta_by_key( $key ) )->toBeTrue() ) )->toEqualCanonicalizing( $with_it );
	shop_request_ends();
	expect( products( $words ) )->toBe( array() )->and( products( 'mug' ) )->toBe( array( $mug ) );
} )->with( array(
	'codes'                      => array( '_sku', 'quartz', false ),
	'codes, in capitals'         => array( '_SKU', 'quartz', false ),
	'barcodes of variations'     => array( '_global_unique_id', '4006381333931', true ),
	'barcodes of products'       => array( '_global_unique_id', '9780201379624', true ),
	'descriptions of variations' => array( '_variation_description', 'embroidered', false ),
	'prices'                     => array( '_price', 'quartz', false ),
	'attributes'                 => array( '_product_attributes', 'brass', true ),
) );

it( 'reads only those products again that lose a custom field', function () {
	$shirts = array_map( fn ( string $price ) => a_variable_product( 'Shirt', array( 'Crimson' => array( 'regular_price' => $price, 'description' => "For $price." ), 'Teal' => array( 'regular_price' => '7' ) ) )[0], array( '98', '99', '100' ) );

	expect( read_again( fn () => delete_metadata( 'post', 0, '_price', '99', true ) ) )->toBe( array( $shirts[1] ) );
	// WordPress takes no notice of the product then, and tells it nevertheless.
	expect( read_again( fn () => delete_metadata( 'post', $shirts[0], '_variation_description', '', true ) ) )->toEqualCanonicalizing( $shirts );
	shop_request_ends();
	expect( products( '100' ) )->toBe( array() );
} );

it( 'follows a custom field that is deleted from very many products where the host throws long statements away', function () {
	[ $shirt, $crimson ] = a_shirt();
	$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( "INSERT INTO {$GLOBALS['wpdb']->postmeta} ( post_id, meta_key, meta_value ) SELECT 1000000 + meta_id, '_variation_description', 'Handwoven.' FROM {$GLOBALS['wpdb']->postmeta}, ( SELECT 1 UNION SELECT " . implode( ' UNION SELECT ', range( 2, 200 ) ) . ' ) numbers WHERE post_id = %d', $crimson ) );
	expect( (int) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->postmeta} WHERE meta_key = '_variation_description'" ) )->toBeGreaterThan( 2500 );

	expect( read_again( fn () => do_action( 'delete_post_meta', $GLOBALS['wpdb']->get_col( "SELECT meta_id FROM {$GLOBALS['wpdb']->postmeta} WHERE meta_key = '_variation_description'" ), 0, '_variation_description', '' ) ) )->toBe( array( $shirt ) );
	[ $asked, $thrown_away ] = without_long_selects( fn () => read_again( fn () => do_action( 'delete_post_meta', range( 1, 50000 ), 0, '_sku', '' ) ) );
	expect( $thrown_away )->toBe( array() )->and( $asked )->toBeArray();
} );

// An import can leave several. WordPress gives the first one, and takes names in capitals for others.
it( 'reads of each custom field only what WooCommerce reads', function () {
	[ $shirt, $crimson, $teal ] = a_shirt();
	$lamp                       = a_product( 'Lamp', array( 'global_unique_id' => '9780201379624' ), array( 'Material' => array( 'Brass' ), 'pa_color' => array( 'Crimson' ) ) );
	add_post_meta( $crimson, '_variation_description', 'Handwoven.' );
	update_post_meta( $teal, '_variation_description', '' );
	add_post_meta( $teal, '_variation_description', 'Knitted.' );
	add_post_meta( $lamp, '_product_attributes', array() );
	$GLOBALS['wpdb']->insert( $GLOBALS['wpdb']->postmeta, array( 'post_id' => $lamp, 'meta_key' => '_GLOBAL_UNIQUE_ID', 'meta_value' => '5901234123457' ) );
	do_action( 'ikes_fast_site_search_reindex', array( $shirt, $lamp ) );
	shop_request_ends();

	expect( get_post_meta( $teal, '_variation_description', true ) )->toBe( '' );
	expect( products( 'embroidered' ) )->toBe( array( $shirt ) )
		->and( products( 'handwoven' ) )->toBe( array() )
		->and( products( 'knitted' ) )->toBe( array() )
		->and( products( 'brass' ) )->toBe( array( $lamp ) )
		->and( products( 'crimson' ) )->toContain( $lamp )
		->and( products( '9780201379624' ) )->toBe( array( $lamp ) )
		->and( products( '5901234123457' ) )->toBe( array() );

	// Without the first one, the second one counts.
	$first = (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT MIN( meta_id ) FROM {$GLOBALS['wpdb']->postmeta} WHERE post_id = %d AND meta_key = '_variation_description'", $crimson ) );
	expect( read_again( fn () => delete_metadata_by_mid( 'post', $first ) ) )->toBe( array( $shirt ) );
	shop_request_ends();
	expect( products( 'embroidered' ) )->toBe( array() )->and( products( 'handwoven' ) )->toBe( array( $shirt ) );
} );

it( 'reads a product with very many attributes where the host throws long statements away', function () {
	global $wpdb;

	$names = array_map( fn ( int $number ) => "specification-number-$number", range( 100001, 100520 ) );

	foreach ( $names as $name ) {
		$rows[] = "( '$name', '$name', 'select', 'menu_order', 0 )";
	}

	$wpdb->query( "INSERT INTO {$wpdb->prefix}woocommerce_attribute_taxonomies ( attribute_name, attribute_label, attribute_type, attribute_orderby, attribute_public ) VALUES " . implode( ',', $rows ) );
	delete_transient( 'wc_attribute_taxonomies' );
	new_shop_request();
	$lamp = a_product( 'Lamp', array(), array( 'pa_color' => array( 'Crimson' ) ) );
	$all  = get_post_meta( $lamp, '_product_attributes', true );

	foreach ( $names as $name ) {
		$all[ "pa_$name" ] = array( 'name' => "pa_$name", 'value' => '', 'position' => 1, 'is_visible' => 1, 'is_variation' => 0, 'is_taxonomy' => 1 );
	}

	update_post_meta( $lamp, '_product_attributes', $all );
	[ $fields, $thrown_away ] = without_long_selects( fn () => apply_filters( 'ikes_fast_site_search_batch_fields', array(), array( $lamp ) ) );

	$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_attribute_taxonomies WHERE attribute_name LIKE 'specification-%'" );
	delete_transient( 'wc_attribute_taxonomies' );
	new_shop_request();

	expect( $thrown_away )->toBe( array() )->and( $fields[ $lamp ]['product_attributes'] )->toBe( 'Crimson' );
} );

// Customers see what they choose variations by. But these have no price, so there is nothing to choose.
it( 'follows an attribute for variations that nobody can buy', function () {
	$shirt = a_product( 'Shirt', array(), array( 'Fabric' => array( 'Velour' ) ) );
	$data  = get_post_meta( $shirt, '_product_attributes', true );
	$with  = fn ( array $more ) => array_map( fn ( array $attribute ) => $more + $attribute, $data );
	update_post_meta( $shirt, '_product_attributes', $with( array( 'is_variation' => 1 ) ) );
	shop_request_ends();
	expect( products( 'velour' ) )->toBe( array( $shirt ) );

	expect( read_again( fn () => update_post_meta( $shirt, '_product_attributes', $with( array( 'is_variation' => 1, 'is_visible' => 0 ) ) ) ) )->toBe( array( $shirt ) );
	shop_request_ends();
	expect( products( 'velour' ) )->toBe( array() );
} );

// One program can work on all sites of a network, and each has attributes of its own.
it( 'does not take an attribute for another one that got its name on another site', function () {
	$here = get_current_blog_id();
	wc_create_attribute( array( 'name' => 'Shade', 'slug' => 'shade' ) );
	new_shop_request();
	$color = attributes( array( 'pa_color' => array( 'Crimson' ) ) )[0];
	$shade = attributes( array( 'pa_shade' => array( 'Velvet' ) ) )[0];
	$shade->set_visible( false );
	$lamp    = a_product( 'Lamp', array(), array( $color, $shade ) );
	$swapped = array_map( fn ( array $attribute ) => array( 'is_visible' => 1 - $attribute['is_visible'] ) + $attribute, get_post_meta( $lamp, '_product_attributes', true ) );
	shop_request_ends();

	$GLOBALS['blog_id'] = $here + 1;
	do_action( 'woocommerce_attribute_updated', 1, array( 'attribute_name' => 'shade' ), 'color' );
	$GLOBALS['blog_id'] = $here;

	expect( read_again( fn () => update_post_meta( $lamp, '_product_attributes', $swapped ) ) )->toBe( array( $lamp ) );
} );

// WooCommerce 10.3 gives the IDs of the first site for all sites of a network that one program works on.
it( 'notices a hidden product where WooCommerce has the IDs of another site', function () {
	$lamp      = a_product( 'Lamp' );
	$of_others = function ( array $terms, mixed $taxonomies, array $asked ): array {
		$is_the_list = (array) $taxonomies === array( 'product_visibility' ) && $asked['fields'] === 'all' && empty( $asked['name'] );

		return $is_the_list ? array_map( fn ( WP_Term $term ) => (object) ( array( 'term_taxonomy_id' => $term->term_taxonomy_id + 1000 ) + $term->to_array() ), $terms ) : $terms;
	};

	with_filter( 'get_terms', $of_others, function () use ( $lamp ) {
		expect( wc_get_product_visibility_term_ids()['exclude-from-search'] )->toBeGreaterThan( 1000 );
		expect( read_again( fn () => wp_set_object_terms( $lamp, 'exclude-from-search', 'product_visibility' ) ) )->toBe( array( $lamp ) );
	} );
} );

it( 'finds a product that is no longer hidden', function () {
	$lamp = a_product( 'Lamp', array( 'catalog_visibility' => 'hidden' ) );
	expect( products( 'lamp' ) )->toBe( array() );

	expect( read_again( fn () => wp_remove_object_terms( $lamp, 'exclude-from-search', 'product_visibility' ) ) )->toBe( array( $lamp ) );
	shop_request_ends();
	expect( products( 'lamp' ) )->toBe( array( $lamp ) );

	save_product( $lamp, array( 'catalog_visibility' => 'hidden' ) );
	expect( products( 'lamp' ) )->toBe( array() );
} );

it( 'follows the names of terms', function () {
	$lamps   = array( a_product( 'Lamp', array(), array( 'pa_color' => array( 'Crimson' ) ) ), a_product( 'Lamp', array(), array( 'pa_color' => array( 'Crimson', 'Teal' ) ) ) );
	$other   = a_product( 'Lamp', array(), array( 'pa_color' => array( 'Teal' ) ) );
	$crimson = a_term( 'Crimson', 'pa_color' );

	expect( read_again( fn () => wp_update_term( $crimson, 'pa_color', array( 'name' => wp_slash( "Painter's R&D Scarlet" ) ) ) ) )->toBe( $lamps );
	shop_request_ends();
	expect( products( 'scarlet' ) )->toEqualCanonicalizing( $lamps )->and( products( 'crimson' ) )->toBe( array() )->and( products( 'teal' ) )->toContain( $other );

	// Nothing that anybody reads changes here.
	expect( read_again( fn () => wp_update_term( $crimson, 'pa_color', array( 'name' => wp_slash( "Painter's R&D Scarlet" ), 'slug' => 'red', 'description' => 'The color of roses.' ) ) ) )->toBe( array() );

	expect( read_again( fn () => wp_delete_term( $crimson, 'pa_color' ) ) )->toEqualCanonicalizing( $lamps );
	shop_request_ends();
	expect( products( 'scarlet' ) )->toBe( array() );
} );

// Fast Site Search reads the values itself when they have pages, and this plugin when they have none.
it( 'finds the values of an attribute that gets pages or loses them', function ( bool $has_pages ) {
	$color = wc_attribute_taxonomy_id_by_name( 'color' );
	$turn  = function ( bool $has_pages ) use ( $color ) {
		expect( wc_update_attribute( $color, array( 'has_archives' => $has_pages ) ) )->toBe( $color );
		new_shop_request();
	};
	$turn( $has_pages );
	hourly_check();
	$lamp = a_product( 'Lamp', array(), array( 'pa_color' => array( 'Crimson' ) ) );
	expect( products( 'crimson' ) )->toBe( array( $lamp ) );

	$turn( ! $has_pages );
	expect( products( 'crimson' ) )->toBe( array( $lamp ) );
	hourly_check();
	expect( products( 'crimson' ) )->toBe( array( $lamp ) );
} )->with( array( 'loses them' => true, 'gets them' => false ) );

it( 'does not read products again for what is not in the index', function ( Closure $change ) {
	$lamp                = a_product( 'Lamp', array( 'sku' => 'lamp-1' ), array( 'Material' => array( 'Brass' ), 'pa_color' => array( 'Crimson' ), 'pa_season' => array( 'Winter' ) ) );
	[ $shirt, $crimson ] = a_shirt();
	shop_request_ends();

	expect( read_again( fn () => $change( $lamp, $shirt, $crimson ) ) )->toBe( array() );
} )->with( array(
	'prices'                                 => function ( int $lamp, int $shirt, int $crimson ) {
		foreach ( array( $lamp, $crimson ) as $id ) {
			$product = wc_get_product( $id );
			$product->set_props( array( 'regular_price' => '99', 'sale_price' => '89' ) );
			$product->save();
		}
		update_post_meta( $crimson, '_price', '79' );
	},
	'the stock'                              => function ( int $lamp, int $shirt, int $crimson ) {
		foreach ( array( $lamp, $crimson ) as $id ) {
			$product = wc_get_product( $id );
			$product->set_props( array( 'manage_stock' => true, 'stock_quantity' => 0 ) );
			$product->save();
			wc_update_product_stock( $id, 5, 'increase' );
		}
	},
	'sales and ratings'                      => function ( int $lamp ) {
		$product = wc_get_product( $lamp );
		$product->set_props( array( 'total_sales' => 12, 'average_rating' => '4.5', 'rating_counts' => array( 5 => 1 ), 'featured' => true ) );
		$product->save();
	},
	'a place in the shop'                    => fn ( int $lamp ) => wp_set_object_terms( $lamp, 'exclude-from-catalog', 'product_visibility' ),
	'the name and the slug of an attribute'  => function () {
		$id = wc_attribute_taxonomy_id_by_name( 'color' );
		expect( wc_update_attribute( $id, array( 'name' => 'Colour', 'slug' => 'colour' ) ) )->toBe( $id );
	},
	'a code of the product itself'           => fn ( int $lamp ) => update_post_meta( $lamp, '_sku', 'lamp-2' ),
	'the same barcode, as a number'          => fn ( int $lamp, int $shirt, int $crimson ) => update_post_meta( $crimson, '_global_unique_id', 4006381333931 ),
	'terms that Fast Site Search reads'      => function ( int $lamp ) {
		wp_update_term( a_term( 'Winter', 'pa_season' ), 'pa_season', array( 'name' => 'Cold' ) );
		wp_set_object_terms( $lamp, 'Summer', 'pa_season' );
	},
	'a variation that nobody sees'           => function ( int $lamp, int $shirt, int $crimson ) {
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_status' => 'private' ), array( 'ID' => $crimson ) );
		clean_post_cache( $crimson );
		update_post_meta( $crimson, '_sku', 'secret' );
		update_post_meta( $crimson, '_price', '' );
	},
	'the order of variations'                => fn ( int $lamp, int $shirt, int $crimson ) => wp_update_post( array( 'ID' => $crimson, 'menu_order' => 3 ) ),
	'other custom fields'                    => fn ( int $lamp ) => update_post_meta( $lamp, 'views', 12 ),
) );

it( 'follows reviews', function ( string $type ) {
	$lamp   = a_product( 'Lamp' );
	$review = a_review( $lamp, 'Flickers.', array( 'comment_type' => $type, 'comment_approved' => 0 ) );
	expect( products( 'flickers' ) )->toBe( array() );

	wp_set_comment_status( $review, 'approve' );
	shop_request_ends();
	expect( products( 'flickers' ) )->toBe( array( $lamp ) );

	wp_update_comment( array( 'comment_ID' => $review, 'comment_content' => 'Glows.' ) );
	shop_request_ends();
	expect( products( 'flickers' ) )->toBe( array() )->and( products( 'glows' ) )->toBe( array( $lamp ) );

	wp_set_comment_status( $review, 'hold' );
	shop_request_ends();
	expect( products( 'glows' ) )->toBe( array() );
} )->with( array( 'from the page of the product' => 'review', 'from an app' => 'comment' ) );

it( 'forgets a review that is gone', function ( Closure $remove ) {
	$lamp   = a_product( 'Lamp' );
	$review = a_review( $lamp, 'Flickers.' );
	expect( products( 'flickers' ) )->toBe( array( $lamp ) );

	expect( read_again( fn () => $remove( $review ) ) )->toBe( array( $lamp ) );
	shop_request_ends();
	expect( products( 'flickers' ) )->toBe( array() );
} )->with( array(
	'deleted'                      => fn ( int $id ) => wp_delete_comment( $id, true ),
	'trashed'                      => fn ( int $id ) => wp_trash_comment( $id ),
	'spam'                         => fn ( int $id ) => wp_spam_comment( $id ),
	'an answer to another one now' => fn ( int $id ) => wp_update_comment( array( 'comment_ID' => $id, 'comment_parent' => 999999 ) ),
	'a note now'                   => fn ( int $id ) => wp_update_comment( array( 'comment_ID' => $id, 'comment_type' => 'note' ) ),
) );

// WordPress gives an answer to the one above, and tells nobody. Then it counts as a review.
it( 'follows an answer that becomes a review because what it answers is deleted', function () {
	$lamp   = a_product( 'Lamp' );
	$review = a_review( $lamp, 'Flickers.' );
	a_review( $lamp, 'Luminous.', array( 'comment_parent' => $review ) );
	wp_trash_comment( $review );
	shop_request_ends();
	expect( products( 'luminous' ) )->toBe( array() );

	expect( read_again( fn () => wp_delete_comment( $review, true ) ) )->toBe( array( $lamp ) );
	shop_request_ends();
	expect( products( 'luminous' ) )->toBe( array( $lamp ) );
} );

it( 'follows a review to another product', function ( array $more ) {
	$lamp   = a_product( 'Lamp' );
	$chair  = a_product( 'Chair' );
	$review = a_review( $lamp, 'Flickers.' );
	expect( products( 'flickers' ) )->toBe( array( $lamp ) );

	expect( read_again( fn () => wp_update_comment( array( 'comment_ID' => $review, 'comment_post_ID' => $chair ) + $more ) ) )->toBe( array( $lamp, $chair ) );
	shop_request_ends();
	expect( products( 'flickers' ) )->toBe( $more ? array() : array( $chair ) );
} )->with( array( 'as it is' => array( array() ), 'to wait there' => array( array( 'comment_approved' => 0 ) ) ) );

it( 'lets another plugin change a review or keep it from being changed', function () {
	$lamp   = a_product( 'Lamp' );
	$review = a_review( $lamp, 'Flickers.' );

	with_filter( 'wp_update_comment_data', fn () => new WP_Error( 'no', 'No.' ), fn () => expect( wp_update_comment( array( 'comment_ID' => $review, 'comment_content' => 'Glows.' ), true ) )->toBeInstanceOf( WP_Error::class ), 1 );
	expect( get_comment( $review )->comment_content )->toBe( 'Flickers.' );

	with_filter( 'wp_update_comment_data', fn ( array $data ) => array( 'comment_content' => 'Shines.' ) + $data, fn () => wp_update_comment( array( 'comment_ID' => $review, 'comment_content' => 'Glows.' ) ), 1 );
	expect( get_comment( $review )->comment_content )->toBe( 'Shines.' );
} );

it( 'reads a product that gets many reviews once an hour', function () {
	$lamp   = a_product( 'Lamp' );
	$others = array( a_product( 'Lamp' ), a_product( 'Lamp' ) );
	$review = fn ( int $id, string $text ) => fn () => wp_insert_comment( array( 'comment_post_ID' => $id, 'comment_type' => 'review', 'comment_approved' => 1, 'comment_content' => $text ) );

	expect( read_again( $review( $lamp, 'First' ) ) )->toBe( array( $lamp ) );

	foreach ( range( 1, 5 ) as $number ) {
		expect( read_again( $review( $lamp, "More $number" ) ) )->toBe( array() );
	}

	expect( read_again( $review( $others[0], 'First' ) ) )->toBe( array( $others[0] ) );

	$waiting = as_get_scheduled_actions( array( 'hook' => 'ikes_fast_site_search_for_woocommerce_reviews', 'status' => 'pending' ) );
	expect( $waiting )->toHaveCount( 1 );
	$action = reset( $waiting );
	expect( $action->get_schedule()->get_date()->getTimestamp() )->toBeGreaterThan( time() + 3500 )->toBeLessThan( time() + 3700 );
	expect( read_again( fn () => $action->execute() ) )->toBe( array( $lamp ) );
	shop_request_ends();
	expect( products( 'more 5' ) )->toBe( array( $lamp ) );
} );

// WooCommerce saves the product with the new number each time.
it( 'does not read a product again because its reviews are counted', function () {
	$lamp = a_product( 'Lamp' );
	a_review( $lamp, 'First' );
	$read = array();
	$note = function ( array $fields, array $post_ids ) use ( &$read ) {
		array_push( $read, ...$post_ids );
		return $fields;
	};

	with_filter( 'ikes_fast_site_search_batch_fields', $note, fn () => a_review( $lamp, 'Second' ) );
	expect( $read )->toBe( array() )->and( wc_get_product( $lamp )->get_review_count() )->toBe( 2 );
} );

it( 'is in the index soon after it is turned on, and out of it after it is turned off', function () {
	[ $shirt ] = a_shirt();

	do_action( 'deactivated_plugin', THIS_PLUGIN, false );
	new_shop_request( with_this_plugin: false );
	background_work();
	expect( products( 'quartz' ) )->toBe( array() )->and( products( 'shirt' ) )->toBe( array( $shirt ) );

	do_action( 'activated_plugin', THIS_PLUGIN, false );
	new_shop_request();
	background_work();
	expect( products( 'quartz' ) )->toBe( array( $shirt ) );
} );

it( 'leaves no work for later when it is turned off', function () {
	$lamp = a_product( 'Lamp' );
	a_review( $lamp, 'First' );
	a_review( $lamp, 'Second' );
	expect( as_has_scheduled_action( 'ikes_fast_site_search_for_woocommerce_reviews' ) )->toBeTrue();

	( new Plugin() )->boot( WP_PLUGIN_DIR . '/' . THIS_PLUGIN );
	do_action( 'deactivate_' . THIS_PLUGIN );
	expect( as_has_scheduled_action( 'ikes_fast_site_search_for_woocommerce_reviews' ) )->toBeFalse();
} );

it( 'does not read anything again for a comment that is no review', function ( Closure $comment ) {
	$lamp    = a_product( 'Lamp' );
	$comment = $comment( $lamp, a_review( $lamp, 'Glows.' ) );

	expect( read_again( function () use ( $comment ) {
		$id = wp_insert_comment( $comment + array( 'comment_approved' => 1, 'comment_content' => 'Thanks' ) );
		wp_update_comment( array( 'comment_ID' => $id, 'comment_content' => 'Other' ) );
		wp_delete_comment( $id, true );
	} ) )->toBe( array() );
} )->with( array(
	'a note'                      => fn ( int $lamp ) => array( 'comment_post_ID' => $lamp, 'comment_type' => 'note' ),
	'an answer to a review'       => fn ( int $lamp, int $review ) => array( 'comment_post_ID' => $lamp, 'comment_type' => 'comment', 'comment_parent' => $review ),
	'a review that is held'       => fn ( int $lamp ) => array( 'comment_post_ID' => $lamp, 'comment_type' => 'review', 'comment_approved' => 0 ),
	'a comment on a blog post'    => fn () => array( 'comment_post_ID' => wp_insert_post( array( 'post_title' => 'News', 'post_status' => 'publish' ) ), 'comment_type' => 'comment' ),
) );

it( 'searches the newest reviews of a product that has very many', function () {
	$lamp = a_product( 'Lamp' );

	foreach ( range( 1, 60 ) as $number ) {
		$GLOBALS['wpdb']->insert( $GLOBALS['wpdb']->comments, array( 'comment_post_ID' => $lamp, 'comment_type' => 'review', 'comment_approved' => '1', 'comment_content' => "Number wonder$number" . ( $number === 60 ? str_repeat( ' long', 300 ) . ' ending' : '' ) ) );
	}

	do_action( 'ikes_fast_site_search_reindex', $lamp );
	shop_request_ends();
	expect( products( 'wonder60' ) )->toBe( array( $lamp ) )
		->and( products( 'wonder11' ) )->toBe( array( $lamp ) )
		->and( products( 'wonder10' ) )->toBe( array() )
		->and( products( 'ending' ) )->toBe( array() );
} );

// Fast Site Search gives up to 500 posts at once.
it( 'reads products with very many variations without taking much memory', function () {
	global $wpdb;

	foreach ( range( 1, 200 ) as $number ) {
		$wpdb->insert( $wpdb->posts, array( 'post_type' => 'product', 'post_title' => "Part $number" ) );
		$ids[] = $wpdb->insert_id;
		$wpdb->insert( $wpdb->posts, array( 'post_type' => 'product_variation', 'post_parent' => $wpdb->insert_id ) );
	}

	// Each of these doubles the variations, so in the end a product has 64.
	foreach ( range( 1, 6 ) as $ignored ) {
		$wpdb->query( "INSERT INTO $wpdb->posts ( post_type, post_parent, post_title, post_content, post_excerpt, to_ping, pinged, post_content_filtered ) SELECT post_type, post_parent, '', '', '', '', '', '' FROM $wpdb->posts WHERE post_type = 'product_variation'" );
	}

	$wpdb->query( "INSERT INTO $wpdb->postmeta ( post_id, meta_key, meta_value ) SELECT ID, name, CONCAT( name, ID ) FROM $wpdb->posts JOIN ( SELECT '_price' AS name UNION SELECT '_sku' UNION SELECT '_global_unique_id' UNION SELECT '_variation_description' ) names WHERE post_type = 'product_variation'" );

	memory_reset_peak_usage();
	$before = memory_get_usage();
	$fields = apply_filters( 'ikes_fast_site_search_batch_fields', array(), $ids );

	expect( substr_count( $fields[ $ids[199] ]['product_variation_codes'], '_sku' ) )->toBe( 64 );
	expect( ( memory_get_peak_usage() - $before ) / 1048576 )->toBeLessThan( 20 );
} );

it( 'keeps the texts of a product when the database fails for a moment', function ( string $statement ) {
	[ $shirt ] = a_shirt();
	do_action( 'ikes_fast_site_search_reindex', $shirt );
	while_failing( $statement, fn () => shop_request_ends() );
	expect( products( 'quartz' ) )->toBe( array( $shirt ) );

	hourly_check();
	expect( products( 'quartz' ) )->toBe( array( $shirt ) )->and( index()->failures )->toBe( array() );
} )->with( array( '/post_parent IN/', '/_product_attributes/', '/GROUP_CONCAT/', '/exclude-from-search/' ) );

// As on WP Engine. WordPress then gives the rows of the statement before, and no error.
it( 'reads the reviews of many products where the host throws long statements away', function ( string $remark ) {
	global $wpdb;

	foreach ( range( 1, 50 ) as $number ) {
		$wpdb->insert( $wpdb->posts, array( 'post_type' => 'product', 'post_title' => "Lamp $number", 'comment_status' => 'open' ) );
		$lamps[] = $wpdb->insert_id;
	}

	$numbers = implode( ' UNION SELECT ', range( 1, 50 ) );
	$wpdb->query( "INSERT INTO $wpdb->comments ( comment_ID, comment_post_ID, comment_type, comment_content ) SELECT 1000000 + 50 * ID + n, ID, 'review', CONCAT( 'wonder', n ) FROM $wpdb->posts JOIN ( SELECT 1 AS n UNION SELECT $numbers ) numbers WHERE post_type = 'product'" );

	[ $fields, $thrown_away ] = without_long_selects( fn () => apply_filters( 'ikes_fast_site_search_batch_fields', array(), $lamps ), $remark );

	expect( $thrown_away )->toBe( array() );

	foreach ( $lamps as $lamp ) {
		expect( substr_count( $fields[ $lamp ]['product_reviews'], 'wonder' ) )->toBe( 50 );
	}
} )->with( array( 'nothing is left' => '', 'a remark is left' => '/* From [example.test] */' ) );

it( 'keeps the texts of a product when the host throws a statement away', function ( string $statement, string $left ) {
	[ $shirt ] = a_shirt();
	do_action( 'ikes_fast_site_search_reindex', $shirt );
	with_filter( 'query', fn ( string $sql ) => preg_match( $statement, $sql ) ? $left : $sql, fn () => shop_request_ends() );
	expect( products( 'quartz' ) )->toBe( array( $shirt ) )->and( index()->failures )->not->toBe( array() );

	hourly_check();
	expect( products( 'quartz' ) )->toBe( array( $shirt ) )->and( index()->failures )->toBe( array() );
} )->with( array( '/post_parent IN/', '/_product_attributes/', '/GROUP_CONCAT/', '/exclude-from-search/' ) )
	->with( array( 'nothing is left' => '', 'a remark is left' => '/* From [example.test] */' ) );

it( 'goes on when noting a change fails', function () {
	$lamp  = a_product( 'Lamp' );
	$break = fn () => throw new RuntimeException( 'Broken' );

	$warnings = with_filter( 'ikes_fast_site_search_reindex', $break, fn () => warnings_of( fn () => update_post_meta( $lamp, '_global_unique_id', '4006381333931' ) ), 1 );
	expect( $warnings )->toHaveCount( 1 )->and( get_post_meta( $lamp, '_global_unique_id', true ) )->toBe( '4006381333931' );
} );

// Whoever writes a filter forgets the return now and then. Fast Site Search goes on then.
it( 'goes on when the filter of somebody else returns nothing', function ( string $hook, bool $by_name, bool $by_barcode ) {
	$found = with_filter( $hook, fn () => null, function () {
		$lamp = a_product( 'Lamp', array( 'global_unique_id' => '4006381333931' ) );

		return array( products( 'lamp' ) === array( $lamp ), products( '4006381333931' ) === array( $lamp ) );
	}, 1 );

	expect( $found )->toBe( array( $by_name, $by_barcode ) );
} )->with( array(
	'then WordPress answers'            => array( 'ikes_fast_site_search_answers', true, false ),
	'then only this plugin adds fields' => array( 'ikes_fast_site_search_added_fields', true, true ),
	'then only this plugin adds texts'  => array( 'ikes_fast_site_search_batch_fields', true, true ),
	'then nothing is indexed'           => array( 'ikes_fast_site_search_post_ids', false, false ),
) );
