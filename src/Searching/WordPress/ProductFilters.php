<?php

namespace IkesFastSiteSearchForWoocommerce\Searching\WordPress;

use Closure;
use WC_Query;
use WP_Query;

/**
 * Lets the filters next to the results count what the page has found.
 *
 * WooCommerce's older widgets search again, each for itself and with WordPress's kind of search. The older blocks count
 * all products of the shop. The newer blocks do use the index, but they ask for no order. Then products with only some of
 * the words are not found, and the page can show many that they don't count.
 */
final class ProductFilters {

	/** What can be in the address of a page that shows everything that was found. */
	private const array NO_FILTERS = array( 's', 'post_type', 'orderby', 'order', 'paged' );

	private const string NEWER_BLOCKS = 'woocommerce/product-filters';

	/** Marks the query of the page when it has the list. Copies of it have the mark as well. */
	private const string HAS_LIST = 'ikes_fast_site_search_for_woocommerce_has_list';

	/** What the visitor typed. */
	private readonly string $words;

	/** What was found, for all filters of this page. */
	private readonly FoundProducts $products;

	/** @var list<array{string, Closure, int, int}> What add_filter() got. */
	private array $listeners = array();

	/** @var list<int>|null The list of what was found that the page's query got. */
	private ?array $narrowed = null;

	/**
	 * @param WP_Query $page The query of a page with results, before it runs.
	 */
	public function __construct(
		private readonly WP_Query $page,
	) {
		$this->products = new FoundProducts();

		// WordPress takes the slashes away in the same way, and decodes words from the path of an address. But it does so only
		// when it searches.
		$words       = (string) wp_unslash( $page->get( 's' ) );
		$this->words = empty( $_GET['s'] ) ? urldecode( $words ) : $words; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- It only matters whether it is there.
	}

	public function boot(): void {
		// A filter that a visitor chooses may only take products away. Without the list it can bring others: when few
		// products have all of the words, a search also finds those that have some. WordPress finds only those with all.
		if ( array_diff_key( $_GET, array_flip( self::NO_FILTERS ) ) && $this->found_by_index() !== null ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only their names are looked at.
			$this->narrow();
		}

		$this->listeners = array(
			array( 'woocommerce_get_filtered_term_product_counts_query', $this->count_terms( ... ), 10, 1 ),
			array( 'woocommerce_price_filter_sql', $this->count_prices( ... ), 10, 1 ),
			array( 'query', $this->count_ratings( ... ), 10, 1 ),
			array( 'pre_render_block', $this->prepare_newer_blocks( ... ), 10, 2 ),
			array( 'wp_enqueue_scripts', $this->tell_older_blocks( ... ), 10, 1 ),
		);

		foreach ( $this->listeners as $listener ) {
			add_filter( ...$listener );
		}
	}

	/**
	 * When the page is made for something else after all.
	 */
	public function stop(): void {
		foreach ( $this->listeners as [ $hook, $listener, $priority ] ) {
			remove_filter( $hook, $listener, $priority );
		}
	}

	/**
	 * @return list<int>|null See FoundProducts::all().
	 */
	private function found_by_index(): ?array {
		return $this->products->all( $this->words, $this->page->get( 'orderby' ) === 'relevance', (array) $this->page->query );
	}

	/**
	 * @return list<int>|null Null when Fast Site Search answers no searches.
	 */
	private function found(): ?array {
		return $this->found_by_index() ?? $this->products->by_wordpress( $this->words, (array) $this->page->query );
	}

	/**
	 * @return non-empty-list<int> All of these that other plugins have left on the page.
	 */
	private function on_page(): array {
		$wanted = (array) $this->page->get( 'post__in' );

		// Each filter asks, and going through 100,000 products takes a while.
		return $wanted === $this->narrowed ? $wanted : FoundProducts::narrowed( (array) $this->found(), $wanted, (array) $this->page->get( 'post__not_in' ) );
	}

	private function narrow(): void {
		if ( $this->found() === null ) {
			return;
		}

		$on_page = $this->on_page();

		if ( $this->products->fit_in_a_statement( $on_page ) ) {
			$this->narrowed = $on_page;
			$this->page->set( 'post__in', $on_page );
			$this->page->set( self::HAS_LIST, true );
		}
	}

	/**
	 * For the widgets of attributes and brands.
	 *
	 * @param array<string, string> $query The parts of a statement.
	 *
	 * @return array<string, string>
	 */
	private function count_terms( array $query ): array {
		$words = WC_Query::get_main_search_query_sql();

		// The widget of brands doesn't look at the words at all.
		if ( $words !== '' && ! str_contains( $query['where'], $words ) && $this->found() !== null ) {
			$query['where'] .= " AND $words";
		}

		$query['where'] = $this->replace_words( $query['where'], $words, implode( ' ', array( 'where' => '' ) + $query ) );

		return $query;
	}

	private function count_prices( mixed $sql ): mixed {
		return is_string( $sql ) ? $this->replace_words( $sql, WC_Query::get_main_search_query_sql() ) : $sql;
	}

	/**
	 * The widget of ratings has no filter of its own, so this sees all statements.
	 */
	private function count_ratings( mixed $sql ): mixed {
		global $wpdb;

		if ( ! is_string( $sql ) || ! str_starts_with( $sql, "SELECT COUNT( DISTINCT $wpdb->posts.ID ) FROM $wpdb->posts " ) ) {
			return $sql;
		}

		return $this->replace_words( $sql, $wpdb->remove_placeholder_escape( WC_Query::get_main_search_query_sql() ) );
	}

	/**
	 * Puts the list in their place. When the statement is too long for this host then, WooCommerce counts in its own way.
	 *
	 * @param string $words WooCommerce's conditions on the words.
	 * @param string $rest  What else is in the statement.
	 */
	private function replace_words( string $sql, string $words, string $rest = '' ): string {
		if ( $words === '' || ! str_contains( $sql, $words ) || $this->found() === null ) {
			return $sql;
		}

		$with_list = str_replace( $words, "{$GLOBALS['wpdb']->posts}.ID IN (" . implode( ',', $this->on_page() ) . ')', $sql );

		return $this->products->is_taken( $with_list . $rest ) ? $with_list : $sql;
	}

	/**
	 * They count for the conditions of the page's query, and keep the numbers for these conditions.
	 *
	 * @param array<string, mixed> $block
	 */
	private function prepare_newer_blocks( mixed $html, array $block ): mixed {
		if ( ( $block['blockName'] ?? '' ) === self::NEWER_BLOCKS ) {
			$this->narrow();
		}

		return $html;
	}

	/**
	 * Their queries are copies of the page's, with the list. So they needn't search again.
	 *
	 * @param WP_Query $query Any other than the page's, before it runs.
	 */
	public function count_for_newer_blocks( WP_Query $query ): void {
		if ( ! $query->get( self::HAS_LIST ) || $query->get( 's' ) !== $this->page->get( 's' ) || $query->get( 'post__in' ) !== $this->page->get( 'post__in' ) ) {
			return;
		}

		$query->set( 's', '' );

		if ( $query->get( 'orderby' ) === 'relevance' ) {
			$query->set( 'orderby', 'post__in' );
		}
	}

	/**
	 * They count in the browser, with the Store API. WooCommerce doesn't tell them the words, and only some of them the category.
	 * So this adds to what they ask for. It is only printed on pages that have a script which can ask.
	 */
	private function tell_older_blocks(): void {
		$conditions = array(
			'search'         => $this->words,
			StoreApi::WITHIN => array_intersect_key( (array) $this->page->query, array_flip( get_object_taxonomies( 'product' ) ) ),
		);

		if ( $this->page->get( 'orderby' ) !== 'relevance' ) {
			$conditions[ StoreApi::SORTED ] = 1;
		}

		$conditions = wp_json_encode( $conditions, JSON_HEX_TAG | JSON_HEX_AMP );

		if ( $conditions ) {
			wp_add_inline_script(
				'wp-api-fetch',
				"wp.apiFetch.use( ( request, next ) => next( request.path?.includes( '/products/collection-data' ) ? { ...request, path: wp.url.addQueryArgs( request.path, { ...$conditions, ...wp.url.getQueryArgs( request.path ) } ) } : request ) );"
			);
		}
	}
}
