<?php
/**
 * .htaccess history: what the rewrite file looked like, when it changed and, when WordPress saw it happen, who did it.
 *
 * Tracks two files: .htaccess in the WordPress home folder and .htaccess in wp-content. A snapshot is stored whenever
 * the content changes (the newest 20 per file are kept). Changes are found
 *  - at the end of a request in which a hard rewrite flush happened (so the caller can be named), and
 *  - by an hourly hash check, which also catches edits made over FTP, in a File Manager or by another process. For
 *    those the author is not known and the log says so; it is never guessed.
 *
 * Tools: list-htaccess-history, diff-htaccess (read only) and restore-htaccess (group "recovery", off by default;
 * dry run first, then confirm with the hash it printed; the current file is saved first and the home page is checked
 * afterwards).
 *
 * Rules this class follows:
 * - Snapshots hold the real file (so a restore is exact) in wp-content/wpmcp-backups/htaccess-<random>/, closed on
 *   Apache with .htaccess, on every server with index.php, a random folder name, a PHP guard line and base64 text.
 *   On Nginx also block /wp-content/wpmcp-backups/ in the server config, as for the other backups.
 * - Output never shows secret values: SetEnv, Auth*File and lines that look like passwords, tokens or keys are masked.
 * - Nothing here can break a request: every hook and cron job swallows errors.
 *
 * @package WPMCPTools
 */

defined( 'ABSPATH' ) || exit;

final class WPMCP_Htaccess_History {

	const OPT_CFG   = 'wpmcp_htaccess_cfg';
	const OPT_STATE = 'wpmcp_htaccess_state'; // key => sha, size, mtime.
	const OPT_INDEX = 'wpmcp_htaccess_index'; // Snapshot list (no content).
	const OPT_DIR   = 'wpmcp_htaccess_dir';   // Random folder name.
	const CRON      = 'wpmcp_htaccess_check';
	const KEEP      = 20;
	const MAX_BYTES = 262144;
	const HEAD      = "<?php http_response_code( 404 ); exit; ?>\n";
	const UNKNOWN   = 'author unknown: changed outside a request seen by WP MCP Tools (FTP, File Manager, another process or a plugin write)';

	/** @var string|null Caller of a hard flush in this request. */
	private static $flush_hint = null;

	/** @var bool Shutdown check registered. */
	private static $shutdown = false;

	/* ------------------------------------------------------------------ */
	/* Setup                                                               */
	/* ------------------------------------------------------------------ */

	/** @return array{enabled:int} On unless the user turned it off. */
	public static function settings(): array {
		$s = get_option( self::OPT_CFG, array() );
		$s = is_array( $s ) ? $s : array();
		return array( 'enabled' => array_key_exists( 'enabled', $s ) ? ( empty( $s['enabled'] ) ? 0 : 1 ) : 1 );
	}

	public static function init(): void {
		add_action( self::CRON, array( __CLASS__, 'cron' ) );
		add_action( 'init', array( __CLASS__, 'sync_schedule' ) );
		if ( is_admin() ) {
			add_action( 'admin_post_wpmcp_htaccess', array( __CLASS__, 'handle' ) );
		}
	}

	public static function sync_schedule(): void {
		try {
			$on   = (bool) self::settings()['enabled'];
			$next = wp_next_scheduled( self::CRON );
			if ( $on && ! $next ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON );
			} elseif ( ! $on && $next ) {
				wp_clear_scheduled_hook( self::CRON );
			}
			if ( $on && ! is_array( get_option( self::OPT_STATE, null ) ) && ! wp_next_scheduled( self::CRON . '_first' ) ) {
				add_action( self::CRON . '_first', array( __CLASS__, 'cron' ) );
				wp_schedule_single_event( time() + 45, self::CRON . '_first' );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	public static function cron(): void {
		try {
			if ( self::settings()['enabled'] ) {
				self::check();
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/** Uninstall: forget everything this class stored, snapshots included. */
	public static function uninstall(): void {
		$dir = (string) get_option( self::OPT_DIR, '' );
		if ( preg_match( '/^htaccess-[a-f0-9]{16}$/', $dir ) ) {
			$path = rtrim( str_replace( '\\', '/', WP_CONTENT_DIR ), '/' ) . '/wpmcp-backups/' . $dir;
			foreach ( (array) glob( $path . '/{,.}*', GLOB_BRACE ) as $f ) {
				if ( is_file( $f ) ) {
					@unlink( $f ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
				}
			}
			@rmdir( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
		}
		foreach ( array( self::OPT_CFG, self::OPT_STATE, self::OPT_INDEX, self::OPT_DIR ) as $o ) {
			delete_option( $o );
		}
		wp_clear_scheduled_hook( self::CRON );
		wp_clear_scheduled_hook( self::CRON . '_first' );
	}

	/* ------------------------------------------------------------------ */
	/* Files                                                               */
	/* ------------------------------------------------------------------ */

	/** @return array<string,string> key => absolute path (the file may not exist). */
	public static function targets(): array {
		$home = ABSPATH;
		try {
			if ( ! function_exists( 'get_home_path' ) && is_readable( ABSPATH . 'wp-admin/includes/file.php' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			if ( function_exists( 'get_home_path' ) ) {
				$h = get_home_path();
				if ( is_string( $h ) && '' !== $h ) {
					$home = $h;
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return array(
			'root'    => rtrim( str_replace( '\\', '/', $home ), '/' ) . '/.htaccess',
			'content' => rtrim( str_replace( '\\', '/', WP_CONTENT_DIR ), '/' ) . '/.htaccess',
		);
	}

	/**
	 * @return array{status:string,content:?string,sha:string,size:int,mtime:int}
	 *         status: ok, missing, toobig or unreadable. sha is "missing" for a missing file.
	 */
	public static function read( string $path ): array {
		clearstatcache( true, $path );
		if ( ! is_file( $path ) ) {
			return array( 'status' => 'missing', 'content' => '', 'sha' => 'missing', 'size' => 0, 'mtime' => 0 );
		}
		$size  = (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$mtime = (int) @filemtime( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( $size > self::MAX_BYTES ) {
			$h = @hash_file( 'sha256', $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return array( 'status' => 'toobig', 'content' => null, 'sha' => is_string( $h ) ? $h : 'unreadable', 'size' => $size, 'mtime' => $mtime );
		}
		$c = @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
		if ( ! is_string( $c ) ) {
			return array( 'status' => 'unreadable', 'content' => null, 'sha' => 'unreadable', 'size' => $size, 'mtime' => $mtime );
		}
		return array( 'status' => 'ok', 'content' => $c, 'sha' => hash( 'sha256', $c ), 'size' => $size, 'mtime' => $mtime );
	}

	/** Folder that holds the snapshots, created on first use. '' when it cannot be made. */
	private static function dir(): string {
		try {
			if ( ! class_exists( 'WPMCP_File_Ops' ) ) {
				return '';
			}
			$root = WPMCP_File_Ops::backup_root();
			$name = (string) get_option( self::OPT_DIR, '' );
			if ( ! preg_match( '/^htaccess-[a-f0-9]{16}$/', $name ) ) {
				$name = 'htaccess-' . bin2hex( random_bytes( 8 ) );
				update_option( self::OPT_DIR, $name, false );
			}
			$dir = $root . '/' . $name;
			if ( ! is_dir( $dir ) ) {
				wp_mkdir_p( $dir );
				@file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
				@file_put_contents( $dir . '/index.php', "<?php // Silence is golden.\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
			}
			return is_dir( $dir ) && is_writable( $dir ) ? $dir : '';
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/* ------------------------------------------------------------------ */
	/* Snapshots                                                           */
	/* ------------------------------------------------------------------ */

	/** @return array<int,array<string,mixed>> Oldest first. */
	public static function index(): array {
		$i = get_option( self::OPT_INDEX, array() );
		return is_array( $i ) ? array_values( $i ) : array();
	}

	/** @return array<string,mixed>|null */
	public static function find( string $id ): ?array {
		foreach ( self::index() as $e ) {
			if ( isset( $e['id'] ) && (string) $e['id'] === $id ) {
				return $e;
			}
		}
		return null;
	}

	/**
	 * Save one snapshot and add it to the index.
	 *
	 * @param array<string,mixed> $cur  Result of read().
	 * @param string              $who  Login of the user, only when the change was seen in a request.
	 * @return array<string,mixed>|null The index entry, null when nothing could be stored.
	 */
	private static function store( string $key, array $cur, string $source, string $who = '', string $note = '' ): ?array {
		$t     = time();
		$sha   = (string) $cur['sha'];
		$id    = $key . '-' . gmdate( 'Ymd-His', $t ) . '-' . substr( preg_replace( '/[^a-f0-9]/', '', $sha ) . '00000000', 0, 8 );
		$entry = array(
			'id'     => $id,
			'key'    => $key,
			't'      => $t,
			'sha'    => $sha,
			'size'   => (int) $cur['size'],
			'mtime'  => (int) $cur['mtime'],
			'source' => $source,
			'who'    => $who,
			'note'   => substr( $note, 0, 120 ),
			'file'   => '',
		);
		if ( 'ok' === $cur['status'] ) {
			$dir = self::dir();
			if ( '' === $dir ) {
				return null;
			}
			$file = $id . '.php';
			if ( false === @file_put_contents( $dir . '/' . $file, self::HEAD . chunk_split( base64_encode( (string) $cur['content'] ), 76, "\n" ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
				return null;
			}
			$entry['file'] = $file;
		} elseif ( 'missing' !== $cur['status'] ) {
			return null; // Too big or unreadable: no snapshot.
		}
		$list   = self::index();
		$list[] = $entry;
		$list   = self::prune( $list );
		update_option( self::OPT_INDEX, $list, false );
		WPMCP_Audit::mark_since( 'htaccess_history' );
		return $entry;
	}

	/** Keep the newest KEEP entries per file; remove the files of the others. @param array<int,array<string,mixed>> $list */
	private static function prune( array $list ): array {
		$by = array();
		foreach ( $list as $e ) {
			$by[ (string) ( $e['key'] ?? '' ) ][] = $e;
		}
		$keep = array();
		$dir  = '';
		foreach ( $by as $items ) {
			usort( $items, static function ( $a, $b ) {
				return (int) $a['t'] <=> (int) $b['t'];
			} );
			$drop = array_slice( $items, 0, max( 0, count( $items ) - self::KEEP ) );
			$keep = array_merge( $keep, array_slice( $items, -self::KEEP ) );
			foreach ( $drop as $d ) {
				if ( ! empty( $d['file'] ) && preg_match( '/^[a-z]+-\d{8}-\d{6}-[a-f0-9]{8}\.php$/', (string) $d['file'] ) ) {
					$dir = '' === $dir ? self::dir() : $dir;
					if ( '' !== $dir ) {
						@unlink( $dir . '/' . $d['file'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
					}
				}
			}
		}
		usort( $keep, static function ( $a, $b ) {
			return (int) $a['t'] <=> (int) $b['t'];
		} );
		return $keep;
	}

	/** Content of a snapshot, checked against its hash. Null when unreadable or altered. */
	public static function snapshot_content( array $entry ): ?string {
		if ( 'missing' === (string) ( $entry['sha'] ?? '' ) ) {
			return '';
		}
		if ( empty( $entry['file'] ) || ! preg_match( '/^[a-z]+-\d{8}-\d{6}-[a-f0-9]{8}\.php$/', (string) $entry['file'] ) ) {
			return null;
		}
		$dir = self::dir();
		$raw = '' === $dir ? false : @file_get_contents( $dir . '/' . $entry['file'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
		if ( ! is_string( $raw ) || 0 !== strpos( $raw, self::HEAD ) ) {
			return null;
		}
		$c = base64_decode( substr( $raw, strlen( self::HEAD ) ), true );
		return ( false !== $c && hash_equals( (string) $entry['sha'], hash( 'sha256', $c ) ) ) ? $c : null;
	}

	/* ------------------------------------------------------------------ */
	/* Finding changes                                                     */
	/* ------------------------------------------------------------------ */

	/** Called by the audit trail when a hard flush is requested: remember who asked, check the file at shutdown. */
	public static function note_flush( string $source ): void {
		try {
			if ( ! self::settings()['enabled'] ) {
				return;
			}
			if ( null === self::$flush_hint ) {
				self::$flush_hint = $source;
			}
			if ( ! self::$shutdown ) {
				self::$shutdown = true;
				add_action( 'shutdown', array( __CLASS__, 'on_shutdown' ), 99 );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	public static function on_shutdown(): void {
		try {
			$hint             = (string) self::$flush_hint;
			self::$flush_hint = null;
			self::$shutdown   = false;
			self::check( $hint );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Compare both files with the last known state; store a snapshot and write an audit row for each change.
	 *
	 * @param string $flush_source Caller of a hard flush seen in this request; '' when nobody was seen.
	 * @return array<int,array<string,mixed>> What changed.
	 */
	public static function check( string $flush_source = '' ): array {
		$out = array();
		try {
			if ( ! self::settings()['enabled'] ) {
				return $out;
			}
			$state = get_option( self::OPT_STATE, array() );
			$state = is_array( $state ) ? $state : array();
			$user  = '';
			if ( '' !== $flush_source ) {
				$u    = wp_get_current_user();
				$user = ( $u && ! empty( $u->user_login ) ) ? (string) $u->user_login : '';
			}
			foreach ( self::targets() as $key => $path ) {
				$cur  = self::read( $path );
				$prev = $state[ $key ] ?? null;
				if ( null === $prev && 'missing' === $cur['status'] ) {
					$state[ $key ] = array( 'sha' => 'missing', 'size' => 0, 'mtime' => 0 ); // Nothing to track (for example Nginx).
					continue;
				}
				if ( is_array( $prev ) && (string) $prev['sha'] === (string) $cur['sha'] ) {
					continue;
				}
				$old_text = null;
				if ( is_array( $prev ) ) {
					$last     = self::last_entry( $key );
					$old_text = $last ? self::snapshot_content( $last ) : null;
				}
				$source = null === $prev ? 'initial' : ( '' !== $flush_source ? 'flush' : 'unknown' );
				$entry  = self::store( $key, $cur, $source, $user, '' !== $flush_source ? $flush_source : '' );
				$state[ $key ] = array( 'sha' => (string) $cur['sha'], 'size' => (int) $cur['size'], 'mtime' => (int) $cur['mtime'] );
				$short         = static function ( string $s ): string {
					return preg_match( '/^[a-f0-9]{64}$/', $s ) ? substr( $s, 0, 8 ) : $s;
				};
				if ( null === $prev ) {
					$detail = 'initial snapshot, not verified clean';
					$kind   = 'htaccess_tracking';
				} else {
					$diff   = ( null !== $old_text && 'ok' === $cur['status'] ) ? self::line_counts( $old_text, (string) $cur['content'] ) : null;
					$detail = $short( (string) $prev['sha'] ) . ' -> ' . $short( (string) $cur['sha'] )
						. ( $diff ? sprintf( ', +%d/-%d lines', $diff[0], $diff[1] ) : '' )
						. ( 'ok' === $cur['status'] ? '' : ', file ' . $cur['status'] )
						. ( $cur['mtime'] ? ', mtime ' . gmdate( 'Y-m-d\TH:i\Z', (int) $cur['mtime'] ) : '' )
						. ( '' !== $flush_source ? '; hard flush by ' . $flush_source : '; ' . self::UNKNOWN )
						. ( $entry ? '' : '; no snapshot kept (' . $cur['status'] . ')' );
					$kind   = '' !== $flush_source ? 'rewrite_flushed' : 'htaccess_changed';
				}
				WPMCP_Audit::record( 'wp', $kind, array( 'object' => $key, 'detail' => $detail ) );
				$out[] = array( 'file' => $key, 'kind' => $kind, 'detail' => $detail );
			}
			update_option( self::OPT_STATE, $state, false );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return $out;
	}

	/** Newest index entry of one file. @return array<string,mixed>|null */
	private static function last_entry( string $key ): ?array {
		$last = null;
		foreach ( self::index() as $e ) {
			if ( ( $e['key'] ?? '' ) === $key && ( null === $last || (int) $e['t'] >= (int) $last['t'] ) ) {
				$last = $e;
			}
		}
		return $last;
	}

	/** The newest entries, newest first (for alert emails). @return array<int,array<string,mixed>> */
	public static function recent( int $n = 3 ): array {
		$i = array_reverse( self::index() ); // The index is kept oldest first, so reversing also orders entries of the same second.
		usort( $i, static function ( $a, $b ) {
			return (int) $b['t'] <=> (int) $a['t']; // usort is stable in PHP 8; older versions may reorder equal times.
		} );
		return array_slice( $i, 0, max( 1, $n ) );
	}

	/** For site-health and the admin panel. @return array<string,mixed> */
	public static function status(): array {
		$s       = self::settings();
		$targets = self::targets();
		$exists  = false;
		foreach ( $targets as $p ) {
			$exists = $exists || is_file( $p );
		}
		$last = self::recent( 1 );
		$last = $last ? $last[0] : null;
		return array(
			'enabled'         => (bool) $s['enabled'],
			'applicable'      => $exists,
			'snapshots'       => count( self::index() ),
			'last_change'     => $last ? gmdate( 'c', (int) $last['t'] ) : null,
			'last_change_src' => $last ? (string) $last['source'] : null,
			'last_unknown'    => $last && 'unknown' === $last['source'] && (int) $last['t'] > time() - 7 * DAY_IN_SECONDS,
			'storage_ok'      => '' !== self::dir() || ! $exists,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Redaction and diff                                                  */
	/* ------------------------------------------------------------------ */

	/** One line with secret values masked. */
	public static function redact_line( string $line ): string {
		$t = ltrim( $line );
		if ( preg_match( '/^(?:RewriteRule|RewriteCond)\b/i', $t ) ) {
			return $line;
		}
		if ( preg_match( '/^SetEnvIf(?:NoCase)?\s+Authorization\s+"?\(\.\*\)"?\s+HTTP_AUTHORIZATION=\$1\s*$/i', $t ) ) {
			return $line; // The usual fix for a dropped Authorization header: nothing secret.
		}
		if ( preg_match( '/^(?:SetEnv|SetEnvIf|SetEnvIfNoCase|SetEnvIfExpr|AuthUserFile|AuthGroupFile)\b/i', $t ) ) {
			$tok = preg_split( '/\s+/', trim( $t ), 3 );
			return ( count( $tok ) >= 3 ? $tok[0] . ' ' . $tok[1] : $tok[0] ) . ' ***';
		}
		return (string) preg_replace_callback(
			'/((?:pass(?:word|wd)?|secret|token|api[_-]?key|bearer|salt|credential)s?\s*[=:\s]\s*)("[^"]*"|\'[^\']*\'|\S+)/i',
			static function ( $m ) {
				return $m[1] . '***';
			},
			$line
		);
	}

	/** @return string[] */
	private static function lines( string $s ): array {
		return '' === $s ? array() : (array) preg_split( '/\r\n|\n|\r/', $s );
	}

	/**
	 * Line diff as [ op, text ] pairs: ' ' same, '-' removed, '+' added. Common start and end are trimmed first; a
	 * very large middle part is reported as one removed block and one added block.
	 *
	 * @return array<int,array{0:string,1:string}>
	 */
	public static function line_diff( string $old, string $new ): array {
		$a = self::lines( $old );
		$b = self::lines( $new );
		$n = count( $a );
		$m = count( $b );
		$s = 0;
		while ( $s < $n && $s < $m && $a[ $s ] === $b[ $s ] ) {
			++$s;
		}
		$e = 0;
		while ( $e < $n - $s && $e < $m - $s && $a[ $n - 1 - $e ] === $b[ $m - 1 - $e ] ) {
			++$e;
		}
		$ma  = array_slice( $a, $s, $n - $s - $e );
		$mb  = array_slice( $b, $s, $m - $s - $e );
		$out = array();
		for ( $i = 0; $i < $s; $i++ ) {
			$out[] = array( ' ', $a[ $i ] );
		}
		$x = count( $ma );
		$y = count( $mb );
		if ( $x * $y > 250000 ) {
			foreach ( $ma as $l ) {
				$out[] = array( '-', $l );
			}
			foreach ( $mb as $l ) {
				$out[] = array( '+', $l );
			}
		} else {
			$t = array_fill( 0, $x + 1, array_fill( 0, $y + 1, 0 ) );
			for ( $i = $x - 1; $i >= 0; $i-- ) {
				for ( $j = $y - 1; $j >= 0; $j-- ) {
					$t[ $i ][ $j ] = $ma[ $i ] === $mb[ $j ] ? $t[ $i + 1 ][ $j + 1 ] + 1 : max( $t[ $i + 1 ][ $j ], $t[ $i ][ $j + 1 ] );
				}
			}
			$i = 0;
			$j = 0;
			while ( $i < $x && $j < $y ) {
				if ( $ma[ $i ] === $mb[ $j ] ) {
					$out[] = array( ' ', $ma[ $i ] );
					++$i;
					++$j;
				} elseif ( $t[ $i + 1 ][ $j ] >= $t[ $i ][ $j + 1 ] ) {
					$out[] = array( '-', $ma[ $i++ ] );
				} else {
					$out[] = array( '+', $mb[ $j++ ] );
				}
			}
			while ( $i < $x ) {
				$out[] = array( '-', $ma[ $i++ ] );
			}
			while ( $j < $y ) {
				$out[] = array( '+', $mb[ $j++ ] );
			}
		}
		for ( $i = $n - $e; $i < $n; $i++ ) {
			$out[] = array( ' ', $a[ $i ] );
		}
		return $out;
	}

	/** @return array{0:int,1:int} Lines added, lines removed. */
	public static function line_counts( string $old, string $new ): array {
		$add = 0;
		$del = 0;
		foreach ( self::line_diff( $old, $new ) as $d ) {
			if ( '+' === $d[0] ) {
				++$add;
			} elseif ( '-' === $d[0] ) {
				++$del;
			}
		}
		return array( $add, $del );
	}

	/**
	 * Diff as text lines ("+ ", "- ", "  "), secrets masked, two lines of context, at most $cap lines.
	 *
	 * @return array{lines:string[],truncated:bool,changed:bool}
	 */
	public static function render_diff( string $old, string $new, int $cap = 200 ): array {
		$d    = self::line_diff( $old, $new );
		$keep = array();
		$cnt  = count( $d );
		$chg  = false;
		for ( $i = 0; $i < $cnt; $i++ ) {
			if ( ' ' !== $d[ $i ][0] ) {
				$chg = true;
				for ( $k = max( 0, $i - 2 ); $k <= min( $cnt - 1, $i + 2 ); $k++ ) {
					$keep[ $k ] = true;
				}
			}
		}
		$lines = array();
		$prev  = -2;
		foreach ( array_keys( $keep ) as $i ) {
			if ( $i > $prev + 1 && $lines ) {
				$lines[] = '@@';
			}
			$lines[] = $d[ $i ][0] . ' ' . self::redact_line( $d[ $i ][1] );
			$prev    = $i;
		}
		$trunc = count( $lines ) > $cap;
		return array( 'lines' => array_slice( $lines, 0, $cap ), 'truncated' => $trunc, 'changed' => $chg );
	}

	/* ------------------------------------------------------------------ */
	/* Tools                                                               */
	/* ------------------------------------------------------------------ */

	public static function register(): void {
		$h = 'WPMCP_Helpers';
		WPMCP_Registry::add_group(
			'recovery',
			array(
				'label'       => 'Recovery (write)',
				'description' => 'Put an earlier .htaccess back. Off by default; every restore is dry run first, saves the current file and checks the home page.',
			)
		);
		WPMCP_Registry::add(
			'security',
			'list-htaccess-history',
			array(
				'label'       => 'List .htaccess history',
				'description' => 'List the saved versions of .htaccess (home folder "root" and wp-content "content"), newest first: id, time, size, SHA-256, how it was noticed (initial, flush, unknown, pre-restore, restore) and the user when WordPress saw the change. "unknown" means it was found by the hourly check and the author cannot be told. Changes nothing.',
				'properties'  => array(
					'file'  => $h::s_str( 'root or content (default: both).', array( 'enum' => array( 'root', 'content' ) ) ),
					'limit' => $h::s_int( 'Most entries (default 20).' ),
				),
				'capability'  => 'manage_options',
				'readonly'    => true,
				'idempotent'  => true,
				'callback'    => array( __CLASS__, 'tool_list' ),
			)
		);
		WPMCP_Registry::add(
			'security',
			'diff-htaccess',
			array(
				'label'       => 'Diff .htaccess',
				'description' => 'Line diff of a saved .htaccess against another saved version or against the file as it is now (default). Secret values (SetEnv, Auth*File, passwords, tokens, keys) are masked. At most 200 lines. Changes nothing.',
				'properties'  => array(
					'id'      => $h::s_str( 'Snapshot id from list-htaccess-history.' ),
					'against' => $h::s_str( 'Another snapshot id of the same file, or "current" (default).' ),
				),
				'required'    => array( 'id' ),
				'capability'  => 'manage_options',
				'readonly'    => true,
				'idempotent'  => true,
				'callback'    => array( __CLASS__, 'tool_diff' ),
			)
		);
		WPMCP_Registry::add(
			'recovery',
			'restore-htaccess',
			array(
				'label'       => 'Restore .htaccess',
				'description' => 'Put a saved .htaccess back. Default is a dry run: it shows the diff and the current_sha256. To do it, call again with dry_run=false, confirm=true and current_sha256 set to that value (so a file that changed in between is not overwritten). The current file is saved first; afterwards the home page is requested and, if it no longer loads, the previous file is put back. Site-wide effect: only when you are sure.',
				'properties'  => array(
					'id'             => $h::s_str( 'Snapshot id from list-htaccess-history.' ),
					'dry_run'        => $h::s_bool( 'Show what would change (default true).', true ),
					'confirm'        => $h::s_bool( 'Must be true to write.' ),
					'current_sha256' => $h::s_str( 'SHA-256 of the file now, as printed by the dry run.' ),
				),
				'required'    => array( 'id' ),
				'capability'  => 'manage_options',
				'destructive' => true,
				'callback'    => array( __CLASS__, 'tool_restore' ),
			)
		);
	}

	private static function iso( int $t ): ?string {
		return $t > 0 ? gmdate( 'c', $t ) : null;
	}

	public static function tool_list( array $in ) {
		$file  = isset( $in['file'] ) ? (string) $in['file'] : '';
		$limit = max( 1, min( 100, (int) ( $in['limit'] ?? 20 ) ) );
		$cur   = array();
		foreach ( self::targets() as $k => $p ) {
			$cur[ $k ] = self::read( $p )['sha'];
		}
		$rows = array();
		foreach ( array_reverse( self::index() ) as $e ) {
			if ( '' !== $file && ( $e['key'] ?? '' ) !== $file ) {
				continue;
			}
			$rows[] = array(
				'id'          => $e['id'],
				'file'        => $e['key'],
				'time'        => self::iso( (int) $e['t'] ),
				'size'        => (int) $e['size'],
				'sha256'      => $e['sha'],
				'file_mtime'  => self::iso( (int) $e['mtime'] ),
				'source'      => $e['source'],
				'user'        => '' !== (string) $e['who'] ? $e['who'] : null,
				'note'        => (string) $e['note'],
				'is_current'  => isset( $cur[ $e['key'] ] ) && $cur[ $e['key'] ] === $e['sha'],
			);
			if ( count( $rows ) >= $limit ) {
				break;
			}
		}
		return array(
			'files'  => array_map( static function ( $p ) {
				return str_replace( str_replace( '\\', '/', ABSPATH ), '', $p );
			}, self::targets() ),
			'count'  => count( $rows ),
			'items'  => $rows,
			'status' => self::status(),
			'note'   => 'source: initial = first snapshot when tracking started (not verified clean); flush = a hard rewrite flush seen in a request; unknown = found by the hourly check, author cannot be told; pre-restore / restore = made by restore-htaccess. Versions older than the first snapshot are not known.',
		);
	}

	public static function tool_diff( array $in ) {
		$e = self::find( (string) ( $in['id'] ?? '' ) );
		if ( ! $e ) {
			return WPMCP_Helpers::error( 'not_found', 'Unknown snapshot id. Use list-htaccess-history.', 404 );
		}
		$old = self::snapshot_content( $e );
		if ( null === $old ) {
			return WPMCP_Helpers::error( 'snapshot_unreadable', 'The snapshot file is missing or was altered.', 409 );
		}
		$against = (string) ( $in['against'] ?? 'current' );
		if ( '' === $against || 'current' === $against ) {
			$cur = self::read( (string) ( self::targets()[ $e['key'] ] ?? '' ) );
			if ( 'toobig' === $cur['status'] || 'unreadable' === $cur['status'] ) {
				return WPMCP_Helpers::error( 'not_comparable', 'The current file is too large or not readable.', 409 );
			}
			$new   = (string) $cur['content'];
			$label = 'current';
		} else {
			$o = self::find( $against );
			if ( ! $o || $o['key'] !== $e['key'] ) {
				return WPMCP_Helpers::error( 'not_found', 'The "against" snapshot does not exist or belongs to the other file.', 404 );
			}
			$new = self::snapshot_content( $o );
			if ( null === $new ) {
				return WPMCP_Helpers::error( 'snapshot_unreadable', 'The other snapshot file is missing or was altered.', 409 );
			}
			$label = (string) $o['id'];
		}
		$d = self::render_diff( $old, $new );
		return array(
			'file'      => $e['key'],
			'from'      => $e['id'],
			'to'        => $label,
			'changed'   => $d['changed'],
			'truncated' => $d['truncated'],
			'diff'      => $d['lines'],
			'note'      => '"-" lines are in the first version only, "+" lines in the second. Secret values are masked, so a changed secret shows as the same masked line.',
		);
	}

	public static function tool_restore( array $in ) {
		$e = self::find( (string) ( $in['id'] ?? '' ) );
		if ( ! $e ) {
			return WPMCP_Helpers::error( 'not_found', 'Unknown snapshot id. Use list-htaccess-history.', 404 );
		}
		$target = (string) ( self::targets()[ $e['key'] ] ?? '' );
		$text   = self::snapshot_content( $e );
		if ( '' === $target || null === $text ) {
			return WPMCP_Helpers::error( 'snapshot_unreadable', 'The snapshot file is missing or was altered.', 409 );
		}
		if ( 'missing' === (string) $e['sha'] ) {
			return WPMCP_Helpers::error( 'not_restorable', 'That entry records a deleted file; pick a version with content.', 409 );
		}
		$cur = self::read( $target );
		if ( 'toobig' === $cur['status'] || 'unreadable' === $cur['status'] ) {
			return WPMCP_Helpers::error( 'not_comparable', 'The current file is too large or not readable, so it cannot be saved first.', 409 );
		}
		$dry = ! array_key_exists( 'dry_run', $in ) || ! empty( $in['dry_run'] );
		$d   = self::render_diff( (string) $cur['content'], $text );
		if ( $dry ) {
			return array(
				'dry_run'        => true,
				'file'           => $e['key'],
				'restore'        => $e['id'],
				'current_sha256' => $cur['sha'],
				'snapshot_sha256' => $e['sha'],
				'would_change'   => (string) $cur['sha'] !== (string) $e['sha'],
				'diff'           => $d['lines'],
				'truncated'      => $d['truncated'],
				'next'           => 'To restore: call again with dry_run=false, confirm=true and current_sha256 = the value above. The current file is saved first.',
			);
		}
		if ( empty( $in['confirm'] ) ) {
			return WPMCP_Helpers::error( 'confirm_required', 'Pass confirm=true after reading the dry run.', 400 );
		}
		if ( ! hash_equals( (string) $cur['sha'], (string) ( $in['current_sha256'] ?? '' ) ) ) {
			return WPMCP_Helpers::error( 'changed_since_preview', 'The file is not the one the dry run showed (its SHA-256 differs). Run the dry run again.', 409 );
		}
		if ( (string) $cur['sha'] === (string) $e['sha'] ) {
			return array( 'restored' => false, 'note' => 'The file already has this content.' );
		}
		if ( ( is_file( $target ) && ! is_writable( $target ) ) || ( ! is_file( $target ) && ! is_writable( dirname( $target ) ) ) ) {
			return WPMCP_Helpers::error( 'not_writable', 'The file or its folder is not writable by PHP.', 500 );
		}
		$u    = wp_get_current_user();
		$who  = ( $u && ! empty( $u->user_login ) ) ? (string) $u->user_login : '';
		$prev = self::store( $e['key'], $cur, 'pre-restore', $who, 'saved before restoring ' . $e['id'] );
		if ( ! $prev && 'missing' !== $cur['status'] ) {
			return WPMCP_Helpers::error( 'backup_failed', 'The current file could not be saved first, so nothing was changed.', 500 );
		}
		$w = self::write_file( $target, $text );
		if ( is_wp_error( $w ) ) {
			return $w;
		}
		$after = self::read( $target );
		$state = get_option( self::OPT_STATE, array() );
		$state = is_array( $state ) ? $state : array();
		$state[ $e['key'] ] = array( 'sha' => (string) $after['sha'], 'size' => (int) $after['size'], 'mtime' => (int) $after['mtime'] );
		update_option( self::OPT_STATE, $state, false );
		self::store( $e['key'], $after, 'restore', $who, 'restored from ' . $e['id'] );
		WPMCP_Audit::record( 'wp', 'htaccess_restored', array( 'object' => (string) $e['key'], 'detail' => 'from ' . $e['id'] . ' (' . substr( (string) $e['sha'], 0, 8 ) . ')' ) );
		$probe = class_exists( 'WPMCP_Site_Probe' ) ? WPMCP_Site_Probe::run( false ) : array( 'status' => 'skipped' );
		$out   = array( 'restored' => true, 'file' => $e['key'], 'from' => $e['id'], 'saved_before' => $prev ? $prev['id'] : null, 'site_check' => array( 'status' => $probe['status'], 'home_http' => $probe['home']['code'] ?? null, 'failing' => $probe['failing'] ?? array() ) );
		if ( 'home_down' === $probe['status'] && 'missing' !== $cur['status'] ) {
			$back = self::write_file( $target, (string) $cur['content'] );
			if ( ! is_wp_error( $back ) ) {
				$re = self::read( $target );
				$state[ $e['key'] ] = array( 'sha' => (string) $re['sha'], 'size' => (int) $re['size'], 'mtime' => (int) $re['mtime'] );
				update_option( self::OPT_STATE, $state, false );
				WPMCP_Audit::record( 'wp', 'htaccess_restored', array( 'object' => (string) $e['key'], 'detail' => 'rolled back: the home page did not load after restoring ' . $e['id'], 'result' => 'failed' ) );
				$out['restored']    = false;
				$out['rolled_back'] = true;
				$out['note']        = 'The home page stopped loading after the restore, so the previous file was put back.';
			}
		} elseif ( 'ok' !== $probe['status'] ) {
			$out['note'] = 'Restored. The site check is not clean (see site_check); the earlier file is kept as ' . ( $prev ? $prev['id'] : 'n/a' ) . ' if you want to go back.';
		}
		return $out;
	}

	/** Write through a temporary file in the same folder. @return true|WP_Error */
	private static function write_file( string $path, string $content ) {
		$tmp = $path . '.wpmcp-tmp';
		if ( false === @file_put_contents( $tmp, $content ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
			return WPMCP_Helpers::error( 'write_failed', 'Could not write the file (permissions?).', 500 );
		}
		if ( is_file( $path ) ) {
			@chmod( $tmp, (int) ( @fileperms( $path ) & 0777 ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
		}
		if ( ! @rename( $tmp, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
			$ok = @copy( $tmp, $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
			if ( ! $ok ) {
				return WPMCP_Helpers::error( 'write_failed', 'Could not replace the file (permissions?).', 500 );
			}
		}
		clearstatcache( true, $path );
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* Admin                                                               */
	/* ------------------------------------------------------------------ */

	public static function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'wpmcp_htaccess' );
		update_option( self::OPT_CFG, array( 'enabled' => empty( $_POST['enabled'] ) ? 0 : 1 ), false );
		self::sync_schedule();
		wp_safe_redirect( WPMCP_Admin::url( 'security', array( 'wpmcp_msg' => 'htaccess_saved', 'sec' => 'recovery' ) ) . '#htaccess-history' );
		exit;
	}

	public static function render_panel(): void {
		$s  = self::settings();
		$st = self::status();
		?>
		<section class="wpmcp-panel" id="htaccess-history">
			<div class="wpmcp-panel__head">
				<h2>.htaccess history</h2>
				<p>Keeps the last 20 versions of .htaccess (home folder and wp-content), checks it every hour and notes when it changed and, if WordPress saw it, who did it. A change made over FTP or by another program is logged as "author unknown". Your AI can list, compare and (if you turn that group on) restore versions.</p>
			</div>
			<div class="wpmcp-panel__body">
				<p class="wpmcp-muted"><?php echo esc_html( $st['applicable'] ? sprintf( '%d version(s) saved. Last change: %s.', (int) $st['snapshots'], $st['last_change'] ? $st['last_change'] : 'none yet' ) : 'No .htaccess found (for example on Nginx): nothing to track.' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="wpmcp_htaccess">
					<?php wp_nonce_field( 'wpmcp_htaccess' ); ?>
					<p><label><input type="checkbox" name="enabled" value="1" <?php checked( $s['enabled'] ); ?>> Keep the .htaccess history</label></p>
					<p><button class="wpmcp-btn wpmcp-btn--primary" type="submit">Save</button></p>
				</form>
				<p class="wpmcp-muted">Versions are stored in wp-content/wpmcp-backups/ (closed to the web). On Nginx also block that folder in the server config.</p>
			</div>
		</section>
		<?php
	}
}
