# A fresh WooCommerce installation can exit during bootstrap before WP-CLI
# reaches its command. Require evidence that the eval command actually ran.
verify_woocommerce_ready() {
  local attempt result
  for attempt in 1 2 3; do
    result=$("$@" eval 'if (class_exists("WooCommerce") && did_action("woocommerce_init")) { echo "woocommerce-ready"; }') || return 1
    if [[ $result == woocommerce-ready ]]; then return 0; fi
  done
  echo 'WooCommerce did not finish WP-CLI bootstrap.' >&2
  return 1
}
