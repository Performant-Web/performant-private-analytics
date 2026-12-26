=== Performant Private Analytics ===
Tags: analytics, statistics, privacy, page views, google analytics alternative
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See which pages people read and where they came from. No cookies, no IP addresses stored, nothing sent to anyone.

== Description ==

Performant Private Analytics is in development and not yet released.

== Changelog ==

= 0.1.0 =
* In development. Copy diagnostics on the Tools tab and in Site Health.
* Privacy: suggested text for the site's privacy policy, shown in Settings → Privacy → Policy Guide. It says what is counted, that no cookies are set, no IP address is stored and nothing is sent off the site.
* CSV export: a read that fails part way now ends the file with a `# Export incomplete` line. Large-fixture test runs on PHP 8.0 and 8.1.
* WooCommerce: declared compatible with order tables (HPOS) and the cart and checkout blocks. No order data is read.
