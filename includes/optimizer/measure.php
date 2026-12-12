<?php
/**
 * Aero — Real-device measurement.
 *
 * Server-side guesses about a page's layout are good; a real browser's own
 * record is exact. Once per page and device type (phone / desktop), a small
 * script measures what the visitor's browser actually painted:
 *
 *  - the Largest Contentful Paint element (image, background or text),
 *  - the images that are visible without scrolling,
 *  - where each top-level section starts and how tall it is.
 *
 * The next render uses it: the true hero is fetched first, exactly the
 * visible images load eagerly, everything else is lazy, and sections far
 * below the fold skip rendering until they are scrolled near.
 *
 * One HTML is cached for every device on WP Stratos (page cache and edge),
 * so phone and desktop results live side by side in the same record and the
 * page expresses both (media-scoped preloads, the union of visible images).
 *
 * Trust model: reports come from anonymous visitors. They are signed per
 * path, first write per device wins, writes are rate-limited, and the data
 * can only *choose* among elements already in the page — no URL from a
 * report is ever written into the page.
 *
 * @package Aero
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Days before a measurement is refreshed. */
const AERO_MEASURE_TTL_DAYS = 30;

/** Distance below the fold (px) before a section may skip rendering. */
const AERO_MEASURE_FAR_PX = 1200;

function aero_measure_on() {
	return aero_opt_on( 'aero_measure' );
}

/**
 * Normalized path for the current request or a URL: no query, no fragment,
 * leading slash, trailing slash as the site uses it.
 */
function aero_measure_path( $url = null ) {
	if ( null === $url ) {
		$url = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore
	}
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	$path = '/' . ltrim( rawurldecode( $path ), '/' );
	return substr( $path, 0, 512 );
}

function aero_measure_option_key( $path ) {
	return 'aero_m_' . md5( $path );
}

function aero_measure_token( $path ) {
	return substr( hash_hmac( 'sha256', 'aero-measure|' . $path, wp_salt( 'nonce' ) ), 0, 20 );
}

/**
 * Stored measurements for a path, stale devices removed.
 *
 * @return array device => data
 */
function aero_measure_get( $path ) {
	$rec = get_option( aero_measure_option_key( $path ) );
	if ( ! is_array( $rec ) || ! isset( $rec['p'] ) || $rec['p'] !== $path ) {
		return array();
	}
	$out = array();
	foreach ( array( 'mobile', 'desktop' ) as $dev ) {
		if ( ! empty( $rec[ $dev ] ) && ( time() - (int) $rec[ $dev ]['t'] ) < AERO_MEASURE_TTL_DAYS * DAY_IN_SECONDS ) {
			$out[ $dev ] = $rec[ $dev ];
		}
	}
	return $out;
}

/**
 * Should this request carry the measuring script? Only clean, public,
 * successful pages: query strings other than campaign tracking describe a
 * different page (search, filters) that must not overwrite the path's data.
 */
function aero_measure_request_ok( $to_measure = false ) {
	if ( is_404() || is_search() || is_preview() || ( $to_measure && is_user_logged_in() ) || ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) ) {
		return false;
	}
	foreach ( array_keys( $_GET ) as $k ) { // phpcs:ignore
		if ( ! preg_match( '/^(?:utm_[a-z_]+|gclid|fbclid|msclkid|ttclid|mc_cid|mc_eid|_ga|ref)$/i', (string) $k ) ) {
			return false;
		}
	}
	return true;
}

// ─── Pipeline stage: inject the measuring script where data is missing ───────

/**
 * @param Aero_Page $page Pipeline context.
 */
function aero_measure_inject( $page ) {
	if ( ! aero_measure_on() || ! aero_measure_request_ok( true ) ) {
		return;
	}
	$path = aero_measure_path();
	$have = aero_measure_get( $path );
	$need = array_values( array_diff( array( 'mobile', 'desktop' ), array_keys( $have ) ) );
	if ( empty( $need ) ) {
		return;
	}
	$bp  = aero_media_breakpoints();
	$cfg = array(
		'u' => esc_url_raw( rest_url( 'aero/v1/measure' ) ),
		'p' => $path,
		'k' => aero_measure_token( $path ),
		'n' => $need,
		'b' => (int) $bp['mobile'],
		'f' => AERO_MEASURE_FAR_PX,
	);
	$page->footer_scripts[] = '<script data-aero-nodelay>window.aeroM=' . wp_json_encode( $cfg ) . ';' . aero_measure_script() . '</script>';
	$page->note( 'measure', 'pending ' . implode( '+', $need ) );
}

/**
 * The measuring script. Runs once, at idle after load; ~1.6 KB.
 */
function aero_measure_script() {
	return <<<'JS'
(function(w,d){var c=w.aeroM;if(!c||!w.fetch||!w.PerformanceObserver)return;var dev=w.innerWidth<=c.b?"mobile":"desktop";if(c.n.indexOf(dev)<0)return;var lcp=null;try{new PerformanceObserver(function(l){var e=l.getEntries();if(e.length)lcp=e[e.length-1]}).observe({type:"largest-contentful-paint",buffered:true})}catch(x){return}
function src(i){return i.getAttribute("src")||i.currentSrc||""}
function run(){if(d.visibilityState!=="visible")return;var vh=w.innerHeight,sy=w.scrollY||0,r={p:c.p,k:c.k,d:dev,w:w.innerWidth,h:vh,lcp:{k:"none",u:""},atf:[],s:{},x:[]};
if(lcp&&lcp.element){var el=lcp.element;if(el.tagName==="IMG"){r.lcp={k:"img",u:src(el)}}else if(lcp.url){r.lcp={k:el.tagName==="VIDEO"?"video":"bg",u:lcp.url}}else{r.lcp={k:"text",u:""}}}
[].forEach.call(d.images,function(i){var b=i.getBoundingClientRect(),t=b.top+sy;if(b.width>1&&b.height>1&&t<vh&&t+b.height>0&&b.right>0&&b.left<w.innerWidth){var s=src(i);if(s&&s.indexOf("data:")!==0&&r.atf.length<40)r.atf.push(s)}});
var n=0;[].forEach.call(d.querySelectorAll("[data-aero-s]"),function(s){var id=s.getAttribute("data-aero-s"),b=s.getBoundingClientRect(),q=w.getComputedStyle(s),pad=["paddingTop","paddingBottom","borderTopWidth","borderBottomWidth"].reduce(function(a,k){return a+(parseFloat(q[k])||0)},0);r.s[id]=[Math.round(b.top+sy),Math.max(0,Math.round(b.height-pad))];if(b.top+sy>vh+c.f){var all=s.getElementsByTagName("*"),bad=false;for(var j=0;j<all.length&&j<4000&&!bad;j++){var cs=w.getComputedStyle(all[j]);if(cs.position==="fixed"||cs.position==="sticky"||/pin-spacer/.test(all[j].className))bad=true}n+=j;if(bad||all.length>4000)r.x.push(id)}});
fetch(c.u,{method:"POST",keepalive:true,headers:{"Content-Type":"application/json"},body:JSON.stringify(r),credentials:"omit"}).catch(function(){})}
function later(){setTimeout(function(){(w.requestIdleCallback||setTimeout)(run,{timeout:3000})},2500)}
d.readyState==="complete"?later():w.addEventListener("load",later,{once:true})})(window,document);
JS;
}

// ─── REST endpoint ────────────────────────────────────────────────────────────

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'aero/v1',
			'/measure',
			array(
				'methods'             => 'POST',
				'callback'            => 'aero_measure_receive',
				'permission_callback' => '__return_true', // anonymous by design; see trust model above
			)
		);
	}
);

/**
 * Store one device's report.
 *
 * @param WP_REST_Request $req Request.
 */
function aero_measure_receive( $req ) {
	if ( ! aero_measure_on() ) {
		return new WP_REST_Response( array( 'ok' => false ), 200 );
	}
	$b = $req->get_json_params();
	if ( ! is_array( $b ) || empty( $b['p'] ) || empty( $b['k'] ) || empty( $b['d'] ) ) {
		return new WP_REST_Response( array( 'ok' => false ), 400 );
	}
	$path = aero_measure_path( (string) $b['p'] );
	if ( ! hash_equals( aero_measure_token( $path ), (string) $b['k'] ) ) {
		return new WP_REST_Response( array( 'ok' => false ), 403 );
	}
	$dev = (string) $b['d'];
	if ( ! in_array( $dev, array( 'mobile', 'desktop' ), true ) ) {
		return new WP_REST_Response( array( 'ok' => false ), 400 );
	}
	$have = aero_measure_get( $path );
	if ( isset( $have[ $dev ] ) ) {
		return new WP_REST_Response( array( 'ok' => true, 'stored' => false ), 200 );
	}
	// Site-wide write budget: a crawl can't turn into a purge storm.
	$budget = (int) get_transient( 'aero_m_budget' );
	if ( $budget >= (int) apply_filters( 'aero_measure_writes_per_hour', 300 ) ) {
		return new WP_REST_Response( array( 'ok' => false ), 429 );
	}
	set_transient( 'aero_m_budget', $budget + 1, HOUR_IN_SECONDS );

	$clean_url = function ( $u ) {
		$u = trim( (string) $u );
		if ( '' === $u || strlen( $u ) > 2048 ) {
			return '';
		}
		return aero_measure_url_key( $u );
	};

	$lcp_kind = isset( $b['lcp']['k'] ) ? (string) $b['lcp']['k'] : 'none';
	if ( ! in_array( $lcp_kind, array( 'img', 'bg', 'video', 'text', 'none' ), true ) ) {
		$lcp_kind = 'none';
	}
	$data = array(
		't'   => time(),
		'w'   => max( 0, min( 10000, (int) ( isset( $b['w'] ) ? $b['w'] : 0 ) ) ),
		'h'   => max( 0, min( 10000, (int) ( isset( $b['h'] ) ? $b['h'] : 0 ) ) ),
		'lcp' => array(
			'k' => $lcp_kind,
			'u' => isset( $b['lcp']['u'] ) ? $clean_url( $b['lcp']['u'] ) : '',
		),
		'atf' => array(),
		's'   => array(),
		'x'   => array(),
	);
	foreach ( array_slice( (array) ( isset( $b['atf'] ) ? $b['atf'] : array() ), 0, 40 ) as $u ) {
		$k = $clean_url( $u );
		if ( '' !== $k ) {
			$data['atf'][] = $k;
		}
	}
	$data['atf'] = array_values( array_unique( $data['atf'] ) );
	foreach ( array_slice( (array) ( isset( $b['s'] ) ? $b['s'] : array() ), 0, 200, true ) as $id => $v ) {
		if ( ctype_digit( (string) $id ) && is_array( $v ) && 2 === count( $v ) ) {
			$data['s'][ (int) $id ] = array( max( 0, min( 1000000, (int) $v[0] ) ), max( 0, min( 100000, (int) $v[1] ) ) );
		}
	}
	foreach ( array_slice( (array) ( isset( $b['x'] ) ? $b['x'] : array() ), 0, 200 ) as $id ) {
		if ( ctype_digit( (string) $id ) ) {
			$data['x'][] = (int) $id;
		}
	}

	$key = aero_measure_option_key( $path );
	$rec = get_option( $key );
	if ( ! is_array( $rec ) || ! isset( $rec['p'] ) || $rec['p'] !== $path ) {
		$rec = array( 'p' => $path );
	}
	$rec[ $dev ] = $data;
	update_option( $key, $rec, false );

	// The cached copy of this one page predates the measurement.
	add_action( 'shutdown', function () use ( $path ) {
		aero_measure_purge( home_url( $path ) );
	} );

	return new WP_REST_Response( array( 'ok' => true, 'stored' => true ), 200 );
}

/**
 * Comparable form of an asset URL: host-less path plus query, decoded, so a
 * report matches the page whether the theme printed it absolute, relative
 * or protocol-relative.
 */
function aero_measure_url_key( $u ) {
	$u     = html_entity_decode( (string) $u );
	$parts = wp_parse_url( $u );
	if ( false === $parts || empty( $parts['path'] ) ) {
		return '';
	}
	return rawurldecode( $parts['path'] ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
}

/**
 * Purge one URL from the page caches — never the whole site, since this runs
 * from an anonymous request.
 */
function aero_measure_purge( $url ) {
	global $batcache, $wp_object_cache;
	if ( isset( $batcache ) && is_object( $batcache ) && is_object( $wp_object_cache ) && method_exists( $wp_object_cache, 'incr' ) && class_exists( 'Aero_Batcache_Manager' ) ) {
		$batcache->configure_groups();
		Aero_Batcache_Manager::clear_url( $url );
	}
	if ( function_exists( 'aero_cm_edge_enabled' ) && aero_cm_edge_enabled() && class_exists( 'Edge_Cache_Plugin' ) ) {
		$edge = Edge_Cache_Plugin::get_instance();
		if ( method_exists( $edge, 'purge_uris_now' ) ) {
			$edge->purge_uris_now( array( $url ) );
		}
	}
}

// ─── Invalidation ─────────────────────────────────────────────────────────────

function aero_measure_forget_url( $url ) {
	delete_option( aero_measure_option_key( aero_measure_path( $url ) ) );
}

function aero_measure_forget_all() {
	global $wpdb;
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'aero\\_m\\_%' AND option_name <> 'aero_m_budget'" ); // phpcs:ignore
	wp_cache_delete( 'alloptions', 'options' );
}

function aero_measure_count() {
	global $wpdb;
	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name REGEXP '^aero_m_[0-9a-f]{32}$'" ); // phpcs:ignore
}

// A changed page re-measures; a new theme changes every layout.
add_action(
	'save_post',
	function ( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || 'publish' !== $post->post_status ) {
			return;
		}
		$link = get_permalink( $post_id );
		if ( $link ) {
			aero_measure_forget_url( $link );
		}
		if ( (int) get_option( 'page_on_front' ) === (int) $post_id ) {
			aero_measure_forget_url( home_url( '/' ) );
		}
	},
	10,
	2
);
add_action( 'after_switch_theme', 'aero_measure_forget_all' );

// ─── Use in the media stage ───────────────────────────────────────────────────

/**
 * Does an <img> tag reference this URL key (src or any srcset entry)?
 */
function aero_measure_img_matches( $tag, $key ) {
	if ( '' === $key ) {
		return false;
	}
	$cands = array( (string) aero_media_attr( $tag, 'src' ) );
	foreach ( array( 'srcset', 'data-src', 'data-lazy-src' ) as $a ) {
		$v = aero_media_attr( $tag, $a );
		if ( $v ) {
			foreach ( explode( ',', $v ) as $part ) {
				$cands[] = preg_replace( '/\s+\S+$/', '', trim( $part ) );
			}
		}
	}
	foreach ( $cands as $c ) {
		if ( '' !== $c && aero_measure_url_key( $c ) === $key ) {
			return true;
		}
	}
	return false;
}
