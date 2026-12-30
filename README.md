# Fast Site Search for WooCommerce

Finds products by barcode, variation code, attribute and review, and keeps shop filters right, as fast as Fast Site Search.

`readme.txt` is the wordpress.org listing. This file is for GitHub only.

## Develop

```bash
composer install   # coding standards and tests
composer lint      # WordPress standards, and compatibility with PHP 8.3 and up
composer fix       # fix what can be fixed automatically
composer test      # unit tests, without WordPress
bin/build          # dist/fast-site-search-for-woocommerce.zip, holding exactly what wordpress.org gets
```

`.distignore` lists what stays out of the release.

## Architecture

The code is domain-driven. Each bounded context has its own directory in `src/`:

```text
src/
  Plugin.php             builds every context's module and boots it
  <Context>/
    <Context>Module.php  connects the context's classes
    Domain/              rules and the interfaces they need; pure PHP
    Application/         use cases, one invokable class each; pure PHP
    Infrastructure/      implementations of those interfaces: tables, WordPress data
    WordPress/           hooks, screens, routes and commands that call the use cases
```

`tests/ArchitectureTest.php` fails when Domain or Application uses WordPress or an outer layer.

## Release

1. Set the new version in `fast-site-search-for-woocommerce.php` (the header and `VERSION`) and in the `Stable tag` of `readme.txt`, and add
   the version to the changelog there.
2. Commit, then tag the commit with the bare version and push both:

   ```bash
   git tag 1.0.0 && git push origin main 1.0.0
   ```

The release workflow builds the zip, runs Plugin Check, and attaches the zip to a GitHub release. Once the
`WPORG_APPROVED` variable is `true`, it also commits the release to the wordpress.org SVN repository.

## Publish on wordpress.org

1. Submit the zip from a release at <https://wordpress.org/plugins/developers/add/>. The account needs two-factor
   authentication, and the plugin directory reviews one new plugin per author at a time.
2. After approval, create an SVN password in the wordpress.org account settings and store the credentials here:

   ```bash
   gh secret set SVN_USERNAME
   gh secret set SVN_PASSWORD
   gh variable set WPORG_APPROVED --body true
   ```

3. Run the release workflow again for the approved tag, or push the next one.

Put the listing's images in `.wordpress-org/`: `icon-256x256.png`, `banner-1544x500.png`, `screenshot-1.png`. They go
to the SVN `assets` directory with the next release, not into the plugin.
