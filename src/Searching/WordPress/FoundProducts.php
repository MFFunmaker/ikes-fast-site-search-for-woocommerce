<?php

namespace IkesFastSiteSearchForWoocommerce\Searching\WordPress;

use WP_Query;

/**
 * All products that a search finds, for whatever has to count or to narrow them down.
 */
final class FoundProducts {

	/**
	 * Marks the search of found_in(), with the field where it looks. It asks for no order, but another plugin can set one for
	 * every search. Without the mark, code_first() would then search again and again.
	 */
	private const string BY_CODE = 'ikes_fast_site_search_for_woocommerce_by_code';

	/**
	 * For a search whose order doesn't matter. Fast Site Search sorts by this when a search asks for no order. But many shops
	 * add something to the order of every query, to show sold-out products last, and that breaks a statement without one.
	 */
	public const string ANY_ORDER = 'ID';

	/** So many bytes a SELECT can have everywhere. Some hosts throw it away when it has more than 16,384, and something may still be added. */
	private const int SHORT = 14_000;

	/** So many of these a list leaves to the rest of the statement. */
	private const int AROUND_LIST = 2_000;

	/** @var array<string, list<int>|null> By search, because several filters of a page ask for the same. */
	private array $found = array();

	/** Whether the host takes long statements. Null until somebody has to know. */
	private ?bool $takes_long_ones = null;

	/**
	 * What Fast Site Search finds.
	 *
	 * @param bool                 $best_first    Whether to give the best first. Then there can also be products with only
	 *                                            some of the words, at the end.
	 * @param array<string, mixed> $more          More conditions of WP_Query, such as the category of the page.
	 * @param bool                 $with_sold_out Whether to find products too that the shop hides because they are sold out.
	 *
	 * @return list<int>|null Null when Fast Site Search doesn't answer such a search.
	 */
	public function all( string $words, bool $best_first, array $more, bool $with_sold_out = false ): ?array {
		return $this->ask_once( array( 'orderby' => $best_first ? 'relevance' : self::ANY_ORDER ) + self::search( $words, $with_sold_out ) + $more );
	}

	/**
	 * What WordPress finds on the pages of the shop, where it answers a search itself: one with quotation marks or a minus.
	 *
	 * @param array<string, mixed> $more See all().
	 *
	 * @return list<int>|null Null when Fast Site Search answers none at all.
	 */
	public function by_wordpress( string $words, array $more, bool $with_sold_out = false ): ?array {
		$search = array(
			'has_password' => false,
			'orderby'      => self::ANY_ORDER,
		) + self::search( $words, $with_sold_out ) + $more;
		$key    = 'WordPress ' . self::key( $search );

		if ( ! array_key_exists( $key, $this->found ) ) {
			$this->found[ $key ] = $this->is_answered( 'product' ) ? array_map( intval( ... ), ( new WP_Query() )->query( $search ) ) : null;
		}

		return $this->found[ $key ];
	}

	/**
	 * Whether the database gets a SELECT with all of these products.
	 *
	 * @param list<int> $product_ids
	 */
	public function fit_in_a_statement( array $product_ids ): bool {
		return $this->is_taken( implode( ',', $product_ids ), self::SHORT - self::AROUND_LIST );
	}

	/**
	 * Whether the database gets this SELECT. Where it doesn't, WordPress gives the rows of the statement before, and a page
	 * shows nothing or something else.
	 */
	public function is_taken( string $sql, int $short = self::SHORT ): bool {
		return strlen( $sql ) <= $short || ( $this->takes_long_ones ??= self::takes_long_ones() );
	}

	private static function takes_long_ones(): bool {
		global $wpdb;

		// It is thrown away before WordPress forgets the rows of the statement before.
		$wpdb->last_result = array();
		$shows_errors      = $wpdb->suppress_errors();
		$answer            = $wpdb->get_var( 'SELECT 1 /*' . str_repeat( ' ', 17000 ) . '*/' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- It reads nothing.
		$wpdb->suppress_errors( $shows_errors );

		return $answer === '1';
	}

	/**
	 * Whether Fast Site Search answers a search for these words. This takes no search.
	 */
	public function is_answered( string $words ): bool {
		// Without a letter or a digit there is no word in it. Then WordPress answers after all.
		return preg_match( '/[\p{L}\p{N}]/u', $words ) && self::ask_index( self::search( $words, true ), finds: false ) !== null;
	}

	/**
	 * Puts the product with exactly the typed code or barcode before all others. Its spare parts are named after it, so
	 * they often have more to do with these words.
	 *
	 * @param string $order The order of a search for the best first, as WordPress writes it.
	 */
	public static function code_first( string $order, WP_Query $search ): string {
		$code = trim( (string) $search->get( 's' ) );

		if ( $order === '' || $code === '' || $search->get( self::BY_CODE ) || ! array_intersect( (array) $search->get( 'post_type' ), array( '', 'any', 'product' ) ) ) {
			return $order;
		}

		$products = self::found_by_code( $code, 'meta:_sku', 'product_variation_codes', self::with_code( 'sku', array( $code ) ) );

		// All barcodes have at least eight digits, maybe with dashes, and some end with an X. Older versions of WooCommerce
		// read a whole table to find one, so nothing else is looked up.
		if ( ! $products && preg_match( '/^[\d-]{8,}X?$/i', $code ) ) {
			$products = self::found_by_code( $code, 'product_barcodes', 'product_barcodes', self::with_code( 'global_unique_id', self::barcodes( $code ) ) );
		}

		return $products ? "{$GLOBALS['wpdb']->posts}.ID IN (" . implode( ',', $products ) . ") DESC, $order" : $order;
	}

	/**
	 * @param non-empty-list<string> $codes
	 *
	 * @return list<object{id: string, type: string}> The products with one of these codes, or with a variation that has it, and
	 *     which of both it is. They can be several: a draft can have the code of another product, and in a shop with several
	 *     languages each has its own product.
	 */
	private static function with_code( string $column, array $codes ): array {
		global $wpdb;

		// A variation is shown by its product, if it is turned on and for sale. ProductTexts::variations() has the same rule.
		$sql = "SELECT DISTINCT IF( p.post_type = 'product', p.ID, p.post_parent ) AS id, p.post_type AS type FROM %i l JOIN %i p ON p.ID = l.product_id
			WHERE l.%i IN (" . implode( ',', array_fill( 0, count( $codes ), '%s' ) ) . ") AND p.post_status <> 'trash' AND (
				p.post_type = 'product' OR (
					p.post_type = 'product_variation' AND p.post_status = 'publish'
					AND EXISTS ( SELECT 1 FROM %i WHERE post_id = p.ID AND meta_key = '_price' AND meta_value <> '' )
				)
			) LIMIT 100";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- It is prepared here, and a search asks only once.
		return $wpdb->get_results( $wpdb->prepare( $sql, array( $wpdb->wc_product_meta_lookup, $wpdb->posts, $column, ...$codes, $wpdb->postmeta ) ) );
	}

	/**
	 * @return non-empty-list<string> What a shop can have written for this barcode. Many people type an ISBN without its dashes,
	 *     or a shop has it without them, and where they are depends on the country and the publisher.
	 */
	private static function barcodes( string $typed ): array {
		$written = array( $typed );
		$isbn    = str_replace( '-', '', $typed );

		if ( preg_match( '/^(97[89])?\d{9}[\dX]$/i', $isbn ) ) {
			$prefix = strlen( $isbn ) === 13 ? substr( $isbn, 0, 3 ) . '-' : '';
			$number = substr( $isbn, -10, 9 );
			$check  = substr( $isbn, -1 );
			array_push( $written, $isbn, $prefix . $number . $check );

			foreach ( range( 1, 5 ) as $country ) {
				foreach ( range( 2, 8 - $country ) as $publisher ) {
					$written[] = $prefix . substr( $number, 0, $country ) . '-' . substr( $number, $country, $publisher ) . '-' . substr( $number, $country + $publisher ) . "-$check";
				}
			}
		}

		return $written;
	}

	/**
	 * Those of these products that visitors find by this code. Where they don't, nothing may change for the others either. That
	 * would give away that there is such a code.
	 *
	 * @param string                                 $of_products   The field of the index with the codes of products themselves.
	 * @param string                                 $of_variations The one with those of their variations.
	 * @param list<object{id: string, type: string}> $products      See with_code().
	 *
	 * @return list<int>
	 */
	private static function found_by_code( string $code, string $of_products, string $of_variations, array $products ): array {
		$by_field = array();

		foreach ( $products as $product ) {
			$by_field[ $product->type === 'product' ? $of_products : $of_variations ][] = (int) $product->id;
		}

		$found = array();

		foreach ( $by_field as $field => $product_ids ) {
			array_push( $found, ...self::found_in( $field, $code, $product_ids ) );
		}

		return array_values( array_unique( $found ) );
	}

	/**
	 * Looks only in this field. The name or the description of a product can have the same word, an owner can turn off one kind
	 * of code, and for a product that only members may read the index has none.
	 *
	 * @param non-empty-list<int> $product_ids
	 *
	 * @return list<int> None when WordPress would have to answer. It knows nothing of codes.
	 */
	private static function found_in( string $field, string $code, array $product_ids ): array {
		$search     = array(
			self::BY_CODE => $field,
			'post__in'    => $product_ids,
			'orderby'     => self::ANY_ORDER,
		);
		$only_there = static function ( mixed $weights, WP_Query $query ) use ( $field ): mixed {
			// Another plugin may search for something else while this one runs.
			if ( $query->get( self::BY_CODE ) !== $field ) {
				return $weights;
			}

			// As Fast Site Search reads them: a field can also be one of "meta:*" or of all.
			$weights = (array) $weights;
			$group   = strstr( $field, ':', true );

			return array( $field => $weights[ $field ] ?? ( $group === false ? null : $weights[ "$group:*" ] ?? null ) ?? $weights['*'] ?? 0 );
		};

		add_filter( 'ikes_fast_site_search_weights', $only_there, PHP_INT_MAX, 2 );

		try {
			return self::ask_index( $search + self::search( $code, false ) ) ?? array();
		} finally {
			remove_filter( 'ikes_fast_site_search_weights', $only_there, PHP_INT_MAX );
		}
	}

	/**
	 * @param list<int>    $product_ids
	 * @param array<mixed> $wanted      Only some of these, if there are any.
	 * @param array<mixed> $unwanted    None of these.
	 * @param bool         $as_wanted   Whether to give them in the order of the wanted ones.
	 *
	 * @return non-empty-list<int> For WP_Query, which takes an empty list for no condition.
	 */
	public static function narrowed( array $product_ids, array $wanted, array $unwanted, bool $as_wanted = false ): array {
		if ( $wanted ) {
			$product_ids = $as_wanted ? array_intersect( $wanted, $product_ids ) : array_intersect( $product_ids, $wanted );
		}

		$product_ids = array_values( array_diff( $product_ids, $unwanted ) );

		return $product_ids ? $product_ids : array( 0 );
	}

	/**
	 * What the pages of the shop leave out of a search. Hidden products are not in the index either, but it can be some
	 * minutes behind.
	 *
	 * @param bool $with_sold_out See all().
	 *
	 * @return array<string, mixed> A condition for the "tax_query" of WP_Query.
	 */
	public static function not_hidden( bool $with_sold_out ): array {
		$hides_sold_out = ! $with_sold_out && get_option( 'woocommerce_hide_out_of_stock_items' ) === 'yes';

		return array(
			'taxonomy' => 'product_visibility',
			'field'    => 'name',
			'terms'    => array( 'exclude-from-search', ...( $hides_sold_out ? array( 'outofstock' ) : array() ) ),
			'operator' => 'NOT IN',
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function search( string $words, bool $with_sold_out ): array {
		return array(
			// WP_Query expects slashes, as WordPress adds them to what is in an address, and takes them away.
			's'             => wp_slash( $words ),
			'post_type'     => 'product',
			// As the pages of the shop. Another plugin can have a public status of its own, such as "discontinued".
			'post_status'   => array_values( get_post_stati( array( 'public' => true ) ) ),
			'fields'        => 'ids',
			// Some themes set how many posts are on a page of results, whatever the query is for. This wins.
			'nopaging'      => true,
			'no_found_rows' => true,
			// With plain links, the address of a shop on the front page has the ID of that page.
			'page_id'       => '',
			'tax_query'     => array( self::not_hidden( $with_sold_out ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- The page has the same condition.
		);
	}

	/**
	 * @param array<string, mixed> $search
	 *
	 * @return list<int>|null See ask_index().
	 */
	private function ask_once( array $search ): ?array {
		$key = self::key( $search );

		if ( ! array_key_exists( $key, $this->found ) ) {
			$this->found[ $key ] = self::ask_index( $search );
		}

		return $this->found[ $key ];
	}

	/**
	 * @param array<string, mixed> $search
	 */
	private static function key( array $search ): string {
		return get_current_blog_id() . wp_json_encode( $search );
	}

	/**
	 * @param array<string, mixed> $search
	 * @param bool                 $finds  Whether to search, or only to see whether it would be answered.
	 *
	 * @return list<int>|null
	 */
	private static function ask_index( array $search, bool $finds = true ): ?array {
		$query       = new WP_Query();
		$is_answered = false;
		$listen      = static function ( mixed $answers, WP_Query $asked ) use ( $query, $finds, &$is_answered ): mixed {
			if ( $asked !== $query ) {
				return $answers;
			}

			$is_answered = (bool) $answers;

			if ( $is_answered && $finds ) {
				return true;
			}

			// It doesn't run then. But another plugin would still look up all posts that a search by WordPress has to leave out.
			$query->set( 's', '' );
			$query->is_search = false;

			return false;
		};
		// Then WordPress would search itself, which takes long and is of no use here.
		$stop = static function ( mixed $posts, WP_Query $asked ) use ( $query, $finds, &$is_answered ): mixed {
			return $asked === $query && ! ( $finds && $is_answered ) ? array() : $posts;
		};

		add_filter( 'ikes_fast_site_search_answers', $listen, PHP_INT_MAX, 2 );
		add_filter( 'posts_pre_query', $stop, PHP_INT_MAX, 2 );

		try {
			$product_ids = $query->query( $search );
		} finally {
			remove_filter( 'ikes_fast_site_search_answers', $listen, PHP_INT_MAX );
			remove_filter( 'posts_pre_query', $stop, PHP_INT_MAX );
		}

		return $is_answered ? array_map( intval( ... ), $product_ids ) : null;
	}
}
