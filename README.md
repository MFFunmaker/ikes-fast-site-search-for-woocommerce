# Ike's Fast Site Search for WooCommerce

If shoppers can't find it, they can't buy it. Also searches barcodes, variation SKUs, attributes and reviews, and works with your shop's filters.

This is a free add-on for [Ike's Fast Site Search](https://github.com/MFFunmaker/ikes-fast-site-search). You need both.

## The problem

A shopper types the number under the barcode. Or the SKU of the blue one in medium. Or "merino", because that's what the shirt is made of. You've entered all of that in WooCommerce, but its search page only looks at names and descriptions.

Then there are the filters next to the results. When a search has found products in spite of a typo, or by their category, WooCommerce's older filters come up empty or count products that aren't in the results.

This add-on takes care of both. There's nothing to set up.

## What you get

- **Products are found by more.** The search also looks at the SKUs of variations, barcodes (GTIN, UPC, EAN, ISBN), attributes, the descriptions of variations, and reviews.
- **The exact code comes first.** If somebody types a complete SKU or barcode, that product is at the top.
- **The filters count what was found.** That goes for all the filters that come with WooCommerce, the older widgets and blocks as well as the newer "Product Filters" block.
- **Apps find the same products.** If your shop has a front end of its own that uses WooCommerce's Store API, its search gets the same results in the same order.
- **Hidden stays hidden.** Nobody finds hidden products, drafts, variations that are turned off, or reviews that you haven't approved.
- **You decide what counts.** The new places show up under Settings > Fast Site Search next to the others. If you don't want reviews to be searched, set them to 0.

It sends nothing anywhere. Everything is in your own database.

## How fast is it?

This is a search with 220 results in a test shop with 20,000 products and 200,000 variations:

| | With this add-on | WooCommerce by itself |
|---|---|---|
| The search | 7 to 14 ms | 119 to 187 ms |
| Five filter widgets next to it | 20 to 47 ms | 575 to 2,311 ms |

The more products a search finds, the less you gain. In a shop with 100,000 products, a page with 1,200 results took 0.2 to 0.4 seconds instead of 2.0 to 2.6. A page with 82,000 results took about 2 seconds either way.

[All the measurements](docs/DEVELOPING.md#measurements) are in the docs.

## Can it replace the search plugin you have now?

If you have a plugin that only makes WooCommerce find SKUs, yes.

If you use **FiboSearch**, that depends. Its Pro version handles typos and searches attributes and the SKUs of variations, and so do these two plugins, for free. But FiboSearch also shows results while a shopper is still typing, and there's nothing like that here. If you want that, keep FiboSearch. It answers its own search box itself, so this add-on doesn't change what shoppers see there.

## What it doesn't do

- It doesn't search prices or stock numbers.
- WordPress still answers searches for a "quoted phrase" or with an -excluded word, and doesn't look at barcodes and the rest.
- Filters from other plugins do their own counting. Filter Everything gets it right. The text filter of HUSKY searches in its own way, so it finds nothing after a typo.

The details are in [readme.txt](readme.txt), such as what happens with products that are sold out.

## Install

You need WordPress 6.7 or newer, WooCommerce 10.3 or newer, and PHP 8.3 or newer. The plugin isn't on WordPress.org yet, so for now you install it by hand:

1. Install [Ike's Fast Site Search](https://github.com/MFFunmaker/ikes-fast-site-search#install) first. Its folder has to be called `ikes-fast-site-search`, or WordPress won't let you activate this one.
2. [Download the ZIP](https://github.com/MFFunmaker/ikes-fast-site-search-for-woocommerce/archive/refs/heads/main.zip) of this add-on and unzip it.
3. Rename the folder from `ikes-fast-site-search-for-woocommerce-main` to `ikes-fast-site-search-for-woocommerce`.
4. Put it in `wp-content/plugins` and activate it in WordPress.

A new index is made in the background. In the test shop with 200,000 variations that took about half a minute, and the old index goes on answering until then.

This is version 0.1.0. It's new, so try it on a copy of your shop first. When you turn it off, the search goes on without the new places. It leaves no tables or settings of its own behind.

## For developers

[DEVELOPING.md](docs/DEVELOPING.md) tells how to run the tests, how it works and what the fields are called. It has no hooks of its own, because [those of Ike's Fast Site Search](https://github.com/MFFunmaker/ikes-fast-site-search/blob/main/docs/HOOKS.md) are enough.

## Questions and bugs

[Open an issue](https://github.com/MFFunmaker/ikes-fast-site-search-for-woocommerce/issues). It helps to know what you typed, what you expected to find, your versions of WordPress and WooCommerce, and which filters you use.

## License

[GPL 2.0 or later](LICENSE), like WordPress.

WooCommerce, FiboSearch and the other plugins named here belong to their owners. This add-on isn't connected to them or endorsed by them.
