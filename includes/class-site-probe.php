<?php
/**
 * Site probe: the home page loads, but do the other pages?
 *
 * A broken rewrite rule (a bad .htaccess, a missing mod_rewrite, a permalink flush that went wrong) often leaves the
 * home page working while every other page answers 404. Visitors see it; the site owner does not. Once an hour (WP-Cron)
 * this requests the home page and up to four sample URLs of the site itself: a page, a post, a custom post type and an
 * archive. Home page fine and a sample 404 (or a 200 page that is really the 404 template) = failure.
 *
 * On a new failure it writes an audit row and emails the same people as the file watch, with the failing paths, the
 * latest .htaccess changes and the latest permalink events, so the cause can be traced. It does not repeat the email
 * for the same problem for 24 hours and it records the recovery. It never changes the site.
 *
 * Limits, also said in the email and the tool description:
 * - The request comes from the site to itself (loopback). Some hosts, firewalls, Cloudflare or Basic Auth block that;
 *   the result is then "skipped", never a false alarm.
 * - WP-Cron runs only when the site gets a visit (or a real cron calls wp-cron.php), so a quiet site is checked late.
 * - A page cache can serve a good copy of a page the server can no longer route.
 * - It cannot tell you the whole site is down; use an external uptime monitor for that.
 *
 * Stored: status, HTTP codes and URL paths. No page content, no cookies.
 *
 * @package WPMCPTools
 */

defined( 'ABSPATH' ) || exit;

final class WPMCP_Site_Probe {

	const OPT_CFG   = 'wpmcp_probe_cfg';
	const OPT_STATE = 'wpmcp_probe_state';
	const CRON      = 'wpmcp_probe_hourly';
	const LOCK      = 'wpmcp_probe_lock';
	const SAMPLES   = 4;

	/** @return array{enabled:int,email:int} Both on unless the user turned them off. */
	public static function settings(): array {
		$s = get_option( self::OPT_CFG, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'enabled' => array_key_exists( 'enabled', $s ) ? ( empty( $s['enabled'] ) ? 0 : 1 ) : 1,
			'email'   => array_key_exists( 'email', $s ) ? ( empty( $s['email'] ) ? 0 : 1 ) : 1,
		);
	}

	public static function init(): void {
		add_action( self::CRON, array( __CLASS__, 'cron' ) );
		add_action( 'init', array( __CLASS__, 'sync_schedule' ) );
		if ( is_admin() ) {
			add_action( 'admin_post_wpmcp_probe', array( __CLASS__, 'handle' ) );
		}
	}

	public static function sync_schedule(): void {
		try {
			$on   = (bool) self::settings()['enabled'];
			$next = wp_next_scheduled( self::CRON );
			if ( $on && ! $next ) {
				wp_schedule_event( time() + 20 * MINUTE_IN_SECONDS, 'hourly', self::CRON );
			} elseif ( ! $on && $next ) {
				wp_clear_scheduled_hook( self::CRON );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	public static function cron(): void {
		try {
			if ( self::settings()['enabled'] ) {
				self::run( true );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/** Uninstall. */
	public static function uninstall(): void {
		delete_option( self::OPT_CFG );
		delete_option( self::OPT_STATE );
		delete_transient( self::LOCK );
		wp_clear_scheduled_hook( self::CRON );
	}

	/* ------------------------------------------------------------------ */
	/* Probe                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * One request to the site itself.
	 *
	 * @return array{code:int,error:string,soft404:bool}
	 */
	public static function fetch( string $url ): array {
		$r = wp_remote_get(
			add_query_arg( 'wpmcp_probe', time(), $url ),
			array(
				'timeout'     => 8,
				'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ),
				'redirection' => 3,
				'cookies'     => array(),
				'user-agent'  => 'WPMCP-Probe/1.0',
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
			)
		);
		if ( is_wp_error( $r ) ) {
			return array( 'code' => 0, 'error' => substr( (string) $r->get_error_message(), 0, 160 ), 'soft404' => false );
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		$soft = false;
		if ( 200 === $code ) {
			$body = substr( (string) wp_remote_retrieve_body( $r ), 0, 60000 );
			$soft = (bool) preg_match( '/<body[^>]*\bclass=["\'][^"\']*\berror404\b/i', $body );
		}
		return array( 'code' => $code, 'error' => '', 'soft404' => $soft );
	}

	/**
	 * Sample URLs of the site: a page, a post, a public custom post type, an archive. Home page excluded.
	 *
	 * @return array<int,array{label:string,url:string}>
	 */
	public static function samples(): array {
		$out = array();
		try {
			$skip = array_filter( array( (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) ) );
			$one  = static function ( string $type ) use ( $skip ): ?string {
				$ids = get_posts(
					array(
						'post_type'        => $type,
						'post_status'      => 'publish',
						'has_password'     => false,
						'posts_per_page'   => 1,
						'orderby'          => 'date',
						'order'            => 'DESC',
						'fields'           => 'ids',
						'post__not_in'     => array_values( $skip ),
						'suppress_filters' => true,
					)
				);
				if ( ! $ids ) {
					return null;
				}
				$u = get_permalink( (int) $ids[0] );
				return is_string( $u ) && '' !== $u && false === strpos( $u, '?' ) ? $u : null;
			};
			$page = $one( 'page' );
			if ( $page ) {
				$out[] = array( 'label' => 'page', 'url' => $page );
			}
			$post = $one( 'post' );
			if ( $post ) {
				$out[] = array( 'label' => 'post', 'url' => $post );
			}
			$cpt_archive = '';
			foreach ( (array) get_post_types( array( 'public' => true, '_builtin' => false ), 'names' ) as $type ) {
				$u = $one( (string) $type );
				if ( $u ) {
					$out[] = array( 'label' => 'cpt:' . $type, 'url' => $u );
					$a     = get_post_type_archive_link( (string) $type );
					$cpt_archive = is_string( $a ) && false === strpos( $a, '?' ) ? $a : '';
					break;
				}
			}
			$arch = '';
			$cats = get_terms( array( 'taxonomy' => 'category', 'number' => 1, 'hide_empty' => true ) );
			if ( is_array( $cats ) && $cats && ! is_wp_error( $cats ) ) {
				$l    = get_term_link( $cats[0] );
				$arch = is_string( $l ) && false === strpos( $l, '?' ) ? $l : '';
			}
			$arch = '' !== $arch ? $arch : $cpt_archive;
			if ( '' !== $arch ) {
				$out[] = array( 'label' => 'archive', 'url' => $arch );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return array_slice( $out, 0, self::SAMPLES );
	}

	private static function path_of( string $url ): string {
		$p = (string) wp_parse_url( $url, PHP_URL_PATH );
		return '' === $p ? '/' : substr( $p, 0, 120 );
	}

	/**
	 * Run the probe now.
	 *
	 * @param bool $notify Write the audit row and send the email when the state changes. Tools pass false.
	 * @return array<string,mixed> status: ok, failed, home_down, skipped or busy.
	 */
	public static function run( bool $notify = true ): array {
		$res = array( 't' => time(), 'status' => 'skipped', 'home' => array( 'code' => 0, 'error' => '' ), 'samples' => array(), 'failing' => array(), 'note' => '' );
		try {
			if ( get_transient( self::LOCK ) ) {
				$res['status'] = 'busy';
				$res['note']   = 'A probe is already running.';
				return $res;
			}
			set_transient( self::LOCK, 1, 3 * MINUTE_IN_SECONDS );
			try {
				$res = self::probe( $res );
			} finally {
				delete_transient( self::LOCK );
			}
			self::apply( $res, $notify );
		} catch ( \Throwable $e ) {
			$res['note'] = 'Probe error: ' . substr( $e->getMessage(), 0, 120 );
		}
		return $res;
	}

	/** @param array<string,mixed> $res @return array<string,mixed> */
	private static function probe( array $res ): array {
		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			$res['note'] = 'Plain permalinks are in use, so there are no rewrite rules to test.';
			return $res;
		}
		$home = self::fetch( home_url( '/' ) );
		$res['home'] = array( 'code' => $home['code'], 'error' => $home['error'] );
		if ( 0 === $home['code'] ) {
			$res['note'] = 'The site could not request itself (' . $home['error'] . '). The host, a firewall, Cloudflare or Basic Auth may block this; nothing was checked.';
			return $res;
		}
		if ( $home['code'] < 200 || $home['code'] >= 400 ) {
			$res['status'] = 'home_down';
			$res['note']   = 'The home page answers HTTP ' . $home['code'] . '.';
			return $res;
		}
		$list = self::samples();
		if ( ! $list ) {
			$res['status'] = 'ok';
			$res['note']   = 'No published pages or posts to test.';
			return $res;
		}
		$bad = array();
		foreach ( $list as $s ) {
			$r = self::fetch( $s['url'] );
			$res['samples'][] = array( 'label' => $s['label'], 'path' => self::path_of( $s['url'] ), 'code' => $r['code'], 'soft404' => $r['soft404'] );
			if ( 404 === $r['code'] || $r['soft404'] ) {
				$bad[ $s['url'] ] = $s;
			}
		}
		if ( $bad ) {
			$delay = (int) apply_filters( 'wpmcp_probe_confirm_delay', 3 );
			if ( $delay > 0 ) {
				sleep( min( 10, $delay ) );
			}
			foreach ( $bad as $url => $s ) {
				$r = self::fetch( $url ); // Confirm before calling it a failure.
				if ( 404 === $r['code'] || $r['soft404'] ) {
					$res['failing'][] = array( 'label' => $s['label'], 'path' => self::path_of( $url ), 'code' => $r['code'] );
				}
			}
		}
		$res['status'] = $res['failing'] ? 'failed' : 'ok';
		if ( $res['failing'] ) {
			$res['note'] = 'The home page loads (HTTP ' . $home['code'] . ') but ' . count( $res['failing'] ) . ' of ' . count( $list ) . ' sample page(s) answer 404.';
		}
		return $res;
	}

	/* ------------------------------------------------------------------ */
	/* State, audit and email                                              */
	/* ------------------------------------------------------------------ */

	/** @param array<string,mixed> $res */
	private static function apply( array $res, bool $notify ): void {
		$prev        = get_option( self::OPT_STATE, array() );
		$prev        = is_array( $prev ) ? $prev : array();
		$was         = (string) ( $prev['status'] ?? '' );
		$was_failed  = in_array( $was, array( 'failed', 'home_down' ), true );
		$status      = (string) $res['status'];
		$now_failed  = in_array( $status, array( 'failed', 'home_down' ), true );
		$paths       = array_map( static function ( $f ) { return (string) $f['path']; }, (array) $res['failing'] );
		sort( $paths );
		$sig         = $now_failed ? md5( $status . '|' . implode( ',', $paths ) ) : '';
		$state       = array(
			't'         => (int) $res['t'],
			'status'    => $status,
			'note'      => (string) $res['note'],
			'home_code' => (int) $res['home']['code'],
			'failing'   => $res['failing'],
			'sig'       => $sig,
			'since'     => $now_failed ? ( $was_failed ? (int) ( $prev['since'] ?? $res['t'] ) : (int) $res['t'] ) : 0,
			'last_mail' => $now_failed && $was_failed ? (int) ( $prev['last_mail'] ?? 0 ) : 0,
		);
		if ( 'busy' === $status || ! $notify ) {
			return; // A manual run (tool, restore check) must not change what the hourly run compares with.
		}
		WPMCP_Audit::mark_since( 'site_probe' );
		if ( $notify ) {
			if ( $now_failed && ( ! $was_failed || (string) ( $prev['sig'] ?? '' ) !== $sig ) ) {
				WPMCP_Audit::record( 'wp', 'site_probe_failed', array( 'object' => $status, 'detail' => self::describe( $res ), 'result' => 'failed' ) );
			} elseif ( ! $now_failed && $was_failed && 'ok' === $status ) {
				WPMCP_Audit::record( 'wp', 'site_probe_recovered', array( 'object' => 'ok', 'detail' => 'sample pages load again' ) );
			} elseif ( 'skipped' === $status && 'skipped' !== $was ) {
				WPMCP_Audit::record( 'wp', 'site_probe_skipped', array( 'object' => 'skipped', 'detail' => (string) $res['note'], 'result' => 'skipped' ) );
			}
			if ( $now_failed && self::settings()['email'] && ( ! $was_failed || time() - (int) $state['last_mail'] >= DAY_IN_SECONDS ) ) {
				if ( self::mail( $res ) ) {
					$state['last_mail'] = time();
				}
			}
		}
		update_option( self::OPT_STATE, $state, false );
	}

	/** @param array<string,mixed> $res */
	private static function describe( array $res ): string {
		if ( 'home_down' === $res['status'] ) {
			return 'home page HTTP ' . (int) $res['home']['code'];
		}
		$bits = array();
		foreach ( (array) $res['failing'] as $f ) {
			$bits[] = $f['path'] . ' (' . ( 404 === (int) $f['code'] ? '404' : 'soft 404' ) . ')';
		}
		return 'home HTTP ' . (int) $res['home']['code'] . ', failing: ' . implode( ', ', array_slice( $bits, 0, 4 ) );
	}

	/** @param array<string,mixed> $res */
	private static function mail( array $res ): bool {
		try {
			$to = class_exists( 'WPMCP_Watch' ) ? WPMCP_Watch::recipients() : array( (string) get_option( 'admin_email' ) );
			if ( ! $to ) {
				return false;
			}
			$lines = array(
				'WP MCP Tools checked the site at ' . gmdate( 'Y-m-d H:i' ) . ' UTC.',
				'',
				'home' === 'home' && 'home_down' === $res['status'] ? 'The home page does not load: ' . $res['note'] : 'The home page loads (HTTP ' . (int) $res['home']['code'] . ') but these sample pages answer 404:',
			);
			foreach ( (array) $res['failing'] as $f ) {
				$lines[] = '  ' . $f['path'] . '  [' . $f['label'] . ', ' . ( 404 === (int) $f['code'] ? 'HTTP 404' : 'HTTP 200 with the 404 template' ) . ']';
			}
			$lines[] = '';
			$lines[] = 'Possible traces:';
			if ( class_exists( 'WPMCP_Htaccess_History' ) ) {
				foreach ( WPMCP_Htaccess_History::recent( 3 ) as $e ) {
					$lines[] = '  .htaccess (' . $e['key'] . ') ' . gmdate( 'Y-m-d H:i', (int) $e['t'] ) . ' UTC: ' . $e['source'] . ( '' !== (string) $e['who'] ? ' by ' . $e['who'] : '' ) . ( '' !== (string) $e['note'] ? ' (' . $e['note'] . ')' : '' );
				}
			}
			try {
				$rows = WPMCP_Audit::query( array( 'cat' => 'wp', 'kind' => array( 'permalinks_saved', 'rewrite_flushed', 'htaccess_changed', 'htaccess_restored', 'option_changed' ), 'since' => time() - 7 * DAY_IN_SECONDS, 'limit' => 40 ) );
				$n    = 0;
				foreach ( $rows as $r ) {
					if ( 'option_changed' === $r['kind'] && ! in_array( (string) $r['object'], array( 'permalink_structure', 'category_base', 'tag_base', 'page_on_front', 'show_on_front' ), true ) ) {
						continue;
					}
					$lines[] = '  ' . gmdate( 'Y-m-d H:i', (int) $r['t'] ) . ' UTC ' . $r['kind'] . ' ' . $r['object'] . ( '' !== (string) $r['user_login'] ? ' by ' . $r['user_login'] : '' );
					if ( ++$n >= 6 ) {
						break;
					}
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
			$lines[] = '';
			$lines[] = 'Ask your AI: list-htaccess-history, diff-htaccess and export-audit-log (kind rewrite_flushed, permalinks_saved).';
			$lines[] = 'WP MCP Tools only reports this; it changed nothing on the site.';
			$lines[] = 'Limits: the site requested itself, so a firewall can hide a problem or a page cache can show a good copy. WP-Cron runs only when the site gets visits. It cannot see a total outage: use an external uptime monitor for that.';
			$lines[] = 'This email is not repeated for the same problem for 24 hours. Dashboard: ' . admin_url( 'admin.php?page=wp-mcp-tools&tab=security' );
			return (bool) wp_mail( $to, sprintf( '[%s] Pages answer 404 while the home page works', wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ), implode( "\n", $lines ) );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** @return array<string,mixed> For site-health and the admin panel. */
	public static function status(): array {
		$st = get_option( self::OPT_STATE, array() );
		$st = is_array( $st ) ? $st : array();
		$s  = self::settings();
		return array(
			'enabled'     => (bool) $s['enabled'],
			'email'       => (bool) $s['email'],
			'last_run'    => ! empty( $st['t'] ) ? gmdate( 'c', (int) $st['t'] ) : null,
			'status'      => (string) ( $st['status'] ?? 'never_run' ),
			'failing'     => (array) ( $st['failing'] ?? array() ),
			'failing_since' => ! empty( $st['since'] ) ? gmdate( 'c', (int) $st['since'] ) : null,
			'note'        => (string) ( $st['note'] ?? '' ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Tool                                                                */
	/* ------------------------------------------------------------------ */

	public static function register(): void {
		WPMCP_Registry::add(
			'security',
			'run-site-probe',
			array(
				'label'       => 'Check sample pages now',
				'description' => 'Request the home page and a few sample pages of this site (a page, a post, a custom post type, an archive) and report which answer 404 while the home page works: the sign of a broken rewrite or .htaccess. Also runs every hour by itself. Limits: the site requests itself, so a firewall can block it ("skipped"); WP-Cron only runs on visits; a page cache can hide a problem; it cannot see a total outage. It changes nothing and sends no email.',
				'capability'  => 'manage_options',
				'readonly'    => true,
				'idempotent'  => true,
				'callback'    => array( __CLASS__, 'tool_run' ),
			)
		);
	}

	public static function tool_run( array $input ): array {
		$res = self::run( false );
		return array(
			'status'  => $res['status'],
			'home'    => $res['home'],
			'samples' => $res['samples'],
			'failing' => $res['failing'],
			'note'    => $res['note'],
			'checked' => gmdate( 'c', (int) $res['t'] ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Admin                                                               */
	/* ------------------------------------------------------------------ */

	public static function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'wpmcp_probe' );
		update_option( self::OPT_CFG, array( 'enabled' => empty( $_POST['enabled'] ) ? 0 : 1, 'email' => empty( $_POST['email'] ) ? 0 : 1 ), false );
		self::sync_schedule();
		wp_safe_redirect( WPMCP_Admin::url( 'security', array( 'wpmcp_msg' => 'probe_saved', 'sec' => 'recovery' ) ) . '#site-probe' );
		exit;
	}

	public static function render_panel(): void {
		$s  = self::settings();
		$st = self::status();
		?>
		<section class="wpmcp-panel" id="site-probe">
			<div class="wpmcp-panel__head">
				<h2>Sample page check</h2>
				<p>Every hour the site requests its own home page and a few sample pages. If the home page works but the others answer 404 (a broken .htaccess or rewrite), it is logged and emailed once. It only reports; it changes nothing. It cannot see a total outage: use an external uptime monitor for that.</p>
			</div>
			<div class="wpmcp-panel__body">
				<p class="wpmcp-muted"><?php echo esc_html( 'Last result: ' . $st['status'] . ( $st['last_run'] ? ' at ' . $st['last_run'] : '' ) . ( '' !== $st['note'] ? '. ' . $st['note'] : '' ) ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="wpmcp_probe">
					<?php wp_nonce_field( 'wpmcp_probe' ); ?>
					<p><label><input type="checkbox" name="enabled" value="1" <?php checked( $s['enabled'] ); ?>> Check the sample pages every hour (needs WP-Cron or a real cron)</label></p>
					<p><label><input type="checkbox" name="email" value="1" <?php checked( $s['email'] ); ?>> Email when pages start failing (same addresses as the file watch)</label></p>
					<p><button class="wpmcp-btn wpmcp-btn--primary" type="submit">Save</button></p>
				</form>
			</div>
		</section>
		<?php
	}
}
