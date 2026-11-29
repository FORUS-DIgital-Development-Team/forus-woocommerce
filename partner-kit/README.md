# FORUS merchant integration pilot for Ecentric and Figment

**First joint test:** retrieve a sandbox rebate programme and calculate an illustrative rebate for a synthetic purchase. FORUS hosts the API. Ecentric or Figment can call it from a server. A WordPress/WooCommerce companion demonstrates the same preview on a merchant site. This stage has no payment authorisation, wallet debit, POS tender or settlement effect.

## Sandbox contract

Import `openapi.json` into your API client. Use `https://sandbox-api.forus.digital`. FORUS supplies each participating organisation a dedicated sandbox bearer key with `rebates:read` and a pilot programme denominated in ZAR. Deliver the key using the agreed secret channel. The gateway derives the tenant from the key. Keep keys on the partner server. Test-programme selection and funding remain with FORUS.

| Call | Expected result |
| --- | --- |
| GET /v1/rebates/programmes | HTTP 200 with the organisation's programme list. Pick the agreed ID from `data`. An empty list requires FORUS programme setup. |
| POST /v1/rebates/calculations/preview | HTTP 200 with the calculation ID, echoed request fields, rebate in minor units, test environment and `settlement_performed: false`. Each request can record a new calculation. |

On a server with Node 20+ and the two environment variables `FORUS_REBATE_TEST_KEY` and `FORUS_REBATE_PROGRAMME`, run `node smoke.mjs`. This runs both operations against the fixed sandbox host, prints the calculation ID and amounts, and exits nonzero on an unexpected result. To test another amount use an API client and the schema. Money uses integer cents. For a programme configured at 3.5%, 75000 cents (R750) returns 2625 cents (R26.25). A programme with other tiers can give a different result.

The tier minimum is inclusive and the maximum exclusive. The service rounds half up to cents. Use opaque synthetic participant IDs. No PAN, bank details, customer identity, wallet address or transaction authorisation belongs in this request. Validate the echoed programme, participant, amount, category, test environment and non-settling result before displaying it. The response's calculation ID is a support reference. Repeating a preview can create another reference. Keep the original for troubleshooting.

| If the API returns | Action |
| --- | --- |
| 400 | Correct the field types, ranges or request shape. |
| 401 / 403 | Check test-key validity, organisation and read scope. |
| 404 on preview | Verify the programme belongs to the key's organisation. |
| 429 / 503, timeout or unreadable response | Show preview unavailable. Respect Retry-After if supplied. Leave checkout and order state untouched. |

## Partner acceptance

1. FORUS provisions a named partner sandbox tenant, scoped credential and agreed example programme. Each partner identifies its integration engineer and sends its public technical contact and proposed test window.
2. Partner runs both calls with a synthetic participant. Record HTTP statuses, calculation ID, amount and expected rebate; exclude credentials. Negative cases include missing scope, a programme in another tenant, invalid amount, and service unavailability.
3. A merchant installs the companion ZIP on staging, checks private preview, publishes the labelled example, verifies its storefront appearance and withdraws it. A programme preview can be tested while the merchant's payment provider remains unchanged.

## Fuel payments are a subsequent interface

Ecentric operates OmniHub and bridges to Figment for fuel POS. For a tender pilot, identify the retailer, sites, permitted tender and asset, routing responsibilities, merchant/terminal identifiers and approval owner. Agree who initiates authorisation, who owns the financial outcome, and how to authenticate each request. Supply permitted sandbox endpoints, credentials by secure channel, signed test messages and test cases for duplicate, timeout, late result, reversal, refund and settlement reconciliation. Agree the correlation and idempotency keys from POS through OmniHub and FORUS, plus how to query an uncertain original transaction before a reroute.

The existing FORUS WooCommerce hosted-checkout sandbox has its own merchant session, status and refund contract. Its provider callbacks and credentials are specific to that product. Retailer approval, an agreed Ecentric/Figment wire contract and joint testing are required before enabling fuel tender. FORUS will identify the authorised settlement asset and custody arrangement separately. The rebate preview can be adopted independently of that decision.
