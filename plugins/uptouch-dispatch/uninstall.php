<?php
/** Removes settings and the API key. Newsletters and the consent record stay in the database. */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
delete_option( 'updp_api_key' );
delete_option( 'updp_settings' );
