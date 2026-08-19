<?php
/**
 * Site hardening. Each measure is an opt-in setting that closes a well-known
 * WordPress information-disclosure or attack surface at runtime.
 *
 * These are configuration changes rather than per-request verdicts, so they are
 * deliberately independent of monitor-only mode: turning one on takes effect
 * immediately even while the firewall is still only observing traffic.
 *
 * Decision logic lives in pure static helpers so it can be unit-tested without
 * a WordPress runtime.
 *
 * @package SecureTraffic_Dashboard
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hardening measures.
 */
class STD_Hardening {

	/**
	 * Response headers this module adds when the security-headers measure is on.
	 *
	 * @return array Header name => value.
	 */
	public static function headers() {
		return array(
			'X-Frame-Options'        => 'SAMEORIGIN',
			'X-Content-Type-Options' => 'nosniff',
			'Referrer-Policy'        => 'strict-origin-when-cross-origin',
		);
	}

	/**
	 * Register only the hooks for the measures that are switched on.
	 *
	 * @return void
	 */
	public function hooks() {
		$s = STD_Settings::get_settings();

		if ( ! empty( $s['harden_disable_xmlrpc'] ) ) {
			add_filter( 'xmlrpc_enabled', '__return_false' );
			add_filter( 'pings_open', '__return_false', 20 );
			add_filter( 'wp_headers', array( __CLASS__, 'remove_pingback_header' ) );
		}

		if ( ! empty( $s['harden_block_enumeration'] ) ) {
			add_action( 'template_redirect', array( __CLASS__, 'block_enumeration' ), 0 );
			add_filter( 'redirect_canonical', array( __CLASS__, 'cancel_author_canonical' ) );
			add_filter( 'rest_endpoints', array( __CLASS__, 'hide_rest_users' ) );
		}

		if ( ! empty( $s['harden_hide_version'] ) ) {
			add_filter( 'the_generator', '__return_empty_string' );
			add_filter( 'style_loader_src', array( __CLASS__, 'strip_core_version' ) );
			add_filter( 'script_loader_src', array( __CLASS__, 'strip_core_version' ) );
		}

		if ( ! empty( $s['harden_security_headers'] ) ) {
			add_action( 'send_headers', array( __CLASS__, 'send_security_headers' ) );
			add_action( 'admin_init', array( __CLASS__, 'send_security_headers' ), 1 );
			add_action( 'login_init', array( __CLASS__, 'send_security_headers' ) );
		}

		if ( ! empty( $s['harden_disable_file_edit'] ) ) {
			self::disable_file_edit();
		}

		if ( ! empty( $s['harden_generic_login_error'] ) ) {
			add_filter( 'login_errors', array( __CLASS__, 'generic_login_error' ) );
		}

		if ( ! empty( $s['harden_disable_app_passwords'] ) ) {
			add_filter( 'wp_is_application_passwords_available', '__return_false' );
		}
	}

	/**
	 * Define DISALLOW_FILE_EDIT unless the site already set it either way.
	 *
	 * An explicit definition in wp-config.php always wins; we never override it.
	 *
	 * @return void
	 */
	public static function disable_file_edit() {
		if ( ! defined( 'DISALLOW_FILE_EDIT' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress core constant; setting it is the documented way to disable the editors.
			define( 'DISALLOW_FILE_EDIT', true );
		}
	}

	/**
	 * Drop the X-Pingback header advertising xmlrpc.php.
	 *
	 * @param array $headers Response headers.
	 * @return array
	 */
	public static function remove_pingback_header( $headers ) {
		if ( ! is_array( $headers ) ) {
			return $headers;
		}

		foreach ( array_keys( $headers ) as $name ) {
			if ( 'x-pingback' === strtolower( (string) $name ) ) {
				unset( $headers[ $name ] );
			}
		}

		return $headers;
	}

	/**
	 * Does this query string look like an author-ID enumeration probe?
	 *
	 * Scanners request /?author=1 and read the username out of the redirect to
	 * the author archive. Matching on the raw query string catches the probe
	 * before WordPress resolves it to an author.
	 *
	 * @param string $query_string Raw request query string.
	 * @return bool
	 */
	public static function is_enumeration_request( $query_string ) {
		return (bool) preg_match( '/(^|&)author=\d/', (string) $query_string );
	}

	/**
	 * Send author-ID probes from logged-out visitors back to the home page.
	 *
	 * @return void
	 */
	public static function block_enumeration() {
		if ( is_user_logged_in() ) {
			return;
		}

		// Read-only inspection of the request line; no state is changed here.
		$query = isset( $_SERVER['QUERY_STRING'] ) ? sanitize_text_field( wp_unslash( $_SERVER['QUERY_STRING'] ) ) : '';

		if ( self::is_enumeration_request( $query ) ) {
			wp_safe_redirect( home_url( '/' ), 301 );
			exit;
		}
	}

	/**
	 * Stop the canonical redirect from resolving an author ID to /author/name/.
	 *
	 * @param string|false $redirect_url Proposed redirect target.
	 * @return string|false
	 */
	public static function cancel_author_canonical( $redirect_url ) {
		if ( is_user_logged_in() ) {
			return $redirect_url;
		}

		// Read-only inspection of the request line; no state is changed here.
		$query = isset( $_SERVER['QUERY_STRING'] ) ? sanitize_text_field( wp_unslash( $_SERVER['QUERY_STRING'] ) ) : '';

		return self::is_enumeration_request( $query ) ? false : $redirect_url;
	}

	/**
	 * Hide the REST users collection from logged-out requests.
	 *
	 * Only the two user routes are removed rather than rejecting anonymous REST
	 * wholesale, which would break the block editor, oEmbed and contact forms.
	 *
	 * @param array $endpoints REST route map.
	 * @return array
	 */
	public static function hide_rest_users( $endpoints ) {
		if ( is_user_logged_in() || ! is_array( $endpoints ) ) {
			return $endpoints;
		}

		unset( $endpoints['/wp/v2/users'] );
		unset( $endpoints['/wp/v2/users/(?P<id>[\d]+)'] );

		return $endpoints;
	}

	/**
	 * Remove the version query argument when it leaks the WordPress version.
	 *
	 * Plugin and theme asset versions are left alone so cache-busting keeps
	 * working; only an exact match on the core version is stripped.
	 *
	 * @param string $src     Asset URL.
	 * @param string $version WordPress core version.
	 * @return string
	 */
	public static function strip_version_query_arg( $src, $version ) {
		$src = (string) $src;

		if ( '' === $version || false === strpos( $src, 'ver=' ) ) {
			return $src;
		}

		if ( false === strpos( $src, 'ver=' . $version ) ) {
			return $src;
		}

		return remove_query_arg( 'ver', $src );
	}

	/**
	 * Filter callback for style/script sources.
	 *
	 * @param string $src Asset URL.
	 * @return string
	 */
	public static function strip_core_version( $src ) {
		return self::strip_version_query_arg( $src, (string) get_bloginfo( 'version' ) );
	}

	/**
	 * Work out which of our headers are not already being sent.
	 *
	 * The server, a CDN or WordPress core itself may already set some of these;
	 * re-sending them risks a conflicting duplicate.
	 *
	 * @param array $already Headers already queued, as returned by headers_list().
	 * @return array Header name => value for the ones still missing.
	 */
	public static function headers_to_send( $already ) {
		$already = is_array( $already ) ? $already : array();
		$present = array();

		foreach ( $already as $line ) {
			$parts = explode( ':', (string) $line, 2 );
			if ( '' !== trim( $parts[0] ) ) {
				$present[ strtolower( trim( $parts[0] ) ) ] = true;
			}
		}

		$send = array();
		foreach ( self::headers() as $name => $value ) {
			if ( ! isset( $present[ strtolower( $name ) ] ) ) {
				$send[ $name ] = $value;
			}
		}

		return $send;
	}

	/**
	 * Emit the security headers that are not already present.
	 *
	 * @return void
	 */
	public static function send_security_headers() {
		if ( headers_sent() ) {
			return;
		}

		foreach ( self::headers_to_send( headers_list() ) as $name => $value ) {
			header( $name . ': ' . $value );
		}
	}

	/**
	 * Replace the login error with a message that does not reveal whether the
	 * username exists.
	 *
	 * Only the standard sign-in form is affected; password-reset and
	 * expired-key errors still need to explain themselves.
	 *
	 * @param string $error Original error markup.
	 * @return string
	 */
	public static function generic_login_error( $error ) {
		// Read-only check of which login screen is being rendered; this runs
		// while an error is being displayed, so there is no form to verify.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';

		if ( '' !== $action && 'login' !== $action ) {
			return $error;
		}

		return __( 'The username or password you entered is incorrect.', 'secure-traffic-dashboard' );
	}
}
