=== Creative Passenger Redirect Manager for Kinsta ===
Contributors: wimkroegman
Tags: redirects, kinsta, 301, slug, seo
Requires at least: 7.0
Tested up to: 7.2
Stable tag: 1.0.1
Requires PHP: 8.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Automatically creates server-level redirects in Kinsta when post or page slugs change, and lets you manage all redirect rules from wp-admin.

== Description ==

**Never lose a visitor to a changed URL again.**

Change the slug of a published post or page — in the block editor, the classic editor or via Quick Edit — and Creative Passenger Redirect Manager for Kinsta instantly creates a 301 redirect at server level in Kinsta. No manual work in MyKinsta, no forgotten redirects, no broken links.

The redirects are resolved by Kinsta's servers, before WordPress loads.

**Manage everything from wp-admin**

* Add, edit and delete Kinsta redirect rules in a native WordPress list table — with search, sorting, bulk actions and pagination
* Works with every permalink structure, including categories, dates and nested pages
* Convert WordPress' own old-slug redirects to server-level redirects, individually or in bulk
* Export all rules to CSV

**Built for professionals**

* Store your API key wherever fits your workflow — plugin settings, the Connectors screen or your server configuration
* Automate redirect management via the REST API or WP-CLI thanks to WordPress Abilities
* Optional fallback mode lets WordPress record slug changes too, as a safety net

**Requirements**

* A WordPress site hosted on Kinsta
* A Kinsta API key (MyKinsta → Company Settings → API Keys)
* WordPress 7.0 or higher, PHP 8.1 or higher

Kinsta® is a registered trademark of Kinsta Inc. This plugin is an independent product of Creative Passenger and is not affiliated with, endorsed by or sponsored by Kinsta Inc.

== External services ==

This plugin connects to the **Kinsta API** (`https://api.kinsta.com`) to manage server-level redirect rules. This connection is required for the plugin to function.

**What is sent and when:**

* Your Kinsta API key (as an authorization header) and the configured Kinsta environment ID are sent with every API request.
* Redirect rule data (source path, destination URL, redirect type and the site's domain name) is sent when a redirect is created, updated or deleted — either automatically after a slug change or manually from the admin screen.
* The redirect rule list is requested when you open the Kinsta Redirects tab, refresh or export the list, or when an AI agent uses the list ability.

No personal data of site visitors is ever sent to Kinsta by this plugin.

This service is provided by Kinsta Inc.: [terms of service](https://kinsta.com/legal/terms-of-service/), [privacy policy](https://kinsta.com/legal/privacy-policy/).

== Installation ==

1. Upload the plugin files to `/wp-content/plugins/creative-passenger-redirect-manager-for-kinsta/`, or install the plugin through the WordPress plugins screen directly.
2. Activate the plugin through the Plugins screen in WordPress.
3. Create an API key in MyKinsta (Company Settings → API Keys).
4. Store the key on the Settings → Connectors screen (Kinsta connector), or enter it on the plugin's Settings tab.
5. Go to Settings → Redirect Manager and open the Settings tab, fill in your Environment ID (use the "Parse URL" helper) and click "Test Connection".

== Frequently Asked Questions ==

= Is this an official Kinsta plugin? =

No. This is an independent plugin by Creative Passenger. Kinsta® is a registered trademark of Kinsta Inc.; this plugin is not affiliated with or endorsed by Kinsta Inc.

= What is a server-level redirect? =

A redirect rule that Kinsta's web server applies before WordPress and PHP run. You can also see and manage these rules in MyKinsta, under Redirects.

= Where do I find my Environment ID? =

Open your site in MyKinsta. The URL looks like `https://my.kinsta.com/sites/details/SITE_ID/ENVIRONMENT_ID?idCompany=...`. The second UUID is the Environment ID. You can also paste the full URL into the "Quick Setup" field on the Settings tab and click "Parse URL".

= Does this work with the block editor and Quick Edit? =

Yes. Slug changes are detected in the block editor, the classic editor and Quick Edit.

= What happens to WordPress' own slug redirects? =

Redirects that WordPress recorded before you installed the plugin keep working. Until you have entered your API key and Environment ID, nothing changes and WordPress keeps handling slug changes itself. After that, new slug changes are redirected by Kinsta and WordPress no longer records them. Enable the WordPress fallback option on the Advanced tab if you want WordPress to record them as well, as a safety net in case the Kinsta API is temporarily unreachable.

= Does creating the redirect slow down saving? =

No. When a slug changes, the redirect job is queued and processed in the background right after the post is saved, so saving does not wait for Kinsta. Until the rule reaches Kinsta (usually within seconds) the old URL is not redirected yet — enable the WordPress fallback option on the Advanced tab if you want WordPress to cover that brief window.

= Does the plugin slow down my site? =

No. The plugin only does work in the admin area and when a slug changes. The redirects it creates are handled by Kinsta's servers.

= Where is my API key stored? =

The plugin uses the first key it finds, in this order: the `KINSTA_API_KEY` environment variable, a `KINSTA_API_KEY` PHP constant, the Kinsta connector on the Settings → Connectors screen, and finally the plugin's own settings field.

== Changelog ==

= 1.0.1 =
* Redirects that WordPress recorded before the plugin was installed now keep working.
* WordPress keeps handling slug changes itself until the Kinsta API key and Environment ID are entered.
* Redirect rules and error messages from the Kinsta API are sanitized before they are stored or shown.
* Rules without a domain can be found again when editing them in the redirects list.
* The notices script only loads on post list screens and while a redirect is being created.
* Clearer descriptions in the readme and on the settings screen.

= 1.0.0 =
* Initial public release.
* Automatic 301 redirects on slug changes (block editor, classic editor and Quick Edit), correct for every permalink structure. Changing a slug back updates the existing rule instead of creating a redirect loop. Older redirects are pointed straight at the new URL, so visitors never pass through a redirect chain.
* Full redirect management in the native list-table layout: add, edit, sortable and paginated lists with Created and Updated dates, native bulk actions, live search, a per-page Screen Option and CSV export.
* Bulk deletes run as a single Kinsta API call and automatically remove duplicate rules with the same source path.
* Convert existing WordPress `_wp_old_slug` redirects to Kinsta server-level redirects; bulk conversions run as a single Kinsta API call.
* API key management via the WordPress Connectors screen, environment variable, PHP constant or plugin settings. A key saved in the plugin settings is never printed back into the page.
* WordPress Abilities (create, list, delete redirects) for REST/CLI/AI-agent automation.
* Optional WordPress fallback mode and configurable notice duration.
* In-editor snackbar confirmation when a slug change creates a redirect in the block editor.
* Slug-change redirects are created in the background; failures surface as a persistent admin notice.
* Progress and confirmation notices while a redirect is created in the background — in the editor, after Quick Edit, and when navigating away mid-creation.

== Upgrade Notice ==

= 1.0.1 =
Redirects that WordPress recorded earlier keep working, and data from the Kinsta API is sanitized.

= 1.0.0 =
Initial public release.
