<?php
/**
 * Search Console reports through Google Site Kit.
 *
 * Reads clicks, impressions, CTR and average position by date, query, page, country, device or search appearance.
 * It does not talk to Google itself: it asks Site Kit's own REST route (the same one Site Kit's dashboard uses), so it
 * runs with the signed-in account's Site Kit connection and nothing is stored or sent anywhere else. Results are
 * cached for one hour. Read-only.
 *
 * Group "searchconsole" (Tools tab, off by default). Needs Site Kit 1.190+ with the Search Console module connected.
 *
 * @package WPMCPTools
 */

defined( 'ABSPATH' ) || exit;

final class WPMCP_Search_Console {

	const GROUP     = 'searchconsole';
	const MIN_KIT   = '1.190.0';
	const ROUTE     = '/google-site-kit/v1/modules/search-console/data/searchanalytics';
	const DIMS      = array( 'date', 'query', 'page', 'country', 'device', 'searchAppearance' );
	const CACHE_TTL = 3600;
	const MAX_BATCH = 5;

	public static function register(): void {
		$h = 'WPMCP_Helpers';

		WPMCP_Registry::add_group(
			self::GROUP,
			array(
				'label'       => 'Search Console',
				'description' => 'Clicks, impressions, CTR and position from Google Search Console, by date, query, page, country or device, through your own Google Site Kit connection. Read-only',
				'available'   => array( __CLASS__, 'is_available' ),
			)
		);

		$report = array(
			'start_date' => $h::s_str( 'First day, YYYY-MM-DD. Default: 28 days before end_date.' ),
			'end_date'   => $h::s_str( 'Last day, YYYY-MM-DD. Default: 3 days ago (Search Console data arrives a couple of days late).' ),
			'days'       => $h::s_int( 'Length of the period in days when start_date is not given (1-480).', array( 'minimum' => 1, 'maximum' => 480 ) ),
			'dimensions' => array(
				'type'        => 'array',
				'description' => 'Group the rows by: date, query, page, country, device, searchAppearance. Empty = one total row.',
				'items'       => array( 'type' => 'string', 'enum' => self::DIMS ),
			),
			'page'       => $h::s_str( 'Only this page URL (exact match).' ),
			'limit'      => $h::s_int( 'Most rows to return (1-1000). Default 50.', array( 'minimum' => 1, 'maximum' => 1000 ) ),
		);

		WPMCP_Registry::add(
			self::GROUP,
			'search-performance',
			array(
				'label'       => 'Search Console report',
				'description' => 'ONE Search Console report: clicks, impressions, CTR (%) and average position, optionally grouped by date, query, page, country, device or searchAppearance. Rows come sorted as Google returns them (by clicks). Use compare-performance to run several reports in one call.',
				'properties'  => $report,
				'readonly'    => true,
				'idempotent'  => true,
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'performance' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'compare-performance',
			array(
				'label'       => 'Search Console, several reports',
				'description' => 'Up to 5 Search Console reports in ONE call, for example this month against last month, or queries against pages. Each entry takes the same fields as search-performance plus an optional "name".',
				'properties'  => array(
					'reports' => array(
						'type'        => 'array',
						'description' => 'The reports to run (1-5).',
						'minItems'    => 1,
						'maxItems'    => self::MAX_BATCH,
						'items'       => array(
							'type'       => 'object',
							'properties' => array_merge( array( 'name' => $h::s_str( 'Label for this report.' ) ), $report ),
						),
					),
				),
				'required'    => array( 'reports' ),
				'readonly'    => true,
				'idempotent'  => true,
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'compare' ),
			)
		);
	}

	public static function is_available(): bool {
		return defined( 'GOOGLESITEKIT_VERSION' ) && version_compare( (string) GOOGLESITEKIT_VERSION, self::MIN_KIT, '>=' );
	}

	/** Dates for one report. @return array{0:string,1:string}|WP_Error */
	public static function dates( array $in ) {
		$ok = static function ( $d ): bool {
			return is_string( $d ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) && false !== strtotime( $d );
		};
		$end = isset( $in['end_date'] ) && '' !== $in['end_date'] ? (string) $in['end_date'] : gmdate( 'Y-m-d', time() - 3 * DAY_IN_SECONDS );
		if ( ! $ok( $end ) ) {
			return WPMCP_Helpers::error( 'sc_bad_date', 'end_date must look like 2026-12-31.' );
		}
		if ( isset( $in['start_date'] ) && '' !== $in['start_date'] ) {
			$start = (string) $in['start_date'];
			if ( ! $ok( $start ) ) {
				return WPMCP_Helpers::error( 'sc_bad_date', 'start_date must look like 2026-12-31.' );
			}
		} else {
			$days  = max( 1, min( 480, (int) ( $in['days'] ?? 28 ) ) );
			$start = gmdate( 'Y-m-d', strtotime( $end ) - ( $days - 1 ) * DAY_IN_SECONDS );
		}
		if ( strtotime( $start ) > strtotime( $end ) ) {
			return WPMCP_Helpers::error( 'sc_bad_date', 'start_date is after end_date.' );
		}
		return array( $start, $end );
	}

	/** One report. @return array|WP_Error */
	public static function run( array $in ) {
		$dates = self::dates( $in );
		if ( is_wp_error( $dates ) ) {
			return $dates;
		}
		$dims = array();
		foreach ( (array) ( $in['dimensions'] ?? array() ) as $d ) {
			if ( ! in_array( $d, self::DIMS, true ) ) {
				return WPMCP_Helpers::error( 'sc_bad_dimension', 'Unknown dimension "' . $d . '". Use: ' . implode( ', ', self::DIMS ) . '.' );
			}
			$dims[ $d ] = $d;
		}
		$dims  = array_values( $dims );
		$limit = max( 1, min( 1000, (int) ( $in['limit'] ?? 50 ) ) );
		$page  = isset( $in['page'] ) ? esc_url_raw( (string) $in['page'] ) : '';

		$params = array( 'startDate' => $dates[0], 'endDate' => $dates[1], 'limit' => $limit );
		if ( $dims ) {
			$params['dimensions'] = implode( ',', $dims );
		}
		if ( '' !== $page ) {
			$params['url'] = $page;
		}

		$key    = 'wpmcp_sc_' . md5( get_current_user_id() . wp_json_encode( $params ) );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached + array( 'cached' => true );
		}

		$req = new WP_REST_Request( 'GET', self::ROUTE );
		$req->set_query_params( $params );
		$res = rest_do_request( $req );
		if ( $res->is_error() ) {
			$err = $res->as_error();
			return WPMCP_Helpers::error( 'sc_site_kit', 'Site Kit answered: ' . $err->get_error_message() . ' Check that Site Kit is signed in with Google and its Search Console module is connected.', 502 );
		}

		$rows   = array();
		$clicks = 0;
		$impr   = 0;
		$pos    = 0.0;
		foreach ( (array) $res->get_data() as $r ) {
			$r = (array) $r;
			if ( ! isset( $r['clicks'] ) ) {
				continue;
			}
			$row = array();
			foreach ( (array) ( $r['keys'] ?? array() ) as $i => $v ) {
				$row[ $dims[ $i ] ?? 'key' . $i ] = $v;
			}
			$row['clicks']      = (int) round( (float) $r['clicks'] );
			$row['impressions'] = (int) round( (float) ( $r['impressions'] ?? 0 ) );
			$row['ctr']         = round( (float) ( $r['ctr'] ?? 0 ) * 100, 2 );
			$row['position']    = round( (float) ( $r['position'] ?? 0 ), 1 );
			$rows[]             = $row;
			$clicks            += $row['clicks'];
			$impr              += $row['impressions'];
			$pos               += $row['position'] * $row['impressions'];
		}
		$out = array(
			'start_date' => $dates[0],
			'end_date'   => $dates[1],
			'dimensions' => $dims,
			'rows'       => $rows,
			'totals'     => array(
				'clicks'      => $clicks,
				'impressions' => $impr,
				'ctr'         => $impr > 0 ? round( $clicks / $impr * 100, 2 ) : 0,
				'position'    => $impr > 0 ? round( $pos / $impr, 1 ) : 0,
			),
			'note'       => 'Totals add up the rows returned (up to the limit), so they can be lower than Search Console\'s own total for the period.',
		);
		set_transient( $key, $out, self::CACHE_TTL );
		return $out + array( 'cached' => false );
	}

	public static function performance( array $input ) {
		return self::run( $input );
	}

	public static function compare( array $input ) {
		$reports = array_values( (array) ( $input['reports'] ?? array() ) );
		if ( ! $reports || count( $reports ) > self::MAX_BATCH ) {
			return WPMCP_Helpers::error( 'sc_batch', 'Give between 1 and ' . self::MAX_BATCH . ' reports.' );
		}
		$out = array();
		foreach ( $reports as $i => $r ) {
			$r      = is_array( $r ) ? $r : array();
			$name   = isset( $r['name'] ) && '' !== $r['name'] ? sanitize_text_field( (string) $r['name'] ) : 'report ' . ( $i + 1 );
			$res    = self::run( $r );
			$out[]  = is_wp_error( $res )
				? array( 'name' => $name, 'error' => $res->get_error_message() )
				: array( 'name' => $name ) + $res;
		}
		return array( 'reports' => $out );
	}
}
