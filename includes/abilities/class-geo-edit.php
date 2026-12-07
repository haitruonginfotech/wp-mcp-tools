<?php
/**
 * SEO / AEO / GEO writes: structured data (JSON-LD) per post, a FAQ block and a direct answer at the top of a post,
 * llms.txt, and robots.txt rules for AI crawlers. The matching audits are `audit-seo` and `audit-geo` (group "seo").
 *
 * - JSON-LD is built from a small, checked set of fields per type (FAQPage, HowTo, Article, Service, LocalBusiness, Product),
 *   stored in one post meta and printed in wp_head on that post only, encoded so it cannot close the script tag. No ratings or
 *   reviews can be written (fake ones get sites penalised).
 * - llms.txt is served by this plugin from an option (nothing is written to disk). A real llms.txt file in the site root, or
 *   another plugin that serves one, wins; the tools say so.
 * - robots.txt rules are added to WordPress's virtual robots.txt through the `robots_txt` filter, and an existing rule group
 *   for the same crawler is removed first so "allow" really allows. A real robots.txt file on disk is not changed.
 * - The FAQ block and the direct answer are inserted between markers (class wpmcp-faq / wpmcp-answer), so running the tool
 *   again replaces them instead of duplicating. Pages built with a page builder are refused (use that builder's tool).
 *
 * Group "geo-edit" (write tools, off by default); the read tools are in group "seo". Honours access levels, the activity log
 * and Undo (post content, schema, llms.txt, crawler rules).
 *
 * @package WPMCPTools
 */

defined( 'ABSPATH' ) || exit;

final class WPMCP_Geo_Edit {

	const GROUP = 'geo-edit';

	const WRITE_TOOLS = array( 'set-schema', 'add-faq', 'set-llms-txt', 'set-ai-crawlers' );

	const META      = '_wpmcp_jsonld';
	const OPT_LLMS  = 'wpmcp_llms_txt';
	const OPT_BOTS  = 'wpmcp_ai_bots';
	const MAX_LLMS  = 100000;
	const TYPES     = array( 'FAQPage', 'HowTo', 'Article', 'Service', 'LocalBusiness', 'Product' );
	const ANSWER_OK = array( 'a' => array( 'href' => true ), 'b' => array(), 'strong' => array(), 'i' => array(), 'em' => array(), 'br' => array() );

	/* ------------------------------------------------------------------ */
	/* Runtime: what the site prints / serves                              */
	/* ------------------------------------------------------------------ */

	public static function init(): void {
		add_action( 'wp_head', array( __CLASS__, 'print_schema' ), 20 );
		add_action( 'init', array( __CLASS__, 'maybe_serve_llms' ), 1 );
		add_filter( 'robots_txt', array( __CLASS__, 'filter_robots' ), 99, 2 );
	}

	public static function print_schema(): void {
		if ( ! is_singular() ) {
			return;
		}
		$map = self::stored( (int) get_queried_object_id() );
		foreach ( $map as $entry ) {
			echo '<script type="application/ld+json">' . wp_json_encode( $entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP ) . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON, tag characters hex-escaped.
		}
	}

	public static function maybe_serve_llms(): void {
		$text = (string) get_option( self::OPT_LLMS, '' );
		if ( '' === $text || empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		$want = wp_parse_url( home_url( '/llms.txt' ), PHP_URL_PATH );
		$got  = wp_parse_url( wp_unslash( (string) $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( $want !== $got ) {
			return;
		}
		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text.
		exit;
	}

	/** Applies the managed allow / block rules to the virtual robots.txt. */
	public static function filter_robots( $output, $public = true ) {
		$out = (string) $output;
		if ( ! $public ) {
			return $out;
		}
		$opt = self::bots_option();
		if ( ! $opt['allow'] && ! $opt['block'] ) {
			return $out;
		}
		return self::rewrite_robots( $out, $opt );
	}

	/** @param array{allow:string[],block:string[]} $opt */
	public static function rewrite_robots( string $text, array $opt ): string {
		$managed = array_map( 'strtolower', array_merge( $opt['allow'], $opt['block'] ) );
		$groups  = array();
		$global  = array();
		$cur     = -1;
		foreach ( preg_split( '/\r\n|\r|\n/', $text ) as $line ) {
			$t = trim( $line );
			if ( '' === $t ) {
				continue;
			}
			if ( preg_match( '/^user-agent\s*:\s*(.+)$/i', $t, $m ) ) {
				if ( $cur < 0 || $groups[ $cur ]['rules'] ) {
					$groups[] = array( 'agents' => array(), 'rules' => array() );
					$cur      = count( $groups ) - 1;
				}
				$groups[ $cur ]['agents'][] = trim( $m[1] );
			} elseif ( preg_match( '/^sitemap\s*:/i', $t ) ) {
				$global[] = $t;
			} elseif ( $cur >= 0 ) {
				$groups[ $cur ]['rules'][] = $t;
			} else {
				$global[] = $t;
			}
		}
		$out = array();
		foreach ( $groups as $g ) {
			$keep = array_values( array_filter( $g['agents'], static function ( $a ) use ( $managed ) {
				return ! in_array( strtolower( $a ), $managed, true );
			} ) );
			if ( ! $keep ) {
				continue;
			}
			$out[] = implode( "\n", array_map( static function ( $a ) {
				return 'User-agent: ' . $a;
			}, $keep ) ) . ( $g['rules'] ? "\n" . implode( "\n", $g['rules'] ) : '' );
		}
		foreach ( $opt['allow'] as $b ) {
			$out[] = 'User-agent: ' . $b . "\nAllow: /";
		}
		foreach ( $opt['block'] as $b ) {
			$out[] = 'User-agent: ' . $b . "\nDisallow: /";
		}
		$res = implode( "\n\n", $out );
		if ( $global ) {
			$res .= ( '' !== $res ? "\n\n" : '' ) . implode( "\n", $global );
		}
		return $res . "\n";
	}

	/* ------------------------------------------------------------------ */
	/* Registration                                                        */
	/* ------------------------------------------------------------------ */

	public static function register(): void {
		$h = 'WPMCP_Helpers';

		WPMCP_Registry::add_group(
			self::GROUP,
			array(
				'label'       => 'SEO / GEO content (write)',
				'description' => 'Add structured data (JSON-LD), a FAQ block and a direct answer to a post, serve llms.txt, and set robots.txt rules for AI crawlers. Off by default.',
			)
		);

		$ro = array( 'readonly' => true, 'idempotent' => true );

		WPMCP_Registry::add(
			'seo',
			'get-schema',
			array(
				'label'       => 'Get structured data of a post',
				'description' => 'The JSON-LD this plugin prints for one post (by type), and which SEO plugin is active (it may print its own Article / WebPage data too).',
				'properties'  => array( 'id' => $h::s_int( 'Post ID.' ) ),
				'required'    => array( 'id' ),
				'capability'  => array( __CLASS__, 'can_edit' ),
				'callback'    => array( __CLASS__, 'get_schema' ),
			) + $ro
		);

		WPMCP_Registry::add(
			'seo',
			'get-llms-txt',
			array(
				'label'       => 'Get llms.txt',
				'description' => 'The llms.txt this plugin serves, whether a real llms.txt file exists in the site root (it would win), and a generated suggestion built from the site\'s pages and latest posts.',
				'properties'  => array(),
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'get_llms' ),
			) + $ro
		);

		WPMCP_Registry::add(
			'seo',
			'get-ai-crawlers',
			array(
				'label'       => 'Get AI crawler rules',
				'description' => 'The allow / block rules this plugin adds to robots.txt, the AI crawlers it knows, whether a real robots.txt file exists (it would win) and which AI crawlers the live robots.txt blocks entirely.',
				'properties'  => array(),
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'get_crawlers' ),
			) + $ro
		);

		WPMCP_Registry::add(
			self::GROUP,
			'set-schema',
			array(
				'label'       => 'Set structured data (JSON-LD)',
				'description' => 'Add, replace or remove one JSON-LD block on a post. Types and data: FAQPage {items:[{q,a}]}; HowTo {name, description?, total_time? (ISO 8601 like PT30M), steps:[{name?,text}]}; Article {headline?, description?, image?, author?}; Service {name?, description, provider?, area_served?}; LocalBusiness {name, description?, telephone?, url?, image?, price_range?, address:{street,locality,region,postal,country}, opening_hours:["Mo-Fr 09:00-18:00"]}; Product {name?, description, image?, sku?, brand?, price?, currency?, availability? InStock|OutOfStock|PreOrder}. Only facts that are visible on the page should be marked up. Yoast / Rank Math already print Article and WebPage data, so prefer the other types. action "remove" deletes the type. dry_run shows the result. Undo in Activity.',
				'properties'  => array(
					'id'      => $h::s_int( 'Post ID.' ),
					'type'    => $h::s_str( 'Schema type.', array( 'enum' => self::TYPES ) ),
					'data'    => $h::s_obj( 'Fields of that type (see description).' ),
					'action'  => $h::s_str( '"set" (default) or "remove".', array( 'enum' => array( 'set', 'remove' ) ) ),
					'dry_run' => $h::s_bool( 'Build and check only.' ),
				),
				'required'    => array( 'id', 'type' ),
				'capability'  => array( __CLASS__, 'can_edit' ),
				'callback'    => array( __CLASS__, 'set_schema' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'add-faq',
			array(
				'label'       => 'Add FAQ and direct answer to a post',
				'description' => 'Put a FAQ section at the end of a post (questions as headings, answers as paragraphs) and/or a short direct answer at the very top, the shapes answer engines quote. Running it again replaces the earlier ones. schema (default true) also sets the FAQPage JSON-LD from the same questions (that part is not part of Undo; remove it with set-schema). Not for pages built with a page builder. items: [{q,a}], answers may use <a>, <b>, <i>, <br>.',
				'properties'  => array(
					'id'            => $h::s_int( 'Post ID.' ),
					'items'         => $h::s_list( '[{q, a}] question and answer pairs (1-30).', 'object' ),
					'heading'       => $h::s_str( 'Heading of the FAQ section. Default "Frequently asked questions".' ),
					'direct_answer' => $h::s_str( 'One or two sentences that answer the post\'s main question, placed at the top.' ),
					'schema'        => $h::s_bool( 'Also set FAQPage JSON-LD (default true).', true ),
					'dry_run'       => $h::s_bool( 'Show what would be inserted; save nothing.' ),
				),
				'required'    => array( 'id' ),
				'capability'  => array( __CLASS__, 'can_edit' ),
				'callback'    => array( __CLASS__, 'add_faq' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'set-llms-txt',
			array(
				'label'       => 'Set llms.txt',
				'description' => 'Serve /llms.txt (a plain-text map of your best pages for AI tools). Give "content" (Markdown), or generate:true to build it from the site name, description, pages and latest posts, or clear:true to stop serving it. Nothing is written to disk. A real llms.txt file in the site root, or another plugin\'s llms.txt, takes precedence. dry_run shows the text. Undo in Activity.',
				'properties'  => array(
					'content'  => $h::s_str( 'The full text.' ),
					'generate' => $h::s_bool( 'Build it from the site.' ),
					'clear'    => $h::s_bool( 'Stop serving llms.txt.' ),
					'dry_run'  => $h::s_bool( 'Show the text; save nothing.' ),
				),
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'set_llms' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'set-ai-crawlers',
			array(
				'label'       => 'Set AI crawler rules',
				'description' => 'Allow or block AI crawlers in robots.txt: {"allow":["GPTBot","ClaudeBot","PerplexityBot"],"block":["CCBot"]}. Names must be ones from get-ai-crawlers. An existing rule group for the same crawler is replaced, so "allow" really allows. Crawlers you do not mention keep their current setting; reset:true removes all rules added by this tool. Works with WordPress\'s virtual robots.txt only. Undo in Activity.',
				'properties'  => array(
					'allow'   => $h::s_list( 'Crawlers to allow.' ),
					'block'   => $h::s_list( 'Crawlers to block.' ),
					'reset'   => $h::s_bool( 'Remove every rule this tool added.' ),
					'dry_run' => $h::s_bool( 'Show the result; save nothing.' ),
				),
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'set_crawlers' ),
			)
		);
	}

	public static function can_edit( $input = null ): bool {
		$id = absint( is_array( $input ) ? ( $input['id'] ?? 0 ) : 0 );
		return $id > 0 && current_user_can( 'edit_post', $id );
	}

	/* ------------------------------------------------------------------ */
	/* Text helpers                                                        */
	/* ------------------------------------------------------------------ */

	private static function plain( $v, int $max = 500 ): string {
		$s = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( is_scalar( $v ) ? (string) $v : '' ) ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $max ) : substr( $s, 0, $max );
	}

	private static function url( $v ): string {
		$u = esc_url_raw( is_scalar( $v ) ? trim( (string) $v ) : '' );
		return ( '' !== $u && preg_match( '#^https?://#i', $u ) ) ? $u : '';
	}

	private static function answer_html( $v ): string {
		$s = trim( wp_kses( is_scalar( $v ) ? (string) $v : '', self::ANSWER_OK ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, 3000 ) : substr( $s, 0, 3000 );
	}

	private static function post_or_error( int $id ) {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || 'trash' === $post->post_status ) {
			return WPMCP_Helpers::error( 'geo_not_found', 'Post ' . $id . ' was not found.', 404 );
		}
		return $post;
	}

	private static function stored( int $id ): array {
		$raw = $id > 0 ? get_post_meta( $id, self::META, true ) : '';
		$map = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
		return is_array( $map ) ? $map : array();
	}

	/* ------------------------------------------------------------------ */
	/* Structured data                                                     */
	/* ------------------------------------------------------------------ */

	/** @return array|WP_Error */
	public static function build_schema( string $type, array $d, $post ) {
		$err = static function ( string $m ) {
			return WPMCP_Helpers::error( 'geo_schema', $m . ' Nothing was changed.' );
		};
		$out = array( '@context' => 'https://schema.org', '@type' => $type );
		switch ( $type ) {
			case 'FAQPage':
				$items = isset( $d['items'] ) && is_array( $d['items'] ) ? array_values( $d['items'] ) : array();
				if ( ! $items || count( $items ) > 30 ) {
					return $err( 'FAQPage needs 1-30 items [{q, a}].' );
				}
				$main = array();
				foreach ( $items as $i => $it ) {
					$q = self::plain( is_array( $it ) ? ( $it['q'] ?? '' ) : '', 300 );
					$a = self::answer_html( is_array( $it ) ? ( $it['a'] ?? '' ) : '' );
					if ( '' === $q || '' === trim( wp_strip_all_tags( $a ) ) ) {
						return $err( 'Item ' . ( $i + 1 ) . ' needs a question "q" and an answer "a".' );
					}
					$main[] = array( '@type' => 'Question', 'name' => $q, 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => $a ) );
				}
				$out['mainEntity'] = $main;
				return $out;
			case 'HowTo':
				$steps = isset( $d['steps'] ) && is_array( $d['steps'] ) ? array_values( $d['steps'] ) : array();
				$name  = self::plain( $d['name'] ?? ( $post ? $post->post_title : '' ), 200 );
				if ( '' === $name || ! $steps || count( $steps ) > 30 ) {
					return $err( 'HowTo needs a name and 1-30 steps [{name?, text}].' );
				}
				$list = array();
				foreach ( $steps as $i => $s ) {
					$text = self::plain( is_array( $s ) ? ( $s['text'] ?? '' ) : '', 1000 );
					if ( '' === $text ) {
						return $err( 'Step ' . ( $i + 1 ) . ' needs "text".' );
					}
					$step = array( '@type' => 'HowToStep', 'text' => $text );
					$sn   = self::plain( is_array( $s ) ? ( $s['name'] ?? '' ) : '', 200 );
					if ( '' !== $sn ) {
						$step['name'] = $sn;
					}
					$list[] = $step;
				}
				$out['name'] = $name;
				if ( ! empty( $d['description'] ) ) {
					$out['description'] = self::plain( $d['description'], 500 );
				}
				if ( ! empty( $d['total_time'] ) ) {
					if ( ! preg_match( '/^P(?!$)(\d+D)?(T(?=\d)(\d+H)?(\d+M)?(\d+S)?)?$/', (string) $d['total_time'] ) ) {
						return $err( 'total_time must be ISO 8601, like PT30M or PT1H15M.' );
					}
					$out['totalTime'] = (string) $d['total_time'];
				}
				$out['step'] = $list;
				return $out;
			case 'Article':
				if ( ! $post ) {
					return $err( 'Article needs a post.' );
				}
				$out['headline']      = self::plain( $d['headline'] ?? $post->post_title, 110 );
				$out['datePublished'] = gmdate( 'c', strtotime( $post->post_date_gmt . ' UTC' ) );
				$out['dateModified']  = gmdate( 'c', strtotime( $post->post_modified_gmt . ' UTC' ) );
				$author               = self::plain( $d['author'] ?? '', 120 );
				if ( '' === $author ) {
					$u      = get_userdata( (int) $post->post_author );
					$author = $u ? self::plain( $u->display_name, 120 ) : '';
				}
				if ( '' !== $author ) {
					$out['author'] = array( '@type' => 'Person', 'name' => $author );
				}
				if ( ! empty( $d['description'] ) ) {
					$out['description'] = self::plain( $d['description'], 300 );
				}
				if ( ! empty( $d['image'] ) && '' !== self::url( $d['image'] ) ) {
					$out['image'] = self::url( $d['image'] );
				}
				if ( '' === $out['headline'] ) {
					return $err( 'Article needs a headline.' );
				}
				return $out;
			case 'Service':
				$name = self::plain( $d['name'] ?? ( $post ? $post->post_title : '' ), 200 );
				$desc = self::plain( $d['description'] ?? '', 1000 );
				if ( '' === $name || '' === $desc ) {
					return $err( 'Service needs a name and a description.' );
				}
				$out['name']        = $name;
				$out['description'] = $desc;
				$out['provider']    = array( '@type' => 'Organization', 'name' => self::plain( $d['provider'] ?? get_bloginfo( 'name' ), 200 ) );
				if ( ! empty( $d['area_served'] ) ) {
					$out['areaServed'] = self::plain( $d['area_served'], 200 );
				}
				if ( $post ) {
					$out['url'] = get_permalink( $post );
				}
				return $out;
			case 'LocalBusiness':
				$name = self::plain( $d['name'] ?? get_bloginfo( 'name' ), 200 );
				if ( '' === $name ) {
					return $err( 'LocalBusiness needs a name.' );
				}
				$out['name'] = $name;
				foreach ( array( 'description' => 1000, 'telephone' => 40, 'price_range' => 20 ) as $k => $max ) {
					if ( ! empty( $d[ $k ] ) ) {
						$out['price_range' === $k ? 'priceRange' : $k] = self::plain( $d[ $k ], $max );
					}
				}
				foreach ( array( 'url', 'image' ) as $k ) {
					if ( ! empty( $d[ $k ] ) ) {
						$u = self::url( $d[ $k ] );
						if ( '' === $u ) {
							return $err( $k . ' must be an http(s) address.' );
						}
						$out[ $k ] = $u;
					}
				}
				if ( ! empty( $d['address'] ) && is_array( $d['address'] ) ) {
					$a   = $d['address'];
					$adr = array( '@type' => 'PostalAddress' );
					foreach ( array( 'street' => 'streetAddress', 'locality' => 'addressLocality', 'region' => 'addressRegion', 'postal' => 'postalCode', 'country' => 'addressCountry' ) as $k => $prop ) {
						if ( ! empty( $a[ $k ] ) ) {
							$adr[ $prop ] = self::plain( $a[ $k ], 200 );
						}
					}
					$out['address'] = $adr;
				}
				if ( ! empty( $d['opening_hours'] ) && is_array( $d['opening_hours'] ) ) {
					$out['openingHours'] = array_values( array_filter( array_map( static function ( $v ) {
						return WPMCP_Geo_Edit::plain( $v, 60 );
					}, array_slice( $d['opening_hours'], 0, 14 ) ), 'strlen' ) );
				}
				return $out;
			case 'Product':
				$name = self::plain( $d['name'] ?? ( $post ? $post->post_title : '' ), 200 );
				$desc = self::plain( $d['description'] ?? '', 1000 );
				if ( '' === $name || '' === $desc ) {
					return $err( 'Product needs a name and a description.' );
				}
				$out['name']        = $name;
				$out['description'] = $desc;
				if ( ! empty( $d['image'] ) && '' !== self::url( $d['image'] ) ) {
					$out['image'] = self::url( $d['image'] );
				}
				if ( ! empty( $d['sku'] ) ) {
					$out['sku'] = self::plain( $d['sku'], 100 );
				}
				if ( ! empty( $d['brand'] ) ) {
					$out['brand'] = array( '@type' => 'Brand', 'name' => self::plain( $d['brand'], 100 ) );
				}
				if ( isset( $d['price'] ) && '' !== (string) $d['price'] ) {
					if ( ! is_numeric( $d['price'] ) || empty( $d['currency'] ) || ! preg_match( '/^[A-Za-z]{3}$/', (string) $d['currency'] ) ) {
						return $err( 'price must be a number and currency a 3-letter code like USD or VND.' );
					}
					$av = (string) ( $d['availability'] ?? 'InStock' );
					if ( ! in_array( $av, array( 'InStock', 'OutOfStock', 'PreOrder' ), true ) ) {
						return $err( 'availability must be InStock, OutOfStock or PreOrder.' );
					}
					$offer = array( '@type' => 'Offer', 'price' => (string) $d['price'], 'priceCurrency' => strtoupper( (string) $d['currency'] ), 'availability' => 'https://schema.org/' . $av );
					if ( $post ) {
						$offer['url'] = get_permalink( $post );
					}
					$out['offers'] = $offer;
				}
				return $out;
		}
		return $err( 'Unknown type.' );
	}

	public static function get_schema( array $input ) {
		$post = self::post_or_error( absint( $input['id'] ?? 0 ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$plugin = class_exists( 'WPMCP_Seo' ) && method_exists( 'WPMCP_Seo', 'seo_plugin' ) ? WPMCP_Seo::seo_plugin() : null;
		return array( 'id' => $post->ID, 'schema' => self::stored( $post->ID ), 'seo_plugin' => $plugin, 'printed_on' => 'this post only (single view)' );
	}

	public static function set_schema( array $input ) {
		$post = self::post_or_error( absint( $input['id'] ?? 0 ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$type = (string) ( $input['type'] ?? '' );
		if ( ! in_array( $type, self::TYPES, true ) ) {
			return WPMCP_Helpers::error( 'geo_schema', 'type must be one of: ' . implode( ', ', self::TYPES ) . '.' );
		}
		$act = (string) ( $input['action'] ?? 'set' );
		$map = self::stored( $post->ID );
		$out = array( 'id' => $post->ID, 'type' => $type, 'dry_run' => ! empty( $input['dry_run'] ), 'saved' => false );
		if ( 'remove' === $act ) {
			if ( ! isset( $map[ $type ] ) ) {
				$out['note'] = 'That type was not set on this post.';
				return $out;
			}
			unset( $map[ $type ] );
		} else {
			$built = self::build_schema( $type, isset( $input['data'] ) && is_array( $input['data'] ) ? $input['data'] : array(), $post );
			if ( is_wp_error( $built ) ) {
				return $built;
			}
			$map[ $type ]   = $built;
			$out['preview'] = $built;
			$plugin         = class_exists( 'WPMCP_Seo' ) && method_exists( 'WPMCP_Seo', 'seo_plugin' ) ? WPMCP_Seo::seo_plugin() : '';
			if ( $plugin && in_array( $type, array( 'Article' ), true ) ) {
				$out['warning'] = 'The active SEO plugin (' . $plugin . ') already prints Article data; two Article blocks can confuse search engines.';
			}
		}
		if ( $out['dry_run'] ) {
			return $out;
		}
		if ( $map ) {
			update_post_meta( $post->ID, self::META, wp_slash( wp_json_encode( $map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) );
		} else {
			delete_post_meta( $post->ID, self::META );
		}
		$out['saved'] = true;
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* FAQ + direct answer                                                 */
	/* ------------------------------------------------------------------ */

	private static function uses_builder( $post ): bool {
		foreach ( array( '_elementor_data', '_fl_builder_data' ) as $k ) {
			if ( '' !== (string) get_post_meta( $post->ID, $k, true ) ) {
				return true;
			}
		}
		return (bool) preg_match( '/\[(vc_row|vc_section|section|et_pb_section|fusion_builder_container)\b/', (string) $post->post_content );
	}

	/** Removes earlier FAQ and / or answer blocks from the content (only the kinds that are being replaced). */
	public static function strip_blocks( string $c, bool $faq = true, bool $answer = true ): string {
		if ( $faq ) {
			$c = preg_replace( '#(?:<!-- wp:group \{"className":"wpmcp-faq"\} -->\s*)?<div class="(?:wp-block-group )?wpmcp-faq">.*?</div>(?:\s*<!-- /wp:group -->)?\s*#s', '', $c );
		}
		if ( $answer ) {
			$c = preg_replace( '#(?:<!-- wp:paragraph \{"className":"wpmcp-answer"\} -->\s*)?<p class="wpmcp-answer">.*?</p>(?:\s*<!-- /wp:paragraph -->)?\s*#s', '', $c );
		}
		return $c;
	}

	public static function faq_html( array $items, string $heading, bool $blocks ): string {
		$inner = '';
		if ( $blocks ) {
			$inner .= '<!-- wp:heading {"level":2} --><h2 class="wp-block-heading">' . esc_html( $heading ) . "</h2><!-- /wp:heading -->\n\n";
			foreach ( $items as $it ) {
				$inner .= '<!-- wp:heading {"level":3} --><h3 class="wp-block-heading">' . esc_html( $it['q'] ) . "</h3><!-- /wp:heading -->\n\n";
				$inner .= '<!-- wp:paragraph --><p>' . $it['a'] . "</p><!-- /wp:paragraph -->\n\n";
			}
			return '<!-- wp:group {"className":"wpmcp-faq"} --><div class="wp-block-group wpmcp-faq">' . "\n" . rtrim( $inner ) . "\n</div><!-- /wp:group -->";
		}
		$inner .= '<h2>' . esc_html( $heading ) . "</h2>\n";
		foreach ( $items as $it ) {
			$inner .= '<h3>' . esc_html( $it['q'] ) . "</h3>\n<p>" . $it['a'] . "</p>\n";
		}
		return '<div class="wpmcp-faq">' . "\n" . rtrim( $inner ) . "\n</div>";
	}

	public static function add_faq( array $input ) {
		$post = self::post_or_error( absint( $input['id'] ?? 0 ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( self::uses_builder( $post ) ) {
			return WPMCP_Helpers::error( 'geo_builder', 'This page is built with a page builder; its content is not in the normal post text. Use the builder\'s own tool (elementor- / beaver- / flatsome- / wpbakery- ), and set the FAQ schema with set-schema. Nothing was changed.' );
		}
		$raw    = isset( $input['items'] ) && is_array( $input['items'] ) ? array_values( $input['items'] ) : array();
		$answer = self::plain( $input['direct_answer'] ?? '', 600 );
		if ( ! $raw && '' === $answer ) {
			return WPMCP_Helpers::error( 'geo_nothing', 'Give "items" and/or "direct_answer".' );
		}
		if ( count( $raw ) > 30 ) {
			return WPMCP_Helpers::error( 'geo_items', 'At most 30 items.' );
		}
		$items = array();
		foreach ( $raw as $i => $it ) {
			$q = self::plain( is_array( $it ) ? ( $it['q'] ?? '' ) : '', 300 );
			$a = self::answer_html( is_array( $it ) ? ( $it['a'] ?? '' ) : '' );
			if ( '' === $q || '' === trim( wp_strip_all_tags( $a ) ) ) {
				return WPMCP_Helpers::error( 'geo_items', 'Item ' . ( $i + 1 ) . ' needs a question "q" and an answer "a". Nothing was changed.' );
			}
			$items[] = array( 'q' => $q, 'a' => $a );
		}
		$content = (string) $post->post_content;
		$blocks  = false !== strpos( $content, '<!-- wp:' );
		$new     = self::strip_blocks( $content, (bool) $items, '' !== $answer );
		if ( '' !== $answer ) {
			$p   = $blocks ? '<!-- wp:paragraph {"className":"wpmcp-answer"} --><p class="wpmcp-answer">' . esc_html( $answer ) . '</p><!-- /wp:paragraph -->' : '<p class="wpmcp-answer">' . esc_html( $answer ) . '</p>';
			$new = $p . "\n\n" . ltrim( $new );
		}
		if ( $items ) {
			$heading = self::plain( $input['heading'] ?? '', 200 );
			$new     = rtrim( $new ) . "\n\n" . self::faq_html( $items, '' !== $heading ? $heading : 'Frequently asked questions', $blocks );
		}
		$dry = ! empty( $input['dry_run'] );
		$out = array( 'id' => $post->ID, 'dry_run' => $dry, 'saved' => false, 'faq_items' => count( $items ), 'direct_answer' => '' !== $answer, 'format' => $blocks ? 'blocks' : 'html' );
		if ( $dry ) {
			$out['preview_tail'] = substr( $new, -1500 );
			return $out;
		}
		if ( $new === $content ) {
			$out['note'] = 'Nothing to change.';
		} else {
			$res = wp_update_post( wp_slash( array( 'ID' => $post->ID, 'post_content' => $new ) ), true );
			if ( is_wp_error( $res ) || ! $res ) {
				return WPMCP_Helpers::error( 'geo_save_failed', 'WordPress could not save the post: ' . ( is_wp_error( $res ) ? $res->get_error_message() : 'unknown error' ) );
			}
			$out['saved'] = true;
		}
		if ( $items && ( ! array_key_exists( 'schema', $input ) || ! empty( $input['schema'] ) ) ) {
			$s = self::set_schema( array( 'id' => $post->ID, 'type' => 'FAQPage', 'data' => array( 'items' => array_map( static function ( $it ) {
				return array( 'q' => $it['q'], 'a' => $it['a'] );
			}, $items ) ) ) );
			$out['schema'] = is_wp_error( $s ) ? 'not set: ' . $s->get_error_message() : 'FAQPage JSON-LD set';
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* llms.txt                                                            */
	/* ------------------------------------------------------------------ */

	public static function generate_llms(): string {
		$name = self::plain( get_bloginfo( 'name' ), 150 );
		$desc = self::plain( get_bloginfo( 'description' ), 300 );
		$txt  = '# ' . ( '' !== $name ? $name : 'Site' ) . "\n";
		if ( '' !== $desc ) {
			$txt .= "\n> " . $desc . "\n";
		}
		$section = static function ( string $title, array $posts ): string {
			if ( ! $posts ) {
				return '';
			}
			$s = "\n## " . $title . "\n\n";
			foreach ( $posts as $p ) {
				$t = WPMCP_Geo_Edit::plain( $p->post_title, 150 );
				$u = get_permalink( $p );
				if ( '' === $t || ! $u ) {
					continue;
				}
				$ex = WPMCP_Geo_Edit::plain( $p->post_excerpt, 160 );
				$s .= '- [' . $t . '](' . $u . ')' . ( '' !== $ex ? ': ' . $ex : '' ) . "\n";
			}
			return $s;
		};
		$pages = get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 'orderby' => 'menu_order title', 'order' => 'ASC', 'numberposts' => 25 ) );
		$posts = get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'orderby' => 'date', 'order' => 'DESC', 'numberposts' => 10 ) );
		return $txt . $section( 'Pages', (array) $pages ) . $section( 'Latest posts', (array) $posts );
	}

	public static function get_llms( array $input = array() ) {
		unset( $input );
		$text = (string) get_option( self::OPT_LLMS, '' );
		$file = file_exists( ABSPATH . 'llms.txt' );
		return array(
			'url'            => home_url( '/llms.txt' ),
			'served_by_this_plugin' => '' !== $text && ! $file,
			'physical_file'  => $file,
			'content'        => $text,
			'suggestion'     => '' === $text ? self::generate_llms() : null,
			'note'           => $file ? 'A real llms.txt file exists in the site root and is served instead of this plugin\'s text.' : null,
		);
	}

	public static function set_llms( array $input ) {
		$dry   = ! empty( $input['dry_run'] );
		$file  = file_exists( ABSPATH . 'llms.txt' );
		$out   = array( 'dry_run' => $dry, 'saved' => false, 'url' => home_url( '/llms.txt' ) );
		if ( $file ) {
			$out['warning'] = 'A real llms.txt file exists in the site root; the web server serves it instead of this text.';
		}
		if ( ! empty( $input['clear'] ) ) {
			$text = '';
		} elseif ( ! empty( $input['generate'] ) ) {
			$text = self::generate_llms();
		} elseif ( isset( $input['content'] ) && is_string( $input['content'] ) ) {
			$text = trim( str_replace( "\0", '', $input['content'] ) ) . "\n";
		} else {
			return WPMCP_Helpers::error( 'geo_nothing', 'Give "content", "generate" or "clear".' );
		}
		if ( strlen( $text ) > self::MAX_LLMS ) {
			return WPMCP_Helpers::error( 'geo_too_long', 'llms.txt is limited to ' . self::MAX_LLMS . ' bytes. Nothing was changed.' );
		}
		$out['content'] = $text;
		if ( $dry ) {
			return $out;
		}
		if ( $text === (string) get_option( self::OPT_LLMS, '' ) ) {
			$out['note'] = 'Nothing to change.';
			return $out;
		}
		if ( '' === $text ) {
			delete_option( self::OPT_LLMS );
		} else {
			update_option( self::OPT_LLMS, $text, false );
		}
		$out['saved'] = true;
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* AI crawlers                                                         */
	/* ------------------------------------------------------------------ */

	private static function known_bots(): array {
		return class_exists( 'WPMCP_Seo' ) ? WPMCP_Seo::AI_BOTS : array( 'GPTBot', 'ClaudeBot', 'PerplexityBot', 'Google-Extended', 'CCBot' );
	}

	/** @return array{allow:string[],block:string[]} */
	public static function bots_option(): array {
		$o = get_option( self::OPT_BOTS, array() );
		$o = is_array( $o ) ? $o : array();
		return array(
			'allow' => array_values( array_filter( (array) ( $o['allow'] ?? array() ), 'is_string' ) ),
			'block' => array_values( array_filter( (array) ( $o['block'] ?? array() ), 'is_string' ) ),
		);
	}

	public static function get_crawlers( array $input = array() ) {
		unset( $input );
		$blocked = null;
		if ( function_exists( 'wp_remote_get' ) && class_exists( 'WPMCP_Seo' ) ) {
			$res = wp_remote_get( home_url( '/robots.txt' ), array( 'timeout' => 5 ) );
			if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
				$blocked = WPMCP_Seo::blocked_bots( (string) wp_remote_retrieve_body( $res ) );
			}
		}
		return array(
			'managed'               => self::bots_option(),
			'known_crawlers'        => self::known_bots(),
			'physical_robots_file'  => file_exists( ABSPATH . 'robots.txt' ),
			'live_robots_blocks'    => $blocked,
			'note'                  => file_exists( ABSPATH . 'robots.txt' ) ? 'A real robots.txt file exists in the site root; WordPress\'s virtual robots.txt (where these rules are added) is not used.' : null,
		);
	}

	public static function set_crawlers( array $input ) {
		$known = array();
		foreach ( self::known_bots() as $b ) {
			$known[ strtolower( $b ) ] = $b;
		}
		$cur = self::bots_option();
		if ( ! empty( $input['reset'] ) ) {
			$new = array( 'allow' => array(), 'block' => array() );
		} else {
			$new = $cur;
			foreach ( array( 'allow', 'block' ) as $side ) {
				$list = isset( $input[ $side ] ) && is_array( $input[ $side ] ) ? $input[ $side ] : array();
				foreach ( $list as $name ) {
					$k = strtolower( trim( (string) $name ) );
					if ( ! isset( $known[ $k ] ) ) {
						return WPMCP_Helpers::error( 'geo_crawler', '"' . $name . '" is not a known AI crawler. Known: ' . implode( ', ', self::known_bots() ) . '. Nothing was changed.' );
					}
					$other = 'allow' === $side ? 'block' : 'allow';
					$new[ $other ] = array_values( array_diff( $new[ $other ], array( $known[ $k ] ) ) );
					if ( ! in_array( $known[ $k ], $new[ $side ], true ) ) {
						$new[ $side ][] = $known[ $k ];
					}
				}
			}
			$both = array_intersect( array_map( 'strtolower', (array) ( $input['allow'] ?? array() ) ), array_map( 'strtolower', (array) ( $input['block'] ?? array() ) ) );
			if ( $both ) {
				return WPMCP_Helpers::error( 'geo_crawler', 'A crawler cannot be both allowed and blocked: ' . implode( ', ', $both ) . '. Nothing was changed.' );
			}
		}
		$dry = ! empty( $input['dry_run'] );
		$out = array( 'dry_run' => $dry, 'saved' => false, 'rules' => $new, 'physical_robots_file' => file_exists( ABSPATH . 'robots.txt' ) );
		if ( $out['physical_robots_file'] ) {
			$out['warning'] = 'A real robots.txt file exists in the site root; it is served instead of WordPress\'s virtual one, so these rules will not show until that file is removed.';
		}
		if ( $dry ) {
			return $out;
		}
		if ( $new === $cur ) {
			$out['note'] = 'Nothing to change.';
			return $out;
		}
		if ( ! $new['allow'] && ! $new['block'] ) {
			delete_option( self::OPT_BOTS );
		} else {
			update_option( self::OPT_BOTS, $new, false );
		}
		$out['saved'] = true;
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Undo (llms.txt and crawler rules; post content / schema use the generic snapshots) */
	/* ------------------------------------------------------------------ */

	const OPTIONS_BY_TOOL = array( 'set-llms-txt' => self::OPT_LLMS, 'set-ai-crawlers' => self::OPT_BOTS );

	public static function snapshot( string $slug, array $input ): ?array {
		if ( ! isset( self::OPTIONS_BY_TOOL[ $slug ] ) || ! empty( $input['dry_run'] ) ) {
			return null;
		}
		$name = self::OPTIONS_BY_TOOL[ $slug ];
		$cur  = get_option( $name, null );
		return array( 'type' => 'geo', 'name' => $name, 'old' => array( 'absent' => null === $cur, 'value' => $cur ) );
	}

	public static function finish( array $snap, $result ): ?array {
		if ( ! is_array( $result ) || empty( $result['saved'] ) ) {
			return null;
		}
		$snap['after'] = get_option( $snap['name'], null );
		return $snap;
	}

	public static function restore( array $snap, $changed ) {
		if ( get_option( $snap['name'], null ) !== ( $snap['after'] ?? null ) ) {
			return $changed; // Changed again since: do not overwrite.
		}
		if ( ! empty( $snap['old']['absent'] ) ) {
			delete_option( $snap['name'] );
		} else {
			update_option( $snap['name'], $snap['old']['value'], false );
		}
		return true;
	}
}
