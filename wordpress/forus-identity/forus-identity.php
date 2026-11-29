<?php
/**
 * Plugin Name: FORUS Identity
 * Description: Sign in to WordPress and WooCommerce with FORUS.
 * Version: 0.1.0
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Requires Plugins: daggerhart-openid-connect-generic
 * License: GPL-2.0-or-later
 */
defined( 'ABSPATH' ) || exit;

final class FORUS_Identity {
	const ISSUER = 'https://auth.forus.digital/realms/forus';
	private static bool $configured = false;

	public static function settings( $settings ) {
		if ( ! class_exists( 'OpenID_Connect_Generic' ) || version_compare( OpenID_Connect_Generic::VERSION, '3.11.5', '<' ) ||
			! defined( 'FORUS_WP_CLIENT_ID' ) || ! defined( 'FORUS_WP_CLIENT_SECRET' ) || ! FORUS_WP_CLIENT_ID || ! FORUS_WP_CLIENT_SECRET ||
			'https' !== wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ) ) { return $settings; }
		$base = self::ISSUER . '/protocol/openid-connect/';
		if ( ( ! empty( $settings->issuer ) && self::ISSUER !== $settings->issuer ) ||
			( ! empty( $settings->endpoint_login ) && $base . 'auth' !== $settings->endpoint_login ) ) { return $settings; }
		$settings->issuer = self::ISSUER;
		$settings->endpoint_login = $base . 'auth';
		$settings->endpoint_token = $base . 'token';
		$settings->endpoint_userinfo = $base . 'userinfo';
		$settings->endpoint_jwks = $base . 'certs';
		$settings->endpoint_end_session = $base . 'logout';
		$settings->client_id = FORUS_WP_CLIENT_ID;
		$settings->client_secret = FORUS_WP_CLIENT_SECRET;
		$settings->scope = 'openid profile email';
		$settings->identity_key = 'sub';
		$settings->enable_pkce = true;
		$settings->no_sslverify = false;
		$settings->link_existing_users = false;
		$settings->link_unverified_users = false;
		$settings->login_type = 'button';
		$settings->login_button_text = 'Sign in with FORUS';
		$settings->alternate_redirect_uri = false;
		self::$configured = true;
		return $settings;
	}
	public static function new_user( $data ) {
		if ( self::$configured ) { $data['role'] = class_exists( 'WooCommerce' ) && get_role( 'customer' ) ? 'customer' : 'subscriber'; }
		return $data;
	}
	public static function button(): string {
		if ( is_user_logged_in() ) { return '<span>' . esc_html( sprintf( 'Signed in as %s', wp_get_current_user()->display_name ) ) . '</span>'; }
		if ( ! self::$configured || ! shortcode_exists( 'openid_connect_generic_login_button' ) ) { return ''; }
		return do_shortcode( '[openid_connect_generic_login_button button_text="Sign in with FORUS"]' );
	}
	public static function setup(): void {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
		echo '<div class="wrap"><h1>FORUS Identity</h1><p>' . esc_html( self::$configured ? 'FORUS sign-in is configured.' : 'FORUS sign-in needs configuration.' ) . '</p>';
		echo '<p>Activate OpenID Connect Generic Client 3.11.5 or later on an HTTPS site. Register this site as a confidential client in the FORUS realm with this exact callback:</p><code>' . esc_html( admin_url( 'admin-ajax.php?action=openid-connect-authorize' ) ) . '</code>';
		echo '<p>Set FORUS_WP_CLIENT_ID and FORUS_WP_CLIENT_SECRET in wp-config.php. A site using a different identity provider must configure its provider before enabling FORUS sign-in. Use the FORUS Sign-in widget or add <code>[forus_sign_in]</code> in a Shortcode block.</p></div>';
	}
}
add_filter( 'openid-connect-generic-settings', array( 'FORUS_Identity', 'settings' ) );
add_filter( 'openid-connect-generic-alter-user-data', array( 'FORUS_Identity', 'new_user' ) );
add_shortcode( 'forus_sign_in', array( 'FORUS_Identity', 'button' ) );
add_action( 'admin_menu', static function () {
	add_options_page( 'FORUS Identity', 'FORUS Identity', 'manage_options', 'forus-identity', array( 'FORUS_Identity', 'setup' ) );
} );

final class FORUS_Sign_In_Widget extends WP_Widget {
	public function __construct() { parent::__construct( 'forus_sign_in', 'FORUS Sign-in' ); }
	public function widget( $args, $instance ) {
		$html = FORUS_Identity::button();
		if ( '' !== $html ) { echo $args['before_widget'] . $html . $args['after_widget']; }
	}
}
add_action( 'widgets_init', static function () { register_widget( 'FORUS_Sign_In_Widget' ); } );
