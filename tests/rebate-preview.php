<?php
// Run in an isolated installed WordPress via wp eval-file (with and without WooCommerce).
use function Forus\RebatePreview\{cents, page};
function pilot_check( $condition, $label ) {
	if ( ! $condition ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
}
function pilot_page( $input = null ) {
	$_SERVER['REQUEST_METHOD'] = null === $input ? 'GET' : 'POST';
	$_POST = $input ?? array();
	$_REQUEST = $_POST;
	if ( null !== $input && ! isset( $_POST['_wpnonce'] ) ) {
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'forus_rebate_preview' );
	}
	ob_start();
	try {
		page();
		return ob_get_contents();
	} finally {
		ob_end_clean();
	}
}
add_filter( 'wp_die_handler', static function () {
	return static function () { throw new DomainException( 'request denied' ); };
} );
$admin = get_current_user_id();
$writes = 0;
$mode = 'valid';
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$writes, &$mode ) {
	if ( 'https://sandbox-api.forus.digital/v1/rebates/calculations/preview' !== $url ) {
		throw new RuntimeException( 'Unexpected external request in pilot fixture' );
	}
	++$writes;
	$b = json_decode( $args['body'], true );
	if ( array_keys( $b ) !== array( 'programme_id', 'participant_id', 'category', 'amount' ) ||
		'bearer ' . FORUS_REBATE_TEST_KEY !== strtolower( $args['headers']['Authorization'] ) ||
		0 !== $args['redirection'] || 'POST' !== $args['method'] ) {
		throw new RuntimeException( 'Unexpected wire contract' );
	}
	$data = $b + array( 'object' => 'rebate_calculation', 'environment' => 'test', 'amount_unit' => 'minor', 'rebate_amount' => 35, 'settlement_performed' => false );
	if ( 'wrong_amount' === $mode ) { ++$data['amount']; }
	if ( 'settled' === $mode ) { $data['settlement_performed'] = true; }
	if ( 'wrong_scope' === $mode ) { $data['programme_id'] = 'prg_other'; }
	return array( 'headers' => array(), 'response' => array( 'code' => 'redirect' === $mode ? 302 : 200 ),
		'body' => wp_json_encode( $data ), 'cookies' => array() );
}, 10, 3 );
$shortcode = '[forus_rebate_example]';
delete_option( Forus\RebatePreview\SNAPSHOT );
$form = array( 'rebate_action' => 'preview', 'amount' => '10.01' );
pilot_check( str_contains( pilot_page( $form ), 'Set the sandbox programme' ) && 0 === $writes, 'default off' );
define( 'FORUS_REBATE_TEST_KEY', 'forus_test_sk_' . str_repeat( 'a', 48 ) );
define( 'FORUS_REBATE_PROGRAMME', 'prg_synthetic' );
pilot_check( cents( '9.0100' ) === 901 && cents( '0.01' ) === 1 && null === cents( '0.001' ) && null === cents( '-1' ) && null === cents( '1e5' ), 'exact minor units' );
pilot_check( str_contains( pilot_page(), 'FORUS sandbox rebates' ) && 0 === $writes, 'admin GET does not call sandbox' );
wp_set_current_user( 0 );
try { pilot_page( $form ); throw new RuntimeException( 'Anonymous call accepted' ); } catch ( DomainException $e ) {}
wp_set_current_user( $admin );
try { pilot_page( $form + array( '_wpnonce' => 'invalid' ) ); throw new RuntimeException( 'Bad nonce accepted' ); } catch ( DomainException $e ) {}
pilot_check( 0 === $writes, 'access and nonce checked before HTTP' );
pilot_check( str_contains( pilot_page( $form ), 'Calculated sandbox rebate of R0.35 on R10.01' ) && '' === do_shortcode( $shortcode ), 'private preview' );
$form['rebate_action'] = 'publish';
foreach ( array( 'wrong_amount', 'wrong_scope', 'redirect', 'settled' ) as $mode ) {
	pilot_page( $form );
	pilot_check( '' === do_shortcode( $shortcode ), "refused $mode" );
}
$mode = 'valid';
pilot_page( $form );
$count = $writes;
pilot_check( str_contains( do_shortcode( $shortcode ), 'R0.35 on R10.01' ) && $count === $writes, 'WordPress shopper reads saved example without HTTP' );
$stale = get_option( Forus\RebatePreview\SNAPSHOT );
$stale['time'] -= DAY_IN_SECONDS;
update_option( Forus\RebatePreview\SNAPSHOT, $stale );
pilot_check( '' === do_shortcode( $shortcode ), 'expired example hidden' );
pilot_page( array( 'rebate_action' => 'remove' ) );
pilot_check( false === get_option( Forus\RebatePreview\SNAPSHOT ), 'withdraw WordPress example' );
if ( class_exists( 'WC_Product_Simple' ) ) {
	update_option( 'woocommerce_currency', 'ZAR' );
	$p = new WC_Product_Simple();
	$p->set_name( 'Disposable pilot product' );
	$p->set_regular_price( '25.00' );
	$p->set_status( 'publish' );
	$p->save();
	$form['product_id'] = (string) $p->get_id();
	$sc = '[forus_rebate_example product_id="' . $form['product_id'] . '"]';
	pilot_check( str_contains( pilot_page( $form ), 'R25.00' ) && str_contains( do_shortcode( $sc ), 'R0.35 on R25.00' ), 'Woo product uses stored price, ignores form amount' );
	$product = wc_get_product( $p->get_id() );
	$GLOBALS['product'] = $product;
	ob_start();
	do_action( 'woocommerce_single_product_summary' );
	$output = ob_get_clean();
	pilot_check( str_contains( $output, 'Sandbox rebate example:' ), 'classic product page hook' );
	$p->set_regular_price( '26.00' );
	$p->save();
	pilot_check( '' === do_shortcode( $sc ), 'changed price hides published example' );
	update_option( 'woocommerce_currency', 'USD' );
	$count = $writes;
	pilot_check( str_contains( pilot_page( $form ), 'simple ZAR product' ) && $count === $writes, 'unsupported currency rejected' );
	pilot_page( array( 'rebate_action' => 'remove', 'product_id' => $form['product_id'] ) );
	pilot_check( '' === wc_get_product( $p->get_id() )->get_meta( Forus\RebatePreview\SNAPSHOT ), 'withdraw Woo example' );
	$p->delete( true );
}
