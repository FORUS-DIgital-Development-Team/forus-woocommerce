<?php
// Trust the disposable realm's own certificate only on the pilot identity origin.
add_filter( 'http_request_args', static function ( $args, $url ) {
	if ( str_starts_with( $url, 'https://identity.test:8443/' ) || str_starts_with( $url, 'https://pilot.test/' ) ) {
		$args['sslcertificates'] = '/etc/ssl/certs/ssl-cert-snakeoil.pem';
	}
	return $args;
}, 10, 2 );
add_filter( 'openid-connect-generic-settings', static function ( $settings ) {
	$settings->allow_internal_idp = true;
	return $settings;
}, 1 );
add_action( 'template_redirect', static function () {
	if ( isset( $_GET['pilot_whoami'] ) ) {
		$user = wp_get_current_user();
		wp_send_json( array( 'email' => (string) $user->user_email, 'roles' => array_values( $user->roles ) ) );
	}
} );
