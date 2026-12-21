<?php
/**
 * Audit trail: who changed what on the site, and who signed in (or failed to), from any source.
 *
 * The activity log only knows about changes made through MCP. This keeps a second, bounded log of what happens
 * in WordPress itself: plugin / theme / core installs and updates, theme switches, plugin activation and removal,
 * user accounts created, changed, promoted or deleted, a few critical options (siteurl, home, admin_email,
 * users_can_register, default_role), and every sign-in and failed sign-in. Each row has the UTC time, the event,
 * the user, the IP address, the object and the result.
 *
 * Rules this class follows:
 * - Never stored or returned: passwords, hashes, tokens, request bodies, wp-config.php content, API keys.
 * - Writing a row can never break a request or a sign-in: every hook is wrapped and errors are swallowed.
 * - IP addresses and user-agents are personal data. They are only returned by tools that need manage_options.
 *   Recording the IP can be switched off (MCP Tools -> Security), or filtered with `wpmcp_audit_ip`.
 * - REMOTE_ADDR is trusted by default. Behind a proxy or CDN, list its addresses as trusted proxies and the
 *   right-most address of X-Forwarded-For that is not a trusted proxy is used instead.
 * - Bounded: rows older than the retention time (default 90 days) are removed daily, but the newest 5000 rows
 *   of each kind are always kept, and a hard cap protects the database.
 *
 * Own table: {prefix}wpmcp_audit (created with dbDelta, dropped on uninstall).
 *
 * @package WPMCPTools
 */

defined( 'ABSPATH' ) || exit;

final class WPMCP_Audit {

	const DB_VERSION = '1';
	const OPT_DB     = 'wpmcp_audit_db';
	const OPT_CFG    = 'wpmcp_audit_cfg';
	const CRON       = 'wpmcp_audit_prune';
	const CATEGORIES = array( 'wp', 'login' );

	/** Options whose changes are worth a row. The permalink and front-page options are what a broken rewrite starts with. */
	const WATCHED_OPTIONS = array( 'siteurl', 'home', 'admin_email', 'users_can_register', 'default_role', 'permalink_structure', 'category_base', 'tag_base', 'page_on_front', 'show_on_front' );

	/** Options that belong to "Save Permalinks". */
	const PERMALINK_OPTIONS = array( 'permalink_structure', 'category_base', 'tag_base' );

	/** When each newer log feature started recording (feature => Unix time). */
	const OPT_SINCE = 'wpmcp_trace_since';

	/** @var bool|null Table known to exist. */
	private static $ready = null;

	/** @var bool A "Save Permalinks" request was seen. */
	private static $perm_saved = false;

	/** @var string[] Permalink options that really changed during this request. */
	private static $perm_changed = array();

	/** @var int Hard flushes seen in this request (bounded). */
	private static $flush_n = 0;

	/* ------------------------------------------------------------------ */
	/* Setup                                                               */
	/* ------------------------------------------------------------------ */

	public static function init(): void {
		self::maybe_install();
		add_action( self::CRON, array( __CLASS__, 'prune' ) );
		add_action( 'init', array( __CLASS__, 'sync_schedule' ) );
		if ( is_admin() ) {
			add_action( 'admin_post_wpmcp_audit', array( __CLASS__, 'handle' ) );
		}

		// Changes from any source.
		add_action( 'upgrader_process_complete', array( __CLASS__, 'on_upgrader' ), 10, 2 );
		add_action( 'switch_theme', array( __CLASS__, 'on_switch_theme' ), 10, 3 );
		add_action( 'activated_plugin', array( __CLASS__, 'on_plugin_activated' ), 10, 1 );
		add_action( 'deactivated_plugin', array( __CLASS__, 'on_plugin_deactivated' ), 10, 1 );
		add_action( 'deleted_plugin', array( __CLASS__, 'on_plugin_deleted' ), 10, 2 );
		add_action( 'deleted_theme', array( __CLASS__, 'on_theme_deleted' ), 10, 2 );
		add_action( 'user_register', array( __CLASS__, 'on_user_register' ), 10, 1 );
		add_action( 'profile_update', array( __CLASS__, 'on_profile_update' ), 10, 2 );
		add_action( 'set_user_role', array( __CLASS__, 'on_set_role' ), 10, 3 );
		add_action( 'add_user_role', array( __CLASS__, 'on_add_role' ), 10, 2 );
		add_action( 'delete_user', array( __CLASS__, 'on_delete_user' ), 10, 3 );
		add_action( 'updated_option', array( __CLASS__, 'on_option' ), 10, 3 );
		add_action( 'admin_init', array( __CLASS__, 'on_admin_init' ), 1 );
		add_filter( 'flush_rewrite_rules_hard', array( __CLASS__, 'on_flush_hard' ), 10, 1 );
		self::mark_since( 'permalink_audit' );

		// Sign-ins.
		add_action( 'wp_login', array( __CLASS__, 'on_login' ), 10, 2 );
		add_action( 'wp_login_failed', array( __CLASS__, 'on_login_failed' ), 10, 2 );
		add_action( 'application_password_failed_authentication', array( __CLASS__, 'on_app_password_failed' ), 10, 1 );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'wpmcp_audit';
	}

	/** Create or upgrade the table when the stored schema version is older. */
	public static function maybe_install(): void {
		try {
			if ( get_option( self::OPT_DB ) === self::DB_VERSION ) {
				self::$ready = true;
				return;
			}
			global $wpdb;
			if ( ! function_exists( 'dbDelta' ) ) {
				require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			}
			$table   = self::table();
			$charset = $wpdb->get_charset_collate();
			dbDelta(
				"CREATE TABLE {$table} (
					id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
					t int(10) unsigned NOT NULL,
					cat varchar(10) NOT NULL,
					kind varchar(40) NOT NULL,
					user_id bigint(20) unsigned NOT NULL DEFAULT 0,
					user_login varchar(60) NOT NULL DEFAULT '',
					ip varchar(45) NOT NULL DEFAULT '',
					ua varchar(120) NOT NULL DEFAULT '',
					object varchar(191) NOT NULL DEFAULT '',
					detail varchar(255) NOT NULL DEFAULT '',
					result varchar(20) NOT NULL DEFAULT 'ok',
					PRIMARY KEY  (id),
					KEY cat_t (cat,t),
					KEY kind_t (kind,t),
					KEY user_id (user_id)
				) {$charset};"
			);
			update_option( self::OPT_DB, self::DB_VERSION, true );
			if ( ! get_option( 'wpmcp_audit_since' ) ) {
				update_option( 'wpmcp_audit_since', time(), false ); // Sign-ins from before this are only in the older admin log.
			}
			self::$ready = true;
		} catch ( \Throwable $e ) {
			self::$ready = false;
		}
	}

	private static function ready(): bool {
		if ( null === self::$ready ) {
			self::$ready = ( get_option( self::OPT_DB ) === self::DB_VERSION );
		}
		return (bool) self::$ready;
	}

	/** Drop the table and its options (uninstall). */
	public static function uninstall(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . self::table() . '`' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
		delete_option( self::OPT_DB );
		delete_option( self::OPT_CFG );
		delete_option( 'wpmcp_audit_since' );
	}

	/* ------------------------------------------------------------------ */
	/* Settings                                                            */
	/* ------------------------------------------------------------------ */

	private static function clamp( $v, int $min, int $max ): int {
		return max( $min, min( $max, (int) $v ) );
	}

	/**
	 * @return array{enabled:int,retention_days:int,keep_rows:int,max_rows:int,record_ip:int,trusted_proxies:string}
	 */
	public static function config(): array {
		$c = get_option( self::OPT_CFG, array() );
		$c = is_array( $c ) ? $c : array();
		$cfg = array(
			'enabled'         => array_key_exists( 'enabled', $c ) ? (int) (bool) $c['enabled'] : 1,
			'retention_days'  => self::clamp( $c['retention_days'] ?? 90, 1, 3650 ),
			'keep_rows'       => self::clamp( $c['keep_rows'] ?? 5000, 100, 1000000 ),
			'max_rows'        => self::clamp( $c['max_rows'] ?? 100000, 1000, 5000000 ),
			'record_ip'       => array_key_exists( 'record_ip', $c ) ? (int) (bool) $c['record_ip'] : 1,
			'trusted_proxies' => isset( $c['trusted_proxies'] ) && is_string( $c['trusted_proxies'] ) ? $c['trusted_proxies'] : '',
		);
		/**
		 * Filter the audit settings, e.g. add_filter( 'wpmcp_audit_config', fn( $c ) => $c + [ 'retention_days' => 365 ] ).
		 */
		$cfg = apply_filters( 'wpmcp_audit_config', $cfg );
		if ( ! is_array( $cfg ) ) {
			return self::config_defaults();
		}
		$cfg['retention_days'] = self::clamp( $cfg['retention_days'] ?? 90, 1, 3650 );
		$cfg['keep_rows']      = self::clamp( $cfg['keep_rows'] ?? 5000, 100, 1000000 );
		$cfg['max_rows']       = max( $cfg['keep_rows'], self::clamp( $cfg['max_rows'] ?? 100000, 1000, 5000000 ) );
		return $cfg;
	}

	private static function config_defaults(): array {
		return array( 'enabled' => 1, 'retention_days' => 90, 'keep_rows' => 5000, 'max_rows' => 100000, 'record_ip' => 1, 'trusted_proxies' => '' );
	}

	/** Save settings from the admin form. */
	public static function save_config( array $in ): void {
		$trusted = array();
		foreach ( self::parse_cidrs( (string) ( $in['trusted_proxies'] ?? '' ) ) as $c ) {
			$trusted[] = $c[2];
		}
		update_option(
			self::OPT_CFG,
			array(
				'enabled'         => empty( $in['enabled'] ) ? 0 : 1,
				'retention_days'  => self::clamp( $in['retention_days'] ?? 90, 1, 3650 ),
				'keep_rows'       => self::clamp( $in['keep_rows'] ?? 5000, 100, 1000000 ),
				'max_rows'        => self::clamp( $in['max_rows'] ?? 100000, 1000, 5000000 ),
				'record_ip'       => empty( $in['record_ip'] ) ? 0 : 1,
				'trusted_proxies' => implode( ', ', $trusted ),
			),
			false
		);
	}

	public static function sync_schedule(): void {
		try {
			if ( ! wp_next_scheduled( self::CRON ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Client address                                                      */
	/* ------------------------------------------------------------------ */

	/** A valid IP address in canonical form, or ''. */
	public static function valid_ip( $raw ): string {
		$raw = trim( (string) $raw );
		if ( '' === $raw || strlen( $raw ) > 45 || false === filter_var( $raw, FILTER_VALIDATE_IP ) ) {
			return '';
		}
		$bin = @inet_pton( $raw ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return false === $bin ? '' : (string) inet_ntop( $bin );
	}

	/**
	 * Trusted proxy list -> [ binary network, prefix bits, text ].
	 *
	 * @return array<int,array{0:string,1:int,2:string}>
	 */
	public static function parse_cidrs( string $raw ): array {
		$out = array();
		foreach ( preg_split( '/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY ) as $item ) {
			$parts = explode( '/', $item, 2 );
			$ip    = self::valid_ip( $parts[0] );
			if ( '' === $ip ) {
				continue;
			}
			$bin  = (string) inet_pton( $ip );
			$max  = 8 * strlen( $bin );
			$bits = isset( $parts[1] ) && ctype_digit( $parts[1] ) ? min( $max, (int) $parts[1] ) : $max;
			$out[] = array( $bin, $bits, $ip . ( $bits < $max ? '/' . $bits : '' ) );
		}
		return $out;
	}

	/** @param array<int,array{0:string,1:int,2:string}> $cidrs */
	public static function in_cidrs( string $ip, array $cidrs ): bool {
		$bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $bin ) {
			return false;
		}
		foreach ( $cidrs as $c ) {
			if ( strlen( $c[0] ) !== strlen( $bin ) ) {
				continue;
			}
			$full = intdiv( $c[1], 8 );
			$rem  = $c[1] % 8;
			if ( $full && substr( $bin, 0, $full ) !== substr( $c[0], 0, $full ) ) {
				continue;
			}
			if ( $rem ) {
				$mask = ( 0xFF << ( 8 - $rem ) ) & 0xFF;
				if ( ( ord( $bin[ $full ] ) & $mask ) !== ( ord( $c[0][ $full ] ) & $mask ) ) {
					continue;
				}
			}
			return true;
		}
		return false;
	}

	/**
	 * The client address: REMOTE_ADDR, or, when that is a trusted proxy, the right-most X-Forwarded-For address
	 * that is not a trusted proxy. '' when recording the IP is switched off.
	 *
	 * @param array<string,mixed>|null $server Defaults to $_SERVER.
	 * @param array<string,mixed>|null $cfg    Defaults to config().
	 */
	public static function client_ip( ?array $server = null, ?array $cfg = null ): string {
		$server = $server ?? $_SERVER; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$cfg    = $cfg ?? self::config();
		if ( empty( $cfg['record_ip'] ) ) {
			return '';
		}
		$ip = self::valid_ip( $server['REMOTE_ADDR'] ?? '' );
		if ( '' === $ip ) {
			return '';
		}
		$trusted = self::parse_cidrs( (string) ( $cfg['trusted_proxies'] ?? '' ) );
		if ( $trusted && self::in_cidrs( $ip, $trusted ) ) {
			$hops = array_reverse( explode( ',', (string) ( $server['HTTP_X_FORWARDED_FOR'] ?? '' ) ) );
			foreach ( $hops as $hop ) {
				$hop = self::valid_ip( $hop );
				if ( '' !== $hop && ! self::in_cidrs( $hop, $trusted ) ) {
					$ip = $hop;
					break;
				}
			}
		}
		$filtered = apply_filters( 'wpmcp_audit_ip', $ip );
		return is_string( $filtered ) ? self::valid_ip( $filtered ) : $ip;
	}

	/** User-agent: printable ASCII only, 120 characters at most. */
	public static function user_agent(): string {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : ''; // phpcs:ignore WordPress.Security
		return substr( (string) preg_replace( '/[^\x20-\x7E]/', '', $ua ), 0, 120 );
	}

	/** "john.doe@example.com" -> "j***@e***.com". */
	public static function mask_email( string $email ): string {
		$at = strrpos( $email, '@' );
		if ( false === $at || 0 === $at ) {
			return '***';
		}
		$local  = substr( $email, 0, $at );
		$domain = substr( $email, $at + 1 );
		$dot    = strrpos( $domain, '.' );
		$host   = false === $dot ? $domain : substr( $domain, 0, $dot );
		$tld    = false === $dot ? '' : substr( $domain, $dot );
		return substr( $local, 0, 1 ) . '***@' . substr( $host, 0, 1 ) . '***' . $tld;
	}

	/* ------------------------------------------------------------------ */
	/* Writing                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Add one row. Never throws, never blocks: a failure here must not break the request.
	 *
	 * @param array<string,mixed> $f user_id, user_login, object, detail, result, ua.
	 */
	public static function record( string $cat, string $kind, array $f = array() ): void {
		try {
			if ( ! self::ready() || ! in_array( $cat, self::CATEGORIES, true ) || empty( self::config()['enabled'] ) ) {
				return;
			}
			global $wpdb;
			$user_id = array_key_exists( 'user_id', $f ) ? (int) $f['user_id'] : (int) get_current_user_id();
			$login   = isset( $f['user_login'] ) ? (string) $f['user_login'] : '';
			if ( '' === $login && $user_id > 0 ) {
				$u     = get_userdata( $user_id );
				$login = $u ? (string) $u->user_login : '';
			}
			$row = array(
				't'          => time(),
				'cat'        => $cat,
				'kind'       => substr( $kind, 0, 40 ),
				'user_id'    => max( 0, $user_id ),
				'user_login' => substr( self::clean( $login ), 0, 60 ),
				'ip'         => self::client_ip(),
				'ua'         => substr( self::clean( (string) ( $f['ua'] ?? '' ) ), 0, 120 ),
				'object'     => substr( self::clean( (string) ( $f['object'] ?? '' ) ), 0, 191 ),
				'detail'     => substr( self::clean( (string) ( $f['detail'] ?? '' ) ), 0, 255 ),
				'result'     => substr( self::clean( (string) ( $f['result'] ?? 'ok' ) ), 0, 20 ),
			);
			$prev = $wpdb->suppress_errors( true );
			$wpdb->insert( self::table(), $row, array( '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->suppress_errors( $prev );
		} catch ( \Throwable $e ) {
			unset( $e ); // A broken log must never break the site.
		}
	}

	/** Printable text only (no control characters), so a row cannot carry line breaks or markup tricks. */
	private static function clean( string $s ): string {
		return trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $s ) );
	}

	/** Run a hook handler so that nothing it does can escape. */
	private static function safe( callable $fn ): void {
		try {
			$fn();
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Hooks: changes                                                      */
	/* ------------------------------------------------------------------ */

	/** @param \WP_Upgrader $upgrader Upgrader. @param array<string,mixed> $extra Hook extra. */
	public static function on_upgrader( $upgrader, $extra = array() ): void {
		self::safe(
			static function () use ( $upgrader, $extra ) {
				$type   = (string) ( $extra['type'] ?? '' );
				$action = (string) ( $extra['action'] ?? '' );
				if ( ! in_array( $action, array( 'install', 'update' ), true ) || ! in_array( $type, array( 'plugin', 'theme', 'core' ), true ) ) {
					return;
				}
				$done   = 'install' === $action ? 'installed' : 'updated';
				$result = ( is_object( $upgrader ) && isset( $upgrader->skin->result ) && is_wp_error( $upgrader->skin->result ) ) ? 'error' : 'ok';
				if ( 'core' === $type ) {
					self::record( 'wp', 'core_updated', array( 'object' => 'wordpress', 'detail' => 'version ' . get_bloginfo( 'version' ), 'result' => $result ) );
					return;
				}
				$items = array();
				if ( 'update' === $action ) {
					$items = 'plugin' === $type ? (array) ( $extra['plugins'] ?? array() ) : (array) ( $extra['themes'] ?? array() );
					if ( ! $items && ! empty( $extra['plugin'] ) ) {
						$items = array( $extra['plugin'] );
					}
					if ( ! $items && ! empty( $extra['theme'] ) ) {
						$items = array( $extra['theme'] );
					}
				} elseif ( is_object( $upgrader ) ) {
					if ( 'plugin' === $type && method_exists( $upgrader, 'plugin_info' ) && $upgrader->plugin_info() ) {
						$items = array( $upgrader->plugin_info() );
					} elseif ( 'theme' === $type && method_exists( $upgrader, 'theme_info' ) ) {
						$info  = $upgrader->theme_info();
						$items = $info && method_exists( $info, 'get_stylesheet' ) ? array( $info->get_stylesheet() ) : array();
					}
				}
				foreach ( array_slice( $items, 0, 30 ) as $item ) {
					$item = (string) $item;
					self::record(
						'wp',
						$type . '_' . $done,
						array(
							'object' => 'plugin' === $type ? self::plugin_slug( $item ) : $item,
							'detail' => self::version_of( $type, $item ),
							'result' => $result,
						)
					);
				}
			}
		);
	}

	/** "akismet/akismet.php" -> "akismet". */
	private static function plugin_slug( string $file ): string {
		$d = dirname( $file );
		return '.' === $d ? basename( $file, '.php' ) : $d;
	}

	/** "version 1.2.3" for a plugin file or theme slug, or ''. */
	private static function version_of( string $type, string $item ): string {
		try {
			if ( 'plugin' === $type ) {
				if ( ! function_exists( 'get_plugin_data' ) && is_readable( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				if ( ! function_exists( 'get_plugin_data' ) ) {
					return '';
				}
				$path = WP_PLUGIN_DIR . '/' . $item;
				if ( is_readable( $path ) ) {
					$d = get_plugin_data( $path, false, false );
					return ! empty( $d['Version'] ) ? 'version ' . $d['Version'] : '';
				}
			} else {
				$t = wp_get_theme( $item );
				if ( $t->exists() ) {
					return 'version ' . (string) $t->get( 'Version' );
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return '';
	}

	/** @param string $new_name Name. @param \WP_Theme $new_theme New. @param \WP_Theme $old_theme Old. */
	public static function on_switch_theme( $new_name = '', $new_theme = null, $old_theme = null ): void {
		self::safe(
			static function () use ( $new_name, $new_theme, $old_theme ) {
				$new = is_object( $new_theme ) && method_exists( $new_theme, 'get_stylesheet' ) ? $new_theme->get_stylesheet() : (string) $new_name;
				$old = is_object( $old_theme ) && method_exists( $old_theme, 'get_stylesheet' ) ? $old_theme->get_stylesheet() : '';
				self::record( 'wp', 'theme_switched', array( 'object' => $new, 'detail' => '' !== $old ? 'from ' . $old : '' ) );
			}
		);
	}

	public static function on_plugin_activated( $plugin = '' ): void {
		self::safe( static function () use ( $plugin ) { self::record( 'wp', 'plugin_activated', array( 'object' => self::plugin_slug( (string) $plugin ), 'detail' => (string) $plugin ) ); } );
	}

	public static function on_plugin_deactivated( $plugin = '' ): void {
		self::safe( static function () use ( $plugin ) { self::record( 'wp', 'plugin_deactivated', array( 'object' => self::plugin_slug( (string) $plugin ), 'detail' => (string) $plugin ) ); } );
	}

	public static function on_plugin_deleted( $plugin = '', $deleted = false ): void {
		self::safe( static function () use ( $plugin, $deleted ) { self::record( 'wp', 'plugin_deleted', array( 'object' => self::plugin_slug( (string) $plugin ), 'detail' => (string) $plugin, 'result' => $deleted ? 'ok' : 'failed' ) ); } );
	}

	public static function on_theme_deleted( $stylesheet = '', $deleted = false ): void {
		self::safe( static function () use ( $stylesheet, $deleted ) { self::record( 'wp', 'theme_deleted', array( 'object' => (string) $stylesheet, 'result' => $deleted ? 'ok' : 'failed' ) ); } );
	}

	public static function on_user_register( $user_id = 0 ): void {
		self::safe(
			static function () use ( $user_id ) {
				$u = get_userdata( (int) $user_id );
				if ( ! $u ) {
					return;
				}
				$roles = implode( ',', (array) $u->roles );
				self::record( 'wp', 'user_created', array( 'object' => (string) $u->user_login, 'detail' => 'roles: ' . $roles . self::admin_flag( (array) $u->roles ) ) );
			}
		);
	}

	/** @param \WP_User $old_user Data before the update. */
	public static function on_profile_update( $user_id = 0, $old_user = null ): void {
		self::safe(
			static function () use ( $user_id, $old_user ) {
				$u = get_userdata( (int) $user_id );
				if ( ! $u || ! is_object( $old_user ) ) {
					return;
				}
				$changed = array();
				if ( (string) $u->user_email !== (string) ( $old_user->user_email ?? '' ) ) {
					$changed[] = 'email';
				}
				if ( (string) $u->user_pass !== (string) ( $old_user->user_pass ?? '' ) ) {
					$changed[] = 'password'; // The fact only, never the value.
				}
				if ( (string) $u->user_login !== (string) ( $old_user->user_login ?? '' ) ) {
					$changed[] = 'login';
				}
				if ( $changed ) {
					self::record( 'wp', 'user_updated', array( 'object' => (string) $u->user_login, 'detail' => 'changed: ' . implode( ', ', $changed ) . self::admin_flag( (array) $u->roles ) ) );
				}
			}
		);
	}

	public static function on_set_role( $user_id = 0, $role = '', $old_roles = array() ): void {
		self::safe(
			static function () use ( $user_id, $role, $old_roles ) {
				$u = get_userdata( (int) $user_id );
				self::record( 'wp', 'user_role_changed', array( 'object' => $u ? (string) $u->user_login : '#' . (int) $user_id, 'detail' => implode( ',', (array) $old_roles ) . ' -> ' . (string) $role . self::admin_flag( array( (string) $role ) ) ) );
			}
		);
	}

	public static function on_add_role( $user_id = 0, $role = '' ): void {
		self::safe(
			static function () use ( $user_id, $role ) {
				$u = get_userdata( (int) $user_id );
				self::record( 'wp', 'user_role_changed', array( 'object' => $u ? (string) $u->user_login : '#' . (int) $user_id, 'detail' => 'added ' . (string) $role . self::admin_flag( array( (string) $role ) ) ) );
			}
		);
	}

	/** @param \WP_User|null $user Fired before the delete (WordPress 5.5+). */
	public static function on_delete_user( $user_id = 0, $reassign = null, $user = null ): void {
		self::safe(
			static function () use ( $user_id, $user ) {
				$u = is_object( $user ) ? $user : get_userdata( (int) $user_id );
				self::record( 'wp', 'user_deleted', array( 'object' => $u ? (string) $u->user_login : '#' . (int) $user_id, 'detail' => $u ? 'roles: ' . implode( ',', (array) $u->roles ) . self::admin_flag( (array) $u->roles ) : '' ) );
			}
		);
	}

	private static function admin_flag( array $roles ): string {
		return in_array( 'administrator', $roles, true ) ? ' [ADMINISTRATOR]' : '';
	}

	public static function on_option( $option = '', $old = null, $new = null ): void {
		self::safe(
			static function () use ( $option, $old, $new ) {
				if ( ! in_array( $option, self::WATCHED_OPTIONS, true ) || $old === $new ) {
					return;
				}
				if ( in_array( $option, self::PERMALINK_OPTIONS, true ) ) {
					self::$perm_changed[] = (string) $option;
				}
				$show = static function ( $v ) use ( $option ): string {
					$v = is_scalar( $v ) ? (string) $v : '';
					return 'admin_email' === $option ? self::mask_email( $v ) : substr( $v, 0, 100 );
				};
				self::record( 'wp', 'option_changed', array( 'object' => (string) $option, 'detail' => $show( $old ) . ' -> ' . $show( $new ) ) );
			}
		);
	}

	/* ------------------------------------------------------------------ */
	/* Hooks: permalinks and rewrite rules                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * "Save Permalinks" pressed (nonce checked, administrator): remember it and write one row when the request ends,
	 * also when no value changed. Nothing from the form is stored, only which options really changed.
	 */
	public static function on_admin_init(): void {
		self::safe(
			static function () {
				global $pagenow;
				if ( self::$perm_saved || 'options-permalink.php' !== (string) $pagenow || 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) { // phpcs:ignore WordPress.Security
					return;
				}
				if ( ! isset( $_POST['permalink_structure'] ) && ! isset( $_POST['category_base'] ) && ! isset( $_POST['tag_base'] ) && ! isset( $_POST['selection'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
					return;
				}
				$nonce = isset( $_POST['_wpnonce'] ) ? (string) wp_unslash( $_POST['_wpnonce'] ) : ''; // phpcs:ignore WordPress.Security
				if ( '' === $nonce || ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( $nonce, 'update-permalink' ) ) {
					return;
				}
				self::$perm_saved = true;
				add_action( 'shutdown', array( __CLASS__, 'on_permalinks_shutdown' ), 5 );
			}
		);
	}

	public static function on_permalinks_shutdown(): void {
		self::safe(
			static function () {
				$changed = array_values( array_unique( self::$perm_changed ) );
				self::record( 'wp', 'permalinks_saved', array( 'object' => 'permalinks', 'detail' => $changed ? 'changed: ' . implode( ', ', $changed ) : 'saved, no value changed' ) );
			}
		);
	}

	/**
	 * Filter flush_rewrite_rules_hard: a hard flush rewrites .htaccess. Only notes who asked for it (plugin or theme
	 * folder, function name; no arguments) so that the .htaccess history can say so if the file really changed.
	 * Always hands the value back untouched.
	 *
	 * @param mixed $hard Filter value.
	 * @return mixed
	 */
	public static function on_flush_hard( $hard = true ) {
		try {
			if ( $hard && ++self::$flush_n <= 3 && class_exists( 'WPMCP_Htaccess_History' ) ) {
				WPMCP_Htaccess_History::note_flush( self::caller_source() );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return $hard;
	}

	/** "plugin:slug (calls function)", "theme:slug (calls function)", "mu-plugin:file (calls function)", "core:file" or "unknown". */
	public static function caller_source(): string {
		$norm   = static function ( string $p ): string {
			return rtrim( str_replace( '\\', '/', $p ), '/' ) . '/';
		};
		$zones  = array();
		if ( defined( 'WP_PLUGIN_DIR' ) ) {
			$zones['plugin'] = $norm( WP_PLUGIN_DIR );
		}
		if ( defined( 'WPMU_PLUGIN_DIR' ) ) {
			$zones['mu-plugin'] = $norm( WPMU_PLUGIN_DIR );
		}
		if ( function_exists( 'get_theme_root' ) ) {
			$zones['theme'] = $norm( (string) get_theme_root() );
		}
		$own    = defined( 'WPMCP_DIR' ) ? $norm( (string) WPMCP_DIR ) : '';
		$admin  = '';
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 30 ) as $f ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			if ( empty( $f['file'] ) ) {
				continue;
			}
			$file = str_replace( '\\', '/', (string) $f['file'] );
			if ( '' !== $own && 0 === strpos( $file, $own ) ) {
				continue;
			}
			foreach ( $zones as $kind => $dir ) {
				if ( 0 === strpos( $file, $dir ) ) {
					$rest = substr( $file, strlen( $dir ) );
					$name = 'mu-plugin' === $kind ? basename( $rest ) : (string) strtok( $rest, '/' );
					$fn   = isset( $f['function'] ) ? (string) $f['function'] : '';
					return $kind . ':' . $name . ( '' !== $fn && ! in_array( $fn, array( 'require', 'require_once', 'include', 'include_once' ), true ) ? ' (calls ' . $fn . ')' : '' );
				}
			}
			if ( '' === $admin && false !== strpos( $file, '/wp-admin/' ) ) {
				$admin = 'core:' . basename( $file );
			}
		}
		return '' !== $admin ? $admin : 'unknown';
	}

	/* ------------------------------------------------------------------ */
	/* When did each part start recording?                                 */
	/* ------------------------------------------------------------------ */

	/** Remember the first time a feature recorded anything (never overwritten). */
	public static function mark_since( string $feature ): void {
		try {
			$m = get_option( self::OPT_SINCE, array() );
			$m = is_array( $m ) ? $m : array();
			if ( empty( $m[ $feature ] ) ) {
				$m[ $feature ] = time();
				update_option( self::OPT_SINCE, $m, true );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * For "no events" versus "was not logging yet": when each recorder started, the oldest row still kept, and the
	 * recording settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function logging_info(): array {
		$m   = get_option( self::OPT_SINCE, array() );
		$m   = is_array( $m ) ? $m : array();
		$iso = static function ( $t ) {
			return (int) $t > 0 ? gmdate( 'c', (int) $t ) : null;
		};
		$cfg    = self::config();
		$oldest = 0;
		try {
			if ( self::ready() ) {
				global $wpdb;
				$oldest = (int) $wpdb->get_var( 'SELECT MIN(t) FROM `' . self::table() . '`' ); // phpcs:ignore WordPress.DB
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return array(
			'audit_trail'         => $iso( get_option( 'wpmcp_audit_since', 0 ) ),
			'permalink_audit'     => $iso( $m['permalink_audit'] ?? 0 ),
			'htaccess_history'    => $iso( $m['htaccess_history'] ?? 0 ),
			'site_probe'          => $iso( $m['site_probe'] ?? 0 ),
			'file_watch_baseline' => $iso( class_exists( 'WPMCP_Watch' ) && method_exists( 'WPMCP_Watch', 'baseline_time' ) ? WPMCP_Watch::baseline_time() : 0 ),
			'oldest_event_kept'   => $iso( $oldest ),
			'retention_days'      => (int) $cfg['retention_days'],
			'recording'           => (bool) $cfg['enabled'],
			'record_ip'           => (bool) $cfg['record_ip'],
			'note'                => 'Nothing is known about a period before the matching date: no rows then means it was not being recorded, not that nothing happened. Older rows can also have been removed (retention_days).',
		);
	}

	/* ------------------------------------------------------------------ */
	/* Hooks: sign-ins                                                     */
	/* ------------------------------------------------------------------ */

	public static function on_login( $user_login = '', $user = null ): void {
		self::safe(
			static function () use ( $user_login, $user ) {
				$id = is_object( $user ) && isset( $user->ID ) ? (int) $user->ID : 0;
				self::record( 'login', 'login_success', array( 'user_id' => $id, 'user_login' => (string) $user_login, 'ua' => self::user_agent(), 'object' => 'wp-login' ) );
				if ( $id > 0 ) {
					update_user_meta( $id, 'wpmcp_last_login', time() );
				}
			}
		);
	}

	/** @param \WP_Error|null $error The failure; only its code is kept. */
	public static function on_login_failed( $username = '', $error = null ): void {
		self::safe(
			static function () use ( $username, $error ) {
				$ip = self::client_ip();
				// A flood from one address (a brute-force run) must not fill the table.
				$key = 'wpmcp_aud_f_' . substr( md5( $ip ), 0, 16 );
				$n   = (int) get_transient( $key );
				if ( $n >= 30 ) {
					return;
				}
				set_transient( $key, $n + 1, 10 * MINUTE_IN_SECONDS );
				$login = (string) $username;
				$id    = 0;
				if ( '' !== $login ) {
					$u  = get_user_by( 'login', $login );
					$id = $u ? (int) $u->ID : 0;
				}
				$code = is_object( $error ) && method_exists( $error, 'get_error_code' ) ? (string) $error->get_error_code() : '';
				self::record( 'login', 'login_failed', array( 'user_id' => $id, 'user_login' => $login, 'ua' => self::user_agent(), 'object' => 'wp-login', 'detail' => $code, 'result' => 'failed' ) );
			}
		);
	}

	/** Application Password rejected (REST / MCP / XML-RPC clients). */
	public static function on_app_password_failed( $error = null ): void {
		self::safe(
			static function () use ( $error ) {
				$ip  = self::client_ip();
				$key = 'wpmcp_aud_f_' . substr( md5( $ip ), 0, 16 );
				$n   = (int) get_transient( $key );
				if ( $n >= 30 ) {
					return;
				}
				set_transient( $key, $n + 1, 10 * MINUTE_IN_SECONDS );
				$code = is_object( $error ) && method_exists( $error, 'get_error_code' ) ? (string) $error->get_error_code() : '';
				self::record( 'login', 'login_failed', array( 'user_id' => 0, 'user_login' => '', 'ua' => self::user_agent(), 'object' => 'application-password', 'detail' => $code, 'result' => 'failed' ) );
			}
		);
	}

	/* ------------------------------------------------------------------ */
	/* Reading                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * A point in time from "2026-12-01", an ISO 8601 string, a Unix time, or a relative "24h" / "7d" / "2w".
	 * Dates without a zone are UTC. null when empty or unreadable.
	 */
	public static function parse_time( $v ): ?int {
		$v = trim( (string) $v );
		if ( '' === $v ) {
			return null;
		}
		if ( ctype_digit( $v ) && strlen( $v ) >= 9 ) {
			return (int) $v;
		}
		if ( preg_match( '/^(\d{1,4})\s*([hdwm])$/i', $v, $m ) ) {
			$unit = array( 'h' => HOUR_IN_SECONDS, 'd' => DAY_IN_SECONDS, 'w' => WEEK_IN_SECONDS, 'm' => 30 * DAY_IN_SECONDS );
			return time() - (int) $m[1] * $unit[ strtolower( $m[2] ) ];
		}
		try {
			$d = new DateTimeImmutable( $v, new DateTimeZone( 'UTC' ) );
			return $d->getTimestamp();
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Rows, newest first.
	 *
	 * @param array<string,mixed> $a cat (wp|login|all), since, until (Unix), kind, ip, user (login or id), only_failed, limit, offset.
	 * @return array<int,array<string,mixed>> Raw rows.
	 */
	public static function query( array $a ): array {
		global $wpdb;
		if ( ! self::ready() ) {
			return array();
		}
		$where  = array( '1=1' );
		$params = array();
		$cat    = (string) ( $a['cat'] ?? 'all' );
		if ( in_array( $cat, self::CATEGORIES, true ) ) {
			$where[]  = 'cat = %s';
			$params[] = $cat;
		}
		if ( ! empty( $a['since'] ) ) {
			$where[]  = 't >= %d';
			$params[] = (int) $a['since'];
		}
		if ( ! empty( $a['until'] ) ) {
			$where[]  = 't <= %d';
			$params[] = (int) $a['until'];
		}
		if ( ! empty( $a['kind'] ) ) {
			$kinds = array_filter( array_map( 'sanitize_key', (array) $a['kind'] ) );
			if ( $kinds ) {
				$where[] = 'kind IN (' . implode( ',', array_fill( 0, count( $kinds ), '%s' ) ) . ')';
				$params  = array_merge( $params, array_values( $kinds ) );
			}
		}
		if ( ! empty( $a['only_failed'] ) ) {
			$where[]  = 'kind = %s';
			$params[] = 'login_failed';
		}
		if ( ! empty( $a['ip'] ) ) {
			$where[]  = 'ip = %s';
			$params[] = self::valid_ip( $a['ip'] ) ?: (string) $a['ip'];
		}
		if ( isset( $a['user'] ) && '' !== (string) $a['user'] ) {
			$u = (string) $a['user'];
			if ( ctype_digit( $u ) ) {
				$where[]  = '( user_id = %d OR user_login = %s )';
				$params[] = (int) $u;
				$params[] = $u;
			} else {
				$where[]  = 'user_login = %s';
				$params[] = $u;
			}
		}
		$limit    = max( 1, min( 5000, (int) ( $a['limit'] ?? 100 ) ) );
		$offset   = max( 0, (int) ( $a['offset'] ?? 0 ) );
		$params[] = $limit;
		$params[] = $offset;
		$sql      = 'SELECT * FROM `' . self::table() . '` WHERE ' . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d OFFSET %d'; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows     = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * A row for tool output. IP and user-agent only when asked (admin-only tools).
	 *
	 * @param array<string,mixed> $r Raw row.
	 * @return array<string,mixed>
	 */
	public static function format_row( array $r ): array {
		$out = array(
			'time'    => gmdate( 'c', (int) $r['t'] ),
			'source'  => 'wordpress',
			'event'   => (string) $r['kind'],
			'user_id' => (int) $r['user_id'],
			'user'    => (string) $r['user_login'],
			'ip'      => (string) $r['ip'],
			'object'  => (string) $r['object'],
			'detail'  => (string) $r['detail'],
			'result'  => (string) $r['result'],
		);
		if ( 'login' === $r['cat'] ) {
			$out['user_agent'] = (string) $r['ua'];
		}
		return $out;
	}

	/** @return array{wp:int,login:int} Row counts. */
	public static function counts(): array {
		global $wpdb;
		$out = array( 'wp' => 0, 'login' => 0 );
		if ( ! self::ready() ) {
			return $out;
		}
		foreach ( (array) $wpdb->get_results( 'SELECT cat, COUNT(*) AS n FROM `' . self::table() . '` GROUP BY cat', ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
			$out[ (string) $r['cat'] ] = (int) $r['n'];
		}
		return $out;
	}

	/** Last successful sign-in time per user. @param int[] $ids User ids. @return array<int,int> */
	public static function last_logins( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		$out = array();
		if ( ! $ids ) {
			return $out;
		}
		if ( self::ready() ) {
			$sql = 'SELECT user_id, MAX(t) AS t FROM `' . self::table() . '` WHERE kind = %s AND user_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') GROUP BY user_id'; // phpcs:ignore WordPress.DB.PreparedSQL
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( 'login_success' ), $ids ) ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
				$out[ (int) $r['user_id'] ] = (int) $r['t'];
			}
		}
		foreach ( $ids as $id ) {
			if ( empty( $out[ $id ] ) ) {
				$m = (int) get_user_meta( $id, 'wpmcp_last_login', true );
				if ( $m ) {
					$out[ $id ] = $m;
				}
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Retention                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Remove old rows. A row stays when it is newer than the retention time OR among the newest `keep_rows` of
	 * its category; a hard cap bounds the table whatever the age.
	 *
	 * @return int Rows removed.
	 */
	public static function prune(): int {
		$deleted = 0;
		try {
			global $wpdb;
			if ( ! self::ready() ) {
				return 0;
			}
			$cfg   = self::config();
			$t     = self::table();
			$older = time() - (int) $cfg['retention_days'] * DAY_IN_SECONDS;
			foreach ( self::CATEGORIES as $cat ) {
				$keep_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$t}` WHERE cat = %s ORDER BY id DESC LIMIT 1 OFFSET %d", $cat, (int) $cfg['keep_rows'] - 1 ) ); // phpcs:ignore WordPress.DB
				if ( $keep_id ) {
					$deleted += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM `{$t}` WHERE cat = %s AND t < %d AND id < %d", $cat, $older, $keep_id ) ); // phpcs:ignore WordPress.DB
				}
				$cap_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$t}` WHERE cat = %s ORDER BY id DESC LIMIT 1 OFFSET %d", $cat, (int) $cfg['max_rows'] - 1 ) ); // phpcs:ignore WordPress.DB
				if ( $cap_id ) {
					$deleted += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM `{$t}` WHERE cat = %s AND id < %d", $cat, $cap_id ) ); // phpcs:ignore WordPress.DB
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return $deleted;
	}

	/* ------------------------------------------------------------------ */
	/* Tools                                                               */
	/* ------------------------------------------------------------------ */

	public static function register(): void {
		$h = 'WPMCP_Helpers';
		WPMCP_Registry::add(
			'security',
			'export-audit-log',
			array(
				'label'       => 'Export the audit log',
				'description' => 'Export the audit trail as JSON: installs, updates, theme switches, plugin and user changes, critical options, sign-ins and failed sign-ins, each with UTC time, user, IP address, object and result. Filter by category (changes = wordpress, logins), since / until (ISO 8601, a date, or relative like 24h, 7d), kind, ip, user. Includes the retention settings and logging_since: when each recorder (audit trail, permalink audit, .htaccess history, sample page check, file watch baseline) started and the oldest row kept, so "no events" can be told from "not logging yet". Read only; admins only. Passwords, hashes, tokens and request content are never stored.',
				'properties'  => array(
					'category' => $h::s_str( 'changes (wordpress events), logins, or all (default).', array( 'enum' => array( 'all', 'changes', 'logins' ) ) ),
					'since'    => $h::s_str( 'Only rows at or after this time. ISO 8601, YYYY-MM-DD, or relative: 24h, 7d, 2w.' ),
					'until'    => $h::s_str( 'Only rows at or before this time.' ),
					'kind'     => $h::s_str( 'Only this event, e.g. theme_installed, login_failed, user_role_changed.' ),
					'ip'       => $h::s_str( 'Only this IP address.' ),
					'user'     => $h::s_str( 'Only this user login or id.' ),
					'limit'    => $h::s_int( 'Most rows (default 1000, at most 5000).' ),
					'offset'   => $h::s_int( 'Skip this many rows (paging).' ),
				),
				'capability'  => 'manage_options',
				'readonly'    => true,
				'idempotent'  => true,
				'callback'    => array( __CLASS__, 'tool_export' ),
			)
		);
	}

	/** Map the public category names to the stored ones. */
	public static function category( string $name ): string {
		$map = array( 'changes' => 'wp', 'wordpress' => 'wp', 'wp' => 'wp', 'logins' => 'login', 'login' => 'login' );
		return $map[ strtolower( $name ) ] ?? 'all';
	}

	public static function tool_export( array $input ) {
		$cfg   = self::config();
		$limit = max( 1, min( 5000, (int) ( $input['limit'] ?? 1000 ) ) );
		$rows  = self::query(
			array(
				'cat'    => self::category( (string) ( $input['category'] ?? 'all' ) ),
				'since'  => self::parse_time( $input['since'] ?? '' ),
				'until'  => self::parse_time( $input['until'] ?? '' ),
				'kind'   => ! empty( $input['kind'] ) ? array( (string) $input['kind'] ) : array(),
				'ip'     => (string) ( $input['ip'] ?? '' ),
				'user'   => (string) ( $input['user'] ?? '' ),
				'limit'  => $limit,
				'offset' => (int) ( $input['offset'] ?? 0 ),
			)
		);
		$out = array();
		foreach ( $rows as $r ) {
			$out[] = array( 'category' => 'login' === $r['cat'] ? 'logins' : 'changes' ) + self::format_row( $r );
		}
		$counts = self::counts();
		return array(
			'generated'    => gmdate( 'c' ),
			'timezone'     => 'UTC',
			'site'         => home_url(),
			'retention'    => array(
				'days'        => $cfg['retention_days'],
				'keep_rows'   => $cfg['keep_rows'],
				'record_ip'   => (bool) $cfg['record_ip'],
				'enabled'     => (bool) $cfg['enabled'],
			),
			'logging_since' => self::logging_info(),
			'stored_rows'  => array( 'changes' => $counts['wp'], 'logins' => $counts['login'] ),
			'count'        => count( $out ),
			'has_more'     => count( $out ) >= $limit,
			'events'       => $out,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Admin                                                               */
	/* ------------------------------------------------------------------ */

	public static function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'wpmcp_audit' );
		self::save_config( array_map( 'wp_unslash', $_POST ) ); // phpcs:ignore WordPress.Security
		wp_safe_redirect( WPMCP_Admin::url( 'security', array( 'wpmcp_msg' => 'audit_saved', 'sec' => 'logs' ) ) . '#audit-trail' );
		exit;
	}

	public static function render_panel(): void {
		$c = self::config();
		$n = self::counts();
		?>
		<section class="wpmcp-panel" id="audit-trail">
			<div class="wpmcp-panel__head">
				<h2>Audit trail</h2>
				<p>Keeps a log of what happens in WordPress itself, not only through MCP: installs and updates, theme switches, plugin and user changes, critical settings, sign-ins and failed sign-ins, with time, user and IP. Your AI reads it with <code>wpmcp-list-activity</code> (source=wordpress), <code>wpmcp-security-login-history</code> and <code>wpmcp-export-audit-log</code>. Passwords and request content are never stored.</p>
			</div>
			<div class="wpmcp-panel__body">
				<p class="wpmcp-muted"><?php echo esc_html( sprintf( 'Stored now: %d change events, %d sign-in events.', $n['wp'], $n['login'] ) ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="wpmcp_audit">
					<?php wp_nonce_field( 'wpmcp_audit' ); ?>
					<p><label><input type="checkbox" name="enabled" value="1" <?php checked( $c['enabled'] ); ?>> Record the audit trail</label></p>
					<p><label><input type="checkbox" name="record_ip" value="1" <?php checked( $c['record_ip'] ); ?>> Record IP addresses</label><br><span class="wpmcp-muted">An IP address is personal data. Turn this off if you do not need it; rows are then kept without an address.</span></p>
					<p><label for="wpmcp-audit-days"><strong>Keep for (days)</strong></label><br><input type="number" min="1" max="3650" id="wpmcp-audit-days" class="wpmcp-input" name="retention_days" value="<?php echo (int) $c['retention_days']; ?>" style="width:120px"> <span class="wpmcp-muted">Default 90. Older rows are removed once a day.</span></p>
					<p><label for="wpmcp-audit-keep"><strong>Always keep the newest (rows)</strong></label><br><input type="number" min="100" id="wpmcp-audit-keep" class="wpmcp-input" name="keep_rows" value="<?php echo (int) $c['keep_rows']; ?>" style="width:120px"> <span class="wpmcp-muted">Per kind (changes, sign-ins), even when older than the days above.</span></p>
					<p><label for="wpmcp-audit-max"><strong>Hard limit (rows)</strong></label><br><input type="number" min="1000" id="wpmcp-audit-max" class="wpmcp-input" name="max_rows" value="<?php echo (int) $c['max_rows']; ?>" style="width:120px"> <span class="wpmcp-muted">Safety cap per kind, whatever the age.</span></p>
					<p><label for="wpmcp-audit-proxies"><strong>Trusted proxies</strong></label><br><textarea id="wpmcp-audit-proxies" class="wpmcp-input code" name="trusted_proxies" rows="2" style="width:100%;max-width:520px" placeholder="e.g. 173.245.48.0/20, 10.0.0.5"><?php echo esc_textarea( $c['trusted_proxies'] ); ?></textarea><br><span class="wpmcp-muted">Only when the site is behind a proxy or CDN: its addresses (one per line or comma separated, CIDR allowed). The real visitor address is then read from X-Forwarded-For. Leave empty otherwise, so the header cannot be faked.</span></p>
					<p><button class="wpmcp-btn wpmcp-btn--primary" type="submit">Save</button></p>
				</form>
			</div>
		</section>
		<?php
	}
}
