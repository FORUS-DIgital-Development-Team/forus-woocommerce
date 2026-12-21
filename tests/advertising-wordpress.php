<?php
/** Run via wp eval-file in disposable WordPress with the gateway active. No provider requests. */
if ( '1' !== getenv( 'FORUS_WC_TEST_ENV' ) ) { throw new RuntimeException( 'Disposable shop required.' ); }
function forus_ads_expect( $ok, $message ) {
	if ( ! $ok ) { throw new RuntimeException( $message ); }
	echo 'PASS ' . $message . PHP_EOL;
}
$key = bin2hex( random_bytes( 32 ) );
$old = get_option( 'forus_ads_store_key', false );
update_option( 'forus_ads_store_key', $key );
WC_Install::create_pages();
forus_ads_expect( wc_get_page_id( 'checkout' ) > 0, 'Disposable shop has a configured checkout page' );
wc_load_cart();
$products = array();
$order = null;
foreach ( array( 'Tagged product', 'Unlisted product' ) as $name ) {
	$p = new WC_Product_Simple();
	$p->set_name( $name ); $p->set_regular_price( '12.34' ); $p->set_status( 'publish' ); $p->save();
	$products[] = $p;
}
list( $p, $other ) = $products;
wp_set_object_terms( $p->get_id(), 'forus-advertise', 'product_tag' );
$request = new WP_REST_Request( 'GET', '/forus-ads/v1/products' );
try {
	$feed = rest_do_request( $request )->get_data();
	forus_ads_expect( hash( 'sha256', $key ) === $feed['proof'] && in_array( $p->get_id(), array_column( $feed['products'], 'id' ), true ) && ! in_array( $other->get_id(), array_column( $feed['products'], 'id' ), true ), 'Only tagged products are visible in the shop feed' );
	WC()->cart->add_to_cart( $other->get_id() );
	$order_id = $p->get_id();
	$_GET = array( 'forus_shop' => 'woo_' . substr( $feed['proof'], 0, 40 ), 'forus_product' => (string) $order_id, 'forus_click' => 'testticket.testsignature' );
	// Availability is simulated here. The adapter suite separately verifies the gateway's sandbox-only contract.
	$available = static function ( $gateways ) {
		$gateways['forus'] = WC()->payment_gateways()->payment_gateways()['forus']; return $gateways;
	};
	add_filter( 'woocommerce_available_payment_gateways', $available, 5 );
	$redirect = static function ( $location ) { throw new RuntimeException( 'redirect ' . $location ); };
	add_filter( 'wp_redirect', $redirect, -100 );
	try {
		for ( $i = 0; $i < 2; ++$i ) {
			$destination = '';
			try { FORUS_Advertised_Products::checkout(); }
			catch ( RuntimeException $e ) { $destination = $e->getMessage(); }
			forus_ads_expect( 'redirect ' . wc_get_checkout_url() === $destination,
				'Ad click lands on merchant checkout (expected ' . wc_get_checkout_url() . ', observed ' . $destination . ')' );
		}
	} finally { remove_filter( 'wp_redirect', $redirect, -100 ); remove_filter( 'woocommerce_available_payment_gateways', $available, 5 ); }
	forus_ads_expect( 2 === WC()->cart->get_cart_contents_count() && 'forus' === WC()->session->get( 'chosen_payment_method' ), 'Retry preserves existing cart and adds the advertised product once' );
	forus_ads_expect( array( 'forus' ) === array_keys( FORUS_Advertised_Products::gateways( array( 'forus' => true, 'cod' => true ) ) ), 'Advertised checkout offers FORUS payment' );
	$order = wc_create_order(); $order->set_payment_method( 'forus' );
	WC()->checkout()->create_order_line_items( $order, WC()->cart ); $order->calculate_totals(); $order->save();
	$calls = 0;
	$refunds = array();
	$receiver = static function ( $response, $args, $url ) use ( &$calls, &$refunds, $key, $p, $order ) {
		if ( ! str_ends_with( $url, '/v1/woo/conversions' ) ) { return $response; }
		++$calls; $body = json_decode( $args['body'], true );
		forus_ads_expect( 'Bearer ' . $key === $args['headers']['Authorization'] && $body['product'] === $p->get_id() && $body['order'] === (string) $order->get_id() && 'testticket.testsignature' === $body['ticket'], 'Conversion carries only store credentials, order reference, product and signed click' );
		if ( isset( $body['order_refund'] ) ) {
			forus_ads_expect( 4 === count( $body ), 'Refund report adds only the order-level status' );
			$refunds[] = $body['order_refund'];
			if ( 1 === count( $refunds ) ) { return new WP_Error( 'temporary', 'Simulated lost reply' ); }
			return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'recorded' => true, 'order_refund' => $body['order_refund'] ) ), 'headers' => array() );
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => '{"recorded":true}', 'headers' => array() );
	};
	add_filter( 'pre_http_request', $receiver, 10, 3 );
	try {
		FORUS_Advertised_Products::report( $order->get_id(), 0 ); forus_ads_expect( 0 === $calls, 'Unpaid checkout produces no conversion' );
		$order->payment_complete( 'synthetic-transaction' );
		FORUS_Advertised_Products::report( $order->get_id(), 0 ); forus_ads_expect( 0 === $calls, 'A paid flag alone produces no conversion' );
		$order->update_meta_data( '_forus_last_status', 'completed' ); $order->save();
		forus_ads_expect( (bool) as_has_scheduled_action( 'forus_advertising_paid', array( $order->get_id(), 0 ), FORUS_Advertised_Products::GROUP ), 'Gateway-confirmed order schedules conversion delivery' );
		FORUS_Advertised_Products::report( $order->get_id(), 1 ); FORUS_Advertised_Products::report( $order->get_id(), 2 );
		forus_ads_expect( 1 === $calls, 'Gateway confirmation produces a single acknowledged conversion across retries' );
		$partial = wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => '1.00', 'refund_payment' => false ) );
		forus_ads_expect( ! is_wp_error( $partial ) && as_has_scheduled_action( 'forus_advertising_refund', array( $order->get_id(), 0 ), FORUS_Advertised_Products::GROUP ), 'Local partial refund queues asynchronous advertising update' );
		do_action( 'forus_advertising_refund', $order->get_id(), 0 );
		forus_ads_expect( (bool) as_has_scheduled_action( 'forus_advertising_paid', array( $order->get_id(), 1 ), FORUS_Advertised_Products::GROUP ), 'A lost refund acknowledgement schedules recovery' );
		FORUS_Advertised_Products::report( $order->get_id(), 1 );
		FORUS_Advertised_Products::report( $order->get_id(), 2 );
		forus_ads_expect( array( 'partial', 'partial' ) === $refunds, 'Acknowledged partial refund is not sent again' );
		$remaining = wc_get_order( $order->get_id() )->get_remaining_refund_amount();
		$full = wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => $remaining, 'refund_payment' => false ) );
		forus_ads_expect( ! is_wp_error( $full ) && ! wc_get_order( $order->get_id() )->is_paid(), 'Fully refunded test order is no longer paid' );
		FORUS_Advertised_Products::report( $order->get_id(), 0 );
		FORUS_Advertised_Products::report( $order->get_id(), 1 );
		forus_ads_expect( 4 === $calls && array( 'partial', 'partial', 'full' ) === $refunds, 'Full refund acknowledged once without another sale' );
	} finally { remove_filter( 'pre_http_request', $receiver, 10 ); }
	wp_set_object_terms( $p->get_id(), array(), 'product_tag' ); $request->set_param( 'product', $p->get_id() );
	forus_ads_expect( array() === rest_do_request( $request )->get_data()['products'], 'Removing the tag withdraws the product' );
	$variable = new WC_Product_Variable();
	$size = new WC_Product_Attribute();
	$size->set_name( 'Size' ); $size->set_options( array( 'M', 'L' ) ); $size->set_visible( true ); $size->set_variation( true );
	$variable->set_name( 'Tagged shirt' ); $variable->set_status( 'publish' ); $variable->set_attributes( array( $size ) ); $variable->save();
	$products[] = $variable;
	$medium = new WC_Product_Variation();
	$medium->set_parent_id( $variable->get_id() ); $medium->set_attributes( array( 'size' => 'M' ) ); $medium->set_regular_price( '18.00' ); $medium->save();
	WC_Product_Variable::sync( $variable->get_id() );
	wp_set_object_terms( $variable->get_id(), 'forus-advertise', 'product_tag' );
	$_GET['forus_product'] = (string) $variable->get_id();
	add_filter( 'woocommerce_available_payment_gateways', $available, 5 );
	add_filter( 'wp_redirect', $redirect, -100 );
	try {
		try { FORUS_Advertised_Products::checkout(); }
		catch ( RuntimeException $e ) { forus_ads_expect( 'redirect ' . get_permalink( $variable->get_id() ) === $e->getMessage(), 'Variable product opens the merchant selection page' ); }
	} finally { remove_filter( 'wp_redirect', $redirect, -100 ); remove_filter( 'woocommerce_available_payment_gateways', $available, 5 ); }
	$cart_key = WC()->cart->add_to_cart( $variable->get_id(), 1, $medium->get_id(), array( 'attribute_size' => 'M' ) );
	$chosen = $cart_key ? WC()->cart->get_cart_item( $cart_key ) : array();
	forus_ads_expect( ( $chosen['forus_ad_click'] ?? '' ) === $_GET['forus_click'] && wc_get_checkout_url() === FORUS_Advertised_Products::choice_redirect( '', $variable ), 'The chosen variation carries the click to merchant checkout' );
} finally {
	$_GET = array();
	WC()->cart->empty_cart();
	if ( $order ) { $order->delete( true ); }
	foreach ( $products as $product ) { $product->delete( true ); }
	if ( false === $old ) { delete_option( 'forus_ads_store_key' ); } else { update_option( 'forus_ads_store_key', $old ); }
}
