<?php
/** WooCommerce integration; existing gateway ID and settings option are retained. */
defined( 'ABSPATH' ) || exit;

class WC_FORUS_Gateway extends WC_Payment_Gateway {
	private FORUS_API $api;
	private FORUS_Service $service;
	private array $config;

	public function __construct() {
		$this->id = 'forus';
		$this->method_title = 'FORUS';
		$this->method_description = __( 'FORUS hosted checkout. The production mug pilot requires merchant provisioning.', 'forus-woocommerce' );
		$this->has_fields = false;
		$this->supports = array( 'products' );
		$this->init_form_fields();
		$this->init_settings();
		if ( 'sandbox' === $this->get_option( 'environment', 'sandbox' ) &&
			defined( 'FORUS_WC_ENABLE_TEST_REFUNDS' ) && true === FORUS_WC_ENABLE_TEST_REFUNDS ) {
			$this->supports[] = 'refunds';
		}
		$this->title = $this->get_option( 'title', 'FORUS' );
		$this->description = $this->get_option( 'description', 'Continue to FORUS secure checkout.' );
		$this->enabled = $this->get_option( 'enabled', 'no' );
		$this->config = $this->configuration();
		if ( 'live' === $this->config['environment'] ) {
			$this->title       = __( 'FORUS Connect wallet', 'forus-woocommerce' );
			$this->description = __( 'Review your order total, including shipping, then confirm payment in FORUS Connect. This purchase earns no LuckyX entries or rewards.', 'forus-woocommerce' );
		}
		$this->api = new FORUS_API( $this->config );
		$this->service = new FORUS_Service( $this->api, new FORUS_Store(), $this->config );
		add_action( 'woocommerce_update_options_payment_gateways_forus', array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( $this, 'order_diagnostics' ) );
	}

	public function init_form_fields(): void {
		$this->form_fields = array(
			'enabled' => array( 'title' => 'Enable FORUS', 'type' => 'checkbox', 'label' => 'Enable after release gates pass', 'default' => 'no' ),
			'title' => array( 'title' => 'Checkout title', 'type' => 'text', 'default' => 'FORUS' ),
			'description' => array( 'title' => 'Checkout description', 'type' => 'textarea', 'default' => 'Continue to FORUS secure checkout.' ),
			'environment' => array( 'title' => 'Environment', 'type' => 'select', 'default' => 'sandbox', 'options' => array( 'sandbox' => 'Sandbox', 'live' => 'Live' ) ),
			'api_base_url' => array( 'title' => 'API base URL', 'type' => 'url', 'default' => '', 'description' => 'Enter the merchant API URL supplied by FORUS, including /v1. No environment hostname is assumed.' ),
			'merchant_id' => array( 'title' => 'Merchant / tenant ID', 'type' => 'text', 'default' => '' ),
			'api_key' => array( 'title' => 'API key', 'type' => 'password', 'default' => '', 'description' => 'Leave blank to retain the saved key. FORUS_WC_API_KEY in wp-config.php takes precedence.' ),
			'webhook_secret' => array( 'title' => 'Webhook secret', 'type' => 'password', 'default' => '', 'description' => 'Required in every environment: at least 32 characters. Leave blank to retain. FORUS_WC_WEBHOOK_SECRET takes precedence.' ),
			'checkout_hosts' => array( 'title' => 'Approved checkout hosts', 'type' => 'text', 'default' => '', 'description' => 'Comma-separated exact HTTPS hostnames supplied by FORUS. Wildcards and IP addresses are forbidden.' ),
		);
	}

	private function configuration(): array {
		if ( 'live' === $this->get_option( 'environment', 'sandbox' ) ) {
			// Production credentials and the two approved endpoints are supplied
			// by the release owner, never inherited from the sandbox admin form.
			$base = defined( 'FORUS_MUG_API_BASE' ) ? rtrim( FORUS_MUG_API_BASE, '/' ) : '';
			return array(
				'environment' => 'live', 'base' => $base,
				'key' => defined( 'FORUS_MUG_API_KEY' ) ? FORUS_MUG_API_KEY : '',
				'secret' => defined( 'FORUS_MUG_WEBHOOK_SECRET' ) ? FORUS_MUG_WEBHOOK_SECRET : '',
				'merchant' => defined( 'FORUS_MUG_MERCHANT_ID' ) ? FORUS_MUG_MERCHANT_ID : '',
				'api_hosts' => array( strtolower( (string) wp_parse_url( $base, PHP_URL_HOST ) ) ),
				'checkout_hosts' => defined( 'FORUS_MUG_CHECKOUT_HOST' ) ? array( FORUS_MUG_CHECKOUT_HOST ) : array(),
				'currencies' => array( 'ZAR' => 2 ),
			);
		}
		$base = rtrim( (string) $this->get_option( 'api_base_url', '' ), '/' );
		$host = strtolower( (string) wp_parse_url( $base, PHP_URL_HOST ) );
		return array(
			'environment' => $this->get_option( 'environment', 'sandbox' ), 'base' => $base,
			'key' => defined( 'FORUS_WC_API_KEY' ) ? (string) FORUS_WC_API_KEY : (string) $this->get_option( 'api_key', '' ),
			'secret' => defined( 'FORUS_WC_WEBHOOK_SECRET' ) ? (string) FORUS_WC_WEBHOOK_SECRET : (string) $this->get_option( 'webhook_secret', '' ),
			'merchant' => (string) $this->get_option( 'merchant_id', '' ),
			'api_hosts' => array( $host ),
			'checkout_hosts' => array_values( array_filter( array_map( 'trim', explode( ',', strtolower( (string) $this->get_option( 'checkout_hosts', '' ) ) ) ) ) ),
			// The versioned sandbox merchant contract accepts ZAR minor units only.
			'currencies' => array( 'ZAR' => 2 ),
		);
	}

	public function is_available() {
		if ( 'live' === $this->config['environment'] ) {
			if ( ! $this->api->can_retry_create() || 'yes' !== $this->enabled ) { return false; }
			// Before the ad handoff adds the first line, checkout() verifies the ticket.
			if ( isset( $_GET['forus_shop'], $_GET['forus_product'] ) && '34' === $_GET['forus_product'] ) {
				return parent::is_available();
			}
			$cart = WC()->cart ? WC()->cart->get_cart() : array();
			$line = count( $cart ) === 1 ? reset( $cart ) : null;
			if ( ! $line || 34 !== (int) $line['product_id'] || empty( $line['forus_ad_click'] ) ) { return false; }
		}
		return $this->api->ready() && 'yes' === $this->enabled && parent::is_available();
	}

	public function live_mug_checkout_available(): bool {
		return 'live' === $this->config['environment'] && 'yes' === $this->enabled && $this->api->can_retry_create()
			&& ! is_wp_error( $this->api->capabilities() );
	}

	public function validate_password_field( $key, $value ) {
		// Password controls never contain an existing secret in the HTML response.
		$value = is_string( $value ) ? trim( $value ) : '';
		if ( '' === $value ) {
			return $this->get_option( $key, '' );
		}
		if ( preg_match( '/[\x00-\x20\x7f]/', $value ) || ( 'webhook_secret' === $key && strlen( $value ) < 32 ) ) {
			WC_Admin_Settings::add_error( 'FORUS credential rejected: use a valid key or a webhook secret of at least 32 characters.' );
			return $this->get_option( $key, '' );
		}
		return $value;
	}

	public function generate_password_html( $key, $data ) {
		$field = $this->get_field_key( $key );
		return '<tr><th scope="row"><label for="' . esc_attr( $field ) . '">' . esc_html( $data['title'] ) . '</label></th><td><input type="password" autocomplete="new-password" value="" id="' . esc_attr( $field ) . '" name="' . esc_attr( $field ) . '"><p>' . esc_html( $data['description'] ?? '' ) . '</p></td></tr>';
	}

	public function admin_options() {
		echo '<h2>FORUS</h2><p><strong>' . esc_html__( 'Production mug checkout requires the provisioned FORUS Digital merchant. The shop sets price and shipping.', 'forus-woocommerce' ) . '</strong></p>';
		echo '<p>' . esc_html__( 'Existing settings are retained. Sandbox checkout requires explicit test opt-in and a matching backend deployment. Provider/store acceptance is still required.', 'forus-woocommerce' ) . '</p>';
		echo '<p>Webhook URL: <code>' . esc_html( add_query_arg( 'wc-api', 'forus_webhook', home_url( '/' ) ) ) . '</code></p>';
		echo '<p><a href="https://github.com/FORUS-DIgital-Development-Team/forus-woocommerce">' . esc_html__( 'Merchant documentation and release status', 'forus-woocommerce' ) . '</a></p>';
		parent::admin_options();
		echo '<p>' . esc_html__( 'Save settings to check the configured merchant connection.', 'forus-woocommerce' ) . '</p>';
		// Use an external submit target rather than nesting a form inside WC settings.
		echo '<button type="submit" class="button" formaction="' . esc_url( admin_url( 'admin-post.php?action=forus_connection_test' ) ) . '" formmethod="post" name="forus_test_nonce" value="' . esc_attr( wp_create_nonce( 'forus_connection_test' ) ) . '">Check merchant connection</button>';
	}

	public function connection_test(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'Not authorised.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'forus_connection_test', 'forus_test_nonce' );
		$result = $this->api->capabilities();
		wp_die( esc_html( is_wp_error( $result ) ? $result->get_error_message() : 'The configured merchant connection is available.' ), 'FORUS merchant connection', array( 'response' => 200, 'back_link' => true ) );
	}

	public function process_payment( $order_id ): array {
		if ( ! $this->is_available() ) {
			return array( 'result' => 'failure' );
		}
		$result = $this->service->create( (int) $order_id );
		if ( is_wp_error( $result ) ) {
			$message = 'live' === $this->config['environment']
				? __( 'We could not confirm your wallet checkout. If you authorised a payment, check your wallet and contact the shop before trying again.', 'forus-woocommerce' )
				: __( 'FORUS checkout is currently unavailable. Please select another payment method or contact the merchant.', 'forus-woocommerce' );
			wc_add_notice( $message, 'error' );
			return array( 'result' => 'failure' );
		}
		$order = wc_get_order( $order_id );
		if ( $order->is_paid() ) {
			return array( 'result' => 'success', 'redirect' => $this->get_return_url( $order ) );
		}
		return array( 'result' => 'success', 'redirect' => add_query_arg( array( 'wc-api' => 'forus_checkout', 'order_id' => $order->get_id(), 'key' => $order->get_order_key() ), home_url( '/' ) ) );
	}

	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		return $this->service->refund( (int) $order_id, $amount, sanitize_text_field( $reason ) );
	}

	public function handle_webhook(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			status_header( 405 );
			header( 'Allow: POST' );
			exit;
		}
		$raw = file_get_contents( 'php://input', false, null, 0, 65537 );
		$header = $_SERVER['HTTP_X_FORUS_SIGNATURE'] ?? '';
		$result = $this->service->webhook( (string) $raw, is_string( $header ) ? $header : '' );
		$code = 200;
		if ( is_wp_error( $result ) ) {
			$code = 'forus_authentication' === $result->get_error_code() ? 401 : ( 'forus_event' === $result->get_error_code() ? 400 : 503 );
		}
		nocache_headers();
		status_header( $code );
		if ( 503 === $code ) {
			header( 'Retry-After: 60' );
		}
		exit( 200 === $code ? 'OK' : 'Unable to verify payment' );
	}

	// Authenticated, read-only final check. A browser redirect cannot authorise a charge.
	public function authorize_wallet_order(): void {
		nocache_headers();
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || 'live' !== $this->config['environment'] ||
			'yes' !== $this->enabled || ! $this->api->can_retry_create() ) {
			wp_send_json( array( 'error' => 'unavailable' ), 403 );
		}
		$raw = file_get_contents( 'php://input', false, null, 0, 4097 );
		$sig = $_SERVER['HTTP_X_FORUS_AUTHORIZATION'] ?? '';
		if ( ! is_string( $raw ) || strlen( $raw ) > 4096 || ! is_string( $sig ) ||
			! FORUS_Policy::signature( 'authorize:' . $raw, $sig, $this->config['secret'] ) ) {
			wp_send_json( array( 'error' => 'unavailable' ), 403 );
		}
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) || ! is_int( $data['issued'] ?? null ) || abs( time() - $data['issued'] ) > 30 ||
			! is_string( $data['nonce'] ?? null ) || ! preg_match( '/^[0-9a-f]{48}$/D', $data['nonce'] ) ||
			! is_string( $data['order'] ?? null ) || ! preg_match( '/^[1-9][0-9]{0,18}$/D', $data['order'] ) ||
			(string) (int) $data['order'] !== $data['order'] ) {
			wp_send_json( array( 'error' => 'unavailable' ), 403 );
		}
		$order = wc_get_order( (int) $data['order'] );
		$snapshot = $order ? $order->get_meta( '_forus_snapshot' ) : null;
		try {
			$amount = $order ? FORUS_Policy::minor( (string) $order->get_total(), 2 ) : null;
		} catch ( InvalidArgumentException $error ) {
			$amount = null;
		}
		if ( ! $order || ! $order->has_status( 'pending' ) || ! is_array( $snapshot ) || ! $amount ||
			! $this->service->current_snapshot_matches( $order, $snapshot ) ||
			'live' !== ( $snapshot['environment'] ?? '' ) || $this->config['merchant'] !== ( $snapshot['merchant'] ?? null ) ||
			'ZAR' !== ( $data['currency'] ?? '' ) || $amount !== ( $data['amount'] ?? null ) ||
			$amount !== ( $snapshot['amount'] ?? null ) || ( $data['reference'] ?? '' ) !== ( $snapshot['reference'] ?? null ) ||
			( $data['session'] ?? '' ) !== ( $snapshot['session'] ?? null ) ||
			$order->get_meta( '_forus_payment_session_id' ) !== $snapshot['session'] ||
			(int) $order->get_meta( '_forus_checkout_expires' ) <= time() ||
			'yes' === $order->get_meta( '_forus_manual_review' ) || ! $this->api->permits_mug_order( $order ) ) {
			wp_send_json( array( 'error' => 'unavailable' ), 409 );
		}
		wp_send_json( array( 'permission' => hash_hmac( 'sha256', 'allow:' . $raw, $this->config['secret'] ) ) );
	}

	public function render_checkout_bridge(): void {
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		$id = isset( $_GET['order_id'] ) && is_scalar( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		$key = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? wp_unslash( $_GET['key'] ) : '';
		$order = wc_get_order( $id );
		if ( ! $order || 'forus' !== $order->get_payment_method() || '' === $key || ! hash_equals( $order->get_order_key(), $key ) ) {
			wp_die( 'FORUS checkout is unavailable or expired.', '', array( 'response' => 403 ) );
		}
		// A second visit after a confirmed payment goes to the receipt, even during a pause.
		if ( $order->is_paid() && 'completed' === $order->get_meta( '_forus_last_status' ) && $order->get_transaction_id() ) {
			wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}
		if ( ! $this->api->can_retry_create() || ! in_array( $order->get_status(), array( 'pending', 'failed' ), true ) || (int) $order->get_meta( '_forus_checkout_expires' ) < time() ) {
			wp_die( 'FORUS checkout is unavailable or expired.', '', array( 'response' => 403 ) );
		}
		$live = 'live' === $this->config['environment'];
		if ( $live && ! $this->api->permits_mug_order( $order ) ) {
			wp_die( esc_html__( 'This mug checkout has closed. If you already authorised payment, check your wallet and contact the shop before trying again.', 'forus-woocommerce' ), '', array( 'response' => 410 ) );
		}
		$evidence = $this->api->status( (string) $order->get_meta( '_forus_payment_session_id' ) );
		$snapshot = $order->get_meta( '_forus_snapshot' );
		if ( is_wp_error( $evidence ) || ! is_array( $snapshot ) || ! FORUS_Policy::evidence_matches( $evidence, $snapshot )
			|| $order->get_currency() !== $snapshot['currency'] || ! is_int( $snapshot['decimals'] ?? null ) ) {
			wp_die( 'Payment status must be reconciled before checkout can continue.', '', array( 'response' => 409 ) );
		}
		try {
			$amount = FORUS_Policy::minor( (string) $order->get_total(), $snapshot['decimals'] );
		} catch ( InvalidArgumentException $error ) {
			$amount = null;
		}
		if ( $amount !== $snapshot['amount'] ) {
			wp_die( 'The order total changed. Please contact the shop before paying.', '', array( 'response' => 409 ) );
		}
		if ( 'pending' !== $evidence['status'] ) {
			if ( ! $live || 'completed' !== $evidence['status'] ) {
				wp_die( 'This checkout is closed. Please contact the shop if your wallet shows a debit.', '', array( 'response' => 409 ) );
			}
			// The existing webhook and scheduled reconciliation own the order transition.
			wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}
		$url = $order->get_meta( '_forus_checkout_url' );
		$fields = $order->get_meta( '_forus_checkout_fields' );
		if ( $live ) {
			if ( ! is_array( $fields ) || FORUS_API::CONNECT_BASE . '/open' !== $url || ( $fields['Session'] ?? null ) !== $snapshot['session'] ) {
				wp_die( 'Invalid wallet session.', '', array( 'response' => 409 ) );
			}
			// Connect binds this URL to the original order by digest. Keep the order key out of its database.
			$fields['ReturnUrl'] = $order->get_checkout_order_received_url();
			// Send only the shop origin, never an order key or signed click in the referrer.
			header( 'Referrer-Policy: origin' );
		}
		if ( ! FORUS_Policy::https_url( $url, $this->config['checkout_hosts'] ) || ! is_array( $fields ) ) {
			wp_die( 'Invalid checkout destination.', '', array( 'response' => 409 ) );
		}
		header( 'X-Content-Type-Options: nosniff' );
		$nonce = bin2hex( random_bytes( 16 ) );
		header( "Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'; style-src 'nonce-$nonce'; form-action https://" . wp_parse_url( $url, PHP_URL_HOST ) );
		echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>FORUS secure checkout</title>';
		echo '<style nonce="' . esc_attr( $nonce ) . '">*{box-sizing:border-box}body{font:1rem/1.5 system-ui;color:#132f2c;background:#f3f7f5;margin:0;padding:1rem}main{max-width:29rem;margin:6vh auto;background:white;border:1px solid #d3e2db;border-radius:1rem;padding:clamp(1rem,5vw,2rem)}h1{font-size:1.5rem;line-height:1.2}strong{font-size:1.6rem}button{min-height:3rem;width:100%;font:inherit;font-weight:650;color:white;background:#105a48;border:0;border-radius:.5rem;cursor:pointer}small{color:#405950}a{color:#105a48;display:inline-block;margin-top:1rem}</style></head><body><main>';
		if ( $live ) {
			echo '<small>FORUS Digital · Order #' . esc_html( $order->get_order_number() ) . '</small><h1>The Daily Ritual Mug</h1>';
			echo '<p>Order total including shipping<br><strong>' . esc_html( 'ZAR ' . number_format( $snapshot['amount'] / 100, 2, '.', ',' ) ) . '</strong></p>';
			echo '<p>Confirm this amount in FORUS Connect. The shop will show your payment status when you return.</p>';
			echo '<p><small>This purchase earns no LuckyX entries or rewards.</small></p>';
		} else {
			echo '<h1>Continue to secure checkout</h1>';
		}
		echo '<form method="post" action="' . esc_url( $url ) . '">';
		foreach ( $fields as $name => $value ) {
			if ( ! is_string( $value ) || ! is_string( $name ) ) {
				wp_die( 'Invalid checkout fields.' );
			}
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		echo '<button type="submit">' . ( $live ? 'Continue to FORUS Connect' : 'Continue to FORUS' ) . '</button></form>';
		if ( $live ) {
			echo '<a href="' . esc_url( wc_get_checkout_url() ) . '">Return to the shop checkout</a>';
		}
		echo '</main></body></html>';
		exit;
	}

	public function reconcile( int $order_id ): void {
		$this->service->reconcile( $order_id );
	}

	public function order_diagnostics( $order ): void {
		if ( ! current_user_can( 'manage_woocommerce' ) || 'forus' !== $order->get_payment_method() ) {
			return;
		}
		echo '<p><strong>FORUS:</strong> ' . esc_html( (string) $order->get_meta( '_forus_last_status' ) ?: 'No verified payment status' ) . '</p>';
		foreach ( array( '_forus_payment_session_id', '_forus_last_checked', '_forus_manual_review', '_forus_recovery_exhausted' ) as $key ) {
			echo '<p>' . esc_html( $key . ': ' . (string) $order->get_meta( $key ) ) . '</p>';
		}
		$refund = $order->get_meta( '_forus_refund_operation' );
		if ( is_array( $refund ) ) {
			echo '<p>FORUS refund: ' . esc_html( $refund['state'] ?? 'unknown' ) . '</p>';
		}
	}
}
