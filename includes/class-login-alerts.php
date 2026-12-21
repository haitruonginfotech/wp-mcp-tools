<?php
/**
 * Sign-in and administrator alerts.
 *
 * Remembers when an administrator signs in (and from which address) and when administrator accounts change, and
 * emails the site owner about the events that matter most for a break-in:
 *
 *  - an administrator signs in from an address not seen before for that account;
 *  - a new administrator is created, or an existing user is promoted to administrator;
 *  - an administrator's password or email address changes.
 *
 * Stored (last 100 events only, no passwords, never the request body): time, kind, account name, IP address, the
 * first 80 characters of the browser string, a short note. Failed sign-ins are not stored here. Wordfence keeps its
 * own sign-in history; the tool wpmcp-security-login-history can read it too.
 *
 * Alerts go to the same addresses as the file change watch (or the admin email).
 *
 * Optional add-on. To drop it: remove the require in wp-mcp-tools.php, the class in class-plugin.php, the panel
 * call and the notice in class-admin.php.
 *
 * @package WPMCPTools
 */

defined( 'ABSPATH' ) || exit;

final class WPMCP_Login_Alerts {

	const OPT    = 'wpmcp_sec_alerts'; // log, email, emails.
	const EVENTS = 'wpmcp_sec_events';
	const KEEP   = 100;
	const KNOWN  = 'wpmcp_known_ips';

	const LABELS = array(
		'login'                  => 'Administrator signed in',
		'admin_created'          => 'New administrator created',
		'admin_promoted'         => 'User promoted to administrator',
		'admin_password_changed' => 'Administrator password changed',
		'admin_email_changed'    => 'Administrator email changed',
	);

	/** @return array{log:int,email:int,emails:string} Both on by default. */
	public static function settings(): array {
		$s = get_option( self::OPT, null );
		$s = is_array( $s ) ? $s : array();
		return array(
			'log'    => array_key_exists( 'log', $s ) ? ( empty( $s['log'] ) ? 0 : 1 ) : 1,
			'email'  => array_key_exists( 'email', $s ) ? ( empty( $s['email'] ) ? 0 : 1 ) : 1,
			'emails' => isset( $s['emails'] ) && is_string( $s['emails'] ) ? $s['emails'] : '',
		);
	}

	public static function init(): void {
		add_action( 'wp_login', array( __CLASS__, 'on_login' ), 10, 2 );
		add_action( 'user_register', array( __CLASS__, 'on_register' ), 10, 1 );
		add_action( 'set_user_role', array( __CLASS__, 'on_set_role' ), 10, 3 );
		add_action( 'add_user_role', array( __CLASS__, 'on_add_role' ), 10, 2 );
		add_action( 'profile_update', array( __CLASS__, 'on_profile_update' ), 10, 2 );
		add_action( 'after_password_reset', array( __CLASS__, 'on_password_reset' ), 10, 1 );
		if ( is_admin() ) {
			add_action( 'admin_post_wpmcp_sec_alerts', array( __CLASS__, 'handle' ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Collecting                                                          */
	/* ------------------------------------------------------------------ */

	private static function is_admin_user( $user ): bool {
		return $user && ! empty( $user->ID ) && ( in_array( 'administrator', (array) ( $user->roles ?? array() ), true ) || user_can( $user, 'manage_options' ) );
	}

	/** The address that reached this server (not a header the visitor can set). */
	public static function ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	private static function agent(): string {
		return isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 80 ) : '';
	}

	/** Country that Cloudflare reports, when the site is behind it (information only: a header can be forged). */
	private static function cf_country(): string {
		$c = isset( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) ) : '';
		return preg_match( '/^[A-Z]{2}$/', $c ) ? $c : '';
	}

	/** @param mixed $user */
	public static function on_login( $user_login, $user = null ): void {
		if ( ! $user instanceof WP_User || ! self::is_admin_user( $user ) ) {
			return;
		}
		$ip    = self::ip();
		$hash  = '' === $ip ? '' : substr( wp_hash( $ip ), 0, 12 );
		$known = get_user_meta( $user->ID, self::KNOWN, true );
		$known = is_array( $known ) ? $known : array();
		$new   = '' !== $hash && ! in_array( $hash, $known, true );
		$note  = '';
		if ( $new ) {
			$note    = $known ? 'new IP address for this account' : 'first sign-in seen since the alerts were turned on';
			$known[] = $hash;
			update_user_meta( $user->ID, self::KNOWN, array_slice( $known, -20 ) );
		}
		self::record( 'login', $user, $note, $new );
	}

	public static function on_register( $user_id ): void {
		$user = get_userdata( (int) $user_id );
		if ( $user && in_array( 'administrator', (array) $user->roles, true ) ) {
			self::record( 'admin_created', $user, 'created by ' . self::actor(), true );
		}
	}

	public static function on_set_role( $user_id, $role, $old_roles = array() ): void {
		if ( 'administrator' === $role && ! in_array( 'administrator', (array) $old_roles, true ) ) {
			self::promoted( (int) $user_id );
		}
	}

	public static function on_add_role( $user_id, $role ): void {
		if ( 'administrator' === $role ) {
			self::promoted( (int) $user_id );
		}
	}

	private static function promoted( int $user_id ): void {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		// A brand-new account gets its role while being created: that is reported as "created", not twice.
		if ( strtotime( (string) $user->user_registered . ' UTC' ) > time() - 15 ) {
			return;
		}
		self::record( 'admin_promoted', $user, 'changed by ' . self::actor(), true );
	}

	/** @param mixed $old */
	public static function on_profile_update( $user_id, $old = null ): void {
		$user = get_userdata( (int) $user_id );
		if ( ! $user || ! $old || ! self::is_admin_user( $user ) ) {
			return;
		}
		if ( isset( $old->user_pass ) && $old->user_pass !== $user->user_pass ) {
			self::record( 'admin_password_changed', $user, 'changed by ' . self::actor(), true );
		}
		if ( isset( $old->user_email ) && strtolower( (string) $old->user_email ) !== strtolower( (string) $user->user_email ) ) {
			self::record( 'admin_email_changed', $user, 'changed by ' . self::actor(), true );
		}
	}

	/** @param mixed $user */
	public static function on_password_reset( $user ): void {
		if ( $user instanceof WP_User && self::is_admin_user( $user ) ) {
			self::record( 'admin_password_changed', $user, 'password reset link used', true );
		}
	}

	private static function actor(): string {
		$me = wp_get_current_user();
		return $me && $me->ID ? (string) $me->user_login : 'a visitor who is not signed in';
	}

	/* ------------------------------------------------------------------ */
	/* Storing and mailing                                                 */
	/* ------------------------------------------------------------------ */

	private static function record( string $type, WP_User $user, string $note, bool $alert ): void {
		$s = self::settings();
		if ( ! $s['log'] && ! ( $alert && $s['email'] ) ) {
			return;
		}
		$row = array(
			't'     => time(),
			'type'  => $type,
			'uid'   => (int) $user->ID,
			'login' => (string) $user->user_login,
			'ip'    => self::ip(),
			'cc'    => self::cf_country(),
			'ua'    => self::agent(),
			'note'  => $note,
		);
		if ( $s['log'] ) {
			$all = self::rows();
			array_unshift( $all, $row );
			update_option( self::EVENTS, array_slice( $all, 0, self::KEEP ), false );
		}
		if ( $alert && $s['email'] ) {
			self::mail( $row );
		}
	}

	/** @return array<int,array<string,mixed>> */
	public static function rows(): array {
		$all = get_option( self::EVENTS, array() );
		return is_array( $all ) ? $all : array();
	}

	public static function recipients(): array {
		if ( class_exists( 'WPMCP_Watch' ) ) {
			$list = WPMCP_Watch::parse_emails( self::settings()['emails'] );
			return $list ? $list : array( (string) get_option( 'admin_email' ) );
		}
		return array( (string) get_option( 'admin_email' ) );
	}

	private static function mail( array $row ): void {
		$key = 'wpmcp_sa_' . md5( $row['type'] . '|' . $row['uid'] . '|' . $row['ip'] );
		if ( get_transient( $key ) ) {
			return; // The same event from the same address: one email per 10 minutes.
		}
		set_transient( $key, 1, 10 * MINUTE_IN_SECONDS );
		$name  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$label = self::LABELS[ $row['type'] ] ?? $row['type'];
		$lines = array(
			$label . ' on ' . $name . ' (' . home_url() . ')',
			'',
			'Account:  ' . $row['login'],
			'When:     ' . gmdate( 'Y-m-d H:i:s', (int) $row['t'] ) . ' UTC',
			'From IP:  ' . ( '' === $row['ip'] ? 'unknown' : $row['ip'] ) . ( '' === $row['cc'] ? '' : ' (country reported by Cloudflare: ' . $row['cc'] . ')' ),
			'Browser:  ' . ( '' === $row['ua'] ? 'unknown' : $row['ua'] ),
		);
		if ( '' !== $row['note'] ) {
			$lines[] = 'Note:     ' . $row['note'];
		}
		$lines[] = '';
		$lines[] = 'If this was you, nothing to do. If it was not:';
		$lines[] = '1. Change that account\'s password and use "Log Out Everywhere Else" on its profile.';
		$lines[] = '2. Check Users for administrators you do not know.';
		$lines[] = '3. Ask your AI to run wpmcp-scan-suspicious and wpmcp-check-integrity.';
		$lines[] = '';
		$lines[] = 'Alert settings: ' . admin_url( 'admin.php?page=wp-mcp-tools-security' );
		wp_mail( self::recipients(), '[' . $name . '] Security: ' . $label, implode( "\n", $lines ) );
	}

	/* ------------------------------------------------------------------ */
	/* Tool                                                                */
	/* ------------------------------------------------------------------ */

	public static function register(): void {
		$h = 'WPMCP_Helpers';
		WPMCP_Registry::add(
			'security',
			'security-login-history',
			array(
				'label'       => 'Sign-in and administrator history',
				'description' => 'Sign-in history: every successful and failed sign-in (time, account, IP, browser, result) from this plugin\'s audit trail, plus administrator account changes. source "events" = this plugin\'s own log; "wordfence" = Wordfence\'s sign-in history (needs Wordfence); default "all". Filter by user, ip, since / until (ISO 8601, a date, or relative like 24h, 7d), only_failed. Use it to investigate a security alert. Read-only; IP addresses are only shown to administrators.',
				'properties'  => array(
					'source'    => array( 'type' => 'string', 'enum' => array( 'all', 'events', 'wordfence' ), 'description' => 'Where to read from. Default all.' ),
					'user'      => $h::s_str( 'Only this account name.' ),
					'ip'        => $h::s_str( 'Only this IP address.' ),
					'only_failed' => $h::s_bool( 'Failed sign-ins only.' ),
					'since'     => $h::s_str( 'Only events at or after this time: ISO 8601, YYYY-MM-DD, or relative like 24h, 7d.' ),
					'until'     => $h::s_str( 'Only events at or before this time.' ),
					'limit'     => $h::s_int( 'Rows per source (1-200). Default 50.', array( 'minimum' => 1, 'maximum' => 200 ) ),
				),
				'readonly'    => true,
				'idempotent'  => true,
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'tool_history' ),
			)
		);
	}

	public static function tool_history( array $input ): array {
		$src   = (string) ( $input['source'] ?? 'all' );
		$limit = max( 1, min( 200, (int) WPMCP_Helpers::arg( $input, 'limit', 50 ) ) );
		$user  = strtolower( trim( (string) ( $input['user'] ?? '' ) ) );
		$ip    = trim( (string) ( $input['ip'] ?? '' ) );
		$since = class_exists( 'WPMCP_Audit' ) ? WPMCP_Audit::parse_time( $input['since'] ?? '' ) : null;
		$until = class_exists( 'WPMCP_Audit' ) ? WPMCP_Audit::parse_time( $input['until'] ?? '' ) : null;
		$only_failed = ! empty( $input['only_failed'] );
		$out   = array();

		if ( 'wordfence' !== $src ) {
			$rows = array();
			// Every sign-in and failed sign-in, from the audit trail (all accounts).
			if ( class_exists( 'WPMCP_Audit' ) ) {
				$found = WPMCP_Audit::query(
					array(
						'cat'         => 'login',
						'since'       => $since,
						'until'       => $until,
						'ip'          => $ip,
						'user'        => $user,
						'only_failed' => $only_failed,
						'limit'       => $limit,
					)
				);
				foreach ( $found as $r ) {
					$failed = 'login_failed' === $r['kind'];
					$rows[] = array(
						't'       => (int) $r['t'],
						'time'    => gmdate( 'c', (int) $r['t'] ),
						'event'   => $failed ? 'Failed sign-in' : 'Sign-in',
						'account' => (string) $r['user_login'],
						'result'  => $failed ? 'failed' : 'ok',
						'ip'      => (string) $r['ip'],
						'country' => '',
						'browser' => (string) $r['ua'],
						'note'    => (string) $r['detail'],
					);
				}
			}
			// Administrator account changes (and administrator sign-ins from before the audit trail existed).
			$audit_since = (int) get_option( 'wpmcp_audit_since', 0 );
			if ( ! $only_failed ) {
				foreach ( self::rows() as $r ) {
					if ( 'login' === $r['type'] && $audit_since && (int) $r['t'] >= $audit_since ) {
						continue; // Already in the audit trail.
					}
					if ( ( '' !== $user && strtolower( (string) $r['login'] ) !== $user ) || ( '' !== $ip && $r['ip'] !== $ip ) ) {
						continue;
					}
					if ( ( $since && (int) $r['t'] < $since ) || ( $until && (int) $r['t'] > $until ) ) {
						continue;
					}
					$rows[] = array(
						't'       => (int) $r['t'],
						'time'    => gmdate( 'c', (int) $r['t'] ),
						'event'   => self::LABELS[ $r['type'] ] ?? $r['type'],
						'account' => $r['login'],
						'result'  => 'ok',
						'ip'      => $r['ip'],
						'country' => $r['cc'],
						'browser' => $r['ua'],
						'note'    => $r['note'],
					);
				}
			}
			usort( $rows, static function ( $a, $b ) { return $b['t'] <=> $a['t']; } );
			$rows = array_slice( $rows, 0, $limit );
			foreach ( $rows as &$row ) {
				unset( $row['t'] );
			}
			unset( $row );
			$out['events'] = $rows;
		}
		if ( 'events' !== $src ) {
			$out['wordfence'] = self::wordfence_rows( $limit, $user, $ip, $only_failed );
		}
		return $out;
	}

	/** @return array<int,array<string,mixed>>|array{note:string} */
	private static function wordfence_rows( int $limit, string $user, string $ip, bool $only_failed ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'wfLogins';
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return array( 'note' => 'Wordfence sign-in history was not found on this site.' );
		}
		$res = $wpdb->get_results( $wpdb->prepare( "SELECT ctime, fail, action, username, IP, UA FROM `{$table}` ORDER BY ctime DESC LIMIT %d", min( 2000, $limit * 10 ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out = array();
		foreach ( (array) $res as $r ) {
			$addr = self::binary_ip( (string) $r['IP'] );
			if ( ( '' !== $user && strtolower( (string) $r['username'] ) !== $user ) || ( '' !== $ip && $addr !== $ip ) || ( $only_failed && empty( $r['fail'] ) ) ) {
				continue;
			}
			$out[] = array(
				'time'    => gmdate( 'c', (int) $r['ctime'] ),
				'account' => (string) $r['username'],
				'result'  => empty( $r['fail'] ) ? 'ok' : 'failed',
				'action'  => (string) $r['action'],
				'ip'      => $addr,
				'browser' => substr( (string) $r['UA'], 0, 80 ),
			);
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/** Wordfence stores addresses as 16 raw bytes (IPv4 as ::ffff:a.b.c.d). */
	public static function binary_ip( string $bin ): string {
		if ( 16 !== strlen( $bin ) && 4 !== strlen( $bin ) ) {
			return '';
		}
		$ip = @inet_ntop( $bin ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_string( $ip ) ) {
			return '';
		}
		return 0 === strpos( $ip, '::ffff:' ) ? substr( $ip, 7 ) : $ip;
	}

	/* ------------------------------------------------------------------ */
	/* Admin screen                                                        */
	/* ------------------------------------------------------------------ */

	public static function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'wpmcp_sec_alerts' );
		$raw    = isset( $_POST['emails'] ) ? sanitize_textarea_field( wp_unslash( $_POST['emails'] ) ) : '';
		$emails = class_exists( 'WPMCP_Watch' ) ? implode( ', ', WPMCP_Watch::parse_emails( $raw ) ) : '';
		update_option(
			self::OPT,
			array(
				'log'    => empty( $_POST['log'] ) ? 0 : 1,
				'email'  => empty( $_POST['email'] ) ? 0 : 1,
				'emails' => $emails,
			),
			false
		);
		wp_safe_redirect( WPMCP_Admin::url( 'security', array( 'wpmcp_msg' => 'sec_saved', 'sec' => 'logs' ) ) . '#sign-in-alerts' );
		exit;
	}

	public static function render_tab(): void {
		$s    = self::settings();
		$rows = array_slice( self::rows(), 0, 15 );
		?>
		<section class="wpmcp-panel" id="sign-in-alerts">
			<div class="wpmcp-panel__head">
				<h2>Sign-in and administrator alerts</h2>
				<p>Notes when an administrator signs in, and when an administrator account is created, promoted, or has its password or email changed. The email goes out for a sign-in from an address that account has not used before, and for every account change. Keeps the last 100 events (account name, IP address, browser). Failed sign-ins are left to a security plugin such as Wordfence.</p>
			</div>
			<div class="wpmcp-panel__body">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="wpmcp_sec_alerts">
					<?php wp_nonce_field( 'wpmcp_sec_alerts' ); ?>
					<p><label><input type="checkbox" name="log" value="1" <?php checked( $s['log'] ); ?>> Keep a list of administrator sign-ins and account changes</label></p>
					<p><label><input type="checkbox" name="email" value="1" <?php checked( $s['email'] ); ?>> Email me about new addresses and account changes</label></p>
					<p>
						<label for="wpmcp-sec-emails"><strong>Send to</strong></label>
						<input type="text" id="wpmcp-sec-emails" class="wpmcp-input code" name="emails" value="<?php echo esc_attr( $s['emails'] ); ?>" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>">
						<span class="wpmcp-muted" style="display:block">Separate several addresses with a comma. Leave empty to use the admin email (<?php echo esc_html( (string) get_option( 'admin_email' ) ); ?>).</span>
					</p>
					<p><button class="wpmcp-btn wpmcp-btn--primary" type="submit">Save</button></p>
				</form>
				<?php if ( $rows ) : ?>
					<div class="wpmcp-table-wrap">
						<table class="wpmcp-table">
							<thead><tr><th>When</th><th>Event</th><th>Account</th><th>IP address</th><th>Note</th></tr></thead>
							<tbody>
							<?php foreach ( $rows as $r ) : ?>
								<tr>
									<td><?php echo esc_html( human_time_diff( (int) $r['t'] ) . ' ago' ); ?></td>
									<td><span class="wpmcp-tag"><?php echo esc_html( self::LABELS[ $r['type'] ] ?? $r['type'] ); ?></span></td>
									<td><?php echo esc_html( (string) $r['login'] ); ?></td>
									<td><code><?php echo esc_html( '' === $r['ip'] ? '-' : $r['ip'] ); ?></code><?php echo '' === $r['cc'] ? '' : ' ' . esc_html( $r['cc'] ); ?></td>
									<td><?php echo esc_html( (string) $r['note'] ); ?></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php else : ?>
					<p class="wpmcp-muted">Nothing recorded yet. Events appear here as administrators sign in.</p>
				<?php endif; ?>
				<p class="wpmcp-muted">Ask your AI: <code>wpmcp-security-login-history</code> lists these events and, with Wordfence, its full sign-in history including failed attempts.</p>
			</div>
		</section>
		<?php
	}
}
