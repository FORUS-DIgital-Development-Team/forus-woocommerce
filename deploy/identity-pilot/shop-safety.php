<?php
// This public shop contains only resettable sample data and accepts no orders.
add_action( 'send_headers', static function () {
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( 'Cache-Control: private, no-store, max-age=0' );
} );
add_filter( 'rest_pre_dispatch', static function ( $result, $server, $request ) {
	if ( 'POST' === $request->get_method() && preg_match( '~^/wc/store/v[0-9]+/checkout(?:/|$)~', $request->get_route() ) ) {
		return new WP_Error( 'pilot_checkout_only', 'This staging shop is for sign-in testing.', array( 'status' => 403 ) );
	}
	return $result;
}, 10, 3 );
add_action( 'woocommerce_after_checkout_validation', static function ( $data, $errors ) {
	$errors->add( 'pilot_checkout_only', 'This staging shop is for sign-in testing.' );
}, 10, 2 );
