<?php

namespace IkesFastSiteSearchForWoocommerce\Products\WordPress;

use IkesFastSiteSearchForWoocommerce\Plugin;
use IkesFastSiteSearchForWoocommerce\Products\Domain\ShownAttributes;
use IkesFastSiteSearchForWoocommerce\Products\Infrastructure\ProductTexts;
use WP_Post;

/**
 * Has products read again when something changes that ProductTexts reads, and only then.
 *
 * Fast Site Search reads a product by itself when WooCommerce saves it or one of its variations. But many imports and
 * tools write to the database without WooCommerce.
 */
final class ProductChanges {

	/** These are of products themselves, not only of their variations. Fast Site Search sees that a product's own code changes. */
	private const array OF_PRODUCTS = array( '_global_unique_id', '_product_attributes' );

	/**
	 * @var array<int, array<string, string>> What the taxonomies of attributes are called that get another slug in this request, by
	 *     site and by their old names.
	 */
	private array $renamed = array();

	/**
	 * @param mixed $before An empty text when it is new.
	 * @param mixed $after  An empty text when it is deleted.
	 */
	public function custom_field( int $post_id, string $key, mixed $before, mixed $after ): void {
		// Some tools write a code as a number, which comes back from the database as a text.
		$text    = static fn ( mixed $value ): string => (string) maybe_serialize( $value );
		$is_same = match ( $key ) {
			// Visitors only see variations with a price. Which price that is doesn't matter here.
			'_price'              => ( $text( $before ) === '' ) === ( $text( $after ) === '' ),
			'_product_attributes' => $this->show_the_same( $before, $after ),
			default               => $text( $before ) === $text( $after ),
		};

		$post = $is_same ? null : get_post( $post_id );

		if ( $post?->post_type === 'product_variation' && $post->post_status === 'publish' ) {
			$this->read_again( $post->post_parent );
		} elseif ( $post?->post_type === 'product' && in_array( $key, self::OF_PRODUCTS, true ) ) {
			$this->read_again( $post_id );
		}
	}

	private function show_the_same( mixed $before, mixed $after ): bool {
		$renamed = $this->renamed[ get_current_blog_id() ] ?? array();

		// Whether customers can choose between variations of this product would take a query. So it has to be the same either way.
		foreach ( array( true, false ) as $has_variations ) {
			if ( ! ShownAttributes::of( $before, $has_variations )->says_the_same_as( ShownAttributes::of( $after, $has_variations ), $renamed ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Custom fields are about to be deleted, maybe those of all posts at once.
	 *
	 * @param list<int> $meta_ids
	 */
	public function custom_fields_go( string $key, array $meta_ids ): void {
		$this->read_again( ProductTexts::with_custom_fields( $meta_ids, in_array( $key, self::OF_PRODUCTS, true ) ) );
	}

	/**
	 * An attribute of the shop gets another slug. WooCommerce writes the data of all products that have it again after this.
	 */
	public function attribute_slug( string $before, string $after ): void {
		$this->renamed[ get_current_blog_id() ][ "pa_$before" ] = "pa_$after";
	}

	/**
	 * A variation is turned on or off, or gets another product.
	 */
	public function variation( WP_Post $after, WP_Post $before ): void {
		$was_shown_by = $before->post_status === 'publish' ? $before->post_parent : 0;
		$is_shown_by  = $after->post_status === 'publish' ? $after->post_parent : 0;

		if ( $was_shown_by !== $is_shown_by ) {
			$this->read_again( array_values( array_filter( array( $was_shown_by, $is_shown_by ) ) ) );
		}
	}

	/**
	 * A product gets terms or loses them.
	 *
	 * @param array<int|string> $term_taxonomy_ids
	 */
	public function terms( int $post_id, array $term_taxonomy_ids, string $taxonomy ): void {
		// The other terms of this taxonomy are for the stock, the rating and the shop pages. This one is asked for by its name,
		// because some versions of WooCommerce take the ID from another site of a network.
		$matters = $taxonomy === 'product_visibility'
			? in_array( get_term_by( 'name', 'exclude-from-search', $taxonomy )->term_taxonomy_id ?? 0, array_map( intval( ... ), $term_taxonomy_ids ), true )
			: ProductTexts::is_ours( $taxonomy );

		if ( $matters ) {
			$this->read_again( $post_id );
		}
	}

	/**
	 * @param string $name What the term will be called.
	 */
	public function term_name( int $term_id, string $taxonomy, string $name ): void {
		if ( ProductTexts::is_ours( $taxonomy ) && $name !== get_term_field( 'name', $term_id, $taxonomy, 'raw' ) ) {
			$this->read_again( array_map( intval( ... ), (array) get_objects_in_term( $term_id, $taxonomy ) ) );
		}
	}

	/**
	 * Visitors see one more review. A product that gets many is read at once for the first, and once an hour for the others.
	 */
	public function review_appears( int $product_id ): void {
		$mark = "ikes_fast_site_search_for_woocommerce_reviews_$product_id";

		if ( ! get_transient( $mark ) ) {
			set_transient( $mark, 1, HOUR_IN_SECONDS );
			$this->read_again( $product_id );
		} elseif ( ! as_has_scheduled_action( Plugin::REVIEWS_EVENT, array( $product_id ) ) ) {
			as_schedule_single_action( time() + HOUR_IN_SECONDS, Plugin::REVIEWS_EVENT, array( $product_id ) );
		}
	}

	/**
	 * Visitors don't see a review any more, or not as it was. There may be a good reason for that, so it doesn't wait.
	 */
	public function review_goes( int $product_id ): void {
		$this->read_again( $product_id );
	}

	/**
	 * @param int|list<int> $product_ids
	 */
	private function read_again( int|array $product_ids ): void {
		if ( $product_ids ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Fast Site Search documents it.
			do_action( 'ikes_fast_site_search_reindex', $product_ids );
		}
	}
}
