<?php
/** Hosted merchant-checkout-v1 transport. Each environment has separate credentials. */
defined( 'ABSPATH' ) || exit;

interface FORUS_Adapter {
	public function ready(): bool;
	public function create( array $request, string $key );
	public function status( string $session );
	public function refund( string $session, int $amount, string $reason, string $key );
	public function refund_status( string $session, string $refund );
}

class FORUS_API implements FORUS_Adapter {
	const CONNECT_BASE = 'https://connect.forus.digital/api/forus/woocommerce';
	private array $config;

	public function __construct( array $config ) {
		$this->config = $config;
	}
	public function ready(): bool {
		if ( 'live' === ( $this->config['environment'] ?? '' ) ) {
			return 'production' === wp_get_environment_type() && 'https://shop.forus.digital' === untrailingslashit( home_url() )
				&& self::CONNECT_BASE . '/v1' === $this->config['base']
				&& array( 'connect.forus.digital' ) === $this->config['checkout_hosts']
				&& defined( 'FORUS_ADVERTISING_ORIGIN' ) && 'https://advertising.forus.digital' === FORUS_ADVERTISING_ORIGIN
				&& strlen( $this->config['key'] ) >= 32 && 0 !== strpos( $this->config['key'], 'forus_test_' )
				&& strlen( $this->config['secret'] ) >= 32 && ! empty( $this->config['merchant'] )
				&& ! empty( $this->config['checkout_hosts'] ) && FORUS_Policy::https_url( $this->config['base'], $this->config['api_hosts'] )
				&& false === strpos( $this->config['base'], '?' );
		}
		if ( 'production' === wp_get_environment_type() && 'https://shop.forus.digital' === untrailingslashit( home_url() ) ) { return false; }
		return defined( 'FORUS_WC_ENABLE_TEST_CHECKOUT' ) && true === FORUS_WC_ENABLE_TEST_CHECKOUT
			&& 'sandbox' === ( $this->config['environment'] ?? '' )
			&& 1 === preg_match( '/^forus_test_sk_[a-f0-9]{48}$/D', $this->config['key'] ?? '' )
			&& strlen( $this->config['secret'] ?? '' ) >= 32 && ! empty( $this->config['merchant'] )
			&& ! empty( $this->config['checkout_hosts'] )
			&& FORUS_Policy::https_url( $this->config['base'] ?? '', $this->config['api_hosts'] ?? array() )
			&& false === strpos( $this->config['base'], '?' );
	}
	public function can_retry_create(): bool {
		return $this->ready() && ( 'live' !== $this->config['environment'] ||
			( defined( 'FORUS_MUG_LIVE_CHECKOUT' ) && true === FORUS_MUG_LIVE_CHECKOUT
				&& 'yes' === ( get_option( 'woocommerce_forus_settings', array() )['enabled'] ?? 'no' ) ) );
	}

	/** Check the same order and live campaign at creation and just before the hosted handoff. */
	public function permits_mug_order( $order ): bool {
		if ( 'live' !== $this->config['environment'] || ! $this->can_retry_create() || ! $order ||
			'forus' !== $order->get_payment_method() || 'ZAR' !== $order->get_currency() || $order->is_paid() ) {
			return false;
		}
		$lines = $order->get_items();
		$line = count( $lines ) === 1 ? reset( $lines ) : null;
		$product = $line ? $line->get_product() : null;
		return $product && 34 === $product->get_id() && 'FORUS-MUG-001' === $product->get_sku()
			&& $product->is_type( 'simple' ) && 'publish' === $product->get_status() && $product->is_purchasable()
			&& has_term( 'forus-advertise', 'product_tag', 34 )
			&& FORUS_Advertised_Products::live_mug_ticket( $line->get_meta( '_forus_ad_click' ) )
			&& ! is_wp_error( $this->capabilities() );
	}
	public function supports_refunds(): bool {
		if ( 'live' === $this->config['environment'] ) { return false; }
		if ( ! defined( 'FORUS_WC_ENABLE_TEST_REFUNDS' ) || true !== FORUS_WC_ENABLE_TEST_REFUNDS || ! $this->ready() ) {
			return false;
		}
		$capabilities = $this->capabilities();
		return ! is_wp_error( $capabilities ) && true === ( $capabilities['refunds'] ?? false );
	}
	public function create( array $request, string $key ) {
		if ( ! $this->can_retry_create() ) {
			return $this->blocked();
		}
		if ( ! preg_match( '/^wc-([1-9][0-9]*)-[a-f0-9]{16}$/D', $request['reference'] ?? '', $match ) ) {
			return $this->blocked();
		}
		$order = wc_get_order( (int) $match[1] );
		if ( ! $order || 'forus' !== $order->get_payment_method() || get_option( 'forus_attempt_' . $order->get_id() ) ) {
			return $this->blocked();
		}
		if ( 'live' === $this->config['environment'] && ! $this->permits_mug_order( $order ) ) {
			return $this->blocked();
		}
		$body = array(
			'merchantReference' => $request['reference'], 'amountMinor' => $request['amount'],
			'currency' => $request['currency'], 'returnUrl' => $order->get_checkout_order_received_url(),
			'cancelUrl' => $order->get_cancel_order_url_raw(),
			'webhookUrl' => add_query_arg( 'wc-api', 'forus_webhook', home_url( '/' ) ),
			'metadata' => array( 'order_id' => (string) $order->get_id() ),
		);
		if ( 'live' === $this->config['environment'] ) {
			$body['paymentMethod'] = 'forus_connect_wallet';
		}
		// Freeze destinations across retries; credentials are never stored in this option.
		$option = 'forus_wire_' . hash( 'sha256', $key );
		add_option( $option, $body, '', false );
		$body = get_option( $option );
		if ( ! is_array( $body ) || $body['merchantReference'] !== $request['reference']
			|| $body['amountMinor'] !== $request['amount'] || $body['currency'] !== $request['currency'] ) {
			return $this->blocked();
		}
		if ( 'live' === $this->config['environment'] ) {
			// Bind the already provisioned callback key without transmitting it.
			$body['webhookProof'] = hash_hmac( 'sha256', 'connect-v1:' . $key . ':' . $body['merchantReference'], $this->config['secret'] );
		} else {
			$body['webhookSecret'] = $this->config['secret'];
		}
		$result = $this->request( '/payments/merchant-sessions', $body, $key );
		$evidence = $this->normalize( $result );
		if ( is_wp_error( $evidence ) || ! FORUS_Policy::evidence_matches( $evidence, $request + array( 'session' => $evidence['session'] ) )
			|| ! in_array( $result['metadata']['order_id'] ?? null, array( $order->get_id(), (string) $order->get_id() ), true ) ) {
			return $this->blocked();
		}
		if ( 'pending' !== $evidence['status'] ) {
			return $evidence + array( 'checkout' => null );
		}
		$checkout = $result['checkout'] ?? null;
		$fields = is_array( $checkout ) ? ( $checkout['fields'] ?? array() ) : array();
		if ( 'live' === $this->config['environment'] && ( ! is_array( $checkout ) || ! is_array( $fields ) ||
			self::CONNECT_BASE . '/open' !== ( $checkout['url'] ?? '' ) || ( $fields['Session'] ?? null ) !== $evidence['session'] ) ) {
			return $this->blocked();
		}
		if ( ! is_array( $fields ) || ( $fields['Amount'] ?? null ) !== (string) $request['amount']
			|| ( $fields['Currency'] ?? null ) !== $request['currency'] || 'Payment' !== ( $fields['TransactionType'] ?? null )
			|| ! is_string( $fields['Checksum'] ?? null ) || ! preg_match( '/^[a-f0-9]{64}$/iD', $fields['Checksum'] ) ) {
			return $this->blocked();
		}
		return $evidence + array( 'checkout' => $checkout );
	}
	public function status( string $session ) {
		if ( ! $this->ready() || ! preg_match( '/^[a-f0-9-]{36}$/D', $session ) ) {
			return $this->blocked();
		}
		$evidence = $this->normalize( $this->request( '/payments/merchant-sessions/' . rawurlencode( $session ) ) );
		return ! is_wp_error( $evidence ) && $session === $evidence['session'] ? $evidence : $this->blocked();
	}
	public function refund( string $session, int $amount, string $reason, string $key ) {
		if ( ! $this->supports_refunds() || ! $this->uuid( $session ) || ! $this->uuid( $key ) || $amount < 1 || $amount > 100000000 ) {
			return $this->blocked();
		}
		return $this->normalize_refund( $this->request( '/payments/merchant-sessions/' . rawurlencode( $session ) . '/refunds',
			array( 'requestKey' => $key, 'amountMinor' => $amount, 'reason' => $reason ) ), $session, $key, $amount );
	}
	public function refund_status( string $session, string $refund ) {
		// Read-only recovery still works when creation has been disabled.
		if ( ! $this->ready() || ! $this->uuid( $session ) || ! $this->uuid( $refund ) ) {
			return $this->blocked();
		}
		return $this->normalize_refund( $this->request( '/payments/merchant-sessions/' . rawurlencode( $session ) . '/refunds/' . rawurlencode( $refund ) ), $session, $refund );
	}
	private function uuid( string $value ): bool {
		return 1 === preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $value );
	}
	private function normalize_refund( $data, string $session, string $key, ?int $amount = null ) {
		$evidence = $this->normalize( $data );
		if ( is_wp_error( $evidence ) || $session !== $evidence['session'] || $key !== ( $data['refund'] ?? null )
			|| ( null !== $amount && $amount !== $evidence['amount'] ) ) {
			return $this->blocked();
		}
		return $evidence + array( 'refund' => $key );
	}
	public function capabilities() {
		if ( ! $this->ready() ) {
			return $this->blocked();
		}
		$data = $this->request( '/payments/merchant-capabilities' );
		$live = 'live' === $this->config['environment'];
		if ( is_wp_error( $data ) || ( $live ? 'live' : 'test' ) !== ( $data['environment'] ?? null )
			|| $this->config['merchant'] !== ( $data['merchant_id'] ?? null ) || 'ZAR' !== ( $data['currency'] ?? null )
			|| true !== ( $data['status'] ?? null ) || $live !== ( $data['live'] ?? null ) || ! is_bool( $data['refunds'] ?? null )
			|| ( $live && ( true !== ( $data['idempotent_create'] ?? null ) ||
				! in_array( 'forus_connect_wallet', (array) ( $data['payment_methods'] ?? array() ), true ) ) ) ) {
			return $this->blocked();
		}
		return $data;
	}
	private function normalize( $data ) {
		if ( ! is_array( $data ) || ( 'live' === $this->config['environment'] ? 'live' : 'test' ) !== ( $data['environment'] ?? null )
			|| $this->config['merchant'] !== ( $data['merchant_id'] ?? null )
			|| ! is_string( $data['id'] ?? null ) || ! preg_match( '/^[a-f0-9-]{36}$/D', $data['id'] )
			|| ! is_string( $data['reference'] ?? null ) || 'ZAR' !== ( $data['currency'] ?? null )
			|| ! is_int( $data['amount'] ?? null ) || $data['amount'] < 1 || $data['amount'] > 100000000
			|| ! in_array( $data['status'] ?? '', array( 'pending', 'completed', 'failed' ), true ) ) {
			return $this->blocked();
		}
		$transaction = $data['provider_transaction_id'] ?? null;
		if ( 'live' === $this->config['environment'] && ( 'forus_connect_wallet' !== ( $data['payment_method'] ?? null ) ||
			( 'completed' === $data['status'] && ( ! is_string( $transaction ) || ! preg_match( '/^0x(?!0{64}$)[a-f0-9]{64}$/D', $transaction ) ) ) ||
			( 'completed' !== $data['status'] && null !== $transaction ) ) ) {
			return $this->blocked();
		}
		if ( null !== $transaction && ( ! is_string( $transaction ) || ! preg_match( '/^[A-Za-z0-9_.:-]{1,128}$/D', $transaction ) ) ) {
			return $this->blocked();
		}
		return array( 'session' => $data['id'], 'merchant' => $data['merchant_id'], 'reference' => $data['reference'], 'provider_transaction_id' => $transaction,
			'environment' => $this->config['environment'], 'currency' => $data['currency'], 'amount' => $data['amount'], 'status' => $data['status'] );
	}
	private function request( string $path, ?array $body = null, ?string $idempotency_key = null ) {
		$args = array( 'headers' => array( 'Authorization' => 'Bearer ' . $this->config['key'], 'Content-Type' => 'application/json' ),
			'timeout' => 20, 'redirection' => 0, 'limit_response_size' => 65536 );
		if ( null !== $idempotency_key && 'live' === $this->config['environment'] ) {
			$args['headers']['Idempotency-Key'] = $idempotency_key;
		}
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
			$response = wp_safe_remote_post( $this->config['base'] . $path, $args );
		} else {
			$response = wp_safe_remote_get( $this->config['base'] . $path, $args );
		}
		if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) < 200 || wp_remote_retrieve_response_code( $response ) >= 300 ) {
			return $this->blocked();
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $data ) && 'forus-merchant-checkout-v1' === ( $data['contract'] ?? null ) ? $data : $this->blocked();
	}
	private function blocked(): WP_Error {
		return new WP_Error( 'forus_contract_unverified', 'FORUS merchant operation could not be verified.' );
	}
}
