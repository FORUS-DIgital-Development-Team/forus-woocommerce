# Merchant product advertising

Install the FORUS Payment Gateway package on the WooCommerce site. Under WooCommerce → FORUS Advertising, enable catalogue sharing. Apply the product tag `forus-advertise` to the products you want to advertise. The feed supports published, purchasable, in-stock simple and variable products. Hidden and password-protected products are excluded.

Open Product content → Import → WooCommerce store in FORUS Advertising. Enter the HTTPS WordPress home URL, including any subdirectory, and the connection key displayed in WooCommerce. Keep the key with the advertiser responsible for this shop. The portal checks the store's public proof before linking it to that advertiser. Product pages are fetched on demand in groups of 20.

Select a product in the catalogue import to prepare a product draft, or select it in Upload a creative to use its name, description, image and merchant checkout destination. The existing asset processing, usage rights, creative review and campaign controls apply. For an image served by a separate image host, upload the authorised file in the creative form.

After an ad click, WooCommerce keeps the shopper's cart and opens its checkout with FORUS payment for eligible simple products. A variable product first opens its product page for size, colour or other choices. The merchant calculates current prices, taxes and shipping. The shopper reviews the total and authorises payment using the merchant's configured FORUS gateway.

The plugin uses the store key and an ad click reference to report a conversion after the FORUS gateway records completed payment. The report contains the WooCommerce order and product identifiers. Temporary failures retry through WooCommerce Scheduled Actions. The advertising service attributes a paid product once. Reporting does not move funds or issue rewards.

Once the advertising receiver supports `order_refund`, install this version of the plugin. When WooCommerce records a refund, a background job reads the cumulative order total refunded and reports a partial or full order refund against each previously attributed line. The report sends no price, refund reason or customer details. A partial refund could relate to a different item. Full refunds supersede partial reports. These historical indicators reflect the shop's accounting and do not verify provider settlement, initiate refunds or alter balances. Orders refunded before installation are not automatically backfilled.

The default reporting destination is `https://staging-advertising.forus.digital`. Select the corresponding approved HTTPS advertising origin with `FORUS_ADVERTISING_ORIGIN` in wp-config.php when a production integration is released. Use the same advertising environment when pairing the shop. The current FORUS gateway supports explicitly enabled sandbox checkout.

Removing the tag immediately removes the product from the feed and prevents new direct checkouts. The advertising worker rechecks products used in creatives. A cached eligibility check expires after three minutes. Disconnecting in the portal suspends the associated ad destinations. Disconnecting in WordPress removes the store key and disables sharing.

## WordPress sign-in

Install OpenID Connect Generic Client 3.11.5 or newer and the separate FORUS Identity ZIP on the merchant's HTTPS WordPress site. WooCommerce is optional for identity. Register a confidential client for this site in the FORUS realm, enable the standard authorization code flow and register the exact callback shown under Settings → FORUS Identity.

Supply the client ID and secret through the site's wp-config.php or secret-backed configuration as `FORUS_WP_CLIENT_ID` and `FORUS_WP_CLIENT_SECRET`. Add the FORUS Sign-in widget or place `[forus_sign_in]` in a Shortcode block. The plugin uses PKCE S256, the FORUS issuer, its signing keys and the subject identifier. Newly created users receive the WooCommerce customer role or the WordPress subscriber role. Follow the site's registration policy for enabling new accounts. A site already using another OpenID Connect provider needs an explicit provider migration before enabling this configuration.
