<?php
/**
 * @font-face rules the browser reads in the order they were written: the modern format first, and
 * one download per font.
 *
 * WHY. A browser takes the FIRST source of a @font-face it can use. Icon-font generators (IcoMoon,
 * Fontello, Avada's custom icon sets) still write the list for Internet Explorer: EOT, then TTF,
 * then WOFF, then SVG, and WOFF2 last or not at all. Every current browser can use TTF, so it
 * downloads the TTF — the heaviest of them — and never looks further. On artprojectgroup.es the
 * icon font «apg» went down as a 26 KB TTF on the critical path, reaching 1 s on a slow phone,
 * while a WOFF of the same font sat unused in the same rule (PageSpeed, 01/12/2026). A second
 * sheet declared the same family again in WOFF2, and the browser fetched both.
 *
 * WHAT IT DOES, and only that:
 * - In each @font-face, the sources are put in the order WOFF2, WOFF, TrueType/OpenType, keeping
 *   local() first and anything it cannot classify in its place relative to the rest. EOT and SVG
 *   fonts are dropped when a WOFF2, WOFF or TrueType source remains: no browser that reads the
 *   page today uses them, and they were only ever listed for IE and old iOS.
 * - A `src` written twice in one rule (the IE «?#iefix» trick) keeps only the last, which is the
 *   one every browser applies anyway.
 * - In a page's own <style> blocks, a @font-face whose family, weight, style, stretch and
 *   unicode-range are exactly those of a LATER @font-face is removed: for identical descriptors
 *   the last rule is the one the browser uses (CSS Fonts 4, §4.2), so the earlier one was only a
 *   second download. Rules that differ in any descriptor are left alone.
 *
 * Nothing is fetched and no font file is touched. A rule this cannot parse is left as it was.
 *
 * @package WPOptimizing
 */

defined( 'ABSPATH' ) || exit;

/**
 * Split a CSS fragment on a separator outside quotes and parentheses. Pure.
 *
 * A data: URI carries «;» and «,», and a quoted family name can carry either: a plain explode()
 * cut them in half.
 *
 * @param string $css Fragment.
 * @param string $sep One character.
 * @return string[]
 */
function wpoptimizing_fontface_split( $css, $sep ) {
	$out   = array();
	$buf   = '';
	$depth = 0;
	$quote = '';
	$len   = strlen( (string) $css );
	for ( $i = 0; $i < $len; $i++ ) {
		$c = $css[ $i ];
		if ( '' !== $quote ) {
			$buf .= $c;
			if ( '\\' === $c && $i + 1 < $len ) {
				$buf .= $css[ ++$i ];
			} elseif ( $c === $quote ) {
				$quote = '';
			}
			continue;
		}
		if ( '"' === $c || "'" === $c ) {
			$quote = $c;
		} elseif ( '(' === $c ) {
			++$depth;
		} elseif ( ')' === $c && $depth > 0 ) {
			--$depth;
		} elseif ( $c === $sep && 0 === $depth ) {
			$out[] = $buf;
			$buf   = '';
			continue;
		}
		$buf .= $c;
	}
	$out[] = $buf;
	return $out;
}

/**
 * The rank of one `src` entry: lower comes first. Pure.
 *
 * @param string $entry One entry of a src list.
 * @return int -1 local(), 0 woff2, 1 woff, 2 truetype/opentype, 5 unknown, 8 eot, 9 svg.
 */
function wpoptimizing_fontface_rank( $entry ) {
	$e = strtolower( trim( (string) $entry ) );
	if ( 0 === strpos( $e, 'local(' ) ) {
		return -1;
	}
	if ( preg_match( '/format\(\s*["\']?([a-z0-9\-]+)/', $e, $m ) ) {
		$map = array(
			'woff2'               => 0,
			'woff2-variations'    => 0,
			'woff'                => 1,
			'woff-variations'     => 1,
			'truetype'            => 2,
			'opentype'            => 2,
			'truetype-variations' => 2,
			'opentype-variations' => 2,
			'embedded-opentype'   => 8,
			'svg'                 => 9,
		);
		if ( isset( $map[ $m[1] ] ) ) {
			return $map[ $m[1] ];
		}
	}
	if ( preg_match( '/url\(\s*["\']?([^"\')]+)/', $e, $m ) ) {
		$path = (string) preg_replace( '/[?#].*$/', '', $m[1] );
		$ext  = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
		$map  = array(
			'woff2' => 0,
			'woff'  => 1,
			'ttf'   => 2,
			'otf'   => 2,
			'eot'   => 8,
			'svg'   => 9,
		);
		if ( isset( $map[ $ext ] ) ) {
			return $map[ $ext ];
		}
	}
	return 5;
}

/**
 * One @font-face body with its sources in order. Pure.
 *
 * @param string $body What is between the braces.
 * @return string The same text when there is nothing to change.
 */
function wpoptimizing_fontface_reorder_body( $body ) {
	$decls = wpoptimizing_fontface_split( (string) $body, ';' );
	$src   = array();
	foreach ( $decls as $i => $decl ) {
		if ( preg_match( '/^\s*src\s*:/i', $decl ) ) {
			$src[] = $i;
		}
	}
	if ( ! $src ) {
		return $body;
	}
	$last  = end( $src );
	$value = (string) preg_replace( '/^\s*src\s*:/i', '', $decls[ $last ] );
	$bang  = '';
	if ( preg_match( '/\s*!important\s*$/i', $value, $m ) ) {
		$bang  = $m[0];
		$value = substr( $value, 0, -strlen( $m[0] ) );
	}
	$entries = array_values( array_filter( array_map( 'trim', wpoptimizing_fontface_split( $value, ',' ) ), 'strlen' ) );
	if ( ! $entries ) {
		return $body;
	}
	$ranked = array();
	$modern = false;
	foreach ( $entries as $pos => $entry ) {
		$rank     = wpoptimizing_fontface_rank( $entry );
		$modern   = $modern || ( $rank >= 0 && $rank <= 2 );
		$ranked[] = array( $rank, $pos, $entry );
	}
	if ( $modern ) {
		$ranked = array_values(
			array_filter(
				$ranked,
				static function ( $r ) {
					return $r[0] < 8;
				}
			)
		);
	}
	usort(
		$ranked,
		static function ( $a, $b ) {
			return $a[0] === $b[0] ? $a[1] - $b[1] : $a[0] - $b[0];
		}
	);
	$new = array();
	foreach ( $ranked as $r ) {
		$new[] = $r[2];
	}
	if ( $new === $entries && 1 === count( $src ) ) {
		return $body;
	}
	$lead = (string) preg_replace( '/^(\s*).*$/s', '$1', $decls[ $last ] );
	$out  = array();
	foreach ( $decls as $i => $decl ) {
		if ( $i === $last ) {
			$out[] = $lead . 'src:' . implode( ',', $new ) . $bang;
		} elseif ( ! in_array( $i, $src, true ) ) {
			$out[] = $decl;
		}
	}
	return implode( ';', $out );
}

/**
 * Every @font-face in a stylesheet with its sources in order. Pure.
 *
 * @param string $css Stylesheet.
 * @return string
 */
function wpoptimizing_fontface_reorder_css( $css ) {
	$css = (string) $css;
	if ( false === stripos( $css, '@font-face' ) ) {
		return $css;
	}
	$out = preg_replace_callback(
		'/(@font-face\s*\{)([^{}]*)(\})/i',
		static function ( $m ) {
			return $m[1] . wpoptimizing_fontface_reorder_body( $m[2] ) . $m[3];
		},
		$css
	);
	return is_string( $out ) ? $out : $css;
}

/**
 * The descriptors that decide which @font-face the browser uses: family, weight, style, stretch
 * and unicode-range, normalised. Pure.
 *
 * @param string $body What is between the braces.
 * @return string '' when it has no family.
 */
function wpoptimizing_fontface_key( $body ) {
	$d = array(
		'font-family'   => '',
		'font-weight'   => '400',
		'font-style'    => 'normal',
		'font-stretch'  => 'normal',
		'unicode-range' => '',
	);
	foreach ( wpoptimizing_fontface_split( (string) $body, ';' ) as $decl ) {
		$parts = explode( ':', $decl, 2 );
		if ( 2 !== count( $parts ) ) {
			continue;
		}
		$name = strtolower( trim( $parts[0] ) );
		if ( array_key_exists( $name, $d ) ) {
			$d[ $name ] = strtolower( trim( (string) preg_replace( '/\s*!important\s*$/i', '', $parts[1] ) ) );
		}
	}
	$d['font-family'] = trim( $d['font-family'], " \t\n\r\"'" );
	if ( '' === $d['font-family'] ) {
		return '';
	}
	$weights            = array(
		'normal' => '400',
		'bold'   => '700',
	);
	$d['font-weight']   = $weights[ $d['font-weight'] ] ?? $d['font-weight'];
	$d['unicode-range'] = (string) preg_replace( '/\s+/', '', $d['unicode-range'] );
	return implode( '|', $d );
}

/**
 * The page's own <style> blocks with their @font-face rules in order and without the earlier of
 * two identical declarations. Pure.
 *
 * @param string $html Page HTML.
 * @return string
 */
function wpoptimizing_fontface_page_css( $html ) {
	$html = (string) $html;
	if ( false === stripos( $html, '@font-face' ) || false === stripos( $html, '<style' ) ) {
		return $html;
	}
	$blocks = array();
	$ok     = preg_match_all( '/(<style\b[^>]*>)(.*?)(<\/style>)/is', $html, $styles, PREG_OFFSET_CAPTURE );
	if ( ! $ok ) {
		return $html;
	}
	// Only blocks that apply everywhere: a rule in a print or a narrow-screen block is not the
	// same rule as one that applies always, even with the same descriptors.
	// Nor a block with a conditional rule inside (@media, @supports…): the regex below also finds
	// the @font-face nested in them, and dropping the unconditional twin of one left the screens
	// the condition does not match with no font at all (Codex, 02/12/2026). Such a block is only
	// reordered, like a print one.
	$media = static function ( $tag, $css = '' ) {
		return ! preg_match( '/\bmedia\s*=\s*["\']?(?!all\b|screen\b)[^"\'>\s]/i', (string) $tag )
			&& ! preg_match( '/@(?:media|supports|container|document|layer|scope|starting-style)\b/i', (string) $css );
	};
	// Which rule is the last of its descriptors, across every block of the page.
	$last = array();
	foreach ( $styles[2] as $n => $css ) {
		if ( ! $media( $styles[1][ $n ][0], $css[0] ) ) {
			continue;
		}
		if ( preg_match_all( '/@font-face\s*\{([^{}]*)\}/i', $css[0], $faces ) ) {
			foreach ( $faces[1] as $k => $body ) {
				$key = wpoptimizing_fontface_key( $body );
				if ( '' !== $key ) {
					$last[ $key ] = $n . ':' . $k;
				}
			}
		}
	}
	// Rebuilt from the end so the offsets of the blocks not yet handled stay valid.
	for ( $n = count( $styles[2] ) - 1; $n >= 0; $n-- ) {
		$css   = (string) $styles[2][ $n ][0];
		$start = (int) $styles[2][ $n ][1];
		if ( false === stripos( $css, '@font-face' ) ) {
			continue;
		}
		if ( ! $media( $styles[1][ $n ][0], $css ) ) {
			$new = wpoptimizing_fontface_reorder_css( $css );
			if ( $new !== $css ) {
				$html = substr_replace( $html, $new, $start, strlen( $css ) );
			}
			continue;
		}
		$k   = -1;
		$new = preg_replace_callback(
			'/@font-face\s*\{([^{}]*)\}/i',
			static function ( $m ) use ( &$k, $n, $last ) {
				++$k;
				$key = wpoptimizing_fontface_key( $m[1] );
				if ( '' !== $key && isset( $last[ $key ] ) && $last[ $key ] !== $n . ':' . $k ) {
					return '';
				}
				return '@font-face{' . wpoptimizing_fontface_reorder_body( $m[1] ) . '}';
			},
			$css
		);
		if ( is_string( $new ) && $new !== $css ) {
			$html = substr_replace( $html, $new, $start, strlen( $css ) );
		}
	}
	return $html;
}

/**
 * Filter callback: the page the cache is about to store.
 *
 * @param string $html Page HTML.
 * @return string
 */
function wpoptimizing_fontface_page_html( $html ) {
	/**
	 * Whether WPOptimizing puts the modern format first in each @font-face and drops the earlier
	 * of two identical @font-face rules in the page.
	 *
	 * @since 0.1.0
	 * @param bool $on On by default.
	 */
	if ( ! apply_filters( 'wpoptimizing_fontface_optimize', true ) ) {
		return $html;
	}
	return wpoptimizing_fontface_page_css( (string) $html );
}
add_filter( 'wpoptimizing_page_cache_html', 'wpoptimizing_fontface_page_html', 15 );
