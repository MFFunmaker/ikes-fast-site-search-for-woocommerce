<?php

namespace IkesFastSiteSearchForWoocommerce\Searching\WordPress;

use WP_Query;
use WP_REST_Request;

/**
 * Lets the Store API find what the pages of the shop find. By itself it only looks at names and codes.
 *
 * Shops with a front end of their own use it, blocks that load products in the browser, and AI shopping agents. The other
 * conditions of a request, its order and its pages stay WooCommerce's.
 */
final class StoreApi {

	/** What the older filter blocks send along when the page doesn't show the best first. They leave out its order. */
	public const string SORTED = 'ikes_fast_site_search_sorted';

	/** What they send along on the page of a category and the like: its terms, by taxonomy. */
	public const string WITHIN = 'ikes_fast_site_search_within';

	/** What a request can have and still ask for everything that was found. */
	private const array NO_FILTERS = array( 'search', 'page', 'per_page', 'offset', 'order', 'orderby', self::SORTED, 'context', 'rest_route', '_fields', '_locale' );

	/** So many bytes WP_Query takes as a search, together with the slashes. */
	private const int LONGEST = 1600;

	/** What the request that is being answered has as its search. */
	private string $asked = '';

	/** The words to look for. */
	private string $words = '';

	/** @var list<int>|null All products with these words, where the search alone can't answer the request. */
	private ?array $found = null;

	/** @var array<string, mixed> The terms of the page, by taxonomy, when there is no list that keeps to them. */
	private array $within = array();

	/** Whether WordPress answers this search, and not Fast Site Search. */
	private bool $is_by_wordpress = false;

	/** Whether to give the best first. Otherwise the request says how to sort them, or nobody sees them. */
	private bool $best_first = false;

	/** Whether the products are only counted. */
	private bool $counts = false;

	public function __construct(
		private readonly FoundProducts $products,
	) {}

	public function boot(): void {
		add_action( 'pre_get_posts', $this->search( ... ) );
	}

	/**
	 * Before a request is answered that asks for products, or how many there are of each kind.
	 */
	public function prepare( WP_REST_Request $request, string $words ): void {
		$this->asked = '';

		// These can be for variations, which are not in the index themselves.
		if ( $request['type'] === 'variation' || ! empty( $request['sku'] ) || ! empty( $request['slug'] ) ) {
			return;
		}

		// WordPress doesn't search for so much text, and would give all products.
		if ( strlen( wp_slash( $words ) ) > self::LONGEST ) {
			return;
		}

		$address               = $request->get_query_params();
		$counts                = str_ends_with( $request->get_route(), '/collection-data' );
		$best_first            = ! array_intersect_key( $address, array_flip( array( 'order', 'orderby', self::SORTED ) ) );
		$within                = array_intersect_key( (array) $request[ self::WITHIN ], array_flip( get_object_taxonomies( 'product' ) ) );
		$with_sold_out         = ! empty( $request['stock_status'] );
		$asked                 = $words;
		$this->found           = null;
		$this->within          = array();
		$this->is_by_wordpress = false;

		if ( $this->products->is_answered( $words ) ) {
			// Within a filter, a search also finds products with only some of the words when few have all. Agents send
			// their filters in the body.
			if ( $counts || array_diff_key( $address, array_flip( self::NO_FILTERS ) ) || ! empty( $request['filters'] ) ) {
				$this->found = $this->products->all( $words, $best_first, $within, $with_sold_out );
			}
		} elseif ( $this->products->is_answered( 'product' ) ) {
			// It answers others, so this one has quotation marks or a minus. WordPress answers those in the shop.
			$this->found           = $counts ? $this->products->by_wordpress( $words, $within, $with_sold_out ) : null;
			$this->is_by_wordpress = true;
		} else {
			return;
		}

		if ( $counts ) {
			// WooCommerce keeps some of the numbers for a day, by the conditions of the request. So they have to tell the list.
			$asked .= ' ' . md5( implode( ',', (array) $this->found ) );
			$request->set_param( 'search', $asked );
		}

		if ( $this->found !== null && ! $this->products->fit_in_a_statement( $this->found ) ) {
			// Then the words are in the query instead. Fast Site Search has WordPress answer where its own list is too long as well.
			$this->found  = null;
			$this->within = $within;
		}

		$this->best_first = $best_first && ! $counts;
		$this->counts     = $counts;
		$this->asked      = $asked;
		$this->words      = $words;
	}

	/**
	 * Replaces the search that WooCommerce has for the Store API.
	 */
	private function search( WP_Query $query ): void {
		$words = $query->get( 'search' );

		if ( $this->asked === '' || ! is_string( $words ) || trim( $words ) !== $this->asked ) {
			return;
		}

		$query->set( 'search', '' );

		if ( $this->found === null ) {
			// WooCommerce itself leaves out what is sold out, where the shop hides that.
			$query->set( 'tax_query', array_filter( array( $query->get( 'tax_query' ), FoundProducts::not_hidden( true ) ) ) );
			array_map( $query->set( ... ), array_keys( $this->within ), $this->within );

			if ( $this->is_by_wordpress ) {
				// WordPress gives customers products with a password too. The index has none.
				$query->set( 'has_password', false );
			}
		} else {
			// With "orderby=include", the request has a list in the order that it wants.
			$as_wanted = $query->get( 'orderby' ) === 'post__in';
			$query->set( 'post__in', FoundProducts::narrowed( $this->found, (array) $query->get( 'post__in' ), (array) $query->get( 'post__not_in' ), $as_wanted ) );
		}

		// A list is in the right order too, but a database takes seconds to sort by a list of many thousands.
		if ( $this->found === null || $this->best_first ) {
			$query->set( 's', wp_slash( $this->words ) );
		}

		if ( $this->best_first ) {
			// Without an order, WordPress gives the best first when there is a word to look for. Asked for "relevance", it writes
			// a broken statement when all words are excluded.
			$query->set( 'orderby', '' );
		} elseif ( $this->counts ) {
			// For an order, Fast Site Search would write its list into the statement a second time.
			$query->set( 'orderby', 'none' );
		}
	}
}
