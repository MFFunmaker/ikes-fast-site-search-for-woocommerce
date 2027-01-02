# Developing Ike's Fast Site Search for WooCommerce

`readme.txt` is the text for wordpress.org, and `README.md` the one for GitHub.

## Develop

```bash
composer install   # coding standards and tests
composer lint      # WordPress standards, and compatibility with PHP 8.3 and up
composer fix       # fix what can be fixed automatically
composer test      # unit tests, without WordPress
bin/build          # dist/ikes-fast-site-search-for-woocommerce.zip, holding exactly what wordpress.org gets
```

`.distignore` lists what stays out of the release.

### Tests in a real WordPress

They need WP-CLI, an empty database with "test" in its name, because they empty it, and a clone of Fast Site Search next to this
folder. They load `tests/WordPress/helpers.php` from that clone. The version on wordpress.org comes without it.

```bash
export DB_HOST=127.0.0.1 DB_USER=root DB_PASSWORD=root DB_NAME=wp_test
../ikes-fast-site-search/bin/test-site ../test-shop    # add a version for an older WordPress
ln -s "$PWD" ../test-shop/wp-content/plugins/ikes-fast-site-search-for-woocommerce
wp plugin install woocommerce --activate --path=../test-shop    # add --version=10.3.5 for the oldest one
wp plugin activate ikes-fast-site-search-for-woocommerce --path=../test-shop
WP_TESTS_PATH=../test-shop composer test:wordpress
```

CI doesn't run these, because it has no clone of Fast Site Search. Run them before a release, with the oldest and the newest
WooCommerce that the main file names.

## Architecture

The code is domain-driven. Each bounded context has its own directory in `src/`:

```text
src/
  Plugin.php                         listens to WordPress, WooCommerce and Fast Site Search
  Products/                          what of a product is in the index, and when it is read again
    Domain/ShownAttributes.php         which attributes visitors see
    Infrastructure/ProductTexts.php    reads the texts of many products at once
    WordPress/ProductChanges.php       has a product read again, only when one of these texts changes
  Searching/                         whoever searches or counts besides the page itself
    WordPress/FoundProducts.php        all products that a search finds, and which one has exactly the typed code
    WordPress/ProductFilters.php       the widgets and blocks next to the results
    WordPress/StoreApi.php             the Store API, and the catalog for AI agents
```

`tests/ArchitectureTest.php` fails when Domain uses WordPress or an outer layer.

Two rules keep a site safe and fast:

- **Only the public hooks of Fast Site Search**, [those in this table](https://github.com/MFFunmaker/ikes-fast-site-search/blob/main/docs/HOOKS.md). Never one of its classes, tables or options.
- **A page without a search loads the main file and `Plugin.php`, and makes no query for this plugin.** So every listener in
  `Plugin.php` first looks whether something matters, and only then makes the class that deals with it.
  `tests/WordPress/LeanPagesTest.php` opens the shop, a product, the cart and pages of the admin with and without the plugin, and
  compares the files and the queries.

## How it works

**What is in the index.** Fast Site Search gives the IDs of up to 500 posts. `ProductTexts` reads 50 of them at a time with at
most eight queries, because a product can have hundreds of variations. It takes only what visitors see: no variation that is
turned off or has no price, no attribute that the page of the product doesn't show, no review that is held. Hidden products
are left out completely. Attributes with archive pages are public taxonomies, which Fast Site Search reads itself. It does so
whether the page of the product shows them or not, because their own pages do.

**When a product is read again.** Fast Site Search notices by itself when WooCommerce saves a product. `ProductChanges` is
for everything else, such as imports that write custom fields themselves, and compares the texts before and after. A new
price, a new stock number or a new slug of an attribute changes no text. The first review of a product within an hour is read
at once, and the others together an hour later. But when a review comes with stars, WooCommerce saves the product with its new
rating, and then Fast Site Search reads it by itself.

When a post has several custom fields with the same name, only the first one counts, as in WooCommerce. One thing nobody follows:
code that gives a custom field another name. WordPress doesn't tell the old one, and to look it up would take a query for every
custom field that WooCommerce saves, which made saving a product with 30 of them a quarter slower.

**The filters.** WooCommerce's older widgets search again, each for itself, and its older blocks don't know the words. So
`ProductFilters` asks once for all products of the page, and puts that list in place of WooCommerce's conditions. The newer
blocks copy the query of the page, so the list goes in there. When a filter is chosen, the page itself gets the list too.
Without it, a filter could bring new products: when fewer than 30 have all of the words, Fast Site Search also shows those
with some.

**The older blocks** count in the browser with the Store API. A small script adds the words and the category of the page to
what they ask for.

**The Store API.** WooCommerce's own search there is replaced by the shop's. Everything else in the request stays
WooCommerce's work: pages, totals, order and other conditions. A search for a "phrase" or with a -minus is answered by
WordPress in the shop, so also here. A request for variations, or for an exact SKU or slug, is left as it is, because variations
are not in the index themselves. WooCommerce answers it with hidden products too, whether this plugin is there or not.

**Hosts that throw long statements away.** WP Engine does that with every SELECT that has more than 16,384 bytes, and WordPress
then gives the rows of the statement before. So this plugin looks how long a statement gets with its list. Up to 14,000 bytes it
is short enough everywhere, which is enough for about 2,000 products. For a longer one it tries once per page whether the host
takes it. If it doesn't, the list stays out. The index still answers the page and the Store API, also with a filter, but on the
page, and in the Store API with another order than the best first, a filter can then bring products with only some of the words.
The widgets and the older blocks count in WordPress's own way, which only finds products that have all words in their texts, and
nothing after a typo. WooCommerce's newer blocks, and its older one for
attributes, write all products that were found into statements of their own. So on such a host they can't count more than about
2,500 products, with this plugin or without it.

**Hidden products** are not in the index, but the index can be some minutes behind: after many products are hidden at once, and
when this plugin has just been turned on. So whatever counts, and the Store API, also have the condition with which WooCommerce
leaves hidden products out of the pages of the shop. So do searches through WordPress's own `/wp/v2/search` and `/wp/v2/product`,
where WordPress would find hidden products by a "phrase".

**What WordPress goes on answering.** Products that are hidden from searches are not in the index. So WordPress answers where
they have to be found: in `/wc/v3/products` for apps that manage the shop, in `/wp/v2/product` for whoever edits, in
WooCommerce's tool for the AI assistant of an owner, and in blocks for which an owner has chosen products by a keyword, because
visitors have to see what the editor shows. Only what the owner has left out of the search is missing for them there. Fast Site
Search sees to that itself.

**Exact codes.** When the typed words are exactly the code or the barcode of a product or a variation, that product gets the
first place in WordPress's own `ORDER BY`, and the others follow as WordPress sorts them. That is one look-up in WooCommerce's
table, and a second one for what can be a barcode. Several products can have the code, such as a draft, or the translations of one
product. So one more search asks which of them the index finds in the field for these codes, or two when products and variations
have the same one. If it finds none, nothing changes for the others either. Otherwise their order would give away the code of a
product that is hidden, or that only members may read. For the same reason nothing changes where WordPress answers, as it does
for a code with quotation marks: it finds products by their names and texts, and can't tell who may see a code.

## For other plugins

There are no hooks here, because those of Fast Site Search are enough. The names of the fields stay as they are:
`product_variation_codes`, `product_barcodes`, `product_attributes`, `product_variation_descriptions` and `product_reviews`.

## Measurements

Milliseconds for a page with 220 results for "walnut chair", in a shop with 20,000 products, 200,000 variations and 60,000
reviews, on MariaDB 10.11 and PHP 8.5:

| | With this plugin | Fast Site Search alone | WooCommerce alone |
|---|---|---|---|
| The search | 7 to 14 | 7 to 13 | 119 to 187 |
| Five older filter widgets | 20 to 47 | 820 to 1,857 | 575 to 2,311 |
| The newer blocks for the same filters | 22 to 51 | 27 to 61 | 133 to 177 |
| The whole page with both | 78 to 163 | 953 to 1,951 | 956 to 2,757 |
| The same search in the Store API | 99 to 203 | 148 to 338 | 152 to 262 |

These are the lowest and the highest of ten to twelve rounds, each of them the median of seven requests. Other work on the
machine changes them, and MariaDB doesn't always choose the same way for the statements of WooCommerce's widgets.

The Store API finds 61 products without this plugin, and all 220 with it. Making the index of this shop took 16 to 37 seconds,
and 3 to 8 without this plugin.

The more products a search finds, the less this plugin saves. These are seconds for the whole page in another shop, with 100,000
simple products, with and without a chosen color:

| Products found | With this plugin | WooCommerce alone |
|---|---|---|
| 1,200 | 0.2 to 0.4 | 2.0 to 2.6 |
| 8,400 | 0.5 to 1.0 | 1.6 to 3.0 |
| 12,000 | 0.6 to 1.0 | 1.5 to 2.8 |
| 82,000 | 1.6 to 2.5 | 1.5 to 2.2 |

The largest of these pages needed 65 MB of memory, and 56 with WooCommerce alone.

WooCommerce 10.3 has no key for barcodes in its table. With that version, a search for a number with eight or more digits that is
no SKU took 0.2 seconds longer in the shop with 200,000 variations.
