<?php
// Only this resettable WordPress pilot is provisioned through WP-CLI on boot.
defined( 'ABSPATH' ) || exit;
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'staging' !== wp_get_environment_type() ) {
	return;
}

function forus_pilot_attribute_table_exists(): bool {
	global $wpdb;
	$count = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s AND table_type = 'BASE TABLE'",
			$wpdb->prefix . 'woocommerce_attribute_taxonomies'
		)
	);
	if ( null === $count || $wpdb->last_error ) {
		WP_CLI::error( 'Cannot read the WooCommerce installation schema.' );
	}
	return 1 === (int) $count;
}

// WooCommerce 11.3.1 registers its attribute commands before its installation
// hook. A new shop has no attributes at this point. Prime only this process,
// never the persistent transient or any installed shop.
if ( false === get_option( 'woocommerce_db_version', false ) ) {
	add_filter( 'pre_transient_wc_attribute_taxonomies', static function ( $cached ) {
		if ( false !== $cached || forus_pilot_attribute_table_exists() ) {
			return $cached;
		}
		return array();
	} );
}
