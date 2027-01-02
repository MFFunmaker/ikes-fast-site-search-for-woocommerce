=== Ike's Fast Site Search for WooCommerce ===
Contributors: isaacborup
Tags: woocommerce search, product search, sku search, barcode, product filter
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

If shoppers can't find it, they can't buy it. Also searches barcodes, variation SKUs, attributes and reviews, and works with your shop's filters.

== Description ==

Ike's Fast Site Search answers the searches of your site from an index of its own. In a shop, it finds products by their names, texts, SKUs, categories, tags and brands, also after a typo. This add-on makes it know the rest of your shop:

* **Products are found by more:** the SKUs of their variations, barcodes (GTIN, UPC, EAN, ISBN), attributes such as "Material: Merino wool", the descriptions of variations, and words in reviews.
* **Who types a complete SKU or barcode sees that product first**, in small letters too. Spare parts that are named after it come next.
* **The filters next to the results count what was found.** By themselves, WooCommerce's older filters for attributes, brands, prices and ratings search again in their own way. After a typo or the name of a category they are empty, or count products that nobody found. Now they are right, as widgets and as blocks, and so are the newer blocks. A filter that a customer chooses never brings products that were not there before.
* **Apps find the same.** WooCommerce's Store API, for shops with a front end of their own, looks only at names and SKUs by itself. So does its catalog for AI shopping agents. With this add-on both find what your shop finds, in the same order.
* **What customers can't see stays hidden:** hidden products, drafts, products with a password, variations that are turned off, and reviews that you haven't approved are neither found nor counted.

It is made for large shops. In a test shop with 20,000 products and 200,000 variations, five filter widgets next to the 220 results for "walnut chair" took about 30 milliseconds. With WooCommerce alone they took 570 or more. Pages without a search take as long as before.

There is nothing to set up. Under Settings > Fast Site Search you find the new places next to the others, and choose how much a word counts in each, or that it isn't searched at all.

Everything stays in your own database. The plugin sends nothing anywhere.

= What stays as it is =

* Prices and stock numbers are not searched.
* Your theme shows the results, and WooCommerce makes the filters. This plugin only gives them the right products.
* WooCommerce's older filter widgets don't look at everything that a customer has already chosen. A chosen price doesn't change the numbers next to the colors, for example, and a chosen color doesn't change those next to the brands. That is so on all pages of your shop. In the newer "Product Filters" block all numbers fit.
* A product is also found by the SKU or the description of a variation that is sold out, even where your shop hides what is sold out.
* Apps that manage your shop, and the searches in the admin, go on finding hidden products.
* When an app asks the Store API for variations, or for one exact SKU, WooCommerce answers as before. It also gives hidden products then.
* Where you have chosen products for a page by a keyword, in the settings of a block, visitors go on seeing what the editor shows. Only products that you have left out of the search are missing there.
* Searches for a "quoted phrase" and with an -excluded word are answered by WordPress, which doesn't know the new places.

= For developers =

The plugin has no filters or actions of its own, because those of Fast Site Search are enough. Its fields are `product_variation_codes`, `product_barcodes`, `product_attributes`, `product_variation_descriptions` and `product_reviews`. So this leaves reviews out of all searches:

`add_filter( 'ikes_fast_site_search_weights', fn ( $weights ) => array( 'product_reviews' => 0 ) + $weights );`

It follows whatever is saved with the functions of WooCommerce or WordPress. After you wrote to the database yourself, say which products changed:

`do_action( 'ikes_fast_site_search_reindex', $product_ids );`

= Who is Ike? =

Ike builds WordPress plugins. He looks grumpy because he has seen what slow, bloated plugins do to good websites. He's actually a nice guy, and he builds the plugins he always wanted to have himself.

* **Fast.** The heavy work runs in the background, so your visitors don't have to wait for it.
* **Secure.** Ike has spent years writing secure PHP software. He checks every release for security holes before it goes out, and if somebody finds one anyway, fixing it comes first.
* **Private.** Ike doesn't want your data. If a plugin has to send something to another service, its page tells you what and why.
* **Complete.** You get all the features. It isn't a trial, and nothing is locked.
* **Easy.** Turn it on and it works. You can change the settings later if you want to.

== Installation ==

1. Install and activate WooCommerce and Ike's Fast Site Search.
2. Install this plugin from the Plugins screen and activate it.
3. Fast Site Search now makes a new index in the background, and the old one goes on answering until it is ready. In the test shop with 200,000 variations that took about half a minute.

It needs WooCommerce 10.3 or newer. It is tested with the versions 10.3, 11.2 and 11.4, with a classic theme and a block theme, on a network of sites, and with Redis as the object cache. If something is missing or too old, the plugin does nothing and says so on the Plugins screen.

== Frequently Asked Questions ==

= Which filters does it work with? =

With all that come with WooCommerce: the older widgets, the older blocks ("Filter by Attribute", "Filter by Price", "Filter by Rating", "Filter by Stock") and the newer "Product Filters" block.

Plugins with filters of their own count for themselves, and this plugin doesn't change that. Filter Everything counts right. HUSKY has a text filter that searches in its own way, so after a typo it finds nothing. FiboSearch answers its own search box itself.

= Does an import of prices make the index work? =

Not because of this plugin. Prices and stock numbers are not in the index, and in test shops new prices took as long with the plugin as without it. But Fast Site Search itself reads a product again in the background each time WooCommerce saves it, as WooCommerce's own importer does.

When you rename a value of an attribute, such as a color, the products that have it are read again in the background.

= How soon is a new review found? =

As soon as it is approved. When a product gets several within an hour, the later ones may be found only after that hour, so that it isn't read again for each of them. A review that you change or take away is followed at once.

Of each product, the 50 newest reviews are searched, and the first 1,000 characters of each.

= A product is not found by an attribute. Why? =

An attribute counts when the page of the product shows it. That is the setting "Visible on the product page", or that customers choose a variation by it. An attribute with archive pages always counts, because those pages show it.

= What happens when I turn it off? =

Fast Site Search goes on without the new places, and makes a new index in the background. This plugin has no tables and no settings of its own.

== Changelog ==

= 0.1.0 =
* First version.
