<?php
/**
 * File integrity and suspicious-code indicators. Read-only.
 *
 * check-integrity compares WordPress core files and plugins hosted on wordpress.org with the official checksums,
 * so an edited, missing or extra file stands out. scan-suspicious looks for common signs of a compromised site:
 * PHP inside the uploads folder, webshell-style code, recently changed code files, new administrator accounts.
 *
 * This is a set of indicators for a person (or an AI) to review. It is NOT an antivirus: it can miss things and it
 * can flag harmless code. Use a dedicated scanner as well.
 *
 * Optional add-on (v0.15.0). To drop it: remove the require in wp-mcp-tools.php and the entry in class-plugin.php.
 *
 * @package WPMCPTools
 */

defined( 'ABSPATH' ) || exit;

final class WPMCP_Integrity {

	/** Code-like file extensions. */
	const CODE_EXT = array( 'php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'phps', 'phar', 'inc' );

	/** Largest file read for pattern matching (bytes). */
	const MAX_READ = 1048576;

	public static function register(): void {
		$h = 'WPMCP_Helpers';
		WPMCP_Registry::add_group(
			'security',
			array(
				'label'       => 'Security checks',
				'description' => 'Read-only file integrity, suspicious-code indicators, file change watch and site health',
			)
		);
		WPMCP_Registry::add(
			'security',
			'check-integrity',
			array(
				'label'       => 'Check file integrity',
				'description' => 'Compare WordPress core files and wordpress.org plugins with the official checksums. Reports modified, missing and unknown files. When the core checksums cannot be fetched (offline, HTTP error, none published for this version) it retries, falls back to the cached checksums of the exact same version, and otherwise returns core.status "unverified" with a reason (offline, no_published_checksums, http_error). Plugins not hosted on wordpress.org (premium, custom) cannot be verified and are listed as such. This plugin itself (folder slug wp-mcp-tools) is checked against the signed checksums.json shipped in its release: status "verified" or "modified". Pass plugins (folder slugs) to limit; stops after about 25 seconds and says what was skipped. Report only.',
				'properties'  => array(
					'core'    => $h::s_bool( 'Check core files (default true).', true ),
					'plugins' => $h::s_list( 'Plugin folder slugs to check (default: all installed).' ),
				),
				'capability'  => 'manage_options',
				'readonly'    => true,
				'idempotent'  => true,
				'callback'    => array( __CLASS__, 'check_integrity' ),
			)
		);
		WPMCP_Registry::add(
			'security',
			'scan-suspicious',
			array(
				'label'       => 'Scan for suspicious code',
				'description' => 'Look for signs of a compromised site: PHP files in uploads, .htaccess in uploads that allow or force PHP (the lines are quoted; one that blocks PHP is benign), webshell-style code (eval of decoded data, code run from request input), unknown PHP files in the WordPress root, inactive themes with risky code (eval, base64_decode, gzinflate, $_REQUEST, routes / AJAX / abilities without a capability check), recently modified code files (grouped by directory; whole-directory changes at one time look like an update), new administrator accounts, and plugins listed as active whose files are missing. Indicators to review, not a verdict: legitimate code can match, and malware can be missed. Pass days (default 7) for "recent", detail=true for the full file list. Stops after about 25 seconds. Report only.',
				'properties'  => array(
					'days'     => $h::s_int( 'What counts as recently modified / new (default 7).' ),
					'max_files' => $h::s_int( 'Most code files to read (default 20000).' ),
					'detail'   => $h::s_bool( 'Return every recently modified file inside each directory group (default false: counts, time range and a few samples).' ),
				),
				'capability'  => 'manage_options',
				'readonly'    => true,
				'idempotent'  => true,
				'callback'    => array( __CLASS__, 'scan_suspicious' ),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Shared                                                              */
	/* ------------------------------------------------------------------ */

	private static function deadline( float $seconds = 25.0 ): float {
		return microtime( true ) + $seconds;
	}

	/** @return string Normalised path with forward slashes. */
	private static function norm( string $path ): string {
		return str_replace( '\\', '/', $path );
	}

	/**
	 * All files under a directory, relative to $base, with forward slashes. Symlinks are not followed.
	 *
	 * @param string   $dir       Directory.
	 * @param string   $base      Prefix removed from the paths.
	 * @param float    $deadline  microtime() to stop at.
	 * @param int      $limit     Most files returned.
	 * @param string[] $skip_dirs Directory names to skip.
	 * @param bool     $timed_out Set when the deadline stopped the walk.
	 * @return string[]
	 */
	public static function walk( string $dir, string $base, float $deadline, int $limit, array $skip_dirs, bool &$timed_out ): array {
		$out = array();
		if ( ! is_dir( $dir ) ) {
			return $out;
		}
		try {
			$it = new RecursiveIteratorIterator(
				new RecursiveCallbackFilterIterator(
					new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
					static function ( $current ) use ( $skip_dirs ) {
						if ( $current->isLink() ) {
							return false;
						}
						return ! ( $current->isDir() && in_array( $current->getFilename(), $skip_dirs, true ) );
					}
				)
			);
		} catch ( \Throwable $e ) {
			return $out;
		}
		$base = rtrim( self::norm( $base ), '/' ) . '/';
		foreach ( $it as $file ) {
			if ( microtime( true ) > $deadline ) {
				$timed_out = true;
				break;
			}
			if ( ! $file->isFile() ) {
				continue;
			}
			$path  = self::norm( $file->getPathname() );
			$out[] = 0 === strpos( $path, $base ) ? substr( $path, strlen( $base ) ) : $path;
			if ( count( $out ) >= $limit ) {
				$timed_out = true;
				break;
			}
		}
		return $out;
	}

	private static function is_code( string $path ): bool {
		return in_array( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), self::CODE_EXT, true );
	}

	/* ------------------------------------------------------------------ */
	/* check-integrity                                                     */
	/* ------------------------------------------------------------------ */

	public static function check_integrity( array $input ) {
		$deadline = self::deadline();
		$out      = array( 'complete' => true, 'skipped' => array() );
		if ( ! isset( $input['core'] ) || ! empty( $input['core'] ) ) {
			$out['core'] = self::check_core( $deadline );
			if ( ! empty( $out['core']['timed_out'] ) ) {
				$out['complete'] = false;
			}
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$want = array();
		foreach ( (array) ( $input['plugins'] ?? array() ) as $s ) {
			$want[] = sanitize_file_name( (string) $s );
			if ( 'wp-mcp-tools' === (string) $s ) {
				$want[] = self::self_slug(); // The plugin may live in a differently named folder.
			}
		}
		$out['plugins'] = array();
		$done           = array();
		foreach ( get_plugins() as $file => $data ) {
			$slug = dirname( $file );
			if ( '.' === $slug || isset( $done[ $slug ] ) || ( $want && ! in_array( $slug, $want, true ) ) ) {
				continue; // Single-file plugins cannot be checked by folder.
			}
			$done[ $slug ] = true;
			if ( microtime( true ) > $deadline ) {
				$out['skipped'][] = $slug;
				$out['complete']  = false;
				continue;
			}
			$out['plugins'][] = $slug === self::self_slug() ? self::check_self( $deadline ) : self::check_plugin( $slug, (string) $data['Version'], $deadline );
		}
		$bad  = 0;
		$self = null;
		foreach ( $out['plugins'] as $p ) {
			$bad += 'modified' === $p['status'] ? 1 : 0;
			if ( self::self_slug() === $p['slug'] ) {
				$self = $p['status'];
			}
		}
		$out['summary'] = array(
			'core_ok'            => isset( $out['core'] ) ? ! empty( $out['core']['ok'] ) : null,
			'core_status'        => isset( $out['core'] ) ? $out['core']['status'] : null,
			'self_status'        => $self,
			'plugins_modified'   => $bad,
			'plugins_unverifiable' => count( array_filter( $out['plugins'], static function ( $p ) { return 'unverifiable' === $p['status']; } ) ),
		);
		return $out;
	}

	/** Core file names in the WordPress root, for when no checksums are available at all. */
	const ROOT_CORE = array( 'index.php', 'wp-activate.php', 'wp-blog-header.php', 'wp-comments-post.php', 'wp-config-sample.php', 'wp-config.php', 'wp-cron.php', 'wp-links-opml.php', 'wp-load.php', 'wp-login.php', 'wp-mail.php', 'wp-settings.php', 'wp-signup.php', 'wp-trackback.php', 'xmlrpc.php' );

	const CORE_SUMS_OPT = 'wpmcp_core_sums';

	/**
	 * Official core checksums for a version. Tries the network (twice), then the copy saved by the last success
	 * for the same version. Never returns checksums of another version.
	 *
	 * @return array{sums:?array<string,string>,source:string,reason:string,cached_at:int,locale:string}
	 */
	public static function core_checksums( string $version, string $locale, bool $network = true ): array {
		$reason  = 'offline';
		$locales = $network ? array( $locale ) : array();
		for ( $k = 0; $k < count( $locales ); $k++ ) {
			$loc = $locales[ $k ];
			for ( $try = 0; $try < 2; $try++ ) {
				$res = wp_remote_get( 'https://api.wordpress.org/core/checksums/1.0/?version=' . rawurlencode( $version ) . '&locale=' . rawurlencode( $loc ), array( 'timeout' => 8 ) );
				if ( is_wp_error( $res ) ) {
					$reason = 'offline';
					continue;
				}
				if ( 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
					$reason = 'http_error';
					continue;
				}
				$j = json_decode( (string) wp_remote_retrieve_body( $res ), true );
				if ( is_array( $j ) && ! empty( $j['checksums'] ) && is_array( $j['checksums'] ) ) {
					update_option( self::CORE_SUMS_OPT, array( 'version' => $version, 'locale' => $loc, 't' => time(), 'sums' => $j['checksums'] ), false );
					return array( 'sums' => $j['checksums'], 'source' => 'network', 'reason' => '', 'cached_at' => 0, 'locale' => $loc );
				}
				$reason = 'no_published_checksums';
				if ( 'en_US' !== $loc && ! in_array( 'en_US', $locales, true ) ) {
					$locales[] = 'en_US'; // The locale may simply have no checksums yet.
				}
				break;
			}
		}
		$c = get_option( self::CORE_SUMS_OPT, array() );
		if ( is_array( $c ) && ( $c['version'] ?? '' ) === $version && is_array( $c['sums'] ?? null ) && $c['sums'] ) {
			return array( 'sums' => $c['sums'], 'source' => 'cache', 'reason' => $reason, 'cached_at' => (int) ( $c['t'] ?? 0 ), 'locale' => (string) ( $c['locale'] ?? '' ) );
		}
		return array( 'sums' => null, 'source' => 'none', 'reason' => $reason, 'cached_at' => 0, 'locale' => $locale );
	}

	private static function reason_note( string $reason ): string {
		$notes = array(
			'offline'                => 'Could not reach api.wordpress.org (offline or blocked) and no saved checksums for this exact version exist yet. Run the check once while the site is online and clean to save them.',
			'http_error'             => 'api.wordpress.org answered with an error and no saved checksums for this exact version exist yet.',
			'no_published_checksums' => 'WordPress.org publishes no checksums for this version (development, beta, release candidate or custom build) and none are saved.',
		);
		return $notes[ $reason ] ?? 'The official checksums could not be obtained.';
	}

	/** @return array<string,mixed> */
	private static function check_core( float $deadline ): array {
		global $wp_version;
		$locale = function_exists( 'get_locale' ) ? get_locale() : 'en_US';
		$got    = self::core_checksums( (string) $wp_version, $locale );
		$sums   = $got['sums'];
		if ( ! is_array( $sums ) ) {
			return array(
				'ok'      => null,
				'status'  => 'unverified',
				'reason'  => $got['reason'],
				'version' => $wp_version,
				'locale'  => $locale,
				'note'    => self::reason_note( $got['reason'] ),
			);
		}
		$modified = array();
		$missing  = array();
		$timeout  = false;
		foreach ( $sums as $rel => $md5 ) {
			if ( 0 === strpos( $rel, 'wp-content/' ) ) {
				continue; // Bundled themes and plugins may be removed on purpose.
			}
			if ( microtime( true ) > $deadline ) {
				$timeout = true;
				break;
			}
			$path = ABSPATH . $rel;
			if ( ! file_exists( $path ) ) {
				$missing[] = $rel;
			} elseif ( md5_file( $path ) !== $md5 ) {
				$modified[] = $rel;
			}
		}
		// Extra files inside wp-admin and wp-includes, and extra PHP files in the root.
		$unknown = array();
		if ( ! $timeout ) {
			$tmo = false;
			foreach ( array( 'wp-admin', 'wp-includes' ) as $dir ) {
				foreach ( self::walk( ABSPATH . $dir, ABSPATH, $deadline, 20000, array(), $tmo ) as $rel ) {
					if ( ! isset( $sums[ $rel ] ) && false === strpos( $rel, '/languages/' ) ) {
						$unknown[] = $rel;
					}
				}
			}
			foreach ( (array) glob( ABSPATH . '*.php' ) as $f ) {
				$rel = basename( $f );
				if ( ! isset( $sums[ $rel ] ) && 'wp-config.php' !== $rel ) {
					$unknown[] = $rel;
				}
			}
			$timeout = $tmo;
		}
		$out = array(
			'ok'        => ! $modified && ! $missing && ! $unknown && ! $timeout,
			'status'    => $timeout ? 'incomplete' : ( ( $modified || $missing || $unknown ) ? 'modified' : 'ok' ),
			'version'   => $wp_version,
			'locale'    => $locale,
			'checksums' => 'cache' === $got['source'] ? 'saved copy for this exact version (' . gmdate( 'c', $got['cached_at'] ) . '); live fetch failed: ' . $got['reason'] : 'wordpress.org',
			'modified'  => array_slice( $modified, 0, 100 ),
			'missing'   => array_slice( $missing, 0, 100 ),
			'unknown'   => array_slice( $unknown, 0, 100 ),
			'timed_out' => $timeout,
		);
		return $out;
	}

	/** Folder name of this plugin (normally "wp-mcp-tools"). */
	public static function self_slug(): string {
		return basename( rtrim( str_replace( '\\', '/', WPMCP_DIR ), '/' ) );
	}

	/**
	 * This plugin against the signed checksums.json that its release ships. Not an official download: it proves
	 * the files still match what the release listed, and that the list itself was signed by the author's key.
	 *
	 * @return array<string,mixed> status verified | modified | unverifiable.
	 */
	public static function check_self( float $deadline ): array {
		$dir = rtrim( str_replace( '\\', '/', WPMCP_DIR ), '/' );
		$row = array( 'slug' => self::self_slug(), 'version' => WPMCP_VERSION, 'status' => 'unverifiable', 'source' => 'checksums.json shipped with the release' );
		$file = $dir . '/checksums.json';
		if ( ! is_readable( $file ) ) {
			$row['note'] = 'No checksums.json in this copy (a development or manually built copy). Releases built by the release workflow include it.';
			return $row;
		}
		$j = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! is_array( $j ) || ! is_array( $j['files'] ?? null ) ) {
			$row['note'] = 'checksums.json cannot be read.';
			return $row;
		}
		$pem = class_exists( 'WPMCP_Updater' ) ? WPMCP_Updater::public_key() : '';
		if ( '' !== $pem ) {
			$sig = $file . '.sig';
			if ( ! is_readable( $sig ) ) {
				$row['signature'] = 'missing';
				$row['note']      = 'checksums.json has no signature, so the list itself cannot be trusted.';
				return $row;
			}
			$valid            = WPMCP_Updater::verify_file( $file, (string) file_get_contents( $sig ), $pem ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$row['signature'] = $valid ? 'valid' : 'invalid';
			if ( ! $valid ) {
				$row['status'] = 'modified';
				$row['note']   = 'The signature of checksums.json does not match: the list was changed after the release was signed.';
				return $row;
			}
		} else {
			$row['signature'] = 'not_applicable';
		}
		$row['release_version'] = (string) ( $j['version'] ?? '' );
		$modified = array();
		$missing  = array();
		foreach ( $j['files'] as $rel => $sha ) {
			if ( microtime( true ) > $deadline ) {
				$row['note'] = 'Stopped early (time limit).';
				break;
			}
			$rel = (string) $rel;
			if ( '' === $rel || false !== strpos( $rel, '..' ) ) {
				continue;
			}
			$path = $dir . '/' . $rel;
			if ( ! is_file( $path ) ) {
				$missing[] = $rel;
			} elseif ( ! hash_equals( (string) $sha, (string) hash_file( 'sha256', $path ) ) ) {
				$modified[] = $rel;
			}
		}
		$unknown = array();
		$tmo     = false;
		foreach ( self::walk( $dir, $dir, $deadline, 20000, array( '.git' ), $tmo ) as $rel ) {
			if ( ! isset( $j['files'][ $rel ] ) && 'checksums.json' !== $rel && 'checksums.json.sig' !== $rel ) {
				$unknown[] = $rel;
			}
		}
		$mismatch = '' !== $row['release_version'] && WPMCP_VERSION !== $row['release_version'];
		$row['status']   = ( $modified || $missing || $unknown || $mismatch ) ? 'modified' : 'verified';
		$row['modified'] = array_slice( $modified, 0, 50 );
		$row['missing']  = array_slice( $missing, 0, 50 );
		$row['unknown']  = array_slice( $unknown, 0, 50 );
		if ( $mismatch ) {
			$row['note'] = 'checksums.json is for version ' . $row['release_version'] . ' but this plugin reports ' . WPMCP_VERSION . '.';
		}
		return $row;
	}

	/** @return array<string,mixed> */
	private static function check_plugin( string $slug, string $version, float $deadline ): array {
		$row = array( 'slug' => $slug, 'version' => $version, 'status' => 'unverifiable' );
		$key = 'wpmcp_sum_' . md5( $slug . '|' . $version );
		$sum = get_transient( $key );
		if ( false === $sum ) {
			$res = wp_remote_get( 'https://downloads.wordpress.org/plugin-checksums/' . rawurlencode( $slug ) . '/' . rawurlencode( $version ) . '.json', array( 'timeout' => 10 ) );
			$sum = array();
			if ( ! is_wp_error( $res ) && 200 === wp_remote_retrieve_response_code( $res ) ) {
				$j = json_decode( wp_remote_retrieve_body( $res ), true );
				if ( is_array( $j ) && is_array( $j['files'] ?? null ) ) {
					$sum = $j['files'];
				}
			}
			set_transient( $key, $sum, 12 * HOUR_IN_SECONDS );
		}
		if ( ! $sum ) {
			$row['note'] = 'Not on wordpress.org (premium or custom), or this version has no published checksums.';
			return $row;
		}
		$dir      = WP_PLUGIN_DIR . '/' . $slug;
		$modified = array();
		$missing  = array();
		foreach ( $sum as $rel => $info ) {
			$want = is_array( $info ) ? ( $info['md5'] ?? '' ) : $info;
			$want = is_array( $want ) ? $want : array( $want );
			$path = $dir . '/' . $rel;
			if ( ! file_exists( $path ) ) {
				$missing[] = $rel;
			} elseif ( ! in_array( md5_file( $path ), $want, true ) ) {
				$modified[] = $rel;
			}
		}
		$unknown = array();
		$tmo     = false;
		foreach ( self::walk( $dir, $dir, $deadline, 20000, array(), $tmo ) as $rel ) {
			if ( ! isset( $sum[ $rel ] ) && self::is_code( $rel ) ) {
				$unknown[] = $rel;
			}
		}
		$row['status']   = ( $modified || $missing || $unknown ) ? 'modified' : 'ok';
		$row['modified'] = array_slice( $modified, 0, 50 );
		$row['missing']  = array_slice( $missing, 0, 50 );
		$row['unknown']  = array_slice( $unknown, 0, 50 );
		return $row;
	}

	/* ------------------------------------------------------------------ */
	/* scan-suspicious                                                     */
	/* ------------------------------------------------------------------ */

	/** @return array<string,array{0:string,1:string}> name => [severity, regex] */
	public static function patterns(): array {
		return array(
			'eval_decode'       => array( 'high', '/\beval\s*\(\s*(?:@\s*)?(?:base64_decode|gzinflate|gzuncompress|str_rot13|gzdecode)\s*\(/i' ),
			'eval_input'        => array( 'high', '/\b(?:eval|assert)\s*\(\s*(?:@\s*)?\$_(?:POST|GET|REQUEST|COOKIE|SERVER)\b/i' ),
			'input_as_function' => array( 'high', '/\$_(?:POST|GET|REQUEST|COOKIE)\s*\[[^\]]+\]\s*\(/' ),
			'exec_input'        => array( 'high', '/\b(?:system|shell_exec|passthru|exec|popen|proc_open)\s*\(\s*\$_(?:POST|GET|REQUEST|COOKIE)\b/i' ),
			'webshell_name'     => array( 'high', '/\b(?:c99shell|r57shell|b374k|FilesMan|WSO\s*Shell|Web\s*Shell\s*by)\b/i' ),
			'long_base64_blob'  => array( 'medium', '/base64_decode\s*\(\s*[\'"][A-Za-z0-9+\/=]{300,}/' ),
			'chr_chain'         => array( 'medium', '/(?:chr\s*\(\s*\d+\s*\)\s*\.\s*){8,}/i' ),
			'create_function'   => array( 'medium', '/\bcreate_function\s*\(/i' ),
		);
	}

	/** Findings in one block of PHP source. @return array<int,array{pattern:string,severity:string,line:int,snippet:string}> */
	public static function scan_source( string $src ): array {
		$found = array();
		foreach ( self::patterns() as $name => $p ) {
			if ( preg_match( $p[1], $src, $m, PREG_OFFSET_CAPTURE ) ) {
				$line    = 1 + substr_count( substr( $src, 0, (int) $m[0][1] ), "\n" );
				$snippet = preg_replace( '/[^\x20-\x7E]/', '', substr( $m[0][0], 0, 80 ) );
				$found[] = array( 'pattern' => $name, 'severity' => $p[0], 'line' => $line, 'snippet' => $snippet );
			}
		}
		$e = self::find_preg_e( $src );
		if ( $e ) {
			$found[] = array( 'pattern' => 'preg_e_modifier', 'severity' => 'high', 'line' => $e['line'], 'snippet' => $e['snippet'] );
		}
		return $found;
	}

	/**
	 * preg_replace() with the removed /e modifier (code execution). Only a real "e" in the regex flags counts:
	 * the string literal is read, its delimiters found, and the flags after the closing delimiter checked.
	 *
	 * @return array{line:int,snippet:string}|null
	 */
	public static function find_preg_e( string $src ): ?array {
		if ( ! preg_match_all( '/\bpreg_replace\s*\(\s*([\'"])/i', $src, $m, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		$pairs = array( '(' => ')', '[' => ']', '{' => '}', '<' => '>' );
		$n     = strlen( $src );
		foreach ( $m[0] as $i => $hit ) {
			$quote = $m[1][ $i ][0];
			$start = $hit[1] + strlen( $hit[0] );
			$lit   = '';
			$j     = $start;
			while ( $j < $n && $j < $start + 400 ) {
				$c = $src[ $j ];
				if ( '\\' === $c ) {
					$lit .= $c . ( $src[ $j + 1 ] ?? '' );
					$j   += 2;
					continue;
				}
				if ( $c === $quote ) {
					break;
				}
				$lit .= $c;
				++$j;
			}
			if ( $j >= $n || $src[ $j ] !== $quote || strlen( $lit ) < 3 ) {
				continue; // Unterminated or too long to be a plain pattern.
			}
			$delim = $lit[0];
			if ( ctype_alnum( $delim ) || '\\' === $delim || ctype_space( $delim ) ) {
				continue;
			}
			$close = $pairs[ $delim ] ?? $delim;
			$end   = strrpos( $lit, $close );
			if ( false === $end || 0 === $end ) {
				continue;
			}
			$flags = substr( $lit, $end + 1 );
			if ( '' !== $flags && preg_match( '/^[a-zA-Z]+$/', $flags ) && false !== strpos( $flags, 'e' ) ) {
				return array(
					'line'    => 1 + substr_count( substr( $src, 0, (int) $hit[1] ), "\n" ),
					'snippet' => (string) preg_replace( '/[^\x20-\x7E]/', '', substr( $src, (int) $hit[1], 80 ) ),
				);
			}
		}
		return null;
	}

	/* ------------------------------------------------------------------ */
	/* .htaccess in uploads                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * What an .htaccess does about PHP. "suspicious" = it allows or forces PHP (AddHandler / SetHandler to PHP,
	 * AddType application/x-httpd-php, php_value / php_flag, auto_prepend_file, auto_append_file). "blocks_php" =
	 * it stops PHP from running (php_flag engine off, SetHandler None, RemoveHandler, a FilesMatch for .php that
	 * denies access): normal and wanted in uploads. "neutral" = nothing about PHP.
	 *
	 * @return array{verdict:string,lines:string[]} The lines that decide the verdict, trimmed.
	 */
	public static function classify_htaccess( string $txt ): array {
		$bad   = array();
		$good  = array();
		$clean = static function ( string $l ): string {
			return substr( (string) preg_replace( '/[^\x20-\x7E]/', '', trim( $l ) ), 0, 200 );
		};
		foreach ( preg_split( '/\r\n|\r|\n/', $txt ) as $line ) {
			$l = trim( $line );
			if ( '' === $l || '#' === $l[0] ) {
				continue;
			}
			if ( preg_match( '/^php_(?:admin_)?flag\s+engine\s+(?:off|0)\b/i', $l ) || preg_match( '/^SetHandler\s+none\b/i', $l ) || preg_match( '/^RemoveHandler\b/i', $l ) || preg_match( '/^RemoveType\b/i', $l ) || preg_match( '/^AddHandler\s+(?:cgi-script|default-handler|text\/plain)\b/i', $l ) || preg_match( '/^AddType\s+text\/plain\b/i', $l ) || preg_match( '/^Options\s+.*-ExecCGI/i', $l ) ) {
				$good[] = $clean( $l );
				continue;
			}
			if (
				preg_match( '/^(?:AddHandler|SetHandler)\s+\S+/i', $l )
				|| preg_match( '/^(?:AddType|ForceType)\s+application\/x-httpd-php/i', $l )
				|| preg_match( '/^php_(?:admin_)?(?:value|flag)\s+/i', $l )
				|| preg_match( '/\bauto_(?:prepend|append)_file\b/i', $l )
			) {
				$bad[] = $clean( $l );
			}
		}
		// <FilesMatch "\.php$"> ... Require all denied / Deny from all ... </FilesMatch>
		if ( preg_match_all( '/<FilesMatch\b[^>\n]*php[^>\n]*>(.*?)<\/FilesMatch>/is', $txt, $blocks, PREG_SET_ORDER ) ) {
			foreach ( $blocks as $b ) {
				if ( preg_match( '/^\s*(?:Require\s+all\s+denied|Deny\s+from\s+all)\b/im', $b[1] ) ) {
					$first  = trim( strtok( $b[0], "\n" ) );
					$good[] = $clean( $first ) . ' ... deny';
				}
			}
		}
		if ( $bad ) {
			return array( 'verdict' => 'suspicious', 'lines' => array_slice( $bad, 0, 10 ) );
		}
		if ( $good ) {
			return array( 'verdict' => 'blocks_php', 'lines' => array_slice( $good, 0, 10 ) );
		}
		return array( 'verdict' => 'neutral', 'lines' => array() );
	}

	/* ------------------------------------------------------------------ */
	/* Inactive themes                                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * Risky constructs in the PHP of a theme that is not active. Code there never runs for visitors, so anything
	 * that is wired to run (routes, AJAX, abilities) or hides code is worth a look.
	 *
	 * @return array{tags:string[],gaps:string[]} tags = code smells, gaps = entry points without a capability check.
	 */
	public static function scan_inactive_theme_source( string $src ): array {
		$tags = array();
		$gaps = array();
		foreach ( array(
			'eval'           => '/(?<![\w>:$])eval\s*\(/i',
			'base64_decode'  => '/\bbase64_decode\s*\(/i',
			'gzinflate'      => '/\bgzinflate\s*\(/i',
			'$_REQUEST'      => '/\$_REQUEST\b/',
		) as $tag => $re ) {
			if ( preg_match( $re, $src ) ) {
				$tags[] = $tag;
			}
		}
		if ( preg_match_all( '/\bregister_rest_route\s*\(/i', $src, $m, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m[0] as $hit ) {
				$win = substr( $src, (int) $hit[1], 1200 );
				if ( ! preg_match( '/permission_callback/', $win ) || preg_match( '/permission_callback[\'"]?\s*=>\s*[\'"]?__return_true/', $win ) ) {
					$gaps[] = 'rest_route_without_permission_check';
					break;
				}
			}
		}
		if ( preg_match_all( '/\bwp_register_ability\s*\(/i', $src, $m, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m[0] as $hit ) {
				$win = substr( $src, (int) $hit[1], 2500 );
				if ( ! preg_match( '/permission_callback/', $win ) || preg_match( '/permission_callback[\'"]?\s*=>\s*[\'"]?__return_true/', $win ) ) {
					$gaps[] = 'ability_without_permission_check';
					break;
				}
			}
		}
		if ( preg_match( '/[\'"]wp_ajax_nopriv_/', $src ) ) {
			$gaps[] = 'unauthenticated_ajax_action';
		} elseif ( preg_match( '/[\'"]wp_ajax_/', $src ) && ! preg_match( '/current_user_can|check_ajax_referer|wp_verify_nonce/', $src ) ) {
			$gaps[] = 'ajax_action_without_capability_or_nonce_check';
		}
		return array( 'tags' => $tags, 'gaps' => array_values( array_unique( $gaps ) ) );
	}

	/* ------------------------------------------------------------------ */
	/* Grouping                                                            */
	/* ------------------------------------------------------------------ */

	/** Directory a path is reported under: the plugin / theme folder, otherwise its own directory. */
	public static function group_dir( string $path ): string {
		$p = explode( '/', ltrim( str_replace( '\\', '/', $path ), '/' ) );
		$i = array_search( 'plugins', $p, true );
		$t = array_search( 'themes', $p, true );
		$m = array_search( 'mu-plugins', $p, true );
		foreach ( array( $i, $t, $m ) as $at ) {
			if ( false !== $at && isset( $p[ $at + 1 ] ) && count( $p ) > $at + 2 && 'wp-content' === ( $p[ $at - 1 ] ?? '' ) ) {
				return implode( '/', array_slice( $p, 0, $at + 2 ) );
			}
		}
		array_pop( $p );
		return implode( '/', $p );
	}

	/**
	 * Group changed files by directory.
	 *
	 * "whole_directory" is true when every code file of the directory changed at (nearly) the same moment, which
	 * is what an update or an install looks like; a lone odd file among old ones is more interesting.
	 *
	 * @param array<int,array{path:string,mtime:int,size:int,extra?:array<string,mixed>}> $rows   Changed files.
	 * @param array<string,int>                                                          $totals Code files per directory (all, changed or not).
	 * @param bool                                                                       $detail Include every file.
	 * @param int                                                                        $window Seconds that count as "the same moment".
	 * @return array<int,array<string,mixed>> Biggest groups first.
	 */
	public static function group_files( array $rows, array $totals, bool $detail, int $window = 600 ): array {
		$by = array();
		foreach ( $rows as $r ) {
			$by[ self::group_dir( $r['path'] ) ][] = $r;
		}
		$out = array();
		foreach ( $by as $dir => $list ) {
			usort( $list, static function ( $a, $b ) { return $b['mtime'] <=> $a['mtime']; } );
			$min   = min( array_column( $list, 'mtime' ) );
			$max   = max( array_column( $list, 'mtime' ) );
			$total = max( count( $list ), (int) ( $totals[ $dir ] ?? count( $list ) ) );
			$fmt   = static function ( array $r ): array {
				return array( 'path' => $r['path'], 'size' => $r['size'], 'mtime' => gmdate( 'c', $r['mtime'] ) ) + ( $r['extra'] ?? array() );
			};
			$whole = count( $list ) >= 3 && count( $list ) >= $total && ( $max - $min ) <= $window;
			$g     = array(
				'dir'             => '' === $dir ? '(root)' : $dir,
				'file_count'      => count( $list ),
				'code_files_in_dir' => $total,
				'mtime_min'       => gmdate( 'c', $min ),
				'mtime_max'       => gmdate( 'c', $max ),
				'whole_directory' => $whole,
				'looks_like'      => $whole ? 'a plugin / theme update or install (every file changed within ' . max( 1, (int) ceil( ( $max - $min ) / 60 ) ) . ' min)' : ( count( $list ) >= 5 && ( $max - $min ) <= $window ? 'a batch write' : 'individual edits' ),
				'sample_files'    => array_map( $fmt, array_slice( $list, 0, 5 ) ),
			);
			if ( $detail ) {
				$g['files'] = array_map( $fmt, $list );
			}
			$out[] = $g;
		}
		usort( $out, static function ( $a, $b ) { return $b['file_count'] <=> $a['file_count']; } );
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* scan-suspicious                                                     */
	/* ------------------------------------------------------------------ */

	public static function scan_suspicious( array $input ) {
		$deadline  = self::deadline();
		$days      = max( 1, min( 90, (int) ( $input['days'] ?? 7 ) ) );
		$max_files = max( 100, min( 50000, (int) ( $input['max_files'] ?? 20000 ) ) );
		$detail    = ! empty( $input['detail'] );
		$since     = time() - $days * DAY_IN_SECONDS;
		$findings  = array();
		$add       = static function ( string $severity, string $type, string $where, string $detail_text = '' ) use ( &$findings ) {
			$findings[] = array( 'severity' => $severity, 'type' => $type, 'where' => $where, 'detail' => $detail_text );
		};
		$timed_out = false;
		$content   = self::norm( WP_CONTENT_DIR );
		$abs       = self::norm( ABSPATH );
		$uploads   = wp_get_upload_dir();
		$upload_base = self::norm( (string) $uploads['basedir'] );
		// This file holds the signature list ("c99shell", ...), so it would flag itself.
		$self_file = self::norm( (string) realpath( __FILE__ ) );

		$files = self::walk( WP_CONTENT_DIR, WP_CONTENT_DIR, $deadline, $max_files, array( 'node_modules', '.git', 'cache', 'upgrade', 'backups' ), $timed_out );
		$scanned = 0;
		$recent  = array();
		$totals  = array();
		$skipped_self = false;
		foreach ( $files as $rel ) {
			$path = $content . '/' . $rel;
			$base = basename( $rel );
			$in_uploads = 0 === strpos( $path, $upload_base . '/' );
			if ( $in_uploads && '.htaccess' === strtolower( $base ) ) {
				$txt = (string) @file_get_contents( $path, false, null, 0, 20000 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				$cls = self::classify_htaccess( $txt );
				if ( 'suspicious' === $cls['verdict'] ) {
					$add( 'high', 'htaccess_php_handler', 'wp-content/' . $rel, 'An .htaccess in uploads that allows or forces PHP. Lines: ' . implode( ' | ', $cls['lines'] ) );
				} elseif ( 'blocks_php' === $cls['verdict'] ) {
					$add( 'info', 'htaccess_blocks_php', 'wp-content/' . $rel, 'Benign: it stops PHP from running in uploads. Lines: ' . implode( ' | ', $cls['lines'] ) );
				}
			}
			if ( ! self::is_code( $rel ) ) {
				continue;
			}
			$totals[ self::group_dir( 'wp-content/' . $rel ) ] = ( $totals[ self::group_dir( 'wp-content/' . $rel ) ] ?? 0 ) + 1;
			$size = (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( $in_uploads ) {
				$silent = $size < 200 && false !== stripos( (string) @file_get_contents( $path ), 'silence is golden' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				if ( ! $silent ) {
					$add( 'high', 'php_in_uploads', 'wp-content/' . $rel, 'PHP files do not belong in uploads.' );
				}
			}
			if ( 0 === strpos( $base, '.' ) ) {
				$add( 'medium', 'hidden_php', 'wp-content/' . $rel, 'A PHP file whose name starts with a dot.' );
			}
			$mtime = (int) @filemtime( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( $mtime >= $since ) {
				$recent[] = array( 'path' => 'wp-content/' . $rel, 'mtime' => $mtime, 'size' => $size );
			}
			if ( self::norm( (string) realpath( $path ) ) === $self_file ) {
				$skipped_self = true; // Its own signature list.
				continue;
			}
			if ( $size > 0 && $size <= self::MAX_READ ) {
				++$scanned;
				$src = (string) @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				foreach ( self::scan_source( $src ) as $f ) {
					$add( $f['severity'], 'pattern:' . $f['pattern'], 'wp-content/' . $rel . ':' . $f['line'], $f['snippet'] );
				}
			}
		}
		// Unknown PHP files in the WordPress root (official checksums, the saved copy, or the known core file names).
		if ( ! function_exists( 'get_core_checksums' ) && file_exists( ABSPATH . 'wp-admin/includes/update.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}
		global $wp_version;
		$got   = self::core_checksums( (string) $wp_version, get_locale(), false ); // Saved copy first: no network wait.
		if ( ! is_array( $got['sums'] ) ) {
			$got = self::core_checksums( (string) $wp_version, get_locale() );
		}
		$known = is_array( $got['sums'] ) ? array_keys( $got['sums'] ) : self::ROOT_CORE;
		foreach ( (array) glob( $abs . '*.php' ) as $f ) {
			$name = basename( $f );
			if ( ! in_array( $name, $known, true ) && 'wp-config.php' !== $name ) {
				$add( 'medium', 'unknown_root_php', $name, 'A PHP file in the WordPress root that is not part of WordPress' . ( is_array( $got['sums'] ) ? '.' : ' (no checksums available, compared with the known core file names).' ) );
			}
		}
		// Inactive themes: code there never runs for visitors, so anything risky is worth a look.
		$active = array_unique( array( get_stylesheet(), get_template() ) );
		foreach ( wp_get_themes() as $slug => $theme ) {
			if ( in_array( $slug, $active, true ) || microtime( true ) > $deadline ) {
				continue;
			}
			$tdir = self::norm( (string) $theme->get_stylesheet_directory() );
			$tmo  = false;
			foreach ( self::walk( $tdir, $tdir, $deadline, 4000, array( 'node_modules', '.git', 'vendor' ), $tmo ) as $rel ) {
				if ( ! self::is_code( $rel ) ) {
					continue;
				}
				$size = (int) @filesize( $tdir . '/' . $rel ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				if ( $size <= 0 || $size > self::MAX_READ ) {
					continue;
				}
				$r = self::scan_inactive_theme_source( (string) @file_get_contents( $tdir . '/' . $rel ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				if ( $r['tags'] || $r['gaps'] ) {
					$where = 'wp-content/themes/' . $slug . '/' . $rel;
					$add( $r['gaps'] ? 'high' : 'medium', 'inactive_theme_code', $where, 'Inactive theme "' . $slug . '": ' . implode( ', ', array_merge( $r['gaps'], $r['tags'] ) ) );
				}
			}
		}
		// Active plugins whose file is gone.
		foreach ( (array) get_option( 'active_plugins', array() ) as $p ) {
			if ( is_string( $p ) && ! file_exists( WP_PLUGIN_DIR . '/' . $p ) ) {
				$add( 'medium', 'active_plugin_missing', $p, 'Listed as active but the file does not exist.' );
			}
		}
		// Administrators.
		$admins = get_users( array( 'role' => 'administrator', 'fields' => array( 'ID', 'user_login', 'user_registered' ) ) );
		$new    = array();
		foreach ( $admins as $a ) {
			if ( strtotime( $a->user_registered . ' UTC' ) >= $since ) {
				$new[] = $a->user_login;
				$add( 'medium', 'new_administrator', $a->user_login, 'Administrator account created in the last ' . $days . ' days (' . $a->user_registered . ' UTC).' );
			}
		}
		$mu = array();
		if ( is_dir( WPMU_PLUGIN_DIR ) ) {
			foreach ( (array) glob( WPMU_PLUGIN_DIR . '/*.php' ) as $f ) {
				$mu[] = basename( $f );
			}
		}
		$order = array( 'high' => 0, 'medium' => 1, 'info' => 2 );
		usort(
			$findings,
			static function ( $a, $b ) use ( $order ) {
				return $order[ $a['severity'] ] <=> $order[ $b['severity'] ];
			}
		);
		$counts = array( 'high' => 0, 'medium' => 0 );
		foreach ( $findings as $f ) {
			$counts[ $f['severity'] ] = ( $counts[ $f['severity'] ] ?? 0 ) + 1;
		}
		$groups = self::group_files( $recent, $totals, $detail );
		return array(
			'disclaimer'    => 'Indicators to review, not a verdict. Legitimate code can match these patterns and real malware can be missed. This is not an antivirus.',
			'complete'      => ! $timed_out,
			'files_listed'  => count( $files ),
			'code_files_read' => $scanned,
			'excluded_self_signature_file' => $skipped_self,
			'counts'        => $counts,
			'findings'      => array_slice( $findings, 0, 100 ),
			'recently_modified_code' => array_slice( $groups, 0, $detail ? 200 : 40 ),
			'recently_modified_total' => count( $recent ),
			'recently_modified_note' => 'Grouped by directory. whole_directory = every code file of the folder changed at the same moment (an update or install). Pass detail=true for every file.',
			'administrators' => count( $admins ),
			'new_administrators' => $new,
			'mu_plugins'    => $mu,
		);
	}
}
