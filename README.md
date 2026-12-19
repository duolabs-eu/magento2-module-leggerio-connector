# Leggerio Connector for Magento 2 (`DuoLabs_LeggerioConnector`)

Connects a Magento 2 shop to [Leggerio](https://leggerio.com), the page-speed service by Duo Labs. The service
optimises the shop's pages; the module stores the optimised copies in the shop and serves them from the shop's own
domain, on top of the full page cache (built-in or Varnish). No DNS, CDN or theme change is needed. Luma and Hyvä
themes are supported.

The module is free; it needs an active Leggerio subscription to work.

## Features

- Optimised copies of the storefront pages, refreshed when products, categories or CMS content change.
- Local copies of optimised images and fonts in `pub/media`.
- Cache warm-up from the sitemap.
- Optional field data (speed of real visitors) and a split test of optimised copies against the original pages, only
  with the shop's consent setting and the visitor's analytics consent.
- Back to the original pages at any time: Enable Connector = No in the admin, or
  `bin/magento config:set greenlight/general/enabled 0` and `cache:flush`.

## Requirements

- Magento Open Source or Adobe Commerce 2.4.6 to 2.4.9
- PHP 8.1 to 8.5 with the `sodium` extension (bundled with PHP)
- `DuoLabs_Base` 0.1.0 or newer (installed by Composer)
- Full page cache enabled, Magento cron running

## Install

Most shops install the whole set with `composer require duolabs/leggerio`. The connector on its own:

```bash
composer require duolabs/module-leggerio-connector
bin/magento module:enable DuoLabs_Base DuoLabs_LeggerioConnector
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy   # production mode only
bin/magento cache:enable greenlight_pages
bin/magento cache:flush
```

Without Composer: first unpack the zip of [DuoLabs_Base](https://github.com/duolabs-eu/magento2-module-base/releases)
into `app/code/DuoLabs/Base` (every Duo Labs module needs it), then the zip of this module from its Releases page into
`app/code/DuoLabs/LeggerioConnector`.

Then open Stores > Configuration > Leggerio > Page Speed Service, enter the Service URL and the API Key from your
Leggerio account and let cron run. Step by step: [installation guide](https://leggerio.com/docs/install).

## Commands

```bash
bin/magento greenlight:status        # state of the connection, pages and copies
bin/magento greenlight:warmup        # queue the sitemap URLs of all store views
bin/magento greenlight:purge --all   # delete the stored copies
bin/magento greenlight:varnish:vcl   # print the VCL snippet for Varnish
```

More in the documentation: https://leggerio.com/docs.

## Data

What the module exchanges with the Leggerio service is listed in section 6 of the [licence](LICENSE) and in the
documentation.

## Licence

Free to use under the [Duo Labs extension licence](LICENSE) (also at https://leggerio.com/extension-license). The
Leggerio service itself is a paid subscription under the Leggerio Terms of Service.

## Support

Documentation: https://leggerio.com/docs. Questions: info@duolabs.eu.
