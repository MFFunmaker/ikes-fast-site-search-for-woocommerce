<?php

namespace IkesFastSiteSearchForWoocommerce\Searching\WordPress;

use WP_Query;
use WP_REST_Request;

/**
 * Lets a request to the Store API find what the pages of the shop find. By itself it only looks at names and codes.
 *
 * Shops with a front end of their own use it, blocks that load products in the browser, and AI shopping agents. The other
 * conditions of a request, its order and its pages stay WooCommerce's.
 */
final readonly class StoreApi {

	/** What the older filter blocks send along when the page doesn't show the best first. They leave out its order. */
	public const string SORTED = 'ikes_fast_site_search_sorted';

	/** What they send along on the page of a category and the like: its terms, by taxonomy. */
	public const string WITHIN = 'ikes_fast_site_search_within';

	/** What a request can have and still ask for everything that was found. */
	private const array NO_FILTERS = array( 'search', 'page', 'per_page', 'offset', 'order', 'orderby', self::SORTED, 'context', 'rest_route', '_fields', '_locale' );

	/** So many bytes WP_Query takes as a search, together with the slashes. */
	private const int LONGEST = 1600;

	/**
	 * @param string               $asked           What the request has as its search.
	 * @param string               $words           The words to look for.
	 * @param list<int>|null       $found           All products with these words, where the search alone can't answer the request.
	 * @param array<string, mixed> $within          The terms of the page, by taxonomy. The list keeps to them already.
	 * @param bool                 $is_by_wordpress Whether WordPress answers this search, and not Fast Site Search.
	 * @param bool                 $best_first      Whether to give the best first. Otherwise the request says how to sort them,
	 *                                              or nobody sees them.
	 * @param bool                 $counts          Whether the products are only counted.
	 */
	private function __construct(
		private FoundProducts $products,
		private string $asked,
		private string $words,
		private ?array $found,
		private array $within,
		private bool $is_by_wordpress,
		private bool $best_first,
		private bool $counts,
	) {}

	/**
	 * @param WP_REST_Request $request Asks for products, or how many there are of each kind. It isn't answered yet.
	 *
	 * @return self|null Null when WooCommerce has to answer it alone.
	 */
	public static function for( WP_REST_Request $request, string $words ): ?self {
		// These can be for variations, which are not in the index themselves.
		if ( $request['type'] === 'variation' || ! empty( $request['sku'] ) || ! empty( $request['slug'] ) ) {
			return null;
		}

		// WordPress doesn't search for so much text, and would give all products.
		if ( strlen( wp_slash( $words ) ) > self::LONGEST ) {
			return null;
		}

		$products        = new FoundProducts();
		$address         = $request->get_query_params();
		$counts          = str_ends_with( $request->get_route(), '/collection-data' );
		$best_first      = ! array_intersect_key( $address, array_flip( array( 'order', 'orderby', self::SORTED ) ) );
		$within          = array_intersect_key( (array) $request[ self::WITHIN ], array_flip( get_object_taxonomies( 'product' ) ) );
		$with_sold_out   = ! empty( $request['stock_status'] );
		$asked           = $words;
		$found           = null;
		$is_by_wordpress = false;

		if ( $products->is_answered( $words ) ) {
			// Within a filter, a search also finds products with only some of the words when few have all. Agents send
			// their filters in the body.
			if ( $counts || array_diff_key( $address, array_flip( self::NO_FILTERS ) ) || ! empty( $request['filters'] ) ) {
				$found = $products->all( $words, $best_first, $within, $with_sold_out );
			}
		} elseif ( $products->is_answered( 'product' ) ) {
			// It answers others, so this one has quotation marks or a minus. WordPress answers those in the shop.
			$found           = $counts ? $products->by_wordpress( $words, $within, $with_sold_out ) : null;
			$is_by_wordpress = true;
		} else {
			return null;
		}

		if ( $counts ) {
			// WooCommerce keeps some of the numbers for a day, by the conditions of the request. So they have to tell the list.
			$asked .= ' ' . md5( implode( ',', (array) $found ) );
			$request->set_param( 'search', $asked );
		}

		return new self( $products, $asked, $words, $found, $within, $is_by_wordpress, $best_first && ! $counts, $counts );
	}

	/**
	 * Replaces the search that WooCommerce has for the Store API.
	 *
	 * @param WP_Query $query Any that runs while the request is answered, before it does.
	 */
	public function search( WP_Query $query ): void {
		$words = $query->get( 'search' );

		if ( ! is_string( $words ) || trim( $words ) !== $this->asked || (array) $query->get( 'post_type' ) !== array( 'product' ) ) {
			return;
		}

		$query->set( 'search', '' );

		// With "orderby=include", the request has a list in the order that it wants.
		$as_wanted = $query->get( 'orderby' ) === 'post__in';
		$found     = $this->found === null ? null : FoundProducts::narrowed( $this->found, (array) $query->get( 'post__in' ), (array) $query->get( 'post__not_in' ), $as_wanted );
		$fits      = $found !== null && $this->products->fit_in_a_statement( $found );

		// A list is in the right order too, but a database takes seconds to sort by a list of many thousands.
		if ( ! $fits || $this->best_first ) {
			$query->set( 's', wp_slash( $this->words ) );
		}

		// Fast Site Search keeps a long list out of the statement as long as it gives the best first.
		if ( $fits || ( $found !== null && $this->best_first ) ) {
			$query->set( 'post__in', $found );
		} else {
			$this->search_without_list( $query );
		}

		if ( $this->best_first ) {
			// Without an order, WordPress gives the best first when there is a word to look for. Asked for "relevance", it writes
			// a broken statement when all words are excluded.
			$query->set( 'orderby', '' );
		}
	}

	private function search_without_list( WP_Query $query ): void {
		// WooCommerce itself leaves out what is sold out, where the shop hides that.
		$query->set( 'tax_query', array_filter( array( $query->get( 'tax_query' ), FoundProducts::not_hidden( true ) ) ) );

		if ( $this->counts ) {
			array_map( $query->set( ... ), array_keys( $this->within ), $this->within );
			$query->set( 'orderby', FoundProducts::ANY_ORDER );
		}

		// Here WordPress answers, which gives customers products with a password too. The index has none. To count, WooCommerce
		// takes the statement, and Fast Site Search would write the list into it that is too long.
		if ( $this->counts || $this->is_by_wordpress ) {
			$query->set( 'has_password', false );
		}
	}
}
