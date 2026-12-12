<?php
/**
 * Aero — the optimization pipeline.
 *
 * One ordered pass over the final HTML with a shared page context, so the
 * stages inform each other instead of working in silos:
 *
 *   fonts   → localizes Google Fonts; queues font preloads
 *   css     → minifies sheets, parses them (cached)
 *   media   → picks the LCP per device using the parsed CSS (Elementor
 *             backgrounds), lazy-loads the rest, fills dimensions, YouTube
 *   rucss   → replaces render-blocking sheets with the CSS this page uses
 *             (sees the final markup, including the media stage's output)
 *   js      → defer in order / delay; runs after rucss, which mines inline
 *             scripts for JS-toggled classes before they are encoded
 *   head    → one injection point after <meta charset>/<viewport>:
 *             preconnects, LCP preloads, font preloads, late styles
 *   html    → safe minification
 *
 * @package Aero
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aero_Page {

	/** @var string */
	public $html;

	/** Parsed render-blocking stylesheets, in document order. */
	public $sheets = array();

	/** Parsed inline <style> blocks that mention backgrounds. */
	public $inline_styles = array();

	/** Early hints (preconnect, preload) in priority order. */
	public $hints = array();

	/** Styles that belong in <head> after the hints. */
	public $head_late = array();

	/** Scripts appended before </body>. */
	public $footer_scripts = array();

	/** Diagnostics for the HTML comment. */
	public $notes = array();

	/** Rewritten asset URLs: new URL (no query) => original URL (no query). */
	public $asset_map = array();

	public function __construct( $html ) {
		$this->html = $html;
	}

	public function note( $stage, $text ) {
		$this->notes[ $stage ][] = $text;
	}

	public function hint( $html, $priority = 50 ) {
		$this->hints[] = array( $priority, count( $this->hints ), $html );
	}

	/**
	 * Queue an image preload (deduplicated, fetchpriority high).
	 */
	public function preload_image( $href, $media = '', $type = null, $srcset = null, $sizes = null ) {
		if ( ! $href ) {
			return;
		}
		$tag = '<link rel="preload" as="image" href="' . esc_url( $href ) . '" fetchpriority="high"';
		if ( $srcset ) {
			$tag .= ' imagesrcset="' . esc_attr( $srcset ) . '"';
			if ( $sizes ) {
				$tag .= ' imagesizes="' . esc_attr( $sizes ) . '"';
			}
		}
		if ( $type ) {
			$tag .= ' type="' . esc_attr( $type ) . '"';
		}
		if ( $media ) {
			$tag .= ' media="' . esc_attr( $media ) . '"';
		}
		$tag .= '>';
		$this->hint( $tag, 20 );
	}
}

/**
 * Run the full normal-mode pipeline.
 *
 * @param string $html Final HTML.
 * @return string
 */
function aero_pipeline_run( $html ) {
	$t0   = microtime( true );
	$page = new Aero_Page( $html );

	$stages = array(
		'fonts' => 'aero_pipeline_fonts',
		'minify_css' => 'aero_css_minify_links',
		'collect_css' => 'aero_css_collect',
		'media' => 'aero_media_process',
		'rucss' => 'aero_css_remove_unused',
		'critical' => 'aero_css_manual_critical',
		'js' => 'aero_js_process',
		'measure' => 'aero_measure_inject',
		'head' => 'aero_pipeline_assemble',
	);
	$stages = apply_filters( 'aero_pipeline_stages', $stages );

	foreach ( $stages as $name => $fn ) {
		if ( ! is_callable( $fn ) ) {
			continue;
		}
		$before = $page->html;
		$ts     = microtime( true );
		try {
			call_user_func( $fn, $page );
		} catch ( \Throwable $e ) {
			// A failing stage must never take the page down: roll it back.
			$page->html = $before;
			$page->note( 'error', $name . ': ' . $e->getMessage() );
		}
		if ( ! is_string( $page->html ) || '' === $page->html ) {
			$page->html = $before;
			$page->note( 'error', $name . ': empty output' );
		}
		$ms = ( microtime( true ) - $ts ) * 1000;
		if ( $ms >= 25 ) {
			$page->note( 'slow', $name . ' ' . round( $ms ) . 'ms' );
		}
	}

	if ( aero_opt_on( 'aero_compress_html' ) ) {
		$page->html = aero_pipeline_minify_html( $page->html );
	}

	$summary = array();
	foreach ( $page->notes as $stage => $list ) {
		$summary[] = $stage . ': ' . implode( '; ', $list );
	}
	$summary[] = round( ( microtime( true ) - $t0 ) * 1000 ) . 'ms';
	$page->html .= "\n<!-- Optimized by Aero v" . AERO_PLUGIN_VERSION_NUM . ' | ' . esc_html( str_replace( '--', '-', implode( ' | ', $summary ) ) ) . ' -->';

	return $page->html;
}

/**
 * Fonts stage: the font engine with hints routed into the page context.
 */
function aero_pipeline_fonts( $page ) {
	if ( function_exists( 'aero_fonts_process_html' ) ) {
		$page->html = aero_fonts_process_html( $page->html, $page );
	}
}

/**
 * Assemble <head>: hints right after charset/viewport, late styles after
 * them; footer scripts before </body>.
 */
function aero_pipeline_assemble( $page ) {
	$html = $page->html;

	// Drop hints the document already carries.
	usort(
		$page->hints,
		function ( $a, $b ) {
			return $a[0] === $b[0] ? $a[1] - $b[1] : $a[0] - $b[0];
		}
	);
	$hints = '';
	$seen  = array();
	foreach ( $page->hints as $h ) {
		$tag = $h[2];
		if ( preg_match( '/href="([^"]+)"/', $tag, $hm ) ) {
			$href = html_entity_decode( $hm[1] );
			$k    = $href . ( preg_match( '/media="([^"]+)"/', $tag, $mm ) ? '|' . $mm[1] : '' );
			if ( isset( $seen[ $k ] ) ) {
				continue;
			}
			$seen[ $k ] = true;
			if ( false === strpos( $tag, 'media=' ) && preg_match( '/<link\b[^>]*rel=["\']?preload["\']?[^>]*href=["\']' . preg_quote( $hm[1], '/' ) . '["\']/i', $html ) ) {
				continue;
			}
		}
		$hints .= $tag;
	}
	$late = implode( '', $page->head_late );
	$ins  = $hints . $late;

	if ( '' !== $ins ) {
		$head = stripos( $html, '<head' );
		if ( false !== $head ) {
			$head_end = stripos( $html, '</head>', $head );
			$region   = false === $head_end ? substr( $html, $head ) : substr( $html, $head, $head_end - $head );
			$anchor   = false;
			// After the last of <meta charset> / <meta name=viewport> if they
			// lead the head; otherwise right after <head>.
			foreach ( array( '/<meta\b[^>]*charset[^>]*>/i', '/<meta\b[^>]*name\s*=\s*["\']?viewport[^>]*>/i' ) as $re ) {
				if ( preg_match( $re, $region, $mm, PREG_OFFSET_CAPTURE ) && $mm[0][1] < 2000 ) {
					$end = $head + $mm[0][1] + strlen( $mm[0][0] );
					if ( false === $anchor || $end > $anchor ) {
						$anchor = $end;
					}
				}
			}
			if ( false === $anchor ) {
				$gt     = strpos( $html, '>', $head );
				$anchor = false === $gt ? false : $gt + 1;
			}
			if ( false !== $anchor ) {
				$html = substr_replace( $html, $ins, $anchor, 0 );
			}
		}
	}

	if ( ! empty( $page->footer_scripts ) ) {
		$foot = implode( '', $page->footer_scripts );
		$pos  = strripos( $html, '</body>' );
		$html = false === $pos ? $html . $foot : substr_replace( $html, $foot, $pos, 0 );
	}

	$page->html = $html;
}

/**
 * Safe HTML minification: collapses whitespace between block-level tags and
 * strips comments; never touches inline-element spacing, <pre>, <textarea>,
 * scripts or styles.
 */
function aero_pipeline_minify_html( $html ) {
	if ( ! class_exists( 'Minify_HTML' ) ) {
		require_once AERO_MINIFY_LIBRARY_PATH . '/lib/Minify/HTML.php';
	}
	try {
		$out = Minify_HTML::minify( $html, array( 'keepComments' => false ) );
		return ( is_string( $out ) && strlen( $out ) > 0.5 * strlen( $html ) ) ? $out : $html;
	} catch ( \Throwable $e ) {
		return $html;
	}
}
