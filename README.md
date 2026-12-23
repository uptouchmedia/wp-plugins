# WordPress plugins

Custom WordPress plugins by Uptouch Media, one folder per plugin under `plugins/`.

| Plugin | What it does |
|---|---|
| [seo-hub-connector](plugins/seo-hub-connector) | Lets the SEO Hub dashboard read and update SEO titles and meta descriptions. |
| [uptouch-dispatch](plugins/uptouch-dispatch) | Newsletters: signup forms, double opt-in and a composer, sent through Resend. [Planned improvements](docs/uptouch-dispatch-roadmap.md). |

## Installing

Download the plugin's zip from [Releases](https://github.com/uptouchmedia/wp-plugins/releases) and upload it in WordPress under Plugins → Add New → Upload Plugin. Use the zip attached to a release, not GitHub's "Source code" download.

After that, plugins update themselves: new releases appear on the WordPress Plugins screen like any other update. Each plugin's header has an `Update URI` pointing here, so WordPress never confuses it with a WordPress.org plugin of the same name.

## Releasing a new version

1. Update the version in the plugin's main file header, its `*_VERSION` constant if it has one, and `Stable tag` in `readme.txt`.
2. Add a `## <version>` section to the plugin's `CHANGELOG.md`. It becomes the release notes.
3. Commit, then tag and push:

   ```bash
   git tag seo-hub-connector/v0.3.1
   git push origin main seo-hub-connector/v0.3.1
   ```

The Release workflow runs the tests, checks that the header, constant, readme and tag agree, builds `<plugin>.zip` and `<plugin>.json` (the minimum WordPress and PHP versions, taken from `readme.txt`), and publishes a GitHub release with both. Sites pick it up within about 12 hours, or straight away from Dashboard → Updates → Check again. WordPress holds the update back on a server whose PHP is older than the release needs.

Two limits of updating from GitHub: a site only looks for updates while the plugin is active, and a host that blocks WordPress.org's update service also stops these checks, because WordPress asks WordPress.org first.

Versions follow [semantic versioning](https://semver.org): patch for fixes, minor for new features, major for changes that need the other side (such as SEO Hub) to change too.

## Testing

Every push runs the Test workflow: a PHP syntax check on the oldest and newest supported PHP, and integration tests against a real WordPress in [WordPress Playground](https://wordpress.github.io/wordpress-playground/).

To run one integration test locally (needs Node 24.18+ and `jq`):

```bash
tests/seo-hub-connector/run.sh wordpress-seo
```

The uptouch-dispatch tests run on native PHP with a stand-in for the Resend API, so they need no account and send no email (needs PHP 7.4+, Python 3 with `requests`, and `git`):

```bash
tests/uptouch-dispatch/run.sh
```

To build a zip without releasing:

```bash
bin/build.sh seo-hub-connector
```

## Adding a plugin

1. Create `plugins/<slug>/<slug>.php` with a standard header including `Update URI: https://github.com/uptouchmedia/wp-plugins`, plus a `CHANGELOG.md` and a `readme.txt` with `Requires at least`, `Requires PHP`, `Tested up to` and `Stable tag`.
2. Copy `includes/class-uptouch-plugin-updater.php` from an existing plugin **unchanged**, and register it from the main file as its header comment shows. Every plugin shares this one class, and WordPress loads whichever copy it reads first, so keep changes to it backward compatible (or rename the class).
3. Add its tests to `.github/workflows/test.yml`.

## Licence

GPL-2.0-or-later. See [LICENSE](LICENSE).
