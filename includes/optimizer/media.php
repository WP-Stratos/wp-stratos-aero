<?php
/**
 * Aero — Images & media: LCP, lazy-loading, dimensions, YouTube previews.
 *
 * One structural scan of the <body> builds a list of images, iframes and
 * background-image elements with their ancestry (hidden-on-device classes,
 * header/footer, carousels). Every media decision reads that one model:
 *
 *  - LCP: picked per device (phone and desktop), including Elementor
 *    container backgrounds resolved from the page's parsed CSS. Background
 *    and device-specific heroes get a <link rel=preload media=…> so each
 *    device fetches exactly its own hero, early, at high priority. Visible
 *    <img> heroes get fetchpriority="high" and are never lazy-loaded.
 *  - Only one high-priority image: competing fetchpriority hints are removed.
 *  - Lazy-loading for everything past the first few images, and for iframes.
 *  - Missing width/height filled in from the file (layout-shift fix).
 *  - YouTube iframes replaced with a click-to-play preview.
 *
 * @package Aero
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Device viewports the LCP model evaluates (Lighthouse mobile / desktop). */
function aero_media_devices() {
	return array(
		'mobile'  => 412,
		'desktop' => 1350,
	);
}

/**
 * Breakpoints for device-hidden classes. Elementor's own configuration is
 * used when available.
 */
function aero_media_breakpoints() {
	$bp = array( 'mobile' => 767, 'tablet' => 1024 );
	if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->breakpoints ) ) {
		try {
			$active = \Elementor\Plugin::$instance->breakpoints->get_active_breakpoints();
			if ( isset( $active['mobile'] ) ) {
				$bp['mobile'] = (int) $active['mobile']->get_value();
			}
			if ( isset( $active['tablet'] ) ) {
				$bp['tablet'] = (int) $active['tablet']->get_value();
			}
		} catch ( \Throwable $e ) { // phpcs:ignore
			// Defaults stand.
		}
	}
	return $bp;
}

// ─── Structural scan ──────────────────────────────────────────────────────────

/**
 * Mask regions whose contents are not markup (scripts, styles, comments,
 * noscript, templates) with spaces, preserving byte offsets.
 */
function aero_media_mask( $html ) {
	return preg_replace_callback(
		'/<script\b.*?<\/script>|<style\b.*?<\/style>|<!--.*?-->|<noscript\b.*?<\/noscript>|<template\b.*?<\/template>|<textarea\b.*?<\/textarea>/is',
		function ( $m ) {
			return str_repeat( ' ', strlen( $m[0] ) );
		},
		$html
	);
}

/**
 * Scan the body into a flat element model.
 *
 * @param string $html Document.
 * @return array [ 'imgs' => [], 'iframes' => [], 'bgs' => [] ]
 */
function aero_media_scan( $html ) {
	$out  = array( 'imgs' => array(), 'iframes' => array(), 'bgs' => array(), 'sections' => array() );
	$body = stripos( $html, '<body' );
	if ( false === $body ) {
		return $out;
	}
	$masked = aero_media_mask( $html );
	if ( ! preg_match_all( '/<(\/?)([a-zA-Z][a-zA-Z0-9:-]*)\b((?:[^>"\']++|"[^"]*"|\'[^\']*\')*)>/', $masked, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE, $body ) ) {
		return $out;
	}

	$void  = array_flip( array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr', 'param' ) );
	$stack = array();
	$order = 0;
	$top   = 0; // top-level content sections seen (outside header/footer)

	foreach ( $m as $hit ) {
		$closing = '/' === $hit[1][0];
		$tag     = strtolower( $hit[2][0] );
		$attrs   = $hit[3][0];
		$offset  = $hit[0][1];
		$length  = strlen( $hit[0][0] );

		if ( $closing ) {
			for ( $k = count( $stack ) - 1; $k >= 0; $k-- ) {
				if ( $stack[ $k ]['tag'] === $tag ) {
					array_splice( $stack, $k );
					break;
				}
			}
			continue;
		}

		$class = '';
		if ( preg_match( '/\sclass\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $attrs, $cm ) ) {
			$class = ' ' . strtolower( $cm[1] . ( isset( $cm[2] ) ? $cm[2] : '' ) ) . ' ';
		}

		// Ancestry flags, inherited.
		$parent = $stack ? $stack[ count( $stack ) - 1 ] : array( 'hide' => array(), 'chrome' => false, 'carousel' => false, 'picture' => -1, 'section' => 0, 'wrapper' => false );
		$hide   = $parent['hide'];
		foreach ( array( 'mobile', 'tablet', 'desktop' ) as $dev ) {
			if ( false !== strpos( $class, ' elementor-hidden-' . $dev . ' ' ) || false !== strpos( $class, ' hidden-' . $dev . ' ' ) || false !== strpos( $class, ' hide-' . $dev . ' ' ) || false !== strpos( $class, ' kb-hide-' . $dev . ' ' ) ) {
				$hide[ $dev ] = true;
			}
		}
		$chrome = $parent['chrome']
			|| 'header' === $tag || 'footer' === $tag || 'nav' === $tag
			|| preg_match( '/data-elementor-type\s*=\s*["\'](?:header|footer|popup)["\']/i', $attrs )
			|| preg_match( '/ (?:site-header|site-footer|main-header|main-footer|masthead|top-bar) /', $class );
		$carousel = $parent['carousel'] || (bool) preg_match( '/swiper|slick|owl-|carousel|splide|marquee|glide|ticker/', $class );

		$section = $parent['section'];
		$wrapper = false; // main/article that opened a section: its <section> children split it
		if ( ! $chrome && ( false !== strpos( $class, ' e-parent ' ) || false !== strpos( $class, ' elementor-top-section ' ) ) ) {
			$top++;
			$section = $top;
		} elseif ( ! $chrome && 0 === $section && in_array( $tag, array( 'main', 'article', 'section' ), true ) ) {
			$top++;
			$section = $top;
			$wrapper = 'section' !== $tag;
		} elseif ( ! $chrome && 'section' === $tag && ! empty( $parent['wrapper'] ) ) {
			// Themes that wrap everything in one <main>: each direct
			// <section> is a band of the page of its own.
			$top++;
			$section = $top;
		}

		if ( $section !== $parent['section'] ) {
			$out['sections'][] = array( 'n' => $section, 'offset' => $offset, 'tag' => substr( $html, $offset, $length ) );
		}

		$node = array(
			'tag'      => $tag,
			'hide'     => $hide,
			'chrome'   => (bool) $chrome,
			'carousel' => $carousel,
			'picture'  => 'picture' === $tag ? $offset : $parent['picture'],
			'section'  => $section,
			'wrapper'  => $wrapper,
		);

		if ( 'img' === $tag ) {
			$out['imgs'][] = array(
				'order'    => $order++,
				'offset'   => $offset,
				'tag'      => substr( $html, $offset, $length ),
				'class'    => $class,
				'hide'     => $hide,
				'chrome'   => $node['chrome'],
				'carousel' => $carousel,
				'picture'  => $parent['picture'],
				'section'  => $section,
			);
		} elseif ( 'iframe' === $tag ) {
			$out['iframes'][] = array(
				'offset' => $offset,
				'tag'    => substr( $html, $offset, $length ),
				'order'  => $order++,
			);
		} else {
			$bg = null;
			if ( preg_match( '/\selementor-element-([0-9a-f]{5,10})\s/', $class, $em ) && preg_match( '/background_background&quot;:&quot;(classic|slideshow)|"background_background":"(classic|slideshow)"/', $attrs, $bm ) ) {
				$bg = array( 'kind' => 'elementor', 'id' => $em[1], 'slideshow' => ( 'slideshow' === $bm[1] || ( isset( $bm[2] ) && 'slideshow' === $bm[2] ) ), 'attrs' => $attrs );
			} elseif ( preg_match( '/\sstyle\s*=\s*(["\'])[^"\']*background(?:-image)?\s*:[^"\']*url\(\s*(?:&quot;|[\'"])?([^)"\'&]+)/i', $attrs, $sm ) ) {
				$bg = array( 'kind' => 'inline', 'url' => html_entity_decode( $sm[2] ) );
			}
			if ( $bg ) {
				$bg['offset']  = $offset;
				$bg['tag']     = substr( $html, $offset, $length );
				$bg['order']   = $order++;
				$bg['hide']    = $hide;
				$bg['chrome']  = $node['chrome'];
				$bg['section'] = $section;
				$bg['carousel'] = $carousel;
				$out['bgs'][]  = $bg;
			}
		}

		if ( ! isset( $void[ $tag ] ) && '/' !== substr( rtrim( $attrs ), -1 ) ) {
			$stack[] = $node;
		}
	}
	return $out;
}

// ─── Background resolution (Elementor) ───────────────────────────────────────

/**
 * Does a media prelude match a viewport width? Handles and-combined
 * min-width/max-width conditions; anything else is treated as matching.
 */
function aero_media_prelude_matches( $prelude, $width ) {
	$p = strtolower( $prelude );
	if ( preg_match( '/\bprint\b/', $p ) && ! preg_match( '/\bscreen\b|\ball\b/', $p ) ) {
		return false;
	}
	$ok = true;
	if ( preg_match_all( '/\((min|max)-width\s*:\s*([\d.]+)(px|em|rem)\s*\)/', $p, $mm, PREG_SET_ORDER ) ) {
		foreach ( $mm as $c ) {
			$v = (float) $c[2] * ( 'px' === $c[3] ? 1 : 16 );
			if ( 'min' === $c[1] && $width < $v ) {
				$ok = false;
			}
			if ( 'max' === $c[1] && $width > $v ) {
				$ok = false;
			}
		}
	}
	if ( preg_match_all( '/width\s*([<>]=?)\s*([\d.]+)px/', $p, $mm, PREG_SET_ORDER ) ) {
		foreach ( $mm as $c ) {
			$v = (float) $c[2];
			if ( ( '<' === $c[1] && ! ( $width < $v ) ) || ( '<=' === $c[1] && ! ( $width <= $v ) ) || ( '>' === $c[1] && ! ( $width > $v ) ) || ( '>=' === $c[1] && ! ( $width >= $v ) ) ) {
				$ok = false;
			}
		}
	}
	return $ok;
}

/**
 * Walk parsed nodes collecting background-image URLs for an element id,
 * in cascade order, with their media preludes.
 */
function aero_media_collect_bg_rules( $nodes, $needle, $prelude, &$found ) {
	foreach ( $nodes as $node ) {
		if ( 'm' === $node[0] ) {
			if ( 'media' === $node[1] || 'supports' === $node[1] || 'layer' === $node[1] || 'container' === $node[1] ) {
				$p = $prelude;
				if ( 'media' === $node[1] ) {
					$p = '' === $prelude ? $node[2] : $prelude . ' and ' . $node[2];
				}
				aero_media_collect_bg_rules( $node[3], $needle, $p, $found );
			}
			continue;
		}
		if ( 'r' !== $node[0] || false === strpos( $node[1], $needle ) ) {
			continue;
		}
		if ( false === stripos( $node[2], 'background' ) ) {
			continue;
		}
		// Only selectors that target the element itself (not ::before overlays
		// or descendants).
		$targets = false;
		foreach ( Aero_CSS_Parser::split_list( $node[1] ) as $sel ) {
			$sel = trim( $sel );
			if ( preg_match( '/' . preg_quote( $needle, '/' ) . '(?:\.[a-z0-9_-]+|:not\([^)]*\))*$/i', $sel ) ) {
				$targets = true;
				break;
			}
		}
		if ( ! $targets ) {
			continue;
		}
		// The last background declaration wins (a url() fallback is often
		// followed by an image-set() with next-gen formats).
		if ( preg_match_all( '/(?:^|;)\s*background(?:-image)?\s*:\s*((?:[^;"\'()]+|"[^"]*"|\'[^\']*\'|\((?:[^()]+|\([^()]*\))*\))+)/i', $node[2], $all ) ) {
			$val  = trim( end( $all[1] ) );
			$url  = '';
			$mime = null;
			if ( preg_match( '/image-set\(\s*(.*)\)/is', $val, $is ) ) {
				// First candidate the browser will pick (Aero lists AVIF/WebP first).
				if ( preg_match( '/url\(\s*["\']?([^"\')]+)["\']?\s*\)[^,]*?(?:type\(\s*["\']([^"\']+)["\']\s*\))?\s*(?:,|$)/i', $is[1], $um ) ) {
					$url  = $um[1];
					$mime = ! empty( $um[2] ) ? $um[2] : null;
				}
			} elseif ( preg_match( '/url\(\s*["\']?([^"\')]+)["\']?\s*\)/i', $val, $um ) ) {
				$url = $um[1];
			} elseif ( preg_match( '/^none\b/i', $val ) ) {
				$url = 'none';
			}
			if ( '' === $url ) {
				continue;
			}
			$found[] = array( 'prelude' => $prelude, 'url' => $url, 'mime' => $mime );
		}
	}
}

/**
 * Background URL per device for an Elementor element.
 *
 * @param Aero_Page $page Context (parsed sheets and inline styles).
 * @param array     $bg   Background element from the scan.
 * @return array device => url|null
 */
function aero_media_resolve_elementor_bg( $page, $bg ) {
	$needle = 'elementor-element-' . $bg['id'];
	$found  = array();

	if ( $bg['slideshow'] && preg_match( '/background_slideshow_gallery&quot;:\[\{&quot;id&quot;:[^,]*,&quot;url&quot;:&quot;([^&]+)&quot;/', $bg['attrs'], $sm ) ) {
		$url = str_replace( '\\/', '/', $sm[1] );
		return array( 'mobile' => $url, 'desktop' => $url );
	}

	foreach ( $page->sheets as $sheet ) {
		if ( is_array( $sheet['nodes'] ) ) {
			$before = count( $found );
			aero_media_collect_bg_rules( $sheet['nodes'], $needle, '', $found );
			for ( $k = $before, $c = count( $found ); $k < $c; $k++ ) {
				$found[ $k ]['base'] = $sheet['src']['base'];
			}
		}
	}
	foreach ( $page->inline_styles as $nodes ) {
		aero_media_collect_bg_rules( $nodes, $needle, '', $found );
	}

	$out = array();
	$mimes = array();
	foreach ( aero_media_devices() as $dev => $width ) {
		$url = null;
		$mimes[ $dev ] = null;
		foreach ( $found as $f ) {
			if ( '' === $f['prelude'] || aero_media_prelude_matches( $f['prelude'], $width ) ) {
				if ( 'none' === $f['url'] ) {
					$url = null;
				} else {
					$u = $f['url'];
					if ( ! empty( $f['base'] ) && ! preg_match( '#^(?:[a-z]+:|//|/)#i', $u ) ) {
						$u = preg_replace( '/url\((.*)\)/', '$1', aero_css_absolutize( 'url(' . $u . ')', $f['base'] ) );
					}
					$url = $u;
					$mimes[ $dev ] = isset( $f['mime'] ) ? $f['mime'] : null;
				}
			}
		}
		$out[ $dev ] = $url;
	}
	$out['_mime'] = $mimes;
	return $out;
}

// ─── Candidate evaluation ─────────────────────────────────────────────────────

function aero_media_attr( $tag, $name ) {
	if ( preg_match( '/\s' . preg_quote( $name, '/' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $m ) ) {
		return html_entity_decode( $m[1] . ( isset( $m[2] ) ? $m[2] : '' ) . ( isset( $m[3] ) ? $m[3] : '' ), ENT_QUOTES );
	}
	return null;
}

/**
 * Is this <img> plausibly a hero (vs. logo, icon, avatar, thumbnail)?
 */
function aero_media_img_is_hero_like( $img ) {
	$tag = $img['tag'];
	$src = (string) aero_media_attr( $tag, 'src' );
	if ( '' === $src || 0 === strpos( $src, 'data:' ) ) {
		return false;
	}
	$hay = strtolower( $src . ' ' . $img['class'] . ' ' . aero_media_attr( $tag, 'alt' ) . ' ' . aero_media_attr( $tag, 'id' ) );
	if ( preg_match( '/logo|icon|avatar|emoji|badge|sprite|flag|payment|gravatar|spinner|loader|placeholder|pixel|tracking|qr-?code|rating|star/', $hay ) ) {
		return false;
	}
	if ( preg_match( '/\.svg(\?|$)/i', $src ) ) {
		return false;
	}
	// Rendered-size hints from inline style.
	$style = (string) aero_media_attr( $tag, 'style' );
	if ( preg_match( '/(?:^|;)\s*(?:max-)?height\s*:\s*(\d+)px/i', $style, $hm ) && (int) $hm[1] < 150 ) {
		return false;
	}
	if ( preg_match( '/(?:^|;)\s*(?:max-)?width\s*:\s*(\d+)px/i', $style, $wm ) && (int) $wm[1] < 200 ) {
		return false;
	}
	$w = (int) aero_media_attr( $tag, 'width' );
	$h = (int) aero_media_attr( $tag, 'height' );
	if ( $w && $w < 250 ) {
		return false;
	}
	if ( $h && $h < 120 ) {
		return false;
	}
	$sizes = (string) aero_media_attr( $tag, 'sizes' );
	if ( preg_match( '/^\(max-width:\s*(\d+)px\)\s*100vw,\s*(\d+)px$/', $sizes, $sz ) && (int) $sz[2] < 250 ) {
		return false;
	}
	if ( ! $w && ! aero_media_attr( $tag, 'srcset' ) ) {
		return false; // no size signal at all
	}
	return true;
}

/**
 * Pick the LCP candidate per device.
 *
 * Considers images and background elements in document order, within the
 * first two top-level content sections, outside header/footer chrome.
 *
 * @return array device => candidate|null; candidate has 'type' img|bg.
 */
function aero_media_pick_lcp( $page, $scan ) {
	$cands = array();
	foreach ( $scan['imgs'] as $img ) {
		$cands[] = array( 'type' => 'img', 'order' => $img['order'], 'data' => $img );
	}
	foreach ( $scan['bgs'] as $bg ) {
		$cands[] = array( 'type' => 'bg', 'order' => $bg['order'], 'data' => $bg );
	}
	usort(
		$cands,
		function ( $a, $b ) {
			return $a['order'] - $b['order'];
		}
	);

	$picked = array();
	foreach ( aero_media_devices() as $dev => $width ) {
		$picked[ $dev ] = null;
		$considered     = 0;
		foreach ( $cands as $c ) {
			$d = $c['data'];
			if ( $d['chrome'] || $d['section'] < 1 || $d['section'] > 2 ) {
				continue;
			}
			if ( ! empty( $d['hide'][ $dev ] ) ) {
				continue;
			}
			// Only the first few content media can be above the fold.
			if ( ++$considered > 6 ) {
				break;
			}
			if ( 'img' === $c['type'] ) {
				if ( $d['carousel'] && $d['order'] !== aero_media_first_in_carousel( $scan, $d ) ) {
					continue;
				}
				if ( ! aero_media_img_is_hero_like( $d ) ) {
					continue;
				}
				$picked[ $dev ] = $c;
				break;
			}
			// Background element.
			if ( 'elementor' === $d['kind'] ) {
				$urls = aero_media_resolve_elementor_bg( $page, $d );
				$url  = isset( $urls[ $dev ] ) ? $urls[ $dev ] : null;
				$mime = isset( $urls['_mime'][ $dev ] ) ? $urls['_mime'][ $dev ] : null;
			} else {
				$url  = $d['url'];
				$mime = null;
			}
			if ( $url && ! preg_match( '/\.svg(\?|$)|^data:/i', $url ) ) {
				$c['url']       = $url;
				$c['mime']      = $mime;
				$picked[ $dev ] = $c;
				break;
			}
		}
	}
	return $picked;
}

/**
 * Replace estimated LCP picks with what real browsers reported. A text or
 * video LCP means no image should compete for the first bytes.
 */
function aero_media_apply_measured_lcp( $page, $scan, $picked, $measured ) {
	foreach ( $measured as $dev => $m ) {
		$kind = $m['lcp']['k'];
		$key  = $m['lcp']['u'];
		if ( 'text' === $kind || 'video' === $kind ) {
			$picked[ $dev ] = null;
			continue;
		}
		if ( 'img' === $kind ) {
			foreach ( $scan['imgs'] as $img ) {
				if ( empty( $img['hide'][ $dev ] ) && aero_measure_img_matches( $img['tag'], $key ) ) {
					$picked[ $dev ] = array( 'type' => 'img', 'order' => $img['order'], 'data' => $img );
					break;
				}
			}
			continue;
		}
		if ( 'bg' === $kind ) {
			foreach ( $scan['bgs'] as $bg ) {
				if ( ! empty( $bg['hide'][ $dev ] ) ) {
					continue;
				}
				if ( 'elementor' === $bg['kind'] ) {
					$urls = aero_media_resolve_elementor_bg( $page, $bg );
					$url  = isset( $urls[ $dev ] ) ? $urls[ $dev ] : null;
					$mime = isset( $urls['_mime'][ $dev ] ) ? $urls['_mime'][ $dev ] : null;
				} else {
					$url  = $bg['url'];
					$mime = null;
				}
				if ( $url && aero_measure_url_key( $url ) === $key ) {
					$picked[ $dev ] = array( 'type' => 'bg', 'order' => $bg['order'], 'data' => $bg, 'url' => $url, 'mime' => $mime );
					break;
				}
			}
		}
	}
	return $picked;
}

/**
 * content-visibility for sections far below the fold on every device, with
 * each device's measured height reserved so the scrollbar doesn't jump.
 */
function aero_media_lazy_render_css( $measured ) {
	if ( ! aero_opt_on( 'aero_lazy_render' ) || ! isset( $measured['mobile'], $measured['desktop'] ) ) {
		return '';
	}
	$mob = $measured['mobile'];
	$dsk = $measured['desktop'];
	$bp  = aero_media_breakpoints();
	$css = '';
	$mq  = '';
	foreach ( $dsk['s'] as $n => $sd ) {
		if ( ! isset( $mob['s'][ $n ] ) || in_array( $n, $mob['x'], true ) || in_array( $n, $dsk['x'], true ) ) {
			continue;
		}
		$sm = $mob['s'][ $n ];
		if ( $sd[0] <= $dsk['h'] + AERO_MEASURE_FAR_PX || $sm[0] <= $mob['h'] + AERO_MEASURE_FAR_PX || $sd[1] < 50 || $sm[1] < 50 ) {
			continue;
		}
		$css .= '[data-aero-s="' . (int) $n . '"]{content-visibility:auto;contain-intrinsic-size:auto ' . (int) $sd[1] . 'px}';
		$mq  .= '[data-aero-s="' . (int) $n . '"]{contain-intrinsic-size:auto ' . (int) $sm[1] . 'px}';
	}
	if ( '' === $css ) {
		return '';
	}
	return $css . '@media (max-width:' . (int) $bp['mobile'] . 'px){' . $mq . '}';
}

function aero_media_first_in_carousel( $scan, $img ) {
	foreach ( $scan['imgs'] as $i ) {
		if ( $i['carousel'] && $i['section'] === $img['section'] ) {
			return $i['order'];
		}
	}
	return $img['order'];
}

/**
 * Best next-gen variant for a background URL (Aero Image Optimizer output).
 *
 * @return array [ url, mime|null ]
 */
function aero_media_bg_best( $url ) {
	if ( function_exists( 'aero_io_background_derivatives' ) && function_exists( 'aero_io_delivery_mode' ) && 'picture' === aero_io_delivery_mode() ) {
		$d = aero_io_background_derivatives( $url );
		if ( $d && $d['avif'] ) {
			return array( $d['avif'], 'image/avif' );
		}
		if ( $d && $d['webp'] ) {
			return array( $d['webp'], 'image/webp' );
		}
	}
	return array( $url, null );
}

/**
 * Media query for a device bucket, from breakpoints.
 */
function aero_media_query_for( $devices ) {
	$bp = aero_media_breakpoints();
	if ( in_array( 'mobile', $devices, true ) && in_array( 'desktop', $devices, true ) ) {
		return '';
	}
	return in_array( 'mobile', $devices, true )
		? '(max-width: ' . $bp['mobile'] . 'px)'
		: '(min-width: ' . ( $bp['mobile'] + 1 ) . 'px)';
}

// ─── Pipeline stage ───────────────────────────────────────────────────────────

/**
 * @param Aero_Page $page Pipeline context.
 */
function aero_media_process( $page ) {
	$scan  = aero_media_scan( $page->html );
	$edits = array(); // offset => [ old, new ]

	// Real-device measurements for this page, when the request is one they
	// describe (not a search or filtered variant of the same path).
	$measured = ( function_exists( 'aero_measure_on' ) && aero_measure_on() && aero_measure_request_ok() ) ? aero_measure_get( aero_measure_path() ) : array();

	$lcp_imgs = array(); // img order => devices
	if ( aero_opt_on( 'aero_preload_lcp' ) ) {
		$picked = aero_media_pick_lcp( $page, $scan );
		if ( $measured ) {
			$picked = aero_media_apply_measured_lcp( $page, $scan, $picked, $measured );
		}

		// Group devices by identical candidate.
		$groups = array();
		foreach ( $picked as $dev => $c ) {
			if ( ! $c ) {
				continue;
			}
			$key = 'img' === $c['type'] ? 'img:' . $c['data']['order'] : 'bg:' . $c['url'];
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array( 'c' => $c, 'devices' => array() );
			}
			$groups[ $key ]['devices'][] = $dev;
		}

		foreach ( $groups as $g ) {
			$c     = $g['c'];
			$media = aero_media_query_for( $g['devices'] );
			if ( '' !== $media && 'img' === $c['type'] && $measured ) {
				// The hero on one device may still be on screen on the other
				// (just not the largest thing there): then it must not be lazy.
				$seen_all = true;
				foreach ( array_diff( array_keys( aero_media_devices() ), $g['devices'] ) as $other ) {
					$hit = false;
					if ( isset( $measured[ $other ] ) && empty( $c['data']['hide'][ $other ] ) ) {
						foreach ( $measured[ $other ]['atf'] as $key ) {
							if ( aero_measure_img_matches( $c['data']['tag'], $key ) ) {
								$hit = true;
								break;
							}
						}
					}
					$seen_all = $seen_all && $hit;
				}
				if ( $seen_all ) {
					$media = '';
				}
			}
			if ( 'bg' === $c['type'] ) {
				// The CSS already names the format (image-set with type()):
				// preload exactly that, or the browser downloads twice.
				list( $href, $mime ) = ! empty( $c['mime'] ) ? array( $c['url'], $c['mime'] ) : aero_media_bg_best( $c['url'] );
				$page->preload_image( $href, $media, $mime );
				$page->note( 'lcp', 'bg ' . ( 'elementor' === $c['data']['kind'] ? '#' . $c['data']['id'] : 'inline' ) . ( $media ? ' [' . implode( '+', $g['devices'] ) . ']' : '' ) );
				continue;
			}
			$img                          = $c['data'];
			$lcp_imgs[ $img['order'] ]    = $g['devices'];
			$tag                          = $img['tag'];
			$new                          = preg_replace( '/\sloading\s*=\s*(["\']?)lazy\1/i', '', $tag );
			$new                          = preg_replace( '/\sfetchpriority\s*=\s*(["\']?)\w+\1/i', '', $new );
			if ( '' === $media ) {
				// Visible everywhere: the tag itself is discovered by the preload
				// scanner; fetchpriority is all it needs.
				$new = preg_replace( '/^<img\b/i', '<img fetchpriority="high"', $new );
				$new = preg_replace( '/\sdecoding\s*=\s*(["\']?)async\1/i', '', $new );
			} else {
				// Device-specific hero: lazy (so hidden devices never fetch it)
				// plus a media-scoped preload for the device that shows it.
				$new  = preg_replace( '/^<img\b/i', '<img loading="lazy"', $new );
				$src  = aero_media_attr( $tag, 'src' );
				$set  = aero_media_picture_source( $page->html, $img );
				$page->preload_image( $set ? $set['first'] : $src, $media, $set ? $set['type'] : null, $set ? $set['srcset'] : aero_media_attr( $tag, 'srcset' ), $set ? $set['sizes'] : aero_media_attr( $tag, 'sizes' ) );
			}
			$edits[ $img['offset'] ] = array( $tag, $new );
			$page->note( 'lcp', 'img #' . $img['order'] . ( $media ? ' [' . implode( '+', $g['devices'] ) . ']' : '' ) );
		}

		// One high-priority image only.
		if ( ! empty( $groups ) ) {
			foreach ( $scan['imgs'] as $img ) {
				if ( isset( $lcp_imgs[ $img['order'] ] ) || isset( $edits[ $img['offset'] ] ) ) {
					continue;
				}
				if ( preg_match( '/\sfetchpriority\s*=\s*(["\']?)high\1/i', $img['tag'] ) ) {
					$edits[ $img['offset'] ] = array( $img['tag'], preg_replace( '/\sfetchpriority\s*=\s*(["\']?)high\1/i', '', $img['tag'] ) );
				}
			}
		}
	}

	// Lazy-loading and dimensions.
	//
	// Eager: the hero, plus the first few images of the header and of the
	// first content section (the "load first N" setting caps both). Anything
	// past the first section is below the fold on a phone — the hero alone
	// fills the screen — so it is lazy regardless of how few images came
	// before it.
	$skip     = (int) aero_opt( 'aero_lazy_skip' );
	$lazy_on  = aero_opt_on( 'aero_lazy_images' );
	$dims_on  = aero_opt_on( 'aero_image_dimensions' );
	$first    = 0;
	foreach ( array_merge( $scan['imgs'], $scan['bgs'] ) as $it ) {
		if ( ! $it['chrome'] && $it['section'] > 0 && ( 0 === $first || $it['section'] < $first ) ) {
			$first = $it['section'];
		}
	}
	// Chrome after the content has started (footer, back-to-top…) is
	// below the fold too.
	$after = PHP_INT_MAX;
	foreach ( array_merge( $scan['imgs'], $scan['bgs'] ) as $it ) {
		if ( ! $it['chrome'] && $first > 0 && $it['section'] > $first && $it['offset'] < $after ) {
			$after = $it['offset'];
		}
	}
	$n_chrome = 0;
	$n_body   = 0;
	foreach ( $scan['imgs'] as $idx => $img ) {
		$cur = isset( $edits[ $img['offset'] ] ) ? $edits[ $img['offset'] ][1] : $img['tag'];
		$new = $cur;

		if ( $img['chrome'] ) {
			$eager = $img['offset'] < $after && $n_chrome++ < $skip;
		} elseif ( $first > 0 && $img['section'] > $first ) {
			$eager = false;
		} else {
			$eager = $n_body++ < $skip;
		}
		if ( $measured ) {
			// Measured devices: eager is exactly what their browsers showed
			// without scrolling. A device not measured yet keeps the estimate.
			$in_view = false;
			foreach ( $measured as $mdata ) {
				foreach ( $mdata['atf'] as $key ) {
					if ( aero_measure_img_matches( $img['tag'], $key ) ) {
						$in_view = true;
						break 2;
					}
				}
			}
			$eager = $in_view || ( count( $measured ) < 2 && $eager );
		}

		if ( $lazy_on && ! $eager && ! isset( $lcp_imgs[ $img['order'] ] )
			&& ! preg_match( '/\sloading\s*=|\sdata-(?:src|lazy-src|lazy|no-lazy|skip-lazy)\b|skip-lazy|no-lazy|lazyload|\sfetchpriority\s*=\s*(["\']?)high/i', $new ) ) {
			$src = (string) aero_media_attr( $new, 'src' );
			if ( '' !== $src && 0 !== strpos( $src, 'data:' ) ) {
				$new = preg_replace( '/^<img\b/i', '<img loading="lazy"', $new );
				if ( ! preg_match( '/\sdecoding\s*=/i', $new ) ) {
					$new = preg_replace( '/^<img\b/i', '<img decoding="async"', $new );
				}
			}
		}

		if ( $dims_on && ( null === aero_media_attr( $new, 'width' ) || null === aero_media_attr( $new, 'height' ) ) ) {
			$new = aero_media_add_dimensions( $new );
		}

		if ( $new !== $img['tag'] ) {
			$edits[ $img['offset'] ] = array( $img['tag'], $new );
		}
	}

	// Inline-style background images past the first section: they would
	// otherwise download with the page, competing with the hero.
	$lcp_bg_urls = array();
	foreach ( isset( $picked ) ? $picked : array() as $c ) {
		if ( $c && 'bg' === $c['type'] ) {
			$lcp_bg_urls[] = $c['url'];
		}
	}
	$bg_lazy = 0;
	if ( $lazy_on && $first > 0 ) {
		foreach ( $scan['bgs'] as $bg ) {
			if ( 'inline' !== $bg['kind'] || $bg['chrome'] || $bg['section'] <= $first || isset( $edits[ $bg['offset'] ] ) || in_array( $bg['url'], $lcp_bg_urls, true ) ) {
				continue;
			}
			$tag = $bg['tag'];
			if ( preg_match( '/data-aero-bg|skip-lazy|no-lazy|data-no-lazy/i', $tag ) || ! preg_match( '/\sstyle\s*=\s*(["\'])(.*?)\1/is', $tag, $sm ) ) {
				continue;
			}
			$style = $sm[2];
			if ( ! preg_match( '/url\(\s*(?:&quot;|["\'])?([^)"\'&]+?)(?:&quot;|["\'])?\s*\)/i', $style, $um ) || false !== stripos( $style, 'image-set' ) ) {
				continue;
			}
			$new_style = str_replace( $um[0], 'none', $style );
			$new_tag   = str_replace( $sm[0], ' style=' . $sm[1] . $new_style . $sm[1] . ' data-aero-bg="' . esc_attr( html_entity_decode( $um[1] ) ) . '"', $tag );
			$edits[ $bg['offset'] ] = array( $tag, $new_tag );
			$bg_lazy++;
		}
	}
	if ( $bg_lazy ) {
		$page->note( 'media', $bg_lazy . ' lazy backgrounds' );
		$page->footer_scripts[] = '<script data-aero-nodelay>(function(d,w){var l=d.querySelectorAll("[data-aero-bg]");function s(e){var u=e.getAttribute("data-aero-bg");if(u){e.style.backgroundImage="url(\""+u+"\")";e.removeAttribute("data-aero-bg")}}'
			. 'if(!("IntersectionObserver"in w)){l.forEach(s);return}var o=new IntersectionObserver(function(es){es.forEach(function(x){if(x.isIntersecting){s(x.target);o.unobserve(x.target)}})},{rootMargin:"400px 0px"});l.forEach(function(e){o.observe(e)});w.addEventListener("beforeprint",function(){l.forEach(s)})})(document,window);</script>';
	}

	// Iframes: YouTube previews and lazy-loading.
	$facade_used = false;
	foreach ( $scan['iframes'] as $f ) {
		$tag = $f['tag'];
		$src = (string) aero_media_attr( $tag, 'src' );
		if ( aero_opt_on( 'aero_youtube_facade' ) && preg_match( '#^(?:https?:)?//(?:www\.)?youtube(?:-nocookie)?\.com/embed/([A-Za-z0-9_-]{11})#', $src, $ym ) && false === stripos( $tag, 'data-aero-nofacade' ) ) {
			$close = stripos( $page->html, '</iframe>', $f['offset'] );
			if ( false !== $close ) {
				$full                  = substr( $page->html, $f['offset'], $close + 9 - $f['offset'] );
				$edits[ $f['offset'] ] = array( $full, aero_media_youtube_facade( $tag, $src, $ym[1] ) );
				$facade_used           = true;
				continue;
			}
		}
		if ( aero_opt_on( 'aero_lazy_iframes' ) && ! preg_match( '/\sloading\s*=/i', $tag ) && '' !== $src && 0 !== stripos( $src, 'about:' ) && false === stripos( $src, 'data:' ) ) {
			$edits[ $f['offset'] ] = array( $tag, preg_replace( '/^<iframe\b/i', '<iframe loading="lazy"', $tag ) );
		}
	}

	// Section marks: the measuring script reports per section, and sections
	// far below the fold on every device skip rendering until scrolled near.
	if ( function_exists( 'aero_measure_on' ) && aero_measure_on() && aero_measure_request_ok() && $scan['sections'] ) {
		foreach ( $scan['sections'] as $sec ) {
			$cur = isset( $edits[ $sec['offset'] ] ) ? $edits[ $sec['offset'] ] : array( $sec['tag'], $sec['tag'] );
			if ( false === stripos( $cur[1], 'data-aero-s=' ) ) {
				$cur[1] = preg_replace( '/^<([a-zA-Z][a-zA-Z0-9:-]*)/', '<$1 data-aero-s="' . (int) $sec['n'] . '"', $cur[1], 1 );
			}
			$edits[ $sec['offset'] ] = $cur;
		}
		$css = aero_media_lazy_render_css( $measured );
		if ( $css ) {
			$page->head_late[] = '<style id="aero-lazy-render">' . $css . '</style>';
		}
	}
	if ( $measured ) {
		$page->note( 'measured', implode( '+', array_keys( $measured ) ) );
	}

	// Apply edits back-to-front so offsets stay valid.
	krsort( $edits );
	$html = $page->html;
	foreach ( $edits as $offset => $e ) {
		if ( substr( $html, $offset, strlen( $e[0] ) ) === $e[0] ) {
			$html = substr_replace( $html, $e[1], $offset, strlen( $e[0] ) );
		}
	}
	$page->html = $html;

	if ( $facade_used ) {
		$page->head_late[]      = '<style id="aero-yt-css">.aero-yt{position:relative;display:block;width:100%;background:#000;cursor:pointer;overflow:hidden}.aero-yt img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;border:0}.aero-yt button{position:absolute;left:50%;top:50%;width:68px;height:48px;margin:-24px 0 0 -34px;border:0;padding:0;background:none;cursor:pointer}.aero-yt button:before{content:"";position:absolute;inset:0;border-radius:14px;background:#f00;opacity:.9}.aero-yt button:after{content:"";position:absolute;left:27px;top:14px;border-style:solid;border-width:10px 0 10px 17px;border-color:transparent transparent transparent #fff}.aero-yt iframe{position:absolute;inset:0;width:100%;height:100%;border:0}</style>';
		$page->footer_scripts[] = '<script data-aero-nodelay>document.addEventListener("click",function(e){var b=e.target.closest&&e.target.closest(".aero-yt");if(!b)return;e.preventDefault();var f=document.createElement("iframe");f.src=b.getAttribute("data-src");f.allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share";f.allowFullscreen=true;f.title=b.getAttribute("data-title")||"YouTube video";b.innerHTML="";b.appendChild(f);b.classList.remove("aero-yt");b.classList.add("aero-yt-on");b.style.cursor="auto"});</script>';
		$page->head_late[]      = '<style>.aero-yt-on{position:relative;overflow:hidden}.aero-yt-on iframe{position:absolute;inset:0;width:100%;height:100%;border:0}</style>';
	}
}

/**
 * <source> of a <picture> wrapping an image (best format first).
 */
function aero_media_picture_source( $html, $img ) {
	if ( $img['picture'] < 0 ) {
		return null;
	}
	$chunk = substr( $html, $img['picture'], $img['offset'] - $img['picture'] );
	if ( ! preg_match_all( '/<source\b[^>]*>/i', $chunk, $sm ) ) {
		return null;
	}
	foreach ( $sm[0] as $s ) {
		$type   = aero_media_attr( $s, 'type' );
		$srcset = aero_media_attr( $s, 'srcset' );
		if ( $srcset && ! aero_media_attr( $s, 'media' ) ) {
			$first = trim( preg_split( '/\s+/', trim( explode( ',', $srcset )[0] ) )[0] );
			return array( 'type' => $type, 'srcset' => $srcset, 'sizes' => aero_media_attr( $s, 'sizes' ), 'first' => $first );
		}
	}
	return null;
}

/**
 * Fill in missing width/height from the image file (local files only).
 */
function aero_media_add_dimensions( $tag ) {
	$src = (string) aero_media_attr( $tag, 'src' );
	if ( '' === $src || 0 === strpos( $src, 'data:' ) || ! aero_is_local_url( $src ) ) {
		return $tag;
	}
	$size = aero_media_image_size( $src );
	if ( ! $size ) {
		return $tag;
	}
	list( $w, $h ) = $size;
	$has_w = null !== aero_media_attr( $tag, 'width' );
	$has_h = null !== aero_media_attr( $tag, 'height' );
	if ( $has_w && ! $has_h ) {
		$aw = (int) aero_media_attr( $tag, 'width' );
		if ( $aw > 0 ) {
			return preg_replace( '/^<img\b/i', '<img height="' . (int) round( $aw * $h / $w ) . '"', $tag );
		}
		return $tag;
	}
	if ( $has_h && ! $has_w ) {
		$ah = (int) aero_media_attr( $tag, 'height' );
		if ( $ah > 0 ) {
			return preg_replace( '/^<img\b/i', '<img width="' . (int) round( $ah * $w / $h ) . '"', $tag );
		}
		return $tag;
	}
	return preg_replace( '/^<img\b/i', '<img width="' . (int) $w . '" height="' . (int) $h . '"', $tag );
}

/**
 * Intrinsic size of a local image, memoized in a small persistent map.
 *
 * @return array|false [ w, h ]
 */
function aero_media_image_size( $url ) {
	static $map = null, $dirty = false, $registered = false;
	if ( null === $map ) {
		$map = get_option( 'aero_img_dims', array() );
		$map = is_array( $map ) ? $map : array();
	}
	$key = md5( strtok( $url, '?' ) );
	if ( isset( $map[ $key ] ) ) {
		return $map[ $key ] ? $map[ $key ] : false;
	}

	$path = aero_url_to_path( $url );
	if ( ! $path ) {
		// Next-gen derivative (…/aero-nextgen/uploads/x.jpg.avif) → original.
		$orig = preg_replace( '#/aero-nextgen/#', '/', strtok( $url, '?' ) );
		$orig = preg_replace( '/\.(?:avif|webp)$/i', '', $orig );
		$path = aero_url_to_path( $orig );
	}
	$size = false;
	if ( $path && is_readable( $path ) ) {
		if ( preg_match( '/\.svg$/i', $path ) ) {
			$svg = (string) file_get_contents( $path, false, null, 0, 4096 );
			if ( preg_match( '/<svg\b[^>]*\swidth\s*=\s*["\']([\d.]+)(?:px)?["\'][^>]*\sheight\s*=\s*["\']([\d.]+)(?:px)?["\']/i', $svg, $m ) || preg_match( '/<svg\b[^>]*\sheight\s*=\s*["\']([\d.]+)(?:px)?["\'][^>]*\swidth\s*=\s*["\']([\d.]+)(?:px)?["\']/i', $svg, $m2 ) ) {
				$size = isset( $m[1] ) ? array( (int) $m[1], (int) $m[2] ) : array( (int) $m2[2], (int) $m2[1] );
			} elseif ( preg_match( '/viewBox\s*=\s*["\'][\d.-]+[\s,]+[\d.-]+[\s,]+([\d.]+)[\s,]+([\d.]+)/i', $svg, $m ) ) {
				$size = array( (int) round( (float) $m[1] ), (int) round( (float) $m[2] ) );
			}
		} else {
			$info = @getimagesize( $path ); // phpcs:ignore
			if ( $info && $info[0] > 0 && $info[1] > 0 ) {
				$size = array( (int) $info[0], (int) $info[1] );
			}
		}
		if ( $size && ( $size[0] < 1 || $size[1] < 1 ) ) {
			$size = false;
		}
	}
	if ( count( $map ) > 3000 ) {
		$map = array();
	}
	$map[ $key ] = $size ? $size : 0;
	$dirty       = true;
	if ( ! $registered ) {
		$registered = true;
		register_shutdown_function(
			function () use ( &$map, &$dirty ) {
				if ( $dirty ) {
					update_option( 'aero_img_dims', $map, false );
				}
			}
		);
	}
	return $size;
}

/**
 * Click-to-play YouTube preview, inheriting the iframe's sizing.
 */
function aero_media_youtube_facade( $tag, $src, $id ) {
	$w     = (int) aero_media_attr( $tag, 'width' );
	$h     = (int) aero_media_attr( $tag, 'height' );
	$class = (string) aero_media_attr( $tag, 'class' );
	$style = (string) aero_media_attr( $tag, 'style' );
	$title = (string) aero_media_attr( $tag, 'title' );

	$embed = $src . ( false === strpos( $src, '?' ) ? '?' : '&' ) . 'autoplay=1';
	$css   = $style;
	if ( $w > 0 && $h > 0 ) {
		$css = 'aspect-ratio:' . $w . '/' . $h . ';max-width:' . $w . 'px;' . $css;
	} elseif ( '' === $class ) {
		$css = 'aspect-ratio:16/9;' . $css;
	}
	return '<div class="aero-yt ' . esc_attr( $class ) . '" data-src="' . esc_url( $embed ) . '" data-title="' . esc_attr( $title ) . '" style="' . esc_attr( $css ) . '" role="button" tabindex="0" aria-label="' . esc_attr( $title ? $title : __( 'Play video', 'aero' ) ) . '">'
		. '<img src="https://i.ytimg.com/vi/' . esc_attr( $id ) . '/hqdefault.jpg" alt="' . esc_attr( $title ) . '" loading="lazy" decoding="async" width="480" height="360">'
		. '<button type="button" aria-label="' . esc_attr__( 'Play video', 'aero' ) . '"></button></div>';
}
