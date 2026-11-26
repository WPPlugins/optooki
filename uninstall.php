<?php
/**
 * Removes the settings when the plugin is deleted.
 *
 * @package Optooki
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $optooki_blog_id ) {
		switch_to_blog( $optooki_blog_id );
		delete_option( 'optooki_settings' );
		restore_current_blog();
	}
} else {
	delete_option( 'optooki_settings' );
}
delete_site_option( 'optooki_settings' );
