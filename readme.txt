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

Performant Private Analytics counts page views and shows which pages people read and where they came from. If you want wordpress analytics no cookies, this is privacy friendly analytics that runs on your own site: no cookies, no IP addresses stored, nothing sent to anyone.

For each day it stores:

* the path of each page viewed, without the query string;
* the domain of the site that linked to it (the referrer domain), not the full address;
* the number of views.

It never stores an IP address, a user agent, a cookie, a full referrer address, a query string or a row for each visit. It sets no cookies, so it is cookieless analytics. It also shows referrers and top pages, so you can see where readers came from.

It counts on pages served from a page cache, because the counting code is inline and posts to your own site.

The Analytics screen is free and shows views per day as a chart and a table, top pages, top referrers, a date range, totals, and the status of counting. You can export the pages, referrers and (once the not-found counts have been on) pages not found for a chosen range as CSV, clear all data, and set how long to keep data.

What it does not count:

* unique visitors, sessions, bounce rate and time on page;
* countries, devices and browsers;
* campaign (UTM) parameters, outbound links and downloads;
* a real-time view;
* 404 and search-result pages, unless you switch that on;
* people who are logged in to the site, unless you switch that on.

== Installation ==

1. Upload the plugin or install it from the Plugins screen, then activate it.
2. Open Analytics in the admin menu. Counting starts on the next public page view.

== FAQ ==

= Why do I see no numbers? =

If nothing appears after a logged-out visit, a security plugin may be blocking the REST API, or the theme may not call wp_footer. Allow the REST API route for the plugin in your security plugin, and check that your theme's footer template calls wp_footer().

= Why have the counts stopped updating? =

The Analytics screen shows this message: "Counts have not been updated for 20 minutes: WP-Cron is not running." WP-Cron runs when someone visits the site. On a quiet site or one with a page cache, it may not run. Make sure WP-Cron runs, or set up a server cron that calls wp-cron.php.

The screen can also say "Counting is paused: the buffer is full because updates have not run". This means views are waiting to be saved and the cron has not run to save them. Fix WP-Cron as above; the counts are saved on the next update.

= What does 'the analytics tables are missing' mean? =

The screen shows "Counting is paused: the analytics tables are missing or could not be created." Press Repair tables on the Analytics screen. If it fails again, your database user may lack the CREATE privilege; ask your host.

= What if the uploads folder can't be written to? =

The screen shows "Counting is paused: the uploads folder can't be written to." Views are held in a file in the uploads folder until they are saved. Check that the server can write to the uploads folder, then the counting resumes.

= What if saving the counts fails? =

The screen shows "Counting is paused: saving the counts to the database failed. Views are kept and will be saved on the next update." Nothing is lost; the views are saved on the next update. If it stays, ask your host whether the database is healthy.

= Does it set cookies or need a consent banner? =

It sets no cookies, uses no localStorage and stores no personal data. Whether your site needs a consent banner is for you to decide with your advisers. The plugin does not make legal claims for your site.

= Does it work with page caching? =

Yes. The beacon is inline in the page and posts to your site's own address, so a cached page still counts.

= What happens when I deactivate or delete it? =

Deactivating stops counting and removes its two scheduled jobs; your counts, settings and any views not yet added up are kept. Deleting the plugin removes its tables, settings, buffered views, uploads folder and scheduled jobs. If "Keep data on uninstall" is ticked on the Tools tab, the tables and settings stay; the buffered views and scheduled jobs are still removed.

== External services ==

Performant Private Analytics connects to no outside service and sends nothing off your site. No telemetry. The beacon posts only to your own site's address.

== Changelog ==

= 0.1.0 =
* In development. Copy diagnostics on the Tools tab and in Site Health.
* Settings: "Also count 404 and search-result pages", off by default. Search terms are never stored.
* Readme: what is counted and stored, what is not, and the status messages explained.
* Privacy: suggested text for the site's privacy policy, shown in Settings → Privacy → Policy Guide. It says what is counted, that no cookies are set, no IP address is stored and nothing is sent off the site.
* CSV export: a read that fails part way now ends the file with a `# Export incomplete` line. Large-fixture test runs on PHP 8.0 and 8.1.
* CSV export: a third file, pages not found (`date,path,views`), on the Tools tab once the 404 and search-result counts have been on. The (search) count is not in it.
* WooCommerce: declared compatible with order tables (HPOS) and the cart and checkout blocks. No order data is read.
