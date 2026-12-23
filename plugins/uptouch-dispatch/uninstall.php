<?php
/** Removes settings and the API key. Newsletters and the consent record stay in the database. */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
delete_option( 'updp_api_key' );
delete_option( 'updp_settings' );
delete_option( 'updp_version' );
delete_option( 'updp_live_site' );
delete_option( 'updp_problem' );
delete_option( 'updp_limit_hit' );
