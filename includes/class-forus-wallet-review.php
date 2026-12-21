<?php
/** Non-payment cart handoff for the isolated staging shop. No WC order is created. */
defined( 'ABSPATH' ) || exit;

final class FORUS_Wallet_Review {
	const SHOP = 'https://wallet-hold---forus-shop-pilot-6kg73n2nhq-bq.a.run.app';
	const API  = 'https://wallet-hold---forus-connect-uat-6kg73n2nhq-bq.a.run.app/api/forus/woocommerce/v1';
	const OPEN = 'https://forus-connect-uat-586874764372.africa-south1.run.app/api/forus/woocommerce/open';
	const MERCHANT = 'forus-digital-woo-uat';

	private static function allowed(): bool {
		return 'staging' === wp_get_environment_type() &&
			'forus-shop-pilot' === getenv( 'K_SERVICE' ) && self::SHOP === getenv( 'PILOT_SHOP_ORIGIN' ) &&
			self::SHOP === untrailingslashit( home_url( '/' ) ) &&
			defined( 'FORUS_WC_UAT_REVIEW' ) && true === FORUS_WC_UAT_REVIEW &&
			defined( 'FORUS_MUG_LIVE_CHECKOUT' ) && false === FORUS_MUG_LIVE_CHECKOUT &&
			defined( 'FORUS_WC_ENABLE_TEST_CHECKOUT' ) && false === FORUS_WC_ENABLE_TEST_CHECKOUT &&
			defined( 'FORUS_WC_ENABLE_TEST_REFUNDS' ) && false === FORUS_WC_ENABLE_TEST_REFUNDS &&
			'no' === ( get_option( 'woocommerce_forus_settings', array() )['enabled'] ?? null ) &&
			strlen( (string) getenv( 'FORUS_SHOP_PILOT_SECRET' ) ) >= 32;
	}

	public static function register(): void {
		if ( ! self::allowed() ) { return; }
		add_action( 'woocommerce_api_forus_wallet_cart_attest', array( self::class, 'attest' ) );
		add_action( 'woocommerce_api_forus_wallet_review_return', array( self::class, 'back' ) );
		add_action( 'template_redirect', array( self::class, 'begin' ), 1 );
		add_filter( 'the_content', array( self::class, 'panel' ), 30 );
		add_action( 'wp_footer', static function () { echo self::panel( '' ); }, 4 );
	}

	private static function nonce_action(): string {
		return 'forus_cart_review_' . WC()->session->get_customer_id();
	}

	public static function panel( string $content ): string {
		static $shown = false;
		if ( $shown || is_admin() || ! is_cart() || ! WC()->session || ! WC()->cart ||
			WC()->cart->is_empty() || 'ZAR' !== get_woocommerce_currency() ||
			( doing_filter( 'the_content' ) && ( ! in_the_loop() || ! is_main_query() ) ) ) {
			return $content;
		}
		$shown = true;
		return $content . '<section aria-label="FORUS Connect" style="padding:1.2rem;margin:1.2rem auto;max-width:44rem;border:1px solid #b8d7cb;border-radius:14px;background:#f2f8f5;color:#10382f">
			<strong>FORUS Connect wallet · Staging</strong>
			<p>Review your cart total and see whether your FORUS ID has a linked staging wallet. No order, payment or rewards.</p>
			<form action="' . esc_url( add_query_arg( 'forus_wallet_review', '1', wc_get_cart_url() ) ) . '" method="post">
			<input type="hidden" name="cart_nonce" value="' . esc_attr( wp_create_nonce( self::nonce_action() ) ) . '">
			<button class="button" style="padding:.85rem 1.15rem;border:0;border-radius:8px;color:white;background:#075e49;cursor:pointer" type="submit">Review in FORUS Connect</button></form></section>';
	}

	private static function sign( string $body ): string {
		// Only a purpose-specific derived key signs summaries. Neither key crosses the shop boundary.
		$key = hash_hkdf( 'sha256', getenv( 'FORUS_SHOP_PILOT_SECRET' ), 32, 'forus-woo-uat-cart-v1', self::SHOP );
		return hash_hmac( 'sha256', "cart-review-v1\n" . $body, $key );
	}

	// Connect calls this fixed shop URL to authenticate a summary, even on a different instance.
	public static function attest(): void {
		nocache_headers();
		$body = file_get_contents( 'php://input', false, null, 0, 2049 );
		$signature = $_SERVER['HTTP_X_FORUS_CART'] ?? '';
		$challenge = $_SERVER['HTTP_X_FORUS_CHALLENGE'] ?? '';
		if ( ! self::allowed() || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! is_string( $body ) ||
			strlen( $body ) > 2048 || ! is_string( $signature ) || ! is_string( $challenge ) ||
			! preg_match( '/^[A-Za-z0-9_-]{43}$/D', $challenge ) || ! hash_equals( self::sign( $body ), $signature ) ) {
			wp_send_json( array( 'review' => false ), 403 );
		}
		$data = json_decode( $body, true );
		if ( ! is_int( $data['issued'] ?? null ) || abs( time() - $data['issued'] ) > 90 ||
			self::MERCHANT !== ( $data['merchant'] ?? null ) || 'ZAR' !== ( $data['currency'] ?? null ) ) {
			wp_send_json( array( 'review' => false ), 403 );
		}
		wp_send_json( array( 'review' => true, 'challenge' => $challenge, 'digest' => hash( 'sha256', $body ) ) );
	}

	public static function back(): void {
		nocache_headers();
		wp_safe_redirect( wc_get_cart_url(), 303 );
		exit;
	}

	private static function stop(): void {
		wp_die( 'This cart review is unavailable. Return to your cart to try again. No payment was made.',
			'FORUS Connect', array( 'response' => 409, 'back_link' => true ) );
	}

	public static function begin(): void {
		if ( '1' !== ( $_GET['forus_wallet_review'] ?? null ) ) { return; }
		nocache_headers();
		if ( ! self::allowed() || ! is_cart() || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ||
			self::SHOP !== ( $_SERVER['HTTP_ORIGIN'] ?? '' ) || ! WC()->session || ! WC()->cart ||
			! is_string( $_POST['cart_nonce'] ?? null ) || ! wp_verify_nonce( wp_unslash( $_POST['cart_nonce'] ), self::nonce_action() ) ||
			WC()->cart->is_empty() || 'ZAR' !== get_woocommerce_currency() || 2 !== wc_get_price_decimals() ) {
			self::stop();
		}
		WC()->cart->calculate_totals();
		try {
			$cents = FORUS_Policy::minor( wc_format_decimal( WC()->cart->get_total( 'edit' ), 2 ), 2 );
		} catch ( InvalidArgumentException $e ) { self::stop(); }
		$count = WC()->cart->get_cart_contents_count();
		if ( (float) (int) $count !== (float) $count || $count < 1 || $count > 9999 || $cents > 100000000 ) { self::stop(); }
		$mugs = 0;
		foreach ( WC()->cart->get_cart() as $line ) {
			if ( 'FORUS-MUG-001' === $line['data']->get_sku() ) { $mugs += (int) $line['quantity']; }
		}
		$reference = bin2hex( random_bytes( 16 ) );
		$raw = wp_json_encode( array(
			'merchant' => self::MERCHANT, 'reference' => $reference, 'currency' => 'ZAR',
			'items' => (int) $count, 'mugs' => $mugs, 'amountMinor' => $cents, 'issued' => time(),
		) );
		if ( ! is_string( $raw ) ) { self::stop(); }
		$response = wp_safe_remote_post( self::API . '/payments/merchant-reviews', array(
			'redirection' => 0, 'timeout' => 35, 'limit_response_size' => 8192,
			'headers' => array( 'Content-Type' => 'application/json', 'X-Forus-Cart' => self::sign( $raw ) ), 'body' => $raw,
		) );
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) { self::stop(); }
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		$ticket = $data['checkout']['ticket'] ?? null;
		if ( 'forus-merchant-checkout-v1' !== ( $data['contract'] ?? null ) || 'test' !== ( $data['environment'] ?? null ) ||
			self::MERCHANT !== ( $data['merchant_id'] ?? null ) || $reference !== ( $data['reference'] ?? null ) ||
			'ZAR' !== ( $data['currency'] ?? null ) || $cents !== ( $data['amountMinor'] ?? null ) ||
			true !== ( $data['cart_review'] ?? null ) || false !== ( $data['payments'] ?? null ) ||
			false !== ( $data['live'] ?? null ) || false !== ( $data['rewards'] ?? null ) ||
			false !== ( $data['refunds'] ?? null ) || 'POST' !== ( $data['checkout']['method'] ?? null ) ||
			self::OPEN !== ( $data['checkout']['url'] ?? null ) || ! is_string( $ticket ) ||
			! preg_match( '/^[a-zA-Z0-9_.-]{80,2048}$/D', $ticket ) ) { self::stop(); }

		$nonce = bin2hex( random_bytes( 16 ) );
		header( 'Referrer-Policy: origin' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( "Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'; script-src 'nonce-$nonce'; form-action https://" . wp_parse_url( self::OPEN, PHP_URL_HOST ) );
		echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
			<title>FORUS Connect · Cart review</title><main><form method="post" action="' . esc_url( self::OPEN ) . '">
			<input type="hidden" name="ticket" value="' . esc_attr( $ticket ) . '">
			<button type="submit">Continue to FORUS Connect to review your cart</button></form></main>
			<script nonce="' . esc_attr( $nonce ) . '">document.forms[0].submit()</script></html>';
		exit;
	}
}
