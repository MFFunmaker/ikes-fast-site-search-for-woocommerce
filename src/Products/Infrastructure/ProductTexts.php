<?php

namespace IkesFastSiteSearchForWoocommerce\Products\Infrastructure;

use IkesFastSiteSearchForWoocommerce\Products\Domain\ShownAttributes;
use RuntimeException;

/**
 * Reads what visitors see of products and Fast Site Search doesn't read itself, for many products at once.
 */
final readonly class ProductTexts {

	/** The field for each custom field of a variation. */
	private const array OF_VARIATIONS = array(
		'_sku'                   => 'product_variation_codes',
		'_global_unique_id'      => 'product_barcodes',
		'_variation_description' => 'product_variation_descriptions',
	);

	/** So many posts are read at once. A product can have hundreds of variations, and all their texts are in memory then. */
	private const int AT_ONCE = 50;

	/** So many reviews of a product are read, the newest. Some products have thousands. */
	private const int REVIEWS = 50;

	/** So many characters of each. */
	private const int REVIEW_LENGTH = 1000;

	/** So many IDs fit into one statement. Some hosts throw it away when it has more than 16,384 bytes. */
	private const int IDS_AT_ONCE = 1000;

	/**
	 * Whether this is an attribute of the shop without pages of its own. The others are public taxonomies, and Fast Site
	 * Search reads those itself.
	 */
	public static function is_ours( string $taxonomy ): bool {
		return wc_get_attribute( wc_attribute_taxonomy_id_by_name( $taxonomy ) )?->has_archives === false;
	}

	/**
	 * @param list<int> $meta_ids       Custom fields with one of the names that the index has.
	 * @param bool      $is_of_products Whether it also matters when products have them themselves, and not only their variations.
	 *
	 * @return list<int> The products whose texts they are.
	 */
	public static function with_custom_fields( array $meta_ids, bool $is_of_products ): array {
		global $wpdb;

		$products = array();

		foreach ( array_chunk( $meta_ids, self::IDS_AT_ONCE ) as $some ) {
			$rows = self::rows(
				"SELECT DISTINCT IF( p.post_type = 'product', p.ID, p.post_parent ) AS id FROM %i m JOIN %i p ON p.ID = m.post_id
				WHERE m.meta_id IN (" . self::marks( $some, '%d' ) . ") AND m.meta_value <> ''
				AND ( ( p.post_type = 'product_variation' AND p.post_status = 'publish' ) OR ( p.post_type = 'product' AND %d ) )",
				array( $wpdb->postmeta, $wpdb->posts, ...$some, (int) $is_of_products )
			);

			$products += array_column( $rows, 'id', 'id' );
		}

		return array_map( intval( ... ), array_values( $products ) );
	}

	/**
	 * @param list<int> $post_ids
	 *
	 * @return list<int> Without the products that are hidden from searches.
	 */
	public function searchable( array $post_ids ): array {
		global $wpdb;

		if ( ! $post_ids ) {
			return array();
		}

		// By the name of the term, because some versions of WooCommerce take the ID from another site of a network.
		$hidden = self::rows(
			'SELECT r.object_id AS id FROM %i r
			JOIN %i x ON x.term_taxonomy_id = r.term_taxonomy_id
			JOIN %i t ON t.term_id = x.term_id
			WHERE r.object_id IN (' . self::marks( $post_ids, '%d' ) . ") AND x.taxonomy = 'product_visibility' AND t.name = 'exclude-from-search'",
			array( $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms, ...$post_ids )
		);

		return array_values( array_diff( $post_ids, array_column( $hidden, 'id' ) ) );
	}

	/**
	 * @param array<int, array<string, string>> $fields   Texts by post and field.
	 * @param list<int>                         $post_ids
	 *
	 * @return array<int, array<string, string>> With those of the products among the posts.
	 */
	public function add( array $fields, array $post_ids ): array {
		foreach ( array_chunk( $post_ids, self::AT_ONCE ) as $some ) {
			$texts = array();

			foreach ( $this->texts( $some ) as [ $product_id, $field, $text ] ) {
				// As a key, because variations often share a description.
				$texts[ (int) $product_id ][ $field ][ $text ] = true;

				if ( $field === 'product_barcodes' ) {
					// An ISBN has more dashes than Fast Site Search takes for one word, and many people type it without them.
					$texts[ (int) $product_id ][ $field ][ str_replace( '-', '', $text ) ] = true;
				}
			}

			foreach ( $texts as $product_id => $of_product ) {
				foreach ( $of_product as $field => $parts ) {
					$fields[ $product_id ][ $field ] = implode( "\n", array_keys( $parts ) );
				}
			}
		}

		return $fields;
	}

	/**
	 * @param non-empty-list<int> $post_ids
	 *
	 * @return iterable<array{string, string, string}> The ID of a product, a field and a text.
	 */
	private function texts( array $post_ids ): iterable {
		$products = self::rows(
			"SELECT ID AS id, comment_status FROM %i WHERE post_type = 'product' AND ID IN (" . self::marks( $post_ids, '%d' ) . ')',
			array( $GLOBALS['wpdb']->posts, ...$post_ids )
		);

		if ( ! $products ) {
			return;
		}

		$ids        = array_column( $products, 'id' );
		$variations = $this->variations( $ids );

		foreach ( $variations as $row ) {
			if ( isset( self::OF_VARIATIONS[ $row->name ] ) ) {
				yield array( $row->id, self::OF_VARIATIONS[ $row->name ], $row->text );
			}
		}

		yield from $this->barcodes_and_attributes( $ids, array_column( $variations, 'id', 'id' ) );

		if ( wc_reviews_enabled() ) {
			yield from $this->reviews( array_column( wp_list_filter( $products, array( 'comment_status' => 'open' ) ), 'id' ) );
		}
	}

	/**
	 * @param non-empty-list<string> $product_ids
	 *
	 * @return list<object{id: string, variation: string, name: string, text: string}> The custom fields of variations that
	 *     visitors see, with the ID of the product.
	 */
	private function variations( array $product_ids ): array {
		global $wpdb;

		$rows = self::rows(
			'SELECT v.post_parent AS id, v.ID AS variation, m.meta_id, m.meta_key AS name, m.meta_value AS text
			FROM %i v JOIN %i m ON m.post_id = v.ID
			WHERE v.post_parent IN (' . self::marks( $product_ids, '%d' ) . ") AND v.post_type = 'product_variation' AND v.post_status = 'publish'
			AND m.meta_key IN ('_price', '_sku', '_global_unique_id', '_variation_description')",
			array( $wpdb->posts, $wpdb->postmeta, ...$product_ids )
		);
		$rows = self::first_of_each( $rows, 'variation' );

		// One without a price is not for sale, and the shop doesn't show it.
		$for_sale = array_column( wp_list_filter( $rows, array( 'name' => '_price' ) ), 'id', 'variation' );

		return array_filter( $rows, fn ( object $row ) => isset( $for_sale[ $row->variation ] ) );
	}

	/**
	 * @param non-empty-list<string> $product_ids
	 * @param array<string, string>  $with_variations Those that have variations, as keys.
	 *
	 * @return iterable<array{string, string, string}>
	 */
	private function barcodes_and_attributes( array $product_ids, array $with_variations ): iterable {
		global $wpdb;

		$rows  = self::rows(
			'SELECT post_id AS id, meta_id, meta_key AS name, meta_value AS text FROM %i
			WHERE post_id IN (' . self::marks( $product_ids, '%d' ) . ") AND meta_key IN ('_global_unique_id', '_product_attributes')",
			array( $wpdb->postmeta, ...$product_ids )
		);
		$shown = array();

		foreach ( self::first_of_each( $rows, 'id' ) as $row ) {
			if ( $row->name === '_global_unique_id' ) {
				yield array( $row->id, 'product_barcodes', $row->text );
			}

			if ( $row->name !== '_product_attributes' ) {
				continue;
			}

			// Attributes are lists of texts and numbers. An object among them would run code of its class.
			$data              = @unserialize( trim( $row->text ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- WooCommerce writes it so, and data that is broken says nothing.
			$attributes        = ShownAttributes::of( $data, isset( $with_variations[ $row->id ] ) );
			$shown[ $row->id ] = $attributes->taxonomies;

			foreach ( $attributes->texts as $text ) {
				yield array( $row->id, 'product_attributes', $text );
			}
		}

		$ours = array_filter( array_unique( array_merge( ...array_values( $shown ) ) ), self::is_ours( ... ) );

		if ( ! $ours ) {
			return;
		}

		// An import can leave hundreds of attributes, and their names would make the statement too long for some hosts.
		$terms = self::rows(
			'SELECT r.object_id AS id, x.taxonomy, t.name AS text FROM %i r
			JOIN %i x ON x.term_taxonomy_id = r.term_taxonomy_id
			JOIN %i t ON t.term_id = x.term_id
			WHERE r.object_id IN (' . self::marks( $shown, '%d' ) . ') AND x.taxonomy LIKE %s',
			array( $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms, ...array_keys( $shown ), 'pa\\_%' )
		);

		foreach ( $terms as $row ) {
			if ( in_array( $row->taxonomy, $ours, true ) && in_array( $row->taxonomy, $shown[ $row->id ], true ) ) {
				yield array( $row->id, 'product_attributes', $row->text );
			}
		}
	}

	/**
	 * @param list<string> $product_ids Products that show their reviews.
	 *
	 * @return iterable<array{string, string, string}>
	 */
	private function reviews( array $product_ids ): iterable {
		global $wpdb;

		// What a review is, Plugin::is_review() decides in the same way.
		$newest = $product_ids ? self::rows(
			"SELECT SUBSTRING_INDEX( GROUP_CONCAT( comment_ID ORDER BY comment_ID DESC ), ',', %d ) AS ids FROM %i
			WHERE comment_post_ID IN (" . self::marks( $product_ids, '%d' ) . ") AND comment_approved = '1' AND comment_type IN ('review', 'comment', '') AND comment_parent = 0
			GROUP BY comment_post_ID",
			array( self::REVIEWS, $wpdb->comments, ...$product_ids )
		) : array();

		if ( ! $newest ) {
			return;
		}

		$ids = explode( ',', implode( ',', array_column( $newest, 'ids' ) ) );

		foreach ( array_chunk( $ids, self::IDS_AT_ONCE ) as $some ) {
			foreach ( self::rows( 'SELECT comment_post_ID AS id, LEFT( comment_content, %d ) AS text FROM %i WHERE comment_ID IN (' . self::marks( $some, '%d' ) . ')', array( self::REVIEW_LENGTH, $wpdb->comments, ...$some ) ) as $row ) {
				yield array( $row->id, 'product_reviews', $row->text );
			}
		}
	}

	/**
	 * WordPress only gives the first custom field that a post has with exactly this name, and so that is the one that visitors see.
	 * An import can leave several, and for most databases "_SKU" is the same name as "_sku".
	 *
	 * @param list<object{meta_id: string, name: string, text: string|null}> $rows
	 * @param string                                                         $post What the ID of the post is called in them.
	 *
	 * @return list<object> The first of each, when there is something in it.
	 */
	private static function first_of_each( array $rows, string $post ): array {
		$first = array();

		foreach ( $rows as $row ) {
			$key = "{$row->$post} $row->name";

			if ( (int) $row->meta_id < (int) ( $first[ $key ]->meta_id ?? PHP_INT_MAX ) ) {
				$first[ $key ] = $row;
			}
		}

		return array_values( array_filter( $first, fn ( object $row ) => (string) $row->text !== '' ) );
	}

	/**
	 * @param string           $sql    With a placeholder for each value.
	 * @param list<int|string> $values
	 *
	 * @return list<object>
	 *
	 * @throws RuntimeException When the database fails. Otherwise products would lose their texts because a connection was
	 *                          lost. Fast Site Search tries these posts again later.
	 */
	private static function rows( string $sql, array $values ): array {
		global $wpdb;

		// When the host or another plugin throws the statement away, WordPress gives the rows of the one before. This is no row.
		$none              = array( null );
		$wpdb->last_result = $none;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- It is prepared here, and the index keeps what is read.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $values ) );

		// A remark that somebody has added may be left of it. MariaDB finds nothing for that.
		if ( $rows === $none || ( ! $rows && preg_match( '~^(?:\s|/\*.*?\*/)+$~s', (string) $wpdb->last_query ) ) ) {
			throw new RuntimeException( "Ike's Fast Site Search for WooCommerce: another plugin or the host has kept a statement from the database" );
		}

		if ( $wpdb->last_error !== '' ) {
			throw new RuntimeException( esc_html( "Ike's Fast Site Search for WooCommerce: $wpdb->last_error" ) );
		}

		return $rows;
	}

	/**
	 * @param array<mixed> $values
	 *
	 * @return string A placeholder for each: "%d,%d,%d".
	 */
	private static function marks( array $values, string $mark ): string {
		return implode( ',', array_fill( 0, count( $values ), $mark ) );
	}
}
