<?php
defined( 'ABSPATH' ) || exit;

final class FORUS_Device_Signin {
	private const COOKIE = '__Host-forus-shop-login';

	private static function app_origin(): string {
		if ( 'staging' !== wp_get_environment_type() || ! defined( 'FORUS_WP_STAGING_ISSUER' ) ||
			FORUS_Identity::ISSUER === FORUS_Identity::issuer() || defined( 'FORUS_WP_REQUIRED_ACR' ) || ! defined( 'FORUS_WP_APP_SIGNIN_ORIGIN' ) ||
			! defined( 'FORUS_WP_APP_SIGNIN_SECRET' ) || ! preg_match( '/^[a-f0-9]{64}$/D', FORUS_WP_APP_SIGNIN_SECRET ) ) {
			return '';
		}
		return preg_match( '~^https://[a-z0-9.-]+$~D', FORUS_WP_APP_SIGNIN_ORIGIN ) ? FORUS_WP_APP_SIGNIN_ORIGIN : '';
	}

	private static function app_request( string $action, string $id ): array {
		$origin = self::app_origin();
		if ( ! $origin ) { return array(); }
		$response = wp_remote_post( $origin . '/api/shop-sign-in/pilot', array(
			'timeout' => 8, 'redirection' => 0,
			'headers' => array( 'Authorization' => 'Bearer ' . FORUS_WP_APP_SIGNIN_SECRET, 'Content-Type' => 'application/json' ),
			'body' => wp_json_encode( array( 'action' => $action, 'request' => $id ) ),
		) );
		if ( is_wp_error( $response ) ) { return array(); }
		$status = wp_remote_retrieve_response_code( $response );
		if ( 410 === $status ) { return array( 'status' => 'expired' ); }
		return 200 === $status ? ( json_decode( wp_remote_retrieve_body( $response ), true ) ?: array() ) : array();
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = $wpdb->prefix . 'forus_device_login';
		dbDelta( "CREATE TABLE $table (
			id char(64) NOT NULL,
			owner char(64) NOT NULL,
			expires bigint NOT NULL,
			revision bigint NOT NULL,
			payload longtext NOT NULL,
			PRIMARY KEY  (id),
			KEY expires (expires)
		) " . $wpdb->get_charset_collate() . ';' );
		if ( ! wp_next_scheduled( 'forus_device_cleanup' ) ) {
			wp_schedule_event( time() + 300, 'hourly', 'forus_device_cleanup' );
		}
		update_option( 'forus_device_schema', 1, false );
	}

	public static function cleanup(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}forus_device_login WHERE expires <= %d", time() ) );
	}

	public static function panel(): string {
		$page = is_singular() ? get_queried_object_id() : 0;
		$endpoint = add_query_arg( 'forus_device', '1', home_url( '/' ) );
		$password = add_query_arg( array( 'forus_password' => 1, 'shop_page' => $page ), home_url( '/' ) );
		$merchant = get_bloginfo( 'name', 'display' );
		$domain = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$description = get_bloginfo( 'description', 'display' );
		$logo = (int) get_theme_mod( 'custom_logo' );
		wp_enqueue_script( 'forus-qr-generator', plugins_url( 'qr-generator.js', __FILE__ ), array(), '1.4.4', true );
		wp_enqueue_script( 'forus-qr-login', plugins_url( 'device-signin.js', __FILE__ ), array( 'forus-qr-generator' ), '0.2.2', true );
		ob_start(); ?>
		<section class="forus-shop-signin" aria-label="Sign in with FORUS" data-endpoint="<?php echo esc_url( $endpoint ); ?>" data-page="<?php echo esc_attr( $page ); ?>">
			<div class="forus-merchant">
				<?php if ( $logo ) { echo wp_get_attachment_image( $logo, 'medium', false, array( 'alt' => '', 'class' => 'forus-merchant-logo' ) ); } ?>
				<strong class="forus-merchant-name"><?php echo esc_html( $merchant ?: $domain ); ?></strong>
				<?php if ( $description && 'Just another WordPress site' !== $description ) { ?><span><?php echo esc_html( $description ); ?></span><?php } ?>
				<span class="forus-merchant-domain"><?php echo esc_html( $domain ); ?></span>
			</div>
			<div class="forus-choices"><strong>Sign in with FORUS</strong>
			<button type="button" data-start hidden><?php echo self::app_origin() ? 'Sign in with the FORUS app' : 'Scan a QR code'; ?></button>
			<a data-open-app hidden>Open FORUS Staging</a>
			<a data-password href="<?php echo esc_url( $password ); ?>">Use my FORUS password</a>
			<div data-qr></div>
			<p role="status" aria-live="polite"></p>
			<button type="button" data-finish hidden>Continue to shop</button>
			<button type="button" data-cancel hidden>Cancel sign-in</button></div>
		</section>
		<?php return ob_get_clean();
	}

	private static function return_url( int $id ): string {
		if ( $id > 0 && 'publish' === get_post_status( $id ) && is_post_publicly_viewable( $id ) ) {
			return wp_validate_redirect( get_permalink( $id ), home_url( '/' ) );
		}
		return home_url( '/' );
	}

	private static function pack( array $state ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$key = hash( 'sha256', 'forus-device|' . wp_salt( 'auth' ), true );
		return base64_encode( $nonce . sodium_crypto_secretbox( wp_json_encode( $state ), $nonce, $key ) );
	}
	private static function unpack( string $data ): array {
		$bytes = base64_decode( $data, true );
		$n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
		$key = hash( 'sha256', 'forus-device|' . wp_salt( 'auth' ), true );
		return json_decode( sodium_crypto_secretbox_open( substr( $bytes, $n ), substr( $bytes, 0, $n ), $key ) ?: '[]', true );
	}

	private static function upstream( string $path, array $fields ): array {
		$url = FORUS_Identity::issuer() . '/protocol/openid-connect/' . $path;
		$response = wp_remote_post( $url, array(
			'timeout' => 8, 'redirection' => 0,
			'body' => $fields + array( 'client_id' => FORUS_WP_CLIENT_ID, 'client_secret' => FORUS_WP_CLIENT_SECRET ),
		) );
		if ( is_wp_error( $response ) ) { return array( 'error' => 'temporarily_unavailable' ); }
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $data ) ? $data : array( 'error' => 'temporarily_unavailable' );
	}

	private static function cookie( string $value ): void {
		setcookie( self::COOKIE, $value, array(
			'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
		) );
	}
	private static function stop( string $message = 'This sign-in has ended. Start again.', int $status = 409 ): void {
		wp_send_json( array( 'error' => $message ), $status );
	}

	public static function route(): void {
		if ( ! isset( $_GET['forus_device'] ) && ! isset( $_GET['forus_password'] ) && ! isset( $_GET['forus_scan'] ) ) { return; }
		nocache_headers();
		if ( ! FORUS_Identity::qr_enabled() || ! is_ssl() ) { self::stop( 'Sign-in unavailable.', 503 ); }
		if ( isset( $_GET['forus_scan'] ) ) { self::review_on_phone(); }
		if ( isset( $_GET['forus_password'] ) ) {
			$url = OpenID_Connect_Generic::instance()->client_wrapper->get_authentication_url( array(
				'redirect_to' => self::return_url( absint( $_GET['shop_page'] ?? 0 ) ),
			) );
			wp_redirect( $url ); exit;
		}
		$expected = rtrim( home_url( '/' ), '/' );
		$parts = wp_parse_url( $expected );
		$origin = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		if ( 'POST' !== $_SERVER['REQUEST_METHOD'] || ( $_SERVER['HTTP_ORIGIN'] ?? '' ) !== $origin ||
			'1' !== ( $_SERVER['HTTP_X_FORUS_SIGNIN'] ?? '' ) || is_user_logged_in() ) { self::stop(); }
		$input = json_decode( file_get_contents( 'php://input', false, null, 0, 4096 ), true );
		$tab = $input['tab'] ?? '';
		if ( ! is_string( $tab ) || ! preg_match( '/^[a-f0-9]{64}$/D', $tab ) ) { self::stop(); }
		$cmd = $input['action'] ?? '';
		if ( ! is_string( $cmd ) || ! is_string( $input['id'] ?? '' ) ) { self::stop(); }
		$cookie = $_COOKIE[ self::COOKIE ] ?? '';
		if ( ! is_string( $cookie ) || ! preg_match( '/^[a-f0-9]{64}$/D', $cookie ) ) {
			if ( 'start' !== $cmd ) { self::stop(); }
			$cookie = bin2hex( random_bytes( 32 ) ); self::cookie( $cookie );
		}
		$cart = function_exists( 'WC' ) && WC()->session ? WC()->session->get_customer_id() : '';
		if ( function_exists( 'WC' ) && WC()->session && 'start' === $cmd ) {
			WC()->session->set_customer_session_cookie( true );
		}
		$owner = hash_hmac( 'sha256', implode( '|', array( $cookie, $tab, $cart, FORUS_Identity::issuer(), FORUS_WP_CLIENT_ID ) ), wp_salt() );
		if ( 'start' === $cmd ) { self::start( $owner, absint( $input['page'] ?? 0 ) ); }
		self::advance( $cmd, $owner, $input['id'] ?? '' );
	}

	private static function start( string $owner, int $page ): void {
		global $wpdb;
		self::cleanup();
		self::limit_starts( 'site', 120 );
		self::limit_starts( 'source|' . ( $_SERVER['REMOTE_ADDR'] ?? '' ), 15 );
		if ( self::app_origin() ) { self::start_app( $owner, $page ); }
		$verifier = bin2hex( random_bytes( 32 ) );
		$challenge = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
		$grant = self::upstream( 'auth/device', array(
			'scope' => 'openid email profile', 'code_challenge_method' => 'S256', 'code_challenge' => $challenge,
		) );
		$verify = FORUS_Identity::issuer() . '/device';
		$url = $grant['verification_uri_complete'] ?? '';
		$code = $grant['user_code'] ?? '';
		if ( empty( $grant['device_code'] ) || ! $code || empty( $grant['expires_in'] ) || ( $grant['verification_uri'] ?? '' ) !== $verify ||
			strtok( $url, '?' ) !== $verify ) { self::stop( 'QR sign-in is unavailable. You can still use your password.', 503 ); }
		parse_str( wp_parse_url( $url, PHP_URL_QUERY ) ?: '', $query );
		if ( $query !== array( 'user_code' => $code ) ) { self::stop(); }
		$id = bin2hex( random_bytes( 32 ) );
		$interval = max( 1, intval( $grant['interval'] ?? 5 ) );
		$state = array( 'device' => $grant['device_code'], 'verifier' => $verifier, 'code' => $code, 'verification' => $url,
			'page' => $page, 'interval' => $interval, 'next' => time() + $interval );
		$ttl = min( 120, (int) $grant['expires_in'] );
		if ( $ttl <= 0 || ! $wpdb->insert( $wpdb->prefix . 'forus_device_login', array(
			'id' => $id, 'owner' => $owner, 'expires' => time() + $ttl, 'revision' => 0, 'payload' => self::pack( $state ),
		) ) ) { self::stop(); }
		wp_send_json( array( 'id' => $id, 'url' => add_query_arg( 'forus_scan', $id, home_url( '/' ) ), 'code' => $code, 'wait' => $interval, 'ttl' => $ttl ) );
	}

	private static function start_app( string $owner, int $page ): void {
		global $wpdb;
		$id = bin2hex( random_bytes( 32 ) );
		$grant = self::app_request( 'start', $id );
		$ttl = min( 120, (int) ( $grant['expiresAt'] ?? 0 ) - time() );
		if ( $ttl < 1 || ! preg_match( '/^[0-9]{6}$/D', $grant['code'] ?? '' ) ||
			! $wpdb->insert( $wpdb->prefix . 'forus_device_login', array(
				'id' => $id, 'owner' => $owner, 'expires' => time() + $ttl, 'revision' => 0,
				'payload' => self::pack( array( 'app' => true, 'page' => $page, 'next' => time() + 2 ) ),
			) ) ) {
			self::stop( 'The FORUS app cannot start sign-in right now. Use your FORUS password.', 503 );
		}
		$url = self::app_origin() . '/shop-sign-in?request=' . $id;
		wp_send_json( array( 'id' => $id, 'url' => $url, 'app' => true, 'code' => $grant['code'], 'wait' => 2, 'ttl' => $ttl ) );
	}

	private static function review_on_phone(): void {
		global $wpdb;
		header( 'Referrer-Policy: no-referrer' );
		header( "Content-Security-Policy: default-src 'none'; style-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'" );
		header( 'X-Robots-Tag: noindex, nofollow' );
		$id = $_GET['forus_scan'];
		$state = array();
		if ( is_string( $id ) && preg_match( '/^[a-f0-9]{64}$/D', $id ) ) {
			$payload = $wpdb->get_var( $wpdb->prepare( "SELECT payload FROM {$wpdb->prefix}forus_device_login WHERE id=%s AND expires>%d", $id, time() ) );
			if ( $payload ) { $state = self::unpack( $payload ); }
		}
		if ( empty( $state['verification'] ) ) {
			wp_die( 'This code has expired or has already been used. Get a new code on your computer.', 'Sign in with FORUS', array( 'response' => 410 ) );
		}
		?>
		<!doctype html><html <?php language_attributes(); ?>><head><meta charset="utf-8">
		<meta name="viewport" content="width=device-width, initial-scale=1"><title>Confirm your sign-in</title>
		<link rel="stylesheet" href="<?php echo esc_url( plugins_url( 'device-signin.css', __FILE__ ) ); ?>"></head>
		<body class="forus-review"><main class="forus-shop-signin">
			<div class="forus-merchant"><strong class="forus-merchant-name"><?php echo esc_html( get_bloginfo( 'name' ) ); ?></strong>
			<span class="forus-merchant-domain"><?php echo esc_html( wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ); ?></span></div>
			<div class="forus-choices"><h1>Does this code match?</h1>
			<strong><?php echo esc_html( $state['code'] ); ?></strong>
			<p>Continue only if you started this sign-in and the same code is on your computer.</p>
			<a href="<?php echo esc_url( $state['verification'] ); ?>" rel="noreferrer">Codes match. Continue to FORUS</a>
			<a href="<?php echo esc_url( home_url( '/' ) ); ?>" data-cancel>Leave sign-in</a></div>
		</main></body></html>
		<?php exit;
	}

	private static function limit_starts( string $bucket, int $limit ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'forus_device_login';
		$minute = intdiv( time(), 60 );
		$id = hash_hmac( 'sha256', $minute . '|' . $bucket, wp_salt() );
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $table (id,owner,expires,revision,payload) VALUES (%s,'limit',%d,0,'')", $id, ( $minute + 1 ) * 60 ) );
		if ( 1 !== $wpdb->query( $wpdb->prepare( "UPDATE $table SET revision=revision+1 WHERE id=%s AND owner='limit' AND revision<%d", $id, $limit ) ) ) {
			self::stop( 'Please wait a minute before requesting another code.', 429 );
		}
	}

	private static function advance( string $cmd, string $owner, string $id ): void {
		global $wpdb;
		if ( ! preg_match( '/^[a-f0-9]{64}$/D', $id ) ) { self::stop(); }
		$table = $wpdb->prefix . 'forus_device_login';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id=%s AND owner=%s AND expires>%d", $id, $owner, time() ) );
		if ( ! $row ) { self::stop(); }
		$state = self::unpack( $row->payload );
		if ( 'cancel' === $cmd ) {
			$wpdb->delete( $table, array( 'id' => $id, 'owner' => $owner ) );
			if ( ! empty( $state['app'] ) ) { self::app_request( 'cancel', $id ); }
			wp_send_json( array( 'cancelled' => true ) );
		}
		if ( 'finish' === $cmd && isset( $state['claims'] ) ) {
			if ( 1 !== $wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE id=%s AND revision=%d AND expires>%d", $id, $row->revision, time() ) ) ) { self::stop(); }
			self::finish( $state );
		}
		if ( 'poll' !== $cmd ) { self::stop(); }
		if ( isset( $state['claims'] ) ) { self::approved( $state['claims'] ); }
		if ( ! empty( $state['app'] ) ) { self::poll_app( $row, $state ); }
		if ( empty( $state['device'] ) ) { self::stop(); }
		if ( $state['next'] > time() ) { wp_send_json( array( 'wait' => $state['next'] - time() ) ); }
		// Reserve one upstream poll. A cancelled or expired reservation cannot publish its result.
		$state['next'] = time() + max( 12, $state['interval'] );
		self::update( $row, $state );
		$tokens = self::upstream( 'token', array( 'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code', 'device_code' => $state['device'], 'code_verifier' => $state['verifier'] ) );
		if ( isset( $tokens['id_token'] ) ) {
			$claims = self::claims( $tokens['id_token'] );
			$state = array( 'claims' => $claims, 'page' => $state['page'] );
			self::update( $row, $state ); self::approved( $claims );
		}
		$error = $tokens['error'] ?? '';
		if ( ! in_array( $error, array( 'authorization_pending', 'slow_down', 'temporarily_unavailable' ), true ) ) {
			$wpdb->delete( $table, array( 'id' => $id ) ); self::stop( 'Sign-in was declined or expired. Start again.' );
		}
		if ( 'authorization_pending' !== $error ) { $state['interval'] += 5; }
		$state['next'] = time() + $state['interval']; self::update( $row, $state );
		wp_send_json( array( 'wait' => $state['interval'] ) );
	}

	private static function poll_app( $row, array $state ): void {
		if ( $state['next'] > time() ) { wp_send_json( array( 'wait' => $state['next'] - time() ) ); }
		$state['next'] = time() + 10;
		self::update( $row, $state );
		$result = self::app_request( 'collect', $row->id );
		if ( in_array( $result['status'] ?? '', array( 'declined', 'expired' ), true ) ) {
			self::stop( 'Sign-in was declined or expired. Start again.' );
		}
		if ( ( $result['status'] ?? '' ) === 'approved' ) {
			$c = $result['claims'] ?? array();
			if ( ( $c['iss'] ?? '' ) !== FORUS_Identity::issuer() || empty( $c['sub'] ) ||
				( $c['exp'] ?? 0 ) <= time() || true !== ( $c['email_verified'] ?? false ) || ! is_email( $c['email'] ?? '' ) ) {
				self::stop( 'FORUS could not verify this account.' );
			}
			$state['claims'] = $c;
			self::update( $row, $state );
			self::approved( $c );
		}
		$state['next'] = time() + 2;
		self::update( $row, $state );
		wp_send_json( array( 'wait' => 2 ) );
	}

	private static function update( $row, array $state ): void {
		global $wpdb;
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}forus_device_login SET payload=%s, revision=revision+1 WHERE id=%s AND revision=%d AND expires>%d",
			self::pack( $state ), $row->id, $row->revision, time() ) );
		if ( 1 !== $changed ) { self::stop(); }
		++$row->revision;
	}
	private static function claims( string $jwt ): array {
		$issuer = FORUS_Identity::issuer();
		$validator = new OpenID_Connect_Generic_JWT_Validator( $issuer . '/protocol/openid-connect/certs', FORUS_WP_CLIENT_ID,
			$issuer, 3600, FORUS_Identity::internal_issuer(), new OpenID_Connect_Generic_Option_Logger( null, false ) );
		$c = $validator->validate_id_token( $jwt );
		if ( is_wp_error( $c ) || ( $c['iss'] ?? '' ) !== $issuer || ! in_array( FORUS_WP_CLIENT_ID, (array) ( $c['aud'] ?? array() ), true ) ||
			( ( isset( $c['azp'] ) || count( (array) $c['aud'] ) > 1 ) && ( $c['azp'] ?? '' ) !== FORUS_WP_CLIENT_ID ) ||
			( defined( 'FORUS_WP_REQUIRED_ACR' ) && ( $c['acr'] ?? '' ) !== FORUS_WP_REQUIRED_ACR ) ||
			empty( $c['sub'] ) || ( $c['exp'] ?? 0 ) <= time() || true !== ( $c['email_verified'] ?? false ) || ! is_email( $c['email'] ?? '' ) ) {
			self::stop( 'FORUS could not verify this account.' );
		}
		return array_intersect_key( $c, array_flip( array( 'iss', 'sub', 'email', 'email_verified', 'name', 'preferred_username', 'given_name', 'family_name', 'exp' ) ) );
	}
	private static function approved( array $claims ): void {
		list( $name, $domain ) = explode( '@', $claims['email'], 2 );
		wp_send_json( array( 'account' => substr( $name, 0, 1 ) . '•••@' . $domain ) );
	}
	private static function finish( array $state ): void {
		$c = $state['claims'];
		if ( $c['exp'] <= time() ) { self::stop(); }
		$wrapper = OpenID_Connect_Generic::instance()->client_wrapper;
		$user = $wrapper->get_user_by_identity( $c['sub'] );
		if ( ! $user && FORUS_Identity::can_create() && ! email_exists( $c['email'] ) ) {
			$user = $wrapper->create_new_user( $c['sub'], $c );
		}
		if ( is_wp_error( $wrapper->validate_user( $user ) ) || ! is_user_member_of_blog( $user->ID ) ||
			array_diff( $user->roles, array( 'customer', 'subscriber' ) ) || ! $user->roles ) {
			self::stop( 'This account cannot use shopper QR sign-in. Use your normal sign-in method.' );
		}
		self::cookie( bin2hex( random_bytes( 32 ) ) );
		// The device grant has finished. A shopper session only needs the verified local user.
		// Do not replace the OIDC token records used by another browser's password session.
		wp_set_auth_cookie( $user->ID, false, true );
		do_action( 'wp_login', $user->user_login, $user );
		do_action( 'openid-connect-generic-user-logged-in', $user );
		wp_send_json( array( 'location' => self::return_url( $state['page'] ) ) );
	}
}

register_activation_hook( __DIR__ . '/forus-identity.php', array( 'FORUS_Device_Signin', 'install' ) );
add_action( 'wp_enqueue_scripts', static function () {
	if ( FORUS_Identity::qr_enabled() && ! is_user_logged_in() ) {
		wp_enqueue_style( 'forus-shop-signin', plugins_url( 'device-signin.css', __FILE__ ), array(), '0.2.0' );
	}
} );
add_action( 'admin_init', static function () {
	if ( FORUS_Identity::qr_enabled() && ! get_option( 'forus_device_schema' ) && current_user_can( 'manage_options' ) ) {
		FORUS_Device_Signin::install();
	}
} );
register_deactivation_hook( __DIR__ . '/forus-identity.php', static function () { wp_clear_scheduled_hook( 'forus_device_cleanup' ); } );
add_action( 'forus_device_cleanup', array( 'FORUS_Device_Signin', 'cleanup' ) );
add_action( 'template_redirect', array( 'FORUS_Device_Signin', 'route' ), 1 );
add_action( 'woocommerce_before_checkout_form', static function () {
	if ( FORUS_Identity::qr_enabled() && ! is_user_logged_in() ) { echo FORUS_Device_Signin::panel(); }
} );
add_filter( 'render_block_woocommerce/checkout', static function ( $content ) {
	return FORUS_Identity::qr_enabled() && ! is_user_logged_in() ? FORUS_Device_Signin::panel() . $content : $content;
} );
add_action( 'woocommerce_before_customer_login_form', static function () {
	if ( FORUS_Identity::qr_enabled() && ! is_user_logged_in() ) { echo FORUS_Device_Signin::panel(); }
} );

