# Changelog

## 0.7.0

- New: adds a link to another page on the same site on words already in a page's text, and can take back a link it added. The link goes on the first place the words appear (any case, spaces or hyphens between words, a plural on the last word) in a paragraph, list or table, never in a heading, button, existing link, code, shortcode or block settings. Pages built with Elementor are changed in their text widgets, with Elementor's cached copies of the page cleared; other pages in their content, as a normal edit WordPress keeps a revision of. Refuses when the page already links to that page, links to itself, or (for users who may not post unfiltered HTML) has other HTML WordPress would strip on saving. The status endpoint lists `internal_links` under `features`.

## 0.6.0

- New: reports where Media Library images are still used (up to 20 per request), so SEO Hub can offer only truly unused images for deletion. Looks at the content and excerpts of every post, page and custom item in any status, the trash included (not revisions); post settings (featured images, page-builder data such as Elementor's, galleries, custom fields); site settings (logo, icon, theme and plugin settings, widgets); term images; user settings; and comments. Matches every file name the image has had (scaled, edited) and its ID in classes, block settings, shortcodes such as `[gallery ids="…"]`, lists and serialized settings. An image with no file recorded is always reported as used. Matches err towards "used". Needs a user who can edit others' posts and upload files; the status endpoint lists `media_usage` under `features`.

## 0.5.0

- New: sets the alt text of an image inside a post's content, matched by attachment ID, or by its path under the uploads folder at any size for images without one. Only fills in missing alt text unless asked to overwrite (never with empty text), skips cover blocks and images that already have that text, and saves a revision. For users who may not post unfiltered HTML, it refuses pages whose other HTML WordPress would strip on saving. Needs WordPress 6.2 or newer; the status endpoint lists `image_alt` under `features` when it is available.

## 0.4.0

- Supports All in One SEO: titles and descriptions are saved in its own table the way its posts-list quick edit saves them, leaving the post's other SEO settings (robots, social, keyphrases) as they are.
- A request that changes neither field no longer saves anything.

## 0.3.0

- Updates itself from GitHub Releases: new versions appear on the WordPress Plugins screen like any other update. Sites on 0.2.0 or older need this version uploaded once by hand.
- Keeps SEO plugin variables such as %%sitename%% and %category% intact when saving. Earlier versions could remove characters after a % sign.
- Returns 404 for a post that does not exist, instead of 403.
- Moved to the uptouchmedia/wp-plugins repository.
- Requires WordPress 5.8 or newer (needed for the update mechanism).

## 0.2.0

- Supports The SEO Framework.
- With All in One SEO or Slim SEO active, refuses to write and prints nothing, so tags are never doubled.
- Clears the page cache (WP Rocket, LiteSpeed, W3 Total Cache, WP Super Cache, WP Fastest Cache) after a change.
- The status endpoint reports whether the active SEO plugin is supported.

## 0.1.0

- First version: read and write SEO titles and meta descriptions for Yoast SEO, Rank Math and SEOPress, with fallback output when no SEO plugin is active.
