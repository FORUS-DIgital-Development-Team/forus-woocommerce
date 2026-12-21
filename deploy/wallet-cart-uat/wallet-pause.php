<?php
// Isolated pilot only. This revision cannot offer payments even if admin settings change.
defined( 'ABSPATH' ) || exit;
define( 'FORUS_MUG_LIVE_CHECKOUT', false );
define( 'FORUS_WC_ENABLE_TEST_CHECKOUT', false );
define( 'FORUS_WC_ENABLE_TEST_REFUNDS', false );
define( 'FORUS_WC_UAT_REVIEW', true );
add_filter( 'pre_option_woocommerce_forus_settings', static function () {
    return array(
        'enabled' => 'no', 'environment' => 'sandbox', 'merchant_id' => 'forus-digital-woo-uat',
        'api_base_url' => 'https://wallet-hold---forus-connect-uat-6kg73n2nhq-bq.a.run.app/api/forus/woocommerce/v1',
        'checkout_hosts' => 'forus-connect-uat-586874764372.africa-south1.run.app',
    );
} );
add_filter( 'woocommerce_available_payment_gateways', '__return_empty_array', PHP_INT_MAX );
