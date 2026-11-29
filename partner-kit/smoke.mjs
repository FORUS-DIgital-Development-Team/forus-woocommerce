import assert from 'node:assert/strict';

const key = process.env.FORUS_REBATE_TEST_KEY ?? '';
const programme = process.env.FORUS_REBATE_PROGRAMME ?? '';
if (!/^forus_test_sk_[a-f0-9]{48}$/.test(key) || !/^prg_[a-zA-Z0-9_-]{1,120}$/.test(programme)) {
  throw new Error('Set the sandbox test key and programme in the environment.');
}
const origin = 'https://sandbox-api.forus.digital/v1/rebates';
async function request(path, body) {
  const response = await fetch(origin + path, {
    method: body ? 'POST' : 'GET', redirect: 'error', signal: AbortSignal.timeout(10000),
    headers: { Authorization: 'Bearer ' + key, 'Content-Type': 'application/json' },
    body: body && JSON.stringify(body),
  });
  if (response.status !== 200) throw new Error(path + ' returned HTTP ' + response.status);
  return response.json();
}
const list = await request('/programmes');
assert.ok(list.object === 'list' && list.data.some(p => p.id === programme && p.environment === 'test'), 'Pilot programme missing from first page; check FORUS tenant setup.');
const body = { programme_id: programme, participant_id: 'merchant-demo', category: 'retail', amount: 75000 };
const result = await request('/calculations/preview', body);
for (const [field, value] of Object.entries(body)) assert.equal(result[field], value);
assert.equal(result.object, 'rebate_calculation');
assert.equal(result.environment, 'test');
assert.equal(result.amount_unit, 'minor');
assert.equal(result.settlement_performed, false);
assert.match(result.id, /^calc_[a-fA-F0-9-]{36}$/);
assert.ok(Number.isSafeInteger(result.rebate_amount) && result.rebate_amount >= 0 && result.rebate_amount <= body.amount);
console.log(JSON.stringify({ sandbox: true, calculation: result.id, amountMinor: body.amount, rebateMinor: result.rebate_amount, settlementPerformed: false }));
