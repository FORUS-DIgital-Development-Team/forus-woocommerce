<?php
use function Forus\RebatePreview\{cashback_choice, customer_cashback_receipt};
use const Forus\RebatePreview\{INTENT, RECEIPT, CHOICE};
function verify_cashback( $ok, $label ) {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	echo "PASS $label\n";
}
function receipt_text( $id ) {
	ob_start();
	customer_cashback_receipt( wc_get_order( $id ) );
	return ob_get_clean();
}
define( 'FORUS_WC_SANDBOX_CASHBACK', true );
define( 'FORUS_REBATE_TEST_KEY', 'forus_test_sk_' . str_repeat( 'a', 48 ) );
define( 'FORUS_REBATE_PROGRAMME', 'prg_sandbox' );
define( 'FORUS_WP_CLIENT_ID', 'wp-disposable' );
$actor = wp_insert_user( array( 'user_login' => 'fixture-member-' . wp_get_environment_type(), 'user_pass' => wp_generate_password(), 'role' => 'customer' ) );
wp_set_current_user( $actor );
$claim = array( 'sub' => 'synthetic-forus-sub', 'aud' => FORUS_WP_CLIENT_ID, 'iss' => 'https://auth.forus.digital/realms/forus' );
update_user_option( $actor, 'openid-connect-generic-subject-identity', $claim['sub'], true );
if ( 'production' === wp_get_environment_type() ) {
	update_user_option( $actor, 'openid-connect-generic-last-id-token-claim', $claim );
	verify_cashback( ! Forus\RebatePreview\cashback_enabled(), 'production environment refuses sandbox tracking' );
	return;
}
update_user_option( $actor, 'openid-connect-generic-last-id-token-claim', array_merge( $claim, array( 'iss' => 'https://example.test' ) ) );
verify_cashback( '' === Forus\RebatePreview\customer_ref( $actor ), 'customer from another issuer is ineligible' );
update_user_option( $actor, 'openid-connect-generic-last-id-token-claim', $claim );
ob_start(); cashback_choice(); $ui = ob_get_clean();
verify_cashback( str_contains( $ui, 'MahalaX (MHX)' ) && str_contains( $ui, 'Rand (ZAR)' ), 'both customer choices visible with illustrative rate' );

$calls = 0; $fail = false;
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$calls, &$fail ) {
	if ( Forus\RebatePreview\ENDPOINT !== $url ) { return $pre; }
	$b = json_decode( $args['body'], true ); ++$calls;
	verify_cashback( 75000 === $b['amount'] && 'retail' === $b['category'] && preg_match( '/^wc_[a-f0-9]{64}$/D', $b['participant_id'] ), 'discounted merchandise cents and opaque participant on wire' );
	$data = $b + array( 'id' => 'calc_' . wp_generate_uuid4(), 'object' => 'rebate_calculation', 'environment' => 'test',
		'amount_unit' => 'minor', 'rebate_amount' => 2625, 'settlement_performed' => false );
	return array( 'headers' => array(), 'response' => array( 'code' => $fail ? 503 : 200 ), 'body' => wp_json_encode( $data ), 'cookies' => array() );
}, 10, 3 );
$new_order = static function () use ( $actor ) {
	$o = wc_create_order( array( 'customer_id' => $actor ) ); $o->set_currency( 'ZAR' ); $o->set_payment_method( 'fixture' );
	$item = new WC_Order_Item_Product(); $item->set_name( 'Fixture product' ); $item->set_subtotal( '900' ); $item->set_total( '750' ); $o->add_item( $item );
	$shipping = new WC_Order_Item_Shipping(); $shipping->set_method_title( 'Fixture delivery' ); $shipping->set_total( '20' ); $o->add_item( $shipping );
	$o->calculate_totals( false ); $o->save(); return $o;
};
$rand = $new_order();
do_action( 'woocommerce_checkout_order_created', $rand );
verify_cashback( 'ZAR' === $rand->get_meta( INTENT )['choice'], 'classic checkout defaults to rand' );
$_POST = array( 'forus_reward' => 'MHX', 'forus_cashback_nonce' => 'invalid' );
do_action( 'woocommerce_save_account_details', $actor );
verify_cashback( 'MHX' !== get_user_option( CHOICE, $actor ), 'invalid preference nonce ignored' );
$_POST['forus_cashback_nonce'] = wp_create_nonce( 'forus_cashback_choice' );
do_action( 'woocommerce_save_account_details', $actor );
$mhx = $new_order(); do_action( 'woocommerce_store_api_checkout_order_processed', $mhx );
do_action( 'woocommerce_store_api_checkout_order_processed', wc_get_order( $rand->get_id() ) );
verify_cashback( 'ZAR' === wc_get_order( $rand->get_id() )->get_meta( INTENT )['choice'], 'retry keeps the original order choice after an account preference change' );
verify_cashback( 'MHX' === $mhx->get_meta( INTENT )['choice'] && 'ZAR' === $rand->get_meta( INTENT )['choice'], 'Blocks snapshots MHX and earlier order keeps ZAR' );
Forus\RebatePreview\record_cashback( $mhx->get_id() );
verify_cashback( 0 === $calls, 'unpaid order has no calculation' );
$rand->payment_complete( 'fixture-zar' );
verify_cashback( str_contains( receipt_text( $rand->get_id() ), 'R26.25 tracked in rand' ), 'ZAR receipt on payment completion' );
$fail = true;
$mhx->payment_complete( 'fixture-mhx' );
verify_cashback( ! wc_get_order( $mhx->get_id() )->get_meta( RECEIPT ) && $mhx->is_paid(), 'sandbox outage leaves paid order eligible for retry' );
$fail = false;
do_action( 'woocommerce_order_action_forus_retry_cashback', wc_get_order( $mhx->get_id() ) );
verify_cashback( str_contains( receipt_text( $mhx->get_id() ), 'R26.25 tracked as 1.3125 MHX' ), 'MHX receipt preserves rand amount and six-decimal conversion' );
$count = $calls;
do_action( 'woocommerce_payment_complete', $mhx->get_id() );
verify_cashback( $count === $calls && 1312500 === wc_get_order( $mhx->get_id() )->get_meta( RECEIPT )['mhx_units'], 'duplicate notification preserves one receipt' );
wp_set_current_user( 0 );
verify_cashback( '' === receipt_text( $mhx->get_id() ), 'guest cannot see customer receipt' );
wp_set_current_user( $actor );
$refund = wc_create_refund( array( 'amount' => '10', 'order_id' => $mhx->get_id(), 'refund_payment' => false ) );
verify_cashback( ! is_wp_error( $refund ) && str_contains( receipt_text( $mhx->get_id() ), 'On hold' ), 'partial refund holds receipt for review' );
$mhx = wc_get_order( $mhx->get_id() );
$mhx->update_status( 'refunded' );
verify_cashback( str_contains( receipt_text( $mhx->get_id() ), 'Void' ), 'refunded order shows void receipt' );
