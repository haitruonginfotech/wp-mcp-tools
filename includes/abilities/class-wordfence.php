<?php
/**
 * Wordfence: read the firewall / scan state, issues, blocks and settings; block and unblock IPs, manage the allowlist,
 * handle scan issues, change a safe set of settings, start and stop a scan.
 *
 * Everything goes through Wordfence's own classes (wfBlock, wfIssues, wfConfig, wfScanEngine), never straight into its
 * tables, so its caches, the WAF config file and its hooks stay consistent. Settings are checked with wfConfig::validate()
 * before wfConfig::save(), exactly like its own Options page.
 *
 * Not offered on purpose: license / API key, "Wordfence Security Network", deleting or repairing files from a scan issue,
 * switching the firewall off, and blocking the address the request comes from. Do those in Wordfence itself.
 *
 * Group "wordfence" (Tools tab). Honours access levels (not available in "drafts only"), the activity log and Undo
 * (settings and allowlist).
 *
 * @package WPMCPTools
 */

defined( 'ABSPATH' ) || exit;

final class WPMCP_Wordfence {

	const GROUP = 'wordfence';

	const WRITE_TOOLS = array( 'wordfence-block-ip', 'wordfence-unblock-ip', 'wordfence-allowlist', 'wordfence-update-issues', 'wordfence-update-options', 'wordfence-scan' );

	const UNDO_TOOLS = array( 'wordfence-update-options', 'wordfence-allowlist' );

	/** Settings that may be read and changed here, with their kind. */
	const OPTIONS = array(
		'wafStatus'                             => 'enum',
		'firewallEnabled'                       => 'bool',
		'liveTrafficEnabled'                    => 'bool',
		'blockedTime'                           => 'int',
		'neverBlockBG'                          => 'str',
		'loginSecurityEnabled'                  => 'bool',
		'loginSec_maxFailures'                  => 'int',
		'loginSec_maxForgotPasswd'              => 'int',
		'loginSec_countFailMins'                => 'int',
		'loginSec_lockoutMins'                  => 'int',
		'loginSec_lockInvalidUsers'             => 'bool',
		'loginSec_userBlacklist'                => 'str',
		'loginSec_strongPasswds_enabled'        => 'bool',
		'loginSec_breachPasswds_enabled'        => 'bool',
		'loginSec_maskLoginErrors'              => 'bool',
		'loginSec_blockAdminReg'                => 'bool',
		'loginSec_disableAuthorScan'            => 'bool',
		'loginSec_disableApplicationPasswords'  => 'bool',
		'loginSec_requireAdminTwoFactor'        => 'bool',
		'scan_exclude'                          => 'str',
		'scansEnabled_checkGSB'                 => 'bool',
		'scansEnabled_checkHowGetIPs'           => 'bool',
		'scansEnabled_checkReadableConfig'      => 'bool',
		'scansEnabled_suspectedFiles'           => 'bool',
		'scansEnabled_core'                     => 'bool',
		'scansEnabled_themes'                   => 'bool',
		'scansEnabled_plugins'                  => 'bool',
		'scansEnabled_coreUnknown'              => 'bool',
		'scansEnabled_malware'                  => 'bool',
		'scansEnabled_fileContents'             => 'bool',
		'scansEnabled_fileContentsGSB'          => 'bool',
		'scansEnabled_posts'                    => 'bool',
		'scansEnabled_comments'                 => 'bool',
		'scansEnabled_suspiciousOptions'        => 'bool',
		'scansEnabled_oldVersions'              => 'bool',
		'scansEnabled_suspiciousAdminUsers'     => 'bool',
		'alertEmails'                           => 'str',
		'alertOn_scanIssues'                    => 'bool',
		'alertOn_severityLevel'                 => 'int',
		'alertOn_block'                         => 'bool',
		'alertOn_loginLockout'                  => 'bool',
		'alertOn_lostPasswdForm'                => 'bool',
		'alertOn_adminLogin'                    => 'bool',
		'alertOn_firstAdminLoginOnly'           => 'bool',
		'alertOn_nonAdminLogin'                 => 'bool',
		'alertOn_firstNonAdminLoginOnly'        => 'bool',
		'alertOn_update'                        => 'bool',
		'alertOn_wordfenceDeactivated'          => 'bool',
	);

	const BLOCK_KINDS = array(
		'ip'       => array( 1, 2, 5, 8, 9 ),
		'throttle' => array( 6 ),
		'lockout'  => array( 7 ),
		'country'  => array( 3 ),
		'pattern'  => array( 4 ),
	);

	const ISSUE_ACTIONS = array(
		'ignore_until_changed' => 'ignoreC',
		'ignore_always'        => 'ignoreP',
		'restore'              => 'new',
		'delete'               => 'delete',
	);

	public static function is_available(): bool {
		return class_exists( 'wfConfig' ) && class_exists( 'wfBlock' ) && class_exists( 'wfIssues' );
	}

	public static function register(): void {
		$h = 'WPMCP_Helpers';

		WPMCP_Registry::add_group(
			self::GROUP,
			array(
				'label'       => 'Wordfence',
				'description' => 'Read Wordfence\'s firewall and scan state, scan issues, blocked IPs and settings; block / unblock IPs, manage the allowlist, ignore or remove scan issues, change safe settings, start or stop a scan. With Undo for settings and the allowlist',
				'available'   => array( __CLASS__, 'is_available' ),
			)
		);

		$ro = array( 'readonly' => true, 'idempotent' => true, 'capability' => 'manage_options' );

		WPMCP_Registry::add(
			self::GROUP,
			'wordfence-status',
			array(
				'label'       => 'Wordfence: status',
				'description' => 'Wordfence version, firewall mode and protection level, brute force protection, whether a scan is running, when it last finished and with what result, scan issue counts and a few totals.',
				'properties'  => array(),
				'callback'    => array( __CLASS__, 'status' ),
			) + $ro
		);

		WPMCP_Registry::add(
			self::GROUP,
			'wordfence-list-issues',
			array(
				'label'       => 'Wordfence: scan issues',
				'description' => 'Issues found by the last scan, worst first: id, type, severity, short and long message, and the file / URL when there is one. status "new" (default), "ignored" or "all".',
				'properties'  => array(
					'status' => $h::s_str( '"new" (default), "ignored" or "all".', array( 'enum' => array( 'new', 'ignored', 'all' ) ) ),
					'limit'  => $h::s_int( 'Issues per list (1-200). Default 50.', array( 'minimum' => 1, 'maximum' => 200 ) ),
					'offset' => $h::s_int( 'Skip this many (paging).', array( 'minimum' => 0 ) ),
				),
				'callback'    => array( __CLASS__, 'list_issues' ),
			) + $ro
		);

		WPMCP_Registry::add(
			self::GROUP,
			'wordfence-list-blocks',
			array(
				'label'       => 'Wordfence: blocked IPs and rules',
				'description' => 'Active blocks: IP blocks, throttles, login lockouts, country blocks and advanced (pattern) blocks, with reason, hits, when they started and when they end (0 = never).',
				'properties'  => array(
					'kind'   => $h::s_str( '"all" (default), "ip", "throttle", "lockout", "country" or "pattern".', array( 'enum' => array( 'all', 'ip', 'throttle', 'lockout', 'country', 'pattern' ) ) ),
					'search' => $h::s_str( 'Only blocks whose IP or reason contains this text.' ),
					'limit'  => $h::s_int( 'Blocks to return (1-500). Default 100.', array( 'minimum' => 1, 'maximum' => 500 ) ),
					'offset' => $h::s_int( 'Skip this many (paging).', array( 'minimum' => 0 ) ),
				),
				'callback'    => array( __CLASS__, 'list_blocks' ),
			) + $ro
		);

		WPMCP_Registry::add(
			self::GROUP,
			'wordfence-get-options',
			array(
				'label'       => 'Wordfence: settings',
				'description' => 'Current value of the settings this group can change (firewall mode, brute force protection, scan types, alerts) plus the allowlisted IPs. Pass "keys" to read only some. The license key and other secrets are never shown.',
				'properties'  => array(
					'keys' => $h::s_list( 'Only these setting names.' ),
				),
				'callback'    => array( __CLASS__, 'get_options' ),
			) + $ro
		);

		WPMCP_Registry::add(
			self::GROUP,
			'wordfence-block-ip',
			array(
				'label'       => 'Wordfence: block an IP',
				'description' => 'Block one IP address (IPv4 or IPv6) in Wordfence. duration is in seconds, 0 = until you remove it. Refused for allowlisted addresses and for the address this request comes from.',
				'properties'  => array(
					'ip'       => $h::s_str( 'IP address to block.' ),
					'reason'   => $h::s_str( 'Why (shown in Wordfence). Default "Blocked via MCP".' ),
					'duration' => $h::s_int( 'Seconds; 0 = permanent. Default 0.', array( 'minimum' => 0 ) ),
				),
				'required'    => array( 'ip' ),
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'block_ip' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'wordfence-unblock-ip',
			array(
				'label'       => 'Wordfence: unblock an IP',
				'description' => 'Remove every block and login lockout for one IP address.',
				'properties'  => array( 'ip' => $h::s_str( 'IP address to unblock.' ) ),
				'required'    => array( 'ip' ),
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'unblock_ip' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'wordfence-allowlist',
			array(
				'label'       => 'Wordfence: allowlist',
				'description' => 'List, add or remove allowlisted IPs / ranges (e.g. "203.0.113.5", "203.0.113.0/24", "203.0.113.1-203.0.113.50"). Allowlisted addresses bypass ALL Wordfence rules, so only add addresses you trust. action "list" (default), "add" or "remove". Undo in Activity.',
				'properties'  => array(
					'action' => $h::s_str( '"list" (default), "add" or "remove".', array( 'enum' => array( 'list', 'add', 'remove' ) ) ),
					'ips'    => $h::s_list( 'IPs or ranges to add / remove.' ),
				),
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'allowlist' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'wordfence-update-issues',
			array(
				'label'       => 'Wordfence: handle scan issues',
				'description' => 'Change the status of scan issues by id (from wordfence-list-issues): "ignore_until_changed" (ignore until the file / item changes), "ignore_always", "restore" (show again) or "delete" (remove the record only; files are never touched). Up to 100 ids.',
				'properties'  => array(
					'ids'    => $h::s_list( 'Issue ids.', 'integer' ),
					'action' => $h::s_str( 'ignore_until_changed, ignore_always, restore or delete.', array( 'enum' => array_keys( self::ISSUE_ACTIONS ) ) ),
				),
				'required'    => array( 'ids', 'action' ),
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'update_issues' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'wordfence-update-options',
			array(
				'label'       => 'Wordfence: change settings',
				'description' => 'Change Wordfence settings: {"options":{"loginSec_maxFailures":5,"wafStatus":"enabled","alertEmails":"me@x.com"}}. Only the names from wordfence-get-options are accepted; every value is checked by Wordfence itself first and if one is wrong nothing is saved. The firewall cannot be switched off here ("enabled" or "learning-mode" only). dry_run validates without saving. Undo in Activity.',
				'properties'  => array(
					'options' => $h::s_obj( 'Setting name => new value (true / false for switches).' ),
					'dry_run' => $h::s_bool( 'Check only, save nothing.' ),
				),
				'required'    => array( 'options' ),
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'update_options' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'wordfence-scan',
			array(
				'label'       => 'Wordfence: start or stop a scan',
				'description' => 'action "start" begins a scan with the scan type set in Wordfence (it runs in the background; read wordfence-status for progress), "stop" asks the running scan to stop.',
				'properties'  => array( 'action' => $h::s_str( '"start" or "stop".', array( 'enum' => array( 'start', 'stop' ) ) ) ),
				'required'    => array( 'action' ),
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'scan' ),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	/** Runs $fn and returns its value, or null if Wordfence throws. @return mixed */
	private static function safe( callable $fn ) {
		try {
			return $fn();
		} catch ( \Throwable $e ) {
			unset( $e );
			return null;
		}
	}

	private static function waf_config( string $key ) {
		return self::safe(
			static function () use ( $key ) {
				return wfWAF::getInstance()->getStorageEngine()->getConfig( $key );
			}
		);
	}

	private static function option_value( string $key ) {
		return 'wafStatus' === $key ? self::waf_config( 'wafStatus' ) : wfConfig::get( $key );
	}

	private static function current_options( array $keys ): array {
		$out = array();
		foreach ( $keys as $k ) {
			$out[ $k ] = self::option_value( $k );
		}
		return $out;
	}

	private static function valid_ip( $ip ): ?string {
		$ip = is_string( $ip ) ? trim( $ip ) : '';
		return ( '' !== $ip && false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) ? $ip : null;
	}

	private static function same_ip( string $a, string $b ): bool {
		$pa = @inet_pton( $a ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$pb = @inet_pton( $b ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return false !== $pa && $pa === $pb;
	}

	private static function allowlist_items(): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', (string) wfConfig::get( 'whitelisted' ) ) ), 'strlen' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Read                                                                */
	/* ------------------------------------------------------------------ */

	public static function status( array $input = array() ) {
		unset( $input );
		$fw      = class_exists( 'wfFirewall' ) ? new wfFirewall() : null;
		$scanner = class_exists( 'wfScanner' ) ? wfScanner::shared() : null;
		$last    = $scanner ? self::safe( array( $scanner, 'lastScanTime' ) ) : null;
		$out     = array(
			'version'  => defined( 'WORDFENCE_VERSION' ) ? WORDFENCE_VERSION : null,
			'firewall' => array(
				'mode'                => self::waf_config( 'wafStatus' ),
				'protection'          => $fw ? self::safe( array( $fw, 'protectionMode' ) ) : null,
				'rules'               => $fw ? self::safe( array( $fw, 'ruleMode' ) ) : null,
				'overall_percent'     => $fw ? self::safe( array( $fw, 'overallStatus' ) ) : null,
				'brute_force_enabled' => (bool) wfConfig::get( 'loginSecurityEnabled' ),
				'rate_limiting'       => (bool) wfConfig::get( 'firewallEnabled' ),
			),
			'scan'     => array(
				'running'       => $scanner ? (bool) self::safe( array( $scanner, 'isRunning' ) ) : null,
				'type'          => $scanner ? self::safe( array( $scanner, 'scanType' ) ) : null,
				'last_finished' => $last ? gmdate( 'c', (int) $last ) : null,
				'last_result'   => wfConfig::get( 'lastScanCompleted' ),
				'issues'        => array_merge( array( 'new' => 0, 'ignoreP' => 0, 'ignoreC' => 0 ), (array) wfIssues::shared()->getIssueCounts() ),
			),
			'totals'   => array(
				'ips_blocked'     => (int) wfConfig::get( 'totalIPsBlocked' ),
				'allowlisted_ips' => count( self::allowlist_items() ),
				'premium'         => (bool) wfConfig::get( 'isPaid' ),
			),
		);
		return $out;
	}

	private static function clip( $s, int $n = 400 ): string {
		$s = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $s ) ) );
		return strlen( $s ) > $n ? substr( $s, 0, $n ) . '...' : $s;
	}

	private static function shape_issue( array $i, string $list ): array {
		$d   = is_array( $i['data'] ?? null ) ? $i['data'] : array();
		$row = array(
			'id'       => (int) ( $i['id'] ?? 0 ),
			'list'     => $list,
			'type'     => (string) ( $i['type'] ?? '' ),
			'severity' => (int) ( $i['severity'] ?? 0 ),
			'found'    => ! empty( $i['time'] ) ? gmdate( 'c', (int) $i['time'] ) : null,
			'short'    => self::clip( $i['shortMsg'] ?? '', 200 ),
			'long'     => self::clip( $i['longMsg'] ?? '' ),
		);
		foreach ( array( 'file', 'url', 'cType', 'slug', 'version', 'fixedVersion' ) as $k ) {
			if ( isset( $d[ $k ] ) && is_scalar( $d[ $k ] ) ) {
				$row[ $k ] = (string) $d[ $k ];
			}
		}
		return $row;
	}

	public static function list_issues( array $input = array() ) {
		$status = (string) ( $input['status'] ?? 'new' );
		$limit  = max( 1, min( 200, absint( $input['limit'] ?? 50 ) ) );
		$offset = absint( $input['offset'] ?? 0 );
		$all    = wfIssues::shared()->getIssues( $offset, $limit, $offset, $limit );
		$rows   = array();
		if ( 'ignored' !== $status ) {
			foreach ( (array) ( $all['new'] ?? array() ) as $i ) {
				$rows[] = self::shape_issue( (array) $i, 'new' );
			}
		}
		if ( 'new' !== $status ) {
			foreach ( (array) ( $all['ignored'] ?? array() ) as $i ) {
				$rows[] = self::shape_issue( (array) $i, 'ignored' );
			}
		}
		return array( 'counts' => (array) wfIssues::shared()->getIssueCounts(), 'count' => count( $rows ), 'issues' => $rows );
	}

	public static function list_blocks( array $input = array() ) {
		$kind   = (string) ( $input['kind'] ?? 'all' );
		$limit  = max( 1, min( 500, absint( $input['limit'] ?? 100 ) ) );
		$offset = absint( $input['offset'] ?? 0 );
		$search = strtolower( trim( (string) ( $input['search'] ?? '' ) ) );
		if ( 'all' !== $kind && ! isset( self::BLOCK_KINDS[ $kind ] ) ) {
			return WPMCP_Helpers::error( 'wordfence_kind', 'Unknown kind "' . $kind . '".' );
		}
		$types = 'all' === $kind ? array() : self::BLOCK_KINDS[ $kind ];
		$kind_of = array();
		foreach ( self::BLOCK_KINDS as $k => $ts ) {
			foreach ( $ts as $t ) {
				$kind_of[ $t ] = $k;
			}
		}
		$blocks = wfBlock::allBlocks( false, $types, 0, -1, 'type', 'ascending', '' );
		$rows   = array();
		foreach ( (array) $blocks as $b ) {
			$ip     = $b->ip ?? null;
			$reason = (string) $b->reason;
			if ( '' !== $search && false === strpos( strtolower( (string) $ip . ' ' . $reason ), $search ) ) {
				continue;
			}
			$params = $b->parameters;
			if ( is_string( $params ) && '' !== $params ) {
				$dec    = json_decode( $params, true );
				$params = null === $dec ? $params : $dec;
			}
			$rows[] = array(
				'id'         => (int) $b->id,
				'kind'       => $kind_of[ (int) $b->type ] ?? 'other',
				'ip'         => $ip ? (string) $ip : null,
				'reason'     => self::clip( $reason, 200 ),
				'hits'       => (int) $b->blockedHits,
				'blocked'    => $b->blockedTime ? gmdate( 'c', (int) $b->blockedTime ) : null,
				'last_hit'   => $b->lastAttempt ? gmdate( 'c', (int) $b->lastAttempt ) : null,
				'expires'    => $b->expiration ? gmdate( 'c', (int) $b->expiration ) : 0,
				'parameters' => $params ?: null,
			);
		}
		$total = count( $rows );
		return array( 'total' => $total, 'blocks' => array_slice( $rows, $offset, $limit ) );
	}

	public static function get_options( array $input = array() ) {
		$keys = array_keys( self::OPTIONS );
		if ( ! empty( $input['keys'] ) && is_array( $input['keys'] ) ) {
			$want = array_map( 'strval', $input['keys'] );
			$bad  = array_diff( $want, $keys );
			if ( $bad ) {
				return WPMCP_Helpers::error( 'wordfence_option', 'Not a readable setting: ' . implode( ', ', $bad ) . '. See the list in wordfence-update-options.' );
			}
			$keys = $want;
		}
		return array( 'options' => self::current_options( $keys ), 'allowlisted_ips' => self::allowlist_items() );
	}

	/* ------------------------------------------------------------------ */
	/* Write                                                               */
	/* ------------------------------------------------------------------ */

	public static function block_ip( array $input ) {
		$ip = self::valid_ip( $input['ip'] ?? '' );
		if ( null === $ip ) {
			return WPMCP_Helpers::error( 'wordfence_ip', 'Give one valid IPv4 or IPv6 address.' );
		}
		$me = class_exists( 'wfUtils' ) ? (string) wfUtils::getIP() : '';
		if ( '' !== $me && self::same_ip( $me, $ip ) ) {
			return WPMCP_Helpers::error( 'wordfence_self', 'That is the address this request comes from; blocking it could lock you out. Nothing was changed.' );
		}
		if ( wfBlock::isWhitelisted( $ip ) ) {
			return WPMCP_Helpers::error( 'wordfence_allowlisted', 'That address is allowlisted in Wordfence (or belongs to a service it never blocks). Remove it from the allowlist first. Nothing was changed.' );
		}
		$reason   = trim( (string) ( $input['reason'] ?? '' ) );
		$reason   = '' === $reason ? 'Blocked via MCP' : substr( sanitize_text_field( $reason ), 0, 250 );
		$duration = max( 0, absint( $input['duration'] ?? 0 ) );
		wfBlock::createIP( $reason, $ip, $duration );
		$found = wfBlock::findIPBlock( $ip );
		return array( 'blocked' => (bool) $found, 'ip' => $ip, 'duration' => $duration, 'saved' => (bool) $found );
	}

	public static function unblock_ip( array $input ) {
		$ip = self::valid_ip( $input['ip'] ?? '' );
		if ( null === $ip ) {
			return WPMCP_Helpers::error( 'wordfence_ip', 'Give one valid IPv4 or IPv6 address.' );
		}
		$before = wfBlock::findIPBlock( $ip );
		wfBlock::unblockIP( $ip );
		return array( 'unblocked' => true, 'ip' => $ip, 'had_block' => (bool) $before );
	}

	public static function allowlist( array $input ) {
		$action = (string) ( $input['action'] ?? 'list' );
		$items  = self::allowlist_items();
		if ( 'list' === $action ) {
			return array( 'allowlisted_ips' => $items );
		}
		if ( ! in_array( $action, array( 'add', 'remove' ), true ) ) {
			return WPMCP_Helpers::error( 'wordfence_action', 'action must be "list", "add" or "remove".' );
		}
		$given = isset( $input['ips'] ) && is_array( $input['ips'] ) ? array_values( array_filter( array_map( static function ( $v ) {
			return trim( (string) $v );
		}, $input['ips'] ), 'strlen' ) ) : array();
		if ( ! $given ) {
			return WPMCP_Helpers::error( 'wordfence_ips', 'Give "ips".' );
		}
		foreach ( $given as $g ) {
			if ( false !== strpos( $g, ',' ) || ! class_exists( 'wfUserIPRange' ) || ! ( new wfUserIPRange( $g ) )->isValidRange() ) {
				return WPMCP_Helpers::error( 'wordfence_ips', '"' . $g . '" is not a valid IP, range (a.b.c.d/24, a-b) or wildcard. Nothing was changed.' );
			}
		}
		$new = $items;
		if ( 'add' === $action ) {
			foreach ( $given as $g ) {
				if ( ! in_array( $g, $new, true ) ) {
					$new[] = $g;
				}
			}
		} else {
			$new = array_values( array_diff( $new, $given ) );
		}
		if ( $new === $items ) {
			return array( 'saved' => false, 'allowlisted_ips' => $items, 'note' => 'Nothing to change.' );
		}
		wfConfig::set( 'whitelisted', implode( ',', $new ) );
		return array( 'saved' => true, 'allowlisted_ips' => $new );
	}

	public static function update_issues( array $input ) {
		$map = self::ISSUE_ACTIONS;
		$act = (string) ( $input['action'] ?? '' );
		if ( ! isset( $map[ $act ] ) ) {
			return WPMCP_Helpers::error( 'wordfence_action', 'action must be one of: ' . implode( ', ', array_keys( $map ) ) . '.' );
		}
		$ids = isset( $input['ids'] ) && is_array( $input['ids'] ) ? array_values( array_unique( array_filter( array_map( 'absint', $input['ids'] ) ) ) ) : array();
		if ( ! $ids || count( $ids ) > 100 ) {
			return WPMCP_Helpers::error( 'wordfence_ids', 'Give 1-100 issue ids.' );
		}
		$issues = wfIssues::shared();
		$found  = array();
		foreach ( (array) $issues->getIssuesByIDs( $ids ) as $r ) {
			$found[] = (int) $r['id'];
		}
		$missing = array_values( array_diff( $ids, $found ) );
		foreach ( $found as $id ) {
			$issues->updateIssue( $id, $map[ $act ] );
		}
		return array( 'saved' => (bool) $found, 'action' => $act, 'changed' => $found, 'not_found' => $missing );
	}

	public static function update_options( array $input ) {
		$in = isset( $input['options'] ) && is_array( $input['options'] ) ? $input['options'] : array();
		if ( ! $in ) {
			return WPMCP_Helpers::error( 'wordfence_nothing', 'Give "options".' );
		}
		$bad = array_values( array_diff( array_map( 'strval', array_keys( $in ) ), array_keys( self::OPTIONS ) ) );
		if ( $bad ) {
			return WPMCP_Helpers::error( 'wordfence_option', 'Not a setting this tool changes: ' . implode( ', ', $bad ) . '. Nothing was changed.' );
		}
		$changes = array();
		foreach ( $in as $k => $v ) {
			$kind = self::OPTIONS[ $k ];
			if ( 'bool' === $kind ) {
				$v = filter_var( $v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
				if ( null === $v ) {
					return WPMCP_Helpers::error( 'wordfence_value', $k . ' must be true or false. Nothing was changed.' );
				}
				$changes[ $k ] = $v ? '1' : '0';
			} elseif ( 'int' === $kind ) {
				if ( ! is_numeric( $v ) ) {
					return WPMCP_Helpers::error( 'wordfence_value', $k . ' must be a number. Nothing was changed.' );
				}
				$changes[ $k ] = (string) (int) $v;
			} elseif ( 'enum' === $kind ) {
				if ( ! in_array( $v, array( 'enabled', 'learning-mode' ), true ) ) {
					return WPMCP_Helpers::error( 'wordfence_value', 'wafStatus can be "enabled" or "learning-mode". Switching the firewall off is not allowed here; do it in Wordfence. Nothing was changed.' );
				}
				$changes[ $k ] = $v;
			} else {
				if ( ! is_scalar( $v ) ) {
					return WPMCP_Helpers::error( 'wordfence_value', $k . ' must be text. Nothing was changed.' );
				}
				$changes[ $k ] = sanitize_text_field( (string) $v );
			}
		}
		try {
			wfConfig::preprocess( $changes );
			$errors = wfConfig::validate( $changes );
		} catch ( \Throwable $e ) {
			return WPMCP_Helpers::error( 'wordfence_invalid', 'Wordfence could not check the values: ' . $e->getMessage() . ' Nothing was changed.' );
		}
		if ( true !== $errors ) {
			$msgs = array();
			foreach ( (array) $errors as $e ) {
				$msgs[] = ( is_array( $e ) ? ( $e['option'] ?? '' ) . ': ' . ( $e['error'] ?? '' ) : (string) $e );
			}
			return WPMCP_Helpers::error( 'wordfence_invalid', 'Wordfence refused the values: ' . implode( '; ', $msgs ) . '. Nothing was changed.' );
		}
		$before = self::current_options( array_keys( $in ) );
		$diff   = array();
		foreach ( $in as $k => $_ ) {
			if ( (string) $before[ $k ] !== (string) $changes[ $k ] && ! ( false === $before[ $k ] && '0' === $changes[ $k ] ) ) {
				$diff[ $k ] = array( 'from' => $before[ $k ], 'to' => $changes[ $k ] );
			}
		}
		$out = array( 'dry_run' => ! empty( $input['dry_run'] ), 'saved' => false, 'changes' => $diff );
		if ( ! $diff ) {
			$out['note'] = 'Nothing to change.';
			return $out;
		}
		if ( $out['dry_run'] ) {
			return $out;
		}
		try {
			wfConfig::save( wfConfig::clean( array_intersect_key( $changes, $diff ) ) );
		} catch ( \Throwable $e ) {
			return WPMCP_Helpers::error( 'wordfence_save', 'Wordfence could not save: ' . $e->getMessage() );
		}
		$out['saved'] = true;
		return $out;
	}

	public static function scan( array $input ) {
		$act     = (string) ( $input['action'] ?? '' );
		$scanner = wfScanner::shared();
		if ( 'start' === $act ) {
			if ( $scanner->isRunning() ) {
				return array( 'started' => false, 'note' => 'A scan is already running.' );
			}
			$err = wfScanEngine::startScan();
			if ( $err ) {
				return WPMCP_Helpers::error( 'wordfence_scan', wp_strip_all_tags( (string) $err ) );
			}
			return array( 'started' => true, 'note' => 'The scan runs in the background; read wordfence-status for progress.' );
		}
		if ( 'stop' === $act ) {
			wfUtils::clearScanLock();
			wfScanEngine::requestKill();
			wfConfig::remove( 'scanStartAttempt' );
			wfConfig::set( 'lastScanFailureType', false );
			return array( 'stop_requested' => true );
		}
		return WPMCP_Helpers::error( 'wordfence_action', 'action must be "start" or "stop".' );
	}

	/* ------------------------------------------------------------------ */
	/* Undo                                                                */
	/* ------------------------------------------------------------------ */

	public static function snapshot( string $slug, array $input ): ?array {
		if ( ! self::is_available() || ! empty( $input['dry_run'] ) ) {
			return null;
		}
		if ( 'wordfence-allowlist' === $slug ) {
			return in_array( $input['action'] ?? 'list', array( 'add', 'remove' ), true ) ? array( 'type' => 'wordfence', 'old' => array( 'whitelisted' => (string) wfConfig::get( 'whitelisted' ) ) ) : null;
		}
		if ( 'wordfence-update-options' === $slug && is_array( $input['options'] ?? null ) ) {
			$keys = array_values( array_intersect( array_map( 'strval', array_keys( $input['options'] ) ), array_keys( self::OPTIONS ) ) );
			return $keys ? array( 'type' => 'wordfence', 'old' => self::current_options( $keys ) ) : null;
		}
		return null;
	}

	public static function finish( array $snap, $result ): ?array {
		if ( ! is_array( $result ) || empty( $result['saved'] ) || empty( $snap['old'] ) ) {
			return null;
		}
		$snap['after'] = array();
		foreach ( array_keys( $snap['old'] ) as $k ) {
			$snap['after'][ $k ] = 'whitelisted' === $k ? (string) wfConfig::get( 'whitelisted' ) : self::option_value( $k );
		}
		return $snap;
	}

	public static function restore( array $snap, $changed ) {
		if ( ! self::is_available() ) {
			return new WP_Error( 'wpmcp_undo_failed', 'Wordfence is not active.' );
		}
		foreach ( (array) ( $snap['after'] ?? array() ) as $k => $val ) {
			$cur = 'whitelisted' === $k ? (string) wfConfig::get( 'whitelisted' ) : self::option_value( $k );
			if ( $cur !== $val ) {
				return $changed; // Changed again since: do not overwrite.
			}
		}
		$opts = array();
		foreach ( (array) $snap['old'] as $k => $v ) {
			if ( 'whitelisted' === $k ) {
				wfConfig::set( 'whitelisted', (string) $v );
			} elseif ( isset( self::OPTIONS[ $k ] ) ) {
				$opts[ $k ] = is_bool( $v ) ? ( $v ? '1' : '0' ) : ( null === $v ? '' : $v );
			}
		}
		if ( $opts ) {
			try {
				wfConfig::save( wfConfig::clean( $opts ) );
			} catch ( \Throwable $e ) {
				return new WP_Error( 'wpmcp_undo_failed', 'Wordfence could not restore the settings: ' . $e->getMessage() );
			}
		}
		return true;
	}
}
