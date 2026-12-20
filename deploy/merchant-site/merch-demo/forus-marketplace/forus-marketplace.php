<?php
/**
 * Plugin Name: FORUS Marketplace • Memberships & services
 * Description: Preview the FORUS Digital membership collection in the staging demonstration store.
 * Version: 1.0.0
 * Requires Plugins: woocommerce
 * Requires PHP: 8.0
 */
defined( 'ABSPATH' ) || exit;

final class Forus_Marketplace_Collection {
    private const DESTINATION = 'https://forus-digital-staging-586874764372.africa-south1.run.app/portal/marketplace';
    private const CATALOGUE = array(
        'community' => array(
            'sku' => 'FD-COMMUNITY-FREE', 'title' => 'Community membership', 'price' => 'Free',
            'copy' => 'Join the FORUS community. Save your registration reference and download a welcome guide. No card needed.',
            'action' => 'Join free',
        ),
        'merchant-entry' => array(
            'sku' => 'FD-MERCHANT-ENTRY-YR', 'title' => 'Merchant Entry', 'price' => 'US$10 / year',
            'copy' => 'Prepare a plan for one user, one location and up to 500 product codes. No payment or shop activation.',
            'action' => 'View the merchant plan',
        ),
    );

    public static function supported() : bool {
        return function_exists( 'WC' ) && 'staging' === wp_get_environment_type()
            && 'yes' === get_option( 'forus_merch_demo_enabled' )
            && 'https://shop.forus.digital' === untrailingslashit( home_url() )
            && 'https://shop.forus.digital' === untrailingslashit( site_url() );
    }

    public static function register() : void {
        add_action( 'admin_menu', static function () {
            add_submenu_page( 'woocommerce', 'FORUS Marketplace', 'FORUS Marketplace',
                'manage_woocommerce', 'forus-marketplace', array( __CLASS__, 'admin' ) );
        } );
        add_action( 'admin_post_forus_marketplace_drafts', array( __CLASS__, 'prepare' ) );
        add_shortcode( 'forus_marketplace', array( __CLASS__, 'collection' ) );
        add_action( 'woocommerce_before_shop_loop', static function () {
            if ( is_shop() && self::visible() ) {
                echo self::collection(); // Escaped at output in collection().
            }
        }, 7 );
        add_action( 'wp_enqueue_scripts', static function () {
            if ( self::visible() ) { self::styles(); }
        } );
        add_action( 'admin_enqueue_scripts', static function ( $hook ) {
            if ( 'woocommerce_page_forus-marketplace' === $hook ) { self::styles(); }
        } );
        // Never sell a managed mirror, even if its product type is changed accidentally.
        add_filter( 'woocommerce_is_purchasable', static function ( $can_buy, $product ) {
            return $product->get_meta( '_forus_marketplace_plan' ) ? false : $can_buy;
        }, 99, 2 );
        add_filter( 'woocommerce_add_to_cart_validation', static function ( $allowed, $product_id ) {
            return get_post_meta( $product_id, '_forus_marketplace_plan', true ) ? false : $allowed;
        }, 99, 2 );
        add_filter( 'wp_insert_post_data', static function ( $data, $postarr ) {
            if ( 'product' === $data['post_type'] && ! empty( $postarr['ID'] )
                && get_post_meta( $postarr['ID'], '_forus_marketplace_plan', true )
                && in_array( $data['post_status'], array( 'publish', 'future', 'private' ), true ) ) {
                $data['post_status'] = 'draft';
            }
            return $data;
        }, 99, 2 );
    }

    private static function visible() : bool {
        return self::supported() && current_user_can( 'manage_woocommerce' );
    }

    private static function styles() : void {
        wp_enqueue_style( 'forus-marketplace', plugins_url( 'collection.css', __FILE__ ), array(), '1.0.0' );
    }

    public static function collection() : string {
        if ( ! self::visible() ) { return ''; }
        ob_start();
        ?>
        <section class="fmkt" aria-label="FORUS Marketplace">
            <p class="fmkt-kicker">Shop manager preview · Staging</p>
            <h2>Find your place in FORUS.</h2>
            <p>Memberships &amp; services use FORUS sign-in. No shop checkout, payment or delivery.</p>
            <div class="fmkt-grid">
            <?php foreach ( self::CATALOGUE as $plan => $item ) : ?>
                <article>
                    <img src="<?php echo esc_url( plugins_url( $plan . '.png', __FILE__ ) ); ?>" alt="" width="1200" height="400" />
                    <div>
                        <h3><?php echo esc_html( $item['title'] ); ?></h3>
                        <strong><?php echo esc_html( $item['price'] ); ?></strong>
                        <p><?php echo esc_html( $item['copy'] ); ?></p>
                        <a href="<?php echo esc_url( add_query_arg( 'plan', $plan, self::DESTINATION ) ); ?>" rel="noreferrer"><?php echo esc_html( $item['action'] ); ?> →</a>
                    </div>
                </article>
            <?php endforeach; ?>
            </div>
        </section>
        <?php
        return (string) ob_get_clean();
    }

    public static function admin() : void {
        if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
        echo '<div class="wrap"><h1>FORUS Marketplace</h1>';
        if ( ! self::supported() ) {
            echo '<p>The collection is only available in the configured FORUS demo shop.</p></div>';
            return;
        }
        echo self::collection();
        echo '<h2>Membership catalogue</h2><p>Only shop managers see this preview. Create hidden external product drafts for the shop team. Prices stay in USD on FORUS Digital. These drafts never enter the merchandise checkout or paid product feed.</p>';
        foreach ( self::CATALOGUE as $plan => $item ) {
            $id = wc_get_product_id_by_sku( $item['sku'] );
            echo '<p><strong>' . esc_html( $item['sku'] ) . '</strong> &nbsp; ';
            if ( ! $id ) { echo 'No draft yet'; }
            elseif ( get_post_meta( $id, '_forus_marketplace_plan', true ) === $plan ) {
                echo '<a href="' . esc_url( get_edit_post_link( $id ) ) . '">Open draft</a>';
            } else { echo 'SKU already in use. The existing product will be left unchanged.'; }
            echo '</p>';
        }
        if ( current_user_can( 'edit_products' ) ) {
            echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="forus_marketplace_drafts">';
            wp_nonce_field( 'forus_marketplace_drafts' );
            submit_button( 'Prepare missing drafts' );
            echo '</form>';
        }
        echo '</div>';
    }

    public static function prepare() : void {
        if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! self::visible() || ! current_user_can( 'edit_products' ) ) {
            wp_die( 'Marketplace setup unavailable.', '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'forus_marketplace_drafts' );
        foreach ( self::CATALOGUE as $plan => $item ) {
            if ( wc_get_product_id_by_sku( $item['sku'] ) ) { continue; }
            $product = new WC_Product_External();
            $product->set_status( 'draft' );
            $product->set_catalog_visibility( 'hidden' );
            $product->set_name( $item['title'] );
            $product->set_sku( $item['sku'] );
            $product->set_short_description( $item['price'] . ' · ' . $item['copy'] );
            $product->set_product_url( add_query_arg( 'plan', $plan, self::DESTINATION ) );
            $product->set_button_text( $item['action'] );
            $product->update_meta_data( '_forus_marketplace_plan', $plan );
            $product->save();
        }
        wp_safe_redirect( admin_url( 'admin.php?page=forus-marketplace' ) );
        exit;
    }
}
Forus_Marketplace_Collection::register();
