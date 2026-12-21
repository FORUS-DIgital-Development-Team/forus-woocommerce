# Staging cart review

This directory belongs only to the resettable forus-shop-pilot revision tagged wallet-hold. Do not install the mandatory plugins on a merchant site. They disable every checkout method and provider refunds. The normal gateway package excludes this directory.

The isolated shop displays a review action on a nonempty ZAR cart. It signs a summary with a purpose-specific key derived from the existing staging shop secret. The dedicated FORUS Connect merchant endpoint verifies the signature through the fixed shop callback. Connect returns an encrypted browser handoff. The return route always opens the shop's cart. No order, charge, account number, balance, advertising conversion or reward is involved.

## Packaging boundary

For an authorised staging build, use a separate build context containing this Dockerfile, its three PHP files and the unpacked plugin directory named forus-woocommerce. Pass the plugin's exact Git commit as the SOURCE_COMMIT build argument. Use the pinned pilot base only. The image carries a hidden sample mug at R149. The SKU does not establish a production product ID or selling price. Local cart data may reset when the instance restarts.

The first installation hook handles the empty WooCommerce attribute list only during staging command-line installation. Provisioning stops if WooCommerce has not created its own attribute table before plugin activation.

## Deployment record

The running plugin source at initial rollout was 9bbb5151209354b43066c0cedccd2b0848754080 on forus-shop-pilot-cart-9bbb515. Keep the existing pilot sign-in settings and origin https://wallet-hold---forus-shop-pilot-6kg73n2nhq-bq.a.run.app. Do not copy pilot secrets into source or build arguments. For rollback of this rollout, restore only the wallet-hold tag to forus-shop-pilot-woo-5aa4044e-attributes after checking for newer releases. Preserve the ordinary shop and identity-accept routes.
