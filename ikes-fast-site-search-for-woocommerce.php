<?php
/**
 * Plugin Name:          Ike's Fast Site Search for WooCommerce
 * Description:          If shoppers can't find it, they can't buy it. Also searches barcodes, variation SKUs, attributes and reviews, and works with your shop's filters.
 * Version:              0.1.0
 * Requires at least:    6.7
 * Requires PHP:         8.3
 * Requires Plugins:     ikes-fast-site-search, woocommerce
 * WC requires at least: 10.3
 * WC tested up to:      11.4
 * Author:               Isaac Borup
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          ikes-fast-site-search-for-woocommerce
 *
 * @package IkesFastSiteSearchForWoocommerce
 */

namespace IkesFastSiteSearchForWoocommerce;

defined( 'ABSPATH' ) || exit;

const VERSION = '0.1.0';

spl_autoload_register(
	static function ( string $class_name ): void {
		if ( ! str_starts_with( $class_name, __NAMESPACE__ . '\\' ) ) {
			return;
		}

		$file = __DIR__ . '/src/' . strtr( substr( $class_name, strlen( __NAMESPACE__ ) + 1 ), '\\', '/' ) . '.php';

		if ( is_file( $file ) ) {
			require $file;
		}
	}
);

( new Plugin() )->boot( __FILE__ );
