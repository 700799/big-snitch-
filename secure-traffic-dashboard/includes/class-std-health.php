<?php
/**
 * Security posture self-assessment. Evaluates the plugin configuration, the
 * hardening measures and the surrounding WordPress environment, then returns
 * prioritized, actionable recommendations shown on the Status tab.
 *
 * Items carry an id and a "fix" flag; anything fixable can be resolved with one
 * click from the dashboard via STD_Ajax::ajax_apply_fix(), which applies the
 * setting change listed in fix_map().
 *
 * @package SecureTraffic_Dashboard
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Health / posture checks.
 */
class STD_Health {

	/**
	 * Map of one-click fixes: item id => array( settings key, value to apply ).
	 *
	 * Values are not all booleans — enabling enforcement means clearing
	 * monitor_only, and the retention fix restores a concrete day count.
	 *
	 * @return array
	 */
	public static function fix_map() {
		return array(
			'enforcement'     => array( 'monitor_only', 0 ),
			'firewall'        => array( 'firewall_enabled', 1 ),
			'bruteforce'      => array( 'bruteforce_enabled', 1 ),
			'geoip'           => array( 'geoip_enabled', 1 ),
			'retention'       => array( 'retention_days', 30 ),
			'file_edit'       => array( 'harden_disable_file_edit', 1 ),
			'xmlrpc'          => array( 'harden_disable_xmlrpc', 1 ),
			'user_enum'       => array( 'harden_block_enumeration', 1 ),
			'security_header' => array( 'harden_security_headers', 1 ),
			'hide_version'    => array( 'harden_hide_version', 1 ),
			'login_errors'    => array( 'harden_generic_login_error', 1 ),
			'app_passwords'   => array( 'harden_disable_app_passwords', 1 ),
		);
	}

	/**
	 * Run all checks and return a result set with an overall score.
	 *
	 * @return array {
	 *     @type int   $score  0-100 posture score.
	 *     @type array $items  List of check results (status, label, advice, id, fix).
	 * }
	 */
	public static function checks() {
		$s = STD_Settings::get_settings();

		$items = array_merge(
			self::config_items( $s ),
			self::hardening_items( $s ),
			self::environment_items(),
			self::advisory_items()
		);

		/**
		 * Filter the list of health-check items.
		 *
		 * @param array $items    Check results.
		 * @param array $settings Current settings.
		 */
		$items = apply_filters( 'std_health_checks', $items, $s );

		$items = self::sort_items( $items );

		return array(
			'score' => self::score( $items ),
			'items' => $items,
		);
	}

	/**
	 * Checks covering the plugin's own configuration.
	 *
	 * @param array $s Settings.
	 * @return array
	 */
	private static function config_items( $s ) {
		$items = array();

		// Enforcement vs monitor-only.
		$items[] = self::item(
			empty( $s['monitor_only'] ) ? 'good' : 'warn',
			__( 'Active enforcement', 'secure-traffic-dashboard' ),
			empty( $s['monitor_only'] )
				? __( 'The firewall is actively blocking malicious requests.', 'secure-traffic-dashboard' )
				: __( 'Monitor-only mode is on — nothing is being blocked yet. Disable it in Settings once your rules are tuned.', 'secure-traffic-dashboard' ),
			'enforcement',
			! empty( $s['monitor_only'] )
		);

		// Firewall enabled.
		$items[] = self::item(
			! empty( $s['firewall_enabled'] ) ? 'good' : 'bad',
			__( 'Firewall', 'secure-traffic-dashboard' ),
			! empty( $s['firewall_enabled'] )
				? __( 'The request firewall is enabled.', 'secure-traffic-dashboard' )
				: __( 'The firewall is disabled. Enable it in Settings to evaluate incoming requests.', 'secure-traffic-dashboard' ),
			'firewall',
			empty( $s['firewall_enabled'] )
		);

		// Brute-force protection.
		$items[] = self::item(
			! empty( $s['bruteforce_enabled'] ) ? 'good' : 'warn',
			__( 'Brute-force protection', 'secure-traffic-dashboard' ),
			! empty( $s['bruteforce_enabled'] )
				? __( 'Repeated failed logins trigger a temporary lockout.', 'secure-traffic-dashboard' )
				: __( 'Brute-force protection is off. Turn it on to limit password-guessing attacks.', 'secure-traffic-dashboard' ),
			'bruteforce',
			empty( $s['bruteforce_enabled'] )
		);

		// Whitelist your own IP.
		$has_wl  = '' !== trim( (string) $s['whitelist_ips'] );
		$items[] = self::item(
			$has_wl ? 'good' : 'warn',
			__( 'Admin IP whitelist', 'secure-traffic-dashboard' ),
			$has_wl
				? __( 'At least one trusted IP is whitelisted and can never be blocked.', 'secure-traffic-dashboard' )
				: __( 'No IPs are whitelisted. Add your own IP in Settings so you cannot be locked out.', 'secure-traffic-dashboard' ),
			'whitelist'
		);

		// Geolocation source.
		$geo_ok  = ! empty( $s['geoip_enabled'] );
		$items[] = self::item(
			$geo_ok ? 'good' : 'warn',
			__( 'Geolocation', 'secure-traffic-dashboard' ),
			$geo_ok
				? __( 'Geolocation is enabled (offline headers first, optional external provider).', 'secure-traffic-dashboard' )
				: __( 'Geolocation is off, so origin country data will be missing.', 'secure-traffic-dashboard' ),
			'geoip',
			! $geo_ok
		);

		// Retention configured.
		$retention = (int) $s['retention_days'];
		$items[]   = self::item(
			$retention > 0 ? 'good' : 'warn',
			__( 'Log retention', 'secure-traffic-dashboard' ),
			$retention > 0
				/* translators: %d: number of days. */
				? sprintf( __( 'Old events are auto-purged after %d days.', 'secure-traffic-dashboard' ), $retention )
				: __( 'Retention is set to keep logs forever, which can grow the database. Consider setting a limit.', 'secure-traffic-dashboard' ),
			'retention',
			$retention <= 0
		);

		// Email alerts.
		$items[] = self::item(
			! empty( $s['alerts_enabled'] ) ? 'good' : 'info',
			__( 'Email alerts', 'secure-traffic-dashboard' ),
			! empty( $s['alerts_enabled'] )
				? __( 'You will be emailed when failed-login activity spikes.', 'secure-traffic-dashboard' )
				: __( 'Email alerts are off. Enable them to be notified of attacks in real time.', 'secure-traffic-dashboard' ),
			'alerts'
		);

		return $items;
	}

	/**
	 * Checks for the opt-in hardening measures.
	 *
	 * The three measures that close a real attack surface are weighted as
	 * warnings; the remaining ones reduce information disclosure and are
	 * reported as informational so a new install is not scored harshly.
	 *
	 * @param array $s Settings.
	 * @return array
	 */
	private static function hardening_items( $s ) {
		$items = array();

		// File editing disabled. A wp-config definition always wins, so only
		// offer the one-click fix when the constant is still undefined.
		$file_edit_off = defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT;
		$items[]       = self::item(
			$file_edit_off ? 'good' : 'warn',
			__( 'Dashboard file editing', 'secure-traffic-dashboard' ),
			$file_edit_off
				? __( 'Theme and plugin file editing is disabled in wp-admin.', 'secure-traffic-dashboard' )
				: __( 'The built-in code editors let anyone with admin access run PHP. Disable them so a stolen login cannot become a backdoor.', 'secure-traffic-dashboard' ),
			'file_edit',
			! $file_edit_off && ! defined( 'DISALLOW_FILE_EDIT' )
		);

		$xmlrpc  = ! empty( $s['harden_disable_xmlrpc'] );
		$items[] = self::item(
			$xmlrpc ? 'good' : 'warn',
			__( 'XML-RPC', 'secure-traffic-dashboard' ),
			$xmlrpc
				? __( 'XML-RPC is disabled, closing a common brute-force and pingback amplification route.', 'secure-traffic-dashboard' )
				: __( 'XML-RPC is open. It lets attackers try many passwords in a single request. Disable it unless you use Jetpack or the WordPress mobile apps.', 'secure-traffic-dashboard' ),
			'xmlrpc',
			! $xmlrpc
		);

		$enum    = ! empty( $s['harden_block_enumeration'] );
		$items[] = self::item(
			$enum ? 'good' : 'warn',
			__( 'User enumeration', 'secure-traffic-dashboard' ),
			$enum
				? __( 'Author-ID probes are redirected and the REST users list is hidden from visitors.', 'secure-traffic-dashboard' )
				: __( 'Anyone can list your usernames via /?author=1 or the REST API, which is the first half of a password attack. Block enumeration to hide them.', 'secure-traffic-dashboard' ),
			'user_enum',
			! $enum
		);

		$headers = ! empty( $s['harden_security_headers'] );
		$items[] = self::item(
			$headers ? 'good' : 'warn',
			__( 'Security headers', 'secure-traffic-dashboard' ),
			$headers
				? __( 'Clickjacking, MIME-sniffing and referrer-leak headers are sent on every response.', 'secure-traffic-dashboard' )
				: __( 'Your responses omit X-Frame-Options, X-Content-Type-Options and Referrer-Policy. Sending them mitigates clickjacking and MIME-sniffing.', 'secure-traffic-dashboard' ),
			'security_header',
			! $headers
		);

		$hide_ver = ! empty( $s['harden_hide_version'] );
		$items[]  = self::item(
			$hide_ver ? 'good' : 'info',
			__( 'Version disclosure', 'secure-traffic-dashboard' ),
			$hide_ver
				? __( 'The WordPress version is no longer advertised in your markup and asset URLs.', 'secure-traffic-dashboard' )
				: __( 'Your pages publish the exact WordPress version, which tells scanners which exploits to try. Hide it.', 'secure-traffic-dashboard' ),
			'hide_version',
			! $hide_ver
		);

		$login_err = ! empty( $s['harden_generic_login_error'] );
		$items[]   = self::item(
			$login_err ? 'good' : 'info',
			__( 'Login error messages', 'secure-traffic-dashboard' ),
			$login_err
				? __( 'Failed logins return a generic message that does not confirm whether a username exists.', 'secure-traffic-dashboard' )
				: __( 'The default login errors reveal whether a username exists, letting attackers confirm valid accounts. Use a generic message.', 'secure-traffic-dashboard' ),
			'login_errors',
			! $login_err
		);

		$app_pw  = ! empty( $s['harden_disable_app_passwords'] );
		$items[] = self::item(
			$app_pw ? 'good' : 'info',
			__( 'Application passwords', 'secure-traffic-dashboard' ),
			$app_pw
				? __( 'Application passwords are disabled, removing an alternative credential path.', 'secure-traffic-dashboard' )
				: __( 'Application passwords are enabled. If nothing on your site uses the REST API with them, disabling removes a credential path attackers can abuse.', 'secure-traffic-dashboard' ),
			'app_passwords',
			! $app_pw
		);

		return $items;
	}

	/**
	 * Checks covering the WordPress installation and server environment.
	 *
	 * @return array
	 */
	private static function environment_items() {
		$items = array();

		// HTTPS in use.
		$ssl     = is_ssl();
		$items[] = self::item(
			$ssl ? 'good' : 'warn',
			__( 'HTTPS', 'secure-traffic-dashboard' ),
			$ssl
				? __( 'The admin area is served over HTTPS.', 'secure-traffic-dashboard' )
				: __( 'This page is not using HTTPS. Serve your site over TLS to protect credentials in transit.', 'secure-traffic-dashboard' ),
			'https'
		);

		// Pending core update — the single highest-value thing most sites can do.
		$core_pending = self::core_update_pending();
		$items[]      = self::item(
			$core_pending ? 'bad' : 'good',
			__( 'WordPress core updates', 'secure-traffic-dashboard' ),
			$core_pending
				? __( 'A WordPress core update is available. Core updates routinely patch actively exploited flaws — apply it now.', 'secure-traffic-dashboard' )
				: __( 'WordPress core is up to date.', 'secure-traffic-dashboard' ),
			'core_updates'
		);

		// Pending plugin updates.
		$plugin_updates = self::pending_count( 'update_plugins' );
		$items[]        = self::item(
			$plugin_updates > 0 ? 'warn' : 'good',
			__( 'Plugin updates', 'secure-traffic-dashboard' ),
			$plugin_updates > 0
				/* translators: %d: number of plugins with an update available. */
				? sprintf( __( '%d plugin(s) have updates available. Vulnerable plugins are the most common way WordPress sites are compromised.', 'secure-traffic-dashboard' ), $plugin_updates )
				: __( 'All plugins are up to date.', 'secure-traffic-dashboard' ),
			'plugin_updates'
		);

		// Pending theme updates.
		$theme_updates = self::pending_count( 'update_themes' );
		$items[]       = self::item(
			$theme_updates > 0 ? 'warn' : 'good',
			__( 'Theme updates', 'secure-traffic-dashboard' ),
			$theme_updates > 0
				/* translators: %d: number of themes with an update available. */
				? sprintf( __( '%d theme(s) have updates available. Update them to pick up security fixes.', 'secure-traffic-dashboard' ), $theme_updates )
				: __( 'All themes are up to date.', 'secure-traffic-dashboard' ),
			'theme_updates'
		);

		// PHP version.
		$php_status = self::php_version_status( PHP_VERSION );
		$items[]    = self::item(
			$php_status,
			__( 'PHP version', 'secure-traffic-dashboard' ),
			'good' === $php_status
				/* translators: %s: PHP version string. */
				? sprintf( __( 'PHP %s is current and receiving security updates.', 'secure-traffic-dashboard' ), PHP_VERSION )
				/* translators: %s: PHP version string. */
				: sprintf( __( 'PHP %s no longer receives full security support. Ask your host to move you to PHP 8.1 or newer.', 'secure-traffic-dashboard' ), PHP_VERSION ),
			'php_version'
		);

		// Debug output.
		$debug_on     = defined( 'WP_DEBUG' ) && WP_DEBUG;
		$display_off  = defined( 'WP_DEBUG_DISPLAY' ) && ! WP_DEBUG_DISPLAY;
		$debug_status = 'good';
		$debug_advice = __( 'Debug mode is off, so errors cannot leak paths or queries to visitors.', 'secure-traffic-dashboard' );
		if ( $debug_on && $display_off ) {
			$debug_status = 'info';
			$debug_advice = __( 'Debug mode is on but display is disabled, so errors are logged rather than shown. Turn it off entirely on production.', 'secure-traffic-dashboard' );
		} elseif ( $debug_on ) {
			$debug_status = 'warn';
			$debug_advice = __( 'WP_DEBUG is on. Error output can expose file paths, queries and plugin internals to visitors. Turn it off on a live site.', 'secure-traffic-dashboard' );
		}
		$items[] = self::item( $debug_status, __( 'Debug mode', 'secure-traffic-dashboard' ), $debug_advice, 'wp_debug' );

		// Default "admin" account.
		$has_admin = function_exists( 'get_user_by' ) && get_user_by( 'login', 'admin' );
		$items[]   = self::item(
			$has_admin ? 'warn' : 'good',
			__( 'Default admin username', 'secure-traffic-dashboard' ),
			$has_admin
				? __( 'An account named "admin" exists. Attackers guess it first — create a new administrator with a different name and remove this one.', 'secure-traffic-dashboard' )
				: __( 'No account uses the predictable "admin" username.', 'secure-traffic-dashboard' ),
			'admin_username'
		);

		// Database table prefix.
		$prefix = isset( $GLOBALS['wpdb'] ) && isset( $GLOBALS['wpdb']->prefix ) ? $GLOBALS['wpdb']->prefix : '';
		if ( '' !== $prefix ) {
			$items[] = self::item(
				'wp_' === $prefix ? 'info' : 'good',
				__( 'Database table prefix', 'secure-traffic-dashboard' ),
				'wp_' === $prefix
					? __( 'Tables use the default wp_ prefix. Changing it is a minor obstacle to automated SQL injection, but only worth doing during a planned migration.', 'secure-traffic-dashboard' )
					: __( 'Tables use a non-default prefix.', 'secure-traffic-dashboard' ),
				'table_prefix'
			);
		}

		// Inactive plugins still on disk.
		$inactive = self::inactive_plugin_count();
		if ( $inactive > 0 ) {
			$items[] = self::item(
				'info',
				__( 'Inactive plugins', 'secure-traffic-dashboard' ),
				/* translators: %d: number of inactive plugins. */
				sprintf( __( '%d inactive plugin(s) are still installed. Their code stays reachable on disk and unpatched — delete what you do not use.', 'secure-traffic-dashboard' ), $inactive ),
				'inactive_plugins'
			);
		}

		return $items;
	}

	/**
	 * Standing advice that no plugin setting can satisfy on the admin's behalf.
	 *
	 * @return array
	 */
	private static function advisory_items() {
		return array(
			self::item(
				'info',
				__( 'Two-factor authentication', 'secure-traffic-dashboard' ),
				__( 'Add 2FA for every administrator. It is the single most effective defence against stolen or guessed passwords.', 'secure-traffic-dashboard' ),
				'two_factor'
			),
			self::item(
				'info',
				__( 'Strong, unique passwords', 'secure-traffic-dashboard' ),
				__( 'Use a password manager and never reuse a password across sites — credential-stuffing attacks rely on reuse.', 'secure-traffic-dashboard' ),
				'strong_passwords'
			),
			self::item(
				'info',
				__( 'Off-site backups', 'secure-traffic-dashboard' ),
				__( 'Keep tested, off-site backups. Recovery is what turns a compromise into an inconvenience.', 'secure-traffic-dashboard' ),
				'offsite_backups'
			),
			self::item(
				'info',
				__( 'Edge WAF / CDN', 'secure-traffic-dashboard' ),
				__( 'Put a CDN or WAF in front of the site so volumetric attacks are absorbed before they reach PHP.', 'secure-traffic-dashboard' ),
				'waf_cdn'
			),
		);
	}

	/**
	 * Rate a PHP version against the branches still receiving security support.
	 *
	 * @param string $version PHP version string.
	 * @return string good|warn|bad
	 */
	public static function php_version_status( $version ) {
		if ( version_compare( $version, '7.4', '<' ) ) {
			return 'bad';
		}

		if ( version_compare( $version, '8.1', '<' ) ) {
			return 'warn';
		}

		return 'good';
	}

	/**
	 * Is a WordPress core upgrade being offered?
	 *
	 * @return bool
	 */
	private static function core_update_pending() {
		if ( ! function_exists( 'get_site_transient' ) ) {
			return false;
		}

		$core = get_site_transient( 'update_core' );

		if ( ! is_object( $core ) || empty( $core->updates ) || ! is_array( $core->updates ) ) {
			return false;
		}

		foreach ( $core->updates as $offer ) {
			if ( isset( $offer->response ) && 'upgrade' === $offer->response ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Count pending updates held in one of the core update transients.
	 *
	 * @param string $transient update_plugins or update_themes.
	 * @return int
	 */
	private static function pending_count( $transient ) {
		if ( ! function_exists( 'get_site_transient' ) ) {
			return 0;
		}

		$data = get_site_transient( $transient );

		if ( ! is_object( $data ) || empty( $data->response ) || ! is_array( $data->response ) ) {
			return 0;
		}

		return count( $data->response );
	}

	/**
	 * Count installed-but-inactive plugins. Returns 0 when the plugin API is
	 * unavailable (front-end or test context).
	 *
	 * @return int
	 */
	private static function inactive_plugin_count() {
		if ( ! function_exists( 'get_plugins' ) ) {
			if ( ! defined( 'ABSPATH' ) || ! file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
				return 0;
			}
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$all    = get_plugins();
		$active = (array) get_option( 'active_plugins', array() );

		return max( 0, count( $all ) - count( $active ) );
	}

	/**
	 * Order items so the things worth acting on appear first.
	 *
	 * usort is not stable on PHP 7.2, so the original index is used as a
	 * tie-breaker to keep the order within a severity band predictable.
	 *
	 * @param array $items Check results.
	 * @return array
	 */
	private static function sort_items( $items ) {
		$ranks   = array(
			'bad'  => 0,
			'warn' => 1,
			'info' => 2,
			'good' => 3,
		);
		$indexed = array();
		$i       = 0;

		foreach ( $items as $item ) {
			$status    = isset( $item['status'] ) ? $item['status'] : 'info';
			$rank      = isset( $ranks[ $status ] ) ? $ranks[ $status ] : 2;
			$indexed[] = array( $rank, $i, $item );
			++$i;
		}

		usort(
			$indexed,
			function ( $a, $b ) {
				if ( $a[0] === $b[0] ) {
					return $a[1] < $b[1] ? -1 : 1;
				}
				return $a[0] < $b[0] ? -1 : 1;
			}
		);

		$sorted = array();
		foreach ( $indexed as $entry ) {
			$sorted[] = $entry[2];
		}

		return $sorted;
	}

	/**
	 * Reduce the check results to a 0-100 score.
	 *
	 * Informational items — and anything with an unrecognised status added by a
	 * filter — are neutral and excluded from the average.
	 *
	 * @param array $items Check results.
	 * @return int
	 */
	private static function score( $items ) {
		$weights = array(
			'good' => 1,
			'warn' => 0.5,
			'bad'  => 0,
		);
		$total   = 0;
		$count   = 0;

		foreach ( $items as $it ) {
			$status = isset( $it['status'] ) ? $it['status'] : '';
			if ( ! isset( $weights[ $status ] ) ) {
				continue;
			}
			$total += $weights[ $status ];
			++$count;
		}

		return $count > 0 ? (int) round( ( $total / $count ) * 100 ) : 100;
	}

	/**
	 * Build a single check item.
	 *
	 * @param string $status good|warn|bad|info.
	 * @param string $label  Short label.
	 * @param string $advice Description / advice.
	 * @param string $id     Stable identifier, used to match one-click fixes.
	 * @param bool   $fix    Whether this item can be resolved from the dashboard.
	 * @return array
	 */
	private static function item( $status, $label, $advice, $id = '', $fix = false ) {
		$fixable = self::fix_map();

		return array(
			'status' => $status,
			'label'  => $label,
			'advice' => $advice,
			'id'     => $id,
			'fix'    => $fix && isset( $fixable[ $id ] ),
		);
	}
}
