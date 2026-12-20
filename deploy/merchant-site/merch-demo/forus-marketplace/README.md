# FORUS Marketplace for the merchandise demo

This optional plugin is packaged separately from the payment gateway and the demo wallet plugin. No installation was performed on the public shop.

## Manager workflow

1. Install the packaged plugin in the existing WordPress demonstration store. The extension checks the WordPress staging environment, the exact home and site URLs, WooCommerce availability and the existing demo option. It stays unavailable elsewhere.
2. Open **WooCommerce → FORUS Marketplace** with a shop manager account. The two offer cards link directly to the staging FORUS Digital service. Their USD descriptions are intentionally independent of the merchandise shop’s ZAR currency.
3. **Prepare missing drafts** creates hidden external product drafts for Community and Merchant Entry. Existing SKUs are skipped. It never creates orders, modifies another product or registers gateway credentials. External drafts are excluded from the normal advertising sales feed.
4. The shop loop and optional `[forus_marketplace]` shortcode show the collection to shop managers only. Keep authenticated requests excluded from any shared page cache. Card copy comes from the plugin's two approved staging templates. Editing a product draft does not change those templates.
5. Remove the shortcode if used and deactivate this extension to undo the storefront integration. The drafts remain hidden. Review them before changing their visibility or product type.

Use the [advertiser workspace](https://staging-advertising.forus.digital/?marketplace=1) for campaign links. Direct shop visits are untracked. The Marketplace never supplies a purchase URL to WooCommerce. No shop implementation or delivery tests were run.
