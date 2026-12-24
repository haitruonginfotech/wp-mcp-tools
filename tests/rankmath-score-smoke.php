<?php
// Stub-based smoke test of the Rank Math score estimate (1.41.3): php tests/rankmath-score-smoke.php
define( 'ABSPATH', sys_get_temp_dir() . '/' );
$GLOBALS['meta'] = array(); $GLOBALS['filters'] = array(); $GLOBALS['post'] = null;
function add_filter( $t, $cb ) { $GLOBALS['filters'][ $t ][] = $cb; }
function get_post_meta( $id, $key = '', $single = false ) { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
function update_post_meta( $id, $key, $val ) { $GLOBALS['meta'][ $id ][ $key ] = $val; return true; }
function get_post( $id ) { return $GLOBALS['post']; }
require dirname( __DIR__ ) . '/includes/abilities/class-rankmath-score.php';

$n = 0; $bad = 0;
function ok( $c, $m ) { global $n, $bad; ++$n; if ( ! $c ) { ++$bad; echo "FAIL: $m\n"; } }
function by_id( array $r ) { $o = array(); foreach ( $r['tests'] as $t ) { $o[ $t['id'] ] = $t; } return $o; }

$long = str_repeat( 'word ', 700 );
$base = array(
	'title' => 'Top 10 SEO tools for 2026', 'description' => 'The best seo tools explained.', 'keywords' => array( 'seo tools' ),
	'slug' => 'best-seo-tools', 'has_thumbnail' => true, 'thumbnail_alt' => '', 'home_host' => 'example.com', 'locale' => 'en',
	'toc' => false, 'content_ai' => false, 'schemas' => array(), 'power_words' => array(),
	'content' => '<p>seo tools help you. ' . $long . '</p><h2>Best seo tools</h2><p><img src="a.jpg" alt="seo tools"> <a href="/about">about</a> <a href="https://other.org/x">ext</a></p>',
);
$r = WPMCP_RankMath_Score::evaluate( $base ); $t = by_id( $r );
ok( 'pass' === $t['keywordInTitle']['status'] && 36 === $t['keywordInTitle']['max'], 'title keyword, English max 36' );
ok( 'pass' === $t['keywordInPermalink']['status'], 'keyword in slug' );
ok( 'pass' === $t['keywordInSubheadings']['status'], 'keyword in H2' );
ok( 'pass' === $t['keywordInImageAlt']['status'], 'keyword in image alt' );
ok( 'pass' === $t['linksHasInternal']['status'] && 'pass' === $t['linksHasExternals']['status'], 'internal + external links' );
ok( 'pass' === $t['titleHasNumber']['status'], 'number in title' );
ok( 'fail' === $t['contentHasTOC']['status'], 'no TOC' );
ok( 'n/a' === $t['hasContentAI']['status'] && 'n/a' === $t['hasProductSchema']['status'], 'optional tests not applicable' );
ok( 'n/a' === $t['titleHasPowerWords']['status'], 'no power words list -> not applicable' );
ok( 2 === $t['lengthContent']['points'] || 3 === $t['lengthContent']['points'], 'length 700 words scores the 600 band' );
ok( is_int( $r['estimated_score'] ) && $r['estimated_score'] > 50 && $r['estimated_score'] <= 100, 'score in range' );
$pts = 0; $max = 0; foreach ( $r['tests'] as $x ) { if ( 'n/a' !== $x['status'] ) { $pts += $x['points']; $max += $x['max']; } }
ok( $pts === $r['points'] && $max === $r['max_points'] && (int) round( $pts / $max * 100 ) === $r['estimated_score'], 'score = points / max * 100' );

// Locale other than English: title keyword worth 38.
$vi = $base; $vi['locale'] = 'vi'; $x = by_id( WPMCP_RankMath_Score::evaluate( $vi ) );
ok( 38 === $x['keywordInTitle']['max'], 'non-English title max 38' );

// No focus keyword: keyword tests drop out, density still counts as 0 of 6.
$nk = $base; $nk['keywords'] = array(); $x = by_id( WPMCP_RankMath_Score::evaluate( $nk ) );
ok( 'n/a' === $x['keywordInTitle']['status'] && 'fail' === $x['keywordDensity']['status'] && 6 === $x['keywordDensity']['max'], 'no keyword: density fails, rest n/a' );

// Keyword density bands, including Rank Math's quirk at exactly 0.75-0.76 and above 1%.
$mk = function ( int $hits, int $total ) use ( $base ) { $p = $base; $p['content'] = '<p>' . str_repeat( 'seo tools ', $hits ) . str_repeat( 'filler ', $total - 2 * $hits ) . '</p>'; return by_id( WPMCP_RankMath_Score::evaluate( $p ) )['keywordDensity']; };
ok( 0 === $mk( 1, 1000 )['points'], 'density 0.10% fails' );
ok( 2 === $mk( 6, 1000 )['points'], 'density 0.60% = fair 2' );
ok( 6 === $mk( 20, 1000 )['points'], 'density 2.00% = best 6' );
ok( 0 === $mk( 30, 1000 )['points'], 'density 3.00% too high' );

// Content length quirk: an exact boundary falls one band.
$len = function ( int $w ) use ( $base ) { $p = $base; $p['content'] = '<p>' . str_repeat( 'x ', $w ) . '</p>'; return by_id( WPMCP_RankMath_Score::evaluate( $p ) )['lengthContent']['points']; };
ok( 0 === $len( 300 ), '300 words = 0' );
ok( 2 === $len( 700 ), '700 words = 2' );
ok( 3 === $len( 1200 ), '1200 words = 3' );
ok( 8 === $len( 2600 ), '2600 words = 8' );
ok( 2 === $len( 1000 ), 'exactly 1000 words = 2 (Rank Math boundary quirk)' );

// Long paragraph, nofollow-only externals, long slug.
$lp = $base; $lp['content'] = '<p>' . str_repeat( 'a ', 130 ) . '</p><p><a href="https://o.org" rel="nofollow">x</a></p>'; $x = by_id( WPMCP_RankMath_Score::evaluate( $lp ) );
ok( 'fail' === $x['contentHasShortParagraphs']['status'], 'paragraph over 120 words' );
ok( 'pass' === $x['linksHasExternals']['status'] && 'fail' === $x['linksNotAllExternals']['status'], 'nofollow external counts as external but not dofollow' );
$ls = $base; $ls['slug'] = str_repeat( 'a', 80 ); ok( 'fail' === by_id( WPMCP_RankMath_Score::evaluate( $ls ) )['lengthPermalink']['status'], 'slug over 75' );

// Vietnamese keyword matched in a slug without accents.
$v = $base; $v['keywords'] = array( 'công cụ AI' ); $v['slug'] = 'tong-hop-cong-cu-ai'; $v['title'] = 'Tổng hợp công cụ AI';
$x = by_id( WPMCP_RankMath_Score::evaluate( $v ) );
ok( 'pass' === $x['keywordInPermalink']['status'], 'Vietnamese keyword found in plain slug' );
ok( 'pass' === $x['keywordInTitle']['status'], 'Vietnamese keyword found in title' );

// Content AI and product schema switch on when present.
$ai = $base; $ai['content_ai'] = true; $ai['schemas'] = array( 'Article' ); $x = by_id( WPMCP_RankMath_Score::evaluate( $ai ) );
ok( 'pass' === $x['hasContentAI']['status'] && 'fail' === $x['hasProductSchema']['status'], 'Content AI passes, Article is not a Product' );

// Saved score status.
WPMCP_RankMath_Score::init();
$GLOBALS['post'] = (object) array( 'post_modified_gmt' => '2026-12-01 10:00:00' );
ok( 'none' === WPMCP_RankMath_Score::saved_score( 1 )['status'], 'no meta -> none' );
update_post_meta( 1, 'rank_math_seo_score', '73' );
ok( 'unknown' === WPMCP_RankMath_Score::saved_score( 1 )['status'], 'score without timestamp -> unknown' );
foreach ( $GLOBALS['filters']['update_post_metadata'] as $cb ) { $cb( null, 1, 'rank_math_seo_score', '73', '' ); }
$GLOBALS['meta'][1]['_wpmcp_rm_score_saved'] = strtotime( '2026-12-01 10:00:30 UTC' );
ok( 'current' === WPMCP_RankMath_Score::saved_score( 1 )['status'], 'saved right after the edit -> current' );
$GLOBALS['post']->post_modified_gmt = '2026-12-02 10:00:00';
ok( 'stale' === WPMCP_RankMath_Score::saved_score( 1 )['status'], 'edited a day later -> stale' );
$before = $GLOBALS['meta'][1]['_wpmcp_rm_score_saved'];
foreach ( $GLOBALS['filters']['add_post_metadata'] as $cb ) { ok( null === $cb( null, 1, 'other_key', 'x', '' ), 'other keys are passed through' ); }
ok( $before === $GLOBALS['meta'][1]['_wpmcp_rm_score_saved'], 'other keys do not touch the timestamp' );

echo $bad ? "$bad of $n checks FAILED\n" : "$n checks passed\n";
exit( $bad ? 1 : 0 );
