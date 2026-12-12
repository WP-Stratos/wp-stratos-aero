<?php
/**
 * Aero — CSS parser and selector requirement compiler.
 *
 * A small, forgiving CSS tokenizer that turns a stylesheet into a tree of
 * rules, block at-rules (@media, @supports, @container, @layer…) and raw
 * at-rules (@font-face, @keyframes, @import…). For every style rule it also
 * precompiles what the selector needs to exist in a document — its classes,
 * ids and element names — so filtering a sheet against a page is a set
 * lookup, not a DOM query.
 *
 * The approach is the one PurgeCSS made standard: a selector is kept when
 * every class, id and element it names occurs in the page. Structure
 * (combinators, pseudo-classes, attribute selectors) is deliberately ignored,
 * which can only ever keep too much, never too little.
 *
 * Node shapes (compact arrays, serialized to the parse cache):
 *   [ 'r', selector, body, reqs ]   style rule; reqs === true means "always"
 *   [ 'm', name, prelude, children ] block at-rule
 *   [ 'x', raw, kind, name ]        raw at-rule; kind: font-face|keyframes|import|other
 *
 * @package Aero
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aero_CSS_Parser {

	/** Block at-rules whose children are style rules. */
	const NESTABLE = array( 'media', 'supports', 'container', 'layer', 'scope', 'document', '-moz-document', 'starting-style' );

	private $s = '';
	private $n = 0;
	private $i = 0;

	/**
	 * Parse a stylesheet.
	 *
	 * @param string $css Stylesheet text.
	 * @return array Node list.
	 */
	public static function parse( $css ) {
		$p    = new self();
		$p->s = self::strip_comments( (string) $css );
		$p->n = strlen( $p->s );
		$p->i = 0;
		return $p->block( false );
	}

	/**
	 * Remove comments while leaving strings intact.
	 *
	 * @param string $css CSS.
	 * @return string
	 */
	public static function strip_comments( $css ) {
		if ( false === strpos( $css, '/*' ) ) {
			return $css;
		}
		$out = preg_replace_callback(
			'~("(?:[^"\\\\]++|\\\\.)*+"|\'(?:[^\'\\\\]++|\\\\.)*+\')|/\*.*?\*/~s',
			function ( $m ) {
				return isset( $m[1] ) && '' !== $m[1] ? $m[1] : '';
			},
			$css
		);
		return null === $out ? $css : $out;
	}

	private function block( $nested ) {
		$nodes = array();
		$s     = $this->s;
		$n     = $this->n;

		while ( true ) {
			$this->i += strspn( $s, " \t\r\n\f;", $this->i );
			if ( $this->i >= $n ) {
				return $nodes;
			}
			$c = $s[ $this->i ];

			if ( '}' === $c ) {
				$this->i++;
				if ( $nested ) {
					return $nodes;
				}
				continue; // stray brace at top level
			}

			if ( '<' === $c && 0 === substr_compare( $s, '<!--', $this->i, 4 ) ) {
				$this->i += 4;
				continue;
			}
			if ( '-' === $c && 0 === substr_compare( $s, '-->', $this->i, 3 ) ) {
				$this->i += 3;
				continue;
			}

			if ( '@' === $c ) {
				$start = $this->i;
				if ( ! preg_match( '/@(-?[a-zA-Z][a-zA-Z0-9-]*)/A', $s, $m, 0, $this->i ) ) {
					$this->i++;
					continue;
				}
				$name    = strtolower( $m[1] );
				$this->i += strlen( $m[0] );
				$stop    = $this->scan( '{;}' );
				$prelude = trim( substr( $s, $this->i, $stop - $this->i ) );

				if ( $stop >= $n || ';' === $s[ $stop ] || '}' === $s[ $stop ] ) {
					// Statement at-rule (@import, @charset, @layer a, b;).
					$raw     = trim( substr( $s, $start, $stop - $start ) ) . ';';
					$this->i = ( $stop < $n && ';' === $s[ $stop ] ) ? $stop + 1 : $stop;
					if ( 'charset' !== $name ) {
						$nodes[] = array( 'x', $raw, 'import' === $name ? 'import' : 'other', '' );
					}
					continue;
				}

				// Block at-rule.
				if ( in_array( $name, self::NESTABLE, true ) ) {
					$this->i  = $stop + 1;
					$children = $this->block( true );
					$nodes[]  = array( 'm', $name, $prelude, $children );
					continue;
				}

				$end     = $this->match_brace( $stop );
				$raw     = substr( $s, $start, $end - $start + 1 );
				$this->i = $end + 1;
				if ( 'font-face' === $name ) {
					$family = '';
					if ( preg_match( '/font-family\s*:\s*(["\']?)([^;"\'}]+)\1/i', $raw, $fm ) ) {
						$family = strtolower( trim( $fm[2] ) );
					}
					$nodes[] = array( 'x', $raw, 'font-face', $family );
				} elseif ( 'keyframes' === $name || '-webkit-keyframes' === $name || '-moz-keyframes' === $name || '-o-keyframes' === $name ) {
					$nodes[] = array( 'x', $raw, 'keyframes', trim( $prelude, " \t\n\r\"'" ) );
				} else {
					$nodes[] = array( 'x', $raw, 'other', $name );
				}
				continue;
			}

			// Style rule.
			$stop = $this->scan( '{}' );
			if ( $stop >= $n ) {
				$this->i = $n;
				return $nodes;
			}
			if ( '}' === $s[ $stop ] ) {
				// Garbage before a closing brace: skip it, let the loop close the block.
				$this->i = $stop;
				continue;
			}
			$selector = trim( substr( $s, $this->i, $stop - $this->i ) );
			$end      = $this->match_brace( $stop );
			$body     = substr( $s, $stop + 1, $end - $stop - 1 );
			$this->i  = $end + 1;
			if ( '' === $selector ) {
				continue;
			}
			$nodes[] = array( 'r', $selector, $body, self::compile_selector_list( $selector ) );
		}
	}

	/**
	 * Position of the first stop char at nesting depth 0, outside strings.
	 */
	private function scan( $stops ) {
		$s        = $this->s;
		$n        = $this->n;
		$j        = $this->i;
		$depth    = 0;
		$interest = "\"'()[]\\" . $stops;
		while ( $j < $n ) {
			$j += strcspn( $s, $interest, $j );
			if ( $j >= $n ) {
				break;
			}
			$c = $s[ $j ];
			if ( '\\' === $c ) {
				$j += 2;
				continue;
			}
			if ( '"' === $c || "'" === $c ) {
				$j = $this->skip_string( $j );
				continue;
			}
			if ( '(' === $c || '[' === $c ) {
				$depth++;
				$j++;
				continue;
			}
			if ( ')' === $c || ']' === $c ) {
				if ( $depth > 0 ) {
					$depth--;
				}
				$j++;
				continue;
			}
			if ( 0 === $depth ) {
				return $j;
			}
			// A brace inside unbalanced parens: treat as a stop anyway so
			// malformed input can never swallow the rest of the sheet.
			if ( '{' === $c || '}' === $c ) {
				return $j;
			}
			$j++;
		}
		return $n;
	}

	/**
	 * Index of the brace matching the "{" at $open (or the last index).
	 */
	private function match_brace( $open ) {
		$s     = $this->s;
		$n     = $this->n;
		$depth = 1;
		$j     = $open + 1;
		while ( $j < $n ) {
			$j += strcspn( $s, "{}\"'\\", $j );
			if ( $j >= $n ) {
				break;
			}
			$c = $s[ $j ];
			if ( '\\' === $c ) {
				$j += 2;
				continue;
			}
			if ( '"' === $c || "'" === $c ) {
				$j = $this->skip_string( $j );
				continue;
			}
			if ( '{' === $c ) {
				$depth++;
			} else {
				$depth--;
				if ( 0 === $depth ) {
					return $j;
				}
			}
			$j++;
		}
		return $n - 1;
	}

	private function skip_string( $j ) {
		$s = $this->s;
		$n = $this->n;
		$q = $s[ $j ];
		$k = $j + 1;
		while ( $k < $n ) {
			$k += strcspn( $s, $q . "\\\n", $k );
			if ( $k >= $n ) {
				return $n;
			}
			if ( '\\' === $s[ $k ] ) {
				$k += 2;
				continue;
			}
			return $k + 1; // closing quote, or newline (unterminated string)
		}
		return $n;
	}

	// ─── Selector requirements ────────────────────────────────────────────────

	/**
	 * Compile a selector list.
	 *
	 * @param string $list Selector list.
	 * @return true|array true when some selector needs nothing; else a list of
	 *                    [ classes[], ids[], tags[] ] per selector.
	 */
	public static function compile_selector_list( $list ) {
		$out = array();
		foreach ( self::split_list( $list ) as $sel ) {
			$req = self::requirements( $sel );
			if ( empty( $req[0] ) && empty( $req[1] ) && empty( $req[2] ) ) {
				return true;
			}
			$out[] = $req;
		}
		return empty( $out ) ? true : $out;
	}

	/**
	 * Split a selector list on top-level commas.
	 *
	 * @param string $list Selector list.
	 * @return string[]
	 */
	public static function split_list( $list ) {
		if ( false === strpos( $list, ',' ) ) {
			return array( $list );
		}
		$parts = array();
		$depth = 0;
		$buf   = '';
		$len   = strlen( $list );
		$quote = '';
		for ( $k = 0; $k < $len; $k++ ) {
			$c = $list[ $k ];
			if ( '' !== $quote ) {
				$buf .= $c;
				if ( '\\' === $c && $k + 1 < $len ) {
					$buf .= $list[ ++$k ];
				} elseif ( $c === $quote ) {
					$quote = '';
				}
				continue;
			}
			if ( '\\' === $c && $k + 1 < $len ) {
				$buf .= $c . $list[ ++$k ];
				continue;
			}
			if ( '"' === $c || "'" === $c ) {
				$quote = $c;
			} elseif ( '(' === $c || '[' === $c ) {
				$depth++;
			} elseif ( ')' === $c || ']' === $c ) {
				$depth = max( 0, $depth - 1 );
			} elseif ( ',' === $c && 0 === $depth ) {
				$parts[] = $buf;
				$buf     = '';
				continue;
			}
			$buf .= $c;
		}
		$parts[] = $buf;
		return $parts;
	}

	/**
	 * What one selector needs to exist in a document.
	 *
	 * @param string $sel Selector.
	 * @return array [ classes[], ids[], tags[] ]
	 */
	public static function requirements( $sel ) {
		// Protect escapes (".md\:flex", ".w-1\/2", "#\31 23") as opaque tokens.
		if ( false !== strpos( $sel, '\\' ) ) {
			$sel = preg_replace_callback(
				'/\\\\([0-9a-fA-F]{1,6}\s?|.)/s',
				function ( $m ) {
					$e = $m[1];
					if ( preg_match( '/^[0-9a-fA-F]{1,6}\s?$/', $e ) ) {
						$cp  = hexdec( trim( $e ) );
						$chr = function_exists( 'mb_chr' ) ? mb_chr( $cp, 'UTF-8' ) : chr( $cp & 0xFF );
					} else {
						$chr = $e;
					}
					return "\x01" . bin2hex( (string) $chr ) . "\x02";
				},
				$sel
			);
		}

		// Attribute selectors and functional pseudo-classes impose nothing
		// we require (:not(), :is(), :where(), :has(), :nth-child()…).
		$sel = preg_replace( '/\[(?:[^\]"\']++|"[^"]*"|\'[^\']*\')*\]/', ' ', $sel );
		$sel = preg_replace( '/::?[a-zA-Z-]+(\((?:[^()]++|(?1))*\))/', ' ', $sel );
		$sel = preg_replace( '/::?[a-zA-Z-]+/', ' ', $sel );
		$sel = (string) $sel;

		$classes = array();
		$ids     = array();
		$tags    = array();

		$ident = '((?:[A-Za-z0-9_-]|\x01[0-9a-f]+\x02|[^\x00-\x7F])+)';
		if ( false !== strpos( $sel, '.' ) && preg_match_all( '/\.' . $ident . '/', $sel, $m ) ) {
			foreach ( $m[1] as $c ) {
				$classes[ self::decode( $c ) ] = true;
			}
		}
		if ( false !== strpos( $sel, '#' ) && preg_match_all( '/#' . $ident . '/', $sel, $m ) ) {
			foreach ( $m[1] as $c ) {
				$ids[ self::decode( $c ) ] = true;
			}
		}
		// Element names: identifiers at the start of a compound selector.
		if ( preg_match_all( '/(?:^|[\s>+~|])([a-zA-Z][a-zA-Z0-9-]*)/', $sel, $m ) ) {
			foreach ( $m[1] as $t ) {
				$t = strtolower( $t );
				if ( 'html' !== $t && 'body' !== $t ) {
					$tags[ $t ] = true;
				}
			}
		}
		return array( array_keys( $classes ), array_keys( $ids ), array_keys( $tags ) );
	}

	private static function decode( $token ) {
		if ( false === strpos( $token, "\x01" ) ) {
			return $token;
		}
		return preg_replace_callback(
			'/\x01([0-9a-f]+)\x02/',
			function ( $m ) {
				return (string) hex2bin( $m[1] );
			},
			$token
		);
	}
}
