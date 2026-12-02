<?php
/** Exercise the installed WordPress client with an ephemeral signing key and in-process provider responses. */
if ( '1' !== getenv( 'FORUS_WC_TEST_ENV' ) || ! defined( 'FORUS_WP_CLIENT_ID' ) || 'synthetic-wordpress' !== FORUS_WP_CLIENT_ID ) { throw new RuntimeException( 'Synthetic identity site required.' ); }
$b64 = static fn( $s ) => rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' );
$jwks_cache = 'openid_connect_jwks_' . md5( FORUS_Identity::ISSUER . '/protocol/openid-connect/certs' );
delete_transient( $jwks_cache ); // This disposable issuer gets a fresh test key each run.
$markup = do_shortcode( '[forus_sign_in]' );
if ( ! isset( $GLOBALS['wp_widget_factory']->widgets['FORUS_Sign_In_Widget'] ) || ! preg_match( '/href="([^"]+)"/', $markup, $m ) ) { throw new RuntimeException( 'Sign-in widget unavailable' ); }
$url = html_entity_decode( $m[1] ); parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
if ( ! str_starts_with( $url, FORUS_Identity::ISSUER . '/protocol/openid-connect/auth?' ) || 'S256' !== $q['code_challenge_method'] || 'code' !== $q['response_type'] || $q['redirect_uri'] !== admin_url( 'admin-ajax.php?action=openid-connect-authorize' ) ) { throw new RuntimeException( 'Authorization request differs' ); }
$key = openssl_pkey_new( array( 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048 ) );
if ( ! $key ) { throw new RuntimeException( 'Test RSA key unavailable' ); }
$rsa = openssl_pkey_get_details( $key )['rsa'];
$sub = wp_generate_uuid4();
$claims = array( 'iss' => FORUS_Identity::ISSUER, 'aud' => FORUS_WP_CLIENT_ID, 'sub' => $sub, 'nonce' => $q['nonce'], 'iat' => time(), 'exp' => time()+300, 'email' => $sub . '@example.test', 'email_verified' => true, 'preferred_username' => 'shopper-' . $sub, 'name' => 'Test shopper' );
$payload = $b64( wp_json_encode( array( 'alg' => 'RS256', 'kid' => $sub ) ) ) . '.' . $b64( wp_json_encode( $claims ) );
openssl_sign( $payload, $signature, $key, OPENSSL_ALGO_SHA256 );
$token = $payload . '.' . $b64( $signature );
$provider = static function ( $pre, $args, $target ) use ( $claims, $q, $token, $sub, $rsa, $b64 ) {
	$path = FORUS_Identity::ISSUER . '/protocol/openid-connect/';
	switch ( $target ) {
		case $path . 'certs': $body = array( 'keys' => array( array( 'kid' => $sub, 'alg' => 'RS256', 'kty' => 'RSA', 'use' => 'sig', 'n' => $b64( $rsa['n'] ), 'e' => $b64( $rsa['e'] ) ) ) ); break;
		case $path . 'userinfo': $body = $claims; break;
		case $path . 'token':
			if ( $b64( hash( 'sha256', $args['body']['code_verifier'], true ) ) !== $q['code_challenge'] ) { throw new RuntimeException( 'PKCE verifier differs' ); }
			$body = array( 'token_type' => 'Bearer', 'access_token' => 'in-process', 'id_token' => $token, 'expires_in' => 300 ); break;
		default: return new WP_Error( 'blocked', 'External requests are disabled for this fixture' );
	}
	return array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => wp_json_encode( $body ) );
};
$user = null; $redirect = static function ( $location ) { throw new RuntimeException( 'return-to-site ' . $location ); };
add_action( 'openid-connect-generic-user-logged-in', static function ( $u ) use ( &$user ) { $user = $u; } );
add_filter( 'pre_http_request', $provider, 1, 3 ); add_filter( 'wp_redirect', $redirect, -100 );
$_GET = array( 'code' => 'synthetic-code', 'state' => $q['state'] ); $_REQUEST = $_GET;
try {
	try { OpenID_Connect_Generic::instance()->client_wrapper->authentication_request_callback(); } catch ( RuntimeException $e ) { if ( ! str_starts_with( $e->getMessage(), 'return-to-site ' ) || ! $user ) { throw $e; } }
$expected_role = class_exists( 'WooCommerce' ) ? 'customer' : 'subscriber';
if ( ! $user || $user->user_email !== $claims['email'] || $user->roles !== array( $expected_role ) ) { throw new RuntimeException( 'Unexpected account or role' ); }
	echo "PASS FORUS sign-in widget, signed OIDC callback, PKCE and least-privilege WordPress account.\n";
} finally {
	delete_transient( $jwks_cache );
	remove_filter( 'pre_http_request', $provider, 1 ); remove_filter( 'wp_redirect', $redirect, -100 );
	if ( $user && $user->user_email === $claims['email'] ) { require_once ABSPATH.'wp-admin/includes/user.php'; wp_delete_user( $user->ID ); }
}
