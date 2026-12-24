<?php
/**
 * Rank Math content score, estimated on the server.
 *
 * Rank Math calculates its 0-100 score in the browser (the analyzer in the post editor) and only
 * saves the number when the post is saved there. So the saved value is stale after any change made
 * through MCP. This class repeats the analyzer's tests in PHP: score = sum of points of the tests
 * that apply / sum of their maximum points * 100, the formula and point values of Rank Math 1.0.x.
 *
 * It is an estimate: the editor feeds the tests from its own live data (editor content, resolved
 * title variables, the keyword database, a sentiment lexicon), so a few points can differ.
 * Tests that cannot be repeated here are listed in not_evaluated and left out of the sum.
 *
 * @package WP_MCP_Tools
 */

defined( 'ABSPATH' ) || exit;

final class WPMCP_RankMath_Score {

	const STALE_TOLERANCE = 120; // seconds between the saved score and the last edit.

	/* ------------------------------------------------------------------ */
	/* Saved-score tracking                                                */
	/* ------------------------------------------------------------------ */

	public static function init(): void {
		add_filter( 'update_post_metadata', array( __CLASS__, 'on_score_write' ), 10, 5 );
		add_filter( 'add_post_metadata', array( __CLASS__, 'on_score_write' ), 10, 5 );
	}

	/**
	 * Remember when Rank Math wrote its score. Fires for every write, also when the value is the same.
	 *
	 * @param mixed  $check    Passed through unchanged.
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Meta key.
	 */
	public static function on_score_write( $check, $post_id, $meta_key ) {
		if ( 'rank_math_seo_score' === $meta_key && $post_id ) {
			update_post_meta( (int) $post_id, '_wpmcp_rm_score_saved', time() );
		}
		return $check;
	}

	/**
	 * State of the saved score: none | current | stale | unknown.
	 *
	 * @return array<string,mixed>
	 */
	public static function saved_score( int $post_id ): array {
		$raw = get_post_meta( $post_id, 'rank_math_seo_score', true );
		if ( '' === $raw || ! is_numeric( $raw ) ) {
			return array(
				'score'  => null,
				'status' => 'none',
				'note'   => 'No saved Rank Math score. Rank Math calculates it in the post editor; use estimated_score instead, or open and save the post in the editor.',
			);
		}
		$score    = max( 0, min( 100, (int) $raw ) );
		$saved_at = (int) get_post_meta( $post_id, '_wpmcp_rm_score_saved', true );
		$post     = get_post( $post_id );
		$modified = $post ? (int) strtotime( $post->post_modified_gmt . ' UTC' ) : 0;
		$out      = array( 'score' => $score );
		if ( $saved_at <= 0 ) {
			$out['status'] = 'unknown';
			$out['note']   = 'Score saved by the Rank Math editor at an unknown time (before this plugin tracked it). Compare with estimated_score.';
		} elseif ( $modified > $saved_at + self::STALE_TOLERANCE ) {
			$out['status']   = 'stale';
			$out['saved_at'] = gmdate( 'c', $saved_at );
			$out['note']     = 'The post was changed after this score was saved. Use estimated_score, or open and save the post in the Rank Math editor.';
		} else {
			$out['status']   = 'current';
			$out['saved_at'] = gmdate( 'c', $saved_at );
			$out['note']     = 'Score saved by the Rank Math editor, and the post has not changed since.';
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Estimate for a post                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * Build the analyzer input from a post and evaluate it.
	 *
	 * @return array<string,mixed>
	 */
	public static function estimate_for_post( WP_Post $post, bool $detail = false ): array {
		$kw_raw   = (string) get_post_meta( $post->ID, 'rank_math_focus_keyword', true );
		$keywords = array_values( array_filter( array_map( 'trim', explode( ',', $kw_raw ) ), 'strlen' ) );
		$thumb_id = (int) get_post_thumbnail_id( $post->ID );
		$alt      = $thumb_id ? (string) get_post_meta( $thumb_id, '_wp_attachment_image_alt', true ) : '';

		$schemas = array();
		foreach ( (array) get_post_meta( $post->ID ) as $k => $v ) {
			if ( 0 === strpos( (string) $k, 'rank_math_schema_' ) ) {
				$val = maybe_unserialize( is_array( $v ) ? ( $v[0] ?? '' ) : $v );
				if ( is_array( $val ) && isset( $val['@type'] ) ) {
					$schemas[] = (string) $val['@type'];
				}
			}
		}

		$power = array();
		if ( 'en' === self::short_locale() ) {
			$power = (array) apply_filters( 'rank_math/researches/power_words', array() );
		}

		$home = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$used = null;
		if ( $keywords ) {
			$used = self::keyword_used_elsewhere( $post, $keywords[0] );
		}

		$paper = array(
			'title'         => self::seo_title( $post ),
			'description'   => (string) get_post_meta( $post->ID, 'rank_math_description', true ),
			'keywords'      => $keywords,
			'slug'          => (string) $post->post_name,
			'content'       => (string) $post->post_content,
			'has_thumbnail' => $thumb_id > 0,
			'thumbnail_alt' => $alt,
			'home_host'     => $home,
			'locale'        => self::short_locale(),
			'toc'           => self::has_toc_plugin(),
			'content_ai'    => '' !== (string) get_post_meta( $post->ID, 'rank_math_contentai_score', true ),
			'schemas'       => $schemas,
			'power_words'   => $power,
			'keyword_used'  => $used,
		);
		$res = self::evaluate( $paper );
		if ( ! $detail ) {
			$res['tests'] = array_values( array_filter( $res['tests'], static function ( $t ) {
				return 'fail' === $t['status'];
			} ) );
			$res['tests_shown'] = 'failing tests only; pass detail=true for all';
		}
		return $res;
	}

	private static function short_locale(): string {
		$loc = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		return strtolower( substr( (string) $loc, 0, 2 ) );
	}

	private static function seo_title( WP_Post $post ): string {
		$title = (string) get_post_meta( $post->ID, 'rank_math_title', true );
		if ( '' === trim( $title ) ) {
			$opts  = (array) get_option( 'rank-math-options-titles', array() );
			$title = (string) ( $opts[ 'pt_' . $post->post_type . '_title' ] ?? '%title% %sep% %sitename%' );
		}
		$opts = (array) get_option( 'rank-math-options-titles', array() );
		$sep  = (string) ( $opts['title_separator'] ?? '-' );
		$map  = array(
			'%title%'       => $post->post_title,
			'%sep%'         => $sep,
			'%sitename%'    => get_bloginfo( 'name' ),
			'%sitedesc%'    => get_bloginfo( 'description' ),
			'%year%'        => mysql2date( 'Y', $post->post_date ),
			'%currentyear%' => gmdate( 'Y' ),
			'%date%'        => mysql2date( get_option( 'date_format' ), $post->post_date ),
			'%excerpt%'     => wp_strip_all_tags( $post->post_excerpt ),
		);
		$title = strtr( $title, $map );
		$title = preg_replace( '/%[a-z_]+(\([^)]*\))?%/i', '', $title );
		return trim( preg_replace( '/\s+/', ' ', (string) $title ) );
	}

	private static function has_toc_plugin(): bool {
		$active = (array) get_option( 'active_plugins', array() );
		foreach ( $active as $p ) {
			if ( preg_match( '#^(easy-table-of-contents|table-of-contents-plus|luckywp-table-of-contents|lwptoc)/#', (string) $p ) ) {
				return true;
			}
		}
		return false;
	}

	private static function keyword_used_elsewhere( WP_Post $post, string $keyword ) {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return null;
		}
		$n = $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(1) FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = 'rank_math_focus_keyword' AND p.ID <> %d AND p.post_status NOT IN ('trash','auto-draft') AND SUBSTRING_INDEX(pm.meta_value, ',', 1) = %s",
			$post->ID,
			$keyword
		) );
		return null === $n ? null : ( (int) $n > 0 );
	}

	/* ------------------------------------------------------------------ */
	/* Analyzer (pure, no WordPress calls)                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * @param array<string,mixed> $p Paper: title, description, keywords[], slug, content, has_thumbnail,
	 *                               thumbnail_alt, home_host, locale, toc, content_ai, schemas[],
	 *                               power_words[], keyword_used.
	 * @return array<string,mixed>
	 */
	public static function evaluate( array $p ): array {
		$title    = (string) ( $p['title'] ?? '' );
		$desc     = (string) ( $p['description'] ?? '' );
		$keywords = array_values( (array) ( $p['keywords'] ?? array() ) );
		$kw       = $keywords ? mb_strtolower( (string) $keywords[0] ) : '';
		$slug     = (string) ( $p['slug'] ?? '' );
		$html     = (string) preg_replace( '/<!--[\s\S]*?-->/', '', (string) ( $p['content'] ?? '' ) );
		$lower    = mb_strtolower( $html );
		$thumb    = ! empty( $p['has_thumbnail'] );
		$has_text = '' !== trim( self::strip( $html ) );
		$has_kw   = '' !== $kw;
		$locale   = (string) ( $p['locale'] ?? 'en' );

		$tests   = array();
		$notevl  = array();
		$add     = static function ( string $id, string $label, int $max, ?int $score, string $hint ) use ( &$tests ) {
			// $score null = test does not apply.
			if ( null === $score ) {
				$tests[] = array( 'id' => $id, 'label' => $label, 'status' => 'n/a', 'points' => 0, 'max' => 0, 'hint' => '' );
				return;
			}
			$tests[] = array(
				'id'     => $id,
				'label'  => $label,
				'status' => $score > 0 ? 'pass' : 'fail',
				'points' => $score,
				'max'    => $max,
				'hint'   => $score > 0 ? '' : $hint,
			);
		};

		$words = self::words( self::strip( $lower ) );
		$wc    = count( preg_split( '/\s+/u', trim( self::strip( $html ) ), -1, PREG_SPLIT_NO_EMPTY ) ?: array() );

		// Rich media.
		if ( $has_text || $thumb ) {
			$imgs = preg_match_all( '/<img(?:[^>]+)?>/i', $html ) + preg_match_all( '/\[gallery( [^\]]+?)?\]/i', $html ) + ( $thumb ? 1 : 0 );
			$vids = preg_match_all( '#(?:https?://|)(?:player\.|www\.)?(?:vimeo\.com|youtu(?:be\.com|\.be|be\.googleapis\.com))/(?:video/|embed/|watch\?v=|v/)?[A-Za-z0-9._%-]*#i', $html );
			$is   = array( 0 => 0, 1 => 1, 2 => 2, 3 => 4 );
			$vs   = array( 0 => 0, 1 => 1 );
			$sc   = min( 6, ( $is[ $imgs ] ?? 6 ) + ( $vs[ $vids ] ?? 2 ) );
			$add( 'contentHasAssets', 'Images or video in the content', 6, $sc, 'Add images and/or a video.' );
		} else {
			$add( 'contentHasAssets', 'Images or video in the content', 6, null, '' );
		}

		// Paragraph length.
		if ( $has_text ) {
			$long = false;
			if ( preg_match_all( '#<p(?:[^>]+)?>(.*?)</p>#is', $html, $m ) ) {
				foreach ( $m[1] as $para ) {
					if ( count( preg_split( '/\s+/u', trim( self::strip( $para ) ), -1, PREG_SPLIT_NO_EMPTY ) ?: array() ) > 120 ) {
						$long = true;
						break;
					}
				}
			}
			$add( 'contentHasShortParagraphs', 'Short paragraphs', 3, $long ? 0 : 3, 'At least one paragraph is over 120 words. Split it.' );
		} else {
			$add( 'contentHasShortParagraphs', 'Short paragraphs', 3, null, '' );
		}

		// Table of contents.
		if ( $has_text ) {
			$toc = ! empty( $p['toc'] ) || false !== strpos( $lower, 'wp-block-rank-math-toc-block' );
			$add( 'contentHasTOC', 'Table of contents', 2, $toc ? 2 : 0, 'Add a Table of Contents block.' );
		} else {
			$add( 'contentHasTOC', 'Table of contents', 2, null, '' );
		}

		// Keyword density (max 6).
		if ( $has_text ) {
			$sc = 0;
			$dn = 0.0;
			if ( $has_kw && $wc > 0 ) {
				$clean = implode( ' ', self::words( $html ) );
				$alts  = array();
				foreach ( $keywords as $k ) {
					$alts[] = preg_quote( implode( ' ', self::words( self::quotes( mb_strtolower( (string) $k ) ) ) ), '/' );
				}
				$alts = array_filter( $alts, 'strlen' );
				if ( $alts && '' !== $clean ) {
					$cnt = (int) preg_match_all( '/' . implode( '|', $alts ) . '/iu', $clean );
					$dn  = round( $cnt / $wc * 100, 2 );
					if ( $dn < 0.5 || $dn > 2.5 ) {
						$sc = 0;
					} elseif ( $dn >= 0.5 && $dn < 0.75 ) {
						$sc = 2;
					} elseif ( $dn >= 0.76 && $dn < 1 ) {
						$sc = 3;
					} else {
						$sc = 6; // Rank Math quirk: 0.75-0.76 and 1-2.5 score the best.
					}
				}
			}
			$add( 'keywordDensity', 'Keyword density 0.5-2.5%' . ( $has_kw ? sprintf( ' (now %.2f%%)', $dn ) : '' ), 6, $sc, $has_kw ? 'Keyword density is outside 0.5-2.5%; aim for about 1%.' : 'Set a focus keyword.' );
		} else {
			$add( 'keywordDensity', 'Keyword density 0.5-2.5%', 6, null, '' );
		}

		$kw_clean = $has_kw ? implode( ' ', self::words( self::quotes( $kw ) ) ) : '';
		$has_in   = static function ( string $haystack ) use ( $kw_clean ) {
			$h = implode( ' ', self::words( $haystack ) );
			return '' !== $h && '' !== $kw_clean && false !== mb_strpos( $h, $kw_clean );
		};

		// Keyword in the first 10% of the content.
		if ( $has_kw && $has_text ) {
			$w = $words;
			if ( count( $w ) > 400 ) {
				$w = array_slice( $w, 0, (int) floor( .1 * count( $w ) ) );
			}
			$ok = '' !== $kw_clean && false !== mb_strpos( implode( ' ', $w ), $kw_clean );
			$add( 'keywordIn10Percent', 'Keyword in the first 10% of the content', 3, $ok ? 3 : 0, 'Use the focus keyword near the start of the content.' );
			$add( 'keywordInContent', 'Keyword in the content', 3, $has_in( self::strip( $lower ) ) ? 3 : 0, 'Use the focus keyword in the content.' );
			$sub = false;
			$ws  = self::words( $kw );
			if ( $ws ) {
				$rx  = implode( '[\s\W]+', array_map( static function ( $x ) {
					return preg_quote( $x, '#' );
				}, $ws ) );
				$sub = (bool) preg_match( '#<h[2-6][^>]*>[\s\S]*?' . $rx . '[\s\S]*?</h[2-6]>#iu', $lower );
			}
			$add( 'keywordInSubheadings', 'Keyword in a subheading (H2-H6)', 3, $sub ? 3 : 0, 'Put the focus keyword in at least one H2-H6.' );
		} else {
			foreach ( array( 'keywordIn10Percent' => array( 'Keyword in the first 10% of the content', 3 ), 'keywordInContent' => array( 'Keyword in the content', 3 ), 'keywordInSubheadings' => array( 'Keyword in a subheading (H2-H6)', 3 ) ) as $id => $d ) {
				$add( $id, $d[0], $d[1], null, '' );
			}
		}

		// Image alt.
		$alt = mb_strtolower( (string) ( $p['thumbnail_alt'] ?? '' ) );
		if ( $has_kw && ( $has_text || '' !== trim( $alt ) ) ) {
			$ok = ( $alt === $kw || false !== mb_strpos( $alt, $kw ) );
			if ( ! $ok ) {
				$rx = str_replace( ' ', '.*', preg_quote( implode( ' ', array_unique( explode( ' ', self::quotes( $kw ) ) ) ), '#' ) );
				if ( preg_match_all( '#<img[^>]*\salt=(["\'])(.*?)\1#i', $lower, $m ) ) {
					foreach ( $m[2] as $a ) {
						if ( preg_match( '#' . $rx . '#iu', $a ) ) {
							$ok = true;
							break;
						}
					}
				}
				if ( ! $ok && preg_match( '/\[gallery( [^\]]+?)?\]/i', $lower ) ) {
					$ok = true;
				}
			}
			$add( 'keywordInImageAlt', 'Keyword in an image alt text', 2, $ok ? 2 : 0, 'Put the focus keyword in the alt text of an image.' );
		} else {
			$add( 'keywordInImageAlt', 'Keyword in an image alt text', 2, null, '' );
		}

		// Meta description, title, permalink.
		if ( $has_kw && '' !== trim( $desc ) ) {
			$add( 'keywordInMetaDescription', 'Keyword in the meta description', 2, $has_in( mb_strtolower( $desc ) ) ? 2 : 0, 'Put the focus keyword in the SEO description.' );
		} else {
			$add( 'keywordInMetaDescription', 'Keyword in the meta description', 2, null, '' );
		}
		if ( $has_kw && '' !== trim( $title ) ) {
			$tmax = 'en' === $locale ? 36 : 38;
			$add( 'keywordInTitle', 'Keyword in the SEO title', $tmax, $has_in( mb_strtolower( $title ) ) ? $tmax : 0, 'Put the focus keyword in the SEO title.' );
		} else {
			$add( 'keywordInTitle', 'Keyword in the SEO title', 'en' === $locale ? 36 : 38, null, '' );
		}
		if ( $has_kw && '' !== $slug ) {
			$s  = self::slugify( str_replace( array( '-', '_' ), '-', $slug ) );
			$ks = self::slugify( $kw );
			$add( 'keywordInPermalink', 'Keyword in the URL', 5, ( '' !== $ks && false !== strpos( $s, $ks ) ) ? 5 : 0, 'Put the focus keyword in the URL slug.' );
		} else {
			$add( 'keywordInPermalink', 'Keyword in the URL', 5, null, '' );
		}

		// Content length.
		if ( $has_text ) {
			$b  = array( array( 2500, 8 ), array( 2000, 5 ), array( 1500, 4 ), array( 1000, 3 ), array( 600, 2 ) );
			$n  = 100000;
			$sc = 0;
			foreach ( $b as $row ) { // Same loop as the analyzer, no break: exact boundary counts fall one band.
				if ( $wc >= $row[0] && $wc < $n ) {
					$sc = $row[1];
				}
				$n = $row[0] + 1;
			}
			$add( 'lengthContent', sprintf( 'Content length (%d words)', $wc ), 8, $sc, 'Under 600 words. 2,500 or more scores the best.' );
		} else {
			$add( 'lengthContent', 'Content length', 8, null, '' );
		}
		if ( '' !== $slug ) {
			$add( 'lengthPermalink', 'URL up to 75 characters', 4, strlen( $slug ) > 75 ? 0 : 4, 'The slug is longer than 75 characters.' );
		} else {
			$add( 'lengthPermalink', 'URL up to 75 characters', 4, null, '' );
		}

		// Links.
		if ( $has_text ) {
			$st = self::link_stats( $html, (string) ( $p['home_host'] ?? '' ) );
			$add( 'linksHasExternals', 'External link', 4, ( $st['total'] > 0 && $st['ext'] > 0 ) ? 4 : 0, 'Link out to at least one external page.' );
			$add( 'linksHasInternal', 'Internal link', 5, ( $st['total'] > 0 && $st['int'] > 0 ) ? 5 : 0, 'Link to at least one other page of your site.' );
			$add( 'linksNotAllExternals', 'DoFollow external link', 2, ( $st['total'] > 0 && $st['ext_follow'] > 0 ) ? 2 : 0, 'Add an external link without rel="nofollow".' );
		} else {
			$add( 'linksHasExternals', 'External link', 4, null, '' );
			$add( 'linksHasInternal', 'Internal link', 5, null, '' );
			$add( 'linksNotAllExternals', 'DoFollow external link', 2, null, '' );
		}

		// Title tests.
		if ( '' !== trim( $title ) ) {
			$add( 'titleHasNumber', 'Number in the SEO title', 1, preg_match( '/\d+/', $title ) ? 1 : 0, 'Add a number to the SEO title.' );
			$pw = array_filter( array_map( 'mb_strtolower', (array) ( $p['power_words'] ?? array() ) ), 'strlen' );
			if ( $pw ) {
				$hit = false;
				foreach ( preg_split( '/\s+/u', mb_strtolower( $title ), -1, PREG_SPLIT_NO_EMPTY ) as $tw ) {
					foreach ( $pw as $w ) {
						if ( $tw === $w || ( 0 === mb_strpos( $tw, $w ) && mb_strlen( $tw ) - mb_strlen( $w ) <= 4 ) ) {
							$hit = true;
							break 2;
						}
					}
				}
				$add( 'titleHasPowerWords', 'Power word in the SEO title', 1, $hit ? 1 : 0, 'Add a power word to the SEO title.' );
			} else {
				$add( 'titleHasPowerWords', 'Power word in the SEO title', 1, null, '' );
			}
			if ( 'en' === $locale ) {
				$notevl[] = array( 'id' => 'titleSentiment', 'reason' => 'Needs Rank Math\'s sentiment lexicon (1 point, English only).' );
			}
			if ( $has_kw ) {
				$tw = implode( ' ', self::words( mb_strtolower( $title ) ) );
				$ix = '' === $kw_clean ? false : mb_strpos( $tw, $kw_clean );
				$add( 'titleStartWithKeyword', 'Keyword in the first half of the title', 3, ( false !== $ix && $ix < (int) floor( mb_strlen( $tw ) / 2 ) ) ? 3 : 0, 'Move the focus keyword to the start of the SEO title.' );
			} else {
				$add( 'titleStartWithKeyword', 'Keyword in the first half of the title', 3, null, '' );
			}
		} else {
			$add( 'titleHasNumber', 'Number in the SEO title', 1, null, '' );
			$add( 'titleHasPowerWords', 'Power word in the SEO title', 1, null, '' );
			$add( 'titleStartWithKeyword', 'Keyword in the first half of the title', 3, null, '' );
		}

		// Content AI, product schema.
		$add( 'hasContentAI', 'Content AI used', 5, ! empty( $p['content_ai'] ) ? 5 : null, '' );
		$schemas = array_values( (array) ( $p['schemas'] ?? array() ) );
		if ( $schemas ) {
			$prod = (bool) array_intersect( $schemas, array( 'WooCommerceProduct', 'EDDProduct', 'Product' ) );
			$add( 'hasProductSchema', 'Product schema', 2, $prod ? 2 : 0, 'Add a Product schema.' );
		} else {
			$add( 'hasProductSchema', 'Product schema', 2, null, '' );
		}
		$notevl[] = array( 'id' => 'keywordNotUsed', 'reason' => 'Worth 0 points in Rank Math; reported as keyword_used_elsewhere.' );
		$notevl[] = array( 'id' => 'isReviewEnabled', 'reason' => 'Applies only with a Review schema on the post (2 points).' );

		$pts = 0;
		$max = 0;
		foreach ( $tests as $t ) {
			if ( 'n/a' !== $t['status'] ) {
				$pts += $t['points'];
				$max += $t['max'];
			}
		}
		return array(
			'estimated_score'       => $max > 0 ? (int) round( $pts / $max * 100 ) : null,
			'points'                => $pts,
			'max_points'            => $max,
			'keyword_used_elsewhere' => $p['keyword_used'] ?? null,
			'tests'                 => $tests,
			'not_evaluated'         => $notevl,
			'note'                  => 'Estimate: same tests and points as the Rank Math 1.0.x editor, computed on the server. It can differ by a few points from the number in the editor.',
		);
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	/** HTML to plain text the way the analyzer does (tags, nbsp, repeated spaces). */
	private static function strip( string $s ): string {
		$s = preg_replace( '/<!--[\s\S]*?-->/', '', $s );
		$s = preg_replace( '/<\/?[a-z][^>]*?>/i', '', (string) $s );
		$s = preg_replace( '/&nbsp;|&#160;/i', ' ', (string) $s );
		$s = preg_replace( '/\s{2,}/u', ' ', (string) $s );
		return trim( (string) $s );
	}

	private static function quotes( string $s ): string {
		return str_replace( array( '‘', '’', '‛', '`' ), "'", str_replace( array( '“', '”', '〝', '〞', '〟', '‟', '„' ), '"', $s ) );
	}

	/**
	 * Word list the way the analyzer builds it: strip tags, comments, shortcodes, entities, dashes and
	 * symbols, split on whitespace, trim punctuation at the ends.
	 *
	 * @return string[]
	 */
	private static function words( string $s ): array {
		$s = preg_replace( '/<\/?[a-z][^>]*?>/i', '', (string) preg_replace( '/<!--[\s\S]*?-->/', '', $s ) );
		$s = preg_replace( '/\[[^<>&\/\[\]\x00-\x20=]+?( [^\]]+?)?\]|\[\/[^<>&\/\[\]\x00-\x20=]+?\]/', '', (string) $s );
		$s = preg_replace( '/&nbsp;|&#160;/i', ' ', (string) $s );
		$s = preg_replace( '/&\S+?;/', '', (string) $s );
		$s = preg_replace( '/--|\x{2014}/u', ' ', (string) $s );
		$s = preg_replace( '/[\x{0080}-\x{00BF}\x{00D7}\x{00F7}\x{2000}-\x{2BFF}\x{2E00}-\x{2E7F}]/u', '', (string) $s );
		$s = trim( (string) preg_replace( '/\s{2,}/u', ' ', (string) $s ) );
		if ( '' === $s ) {
			return array();
		}
		$out = array();
		foreach ( preg_split( '/\s/u', $s ) as $w ) {
			$w = preg_replace( '/^[\x{2013}\-\(\)_\[\]’“”"\'.?!:;,¿¡«»‹›—×+&<>]+|[\x{2013}\-\(\)_\[\]’“”"\'.?!:;,¿¡«»‹›—×+&<>]+$/u', '', (string) $w );
			if ( '' !== trim( (string) $w ) ) {
				$out[] = $w;
			}
		}
		return $out;
	}

	private static function slugify( string $s ): string {
		$s = preg_replace( '/[\s\.\/_]+/u', '-', $s );
		$s = trim( (string) $s, '-' );
		$s = self::deburr( mb_strtolower( $s ) );
		return $s;
	}

	private static function deburr( string $s ): string {
		$s = str_replace( array( 'đ', 'Đ' ), array( 'd', 'D' ), $s );
		if ( class_exists( 'Normalizer' ) ) {
			$n = Normalizer::normalize( $s, Normalizer::FORM_D );
			if ( false !== $n ) {
				return (string) preg_replace( '/\p{Mn}+/u', '', $n );
			}
		}
		return function_exists( 'remove_accents' ) ? remove_accents( $s ) : $s;
	}

	/** @return array<string,int> */
	private static function link_stats( string $html, string $home_host ): array {
		$r = array( 'total' => 0, 'int' => 0, 'ext' => 0, 'ext_follow' => 0 );
		if ( ! preg_match_all( '/<a [^>]*href=(["\'])[a-z\/]([^"\']+)[^>]*>/i', $html, $m ) ) {
			return $r;
		}
		$home = preg_replace( '/^www\./i', '', strtolower( $home_host ) );
		foreach ( $m[0] as $i => $tag ) {
			$href = $m[1][ $i ] ? substr( $tag, (int) strpos( $tag, 'href=' ) + 6 ) : '';
			if ( preg_match( '/href=(["\'])(.*?)\1/i', $tag, $hm ) ) {
				$href = $hm[2];
			}
			$r['total']++;
			if ( preg_match( '#^(mailto|tel|sms|javascript):#i', $href ) ) {
				continue;
			}
			$host = '';
			if ( preg_match( '#^(?:https?:)?//([^/?\#:]+)#i', $href, $hh ) ) {
				$host = preg_replace( '/^www\./i', '', strtolower( $hh[1] ) );
			}
			if ( '' === $host || $host === $home ) {
				$r['int']++;
				continue;
			}
			$r['ext']++;
			if ( ! preg_match( '/rel=(["\'])[^"\']*nofollow[^"\']*\1/i', $tag ) ) {
				$r['ext_follow']++;
			}
		}
		return $r;
	}
}
