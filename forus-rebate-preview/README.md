# FORUS Sandbox Rebate Preview

A merchant can calculate a rebate against a FORUS sandbox programme, then decide whether to show the example to shoppers. A published example is labelled as illustrative. This plugin can be installed independently of the FORUS payment gateway.

1. In a staging WordPress site running PHP 8.1 or later, open **Plugins → Add New → Upload Plugin**. Install and activate `forus-rebate-preview.zip`.
2. Bind a tenant-specific sandbox key with **rebates:read** and a ZAR test programme in that tenant to the server environment. In `wp-config.php`, before WordPress loads, add:
   ```php
   define( 'FORUS_REBATE_TEST_KEY', getenv( 'FORUS_REBATE_TEST_KEY' ) ?: '' );
   define( 'FORUS_REBATE_PROGRAMME', getenv( 'FORUS_REBATE_PROGRAMME' ) ?: '' );
   ```
3. Open **Tools → FORUS sandbox rebates**. Enter an example spend in rand or the ID of a simple WooCommerce product priced in ZAR. A product preview uses one unit at its current catalogue price, before cart discounts and shipping. The API receives integer cents, the programme ID, category `retail` and synthetic participant `merchant-demo`.
4. Select **Preview**. Select **Publish example** to calculate again and make the result visible. For an example spend, add a Shortcode block containing `[forus_rebate_example]`. For a product, use the classic single-product template or a Shortcode block with `[forus_rebate_example product_id="123"]`. Shop managers need permission to edit that product.
5. Visit the page as a shopper. Inspect the amount and sandbox label. For a product, change its price and confirm the old example disappears. Select **Remove example** to withdraw it. For product removal, enter the same product ID. The plugin checks the saved price and 24-hour expiry as it renders. Purge cached product/page HTML after changes or withdrawal and exclude pilot pages from full-page/CDN caches during acceptance.

The preview API records calculations. Visiting a storefront page reads the published snapshot from WordPress. A zero rebate is a valid result. Unsupported currencies, product types and fractional cents require a different example. Removing or disabling the plugin hides its output; remove published examples before uninstalling to clear the saved records.
