<?php

namespace IkesFastSiteSearchForWoocommerce\Products\Domain;

/**
 * The attributes that visitors see on the page of a product.
 *
 * Some are typed on the product itself. The others belong to the whole shop, and what the product has of those are terms.
 */
final readonly class ShownAttributes {

	/**
	 * @param list<string> $texts      The name and the values of each that is typed.
	 * @param list<string> $taxonomies Of those of the shop.
	 */
	private function __construct(
		public array $texts,
		public array $taxonomies,
	) {}

	/**
	 * @param mixed $data           What WooCommerce keeps with the product. Imports have written all sorts of things there.
	 * @param bool  $has_variations Whether customers choose between variations. They see what they choose by, also when
	 *                              the owner doesn't list it on the page.
	 */
	public static function of( mixed $data, bool $has_variations ): self {
		$texts      = array();
		$taxonomies = array();

		foreach ( is_array( $data ) ? $data : array() as $attribute ) {
			if ( ! is_array( $attribute ) || ! is_string( $attribute['name'] ?? null ) ) {
				continue;
			}

			if ( empty( $attribute['is_visible'] ) && ( empty( $attribute['is_variation'] ) || ! $has_variations ) ) {
				continue;
			}

			if ( ! empty( $attribute['is_taxonomy'] ) ) {
				$taxonomies[] = $attribute['name'];
			} elseif ( is_scalar( $attribute['value'] ?? null ) ) {
				$texts[] = "$attribute[name]: $attribute[value]";
			}
		}

		return new self( $texts, $taxonomies );
	}

	/**
	 * Whether it comes to the same words as other data of the product.
	 *
	 * When an attribute of the shop gets another slug, WooCommerce writes the data of all products that have it again. The
	 * taxonomy is called something else then, but its terms are the same. When a product gets or loses terms, WordPress
	 * tells.
	 */
	public function says_the_same_as( self $other ): bool {
		return $this->texts === $other->texts && count( $this->taxonomies ) === count( $other->taxonomies );
	}
}
