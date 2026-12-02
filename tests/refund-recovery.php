<?php
/** Fault injection after a local refund commits, before the order checkpoint saves. */
defined( 'ABSPATH' ) || exit;

function interrupted_refund_fixture( string $amount ): array {
	list( $order, $api, $store, $service ) = fixture();
	$GLOBALS['local_refund_calls'] = 0;
	$service->create( 42 );
	$order->status = 'processing';
	$api->refunded = array_replace( $order->get_meta( '_forus_snapshot' ), array( 'status' => 'pending', 'refund' => 'refund-fixture', 'amount' => FORUS_Policy::minor( $amount, 2 ) ) );
	check( is_wp_error( $service->refund( 42, $amount, 'Interrupted bookkeeping' ) ), 'Pending refund is reserved once' );
	$api->refunded['status'] = 'completed';
	$GLOBALS['refund_after_tag_hook'] = static function () { throw new RuntimeException( 'Injected termination after refund tag save' ); };
	$interrupted = false;
	try {
		$service->reconcile_refund( 42 );
	} catch ( RuntimeException $error ) {
		$interrupted = 'Injected termination after refund tag save' === $error->getMessage();
	} finally {
		unset( $GLOBALS['refund_after_tag_hook'] );
	}
	check( $interrupted && 1 === count( $order->get_refunds() ) && 'reconcile' === $order->get_meta( '_forus_refund_operation' )['local_handling'], 'Crash leaves a tagged local refund and unfinished order checkpoint' );
	return array( $order, $api, new FORUS_Service( $api, new TestStore(), test_config() ) );
}

foreach ( array( '25.00', '100.00' ) as $amount ) {
	list( $order, $api, $restarted ) = interrupted_refund_fixture( $amount );
	check( true === $restarted->reconcile( 42 ), 'A fresh worker finishes interrupted refund bookkeeping' );
	$operation = $order->get_meta( '_forus_refund_operation' );
	check( 'accounted' === $operation['local_handling'] && 900 === $operation['local_refund_id'], 'Recovered checkpoint references the existing local refund' );
	check( true === $restarted->reconcile_refund( 42 ) && 1 === $api->refunds && 1 === $GLOBALS['local_refund_calls'], 'Repeated recovery never creates another remote or local refund' );
}

foreach ( array( 'unmarked', 'wrong-key', 'amount', 'currency', 'parent', 'remote-flag', 'duplicate', 'total' ) as $conflict ) {
	list( $order, $api, $restarted ) = interrupted_refund_fixture( '25.00' );
	$local = $order->refund_records[0];
	switch ( $conflict ) {
		case 'unmarked': $local->delete_meta_data( '_forus_refund_key' ); break;
		case 'wrong-key': $local->update_meta_data( '_forus_refund_key', 'another-operation' ); break;
		case 'amount': $local->amount = '24.00'; break;
		case 'currency': $local->currency = 'USD'; break;
		case 'parent': $local->parent_id = 999; break;
		case 'remote-flag': $local->refunded_payment = true; break;
		case 'duplicate': $order->refund_records[] = clone $local; break;
		case 'total': $order->refunded = '30.00'; break;
	}
	check( is_wp_error( $restarted->reconcile_refund( 42 ) ), 'Ambiguous local accounting requires review: ' . $conflict );
	check( 'reconcile' === $order->get_meta( '_forus_refund_operation' )['local_handling'] && 1 === $api->refunds && 1 === $GLOBALS['local_refund_calls'], 'Conflict does not duplicate a refund or claim accounting complete: ' . $conflict );
}
