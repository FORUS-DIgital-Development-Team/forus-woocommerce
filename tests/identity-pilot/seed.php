<?php
WC_Install::create_pages();
update_option( 'woocommerce_coming_soon', 'no' );
update_option( 'woocommerce_currency', 'ZAR' );
update_option( 'woocommerce_enable_coupons', 'yes' );
update_option( 'blogdescription', 'Coffee and pantry goods' );
if ( function_exists( 'imagecreatetruecolor' ) ) {
	$mark = imagecreatetruecolor( 96, 96 );
	imagefill( $mark, 0, 0, imagecolorallocate( $mark, 37, 82, 72 ) );
	imagestring( $mark, 5, 39, 39, 'FP', imagecolorallocate( $mark, 255, 255, 255 ) );
	ob_start(); imagepng( $mark ); $png = ob_get_clean();
	$upload = wp_upload_bits( 'pilot-shop.png', null, $png );
	$attachment = wp_insert_attachment( array( 'post_title' => 'Pilot Shop', 'post_mime_type' => 'image/png' ), $upload['file'] );
	require_once ABSPATH . 'wp-admin/includes/image.php';
	wp_update_attachment_metadata( $attachment, wp_generate_attachment_metadata( $attachment, $upload['file'] ) );
	set_theme_mod( 'custom_logo', $attachment );
}
$product = new WC_Product_Simple();
$product->set_name( 'Pilot coffee' );
$product->set_status( 'publish' );
$product->set_regular_price( '40' );
$product->set_virtual( true );
$product->save();
$coupon = new WC_Coupon();
$coupon->set_code( 'PILOT10' );
$coupon->set_discount_type( 'fixed_cart' );
$coupon->set_amount( 10 );
$coupon->save();
printf( "Pilot fixture: WooCommerce %s, OpenID %s, QR enabled %s, checkout %s\n",
	WC_VERSION, OpenID_Connect_Generic::VERSION, FORUS_Identity::qr_enabled() ? 'yes' : 'no', get_option( 'woocommerce_checkout_page_id' ) );
