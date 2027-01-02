<?php

/**
 * What the tests of this plugin need beside the helpers of Fast Site Search.
 */

use Automattic\WooCommerce\Internal\ProductFilters\TaxonomyHierarchyData;
use IkesFastSiteSearchForWoocommerce\Plugin;

const THIS_PLUGIN = 'ikes-fast-site-search-for-woocommerce/ikes-fast-site-search-for-woocommerce.php';

/**
 * An empty shop with an empty index that is ready. It has two attributes: "Color" as WooCommerce makes them, and "Season"
 * with archive pages, which Fast Site Search indexes by itself.
 */
function empty_shop(): void {
	global $wpdb;

	$_GET                   = array();
	$_SERVER['REQUEST_URI'] = '/';
	$GLOBALS['post']        = null;

	foreach ( array( 'wc_product_meta_lookup', 'wc_product_attributes_lookup', 'actionscheduler_actions' ) as $table ) {
		$wpdb->query( "DELETE FROM $wpdb->prefix$table" );
	}

	foreach (
		array(
			'woocommerce_enable_reviews'                   => 'yes',
			'woocommerce_hide_out_of_stock_items'          => 'no',
			'woocommerce_attribute_lookup_enabled'         => 'yes',
			'woocommerce_attribute_lookup_direct_updates'  => 'yes',
			'woocommerce_coming_soon'                      => 'no',
			'woocommerce_default_catalog_orderby'          => 'menu_order',
			'show_on_front'                                => 'posts',
		) as $option => $value
	) {
		update_option( $option, $value );
	}

	new_shop_request();
	$attributes = array( 'color' => false, 'season' => true );

	foreach ( wc_get_attribute_taxonomies() as $attribute ) {
		if ( ! isset( $attributes[ $attribute->attribute_name ] ) ) {
			wc_delete_attribute( (int) $attribute->attribute_id );
		}
	}

	foreach ( $attributes as $slug => $has_archives ) {
		$id = wc_attribute_taxonomy_id_by_name( $slug );
		$id = $id ? wc_update_attribute( $id, array( 'name' => ucfirst( $slug ), 'has_archives' => $has_archives ) ) : wc_create_attribute( array( 'name' => ucfirst( $slug ), 'slug' => $slug, 'has_archives' => $has_archives ) );

		if ( is_wp_error( $id ) ) {
			throw new RuntimeException( $id->get_error_message() );
		}
	}

	new_shop_request();
	empty_site();
	WC_Install::create_terms();

	// The newer filters keep the tree of brands for the whole process.
	if ( class_exists( TaxonomyHierarchyData::class ) ) {
		wc_get_container()->get( TaxonomyHierarchyData::class )->clear_cache( 'product_brand' );
	}

	$wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE '\_transient\_%'" );
	wp_cache_flush();
	// WooCommerce's terms are in no post yet, but making them counts as a change.
	end_request();
}

/**
 * The start of a request. Nothing is remembered from the one before, and WooCommerce registers the attributes that the shop has
 * now.
 */
function new_shop_request( bool $with_this_plugin = true ): void {
	foreach ( $GLOBALS['wp_filter'] as $hook => $listeners ) {
		foreach ( $listeners->callbacks as $priority => $callbacks ) {
			foreach ( array_column( $callbacks, 'function' ) as $callback ) {
				if ( $callback instanceof Closure && str_starts_with( (string) ( new ReflectionFunction( $callback ) )->getClosureScopeClass()?->getName(), 'IkesFastSiteSearchForWoocommerce\\' ) ) {
					remove_filter( $hook, $callback, $priority );
				}
			}
		}
	}

	wp_cache_flush();
	array_map( unregister_taxonomy( ... ), array( 'product_type', ...array_filter( get_taxonomies(), fn ( string $name ) => str_starts_with( $name, 'pa_' ) ) ) );
	WC_Post_Types::register_taxonomies();
	// WooCommerce leaves these for the end of the process.
	WC()->query->remove_ordering_args();
	$GLOBALS['wc_deferred_product_sync'] = array();

	if ( $with_this_plugin ) {
		( new Plugin() )->start();
	}
}

/**
 * The end of a request that changed something, and the start of the next one.
 */
function shop_request_ends(): void {
	end_request();
	new_shop_request();
}

/**
 * Has the index take a hidden product, as it did before this plugin was turned on.
 */
function index_anyway( int $product_id ): void {
	with_filter(
		'ikes_fast_site_search_post_ids',
		fn ( array $post_ids ) => array( ...$post_ids, $product_id ),
		function () use ( $product_id ) {
			do_action( 'ikes_fast_site_search_reindex', $product_id );
			end_request();
		},
		PHP_INT_MAX
	);
}

/**
 * @param array<string, list<string>|WC_Product_Attribute> $attributes Values by name, such as "pa_color" or "Material".
 *
 * @return list<WC_Product_Attribute>
 */
function attributes( array $attributes, bool $for_variations = false ): array {
	$made = array();

	foreach ( $attributes as $name => $values ) {
		if ( $values instanceof WC_Product_Attribute ) {
			$made[] = $values;
			continue;
		}

		$attribute = new WC_Product_Attribute();
		$attribute->set_name( $name );
		$attribute->set_visible( true );
		$attribute->set_variation( $for_variations );

		if ( taxonomy_exists( $name ) ) {
			$attribute->set_id( wc_attribute_taxonomy_id_by_name( $name ) );
			$attribute->set_options( array_map( fn ( string $value ) => a_term( $value, $name ), $values ) );
		} else {
			$attribute->set_options( $values );
		}

		$made[] = $attribute;
	}

	return $made;
}

function a_term( string $name, string $taxonomy ): int {
	$term = term_exists( $name, $taxonomy ) ?: wp_insert_term( $name, $taxonomy );

	if ( is_wp_error( $term ) ) {
		throw new RuntimeException( $term->get_error_message() );
	}

	return (int) $term['term_id'];
}

/**
 * A product that is indexed, as if another request had saved it.
 *
 * @param array<string, mixed>                             $props      As WooCommerce calls them.
 * @param array<string, list<string>|WC_Product_Attribute> $attributes Values by name.
 */
function a_product( string $name, array $props = array(), array $attributes = array() ): int {
	$product = new WC_Product_Simple();
	$product->set_props( $props + array( 'name' => $name, 'status' => 'publish', 'regular_price' => '10', 'date_created' => '2020-01-01 00:00:00' ) );
	$product->set_attributes( attributes( $attributes ) );
	$product->save();
	shop_request_ends();

	return $product->get_id();
}

/**
 * A product with variations, one for each color.
 *
 * @param array<string, array<string, mixed>> $variations What WooCommerce calls the properties, by color.
 *
 * @return array{int, array<string, int>} Its ID, and those of its variations by color.
 */
function a_variable_product( string $name, array $variations, array $props = array() ): array {
	$product = new WC_Product_Variable();
	$product->set_props( $props + array( 'name' => $name, 'status' => 'publish', 'date_created' => '2020-01-01 00:00:00' ) );
	$product->set_attributes( attributes( array( 'pa_color' => array_keys( $variations ) ), for_variations: true ) );
	$product->save();
	$ids = array();

	foreach ( $variations as $color => $more ) {
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_attributes( array( 'pa_color' => sanitize_title( $color ) ) );
		$variation->set_props( $more + array( 'status' => 'publish', 'regular_price' => '10' ) );
		$variation->save();
		$ids[ $color ] = $variation->get_id();
	}

	shop_request_ends();

	return array( $product->get_id(), $ids );
}

function a_review( int $product_id, string $text, array $more = array() ): int {
	$id = (int) wp_insert_comment(
		$more + array(
			'comment_post_ID'  => $product_id,
			'comment_type'     => 'review',
			'comment_approved' => 1,
			'comment_author'   => 'Sam',
			'comment_content'  => $text,
		)
	);
	shop_request_ends();

	return $id;
}

/**
 * Leaves a product out of the search, as its owner does with the checkbox in the editor.
 */
function leave_out( int $product_id ): void {
	$user = get_current_user_id();
	wp_set_current_user( 1 );
	$request = new WP_REST_Request( 'POST', "/wp/v2/product/$product_id" );
	$request->set_body_params( array( 'ikes_fast_site_search_left_out' => true ) );
	$is_left_out = rest_do_request( $request )->get_data()['ikes_fast_site_search_left_out'] ?? null;
	wp_set_current_user( $user );
	expect( $is_left_out )->toBeTrue();
	shop_request_ends();
}

/**
 * Copies products as they are in the database, which takes a second for thousands. They are in the index after this.
 *
 * @param non-empty-list<int> $ids   The newest posts of the shop, one after the other.
 * @param int                 $times How often to have twice as many of them.
 */
function copy_products( array $ids, int $times ): void {
	global $wpdb;

	$first  = min( $ids );
	$many   = max( $ids ) - $first + 1;
	$tables = array(
		$wpdb->posts                                  => array( 'ID' ),
		$wpdb->postmeta                               => array( 'post_id' ),
		$wpdb->term_relationships                     => array( 'object_id' ),
		$wpdb->wc_product_meta_lookup                 => array( 'product_id' ),
		"{$wpdb->prefix}wc_product_attributes_lookup" => array( 'product_id', 'product_or_parent_id' ),
	);

	foreach ( range( 1, $times ) as $time ) {
		foreach ( $tables as $table => $keys ) {
			$columns = array_diff( $wpdb->get_col( "DESCRIBE $table" ), array( 'meta_id' ) );
			$values  = array_map( fn ( string $column ) => in_array( $column, $keys, true ) ? "`$column` + $many" : "`$column`", $columns );
			$last    = $first + $many - 1;
			$wpdb->query( "INSERT INTO $table (`" . implode( '`,`', $columns ) . '`) SELECT ' . implode( ',', $values ) . " FROM $table WHERE `$keys[0]` BETWEEN $first AND $last" );
		}

		$many *= 2;
	}

	wp_cache_flush();
	do_action( 'ikes_fast_site_search_reindex', range( $first, $first + $many - 1 ) );
	shop_request_ends();
	background_work();
	new_shop_request();
}

/**
 * @return list<int> The products that a visitor finds, the best first.
 */
function products( string $words, array $more = array() ): array {
	return found( $words, array( 'post_type' => 'product' ) + $more );
}

/**
 * Shows sold-out products last, as many shops do with a line in their theme. It changes every query, and takes for granted that
 * each has an order.
 */
function with_sold_out_last( Closure $work ): mixed {
	global $wpdb;

	return with_filter( 'posts_orderby', fn ( string $order ) => "( SELECT meta_value FROM $wpdb->postmeta WHERE post_id = $wpdb->posts.ID AND meta_key = '_stock_status' ) ASC, $order", $work );
}

/**
 * Has every search for all products first find 100,000 that are not there.
 *
 * @return float How much memory the work took on top of what was in use, in MB.
 */
function memory_with_very_many_found( Closure $work ): float {
	$add = static function ( ?array $found, WP_Query $search ) {
		$wants_all = $search->get( 'fields' ) === 'ids' && $search->get( 'nopaging' );

		return $wants_all ? array( ...range( 10_000_001, 10_100_000 ), ...( $found ?? $GLOBALS['wpdb']->get_col( $search->request ) ) ) : $found;
	};

	memory_reset_peak_usage();
	$before = memory_get_usage();
	// Fast Site Search gives what it has found at 10.
	with_filter( 'posts_pre_query', $add, $work, 11 );

	return ( memory_get_peak_usage() - $before ) / 1048576;
}

/**
 * The posts that the index is asked to read again while something happens.
 *
 * @return list<int>
 */
function read_again( Closure $work ): array {
	$asked = array();

	with_filter(
		'ikes_fast_site_search_reindex',
		function ( int|array $post_ids ) use ( &$asked ) {
			array_push( $asked, ...array_map( intval( ... ), (array) $post_ids ) );
			return $post_ids;
		},
		$work,
		1
	);

	return array_values( array_unique( $asked ) );
}

/**
 * A page of the shop, as a visitor opens it. From here on it is this page's query that widgets and blocks look at.
 *
 * @param array<string, string> $address What is in the address after the question mark.
 */
function open_page( array $address, bool $with_this_plugin = true ): WP_Query {
	new_shop_request( $with_this_plugin );

	return change_page( $address );
}

/**
 * The same, but in the request that was going on before.
 *
 * @param array<string, string> $address
 */
function change_page( array $address ): WP_Query {
	WC_Query::reset_chosen_attributes();

	$_GET                    = wp_slash( $address );
	$_SERVER['REQUEST_URI']  = '/?' . http_build_query( $address );
	$GLOBALS['wp_scripts']   = null;
	$GLOBALS['wp_query']     = new WP_Query();
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
	$GLOBALS['wp']->parse_request();
	$GLOBALS['wp']->query_posts();

	return $GLOBALS['wp_query'];
}

/**
 * @param array<string, string> $address What else is in the address.
 */
function results_page( string $words, array $address = array() ): WP_Query {
	return open_page( array( 's' => $words, 'post_type' => 'product' ) + $address );
}

/**
 * @return string The HTML of a widget on this page.
 */
function widget( string $class_name, array $settings = array() ): string {
	ob_start();
	the_widget( $class_name, $settings + array( 'title' => ' ' ) );

	return (string) ob_get_clean();
}

function text_of( string $html ): string {
	return trim( (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '<', ' <', $html ) ) ) ) );
}

/**
 * Opens a page in a process of its own, as a web server does.
 *
 * @param string                $address  Such as "/?post_type=product".
 * @param list<string>          $without  Plugins that are not there: "woocommerce/woocommerce.php".
 * @param array<string, string> $versions What other plugins say of themselves: array( 'WC_VERSION' => '1.0' ).
 *
 * @return array{html: string, files: list<string>, queries: list<string>, fields: list<string>} The page, the files that
 *     PHP loaded for it, the queries that WordPress made, and the fields that this plugin added.
 */
function page_alone( string $address, array $without = array(), array $versions = array() ): array {
	$process = proc_open( array( PHP_BINARY, __DIR__ . '/open-page.php', ABSPATH, $address, wp_json_encode( $without ), wp_json_encode( (object) $versions ) ), array( 1 => array( 'pipe', 'w' ) ), $pipes );
	$output  = explode( "\n", stream_get_contents( $pipes[1] ) );
	proc_close( $process );
	$page = json_decode( (string) end( $output ), true );

	return $page ?? throw new RuntimeException( "The page $address did not open: " . implode( "\n", array_slice( $output, -20 ) ) );
}
