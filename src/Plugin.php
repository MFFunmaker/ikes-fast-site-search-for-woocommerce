<?php

namespace IkesFastSiteSearchForWoocommerce;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Closure;
use IkesFastSiteSearchForWoocommerce\Products\Infrastructure\ProductTexts;
use IkesFastSiteSearchForWoocommerce\Products\WordPress\ProductChanges;
use IkesFastSiteSearchForWoocommerce\Searching\WordPress\FoundProducts;
use IkesFastSiteSearchForWoocommerce\Searching\WordPress\ProductFilters;
use IkesFastSiteSearchForWoocommerce\Searching\WordPress\StoreApi;
use Throwable;
use WP_Comment;
use WP_Post;
use WP_Query;
use WP_REST_Request;

/**
 * Listens to WordPress, WooCommerce and Fast Site Search. It is the only class that every request loads. The others are
 * loaded when there is something for them to do.
 */
final readonly class Plugin {

	/** The oldest versions that this works with. The header of the main file tells WooCommerce the same. */
	private const string FAST_SITE_SEARCH = '0.1.0';
	private const string WOOCOMMERCE      = '10.3';

	/** Has a product read again that got more than one review within an hour. */
	public const string REVIEWS_EVENT = 'ikes_fast_site_search_for_woocommerce_reviews';

	/** Custom fields of products and variations that are in the index, or decide what is in it. */
	private const array CUSTOM_FIELDS = array( '_sku', '_global_unique_id', '_variation_description', '_price', '_product_attributes' );

	/** The routes that search for products, and what the words are called there. */
	private const array ROUTES = array(
		'/wc/store/products'                    => 'search',
		'/wc/store/products/collection-data'    => 'search',
		'/wc/store/v1/products'                 => 'search',
		'/wc/store/v1/products/collection-data' => 'search',
		'/wc/ucp/v1/catalog/search'             => 'query',
	);

	/** The routes for apps that manage the shop's products. */
	private const string FOR_MANAGERS = '#^/wc(/v\d+|-analytics)/products$#';

	/** WordPress's own route for products. Lists in the admin ask it too, and then want all that has to be edited. */
	private const string PRODUCTS = '/wp/v2/product';

	/** Marks the query of a block for which an owner has chosen products by a word. */
	private const string CHOSEN = 'ikes_fast_site_search_for_woocommerce_chosen';

	public function boot( string $file ): void {
		add_action(
			'before_woocommerce_init',
			static function () use ( $file ): void {
				// WooCommerce has this since 7.1. Older ones are too old for this plugin, but the site has to go on.
				if ( class_exists( FeaturesUtil::class ) ) {
					FeaturesUtil::declare_compatibility( 'custom_order_tables', $file );
					FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', $file );
				}
			}
		);

		// WordPress loads this plugin before the two that it needs.
		add_action(
			'plugins_loaded',
			function (): void {
				if ( self::has( 'IkesFastSiteSearch\VERSION', self::FAST_SITE_SEARCH ) && self::has( 'WC_VERSION', self::WOOCOMMERCE ) ) {
					$this->start();
				} else {
					add_action( 'load-plugins.php', fn () => add_action( 'all_admin_notices', self::say_what_is_missing( ... ) ) );
				}
			}
		);

		register_deactivation_hook(
			$file,
			static function (): void {
				if ( function_exists( 'as_unschedule_all_actions' ) ) {
					as_unschedule_all_actions( self::REVIEWS_EVENT );
				}
			}
		);
	}

	/**
	 * Any request may work on the index, so this is the same in all of them.
	 */
	public function start(): void {
		$this->add_texts();
		$this->follow_changes();
		$this->answer_searches();
		$this->leave_to_wordpress();
	}

	private function add_texts(): void {
		$texts = self::once( fn () => new ProductTexts() );

		// Another plugin can forget to return something here. This one goes on then, as Fast Site Search does.
		add_filter( 'ikes_fast_site_search_added_fields', static fn ( mixed $fields ) => (array) $fields + self::fields() );
		add_filter( 'ikes_fast_site_search_post_ids', static fn ( mixed $post_ids ) => $texts()->searchable( (array) $post_ids ) );
		add_filter( 'ikes_fast_site_search_batch_fields', static fn ( mixed $fields, array $post_ids ) => $texts()->add( (array) $fields, $post_ids ), 10, 2 );
	}

	/**
	 * @return array<string, array{label: Closure(): string, weight: int, is_code?: bool}>
	 */
	private static function fields(): array {
		$fields = array(
			'product_variation_codes'        => array(
				'label'   => static fn () => __( 'Codes of variations (SKU)', 'ikes-fast-site-search-for-woocommerce' ),
				'weight'  => 5,
				// Somebody who types "bag" isn't looking for the pad with the code BAG-104.
				'is_code' => true,
			),
			'product_barcodes'               => array(
				'label'  => static fn () => __( 'Barcodes (GTIN, UPC, EAN, ISBN)', 'ikes-fast-site-search-for-woocommerce' ),
				'weight' => 5,
			),
			'product_attributes'             => array(
				'label'  => static fn () => __( 'Product attributes', 'ikes-fast-site-search-for-woocommerce' ),
				'weight' => 3,
			),
			'product_variation_descriptions' => array(
				'label'  => static fn () => __( 'Descriptions of variations', 'ikes-fast-site-search-for-woocommerce' ),
				'weight' => 1,
			),
		);

		if ( wc_reviews_enabled() ) {
			$fields['product_reviews'] = array(
				'label'  => static fn () => __( 'Product reviews', 'ikes-fast-site-search-for-woocommerce' ),
				'weight' => 1,
			);
		}

		return $fields;
	}

	private function follow_changes(): void {
		$changes      = self::once( fn () => new ProductChanges() );
		$custom_field = static function ( mixed $post_id, mixed $name, bool $is_new, mixed $value ) use ( $changes ): void {
			// For most databases "_SKU" is the same name as "_sku", and WordPress tells the one that it was asked for.
			$key = strtolower( (string) $name );

			if ( in_array( $key, self::CUSTOM_FIELDS, true ) ) {
				$changes()->custom_field( (int) $post_id, $key, $is_new ? '' : get_post_meta( (int) $post_id, $key, true ), $value );
			}
		};

		self::on( 'added_post_meta', static fn ( mixed $id, mixed $post_id, mixed $key, mixed $value ) => $custom_field( $post_id, $key, true, $value ) );
		self::on( 'update_post_meta', static fn ( mixed $id, mixed $post_id, mixed $key, mixed $value ) => $custom_field( $post_id, $key, false, $value ) );
		self::on(
			'delete_post_meta',
			static function ( mixed $ids, mixed $post_id, mixed $name ) use ( $changes, $custom_field ): void {
				$key = strtolower( (string) $name );

				if ( $post_id && count( (array) $ids ) === 1 ) {
					$custom_field( $post_id, $key, false, '' );
				} elseif ( in_array( $key, self::CUSTOM_FIELDS, true ) ) {
					// These can be of very many posts, and WordPress tells only one or none.
					$changes()->custom_fields_go( $key, array_map( intval( ... ), (array) $ids ) );
				}
			}
		);

		self::on(
			'post_updated',
			static function ( int $post_id, WP_Post $after, WP_Post $before ) use ( $changes ): void {
				if ( $after->post_type === 'product_variation' ) {
					$changes()->variation( $after, $before );
				}
			}
		);

		$terms = static function ( int $post_id, mixed $term_taxonomy_ids, string $taxonomy ) use ( $changes ): void {
			if ( $taxonomy === 'product_visibility' || str_starts_with( $taxonomy, 'pa_' ) ) {
				$changes()->terms( $post_id, (array) $term_taxonomy_ids, $taxonomy );
			}
		};

		self::on( 'added_term_relationship', $terms );
		self::on( 'deleted_term_relationships', $terms );
		self::on( 'woocommerce_attribute_updated', static fn ( int $id, array $after, string $old_slug ) => $changes()->attribute_slug( $old_slug, $after['attribute_name'] ) );

		self::on(
			'edit_terms',
			static function ( int $term_id, string $taxonomy, array $after = array() ) use ( $changes ): void {
				if ( str_starts_with( $taxonomy, 'pa_' ) && isset( $after['name'] ) ) {
					$changes()->term_name( $term_id, $taxonomy, wp_unslash( $after['name'] ) );
				}
			}
		);

		self::on(
			'wp_insert_comment',
			static function ( int $id, WP_Comment $comment ) use ( $changes ): void {
				if ( $comment->comment_approved === '1' && self::is_review( $comment ) ) {
					$changes()->review_appears( (int) $comment->comment_post_ID );
				}
			}
		);
		self::on(
			'transition_comment_status',
			static function ( string $after, string $before, WP_Comment $comment ) use ( $changes ): void {
				if ( ! self::is_review( $comment ) ) {
					return;
				}

				if ( $after === 'approved' ) {
					$changes()->review_appears( (int) $comment->comment_post_ID );
				} elseif ( $before === 'approved' ) {
					$changes()->review_goes( (int) $comment->comment_post_ID );
				}
			}
		);
		self::on(
			'delete_comment',
			static function ( mixed $id, WP_Comment $comment ) use ( $changes ): void {
				// Its answers become reviews themselves then, and WordPress doesn't tell.
				if ( self::is_review( $comment ) && get_comments(
					array(
						'parent' => $comment->comment_ID,
						'status' => 'approve',
						'count'  => true,
					)
				) ) {
					$changes()->review_goes( (int) $comment->comment_post_ID );
				}
			}
		);
		self::on(
			'wp_update_comment_data',
			static function ( mixed $data, array $comment ) use ( $changes ): void {
				// It may go to another product, or become an answer. After that, WordPress tells only what it is then.
				$before = get_comment( (int) $comment['comment_ID'] );
				$after  = is_array( $data ) ? new WP_Comment( (object) $data ) : $before;

				if ( $before?->comment_approved === '1' && self::is_review( $before ) && ! ( self::is_review( $after ) && (int) $after->comment_post_ID === (int) $before->comment_post_ID ) ) {
					$changes()->review_goes( (int) $before->comment_post_ID );
				}
			}
		);
		self::on(
			'edit_comment',
			static function ( int $id ) use ( $changes ): void {
				$comment = get_comment( $id );

				if ( $comment?->comment_approved === '1' && self::is_review( $comment ) ) {
					$changes()->review_goes( (int) $comment->comment_post_ID );
				}
			}
		);
		self::on( self::REVIEWS_EVENT, static fn ( int $product_id ) => $changes()->review_goes( $product_id ) );
	}

	/**
	 * Whether WooCommerce counts this as a review. One that comes from an app or an import can have the type of a comment.
	 * An answer to a review is none.
	 */
	private static function is_review( WP_Comment $comment ): bool {
		return in_array( $comment->comment_type, array( 'review', 'comment', '' ), true )
			&& (int) $comment->comment_parent === 0
			&& get_post_type( (int) $comment->comment_post_ID ) === 'product';
	}

	private function answer_searches(): void {
		/** @var ProductFilters|null $filters Those of the page, if it shows what a search has found. */
		$filters = null;
		/** @var array<int, StoreApi|null> $requests Those that are being answered, one within the other. Null for what isn't ours. */
		$requests = array();

		// WooCommerce and others have put their conditions into the query by now.
		add_action(
			'pre_get_posts',
			static function ( WP_Query $query ) use ( &$filters, &$requests ): void {
				if ( ! $query->is_main_query() ) {
					$filters?->count_for_newer_blocks( $query );

					$request = $requests ? end( $requests ) : null;
					$request?->search( $query );

					return;
				}

				// Another plugin can have the page made a second time, for other words or for something else.
				$filters?->stop();
				$filters = null;

				if ( $query->get( 'wc_query' ) === 'product_query' && $query->get( 's' ) !== '' ) {
					$filters = new ProductFilters( $query );
					$filters->boot();
				}
			},
			PHP_INT_MAX
		);

		add_filter( 'posts_search_orderby', static fn ( mixed $order, WP_Query $query ) => FoundProducts::code_first( (string) $order, $query ), 10, 2 );

		add_filter(
			'rest_request_before_callbacks',
			static function ( mixed $response, mixed $handler, WP_REST_Request $request ) use ( &$requests ): mixed {
				$name  = self::ROUTES[ $request->get_route() ] ?? null;
				$words = $name === null ? null : $request[ $name ];
				$words = is_string( $words ) && ! is_wp_error( $response ) ? trim( $words ) : '';

				$requests[ spl_object_id( $request ) ] = $words === '' ? null : StoreApi::for( $request, $words );

				return $response;
			},
			10,
			3
		);

		add_filter(
			'rest_request_after_callbacks',
			static function ( mixed $response, mixed $handler, WP_REST_Request $request ) use ( &$requests ): mixed {
				unset( $requests[ spl_object_id( $request ) ] );

				return $response;
			},
			10,
			3
		);
	}

	/**
	 * Has WordPress answer where products have to be found that are hidden from searches. Those are not in the index.
	 */
	private function leave_to_wordpress(): void {
		$frames          = array();
		$is_for_managers = static function () use ( &$frames ): bool {
			return (bool) ( end( $frames )[1] ?? false );
		};
		$pop             = static function ( mixed $owner ) use ( &$frames ): void {
			if ( $frames && end( $frames )[0] === $owner ) {
				array_pop( $frames );
			}
		};

		// Runs only after permission_callback succeeds, and pairs with rest_request_after_callbacks on both serve_request() and rest_do_request().
		add_filter(
			'rest_dispatch_request',
			static function ( mixed $dispatch_result, WP_REST_Request $request ) use ( &$frames ): mixed {
				$is_manager = $dispatch_result === null
					&& ( preg_match( self::FOR_MANAGERS, $request->get_route() ) || ( $request->get_route() === self::PRODUCTS && $request['context'] === 'edit' ) );
				$frames[]   = array( $request, $is_manager );

				return $dispatch_result;
			},
			10,
			2
		);

		add_filter(
			'rest_request_after_callbacks',
			static function ( mixed $response, mixed $handler, WP_REST_Request $request ) use ( $pop ): mixed {
				$pop( $request );

				return $response;
			},
			PHP_INT_MAX,
			3
		);

		// Where WordPress answers, because of a "phrase" for example, it knows nothing of hidden products. In the shop, WooCommerce
		// sees to that, but not in these two lists.
		$without_hidden = static function ( mixed $search ) use ( $is_for_managers ): mixed {
			if ( is_array( $search ) && ! $is_for_managers() && is_string( $search['s'] ?? null ) && trim( $search['s'] ) !== '' ) {
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- The pages of the shop have the same condition.
				$search['tax_query'] = array( FoundProducts::not_hidden( with_sold_out: true ), ...( empty( $search['tax_query'] ) ? array() : array( $search['tax_query'] ) ) );
			}

			return $search;
		};
		add_filter( 'rest_product_query', $without_hidden, PHP_INT_MAX );
		add_filter( 'rest_post_search_query', $without_hidden, PHP_INT_MAX );

		// WooCommerce has this for the AI assistant of an owner.
		add_action(
			'wp_before_execute_ability',
			static function ( string $name ) use ( &$frames ): void {
				$frames[] = array( "ability:$name", $name === 'woocommerce/products-query' );
			}
		);
		add_filter(
			'wp_ability_execute_result',
			static function ( mixed $result, string $name ) use ( $pop ): mixed {
				$pop( "ability:$name" );

				return $result;
			},
			PHP_INT_MAX,
			2
		);
		add_action(
			'wp_after_execute_ability',
			static function ( string $name ) use ( $pop ): void {
				$pop( "ability:$name" );
			},
			PHP_INT_MAX
		);

		// Some blocks have a keyword in their settings, by which an owner chooses products for a page. Visitors have to see
		// what the editor shows.
		add_filter(
			'query_loop_block_query_vars',
			static function ( mixed $query, mixed $block ): mixed {
				$is_chosen = is_array( $query ) && ( $query['post_type'] ?? '' ) === 'product' && ! empty( $block->context['query']['search'] );

				return $is_chosen ? array( self::CHOSEN => true ) + $query : $query;
			},
			PHP_INT_MAX,
			2
		);

		add_filter(
			'ikes_fast_site_search_answers',
			static function ( mixed $answers, WP_Query $query ) use ( $is_for_managers ): bool {
				return $answers && ! $is_for_managers() && ! $query->get( self::CHOSEN );
			},
			10,
			2
		);
	}

	/**
	 * Listens for a change. If something goes wrong then, the request that makes the change still goes on. Some hooks are
	 * filters, and get back what they gave.
	 */
	private static function on( string $hook, Closure $listener ): void {
		add_filter(
			$hook,
			static function ( mixed ...$args ) use ( $listener ): mixed {
				try {
					$listener( ...$args );
				} catch ( Throwable $error ) {
					wp_trigger_error( __CLASS__, $error->getMessage(), E_USER_WARNING );
				}

				return $args[0] ?? null;
			},
			10,
			4
		);
	}

	/**
	 * @template T of object
	 *
	 * @param Closure(): T $make
	 *
	 * @return Closure(): T Makes it when it is needed first, and gives the same one from then on.
	 */
	private static function once( Closure $make ): Closure {
		$made = null;

		return static function () use ( $make, &$made ): object {
			$made ??= $make();

			return $made;
		};
	}

	private static function has( string $version, string $oldest ): bool {
		return defined( $version ) && version_compare( constant( $version ), $oldest, '>=' );
	}

	private static function say_what_is_missing(): void {
		wp_admin_notice(
			esc_html(
				sprintf(
					/* translators: 1: a version of Fast Site Search, 2: a version of WooCommerce. */
					__( "Ike's Fast Site Search for WooCommerce does nothing yet. It needs Ike's Fast Site Search %1\$s or newer and WooCommerce %2\$s or newer.", 'ikes-fast-site-search-for-woocommerce' ),
					self::FAST_SITE_SEARCH,
					self::WOOCOMMERCE
				)
			),
			array( 'type' => 'warning' )
		);
	}
}
