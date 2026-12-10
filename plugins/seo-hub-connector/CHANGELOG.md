# Changelog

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
