<?php
namespace Forus\RebatePreview;

defined( 'ABSPATH' ) || exit;

const CHOICE = '_forus_sandbox_cashback_choice';
const RECEIPT = '_forus_sandbox_cashback_receipt';
const INTENT = '_forus_sandbox_cashback_intent';
// The MahalaX demonstration uses six decimal places and an illustrative R20 per MHX.
const FIXTURE_UNITS_PER_CENT = 500;

function cashback_enabled(): bool {
	return defined( 'FORUS_WC_SANDBOX_CASHBACK' ) && true === FORUS_WC_SANDBOX_CASHBACK && configured()
		&& in_array( wp_get_environment_type(), array( 'local', 'development', 'staging' ), true ) && PHP_INT_SIZE >= 8;
}

// Use the OIDC client's validated login records, never an email address or checkout field.
function customer_ref( int $user_id ): string {
	if ( ! $user_id || ! defined( 'FORUS_WP_CLIENT_ID' ) || ! is_string( FORUS_WP_CLIENT_ID ) || '' === FORUS_WP_CLIENT_ID ) {
		return '';
	}
	$claim = get_user_option( 'openid-connect-generic-last-id-token-claim', $user_id );
	$subject = get_user_option( 'openid-connect-generic-subject-identity', $user_id );
	if ( ! is_array( $claim ) || 'https://auth.forus.digital/realms/forus' !== ( $claim['iss'] ?? '' )
		|| ! is_string( $subject ) || '' === $subject || $subject !== ( $claim['sub'] ?? null )
		|| ! in_array( FORUS_WP_CLIENT_ID, (array) ( $claim['aud'] ?? array() ), true )
		|| ( isset( $claim['azp'] ) && FORUS_WP_CLIENT_ID !== $claim['azp'] ) ) {
		return '';
	}
	return 'wc_' . hash_hmac( 'sha256', $subject, wp_salt( 'auth' ) );
}

function cashback_choice(): void {
	$id = get_current_user_id();
	if ( ! cashback_enabled() || '' === customer_ref( $id ) ) { return; }
	$mhx = 'MHX' === get_user_option( CHOICE, $id );
	echo '<fieldset><legend>Sandbox cashback on future orders</legend><label><input type="radio" name="forus_reward" value="ZAR" ' . checked( ! $mhx, true, false ) . '> Rand (ZAR)</label> ';
	echo '<label><input type="radio" name="forus_reward" value="MHX" ' . checked( $mhx, true, false ) . '> MahalaX (MHX)</label>';
	echo '<p>The programme calculates your reward in rand. The sandbox illustrates R20 per MHX. Rewards are recorded on your order and have no cash or token payout.</p></fieldset>';
	wp_nonce_field( 'forus_cashback_choice', 'forus_cashback_nonce' );
}
add_action( 'woocommerce_edit_account_form', __NAMESPACE__ . '\\cashback_choice' );

add_action( 'woocommerce_save_account_details', static function ( $id ) {
	if ( cashback_enabled() && (int) $id === get_current_user_id() && '' !== customer_ref( (int) $id )
		&& wp_verify_nonce( field( 'forus_cashback_nonce' ), 'forus_cashback_choice' )
		&& in_array( field( 'forus_reward' ), array( 'ZAR', 'MHX' ), true ) ) {
		update_user_option( $id, CHOICE, field( 'forus_reward' ) );
	}
} );

function capture_cashback( $order ): void {
	if ( ! cashback_enabled() || ! $order instanceof \WC_Order || $order->get_date_paid()
		|| 'ZAR' !== $order->get_currency() || ! get_current_user_id()
		|| (int) $order->get_customer_id() !== get_current_user_id() ) { return; }
	$id = get_current_user_id();
	$ref = customer_ref( $id );
	if ( '' === $ref ) { return; }
	$existing = $order->get_meta( INTENT );
	if ( is_array( $existing ) && $id === ( $existing['user'] ?? null ) && $ref === ( $existing['participant'] ?? null ) ) {
		return;
	}
	$order->update_meta_data( INTENT, array( 'user' => $id, 'participant' => $ref, 'programme' => programme(),
		'choice' => 'MHX' === get_user_option( CHOICE, $id ) ? 'MHX' : 'ZAR', 'units_per_cent' => FIXTURE_UNITS_PER_CENT ) );
	$order->save_meta_data();
}
add_action( 'woocommerce_checkout_order_created', __NAMESPACE__ . '\\capture_cashback' );
add_action( 'woocommerce_store_api_checkout_order_processed', __NAMESPACE__ . '\\capture_cashback' );

function eligible_spend( $order ): ?int {
	$total = 0;
	foreach ( $order->get_items( 'line_item' ) as $item ) {
		$value = (string) $item->get_total();
		if ( preg_match( '/^0(?:\.0+)?$/D', $value ) ) { continue; }
		$line = cents( $value );
		if ( null === $line || $total + $line > 999999999 ) { return null; }
		$total += $line;
	}
	return $total > 0 ? $total : null;
}

function paid_for_cashback( $order ): bool {
	return $order->is_paid() && $order->get_date_paid() && '' !== $order->get_transaction_id()
		&& 'ZAR' === $order->get_currency() && 0 === count( $order->get_refunds() )
		&& ! str_starts_with( (string) $order->get_payment_method(), 'forus_demo_' );
}

function record_cashback( $order_id ): void {
	if ( ! cashback_enabled() ) { return; }
	global $wpdb;
	$lock = 'forus_cb_' . substr( hash( 'sha256', $wpdb->prefix . ':' . (int) $order_id ), 0, 48 );
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', $lock ) ) ) { return; }
	try {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ! paid_for_cashback( $order ) ) { return; }
		if ( $order->get_meta( RECEIPT ) ) { return; }
		$i = $order->get_meta( INTENT );
		$user = (int) $order->get_customer_id();
		if ( ! is_array( $i ) || ! $user || $user !== $i['user'] || $i['participant'] !== customer_ref( $user )
			|| $i['programme'] !== programme() ) { return; }
		$amount = eligible_spend( $order );
		if ( null === $amount ) { return; }
		$q = quote( $amount, $i['participant'] );
		if ( is_wp_error( $q ) || empty( $q['calculation'] ) ) { return; }
		$order->update_meta_data( RECEIPT, array( 'user' => $user, 'participant' => $i['participant'], 'choice' => $i['choice'],
			'calculation' => $q['calculation'], 'programme' => $q['programme'], 'spend' => $amount,
			'rebate' => $q['rebate'], 'mhx_units' => 'MHX' === $i['choice'] ? $q['rebate'] * $i['units_per_cent'] : null,
			'units_per_cent' => $i['units_per_cent'] ) );
		$order->save_meta_data();
	} finally {
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
}
add_action( 'woocommerce_payment_complete', __NAMESPACE__ . '\\record_cashback' );

add_filter( 'woocommerce_order_actions', static function ( $actions, $order = null ) {
	if ( cashback_enabled() && $order instanceof \WC_Order && $order->get_meta( INTENT ) && paid_for_cashback( $order )
		&& ! $order->get_meta( RECEIPT ) ) {
		$actions['forus_retry_cashback'] = 'Retry sandbox cashback calculation';
	}
	return $actions;
}, 10, 2 );
add_action( 'woocommerce_order_action_forus_retry_cashback', static function ( $order ) { record_cashback( $order->get_id() ); } );

function customer_cashback_receipt( $order ): void {
	if ( ! $order instanceof \WC_Order || ! get_current_user_id() || (int) $order->get_customer_id() !== get_current_user_id() ) { return; }
	$i = $order->get_meta( INTENT );
	if ( ! is_array( $i ) || $i['user'] !== get_current_user_id() || $i['participant'] !== customer_ref( get_current_user_id() ) ) { return; }
	$r = $order->get_meta( RECEIPT );
	if ( $order->has_status( array( 'refunded', 'cancelled', 'failed' ) ) ) {
		$message = 'Void for this order.';
	} elseif ( $order->get_refunds() ) {
		$message = 'On hold for refund review.';
	} elseif ( ! $r || ! paid_for_cashback( $order ) ) {
		$message = 'Awaiting verified payment or calculation.';
	} elseif ( $r['user'] !== $i['user'] || $r['participant'] !== $i['participant'] ) {
		return;
	} elseif ( 'MHX' === $r['choice'] ) {
		$units = $r['mhx_units'];
		$quantity = rtrim( rtrim( sprintf( '%d.%06d', intdiv( $units, 1000000 ), $units % 1000000 ), '0' ), '.' );
		$message = sprintf( '%s tracked as %s MHX at the illustrative rate of R20 per MHX.', money( $r['rebate'] ), $quantity );
	} else {
		$message = money( $r['rebate'] ) . ' tracked in rand.';
	}
	echo '<p class="forus-cashback">' . esc_html( 'Sandbox cashback: ' . $message ) . '</p>';
}
add_action( 'woocommerce_order_details_after_order_table', __NAMESPACE__ . '\\customer_cashback_receipt' );
