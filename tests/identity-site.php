<?php
/** Boots a front-end HTTPS request on the disposable CI site. */
if ( PHP_SAPI !== 'cli' || '1' !== getenv( 'FORUS_WC_TEST_ENV' ) ) {
	throw new RuntimeException( 'Disposable CLI site required.' );
}
$_SERVER['HTTP_HOST'] = 'shop.example.test';
$_SERVER['HTTPS'] = 'on';
$_SERVER['REQUEST_URI'] = '/';
require dirname( __DIR__ ) . '/.test-site/wp-load.php';
require __DIR__ . '/identity-wordpress.php';
