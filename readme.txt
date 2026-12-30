=== Clean Maintenance ===
Contributors: couchdev
Tags: maintenance, maintenance mode, multisite, coming soon, rest api
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.12.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A lean maintenance mode for single sites and multisite networks: your own page, scheduling, HTTP 503 and an optional REST API lock.

== Description ==

Clean Maintenance shows visitors a calm maintenance page while you and everyone with the right role keep working on the site as usual. Search engines get HTTP status 503 with a "Retry-After" header, so they know the break is only temporary.

It does one thing and stays out of your way: no page builder, no contact forms, no tracking, no upsell.

= Features =

* **Mode:** off, on, or scheduled with start and end picked from a calendar (in the site's time zone).
* **Only certain areas:** turn it round – the site is open and only the pages, paths or older posts you list are closed, for example to open a site step by step. An area can open by itself at a set time.
* **Your own page:** any WordPress page – even a draft or a private page – becomes the maintenance page, shown in the style of your theme without header and footer, with background image and colour.
* **Classic design:** a simple standalone page with heading, text and background, independent of the theme.
* **Exceptions:** one slug or IP address per line, comments with #. The dashboard, login and robots.txt always stay reachable.
* **Roles:** decide who still sees the site and who may use the dashboard; everyone else is redirected. Network administrators can never lock themselves out.
* **REST API lock:** lock the REST API for visitors who are not logged in – always or only during maintenance – with a list of namespaces that stay public (for example oEmbed).
* **Search engines:** HTTP 503 with Retry-After, optionally let bots through or send "noindex".
* **Robots.txt & sitemap (always, not only during maintenance):** own rules below the lines WordPress writes into robots.txt; choose which post types, taxonomies and authors appear in WordPress's sitemap (tags, formats and authors are left out by default); the maintenance page is never in it; a "Hide from search engines" switch in the editor sets noindex and removes a post or page from the sitemap. The sitemap stays reachable during maintenance unless you turn that off.
* **Small comforts:** a red "Maintenance mode active" notice in the admin bar with a switch to turn it off, and a preview of the maintenance page.
* **Multisite:** every site has its own settings. The network admin shows all sites with their state, turns them on and off in bulk and adds a dashboard widget.
* **Translation ready:** English and German included.

= Privacy =

Clean Maintenance does not collect, store or send any personal data and does not contact external services. It sets no cookies.

== Installation ==

1. Upload the folder `clean-maintenance` to `/wp-content/plugins/`, or install the ZIP file via "Plugins → Add New → Upload Plugin".
2. Activate the plugin – in a multisite network preferably network-wide.
3. Go to "Settings → Maintenance mode", choose your maintenance page and turn the mode on.

== Frequently Asked Questions ==

= Can I lock myself out? =

No. Network administrators always have access, and the dashboard and login stay reachable.

= Does maintenance mode hurt my ranking? =

The maintenance page answers with HTTP 503 and a Retry-After header. This tells search engines that the break is temporary.

= Do the block editor and Jetpack still work when the REST API is locked? =

Yes. Only requests without a login are locked, and namespaces such as `jetpack` and `wpcom` are on the list of exceptions by default.

= How do I show my own design? =

Create a page with the block editor, ideally as a draft or private page, and choose it as the maintenance page. It is shown with your theme's styles but without header and footer.

= Is there a hook for developers? =

The action `clean_maintenance_render` fires right before the maintenance page is printed. The filter `clean_maintenance_site_name` changes the name shown on the simple default notice.

== Screenshots ==

1. Settings of a site, ordered by task: status, appearance, access, search engines and comfort.
2. Classic design with a background image, coloured heading and text and a link to the dashboard.
3. Light text on a dark background image.
4. A holiday notice with emphasised text.
5. Bold colours and a construction motif.
6. Calm colours, no link.
7. Plain and simple – one sentence is enough.
8. Network dashboard widget: sites in maintenance, reachable and planned at a glance, each with a switch.
9. Network overview: all sites with state, period and maintenance page, switch one or many at once.

== Changelog ==

= 0.12.2 =
* While the whole site is closed, the sitemap also leaves out the front page entry, authors and the sitemaps of other plugins (such as a second language).

= 0.12.1 =
* While the whole site is closed, the sitemap lists only the pages that stay open (the exceptions); categories, tags and authors are left out. Search engines learn just the addresses they can read.

= 0.12.0 =
* New: a plan of steps instead of the single mode. Each step applies from a moment on – the whole site closed with a few pages open, the site open with a few areas closed, or everything open – and can show a maintenance page of its own.
* New: “Right now” shows what is closed at this moment and what changes next.
* Areas, pages that stay open and older posts are chosen from suggestions; start moments from a few quick choices.
* Older settings are taken over as a plan the first time the page is opened.

= 0.11.1 =
* New: single older posts can be opened while the rest stays closed: put their address in the exceptions. They then also appear in lists, search, archives, feeds and the sitemap.

= 0.11.0 =
* New: maintenance mode for certain areas only. The site is open, and just the listed pages or paths and, if you like, all posts published before a date show the maintenance page. An area can open by itself at a set time ("/ until 2027-01-01 00:00").
* Closed posts also stay out of lists, search, archives, feeds, previous/next links, the REST API and the sitemap; so do categories and tags that only hold closed posts. People with access see everything as before.
* For themes with database queries of their own: clean_maintenance_hidden_sql() returns the matching condition.

= 0.10.0 =
* New: clean_maintenance_once_link() gives one browser the access pass through a link that works once, within two minutes and only for network administrators. Clean Mobile Connect uses it so a paired phone can read posts during maintenance.

= 0.9.1 =
* Security: "let search engines through" only accepts addresses whose reverse name is a crawler name of the search engine the user agent names (Google, Bing, Apple, Yandex, Yahoo, Baidu, Petal) and resolves back to the same address. Cloud and hosting domains of the search engines no longer count; DuckDuckGo, Ecosia and Qwant cannot be verified by name and are left out.
* Security: the check costs little: unknown robots cause no DNS lookup, new lookups are limited per minute and paused after a slow one, a confirmed crawler is remembered for a day and a failed check for an hour per address range (IPv6: per /64, IPv4: per /24).
* Security: the home address reported by the router (IPv4 and IPv6 prefix, each on its own) counts for 30 days after the last report, so an address that is not reported any more no longer opens the sites. The time can be changed with the filter clean_maintenance_home_ttl.
* Security: an exception for a page or path no longer applies when the address picks other content by itself (?p=, ?page_id=, ?attachment_id=, ?pagename=).

= 0.9.0 =
* New: robots.txt and sitemap. Own rules are added below the lines WordPress writes into robots.txt. Each site chooses which post types, taxonomies and authors appear in WordPress's sitemap; tags, post formats and authors are left out by default. The maintenance page is never in the sitemap.
* New: "Hide from search engines" in the editor's sidebar – noindex on the page and out of the sitemap.
* New: the sitemap stays reachable during maintenance, like robots.txt (can be turned off).

= 0.8.0 =
* New: on pages that stay open during maintenance, menu, logo and footer only keep links that can be opened (or, by choice, no links to the site at all); the logo keeps leading to the home page, i.e. the maintenance page. A menu with a single entry left gives way to a single link to that entry; language switches stay when the translation is open. Classic menus and the header and footer of block themes are covered, including the theme's own blocks.
* New: an exception covers the page in every language (TranslatePress, Polylang; filter clean_maintenance_language_slugs).
* New: exceptions are a list – each entry has its own switch, a note and a remove button; switched-off entries stay without effect. Page suggestions while typing.

= 0.7.6 =
* Security: exceptions match whole path segments, never the query string – "?login" or "?feed" no longer open the site during maintenance. "wp-login" and "login" are no longer in the default exceptions.
* Security: the REST API lock follows the same rules as the front end and is decided after WordPress checked the login cookie; logged-in users without access no longer read content.
* Security: the router report never allow-lists the caller's IPv4 address (shared behind DS-Lite or carrier NAT); home prefixes are at most /48.
* Security: "Bots see the normal site" only applies to search engines confirmed by DNS.
* Security: password-protected or trashed pages are never shown as maintenance page; public REST namespaces match whole names.

= 0.7.5 =
* Network overview and site widget: open the maintenance page, and edit it when it is a page from WordPress.
* Site widget: the maintenance page is chosen with a search – recently edited pages first, drafts and private pages marked; the plain list stays as fallback.
* Phones in landscape: compact header, section links in one row, slim save bar, shorter page list.
* Tests also run on PHP 8.5.

= 0.7.4 =
* Turning sites on and off without reloading the page: network overview, network dashboard widget, site dashboard widget and the quick switch in the admin bar. Without JavaScript the links work as before.
* Phones: compact header, section links and filters in one row to swipe, long texts stay inside the cards.

= 0.7.3 =
* Settings and network pages use the full width on large screens.

= 0.7.2 =
* Dashboard widget: start and end stay inside the card, all fields share the same frame, height and rounded corners (Safari and iPad).

= 0.7.1 =
* Works together with Clean Short Links: one shared rule per site decides whether short links redirect, let their targets through or pause during maintenance, and whether short links that do not work show the maintenance page.
* Dashboard widget on every site: status, quick switch (off, on, scheduled), maintenance page and design.
* Other plugins can exempt requests with the filter `clean_maintenance_excluded` and show the maintenance page with `clean_maintenance_show_page()`.

= 0.7.0 =
* Always let through: visitors from your home network see every site of the network without logging in.
* Your router reports the home network: a secret update link for the user-defined DynDNS of a FRITZ!Box (or any router that sends its IPv6 prefix). Nothing in the home network has to be reachable from outside.
* Alternatively a DynDNS name; its current address is looked up every five minutes, IPv6 devices in the same home network are covered by the prefix.
* Access pass: a cookie that lets one browser through regardless of its address (iCloud Private Relay, mobile). Network administrators get it when they log in and keep it after logging out; a secret link gives it to any browser; renewing the link revokes all passes.
* Fixed addresses and ranges (CIDR, IPv4 and IPv6) network-wide and in the exceptions of every site, with a button that adds your current address.
* A guide pops up when private ranges are entered while requests arrive over the internet, explaining how to route them through a VPN tunnel.

= 0.6.1 =
* Every release is now checked against the WordPress.org plugin guidelines and with Plugin Check before it is published.
* No changes to the plugin's behaviour.

= 0.6.0 =
* New settings page: a status header with preview, cards ordered by task (status, appearance, access, search engines & API, comfort), section navigation, tiles for mode and design, switches, role chips and a live background swatch.
* Network overview redesigned: key figures, filter by state, a card per site with state, period and what it shows, quick switches and bulk actions.
* Network dashboard widget redesigned: key figures and a list of paused and planned sites with switches.
* Dependent fields also show and hide without JavaScript.
* Screenshots and example maintenance pages in the documentation.

= 0.5.0 =
* First public version.
* Maintenance mode off, on or scheduled; maintenance page from WordPress or classic design; exceptions for slugs and IP addresses; roles for site and dashboard access; HTTP 503 with Retry-After.
* Optional REST API lock for visitors who are not logged in.
* Multisite: overview of all sites, bulk switching and a network dashboard widget.
* English as base language, German translation included.
