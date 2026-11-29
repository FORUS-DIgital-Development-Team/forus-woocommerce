<?php
/**
 * Plugin Name: FORUS Sandbox Rebate Preview
 * Description: Preview a FORUS rebate and publish a labelled example on WordPress or a WooCommerce product.
 * Version: 0.2.0
 * Requires at least: 6.0
 * Requires PHP: 8.1
 * License: GPL-2.0-or-later
 */
namespace Forus\RebatePreview;

defined( 'ABSPATH' ) || exit;

const SNAPSHOT = '_forus_sandbox_rebate_example_v1';
const ENDPOINT = 'https://sandbox-api.forus.digital/v1/rebates/calculations/preview';

function programme(): string {
	return defined( 'FORUS_REBATE_PROGRAMME' ) && is_string( FORUS_REBATE_PROGRAMME ) ? FORUS_REBATE_PROGRAMME : '';
}

function configured(): bool {
	return defined( 'FORUS_REBATE_TEST_KEY' ) && is_string( FORUS_REBATE_TEST_KEY )
		&& preg_match( '/^forus_test_sk_[a-f0-9]{48}$/D', FORUS_REBATE_TEST_KEY )
		&& preg_match( '/^prg_[a-zA-Z0-9_-]{1,120}$/D', programme() );
}

// Parse rand without binary floating point. The pilot accepts up to R9,999,999.99.
function cents( string $price ): ?int {
	if ( ! preg_match( '/^(0|[1-9][0-9]{0,6})(?:\.([0-9]{1,2})0*)?$/D', $price, $m ) ) {
		return null;
	}
	$minor = (int) $m[1] * 100 + (int) str_pad( $m[2] ?? '', 2, '0' );
	return $minor > 0 ? $minor : null;
}

function money( int $minor ): string {
	return sprintf( 'R%d.%02d', intdiv( $minor, 100 ), $minor % 100 );
}

function quote( int $amount, string $participant = 'merchant-demo' ) {
	if ( ! configured() || $amount < 1 || $amount > 999999999 ) {
		return new \WP_Error( 'config', 'Set the sandbox programme and test key, then enter a positive ZAR amount.' );
	}
	$body = array( 'programme_id' => programme(), 'participant_id' => $participant, 'category' => 'retail', 'amount' => $amount );
	$response = wp_safe_remote_post( ENDPOINT, array(
		'headers' => array( 'Authorization' => 'Bearer ' . FORUS_REBATE_TEST_KEY, 'Content-Type' => 'application/json' ),
		'body' => wp_json_encode( $body ), 'redirection' => 0, 'timeout' => 10, 'limit_response_size' => 16384,
	) );
	if ( is_wp_error( $response ) ) {
		return new \WP_Error( 'connection', 'Sandbox connection failed. Check connectivity and try again.' );
	}
	$status = (int) wp_remote_retrieve_response_code( $response );
	if ( 200 !== $status ) {
		return new \WP_Error( 'http', sprintf( 'Sandbox returned HTTP %d. Check the test key, read scope and programme.', $status ) );
	}
	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	foreach ( $body as $field => $value ) {
		if ( ( $data[ $field ] ?? null ) !== $value ) {
			return new \WP_Error( 'mismatch', 'Sandbox response did not match the requested preview.' );
		}
	}
	$rebate = $data['rebate_amount'] ?? null;
	if ( 'rebate_calculation' !== ( $data['object'] ?? null ) || 'test' !== ( $data['environment'] ?? null )
		|| false !== ( $data['settlement_performed'] ?? null ) || 'minor' !== ( $data['amount_unit'] ?? null )
		|| ! is_int( $rebate ) || $rebate < 0 || $rebate > $amount ) {
		return new \WP_Error( 'evidence', 'Sandbox calculation could not be verified.' );
	}
	$calculation = $data['id'] ?? null;
	if ( 'merchant-demo' !== $participant && ( ! is_string( $calculation ) || ! preg_match( '/^calc_[a-f0-9-]{36}$/iD', $calculation ) ) ) {
		return new \WP_Error( 'calculation', 'Sandbox calculation reference is missing.' );
	}
	return array( 'calculation' => $calculation, 'amount' => $amount, 'rebate' => $rebate, 'programme' => programme(), 'time' => time() );
}

function product_amount( $product ): ?int {
	if ( ! $product || ! $product->is_type( 'simple' ) || 'ZAR' !== get_woocommerce_currency() ) {
		return null;
	}
	return cents( (string) $product->get_price() );
}

function display_example( $product = null ): string {
	if ( ! configured() ) {
		return '';
	}
	$s = $product ? $product->get_meta( SNAPSHOT ) : get_option( SNAPSHOT );
	if ( ! is_array( $s ) || ( $s['programme'] ?? null ) !== programme()
		|| ! is_int( $s['time'] ?? null ) || $s['time'] > time() || $s['time'] <= time() - DAY_IN_SECONDS
		|| ! is_int( $s['amount'] ?? null ) || ! is_int( $s['rebate'] ?? null ) || $s['amount'] < 1
		|| $s['rebate'] < 0 || $s['rebate'] > $s['amount'] || ( $product && product_amount( $product ) !== $s['amount'] ) ) {
		return '';
	}
	return '<p class="forus-rebate-example">' . esc_html( sprintf(
		'Sandbox rebate example: %s on %s. Illustrative only; no rebate is credited.', money( $s['rebate'] ), money( $s['amount'] )
	) ) . '</p>';
}

add_shortcode( 'forus_rebate_example', static function ( $attrs ) {
	$attrs = shortcode_atts( array( 'product_id' => '' ), $attrs );
	if ( '' === $attrs['product_id'] ) {
		return display_example();
	}
	if ( ! ctype_digit( (string) $attrs['product_id'] ) || ! function_exists( 'wc_get_product' ) ) {
		return '';
	}
	$product = wc_get_product( (int) $attrs['product_id'] );
	return $product && 'publish' === $product->get_status() && ! post_password_required( $product->get_id() ) ? display_example( $product ) : '';
} );

add_action( 'woocommerce_single_product_summary', static function () {
	global $product;
	if ( $product instanceof \WC_Product ) {
		echo wp_kses_post( display_example( $product ) );
	}
}, 31 );

function capability(): string {
	return function_exists( 'wc_get_product' ) ? 'manage_woocommerce' : 'manage_options';
}

function field( string $name ): string {
	return isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ? trim( wp_unslash( $_POST[ $name ] ) ) : '';
}

function submit() {
	$product = null;
	$id = field( 'product_id' );
	if ( '' !== $id ) {
		if ( ! ctype_digit( $id ) || ! function_exists( 'wc_get_product' ) || ! current_user_can( 'edit_post', (int) $id ) ) {
			return new \WP_Error( 'product', 'Choose a product you can edit.' );
		}
		$product = wc_get_product( (int) $id );
		if ( ! $product ) {
			return new \WP_Error( 'product', 'Product could not be loaded.' );
		}
	}
	$action = field( 'rebate_action' );
	if ( 'remove' === $action ) {
		if ( $product ) {
			$product->delete_meta_data( SNAPSHOT );
			$product->save_meta_data();
		} else {
			delete_option( SNAPSHOT );
		}
		return 'Published example removed.';
	}
	if ( ! in_array( $action, array( 'preview', 'publish' ), true ) ) {
		return new \WP_Error( 'action', 'Choose a preview action.' );
	}
	$amount = $product ? product_amount( $product ) : cents( field( 'amount' ) );
	if ( null === $amount ) {
		return new \WP_Error( 'amount', 'Enter a positive rand amount or select a simple ZAR product with a price in cents.' );
	}
	$result = quote( $amount );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	if ( 'publish' === $action ) {
		if ( $product ) {
			$product->update_meta_data( SNAPSHOT, $result );
			$product->save_meta_data();
		} else {
			update_option( SNAPSHOT, $result, false );
		}
	}
	return sprintf( '%s sandbox rebate of %s on %s.', 'publish' === $action ? 'Published' : 'Calculated', money( $result['rebate'] ), money( $amount ) );
}

function page(): void {
	if ( ! current_user_can( capability() ) ) {
		wp_die( 'Access denied.', '', array( 'response' => 403 ) );
	}
	echo '<div class="wrap"><h1>FORUS sandbox rebates</h1>';
	if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		check_admin_referer( 'forus_rebate_preview' );
		$result = submit();
		echo '<p role="status">' . esc_html( is_wp_error( $result ) ? $result->get_error_message() : $result ) . '</p>';
	}
	if ( ! configured() ) {
		echo '<p>Configure FORUS_REBATE_TEST_KEY and FORUS_REBATE_PROGRAMME on the server to enable previews.</p>';
	}
	echo '<form method="post">';
	wp_nonce_field( 'forus_rebate_preview' );
	echo '<p><label>Example spend in rand <input name="amount" placeholder="750.00"></label></p>';
	if ( function_exists( 'wc_get_product' ) ) {
		echo '<p><label>Or use the catalogue price of WooCommerce product ID <input name="product_id" inputmode="numeric"></label></p>';
	}
	echo '<p>Preview privately or publish a sandbox example for 24 hours. Use [forus_rebate_example] on a WordPress page. Product examples appear on classic product pages. Block themes can use [forus_rebate_example product_id="123"].</p>';
	foreach ( array( 'preview' => 'Preview', 'publish' => 'Publish example', 'remove' => 'Remove example' ) as $action => $label ) {
		echo '<button class="button" name="rebate_action" value="' . esc_attr( $action ) . '">' . esc_html( $label ) . '</button> ';
	}
	echo '</form></div>';
}

add_action( 'admin_menu', static function () {
	add_management_page( 'FORUS sandbox rebates', 'FORUS sandbox rebates', capability(), 'forus-rebate-preview', __NAMESPACE__ . '\\page' );
} );

require_once __DIR__ . '/customer-cashback.php';
