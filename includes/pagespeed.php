<?php
/**
 * PageSpeed Insights — fetch Google's PSI/Lighthouse score + Core Web Vitals for the site and
 * show them in the panel. Admin-initiated, read-only: the only outbound effect is one HTTPS
 * GET to the public PSI API with the site's (public) URL. The JSON parser is pure/unit-tested;
 * the runner wraps the HTTP call.
 *
 * @package WPOptimizing
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/bfcache-check.php';

const WPOPTIMIZING_PSI_ENDPOINT = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';

/**
 * Parse a PSI v5 API response into a compact result. Pure (unit-tested).
 *
 * @param array $data Decoded PSI JSON.
 * @return array{score:?int,lab:array<string,string>,field:array<string,mixed>}
 */
function wpoptimizing_psi_parse( array $data ) {
	$out = array(
		'score' => null,
		'lab'   => array(),
		'field' => array(),
	);

	// Overall performance score (0..1 → 0..100).
	$score = $data['lighthouseResult']['categories']['performance']['score'] ?? null;
	if ( is_numeric( $score ) ) {
		$out['score'] = (int) round( (float) $score * 100 );
	}

	// Lab metrics (Lighthouse audits) — keep the human displayValue.
	$audits = isset( $data['lighthouseResult']['audits'] ) && is_array( $data['lighthouseResult']['audits'] )
		? $data['lighthouseResult']['audits'] : array();
	$map    = array(
		'lcp' => 'largest-contentful-paint',
		'fcp' => 'first-contentful-paint',
		'cls' => 'cumulative-layout-shift',
		'tbt' => 'total-blocking-time',
		'si'  => 'speed-index',
		'tti' => 'interactive',
	);
	foreach ( $map as $key => $audit ) {
		if ( isset( $audits[ $audit ]['displayValue'] ) && '' !== (string) $audits[ $audit ]['displayValue'] ) {
			$out['lab'][ $key ] = (string) $audits[ $audit ]['displayValue'];
		}
	}

	// Field data (CrUX) when available — real-user metric percentile + category.
	$metrics = isset( $data['loadingExperience']['metrics'] ) && is_array( $data['loadingExperience']['metrics'] )
		? $data['loadingExperience']['metrics'] : array();
	$fmap    = array(
		'lcp' => 'LARGEST_CONTENTFUL_PAINT_MS',
		'cls' => 'CUMULATIVE_LAYOUT_SHIFT_SCORE',
		'inp' => 'INTERACTION_TO_NEXT_PAINT',
		'fcp' => 'FIRST_CONTENTFUL_PAINT_MS',
	);
	foreach ( $fmap as $key => $metric ) {
		if ( isset( $metrics[ $metric ]['percentile'] ) ) {
			$out['field'][ $key ] = array(
				'value'    => (int) $metrics[ $metric ]['percentile'],
				'category' => isset( $metrics[ $metric ]['category'] ) ? (string) $metrics[ $metric ]['category'] : '',
			);
		}
	}
	if ( isset( $data['loadingExperience']['overall_category'] ) ) {
		$out['field']['overall'] = (string) $data['loadingExperience']['overall_category'];
	}

	// Raw numbers too, for the history (the display strings are localised by Google).
	$out['num'] = array();
	foreach ( array(
		'lcp' => 'largest-contentful-paint',
		'cls' => 'cumulative-layout-shift',
		'tbt' => 'total-blocking-time',
	) as $key => $audit ) {
		if ( isset( $audits[ $audit ]['numericValue'] ) && is_numeric( $audits[ $audit ]['numericValue'] ) ) {
			$out['num'][ $key ] = round( (float) $audits[ $audit ]['numericValue'], 'cls' === $key ? 3 : 0 );
		}
	}

	// Which element was the LCP. Lighthouse 10+ nests it in a list of tables; older versions put
	// the node straight in the first item.
	$out['lcp_element'] = null;
	$items              = $audits['largest-contentful-paint-element']['details']['items'] ?? array();
	if ( is_array( $items ) && ! empty( $items ) ) {
		$first = $items[0];
		$node  = isset( $first['items'][0]['node'] ) ? $first['items'][0]['node'] : ( $first['node'] ?? null );
		if ( is_array( $node ) && ( ! empty( $node['snippet'] ) || ! empty( $node['selector'] ) ) ) {
			$snippet            = (string) ( $node['snippet'] ?? '' );
			$out['lcp_element'] = array(
				'snippet'  => substr( $snippet, 0, 300 ),
				'selector' => substr( (string) ( $node['selector'] ?? '' ), 0, 200 ),
				'image'    => preg_match( '/<img\b[^>]*\ssrc="([^"]+)"/i', $snippet, $m ) ? html_entity_decode( $m[1] ) : '',
			);
		}
	}
	return $out;
}

/**
 * Append a result to the test history (newest first, at most 30). Pure.
 *
 * @param array $history Current history.
 * @param array $result  Parsed result with url/strategy/ts.
 * @return array
 */
function wpoptimizing_psi_history_push( array $history, array $result ) {
	array_unshift(
		$history,
		array(
			'ts'       => (int) ( $result['ts'] ?? 0 ),
			'url'      => (string) ( $result['url'] ?? '' ),
			'page'     => (string) ( $result['page'] ?? '' ),
			'strategy' => (string) ( $result['strategy'] ?? 'mobile' ),
			'score'    => isset( $result['score'] ) ? (int) $result['score'] : null,
			'lcp'      => $result['num']['lcp'] ?? null,
			'cls'      => $result['num']['cls'] ?? null,
			'tbt'      => $result['num']['tbt'] ?? null,
			'element'  => isset( $result['lcp_element']['selector'] ) ? (string) $result['lcp_element']['selector'] : '',
		)
	);
	return array_slice( $history, 0, 30 );
}

/**
 * One URL for each kind of page the site has, so the LCP can be checked template by template:
 * the home page, the newest post, page and product, the shop and the busiest category.
 *
 * @return array<string,string> Key => URL, only the kinds that exist.
 */
function wpoptimizing_psi_template_urls() {
	$out   = array( 'home' => home_url( '/' ) );
	$front = (int) get_option( 'page_on_front' );
	foreach ( array(
		'post'    => 'post',
		'page'    => 'page',
		'product' => 'product',
	) as $key => $type ) {
		if ( ! post_type_exists( $type ) ) {
			continue;
		}
		$ids = get_posts(
			array(
				'post_type'    => $type,
				'post_status'  => 'publish',
				'has_password' => false,
				'numberposts'  => 1,
				'fields'       => 'ids',
				'exclude'      => $front > 0 ? array( $front ) : array(), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- one id, one row.
			)
		);
		if ( ! empty( $ids ) ) {
			$out[ $key ] = (string) get_permalink( (int) $ids[0] );
		}
	}
	if ( function_exists( 'wc_get_page_id' ) && wc_get_page_id( 'shop' ) > 0 ) {
		$out['shop'] = (string) get_permalink( wc_get_page_id( 'shop' ) );
	}
	$cats = get_terms(
		array(
			'taxonomy'   => 'category',
			'orderby'    => 'count',
			'order'      => 'DESC',
			'number'     => 1,
			'hide_empty' => true,
		)
	);
	if ( is_array( $cats ) && ! empty( $cats ) ) {
		$link = get_term_link( $cats[0] );
		if ( is_string( $link ) ) {
			$out['archive'] = $link;
		}
	}
	return array_filter( $out );
}

const WPOPTIMIZING_CRUX_HISTORY_ENDPOINT = 'https://chromeuxreport.googleapis.com/v1/records:queryHistoryRecord';

/**
 * Parse a CrUX History API response into p75 series per metric. Pure.
 *
 * @param array $data Decoded JSON.
 * @return array{periods:string[],metrics:array<string,array<int,float|null>>}
 */
function wpoptimizing_crux_history_parse( array $data ) {
	$out     = array(
		'periods' => array(),
		'metrics' => array(),
	);
	$periods = $data['record']['collectionPeriods'] ?? array();
	foreach ( (array) $periods as $p ) {
		$d                = $p['lastDate'] ?? array();
		$out['periods'][] = sprintf( '%04d-%02d-%02d', (int) ( $d['year'] ?? 0 ), (int) ( $d['month'] ?? 0 ), (int) ( $d['day'] ?? 0 ) );
	}
	$map = array(
		'lcp' => 'largest_contentful_paint',
		'inp' => 'interaction_to_next_paint',
		'cls' => 'cumulative_layout_shift',
	);
	foreach ( $map as $key => $metric ) {
		$p75s = $data['record']['metrics'][ $metric ]['percentilesTimeseries']['p75s'] ?? null;
		if ( is_array( $p75s ) ) {
			$out['metrics'][ $key ] = array_map(
				static function ( $v ) {
					return is_numeric( $v ) ? (float) $v : null;
				},
				$p75s
			);
		}
	}
	return $out;
}

/**
 * Does a parsed history hold at least one value? Pure.
 *
 * @param array $history From wpoptimizing_crux_history_parse().
 * @return bool
 */
function wpoptimizing_crux_history_has_data( array $history ) {
	foreach ( (array) ( $history['metrics'] ?? array() ) as $series ) {
		foreach ( (array) $series as $v ) {
			if ( null !== $v ) {
				return true;
			}
		}
	}
	return false;
}

/**
 * The first and the last window that have a value for some metric, as indexes. Pure.
 *
 * @param array $history From wpoptimizing_crux_history_parse().
 * @return array{0:int,1:int}|null Null when there is none.
 */
function wpoptimizing_crux_history_span( array $history ) {
	$first = null;
	$last  = null;
	foreach ( array_keys( (array) ( $history['periods'] ?? array() ) ) as $i ) {
		foreach ( (array) ( $history['metrics'] ?? array() ) as $series ) {
			$series = array_values( (array) $series );
			if ( isset( $series[ $i ] ) && null !== $series[ $i ] ) {
				$first = null === $first ? (int) $i : $first;
				$last  = (int) $i;
				break;
			}
		}
	}
	return null === $first ? null : array( $first, $last );
}

/**
 * What to say when Google has no real-visitor data for the site.
 *
 * @return string
 */
function wpoptimizing_crux_no_data_message() {
	return __( 'Google does not have real-visitor data for this site yet: it needs enough traffic from Chrome users. Meanwhile, PageSpeed\'s lab measurements keep working.', 'wpoptimizing' );
}

/**
 * Fetch the origin's 25-week Chrome UX Report history (real visitors). Needs an API key with the
 * Chrome UX Report API enabled; stores and returns the parsed series.
 *
 * @return array|WP_Error
 */
function wpoptimizing_crux_history_run() {
	$key = wpoptimizing_psi_key();
	if ( '' === $key ) {
		return new WP_Error( 'wpopt_crux_key', __( 'The Chrome UX Report history needs a Google API key.', 'wpoptimizing' ) );
	}
	$origin   = untrailingslashit( (string) preg_replace( '#^(https?://[^/]+).*$#', '$1', home_url( '/' ) ) );
	$response = wp_remote_post(
		add_query_arg( 'key', rawurlencode( $key ), WPOPTIMIZING_CRUX_HISTORY_ENDPOINT ),
		array(
			'timeout' => 30,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode(
				array(
					'origin'  => $origin,
					'metrics' => array( 'largest_contentful_paint', 'interaction_to_next_paint', 'cumulative_layout_shift' ),
				)
			),
		)
	);
	if ( is_wp_error( $response ) ) {
		return $response;
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	if ( 404 === $code ) {
		delete_option( 'wpoptimizing_crux_history' );
		return new WP_Error( 'wpopt_crux_none', wpoptimizing_crux_no_data_message() );
	}
	if ( 200 !== $code || ! is_array( $body ) ) {
		return wpoptimizing_crux_http_error( $code, is_array( $body ) ? $body : array() );
	}
	$result = wpoptimizing_crux_history_parse( $body );
	// Twenty-five weeks of nothing but empty values is no history: a site with little Chrome
	// traffic got a table of dashes and a green «loaded» (artprojectgroup.es, 02/12/2026).
	if ( ! wpoptimizing_crux_history_has_data( $result ) ) {
		delete_option( 'wpoptimizing_crux_history' );
		return new WP_Error( 'wpopt_crux_none', wpoptimizing_crux_no_data_message() );
	}
	$result['ts'] = time();
	update_option( 'wpoptimizing_crux_history', $result, false );
	return $result;
}

/**
 * Map a 0..100 PSI score to a traffic-light grade. Pure.
 *
 * @param int|null $score Score.
 * @return string 'good'|'ok'|'poor'|'unknown'.
 */
function wpoptimizing_psi_grade( $score ) {
	if ( null === $score || ! is_numeric( $score ) ) {
		return 'unknown';
	}
	$score = (int) $score;
	if ( $score >= 90 ) {
		return 'good';
	}
	return ( $score >= 50 ) ? 'ok' : 'poor';
}

/**
 * Optional PSI API key (raises the keyless quota). Stored as a plain option.
 *
 * @return string
 */
function wpoptimizing_psi_key() {
	$own = wpoptimizing_psi_own_key();
	// On a network a site without a key of its own uses the main site's: one key restricted to
	// the server's IP serves every site, and asking for one per site only left the others on
	// the shared anonymous quota (artprojectgroup.com, 02/12/2026).
	$secondary = '' === $own && function_exists( 'is_multisite' ) && is_multisite() && ! is_main_site();
	return wpoptimizing_psi_key_pick( $own, $secondary ? (string) get_blog_option( get_main_site_id(), 'wpoptimizing_psi_key', '' ) : '' );
}

/**
 * The key to use: this site's own, or else the main site's (only ever passed on a secondary site
 * of a network). Pure.
 *
 * @param string $own  This site's key.
 * @param string $main The main site's key, or ''.
 * @return string
 */
function wpoptimizing_psi_key_pick( $own, $main ) {
	$own = trim( (string) $own );
	return '' !== $own ? $own : trim( (string) $main );
}

/**
 * This site's own key, without the network fallback.
 *
 * @return string
 */
function wpoptimizing_psi_own_key() {
	return (string) get_option( 'wpoptimizing_psi_key', '' );
}

/**
 * Whether the key in use is the main site's, borrowed by a site of the network.
 *
 * @return bool
 */
function wpoptimizing_psi_key_from_main() {
	return '' === wpoptimizing_psi_own_key() && '' !== wpoptimizing_psi_key();
}

/**
 * Run a PageSpeed Insights test for a URL and return the parsed result or a WP_Error. Wraps
 * the single outbound HTTPS GET; no side effects other than the request itself.
 *
 * @param string $url      URL to test (defaults to home_url()).
 * @param string $strategy 'mobile'|'desktop'.
 * @return array|WP_Error
 */
function wpoptimizing_psi_run( $url = '', $strategy = 'mobile' ) {
	$url      = '' !== (string) $url ? esc_url_raw( (string) $url ) : home_url( '/' );
	$strategy = ( 'desktop' === $strategy ) ? 'desktop' : 'mobile';
	$body     = wpoptimizing_psi_request( $url, $strategy, array( 'performance' ) );
	if ( is_wp_error( $body ) ) {
		return $body;
	}
	$result             = wpoptimizing_psi_parse( $body );
	$result['url']      = $url;
	$result['strategy'] = $strategy;
	$result['ts']       = time();
	$result['page']     = (string) array_search( $url, wpoptimizing_psi_template_urls(), true );
	update_option( 'wpoptimizing_psi_result', $result, false );
	$history = get_option( 'wpoptimizing_psi_history', array() );
	update_option( 'wpoptimizing_psi_history', wpoptimizing_psi_history_push( is_array( $history ) ? $history : array(), $result ), false );
	return $result;
}

/**
 * Whether a failed test is worth repeating later: Google's own faults, and a page that only
 * timed out (net::ERR_TIMED_OUT, a dropped connection) while Lighthouse loaded it. A page that
 * answers with a login, maintenance or a block fails the same way every time. Pure.
 *
 * @param int    $code   HTTP status from the API.
 * @param string $google Google's error message.
 * @return bool
 */
function wpoptimizing_psi_error_is_transient( $code, $google ) {
	if ( (int) $code >= 500 ) {
		return true;
	}
	return 1 === preg_match( '/ERR_TIMED_OUT|ERR_CONNECTION_(?:RESET|CLOSED|TIMED_OUT)|ERR_EMPTY_RESPONSE|timed out/i', (string) $google );
}

/**
 * The site's language as PageSpeed takes it (es-ES, pt-PT, zh-CN…), so the audit titles and
 * descriptions come back in the language of whoever reads them.
 *
 * @return string
 */
function wpoptimizing_psi_locale() {
	return function_exists( 'get_user_locale' ) && is_user_logged_in() ? wpoptimizing_psi_locale_code( (string) get_user_locale() ) : wpoptimizing_psi_cron_locale();
}

/**
 * The language the scheduled measurements come in: that of whoever manages the plugin, who
 * reads them, or the site's.
 *
 * @return string
 */
function wpoptimizing_psi_cron_locale() {
	$admin = (string) get_option( 'wpoptimizing_admin_locale', '' );
	return wpoptimizing_psi_locale_code( '' !== $admin ? $admin : (string) get_locale() );
}

/**
 * A WordPress locale as Lighthouse knows it. Lighthouse has a few regional variants (pt-PT,
 * zh-TW, es-419…) and otherwise only the language: «es-ES» is not one of its languages and the
 * whole report came back in English on a Spanish site (artprojectgroup.es, 03/12/2026). Pure.
 *
 * @param string $locale WordPress locale (es_ES, pt_PT, zh_CN…).
 * @return string
 */
function wpoptimizing_psi_locale_code( $locale ) {
	$locale = str_replace( '_', '-', (string) $locale );
	if ( 1 !== preg_match( '/^([a-z]{2,3})(?:-([A-Za-z]{2,4}))?/', $locale, $m ) ) {
		return 'en';
	}
	$regional = array( 'en-GB', 'es-419', 'pt-PT', 'zh-HK', 'zh-TW', 'sr-Latn' );
	$full     = $m[1] . ( isset( $m[2] ) ? '-' . $m[2] : '' );
	if ( in_array( $full, $regional, true ) ) {
		return $full;
	}
	// The Latin American Spanish locales share Lighthouse's es-419.
	if ( 'es' === $m[1] && isset( $m[2] ) && in_array( strtoupper( $m[2] ), array( 'MX', 'AR', 'CO', 'CL', 'PE', 'VE', 'EC', 'GT', 'CR', 'DO', 'UY', 'PR' ), true ) ) {
		return 'es-419';
	}
	return $m[1];
}

/**
 * The key as it may be shown: the last four characters, never the rest. Pure.
 *
 * @param string $key Key.
 * @return string '' when there is none.
 */
function wpoptimizing_psi_key_masked( $key ) {
	$key = (string) $key;
	if ( '' === $key ) {
		return '';
	}
	return str_repeat( '•', 8 ) . substr( $key, -4 );
}

/**
 * One request to PageSpeed Insights: the decoded body, or a WP_Error whose data says whether
 * trying again later makes sense (quota, Google's own errors, a timeout) or not (a bad key, a
 * URL Google cannot reach). The only thing sent is the public URL of the page, the device, the
 * categories, the language and, if there is one, the user's own API key — to Google only.
 *
 * @param string   $url        Public URL.
 * @param string   $strategy   'mobile'|'desktop'.
 * @param string[] $categories performance, accessibility, best-practices, seo.
 * @return array|WP_Error
 */
function wpoptimizing_psi_request( $url, $strategy = 'mobile', array $categories = array( 'performance' ) ) {
	$url = esc_url_raw( (string) $url );
	if ( '' === $url ) {
		return new WP_Error( 'wpopt_psi_url', __( 'No URL to test.', 'wpoptimizing' ) );
	}
	$query = 'url=' . rawurlencode( $url ) . '&strategy=' . ( 'desktop' === $strategy ? 'desktop' : 'mobile' ) . '&locale=' . rawurlencode( wpoptimizing_psi_locale() );
	foreach ( array_intersect( $categories, array( 'performance', 'accessibility', 'best-practices', 'seo' ) ) as $cat ) {
		$query .= '&category=' . rawurlencode( strtoupper( str_replace( '-', '_', $cat ) ) );
	}
	$key = wpoptimizing_psi_key();
	if ( '' !== $key ) {
		$query .= '&key=' . rawurlencode( $key );
	}
	$response = wp_remote_get( WPOPTIMIZING_PSI_ENDPOINT . '?' . $query, array( 'timeout' => 90 ) );
	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'wpopt_psi_net', $response->get_error_message(), array( 'retry' => true ) );
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	if ( 200 !== $code ) {
		return wpoptimizing_psi_http_error( $code, is_array( $body ) ? $body : array() );
	}
	if ( ! is_array( $body ) ) {
		return new WP_Error( 'wpopt_psi_json', __( 'PageSpeed Insights returned an unreadable response.', 'wpoptimizing' ), array( 'retry' => true ) );
	}
	return $body;
}

/**
 * The reasons a Google API error gives, upper-cased in one string with its message, so the
 * callers can tell an API not enabled from a key restriction. Pure.
 *
 * @param array $body Decoded error body.
 * @return string
 */
function wpoptimizing_google_error_reasons( array $body ) {
	$reasons = array();
	foreach ( array( 'details', 'errors' ) as $list ) {
		foreach ( (array) ( $body['error'][ $list ] ?? array() ) as $detail ) {
			if ( is_array( $detail ) && ! empty( $detail['reason'] ) && is_scalar( $detail['reason'] ) ) {
				$reasons[] = strtoupper( (string) $detail['reason'] );
			}
		}
	}
	$status    = isset( $body['error']['status'] ) && is_scalar( $body['error']['status'] ) ? strtoupper( (string) $body['error']['status'] ) : '';
	$reasons[] = $status;
	$reasons[] = isset( $body['error']['message'] ) && is_scalar( $body['error']['message'] ) ? strtoupper( (string) $body['error']['message'] ) : '';
	return implode( ' ', $reasons );
}

/**
 * What a Chrome UX Report error means for the user. Pure.
 *
 * The history uses its own API (chromeuxreport.googleapis.com): a key made for PageSpeed alone
 * gets Google's bare «Permission denied on the service.» in English (artprojectgroup.es,
 * 02/12/2026). The reason is said in the user's language, with Google's text after it.
 *
 * @param int   $code HTTP status.
 * @param array $body Decoded error body.
 * @return WP_Error
 */
function wpoptimizing_crux_http_error( $code, array $body ) {
	$code    = (int) $code;
	$google  = isset( $body['error']['message'] ) && is_scalar( $body['error']['message'] ) ? (string) $body['error']['message'] : '';
	$reasons = wpoptimizing_google_error_reasons( $body );
	if ( 429 === $code ) {
		$msg = __( 'The daily quota of your API key for the Chrome UX Report API is used up. Try again tomorrow.', 'wpoptimizing' );
	} elseif ( false !== strpos( $reasons, 'SERVICE_DISABLED' ) || false !== strpos( $reasons, 'ACCESSNOTCONFIGURED' ) || false !== strpos( $reasons, 'HAS NOT BEEN USED' ) ) {
		$msg = __( 'Google rejected the API key: the Chrome UX Report API is not enabled in the key\'s Google Cloud project. Enable it in the API library (see the key\'s help) and try again in a few minutes.', 'wpoptimizing' );
	} elseif ( false !== strpos( $reasons, 'REFERER' ) || false !== strpos( $reasons, 'REFERRER' ) ) {
		$msg = __( 'Google rejected the API key: it is restricted to websites (HTTP referrers), and the measurements come from your server, which sends none. In the key\'s «Application restrictions» choose «None» or «IP addresses» with your server\'s IP.', 'wpoptimizing' );
	} elseif ( false !== strpos( $reasons, 'IP_ADDRESS_BLOCKED' ) || false !== strpos( $reasons, 'IP ADDRESS' ) ) {
		$msg = __( 'Google rejected the API key: it is restricted to IP addresses and your server\'s is not among them. Add your server\'s IP to the key\'s «Application restrictions», or choose «None».', 'wpoptimizing' );
	} elseif ( false !== strpos( $reasons, 'API_KEY_SERVICE_BLOCKED' ) || false !== strpos( $reasons, 'ARE BLOCKED' ) ) {
		$msg = __( 'Google rejected the API key: its «API restrictions» do not include the Chrome UX Report API. Add it to the key\'s allowed APIs.', 'wpoptimizing' );
	} elseif ( false !== strpos( $reasons, 'API_KEY_INVALID' ) || false !== strpos( $reasons, 'KEY NOT VALID' ) ) {
		$msg = __( 'Google rejected the API key: it is not a valid key. Copy it again, whole, from Credentials in Google Cloud.', 'wpoptimizing' );
	} elseif ( 403 === $code || false !== strpos( $reasons, 'PERMISSION_DENIED' ) ) {
		$msg = __( 'Google does not let this API key use the Chrome UX Report API. Enable that API in the key\'s Google Cloud project and, if the key has «API restrictions», add it to the allowed APIs next to PageSpeed Insights.', 'wpoptimizing' );
	} else {
		/* translators: %d: HTTP status code. */
		$msg = sprintf( __( 'The Chrome UX Report API returned HTTP %d.', 'wpoptimizing' ), $code );
	}
	if ( '' !== $google ) {
		/* translators: 1: our explanation, 2: Google's own message, in English. */
		$msg = sprintf( __( '%1$s (Google: %2$s)', 'wpoptimizing' ), $msg, wp_strip_all_tags( $google ) );
	}
	return new WP_Error( 'wpopt_crux_http', $msg, array( 'status' => $code ) );
}

/**
 * What a PageSpeed error means for the user. Pure.
 *
 * The keyless quota is one pool shared by every site in the world that calls without a key: it
 * ran out on artprojectgroup.es twice in two days without that site having used it. So a 429
 * without a key says so and points to the free key, instead of «try again later».
 *
 * @param int   $code HTTP status.
 * @param array $body Decoded error body.
 * @return WP_Error data: retry (bool), status (int).
 */
function wpoptimizing_psi_http_error( $code, array $body ) {
	$google = isset( $body['error']['message'] ) ? (string) $body['error']['message'] : '';
	if ( 429 === (int) $code ) {
		$msg = '' === wpoptimizing_psi_key()
			? __( 'The shared quota for tests without an API key is used up for today (it is shared by every site that has no key). A free API key gives this site its own quota.', 'wpoptimizing' )
			: __( 'The daily quota of your API key is used up. The pending tests run again later on their own.', 'wpoptimizing' );
		return new WP_Error(
			'wpopt_psi_quota',
			$msg,
			array(
				'retry'  => true,
				'status' => 429,
			)
		);
	}
	if ( ( 400 === (int) $code && false !== stripos( $google, 'API key' ) ) || 403 === (int) $code ) {
		// Google says why: a bare «rejected» left the user guessing between a wrong key, an API
		// not enabled in the project and a restriction the server's requests cannot meet
		// (artprojectgroup.es, 02/12/2026).
		$reasons = wpoptimizing_google_error_reasons( $body );
		if ( false !== strpos( $reasons, 'SERVICE_DISABLED' ) || false !== strpos( $reasons, 'ACCESSNOTCONFIGURED' ) || false !== strpos( $reasons, 'HAS NOT BEEN USED' ) ) {
			$msg = __( 'Google rejected the API key: the PageSpeed Insights API is not enabled in the key\'s Google Cloud project. Enable it in the API library (step 2 of the help) and try again in a few minutes.', 'wpoptimizing' );
		} elseif ( false !== strpos( $reasons, 'REFERER' ) || false !== strpos( $reasons, 'REFERRER' ) ) {
			$msg = __( 'Google rejected the API key: it is restricted to websites (HTTP referrers), and the measurements come from your server, which sends none. In the key\'s «Application restrictions» choose «None» or «IP addresses» with your server\'s IP.', 'wpoptimizing' );
		} elseif ( false !== strpos( $reasons, 'IP_ADDRESS_BLOCKED' ) || false !== strpos( $reasons, 'IP ADDRESS' ) ) {
			$msg = __( 'Google rejected the API key: it is restricted to IP addresses and your server\'s is not among them. Add your server\'s IP to the key\'s «Application restrictions», or choose «None».', 'wpoptimizing' );
		} elseif ( false !== strpos( $reasons, 'API_KEY_SERVICE_BLOCKED' ) || false !== strpos( $reasons, 'ARE BLOCKED' ) ) {
			$msg = __( 'Google rejected the API key: its «API restrictions» do not include the PageSpeed Insights API. Add it to the key\'s allowed APIs.', 'wpoptimizing' );
		} elseif ( false !== strpos( $reasons, 'API_KEY_INVALID' ) || false !== strpos( $reasons, 'KEY NOT VALID' ) ) {
			$msg = __( 'Google rejected the API key: it is not a valid key. Copy it again, whole, from Credentials in Google Cloud.', 'wpoptimizing' );
		} else {
			$msg = __( 'Google rejected the API key: check that it is copied whole and that the PageSpeed Insights API is enabled for it.', 'wpoptimizing' );
		}
		if ( '' !== $google ) {
			/* translators: 1: our explanation, 2: Google's own message, in English. */
			$msg = sprintf( __( '%1$s (Google: %2$s)', 'wpoptimizing' ), $msg, wp_strip_all_tags( $google ) );
		}
		return new WP_Error(
			'wpopt_psi_key',
			$msg,
			array(
				'retry'  => false,
				'status' => (int) $code,
			)
		);
	}
	// Google's own text alone came out in English and with no context: ours first, then theirs.
	if ( (int) $code >= 500 ) {
		$msg = __( 'PageSpeed Insights could not measure the page right now (a fault on Google\'s side or the page took too long). The test is repeated later on its own.', 'wpoptimizing' );
	} elseif ( false !== stripos( $google, 'FAILED_DOCUMENT_REQUEST' ) || false !== stripos( $google, 'ERRORED_DOCUMENT_REQUEST' ) || false !== stripos( $google, 'NO_FCP' ) ) {
		$msg = __( 'PageSpeed Insights could not load the page: check that it opens from outside (no maintenance mode, login, firewall or blocked robots) and try again.', 'wpoptimizing' );
	} else {
		/* translators: %d: HTTP status code. */
		$msg = sprintf( __( 'PageSpeed Insights returned HTTP %d.', 'wpoptimizing' ), (int) $code );
	}
	if ( '' !== $google ) {
		/* translators: 1: our explanation, 2: Google's own message, in English. */
		$msg = sprintf( __( '%1$s (Google: %2$s)', 'wpoptimizing' ), $msg, wp_strip_all_tags( $google ) );
	}
	return new WP_Error(
		'wpopt_psi_http',
		$msg,
		array(
			'retry'  => wpoptimizing_psi_error_is_transient( (int) $code, $google ),
			'status' => (int) $code,
		)
	);
}
