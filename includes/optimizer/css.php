<?php
/**
 * Aero — CSS delivery: minification and Remove Unused CSS.
 *
 * Remove Unused CSS (the technique WP Rocket, Perfmatters and FlyingPress
 * ship) takes every render-blocking stylesheet off the critical path:
 *
 *   1. Each <link rel="stylesheet"> is parsed (cached per file version) and
 *      filtered against the page's classes, ids and elements.
 *   2. The link is replaced IN PLACE by a <style> holding only the rules the
 *      page uses, so the cascade order against inline <style> blocks and
 *      other sheets is exactly what the theme intended.
 *   3. The original link stays at the same position without an href; the
 *      full sheet is attached on the visitor's first interaction, covering
 *      anything JavaScript adds later (menus, popups, sliders).
 *
 * Parsing happens once per stylesheet version; filtering is set lookups, so
 * a page costs a few milliseconds on a Batcache miss and nothing on a hit.
 *
 * @package Aero
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'AERO_RUCSS_DIR' ) ) {
	define( 'AERO_RUCSS_DIR', AERO_CACHE_DIR . 'rucss/' );
}

/** Bump when the parser output format changes, to invalidate parse caches. */
define( 'AERO_RUCSS_PARSER_VERSION', '4' );

/**
 * Classes JavaScript commonly adds after load. A selector token containing
 * any of these is treated as present. The full stylesheet also arrives on
 * first interaction, so this list only has to cover the first paint.
 */
function aero_css_builtin_safelist() {
	return array(
		'active', 'open', 'show', 'visible', 'hidden', 'current', 'focus', 'hover', 'selected', 'expanded',
		'collapsed', 'sticky', 'fixed', 'scroll', 'loaded', 'loading', 'init', 'ready', 'animated', 'animate',
		'fade', 'slide', 'zoom', 'bounce', 'swiper', 'slick', 'owl-', 'splide', 'glide', 'flickity', 'lightbox',
		'mfp-', 'fancybox', 'pswp', 'dialog', 'modal', 'popup', 'toggle', 'dropdown', 'menu', 'nav', 'is-',
		'has-', 'js-', 'e--ua', 'e-n-', 'elementor-motion', 'elementor-sticky', 'elementor-nav-menu',
		'elementor-item', 'e-lazyloaded', 'lazyloaded', 'wpcf7', 'woocommerce', 'cookie', 'cmplz', 'cky-',
		'mobile', 'touch', 'dark', 'rtl', 'lang', 'admin-bar', 'error', 'invalid', 'success', 'disabled',
		'checked', 'playing', 'paused', 'video', 'tooltip', 'tab', 'accordion', 'aero-', 'sub-arrow', 'caret', 'chevron',
	);
}

// ─── Stylesheet sources ───────────────────────────────────────────────────────

/**
 * Resolve a stylesheet href to readable CSS.
 *
 * Prefers Aero's minified copy (it is what the browser will load later and
 * its relative URLs were already rebased by the minifier).
 *
 * @param string $href Stylesheet URL as written in the HTML.
 * @return array|false [ 'css' => string, 'base' => url, 'key' => cache key ] or false.
 */
function aero_css_load_sheet( $href ) {
	$url = html_entity_decode( $href, ENT_QUOTES );
	if ( 0 === strpos( $url, '//' ) ) {
		$url = ( is_ssl() ? 'https:' : 'http:' ) . $url;
	}

	if ( aero_is_local_url( $url ) ) {
		$path = aero_url_to_path( $url );
		if ( ! $path || ! is_readable( $path ) ) {
			return false;
		}
		$size = filesize( $path );
		if ( $size > 2 * MB_IN_BYTES ) {
			return false;
		}
		$base = ( 0 === strpos( $url, '/' ) && 0 !== strpos( $url, '//' ) ) ? home_url( strtok( $url, '?' ) ) : strtok( $url, '?' );
		return array(
			'path' => $path,
			'base' => $base,
			'key'  => md5( $path . '|' . filemtime( $path ) . '|' . $size . '|' . AERO_RUCSS_PARSER_VERSION ),
		);
	}

	// Remote stylesheet (CDN-hosted library, etc.): fetch once a day.
	if ( ! preg_match( '#^https?://#i', $url ) ) {
		return false;
	}
	if ( ! is_dir( AERO_RUCSS_DIR ) ) {
		wp_mkdir_p( AERO_RUCSS_DIR );
	}
	$file = AERO_RUCSS_DIR . 'remote-' . md5( $url ) . '.css';
	$fail = AERO_RUCSS_DIR . 'remote-' . md5( $url ) . '.fail';
	if ( file_exists( $fail ) && ( time() - filemtime( $fail ) ) < HOUR_IN_SECONDS ) {
		return false;
	}
	if ( ! file_exists( $file ) || ( time() - filemtime( $file ) ) > DAY_IN_SECONDS ) {
		$resp = wp_remote_get( $url, array( 'timeout' => 4, 'user-agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36' ) );
		$body = is_wp_error( $resp ) ? '' : wp_remote_retrieve_body( $resp );
		if ( is_wp_error( $resp ) || 200 !== (int) wp_remote_retrieve_response_code( $resp ) || '' === trim( $body ) || preg_match( '/<html|<!doctype/i', substr( $body, 0, 500 ) ) ) {
			@touch( $fail ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return false;
		}
		file_put_contents( $file, $body );
	}
	return array(
		'path' => $file,
		'base' => strtok( $url, '?' ),
		'key'  => md5( $file . '|' . filemtime( $file ) . '|' . AERO_RUCSS_PARSER_VERSION ),
	);
}

/**
 * Parsed node tree for a stylesheet, cached on disk per file version.
 *
 * @param array $src Result of aero_css_load_sheet().
 * @return array|false
 */
function aero_css_parsed( $src ) {
	static $mem = array();
	if ( isset( $mem[ $src['key'] ] ) ) {
		return $mem[ $src['key'] ];
	}
	$cache = AERO_RUCSS_DIR . 'p-' . $src['key'] . '.ser';
	if ( file_exists( $cache ) ) {
		$data = @unserialize( (string) file_get_contents( $cache ), array( 'allowed_classes' => false ) ); // phpcs:ignore
		if ( is_array( $data ) ) {
			$mem[ $src['key'] ] = $data;
			return $data;
		}
	}
	$css = (string) file_get_contents( $src['path'] );
	// A UTF-8 byte-order mark would glue itself to the first selector.
	if ( 0 === strncmp( $css, "\xEF\xBB\xBF", 3 ) ) {
		$css = substr( $css, 3 );
	}
	if ( '' === trim( $css ) ) {
		$mem[ $src['key'] ] = array();
		return array();
	}
	// Minify once here (the parse is cached per file version), so used CSS
	// inlined into pages is compact even when the source sheet is not.
	if ( class_exists( 'MatthiasMullie\\Minify\\CSS' ) && strlen( $css ) > 2048 ) {
		try {
			$min = new MatthiasMullie\Minify\CSS( $css );
			$out = $min->minify();
			if ( is_string( $out ) && strlen( $out ) > 0.3 * strlen( $css ) ) {
				$css = $out;
			}
		} catch ( \Throwable $e ) { // phpcs:ignore
			// Keep the original text.
		}
	}
	$nodes = Aero_CSS_Parser::parse( $css );
	if ( ! is_dir( AERO_RUCSS_DIR ) ) {
		wp_mkdir_p( AERO_RUCSS_DIR );
	}
	file_put_contents( $cache, serialize( $nodes ), LOCK_EX );
	$mem[ $src['key'] ] = $nodes;
	return $nodes;
}

// ─── Document tokens ──────────────────────────────────────────────────────────

/**
 * Classes, ids and element names present in a document.
 *
 * Inline scripts and data-settings attributes are mined for identifier-like
 * words too: page builders keep the classes their JS will toggle there.
 *
 * @param string $html Document.
 * @return array [ 'class' => set, 'id' => set, 'tag' => set ]
 */
function aero_css_doc_tokens( $html ) {
	$classes = array();
	$ids     = array();
	$tags    = array();

	if ( preg_match_all( '/\sclass\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $html, $m ) ) {
		foreach ( $m[0] as $k => $unused ) {
			$val = $m[1][ $k ] . $m[2][ $k ] . $m[3][ $k ];
			foreach ( preg_split( '/\s+/', html_entity_decode( $val, ENT_QUOTES ), -1, PREG_SPLIT_NO_EMPTY ) as $c ) {
				$classes[ $c ] = true;
			}
		}
	}
	if ( preg_match_all( '/\sid\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $html, $m ) ) {
		foreach ( $m[0] as $k => $unused ) {
			$ids[ trim( $m[1][ $k ] . $m[2][ $k ] . $m[3][ $k ] ) ] = true;
		}
	}
	if ( preg_match_all( '/<([a-zA-Z][a-zA-Z0-9-]*)/', $html, $m ) ) {
		foreach ( $m[1] as $t ) {
			$tags[ strtolower( $t ) ] = true;
		}
	}

	// Words inside inline scripts and JSON settings attributes.
	$mined = '';
	if ( preg_match_all( '/<script\b[^>]*>(.*?)<\/script>/is', $html, $m ) ) {
		$mined .= implode( ' ', $m[1] );
	}
	if ( preg_match_all( '/\sdata-(?:settings|options|config|slick|swiper|carousel)[a-z-]*\s*=\s*"([^"]*)"/i', $html, $m ) ) {
		$mined .= ' ' . html_entity_decode( implode( ' ', $m[1] ), ENT_QUOTES );
	}
	if ( '' !== $mined && preg_match_all( '/[A-Za-z_][A-Za-z0-9_-]{2,60}/', $mined, $m ) ) {
		foreach ( $m[0] as $w ) {
			if ( ! isset( $classes[ $w ] ) ) {
				$classes[ $w ] = true;
			}
			if ( ! isset( $ids[ $w ] ) ) {
				$ids[ $w ] = true;
			}
		}
	}

	// Class names the page's own script files can add at runtime (menus,
	// sliders, sticky headers…): string literals in those files.
	foreach ( aero_css_script_tokens( $html ) as $w => $unused ) {
		if ( ! isset( $classes[ $w ] ) ) {
			$classes[ $w ] = true;
		}
	}

	return array( 'class' => $classes, 'id' => $ids, 'tag' => $tags );
}

/**
 * Class-like words in string literals of the page's local script files.
 * Cached per file version, so each file is scanned once.
 *
 * @param string $html Document.
 * @return array<string,true>
 */
function aero_css_script_tokens( $html ) {
	$out = array();
	if ( ! preg_match_all( '/<script\b[^>]*\s(?:data-aero-)?src\s*=\s*["\']([^"\']+)["\']/i', $html, $m ) ) {
		return $out;
	}
	foreach ( array_unique( $m[1] ) as $src ) {
		$src = html_entity_decode( $src, ENT_QUOTES );
		if ( 0 === strpos( $src, 'data:' ) || ! aero_is_local_url( $src ) ) {
			continue;
		}
		$path = aero_url_to_path( $src );
		if ( ! $path || ! is_readable( $path ) || filesize( $path ) > 1536 * KB_IN_BYTES ) {
			continue;
		}
		$key   = md5( $path . '|' . filemtime( $path ) . '|' . filesize( $path ) . '|t1' );
		$cache = AERO_RUCSS_DIR . 'js-' . $key . '.txt';
		if ( file_exists( $cache ) ) {
			$words = explode( ' ', (string) file_get_contents( $cache ) );
		} else {
			$words = array();
			$js    = (string) file_get_contents( $path );
			if ( preg_match_all( '/"((?:[^"\\\n]|\\.){2,200})"|\'((?:[^\'\\\n]|\\.){2,200})\'|`([^`]{2,400})`/', $js, $sm ) ) {
				$lit = implode( ' ', $sm[1] ) . ' ' . implode( ' ', $sm[2] ) . ' ' . implode( ' ', $sm[3] );
				if ( preg_match_all( '/[A-Za-z_][A-Za-z0-9_-]{1,60}/', $lit, $wm ) ) {
					$words = array_keys( array_flip( $wm[0] ) );
				}
			}
			if ( ! is_dir( AERO_RUCSS_DIR ) ) {
				wp_mkdir_p( AERO_RUCSS_DIR );
			}
			file_put_contents( $cache, implode( ' ', $words ), LOCK_EX );
		}
		foreach ( $words as $w ) {
			if ( '' !== $w ) {
				$out[ $w ] = true;
			}
		}
	}
	return $out;
}

// ─── Filtering ────────────────────────────────────────────────────────────────

class Aero_Used_CSS {

	private $doc;
	private $safelist;
	private $memo = array();

	/** Raw @font-face / @keyframes nodes awaiting the cross-sheet usage check. */
	public $deferred = array();

	/** Whether font usage has been learned from the haystack. */
	private $learned;

	/** Code points present in the page's text (null = unknown, keep all). */
	public $codepoints = null;

	/** Font weights / italic usage found in the kept CSS (null = keep all). */
	private $weights = null;
	private $italic  = true;

	/**
	 * Learn which font weights and styles the kept CSS can ask for.
	 */
	private function learn_font_usage( $haystack ) {
		{
			$w = array( 400 => true, 700 => true ); // body text, <b>/<strong>/headings
			// Relative weights resolve through fixed tables (CSS Fonts 4):
			// bolder → 400/700/900, lighter → 100/400/700.
			if ( false !== strpos( $haystack, 'bolder' ) ) {
				$w[900] = true;
			}
			if ( false !== strpos( $haystack, 'lighter' ) ) {
				$w[100] = true;
			}
			if ( preg_match_all( '/font-weight\s*:\s*([a-z0-9 ]+)/', $haystack, $m ) ) {
				foreach ( $m[1] as $v ) {
					$v = trim( $v );
					if ( is_numeric( $v ) ) {
						$w[ (int) $v ] = true;
					} elseif ( 'bold' === $v ) {
						$w[700] = true;
					}
				}
			}
			// The "font" shorthand can carry a weight too.
			if ( preg_match_all( '/(?:^|[;{])\s*font\s*:\s*([^;}]+)/', $haystack, $m ) ) {
				foreach ( $m[1] as $v ) {
					if ( preg_match_all( '/\b([1-9]00)\b/', $v, $n ) ) {
						foreach ( $n[1] as $x ) {
							$w[ (int) $x ] = true;
						}
					}
				}
			}
			$this->weights = $w;
		}
		$this->italic = false !== strpos( $haystack, 'italic' ) || false !== strpos( $haystack, 'oblique' )
			|| isset( $this->doc['tag']['em'] ) || isset( $this->doc['tag']['i'] ) || isset( $this->doc['tag']['cite'] )
			|| isset( $this->doc['tag']['address'] ) || isset( $this->doc['tag']['dfn'] ) || isset( $this->doc['tag']['var'] );
	}

	/**
	 * Whether a @font-face's weight/style can be requested by the page.
	 */
	private function face_used( $raw ) {
		if ( preg_match( '/font-style\s*:\s*(italic|oblique)/i', $raw ) && ! $this->italic ) {
			return false;
		}
		if ( null === $this->weights || ! preg_match( '/font-weight\s*:\s*([^;}]+)/i', $raw, $m ) ) {
			return true;
		}
		$v = strtolower( trim( $m[1] ) );
		if ( 'normal' === $v ) {
			$v = '400';
		} elseif ( 'bold' === $v ) {
			$v = '700';
		}
		if ( ! is_numeric( $v ) ) {
			return true; // Variable-font range ("100 900") or unknown: keep.
		}
		return isset( $this->weights[ (int) $v ] );
	}

	public function __construct( $doc, $safelist ) {
		$this->doc      = $doc;
		$this->safelist = $safelist;
	}

	private function has_class( $c ) {
		if ( isset( $this->doc['class'][ $c ] ) ) {
			return true;
		}
		if ( isset( $this->memo[ $c ] ) ) {
			return $this->memo[ $c ];
		}
		$lc  = strtolower( $c );
		$hit = false;
		foreach ( $this->safelist as $needle ) {
			if ( false !== strpos( $lc, $needle ) ) {
				$hit = true;
				break;
			}
		}
		$this->memo[ $c ] = $hit;
		return $hit;
	}

	private function keep( $reqs ) {
		if ( true === $reqs ) {
			return true;
		}
		foreach ( $reqs as $req ) {
			$ok = true;
			foreach ( $req[2] as $t ) {
				if ( ! isset( $this->doc['tag'][ $t ] ) ) {
					$ok = false;
					break;
				}
			}
			if ( $ok ) {
				foreach ( $req[1] as $id ) {
					if ( ! isset( $this->doc['id'][ $id ] ) ) {
						$ok = false;
						break;
					}
				}
			}
			if ( $ok ) {
				foreach ( $req[0] as $c ) {
					if ( ! $this->has_class( $c ) ) {
						$ok = false;
						break;
					}
				}
			}
			if ( $ok ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Filter a node list to CSS text. Font faces and keyframes are parked in
	 * $this->deferred under $sheet_index and emitted by finish().
	 *
	 * @param array $nodes       Parsed nodes.
	 * @param int   $sheet_index Owner sheet.
	 * @return string
	 */
	public function filter( $nodes, $sheet_index ) {
		$out = '';
		foreach ( $nodes as $node ) {
			switch ( $node[0] ) {
				case 'r':
					if ( $this->keep( $node[3] ) ) {
						$out .= $node[1] . '{' . $node[2] . '}';
					}
					break;
				case 'm':
					$inner = $this->filter( $node[3], $sheet_index );
					if ( '' !== $inner ) {
						$out .= '@' . $node[1] . ( '' !== $node[2] ? ' ' . $node[2] : '' ) . '{' . $inner . '}';
					}
					break;
				case 'x':
					if ( 'font-face' === $node[2] || 'keyframes' === $node[2] ) {
						$this->deferred[ $sheet_index ][] = $node;
					} elseif ( 'import' === $node[2] ) {
						$out = $node[1] . $out; // @import must lead
					} else {
						$out .= $node[1];
					}
					break;
			}
		}
		return $out;
	}

	/**
	 * Emit the font faces and keyframes the kept CSS (of all sheets plus the
	 * page's inline styles) actually references.
	 *
	 * @param int    $sheet_index Sheet.
	 * @param string $haystack    All kept CSS + inline style text, lowercased.
	 * @return string
	 */
	/**
	 * Whether a unicode-range list intersects the page's code points.
	 */
	private function range_used( $list ) {
		foreach ( explode( ',', $list ) as $r ) {
			$r = strtoupper( trim( $r ) );
			if ( ! preg_match( '/^U\+([0-9A-F?]{1,6})(?:-([0-9A-F]{1,6}))?$/', $r, $m ) ) {
				return true; // Unparseable: be safe.
			}
			if ( false !== strpos( $m[1], '?' ) ) {
				$lo = hexdec( str_replace( '?', '0', $m[1] ) );
				$hi = hexdec( str_replace( '?', 'F', $m[1] ) );
			} else {
				$lo = hexdec( $m[1] );
				$hi = isset( $m[2] ) && '' !== $m[2] ? hexdec( $m[2] ) : $lo;
			}
			if ( $hi - $lo < 4096 ) {
				for ( $c = $lo; $c <= $hi; $c++ ) {
					if ( isset( $this->codepoints[ $c ] ) ) {
						return true;
					}
				}
			} else {
				foreach ( $this->codepoints as $c => $unused ) {
					if ( $c >= $lo && $c <= $hi ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	public function finish( $sheet_index, $haystack ) {
		if ( empty( $this->deferred[ $sheet_index ] ) ) {
			return '';
		}
		if ( ! isset( $this->learned ) ) {
			$this->learn_font_usage( $haystack );
			$this->learned = true;
		}
		$out = '';
		foreach ( $this->deferred[ $sheet_index ] as $node ) {
			$name = strtolower( $node[3] );
			if ( '' === $name ) {
				$out .= $node[1];
				continue;
			}
			if ( 'keyframes' === $node[2] ) {
				if ( preg_match( '/(?<![a-z0-9_-])' . preg_quote( $name, '/' ) . '(?![a-z0-9_-])/', $haystack ) ) {
					$out .= $node[1];
				}
				continue;
			}
			// @font-face: keep when the family is referenced in a declaration.
			if ( false === strpos( $haystack, $name ) ) {
				continue;
			}
			$raw = $node[1];
			// Subset faces (Google Fonts ship one per script): inline only the
			// ones covering characters on this page. The full sheet still
			// loads on interaction, so later content never loses glyphs.
			if ( ! $this->face_used( $raw ) ) {
				continue;
			}
			if ( null !== $this->codepoints && preg_match( '/unicode-range\s*:\s*([^;}]+)/i', $raw, $ur ) && ! $this->range_used( $ur[1] ) ) {
				continue;
			}
			if ( false === stripos( $raw, 'font-display' ) && ! aero_css_is_icon_font( $name ) ) {
				$raw = preg_replace( '/\{/', '{font-display:swap;', $raw, 1 );
			}
			$out .= $raw;
		}
		return $out;
	}
}

/**
 * Unique code points of a document's visible text (plus attribute text that
 * commonly renders: alt, title, placeholder, value).
 *
 * @param string $html Document.
 * @return array<int,true>
 */
function aero_css_page_codepoints( $html ) {
	$text = preg_replace( '#<(script|style|noscript|template)\b[^>]*>.*?</\1>#is', ' ', $html );
	$attr = '';
	if ( preg_match_all( '/\s(?:alt|title|placeholder|value|aria-label|content)\s*=\s*"([^"]*)"/i', $text, $am ) ) {
		$attr = implode( ' ', $am[1] );
	}
	$text = html_entity_decode( strip_tags( $text ) . ' ' . $attr, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$cps  = array();
	if ( preg_match_all( '/[^\x00-\x7F]/u', $text, $m ) ) {
		foreach ( array_unique( $m[0] ) as $ch ) {
			$cps[ mb_ord( $ch, 'UTF-8' ) ] = true;
		}
	}
	// Basic Latin is always considered present.
	for ( $i = 0x20; $i < 0x7F; $i++ ) {
		$cps[ $i ] = true;
	}
	return $cps;
}

/**
 * Icon fonts render garbage glyphs under font-display:swap; leave them be.
 */
function aero_css_is_icon_font( $family ) {
	return (bool) preg_match( '/icon|awesome|fa-|dashicons|eicons|swiper|etmodules|genericons|themify|ionicons|material|lucide|feather|fontello|glyph|socicon|linearicons|elegant|kadence/i', $family );
}

/**
 * Rebase relative url() references from a stylesheet's location.
 *
 * @param string $css  CSS text.
 * @param string $base Stylesheet URL (without query).
 * @return string
 */
function aero_css_absolutize( $css, $base ) {
	if ( false === stripos( $css, 'url(' ) ) {
		return $css;
	}
	$parts = wp_parse_url( $base );
	if ( empty( $parts['host'] ) ) {
		return $css;
	}
	$origin = ( isset( $parts['scheme'] ) ? $parts['scheme'] : 'https' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	$dir    = isset( $parts['path'] ) ? preg_replace( '#/[^/]*$#', '/', $parts['path'] ) : '/';

	return preg_replace_callback(
		'/url\(\s*([\'"]?)(.*?)\1\s*\)/i',
		function ( $m ) use ( $origin, $dir ) {
			$u = trim( $m[2] );
			if ( '' === $u || preg_match( '#^(?:[a-z][a-z0-9+.-]*:|//|/|\#|%23)#i', $u ) ) {
				return $m[0];
			}
			$path  = $dir . $u;
			$segs  = array();
			$query = '';
			if ( false !== ( $q = strpos( $path, '?' ) ) || false !== ( $q = strpos( $path, '#' ) ) ) {
				$query = substr( $path, $q );
				$path  = substr( $path, 0, $q );
			}
			foreach ( explode( '/', $path ) as $seg ) {
				if ( '..' === $seg ) {
					array_pop( $segs );
				} elseif ( '.' !== $seg ) {
					$segs[] = $seg;
				}
			}
			$abs = $origin . '/' . ltrim( implode( '/', $segs ), '/' ) . $query;
			return 'url(' . $m[1] . $abs . $m[1] . ')';
		},
		$css
	);
}

// ─── Pipeline stage ───────────────────────────────────────────────────────────

/**
 * Collect render-blocking stylesheet links (in document order) and load
 * their parsed trees into the context. Runs before the media stage, which
 * reads the trees to find CSS background heroes.
 *
 * @param Aero_Page $page Pipeline context.
 */
function aero_css_collect( $page ) {
	if ( ! preg_match_all( '/<link\b[^>]*>/i', $page->html, $m, PREG_OFFSET_CAPTURE ) ) {
		return;
	}
	$excludes = aero_opt_list( 'aero_async_css_excludes' );
	foreach ( $m[0] as $hit ) {
		$tag = $hit[0];
		if ( ! preg_match( '/\brel\s*=\s*["\']?stylesheet["\']?/i', $tag ) ) {
			continue;
		}
		if ( ! preg_match( '/\bhref\s*=\s*(["\'])(.*?)\1/i', $tag, $hm ) ) {
			continue;
		}
		$href  = $hm[2];
		$media = '';
		if ( preg_match( '/\bmedia\s*=\s*(["\'])(.*?)\1/i', $tag, $mm ) ) {
			$media = trim( $mm[2] );
		}
		$sheet = array(
			'tag'    => $tag,
			'href'   => $href,
			'media'  => $media,
			'src'    => false,
			'nodes'  => false,
			'skip'   => '',
		);

		$lower = strtolower( $tag );
		if ( 'print' === strtolower( $media ) || false !== strpos( $lower, 'data-aero-noasync' ) || false !== strpos( $lower, 'alternate' ) || preg_match( '/\sdisabled[\s>=]/', $lower ) ) {
			$sheet['skip'] = 'attr';
		} elseif ( preg_match( '#fonts\.googleapis\.com|use\.typekit\.net|p\.typekit\.net#i', $href ) ) {
			$sheet['skip'] = 'fonts';
		} else {
			foreach ( $excludes as $needle ) {
				if ( false !== strpos( $lower, $needle ) ) {
					$sheet['skip'] = 'excluded';
					break;
				}
			}
		}

		if ( '' === $sheet['skip'] ) {
			$src = aero_css_load_sheet( $href );
			if ( $src ) {
				$nodes = aero_css_parsed( $src );
				if ( is_array( $nodes ) ) {
					$sheet['src']   = $src;
					$sheet['nodes'] = $nodes;
				}
			}
			if ( false === $sheet['nodes'] ) {
				$sheet['skip'] = 'unreadable';
			}
		}
		$page->sheets[] = $sheet;
	}

	// Inline <style> blocks: parsed too (small) so the media stage can find
	// backgrounds that page builders embed inline.
	if ( preg_match_all( '/<style\b[^>]*>(.*?)<\/style>/is', $page->html, $sm ) ) {
		foreach ( $sm[1] as $css ) {
			if ( strlen( $css ) > 4 && strlen( $css ) < 400000 && false !== stripos( $css, 'background' ) ) {
				$page->inline_styles[] = Aero_CSS_Parser::parse( $css );
			}
		}
	}
}

/**
 * Minify local stylesheet URLs (non-.min files) in place.
 *
 * @param Aero_Page $page Pipeline context.
 */
function aero_css_minify_links( $page ) {
	if ( ! aero_opt_on( 'aero_combine_css' ) ) {
		return;
	}
	$page->html = preg_replace_callback(
		'/<link\b[^>]*\brel\s*=\s*["\']?stylesheet["\']?[^>]*>/i',
		function ( $m ) use ( $page ) {
			$tag = $m[0];
			if ( ! preg_match( '/\bhref\s*=\s*(["\'])(.*?)\1/i', $tag, $hm ) ) {
				return $tag;
			}
			$url = $hm[2];
			if ( ! aero_is_local_url( $url ) || false !== strpos( $url, '.min.css' ) || false !== strpos( $url, '/cache/aero/' ) || aero_asset_is_excluded( $url, 'aero_exclude_minify_css' ) ) {
				return $tag;
			}
			$min = aero_minify_file( html_entity_decode( $url ), 'css' );
			if ( $min ) {
				$page->asset_map[ strtok( $min, '?' ) ] = strtok( html_entity_decode( $url ), '?' );
			}
			return $min ? str_replace( $hm[0], 'href=' . $hm[1] . esc_url( $min ) . $hm[1], $tag ) : $tag;
		},
		$page->html
	);
}

/**
 * Remove Unused CSS: replace each parsed render-blocking link with its used
 * rules, in place, and lazy-attach the full sheet.
 *
 * @param Aero_Page $page Pipeline context.
 */
function aero_css_remove_unused( $page ) {
	if ( 'rucss' !== aero_opt( 'aero_css_mode' ) || empty( $page->sheets ) ) {
		return;
	}

	$t0       = microtime( true );
	$doc      = aero_css_doc_tokens( $page->html );
	$safelist = array_merge( aero_css_builtin_safelist(), aero_opt_list( 'aero_rucss_safelist' ) );
	$filter   = new Aero_Used_CSS( $doc, $safelist );
	if ( function_exists( 'mb_ord' ) ) {
		$filter->codepoints = aero_css_page_codepoints( $page->html );
	}

	// Pass 1: filter rules for every sheet.
	$kept     = array();
	$haystack = '';
	foreach ( $page->sheets as $i => $sheet ) {
		if ( '' !== $sheet['skip'] ) {
			continue;
		}
		$kept[ $i ] = $filter->filter( $sheet['nodes'], $i );
		$haystack  .= $kept[ $i ];
	}
	if ( empty( $kept ) ) {
		return;
	}
	if ( preg_match_all( '/<style\b[^>]*>(.*?)<\/style>/is', $page->html, $sm ) ) {
		$haystack .= implode( '', $sm[1] );
	}
	if ( preg_match_all( '/\sstyle\s*=\s*"([^"]*)"/i', $page->html, $sm ) ) {
		$haystack .= implode( ';', $sm[1] );
	}
	$haystack = strtolower( $haystack );

	// Pass 2: assemble per-sheet used CSS.
	$total_used = 0;
	$total_orig = 0;
	$blocks     = array();
	foreach ( $kept as $i => $css ) {
		$sheet = $page->sheets[ $i ];
		$css  .= $filter->finish( $i, $haystack );
		$css   = aero_css_absolutize( $css, $sheet['src']['base'] );
		$css   = str_ireplace( '</style', '<\/style', $css );
		if ( '' !== $sheet['media'] && 'all' !== strtolower( $sheet['media'] ) ) {
			$css = '@media ' . $sheet['media'] . '{' . $css . '}';
		}
		$blocks[ $i ] = $css;
		$total_used  += strlen( $css );
		$total_orig  += (int) @filesize( $sheet['src']['path'] ); // phpcs:ignore
	}

	// Safety valve: if "used" CSS is huge, something is off — keep the page as-is.
	$cap = (int) apply_filters( 'aero_rucss_max_bytes', 450 * KB_IN_BYTES );
	if ( $total_used > $cap ) {
		$page->note( 'css', 'rucss skipped: ' . round( $total_used / 1024 ) . 'KB used exceeds cap' );
		return;
	}

	// Rewrite: each link becomes <style>used</style><link data-aero-href …>.
	$html     = $page->html;
	$replaced = array();
	foreach ( $blocks as $i => $css ) {
		$tag = $page->sheets[ $i ]['tag'];
		$pos = strpos( $html, $tag );
		if ( false === $pos ) {
			// The minify stage may have rewritten the href; find it by id.
			if ( preg_match( '/\bid\s*=\s*(["\'])(.*?)\1/i', $tag, $idm ) && preg_match( '/<link\b[^>]*\bid\s*=\s*["\']' . preg_quote( $idm[2], '/' ) . '["\'][^>]*>/i', $html, $lm, PREG_OFFSET_CAPTURE ) ) {
				$tag = $lm[0][0];
				$pos = $lm[0][1];
			} else {
				continue;
			}
		}
		if ( preg_match( '/\bhref\s*=\s*["\']([^"\']+)/i', $tag, $hm ) ) {
			$u          = strtok( html_entity_decode( $hm[1] ), '?' );
			$replaced[] = $u;
			if ( isset( $page->asset_map[ $u ] ) ) {
				$replaced[] = $page->asset_map[ $u ];
			}
		}
		$lazy = preg_replace( '/\bhref\s*=\s*(["\'])/i', 'data-aero-href=$1', $tag, 1 );
		$repl = '<style data-aero-ucss>' . $css . '</style>' . $lazy . '<noscript>' . $tag . '</noscript>';
		$html = substr_replace( $html, $repl, $pos, strlen( $tag ) );
	}
	// A preload for a replaced sheet would still pull the full file early,
	// competing with the hero image: drop it.
	if ( $replaced ) {
		$html = preg_replace_callback(
			'/<link\b[^>]*\brel\s*=\s*["\']?preload["\']?[^>]*>/i',
			function ( $m ) use ( $replaced ) {
				if ( ! preg_match( '/\bas\s*=\s*["\']?style/i', $m[0] ) || ! preg_match( '/\bhref\s*=\s*["\']([^"\']+)/i', $m[0], $hm ) ) {
					return $m[0];
				}
				return in_array( strtok( html_entity_decode( $hm[1] ), '?' ), $replaced, true ) ? '' : $m[0];
			},
			$html
		);
	}
	$page->html = $html;

	$page->footer_scripts[] = '<script data-aero-nodelay>(function(d,w){var E=["mousedown","mousemove","keydown","touchstart","wheel","scroll","pointerdown"],f=0;'
		. 'function go(){if(f)return;f=1;E.forEach(function(e){w.removeEventListener(e,go,{passive:true})});'
		. 'd.querySelectorAll("link[data-aero-href]").forEach(function(l){l.href=l.getAttribute("data-aero-href");l.removeAttribute("data-aero-href")})}'
		. 'E.forEach(function(e){w.addEventListener(e,go,{passive:true})})})(document,window);</script>';

	$page->note(
		'css',
		sprintf( 'rucss %d sheets, %.1fKB used of %.1fKB, %dms', count( $blocks ), $total_used / 1024, $total_orig / 1024, round( ( microtime( true ) - $t0 ) * 1000 ) )
	);
}

/**
 * Additional critical CSS (manual) — inlined first in <head>.
 *
 * @param Aero_Page $page Pipeline context.
 */
function aero_css_manual_critical( $page ) {
	$critical = trim( (string) aero_opt( 'aero_critical_css' ) );
	if ( '' !== $critical ) {
		$page->head_late[] = '<style id="aero-critical-css">' . str_ireplace( '</style', '', $critical ) . '</style>';
	}
}

/**
 * Housekeeping: parse caches are content-addressed; prune stale ones.
 */
function aero_css_prune_cache() {
	if ( ! is_dir( AERO_RUCSS_DIR ) ) {
		return;
	}
	foreach ( (array) glob( AERO_RUCSS_DIR . '*' ) as $f ) {
		if ( is_file( $f ) && ( time() - filemtime( $f ) ) > 14 * DAY_IN_SECONDS ) {
			@unlink( $f ); // phpcs:ignore
		}
	}
}
add_action( 'aero_cm_after_sequential_flush', 'aero_css_prune_cache', 50 );
