<?php
/** Merchant opt-in catalogue, checkout handoff and confirmed-payment attribution. */
defined( 'ABSPATH' ) || exit;

final class FORUS_Advertised_Products {
	const TAG = 'forus-advertise';
	const GROUP = 'forus-advertising';

	public static function register(): void {
		add_filter( 'woocommerce_thankyou_order_received_text', array( self::class, 'wallet_receipt' ), 10, 2 );
		add_action( 'admin_menu', static function () {
			add_submenu_page( 'woocommerce', 'FORUS Advertising', 'FORUS Advertising', 'manage_woocommerce', 'forus-advertising', array( self::class, 'settings' ) );
		} );
		add_action( 'admin_post_forus_catalogue_settings', array( self::class, 'save' ) );
		add_action( 'rest_api_init', static function () {
			register_rest_route( 'forus-ads/v1', '/products', array( 'methods' => 'GET', 'callback' => array( self::class, 'feed' ), 'permission_callback' => '__return_true' ) );
		} );
		add_action( 'template_redirect', array( self::class, 'checkout' ), 5 );
		add_filter( 'woocommerce_add_cart_item_data', array( self::class, 'attach_choice' ), 10, 2 );
		add_filter( 'woocommerce_add_to_cart_redirect', array( self::class, 'choice_redirect' ), 10, 2 );
		add_filter( 'woocommerce_available_payment_gateways', array( self::class, 'gateways' ) );
		add_action( 'woocommerce_checkout_create_order_line_item', static function ( $item, $cart_key, $values ) {
			if ( ! empty( $values['forus_ad_click'] ) ) {
				$item->add_meta_data( '_forus_ad_click', $values['forus_ad_click'], true );
			}
		}, 10, 3 );
		add_action( 'woocommerce_after_order_object_save', static function ( $order ) {
			if ( ! $order instanceof WC_Order || ! self::key() || ! $order->is_paid() ||
				'forus' !== $order->get_payment_method() || 'completed' !== $order->get_meta( '_forus_last_status' ) ) {
				return;
			}
			foreach ( $order->get_items() as $line ) {
				if ( $line->get_meta( '_forus_ad_click' ) && ! $line->get_meta( '_forus_ad_reported' ) ) {
					as_schedule_single_action( time() + 5, 'forus_advertising_paid', array( $order->get_id(), 0 ), self::GROUP, true );
					break;
				}
			}
		} );
		add_action( 'forus_advertising_paid', array( self::class, 'report' ), 10, 2 );
		// Woo fires this after saving the refund. Keep this job separate from a
		// payment job which may already be running against the previous totals.
		add_action( 'woocommerce_order_refunded', static function ( $order_id ) {
			if ( ! self::key() ) { return; }
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order || 'forus' !== $order->get_payment_method() ) { return; }
			foreach ( $order->get_items() as $line ) {
				if ( $line->get_meta( '_forus_ad_click' ) ) {
					as_schedule_single_action( time() + 5, 'forus_advertising_refund', array( (int) $order_id, 0 ), self::GROUP, false );
					break;
				}
			}
		} );
		add_action( 'forus_advertising_refund', array( self::class, 'report' ), 10, 2 );
	}

	/** The return URL does not prove payment. Only show the shop's verified order state. */
	public static function wallet_receipt( $text, $order ) {
		if ( ! $order instanceof WC_Order || 'forus' !== $order->get_payment_method() ) {
			return $text;
		}
		$snapshot = $order->get_meta( '_forus_snapshot' );
		if ( ! is_array( $snapshot ) || 'live' !== ( $snapshot['environment'] ?? '' ) ) {
			return $text;
		}
		$status = $order->get_meta( '_forus_last_status' );
		if ( $order->has_status( 'refunded' ) ) {
			return __( 'The shop has recorded a refund for this order. Contact the shop if you need help tracking it.', 'forus-woocommerce' );
		}
		if ( 'yes' === $order->get_meta( '_forus_manual_review' ) || ( 'yes' === $order->get_meta( '_forus_recovery_exhausted' ) && ! $order->is_paid() ) ) {
			return __( 'The shop needs to verify your wallet payment. Please contact the shop with your order number before paying again.', 'forus-woocommerce' );
		}
		if ( 'completed' === $status && $order->is_paid() && $order->get_transaction_id() ) {
			return __( 'FORUS Connect payment confirmed. FORUS Digital has received your mug order.', 'forus-woocommerce' );
		}
		if ( in_array( $status, array( 'failed', 'cancelled' ), true ) && ! $order->is_paid() ) {
			return __( 'Your wallet payment did not complete. If your wallet shows a debit, contact the shop with your order number.', 'forus-woocommerce' );
		}
		return __( 'Order received. We are waiting for FORUS Connect to confirm your payment. Refresh this page for the latest status. Please do not pay again.', 'forus-woocommerce' );
	}

	private static function key(): string {
		return (string) get_option( 'forus_ads_store_key', '' );
	}
	public static function settings(): void {
		$key = self::key();
		echo '<div class="wrap"><h1>FORUS Advertising</h1><p>Tag participating products <code>forus-advertise</code> in Products → Tags. Only eligible published products with this tag are shared.</p>';
		if ( $key ) {
			echo '<p>In FORUS Advertising, open <strong>Product content → Import → WooCommerce store</strong>. Enter this site address and connection key.</p><p>Site address <code>' . esc_html( home_url( '/' ) ) . '</code></p><details><summary>Show connection key</summary><code>' . esc_html( $key ) . '</code></details>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="forus_catalogue_settings">';
		wp_nonce_field( 'forus_catalogue_settings' );
		echo '<input type="hidden" name="enabled" value="' . ( $key ? '0' : '1' ) . '">';
		submit_button( $key ? 'Disconnect catalogue' : 'Enable catalogue sharing', 'secondary', 'toggle' );
		echo '</form></div>';
	}
	public static function save(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( 'Forbidden', '', array( 'response' => 403 ) ); }
		check_admin_referer( 'forus_catalogue_settings' );
		if ( isset( $_POST['enabled'] ) && '1' === $_POST['enabled'] ) {
			add_option( 'forus_ads_store_key', bin2hex( random_bytes( 32 ) ), '', false );
		} else { delete_option( 'forus_ads_store_key' ); }
		wp_safe_redirect( admin_url( 'admin.php?page=forus-advertising' ) );
		exit;
	}
	private static function eligible( $p ): bool {
		return $p && 'publish' === $p->get_status() && ! post_password_required( $p->get_id() ) &&
			'' === (string) get_post_field( 'post_password', $p->get_id() ) && 'hidden' !== $p->get_catalog_visibility() &&
			$p->is_type( array( 'simple', 'variable' ) ) && $p->is_purchasable() && $p->is_in_stock() &&
			has_term( self::TAG, 'product_tag', $p->get_id() );
	}
	public static function feed( WP_REST_Request $req ) {
		$key = self::key();
		if ( ! $key ) { return new WP_Error( 'disabled', 'Catalogue disconnected.', array( 'status' => 404 ) ); }
		$page = absint( $req->get_param( 'page' ) ?: 1 );
		if ( $page < 1 || $page > 50000 ) { return new WP_Error( 'page', 'Invalid page.', array( 'status' => 400 ) ); }
		$id = absint( $req->get_param( 'product' ) );
		$query = $id ? null : wc_get_products( array( 'status' => 'publish', 'type' => array( 'simple', 'variable' ), 'tag' => array( self::TAG ), 'limit' => 20, 'page' => $page, 'paginate' => true, 'orderby' => 'ID', 'order' => 'ASC' ) );
		$items = array();
		foreach ( $id ? array( wc_get_product( $id ) ) : $query->products as $p ) {
			if ( ! self::eligible( $p ) ) { continue; }
			$live_mug = 34 === $p->get_id() && self::production_mug_shop();
			if ( $live_mug ) {
				$gateway = WC()->payment_gateways()->payment_gateways()['forus'] ?? null;
				if ( 'FORUS-MUG-001' !== $p->get_sku() || 'ZAR' !== get_woocommerce_currency() || ! $p->is_type( 'simple' ) ||
					! $gateway instanceof WC_FORUS_Gateway || ! $gateway->live_mug_checkout_available() ) { continue; }
			}
			$items[] = array( 'id' => $p->get_id(), 'live_mug_checkout' => $live_mug, 'name' => wp_html_excerpt( wp_strip_all_tags( $p->get_name() ), 240 ), 'sku' => wp_html_excerpt( $p->get_sku(), 100 ),
				'price' => (string) wc_get_price_to_display( $p ), 'currency' => get_woocommerce_currency(),
				'image' => (string) wp_get_attachment_image_url( $p->get_image_id(), 'full' ), 'description' => wp_html_excerpt( wp_strip_all_tags( $p->get_short_description() ), 400 ) );
		}
		$response = rest_ensure_response( array( 'proof' => hash( 'sha256', $key ), 'products' => $items, 'more' => $query && $page < $query->max_num_pages ) );
		$response->header( 'Cache-Control', 'private, no-store' ); return $response;
	}
	private static function production_mug_shop(): bool {
		return 'production' === wp_get_environment_type() && 'https://shop.forus.digital' === untrailingslashit( home_url() );
	}
	public static function live_mug_ticket( $ticket ): bool {
		$key = self::key();
		if ( ! $key || ! is_string( $ticket ) || strlen( $ticket ) > 1600 || strlen( $ticket ) < 40 ) { return false; }
		$response = wp_safe_remote_post( 'https://advertising.forus.digital/v1/woo/mug-checkout', array(
			'redirection' => 0, 'timeout' => 5, 'limit_response_size' => 4096,
			'headers' => array( 'Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json' ),
			'body' => wp_json_encode( array( 'ticket' => $ticket ) ),
		) );
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) { return false; }
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		return true === ( $data['eligible'] ?? false ) && 34 === ( $data['product'] ?? null )
			&& 'woo_' . substr( hash( 'sha256', $key ), 0, 40 ) === ( $data['store'] ?? '' );
	}
	public static function checkout(): void {
		if ( ! isset( $_GET['forus_product'], $_GET['forus_shop'] ) || ! is_string( $_GET['forus_product'] ) || ! is_string( $_GET['forus_shop'] ) ) { return; }
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'GET' !== $_SERVER['REQUEST_METHOD'] ) { return; }
		nocache_headers();
		if ( ! headers_sent() ) { header( 'Referrer-Policy: no-referrer' ); }
		$id = absint( $_GET['forus_product'] );
		$p = wc_get_product( $id );
		$key = self::key();
		if ( ! $key || ! hash_equals( 'woo_' . substr( hash( 'sha256', $key ), 0, 40 ), $_GET['forus_shop'] ) || ! self::eligible( $p ) ) {
			wp_die( 'This advertised product is no longer available.', '', array( 'response' => 410 ) );
		}
		if ( ! WC()->cart ) { wc_load_cart(); }
		$live_mug = 34 === $id && self::production_mug_shop();
		$available = WC()->payment_gateways()->get_available_payment_gateways();
		if ( ! isset( $available['forus'] ) ) {
			wc_add_notice( $live_mug ? 'The LuckyX mug checkout is closed. Your cart has not changed.' : 'FORUS payment is currently unavailable for this item.', 'notice' );
			wp_safe_redirect( get_permalink( $id ) ); exit;
		}
		$ticket = $_GET['forus_click'] ?? '';
		$ticket = is_string( $ticket ) && strlen( $ticket ) <= 1600 && preg_match( '/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D', $ticket ) ? $ticket : '';
		if ( $live_mug ) {
			if ( 'FORUS-MUG-001' !== $p->get_sku() || ! $p->is_type( 'simple' ) || ! self::live_mug_ticket( $ticket ) ) {
				wc_add_notice( 'This LuckyX link is no longer available. Your cart has not changed.', 'notice' );
				wp_safe_redirect( get_permalink( $id ) ); exit;
			}
			foreach ( WC()->cart->get_cart() as $line ) {
				if ( 34 !== (int) $line['product_id'] || ( $line['forus_ad_click'] ?? '' ) !== $ticket ) {
					wc_add_notice( 'Please finish your existing cart before starting the LuckyX mug checkout.', 'notice' );
					wp_safe_redirect( wc_get_cart_url() ); exit;
				}
			}
		}
		WC()->session->set( 'chosen_payment_method', 'forus' );
		if ( $p->is_type( 'variable' ) ) {
			WC()->session->set( 'forus_ad_choice', array( 'id' => $id, 'ticket' => $ticket, 'until' => time() + 1800 ) );
			WC()->session->set_customer_session_cookie( true );
			wp_safe_redirect( get_permalink( $id ) ); exit;
		}
		$data = array( 'forus_ad_shop' => $_GET['forus_shop'], 'forus_ad_click' => $ticket );
		$cart = WC()->cart;
		$existing = $cart->find_product_in_cart( $cart->generate_cart_id( $id, 0, array(), $data ) );
		if ( ! $existing && ( ! apply_filters( 'woocommerce_add_to_cart_validation', true, $id, 1 ) || ! $cart->add_to_cart( $id, 1, 0, array(), $data ) ) ) {
			wp_safe_redirect( get_permalink( $id ) ); exit;
		}
		wp_safe_redirect( wc_get_checkout_url() ); exit;
	}
	public static function attach_choice( $data, $id ) {
		$c = WC()->session ? WC()->session->get( 'forus_ad_choice' ) : null;
		if ( $c && $c['id'] === (int) $id && $c['until'] >= time() && self::key() && self::eligible( wc_get_product( $id ) ) ) {
			$data['forus_ad_shop'] = 'woo_' . substr( hash( 'sha256', self::key() ), 0, 40 );
			$data['forus_ad_click'] = $c['ticket'];
		}
		return $data;
	}
	public static function choice_redirect( $url, $p ) {
		$c = WC()->session ? WC()->session->get( 'forus_ad_choice' ) : null;
		if ( $c && $p && $c['until'] >= time() && in_array( $c['id'], array( $p->get_id(), $p->get_parent_id() ), true ) ) {
			WC()->session->__unset( 'forus_ad_choice' ); return wc_get_checkout_url();
		}
		return $url;
	}
	public static function gateways( $gateways ) {
		if ( WC()->cart && ( ! is_admin() || wp_doing_ajax() ) ) {
			foreach ( WC()->cart->get_cart() as $line ) {
				if ( ! empty( $line['forus_ad_shop'] ) ) { return array_intersect_key( $gateways, array( 'forus' => true ) ); }
			}
		}
		return $gateways;
	}
	/** Order-level accounting only. A partial refund may relate to another product. */
	private static function refund_scope( $order ): string {
		$decimals = wc_get_price_decimals();
		try {
			$total = FORUS_Policy::minor( (string) $order->get_total(), $decimals );
			$refunded = FORUS_Policy::minor( (string) $order->get_total_refunded(), $decimals );
		} catch ( InvalidArgumentException $error ) {
			return '';
		}
		if ( $refunded > $total ) { return ''; }
		return $total === $refunded ? 'full' : 'partial';
	}

	private static function send_report( array $body, bool $live_mug ): string {
		$base = defined( 'FORUS_ADVERTISING_ORIGIN' ) ? FORUS_ADVERTISING_ORIGIN : 'https://staging-advertising.forus.digital';
		if ( ! in_array( $base, array( 'https://staging-advertising.forus.digital', 'https://advertising.forus.digital' ), true ) ) { return 'stop'; }
		if ( $live_mug && 'https://advertising.forus.digital' !== $base ) { return 'stop'; }
		$response = wp_safe_remote_post( $base . ( $live_mug ? '/v1/woo/mug-conversions' : '/v1/woo/conversions' ), array(
			'redirection' => 0, 'timeout' => 8,
			'headers' => array( 'Authorization' => 'Bearer ' . self::key(), 'Content-Type' => 'application/json' ),
			'body' => wp_json_encode( $body ),
		) );
		$status = wp_remote_retrieve_response_code( $response );
		if ( ! $status || 429 === $status || $status >= 500 ) { return 'retry'; }
		if ( 200 !== $status ) { return 'stop'; }
		$ack = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( true !== ( $ack['recorded'] ?? false ) ) { return 'retry'; }
		if ( ! isset( $body['order_refund'] ) ) { return 'paid'; }
		$scope = $ack['order_refund'] ?? '';
		return ( 'full' === $scope || $scope === $body['order_refund'] ) ? $scope : 'retry';
	}

	public static function report( $order_id, $attempt ): void {
		$order = wc_get_order( $order_id );
		if ( ! self::key() || ! $order instanceof WC_Order || 'forus' !== $order->get_payment_method() ) { return; }
		$scope = self::refund_scope( $order );
		if ( ! $order->is_paid() && ! ( $scope && $order->get_date_paid() ) ) { return; }
		$retry = false;
		foreach ( $order->get_items() as $line ) {
			$ticket = $line->get_meta( '_forus_ad_click' );
			if ( ! $ticket ) { continue; }
			$body = array( 'ticket' => $ticket, 'product' => (int) $line->get_product_id(), 'order' => (string) $order_id );
			$snapshot = $order->get_meta( '_forus_snapshot' );
			$live_mug = 34 === $body['product'] && is_array( $snapshot ) && 'live' === ( $snapshot['environment'] ?? null );
			if ( 34 === $body['product'] && self::production_mug_shop() && ! $live_mug ) {
				// No staging fallback when the original production payment binding is missing.
				continue;
			}
			if ( $live_mug && ( ! $order->get_transaction_id() || 'yes' === $order->get_meta( '_forus_manual_review' ) ) ) {
				continue;
			}
			if ( ! $line->get_meta( '_forus_ad_reported' ) ) {
				if ( 'completed' !== $order->get_meta( '_forus_last_status' ) ) { $retry = true; continue; }
				$result = self::send_report( $body, $live_mug );
				if ( 'retry' === $result ) { $retry = true; continue; }
				if ( 'paid' !== $result ) { continue; }
				$line->update_meta_data( '_forus_ad_reported', 'yes' ); $line->save();
			}
			$sent = $line->get_meta( '_forus_ad_order_refund' );
			if ( ! $scope || $sent === $scope || 'full' === $sent ) { continue; }
			$result = self::send_report( $body + array( 'order_refund' => $scope ), $live_mug );
			if ( 'retry' === $result ) { $retry = true; continue; }
			if ( in_array( $result, array( 'partial', 'full' ), true ) ) {
				$line->update_meta_data( '_forus_ad_order_refund', $result );
				$line->save();
			}
		}
		if ( $retry && $attempt < 12 ) {
			as_schedule_single_action( time() + min( 3600, 30 * ( 2 ** $attempt ) ), 'forus_advertising_paid', array( (int) $order_id, $attempt + 1 ), self::GROUP, true );
		}
	}
}
