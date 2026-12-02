<?php
// Reuse the durable-reservation fixtures, then verify inspection never mutates them.
require __DIR__ . '/test-invoice-attempt.php';
$passed = 0;
$options['siteurl'] = 'https://shop.forus.digital';
$environment = 'staging';
$order = new Test_Order();
$attempt = $options['forus_ezar_attempt_1'];
$invoice = array('id' => $attempt['invoice_id'], 'accountId' => $config['account_id'],
    'tokenId' => $config['token_id'], 'amount' => '149.99', 'description' => $attempt['reference'], 'status' => 'paid');
$inspection_calls = 0;
$response = array('response' => array('code' => 200), 'body' => json_encode(array('success' => true, 'result' => $invoice)));
$during_read = null;
$inspection = new FORUS_Ezar_Invoice_Attempt($config, function($url, $args) use (&$inspection_calls, &$response, &$during_read, $attempt) {
    $inspection_calls++;
    check($args['method'] === 'GET' && $args['body'] === '', 'Inspection uses GET only with no request body');
    check($url === 'https://wowapi.api.cloudgate.dev/sbx/openpay/' . $attempt['invoice_id'], 'Only the stored invoice on the fixed sandbox origin is read');
    check($args['redirection'] === 0 && $args['sslverify'] === true, 'Inspection refuses redirects and requires TLS');
    if ($during_read) $during_read();
    return $response;
});
$before = serialize(array($options, $order));
$writes = $wpdb->writes;
check($inspection->inspect(1) === array('paid' => false, 'reason' => 'provider_settlement_contract_pending'), 'Matching paid label is not proof of settlement');
check($inspection->inspect(9) === array('paid' => false, 'reason' => 'invoice_id_unavailable') && $inspection_calls === 1, 'Original 302-style missing ID cannot trigger a request or retry');

$failures = array(
    new Exception('private provider diagnostic test-secret'),
    array('response' => array('code' => 302), 'headers' => array('location' => 'https://other.test'), 'body' => 'Found Found - '),
    array('response' => array('code' => 400), 'body' => '{"error":"JSONDecodeError: Expecting value"}'),
    array('response' => array('code' => 200), 'body' => ''),
    array('response' => array('code' => 200), 'body' => '{"success":false,"result":{"status":"paid"}}'),
    array('response' => array('code' => 200), 'body' => 'null'),
);
foreach ($failures as $response) {
    $previous_calls = $inspection_calls;
    check($inspection->inspect(1) === array('paid' => false, 'reason' => 'provider_read_unavailable'), 'Unknown provider results stay unpaid and expose no raw response');
    check($inspection_calls === $previous_calls + 1, 'Unavailable reads are not retried');
}
foreach (array('id', 'accountId', 'tokenId', 'description', 'amount') as $field) {
    foreach (array('wrong', array('unexpected'), null, true) as $value) {
        $bad = $invoice; $bad[$field] = $value;
        $response = array('response' => array('code' => 200), 'body' => json_encode(array('success' => true, 'result' => $bad)));
        $assessment = $inspection->inspect(1);
        check(!$assessment['paid'] && $assessment['reason'] !== 'provider_settlement_contract_pending', 'Malformed or mismatched evidence rejected: ' . $field);
    }
}
$bad = $invoice; unset($bad['description']);
$response = array('response' => array('code' => 200), 'body' => json_encode(array('success' => true, 'result' => $bad)));
check($inspection->inspect(1)['reason'] === 'missing_evidence', 'Incomplete invoice cannot verify its order binding');
check(serialize(array($options, $order)) === $before && $wpdb->writes === $writes, 'All successful and failing reads leave order and durable reservations untouched');

$previous_calls = $inspection_calls;
foreach (array('invoice_id', 'reference', 'state', 'snapshot') as $field) {
    $options['forus_ezar_attempt_1'] = $attempt;
    $options['forus_ezar_attempt_1'][$field] = 'corrupt';
    rejects(function() use ($inspection) { $inspection->inspect(1); }, 'Corrupt reservation rejected before I/O: ' . $field);
}
$options['forus_ezar_attempt_1'] = $attempt;
rejects(function() use ($inspection) { $inspection->inspect(999); }, 'Missing reservation cannot authorize invoice discovery');
foreach (array('forus_demo_ezar', 'forus_demo_wow', 'forus') as $method) {
    $order->method = $method;
    rejects(function() use ($inspection) { $inspection->inspect(1); }, 'Other gateway order rejected before I/O');
}
$order = new Test_Order();
$order->total = '150.00'; rejects(function() use ($inspection) { $inspection->inspect(1); }, 'Changed order total rejected');
$order = new Test_Order();
$environment = 'production'; rejects(function() use ($inspection) { $inspection->inspect(1); }, 'Production reads rejected'); $environment = 'staging';
$options['siteurl'] = 'https://other.test'; rejects(function() use ($inspection) { $inspection->inspect(1); }, 'Other site rejected'); $options['siteurl'] = 'https://shop.forus.digital';
check($inspection_calls === $previous_calls, 'Invalid order or reservation never contacts the provider');

$response = array('response' => array('code' => 200), 'body' => json_encode(array('success' => true, 'result' => $invoice)));
$during_read = function() use (&$order) { $order->total = '150.00'; };
rejects(function() use ($inspection) { $inspection->inspect(1); }, 'Order changed during GET invalidates returned evidence');
$order = new Test_Order();
$during_read = function() use (&$options) { $options['forus_ezar_attempt_1']['reference'] = 'FORUS-1-changed'; };
rejects(function() use ($inspection) { $inspection->inspect(1); }, 'Reservation changed during GET invalidates returned evidence');
$options['forus_ezar_attempt_1'] = $attempt;
check(!$order->paid && $wpdb->writes === $writes, 'Inspection never pays an order, creates a refund, or updates the reservation');
echo "PASS: $passed read-only invoice inspection checks; no provider calls.\n";
