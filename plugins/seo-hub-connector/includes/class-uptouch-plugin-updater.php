<?php
/**
 * Updates a plugin from GitHub Releases of uptouchmedia/wp-plugins.
 *
 * Shared by every plugin in that repository: copy this file unchanged into a
 * plugin's includes/ folder and register it from the main file:
 *
 *     require_once __DIR__ . '/includes/class-uptouch-plugin-updater.php';
 *     ( new Uptouch_Plugin_Updater( __FILE__, 'my-plugin', MY_PLUGIN_VERSION, 'My Plugin', 'One line.' ) )->register();
 *
 * The plugin header must have "Update URI: https://github.com/uptouchmedia/wp-plugins",
 * so WordPress never asks WordPress.org about it (where another plugin could own
 * the same slug) and calls the "update_plugins_github.com" filter instead.
 *
 * Releases are tagged "<slug>/v<version>" and carry "<slug>.zip" plus
 * "<slug>.json" (version, requires, requires_php, tested).
 *
 * Every plugin that ships this file loads whichever copy WordPress reads first,
 * so keep changes backward compatible, or rename the class.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uptouch_Plugin_Updater' ) ) {

	final class Uptouch_Plugin_Updater {

		const REPO = 'uptouchmedia/wp-plugins';

		/** Releases older than this many pages (of 100) are not searched. */
		const MAX_PAGES = 5;

		private $file;
		private $slug;
		private $version;
		private $name;
		private $description;

		/**
		 * @param string $file        The plugin's main file (__FILE__).
		 * @param string $slug        Release slug: tags are "<slug>/v1.2.3", assets "<slug>.zip".
		 * @param string $version     The installed version.
		 * @param string $name        Shown in the "View details" window.
		 * @param string $description Shown in the "View details" window.
		 */
		public function __construct( $file, $slug, $version, $name, $description ) {
			$this->file        = $file;
			$this->slug        = $slug;
			$this->version     = $version;
			$this->name        = $name;
			$this->description = $description;
		}

		public function register() {
			add_filter( 'update_plugins_github.com', array( $this, 'offer_update' ), 10, 3 );
			add_filter( 'plugins_api', array( $this, 'plugin_details' ), 10, 3 );
			add_action( 'upgrader_process_complete', array( $this, 'forget' ) );
			// Before core's own update check, which runs on this hook at priority 10.
			add_action( 'load-update-core.php', array( $this, 'forget_on_force_check' ), 0 );
		}

		public static function cache_key( $slug ) {
			return 'uptouch_release_' . md5( $slug );
		}

		/** "Check again" on Dashboard → Updates must ask GitHub, not the cache. */
		public function forget_on_force_check() {
			if ( ! empty( $_GET['force-check'] ) && current_user_can( 'update_plugins' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only clears a cache.
				$this->forget();
			}
		}

		public function forget() {
			delete_site_transient( self::cache_key( $this->slug ) );
		}

		/**
		 * The newest published release of this plugin, or null when there is
		 * none or GitHub cannot be reached. Cached for 6 hours (1 hour after a
		 * failure).
		 *
		 * @return array|null version, package, url, notes, requires, requires_php, tested.
		 */
		public function latest_release() {
			$key    = self::cache_key( $this->slug );
			$cached = get_site_transient( $key );
			if ( false !== $cached ) {
				return is_array( $cached ) ? $cached : null;
			}

			$found = $this->find_release();
			if ( false === $found ) {
				set_site_transient( $key, 'none', HOUR_IN_SECONDS );
				return null;
			}
			if ( $found ) {
				$found = array_merge( $found, $this->read_manifest( $found['manifest'] ) );
				unset( $found['manifest'] );
			}
			set_site_transient( $key, $found ? $found : 'none', 6 * HOUR_IN_SECONDS );
			return $found;
		}

		/**
		 * Searches the repository's releases, newest first, for this plugin's.
		 * Other plugins' releases share the list, so it pages on until one of
		 * this plugin's turns up.
		 *
		 * @return array|null|false The release, null when there is none, false when GitHub failed.
		 */
		private function find_release() {
			$pattern  = '#^' . preg_quote( $this->slug, '#' ) . '/v(\d+\.\d+\.\d+)$#';
			$download = 'https://github.com/' . self::REPO . '/releases/download/';
			$latest   = null;

			for ( $page = 1; $page <= self::MAX_PAGES; $page++ ) {
				$response = wp_remote_get(
					'https://api.github.com/repos/' . self::REPO . '/releases?per_page=100&page=' . $page,
					array(
						'timeout' => 10,
						'headers' => array(
							'Accept'     => 'application/vnd.github+json',
							'User-Agent' => $this->slug . '/' . $this->version,
						),
					)
				);
				if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
					return false;
				}
				$releases = json_decode( wp_remote_retrieve_body( $response ), true );
				if ( ! is_array( $releases ) ) {
					return false;
				}

				foreach ( $releases as $release ) {
					if ( ! empty( $release['draft'] ) || ! empty( $release['prerelease'] ) ) {
						continue;
					}
					if ( ! preg_match( $pattern, isset( $release['tag_name'] ) ? (string) $release['tag_name'] : '', $m ) ) {
						continue;
					}
					$zip      = null;
					$manifest = null;
					foreach ( isset( $release['assets'] ) ? (array) $release['assets'] : array() as $asset ) {
						$url = isset( $asset['browser_download_url'] ) ? (string) $asset['browser_download_url'] : '';
						// Only ever install files published in this repository's own releases.
						if ( ! isset( $asset['name'] ) || 0 !== strpos( $url, $download ) ) {
							continue;
						}
						if ( $this->slug . '.zip' === $asset['name'] ) {
							$zip = $url;
						} elseif ( $this->slug . '.json' === $asset['name'] ) {
							$manifest = $url;
						}
					}
					if ( $zip && ( null === $latest || version_compare( $m[1], $latest['version'], '>' ) ) ) {
						$latest = array(
							'version'  => $m[1],
							'package'  => $zip,
							'manifest' => $manifest,
							'url'      => isset( $release['html_url'] ) ? (string) $release['html_url'] : '',
							'notes'    => isset( $release['body'] ) ? (string) $release['body'] : '',
						);
					}
				}

				if ( $latest || count( $releases ) < 100 ) {
					break;
				}
			}
			return $latest;
		}

		/** Minimum WordPress and PHP versions published with the release. */
		private function read_manifest( $url ) {
			$fields = array( 'requires' => null, 'requires_php' => null, 'tested' => null );
			if ( ! $url ) {
				return $fields;
			}
			$response = wp_remote_get( $url, array( 'timeout' => 10 ) );
			if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
				return $fields;
			}
			$data = json_decode( wp_remote_retrieve_body( $response ), true );
			foreach ( array_keys( $fields ) as $field ) {
				if ( isset( $data[ $field ] ) && preg_match( '/^\d+(\.\d+){0,2}$/', (string) $data[ $field ] ) ) {
					$fields[ $field ] = (string) $data[ $field ];
				}
			}
			return $fields;
		}

		public function offer_update( $update, $plugin_data, $plugin_file ) {
			if ( plugin_basename( $this->file ) !== $plugin_file ) {
				return $update; // Another plugin that also updates from GitHub.
			}
			$release = $this->latest_release();
			if ( ! $release ) {
				return $update;
			}
			// WordPress compares this version with the installed one, and holds
			// back an update whose requires_php the server does not meet.
			return array_filter(
				array(
					'slug'         => $this->slug,
					'version'      => $release['version'],
					'url'          => $release['url'],
					'package'      => $release['package'],
					'requires'     => $release['requires'],
					'requires_php' => $release['requires_php'],
					'tested'       => $release['tested'],
				)
			);
		}

		/* The "View version details" window on the Plugins screen. */
		public function plugin_details( $result, $action, $args ) {
			if ( 'plugin_information' !== $action || ! isset( $args->slug ) || $this->slug !== $args->slug ) {
				return $result;
			}
			$release = $this->latest_release();
			return (object) array_filter(
				array(
					'name'          => $this->name,
					'slug'          => $this->slug,
					'version'       => $release ? $release['version'] : $this->version,
					'author'        => 'Uptouch Media',
					'homepage'      => 'https://github.com/' . self::REPO,
					'requires'      => $release ? $release['requires'] : null,
					'requires_php'  => $release ? $release['requires_php'] : null,
					'tested'        => $release ? $release['tested'] : null,
					'download_link' => $release ? $release['package'] : null,
					'sections'      => array(
						'description' => esc_html( $this->description ),
						'changelog'   => $release ? '<pre>' . esc_html( $release['notes'] ) . '</pre>' : '',
					),
				)
			);
		}
	}
}
