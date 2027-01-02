<?php

use IkesFastSiteSearchForWoocommerce\Products\Domain\ShownAttributes;

/**
 * As WooCommerce keeps an attribute with a product.
 *
 * @return array<string, mixed>
 */
function kept_attribute( string $name, string $value = '', array $more = array() ): array {
	return $more + array( 'name' => $name, 'value' => $value, 'position' => 0, 'is_visible' => 1, 'is_variation' => 0, 'is_taxonomy' => (int) str_starts_with( $name, 'pa_' ) );
}

it( 'knows what is typed on a product, and which attributes of the shop it has', function () {
	$shown = ShownAttributes::of( array( 'material' => kept_attribute( 'Material', 'Wool | Nylon' ), 'pa_color' => kept_attribute( 'pa_color' ) ), false );

	expect( $shown->texts )->toBe( array( 'Material: Wool | Nylon' ) );
	expect( $shown->taxonomies )->toBe( array( 'pa_color' ) );
} );

it( 'leaves out what the owner does not show', function () {
	$shown = ShownAttributes::of( array( kept_attribute( 'Supplier', 'Acme', array( 'is_visible' => 0 ) ), kept_attribute( 'pa_margin', '', array( 'is_visible' => 0 ) ) ), true );

	expect( $shown->texts )->toBe( array() )->and( $shown->taxonomies )->toBe( array() );
} );

it( 'has what customers choose a variation by, but only where there are variations', function () {
	$data = array( kept_attribute( 'Length', 'Short | Long', array( 'is_visible' => 0, 'is_variation' => 1 ) ), kept_attribute( 'pa_size', '', array( 'is_visible' => 0, 'is_variation' => 1 ) ) );

	expect( ShownAttributes::of( $data, true )->texts )->toBe( array( 'Length: Short | Long' ) );
	expect( ShownAttributes::of( $data, true )->taxonomies )->toBe( array( 'pa_size' ) );
	expect( ShownAttributes::of( $data, false )->texts )->toBe( array() );
	expect( ShownAttributes::of( $data, false )->taxonomies )->toBe( array() );
} );

it( 'takes what an import has written there', function ( mixed $data ) {
	expect( ShownAttributes::of( $data, true )->texts )->toBe( array() );
	expect( ShownAttributes::of( $data, true )->taxonomies )->toBe( array() );
} )->with( array(
	'nothing'               => array( null ),
	'an empty text'         => array( '' ),
	'data that is broken'   => array( false ),
	'a text'                => array( 'Material: Wool' ),
	'an object'             => array( new stdClass() ),
	'texts'                 => array( array( 'Material', 'Wool' ) ),
	'an attribute unnamed'  => array( array( array( 'value' => 'Wool', 'is_visible' => 1 ) ) ),
	'a list as the value'   => array( array( array( 'name' => 'Size', 'value' => array( 'S' ), 'is_visible' => 1 ) ) ),
	'a list as the name'    => array( array( array( 'name' => array( 'Size' ), 'value' => 'S', 'is_visible' => 1 ) ) ),
) );

it( 'says when other data comes to the same words', function ( bool $same, array $before, array $after ) {
	expect( ShownAttributes::of( $before, true )->says_the_same_as( ShownAttributes::of( $after, true ) ) )->toBe( $same );
} )->with( function () {
	$material = kept_attribute( 'Material', 'Wool' );
	$color    = kept_attribute( 'pa_color' );

	return array(
		'another place on the page'        => array( true, array( $material, $color ), array( kept_attribute( 'Material', 'Wool', array( 'position' => 3 ) ), $color ) ),
		'another value'                    => array( false, array( $material ), array( kept_attribute( 'Material', 'Nylon' ) ) ),
		'another name'                     => array( false, array( $material ), array( kept_attribute( 'Fabric', 'Wool' ) ) ),
		'one more typed'                   => array( false, array( $color ), array( $color, $material ) ),
		'one of the shop is hidden now'    => array( false, array( $color ), array( kept_attribute( 'pa_color', '', array( 'is_visible' => 0 ) ) ) ),
		'another one of the shop'          => array( false, array( $color, $material ), array( kept_attribute( 'pa_fabric' ), $material ) ),
		'one of the shop for another'      => array( false, array( $color, kept_attribute( 'pa_fabric', '', array( 'is_visible' => 0 ) ) ), array( kept_attribute( 'pa_color', '', array( 'is_visible' => 0 ) ), kept_attribute( 'pa_fabric' ) ) ),
	);
} );

it( 'knows an attribute of the shop by its new name', function () {
	$before = ShownAttributes::of( array( kept_attribute( 'pa_color' ), kept_attribute( 'pa_size' ) ), false );
	$after  = ShownAttributes::of( array( kept_attribute( 'pa_size' ), kept_attribute( 'pa_colour' ) ), false );

	expect( $before->says_the_same_as( $after, array( 'pa_color' => 'pa_colour' ) ) )->toBeTrue();
	expect( $before->says_the_same_as( $after, array( 'pa_color' => 'pa_shade' ) ) )->toBeFalse();
	// One of two is gone, whatever it was called.
	expect( $before->says_the_same_as( ShownAttributes::of( array( kept_attribute( 'pa_size' ) ), false ), array( 'pa_color' => 'pa_size' ) ) )->toBeFalse();
} );
