<?php
/**
 * Read-only forensics tools: list-users and read-site-file.
 *
 * list-users shows who can sign in (masked email, roles, registered, last sign-in, active sessions) and never a
 * password hash or session token. read-site-file reads the few site files that matter in an investigation and
 * that no other tool can reach: PHP files in the WordPress root, .htaccess in the root and in uploads, and PHP
 * files inside uploads. wp-config.php and anything that looks like a secret or a backup is refused, large files
 * are refused, and every read (and refusal) is written to the audit trail.
 *
 * @package WPMCPTools
 */

defined( 'ABSPATH' ) || exit;

final class WPMCP_Forensics {

	/** Largest file read-site-file returns (bytes). */
	const MAX_BYTES = 262144;

	/** File names that are never readable, whatever the folder. */
	const DENY_NAME = '/(?:^|[\/\\\\])(?:wp-config(?!-sample\.php$)[^\/\\\\]*|\.env[^\/\\\\]*|\.htpasswd|\.htpasswds|id_rsa[^\/\\\\]*|[^\/\\\\]*\.(?:sql|sqlite|db|bak|old|orig|swp|zip|tar|gz|tgz|rar|7z|pem|key|crt|p12|pfx|log)|[^\/\\\\]*(?:backup|password|passwd|secret|credential|private)[^\/\\\\]*)$/i';

	/** Content that means the file holds credentials. */
	const SECRET_CONTENT = '/define\s*\(\s*[\'"](?:DB_PASSWORD|DB_USER|AUTH_KEY|SECURE_AUTH_KEY|LOGGED_IN_KEY|NONCE_KEY|AUTH_SALT|SECURE_AUTH_SALT|LOGGED_IN_SALT|NONCE_SALT)[\'"]/';

	public static function register(): void {
		$h = 'WPMCP_Helpers';
		WPMCP_Registry::add(
			'security',
			'list-users',
			array(
				'label'       => 'List users',
				'description' => 'List user accounts: id, login, masked email, roles, registered (ISO 8601 UTC), last sign-in (from the audit trail) and number of active sessions. Filter by role or search. Never returns password hashes or session tokens. Read only; admins only.',
				'properties'  => array(
					'role'   => $h::s_str( 'Only this role, e.g. administrator.' ),
					'search' => $h::s_str( 'Part of a login, display name or email.' ),
					'limit'  => $h::s_int( 'Most users (default 50, at most 200).' ),
					'page'   => $h::s_int( 'Page number (default 1).' ),
				),
				'capability'  => 'manage_options',
				'readonly'    => true,
				'idempotent'  => true,
				'callback'    => array( __CLASS__, 'list_users' ),
			)
		);
		WPMCP_Registry::add(
			'security',
			'read-site-file',
			array(
				'label'       => 'Read a site file (read only)',
				'description' => 'Read a file that helps an investigation and that the theme / plugin file tools cannot reach: PHP files in the WordPress root (e.g. wp-load.php, index.php), .htaccess in the root and in wp-content/uploads (any depth), and PHP files inside uploads. Returns path, size, mtime, ctime, sha256 and the content (256 KB at most). wp-config.php, .env, *.sql, backups, keys and password files are refused. Pass list="root" or list="uploads" instead of path to list the readable files with size, mtime and sha256. Every read is written to the audit trail. Read only.',
				'properties'  => array(
					'path' => $h::s_str( 'File path relative to the WordPress root, e.g. "wp-load.php", ".htaccess" or "wp-content/uploads/.htaccess".' ),
					'list' => $h::s_str( 'Instead of path: root (PHP files and .htaccess in the WordPress root) or uploads (PHP files and .htaccess inside uploads).', array( 'enum' => array( 'root', 'uploads' ) ) ),
				),
				'capability'  => 'manage_options',
				'readonly'    => true,
				'idempotent'  => true,
				'callback'    => array( __CLASS__, 'read_site_file' ),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* list-users                                                          */
	/* ------------------------------------------------------------------ */

	/** Number of unexpired sessions of a user. Only a count is read, never a token. */
	private static function session_count( int $user_id ): int {
		if ( ! class_exists( 'WP_Session_Tokens' ) ) {
			return 0;
		}
		try {
			$n = 0;
			foreach ( (array) WP_Session_Tokens::get_instance( $user_id )->get_all() as $session ) {
				if ( is_array( $session ) && isset( $session['expiration'] ) && (int) $session['expiration'] > time() ) {
					++$n;
				}
			}
			return $n;
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/** @return array<string,mixed> */
	public static function list_users( array $input ): array {
		$limit = max( 1, min( 200, (int) ( $input['limit'] ?? 50 ) ) );
		$page  = max( 1, (int) ( $input['page'] ?? 1 ) );
		$args  = array(
			'number'  => $limit,
			'paged'   => $page,
			'orderby' => 'ID',
			'order'   => 'ASC',
			'fields'  => 'all',
		);
		if ( ! empty( $input['role'] ) ) {
			$args['role'] = sanitize_key( (string) $input['role'] );
		}
		if ( ! empty( $input['search'] ) ) {
			$args['search']         = '*' . trim( (string) $input['search'], '*' ) . '*';
			$args['search_columns'] = array( 'user_login', 'user_email', 'display_name' );
		}
		$query = new WP_User_Query( $args );
		$users = (array) $query->get_results();
		$ids   = array();
		foreach ( $users as $u ) {
			$ids[] = (int) $u->ID;
		}
		$last = class_exists( 'WPMCP_Audit' ) ? WPMCP_Audit::last_logins( $ids ) : array();
		$rows = array();
		foreach ( $users as $u ) {
			$id     = (int) $u->ID;
			$reg    = strtotime( (string) $u->user_registered . ' UTC' );
			$rows[] = array(
				'id'              => $id,
				'login'           => (string) $u->user_login,
				'email'           => WPMCP_Audit::mask_email( (string) $u->user_email ),
				'roles'           => array_values( (array) $u->roles ),
				'registered'      => $reg ? gmdate( 'c', $reg ) : null,
				'last_login'      => ! empty( $last[ $id ] ) ? gmdate( 'c', (int) $last[ $id ] ) : null,
				'active_sessions' => self::session_count( $id ),
			);
		}
		return array(
			'total' => (int) $query->get_total(),
			'page'  => $page,
			'count' => count( $rows ),
			'users' => $rows,
			'note'  => 'Email addresses are partly masked. last_login comes from the audit trail (null = no sign-in recorded).',
		);
	}

	/* ------------------------------------------------------------------ */
	/* read-site-file                                                      */
	/* ------------------------------------------------------------------ */

	private static function norm( string $p ): string {
		return rtrim( str_replace( '\\', '/', $p ), '/' );
	}

	/** True when the file name is on the never-read list. */
	public static function denied_name( string $path ): bool {
		return 1 === preg_match( self::DENY_NAME, str_replace( '\\', '/', $path ) );
	}

	/**
	 * Why a path may not be read, or null when it is allowed. $root and $uploads are real paths.
	 *
	 * @param string $real    Real path of the file (symlinks resolved).
	 * @param string $root    Real path of the WordPress root.
	 * @param string $uploads Real path of the uploads folder ('' when unknown).
	 */
	public static function zone_error( string $real, string $root, string $uploads ): ?string {
		$real = self::norm( $real );
		$base = strtolower( basename( $real ) );
		$ext  = strtolower( pathinfo( $real, PATHINFO_EXTENSION ) );
		$code = array( 'php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'phps', 'inc' );
		if ( self::denied_name( $real ) ) {
			return 'This file is never readable (credentials, keys, backups, logs and database dumps are excluded).';
		}
		if ( dirname( $real ) === $root ) {
			return ( 'php' === $ext || '.htaccess' === $base ) ? null : 'In the WordPress root only *.php files and .htaccess can be read.';
		}
		if ( '' !== $uploads && 0 === strpos( $real, $uploads . '/' ) ) {
			return ( in_array( $ext, $code, true ) || '.htaccess' === $base ) ? null : 'In uploads only PHP files and .htaccess can be read.';
		}
		return 'Only PHP files in the WordPress root, .htaccess in the root or uploads, and PHP files in uploads can be read.';
	}

	/** @return array<string,mixed>|WP_Error */
	public static function read_site_file( array $input ) {
		$root    = self::norm( (string) realpath( ABSPATH ) );
		$uploads = wp_get_upload_dir();
		$up      = ! empty( $uploads['basedir'] ) ? self::norm( (string) realpath( (string) $uploads['basedir'] ) ) : '';

		if ( ! empty( $input['list'] ) ) {
			return self::list_files( (string) $input['list'], $root, $up );
		}
		$raw = isset( $input['path'] ) ? str_replace( '\\', '/', (string) $input['path'] ) : '';
		$rel = trim( $raw, ' ' );
		if ( '' === $rel ) {
			return WPMCP_Helpers::error( 'invalid_path', 'Give path (e.g. "wp-load.php") or list ("root" or "uploads").' );
		}
		if ( false !== strpos( $rel, "\0" ) || in_array( '..', explode( '/', $rel ), true ) || preg_match( '#^([a-z]:|/)#i', $rel ) ) { // Absolute paths and drive letters are never accepted.
			self::log( $rel, 'refused', 'path traversal' );
			return WPMCP_Helpers::error( 'invalid_path', 'The path must be relative to the WordPress root and cannot contain "..".', 403 );
		}
		if ( self::denied_name( $rel ) ) {
			self::log( $rel, 'refused', 'excluded file' );
			return WPMCP_Helpers::error( 'file_excluded', 'This file is never readable (wp-config.php, .env, database dumps, backups, keys and password files are excluded).', 403 );
		}
		$abs = $root . '/' . $rel;
		if ( ! file_exists( $abs ) ) {
			return WPMCP_Helpers::error( 'not_found', 'File not found: ' . $rel, 404 );
		}
		$real = self::norm( (string) realpath( $abs ) );
		if ( '' === $real || ! is_file( $real ) ) {
			return WPMCP_Helpers::error( 'not_a_file', 'Not a regular file: ' . $rel );
		}
		// The resolved path (after symlinks) is what is checked, so a link cannot lead out of the allowed places.
		if ( self::denied_name( $real ) ) {
			self::log( $rel, 'refused', 'excluded file (via link)' );
			return WPMCP_Helpers::error( 'file_excluded', 'This file is never readable (credentials, keys, backups, logs and database dumps are excluded).', 403 );
		}
		$why = self::zone_error( $real, $root, $up );
		if ( null !== $why ) {
			self::log( $rel, 'refused', 'not allowed' );
			return WPMCP_Helpers::error( 'file_not_allowed', $why, 403 );
		}
		$size = (int) filesize( $real );
		if ( $size > self::MAX_BYTES ) {
			self::log( $rel, 'refused', 'too large' );
			return WPMCP_Helpers::error( 'too_large', sprintf( 'File is %d bytes; the limit is %d bytes.', $size, self::MAX_BYTES ), 413 );
		}
		$content = (string) file_get_contents( $real ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( false !== strpos( $content, "\0" ) ) {
			self::log( $rel, 'refused', 'binary' );
			return WPMCP_Helpers::error( 'binary', 'Binary files cannot be read.' );
		}
		if ( preg_match( self::SECRET_CONTENT, $content ) ) {
			self::log( $rel, 'refused', 'credentials inside' );
			return WPMCP_Helpers::error( 'file_excluded', 'This file defines database credentials or salts and is not readable.', 403 );
		}
		$sha = hash( 'sha256', $content );
		self::log( $rel, 'ok', 'sha256 ' . substr( $sha, 0, 16 ) );
		$ctime = (int) @filectime( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return array(
			'path'    => $rel,
			'size'    => strlen( $content ),
			'lines'   => substr_count( $content, "\n" ) + ( '' !== $content && "\n" !== substr( $content, -1 ) ? 1 : 0 ),
			'mtime'   => gmdate( 'c', (int) filemtime( $real ) ),
			'ctime'   => $ctime ? gmdate( 'c', $ctime ) : null,
			'sha256'  => $sha,
			'content' => $content,
		);
	}

	/** @return array<string,mixed>|WP_Error */
	private static function list_files( string $which, string $root, string $uploads ) {
		$rows = array();
		$add  = static function ( string $real ) use ( &$rows, $root ): void {
			if ( preg_match( self::SECRET_CONTENT, (string) @file_get_contents( $real, false, null, 0, 65536 ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
				return; // Holds credentials: not listed, not readable.
			}
			$rel = ltrim( substr( $real, strlen( $root ) ), '/' );
			$sz  = (int) @filesize( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$ct  = (int) @filectime( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$rows[] = array(
				'path'   => $rel,
				'size'   => $sz,
				'mtime'  => gmdate( 'c', (int) @filemtime( $real ) ), // phpcs:ignore WordPress.PHP.NoSilencedErrors
				'ctime'  => $ct ? gmdate( 'c', $ct ) : null,
				'sha256' => $sz <= self::MAX_BYTES ? (string) hash_file( 'sha256', $real ) : null,
			);
		};
		if ( 'root' === $which ) {
			foreach ( array_merge( (array) glob( $root . '/*.php' ), (array) glob( $root . '/.htaccess' ) ) as $f ) {
				$f = self::norm( (string) realpath( $f ) );
				if ( is_file( $f ) && null === self::zone_error( $f, $root, $uploads ) ) {
					$add( $f );
				}
			}
		} elseif ( 'uploads' === $which && '' !== $uploads ) {
			$tmo = false;
			foreach ( WPMCP_Integrity::walk( $uploads, $uploads, microtime( true ) + 15.0, 3000, array(), $tmo ) as $rel ) {
				$f = $uploads . '/' . $rel;
				if ( ( preg_match( '/\.(?:php\d?|phtml|phps|inc)$/i', $rel ) || '.htaccess' === strtolower( basename( $rel ) ) ) && null === self::zone_error( $f, $root, $uploads ) ) {
					$add( $f );
				}
				if ( count( $rows ) >= 500 ) {
					break;
				}
			}
		} else {
			return WPMCP_Helpers::error( 'invalid_list', 'list must be "root" or "uploads".' );
		}
		self::log( 'list:' . $which, 'ok', count( $rows ) . ' files' );
		return array( 'list' => $which, 'count' => count( $rows ), 'files' => $rows );
	}

	/** Every read, and every refusal, goes into the audit trail. */
	private static function log( string $object, string $result, string $detail ): void {
		if ( class_exists( 'WPMCP_Audit' ) ) {
			WPMCP_Audit::record( 'wp', 'site_file_read', array( 'object' => $object, 'detail' => $detail, 'result' => $result ) );
		}
	}
}
