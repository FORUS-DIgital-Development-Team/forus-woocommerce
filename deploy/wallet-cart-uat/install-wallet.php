<?php
// Register after the pilot has installed WooCommerce and before it serves a request.
defined( 'ABSPATH' ) || exit;
// Require the table created by WooCommerce itself before installing the gateway.
if ( ! function_exists( 'forus_pilot_attribute_table_exists' ) || ! forus_pilot_attribute_table_exists() ) {
	WP_CLI::error( 'WooCommerce attribute table missing after installation. Stopping shop setup.' );
}
WP_CLI::log( 'WooCommerce attribute table installed before wallet registration.' );
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$result = activate_plugin( 'forus-woocommerce/forus-woocommerce.php' );
if ( is_wp_error( $result ) ) {
    WP_CLI::error( 'Could not register the staging gateway. ' . $result->get_error_code() );
}
WP_CLI::success( 'Activated forus-woocommerce in the staging pilot with all payment methods disabled.' );

// Separate pilot catalogue. Use the brief's example ZAR price, never the live shop ID.
if ( ! wc_get_product_id_by_sku( 'FORUS-MUG-001' ) ) {
    $mug = new WC_Product_Simple();
    $mug->set_sku( 'FORUS-MUG-001' );
    $mug->set_name( 'The Daily Ritual Mug · Staging' );
    $mug->set_slug( 'daily-ritual-mug-staging' );
    $mug->set_short_description( 'FORUS Digital · Sample price for cart review only. Orders, payments and rewards are disabled.' );
    $mug->set_regular_price( '149.00' );
    $mug->set_catalog_visibility( 'hidden' );
    $mug->set_status( 'publish' );
    $mug->save();
}
