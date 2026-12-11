=== SEO Hub Connector ===
Contributors: uptouchmedia
Requires at least: 5.8
Tested up to: 6.9
Requires PHP: 7.2
Stable tag: 0.6.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Lets the SEO Hub dashboard read and update SEO titles, meta descriptions and image alt text.

== Description ==

Adds REST API endpoints under /wp-json/seo-hub/v1/ that SEO Hub uses to publish approved SEO titles, meta descriptions and image alt text. Titles and descriptions are saved in the active SEO plugin's own fields (Yoast SEO, Rank Math, SEOPress, The SEO Framework or All in One SEO). With no SEO plugin active, the connector prints the title and description itself.

Alt text for images inside a post's content is written into the content itself, as a normal edit that WordPress keeps a revision of (needs WordPress 6.2 or newer). Only images without alt text are changed unless SEO Hub asks otherwise. Cover blocks are left alone.

Only logged-in users who can edit a post can read or change its values. SEO Hub signs in with a WordPress application password.

The plugin has no settings and never contacts SEO Hub. It checks GitHub for new versions along with WordPress's own update checks, and straight away when you press Check again under Dashboard → Updates. Updates are found only while the plugin is active.
