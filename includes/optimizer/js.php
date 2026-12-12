<?php
/**
 * Aero — JavaScript delivery: minify, defer, delay.
 *
 * Defer keeps execution order exact. Once any script on the page is deferred,
 * every later inline script becomes a deferred data: URI script, so it still
 * runs after the libraries it depends on (wp-i18n's "after" snippets,
 * localized config objects, jQuery-ready blocks…). This is the
 * order-preserving technique that lets jQuery itself be deferred safely.
 *
 * Delay parks scripts until the visitor's first interaction:
 *   - third_party: only known analytics, ad pixels and chat widgets — the
 *     scripts behind most mobile Total Blocking Time — which nothing on the
 *     page depends on.
 *   - all: every script. The loader preloads them in parallel, executes them
 *     in document order, replays DOMContentLoaded / load / jQuery(window)
 *     load listeners registered late, neutralizes document.write, and
 *     replays the click that woke it.
 *
 * @package Aero
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Signatures of third-party tags that are safe to delay (matched against src
 * and inline code, lowercase).
 */
function aero_js_third_party_signatures() {
	$sigs = array(
		// Google Analytics / Tag Manager / Ads
		'googletagmanager.com', 'google-analytics.com', 'gtag(', 'gtm.js', 'datalayer', 'googleadservices.com', 'googleads.g.doubleclick.net',
		// Social pixels
		'connect.facebook.net', 'fbq(', 'fbevents.js', 'analytics.tiktok.com', 'ttq.', 'snap.licdn.com', '_linkedin_partner_id', 'lintrk',
		's.pinimg.com', 'pintrk(', 'sc-static.net', 'snaptr(', 'static.ads-twitter.com', 'twq(', 'bat.bing.com', 'uetq', 'redditstatic.com', 'rdt(',
		// Session recording / analytics
		'hotjar.com', 'hj(', 'clarity.ms', 'mouseflow.com', 'fullstory.com', 'cdn.segment.com', 'plausible.io', 'mc.yandex.ru', 'ym(', '_paq', 'matomo.js',
		'stats.wp.com', '_stq', 'js.hs-scripts.com', 'js.hs-analytics.net', 'js.hsadspixel.net', 'static.klaviyo.com', 'cdn.onesignal.com', 'a.omappapi.com',
		// Chat widgets
		'widget.intercom.io', 'intercomsettings', 'client.crisp.chat', '$crisp', 'embed.tawk.to', 'tawk_api', 'js.driftt.com', 'drift.load',
		'static.zdassets.com', 'zesettings', 'cdn.livechatinc.com', '__lc', 'code.tidio.co', 'widget.trustpilot.com/bootstrap',
	);
	return apply_filters( 'aero_delay_third_party_signatures', $sigs );
}

/**
 * Parse a script tag's attributes into a small map.
 */
function aero_js_attrs( $attrs ) {
	$out = array(
		'src'    => null,
		'type'   => null,
		'async'  => (bool) preg_match( '/(?:^|\s)async(?:\s|=|$)/i', $attrs ),
		'defer'  => (bool) preg_match( '/(?:^|\s)defer(?:\s|=|$)/i', $attrs ),
		'nomod'  => (bool) preg_match( '/(?:^|\s)nomodule(?:\s|=|$)/i', $attrs ),
		'skip'   => (bool) preg_match( '/data-aero-nodelay|data-no-optimize|data-cfasync\s*=\s*["\']?false|data-no-defer|data-pagespeed-no-defer/i', $attrs ),
	);
	if ( preg_match( '/(?:^|\s)src\s*=\s*(["\'])(.*?)\1/i', $attrs, $m ) || preg_match( '/(?:^|\s)src\s*=\s*([^\s>"\']+)/i', $attrs, $m2 ) ) {
		$out['src'] = isset( $m[2] ) ? $m[2] : $m2[1];
	}
	if ( preg_match( '/(?:^|\s)type\s*=\s*(["\']?)([^"\'\s>]+)\1/i', $attrs, $m ) ) {
		$out['type'] = strtolower( $m[2] );
	}
	return $out;
}

function aero_js_is_jquery( $src ) {
	return (bool) preg_match( '#/jquery(?:\.min)?\.js|/jquery-migrate(?:\.min)?\.js|/jquery/jquery|code\.jquery\.com/jquery-#i', (string) $src );
}

/**
 * @param Aero_Page $page Pipeline context.
 */
function aero_js_process( $page ) {
	$defer        = aero_opt_on( 'aero_defer_js' );
	$defer_jq     = $defer && aero_opt_on( 'aero_defer_jquery' );
	$minify       = aero_opt_on( 'aero_combine_js' );
	$delay_mode   = aero_opt( 'aero_delay_js_mode' );
	$delay_ex     = aero_opt_list( 'aero_delay_js_excludes' );
	$defer_ex     = aero_opt_list( 'aero_exclude_defer' );
	$signatures   = array_merge( aero_js_third_party_signatures(), aero_opt_list( 'aero_delay_js_includes' ) );

	$seen_deferred = false;
	$seen_delayed  = false;
	$deferred      = 0;
	$inlined       = 0;
	$delayed       = 0;

	$page->html = preg_replace_callback(
		'/<script\b([^>]*)>(.*?)<\/script\s*>/is',
		function ( $m ) use ( $defer, $defer_jq, $minify, $delay_mode, $delay_ex, $defer_ex, $signatures, &$seen_deferred, &$seen_delayed, &$deferred, &$inlined, &$delayed ) {
			$attrs  = $m[1];
			$code   = $m[2];
			$a      = aero_js_attrs( $attrs );
			$is_js  = ( null === $a['type'] || in_array( $a['type'], array( 'text/javascript', 'application/javascript', 'application/x-javascript', 'text/ecmascript' ), true ) );
			if ( ! $is_js || $a['skip'] ) {
				return $m[0];
			}
			$src = $a['src'];

			// Minify local, non-minified script files.
			if ( $src && $minify && aero_is_local_url( $src ) && false === strpos( $src, '.min.js' ) && false === strpos( $src, '/cache/aero/' ) && ! aero_asset_is_excluded( $src, 'aero_exclude_minify_js' ) ) {
				$min = aero_minify_file( html_entity_decode( $src ), 'js' );
				if ( $min ) {
					$attrs = str_replace( $src, esc_url( $min ), $attrs );
					$src   = $min;
				}
			}

			// ── Delay ──
			if ( 'off' !== $delay_mode ) {
				$hay      = strtolower( ( $src ? $src : '' ) . ' ' . $attrs . ' ' . substr( $code, 0, 4000 ) );
				$excluded = false;
				foreach ( $delay_ex as $needle ) {
					if ( false !== strpos( $hay, $needle ) ) {
						$excluded = true;
						break;
					}
				}
				$match = false;
				$third = false;
				if ( ! $excluded ) {
					foreach ( $signatures as $sig ) {
						if ( false !== strpos( $hay, $sig ) ) {
							$third = true;
							break;
						}
					}
					$match = $third || 'all' === $delay_mode;
				}
				// Delay-all: a small first-party inline script that comes
				// before every delayed script can't depend on one of them, so
				// it runs on time. Themes use these to set state classes on
				// <html> (entrance animations, no-js/js, dark mode); holding
				// them back makes the page re-animate on the first scroll.
				if ( $match && ! $third && ! $src && ! $seen_delayed && aero_js_is_standalone_inline( $code ) ) {
					$match = false;
				}
				if ( $match && ( $src || '' !== trim( $code ) ) ) {
					$delayed++;
					$seen_delayed = true;
					$clean = preg_replace( '/(?:^|\s)type\s*=\s*(["\']?)[^"\'\s>]+\1/i', '', $attrs );
					if ( $src ) {
						$clean = preg_replace( '/(?:^|\s)src\s*=\s*(["\']).*?\1|(?:^|\s)src\s*=\s*[^\s>"\']+/i', '', $clean );
						return '<script type="aero/delay" data-aero-src="' . esc_attr( html_entity_decode( $src ) ) . '"' . $clean . '></script>';
					}
					return '<script type="aero/delay"' . $clean . '>' . $code . '</script>';
				}
			}

			if ( ! $defer || $a['nomod'] ) {
				return '<script' . $attrs . '>' . $code . '</script>';
			}

			// ── Defer ──
			if ( $src ) {
				if ( $a['async'] ) {
					// An async script may depend on inline config printed
					// before it (wp_localize_script). Once earlier inline code
					// is deferred, async could run first — make it defer so
					// it keeps its place in the order.
					if ( $seen_deferred && ! aero_asset_is_excluded( $src, 'aero_exclude_defer' ) ) {
						$deferred++;
						$attrs = preg_replace( '/(^|\s)async(?:\s*=\s*(["\']?)[^"\'\s>]*\2)?(?=\s|$)/i', '$1', $attrs );
						return '<script' . ( $a['defer'] ? '' : ' defer' ) . $attrs . '>' . $code . '</script>';
					}
					return '<script' . $attrs . '>' . $code . '</script>';
				}
				if ( $a['defer'] ) {
					$seen_deferred = true;
					return '<script' . $attrs . '>' . $code . '</script>';
				}
				$jq = aero_js_is_jquery( $src );
				if ( ( $jq && ! $defer_jq ) || aero_asset_is_excluded( $src, 'aero_exclude_defer' ) ) {
					return '<script' . $attrs . '>' . $code . '</script>';
				}
				$deferred++;
				$seen_deferred = true;
				return '<script defer' . $attrs . '>' . $code . '</script>';
			}

			// Inline: once something before it is deferred, it must run after
			// that too — as a deferred data: URI, in document order.
			if ( $seen_deferred && '' !== trim( $code ) && false === stripos( $code, 'document.write' ) ) {
				foreach ( $defer_ex as $needle ) {
					if ( false !== strpos( strtolower( $attrs . ' ' . substr( $code, 0, 2000 ) ), $needle ) ) {
						return $m[0];
					}
				}
				$inlined++;
				$clean = preg_replace( '/(?:^|\s)type\s*=\s*(["\']?)[^"\'\s>]+\1/i', '', $attrs );
				return '<script defer' . $clean . ' src="data:text/javascript;base64,' . base64_encode( $code ) . '"></script>';
			}
			return $m[0];
		},
		$page->html
	);

	if ( $deferred || $inlined ) {
		$page->note( 'js', $deferred . ' deferred, ' . $inlined . ' inline deferred' );
	}
	if ( $delayed ) {
		$page->note( 'js', $delayed . ' delayed (' . $delay_mode . ')' );
		$page->footer_scripts[] = aero_js_delay_loader( 'all' === $delay_mode, (int) aero_opt( 'aero_delay_js_timeout' ) );
		if ( 'all' === $delay_mode && false !== strpos( $page->html, 'elementor-invisible' ) ) {
			// Elementor hides animated elements until its JS runs; with JS
			// delayed they would stay invisible (and could never be the LCP).
			$page->head_late[] = '<style id="aero-delay-fix">.elementor-invisible{visibility:visible!important}</style>';
		}
	}
}

/**
 * Whether an inline script is self-contained enough to run before delayed
 * scripts load: small, and with no reference to libraries or load events
 * that would only be satisfied by a delayed script.
 *
 * @param string $code Inline script body.
 * @return bool
 */
function aero_js_is_standalone_inline( $code ) {
	$code = trim( $code );
	if ( '' === $code || strlen( $code ) > 2048 ) {
		return false;
	}
	return ! preg_match( '/jQuery|\$\s*\(|\$\.|DOMContentLoaded|[\'"]load[\'"]|onload|readyState|document\.write|wp\.|elementor|gsap|createElement\s*\(\s*[\'"]script/i', $code );
}

/**
 * The delayed-script loader.
 *
 * @param bool $full    Delay-all mode (event replay + click replay).
 * @param int  $timeout Seconds before loading without interaction (0 = never).
 * @return string
 */
function aero_js_delay_loader( $full, $timeout ) {
	$js = <<<'JS'
(function(w,d){
var E=["keydown","mousedown","mousemove","touchstart","touchmove","wheel","pointerdown","scroll"],started=0,clicks=[],full=__FULL__;
function onClick(e){if(e.isTrusted&&!w.__aeroDone){e.preventDefault();e.stopImmediatePropagation();clicks.push(e.target);}}
function start(){if(started)return;started=1;E.forEach(function(t){w.removeEventListener(t,start,{passive:true})});
if(full)d.addEventListener("click",onClick,true);
if(d.readyState==="loading")d.addEventListener("DOMContentLoaded",run);else run();}
function run(){
var list=[].slice.call(d.querySelectorAll('script[type="aero/delay"]'));
list.forEach(function(o){var s=o.getAttribute("data-aero-src");if(s){var l=d.createElement("link");l.rel="preload";l.as="script";l.href=s;if(o.hasAttribute("crossorigin"))l.crossOrigin=o.getAttribute("crossorigin");d.head.appendChild(l);}});
var q={dcl:[],rsc:[],load:[]},dA=d.addEventListener,wA=w.addEventListener,dW=d.write,dWl=d.writeln,cur=null,prevOnload=w.onload,$p=null;
if(full){
d.addEventListener=function(t,f,o){if(t==="DOMContentLoaded"){q.dcl.push([d,f]);return}if(t==="readystatechange"){q.rsc.push([d,f]);return}return dA.call(this,t,f,o)};
w.addEventListener=function(t,f,o){if(t==="load"){q.load.push([w,f]);return}if(t==="DOMContentLoaded"){q.dcl.push([w,f]);return}return wA.call(this,t,f,o)};
d.write=d.writeln=function(h){if(cur&&cur.parentNode)cur.insertAdjacentHTML("afterend",h)};
}
var jqOn=null,jqReady=null;
function patchJq(){var $=w.jQuery;if(!full||!$||!$.fn||$p===$)return;unpatchJq();$p=$;var on=jqOn=$.fn.on,rd=jqReady=$.fn.ready;
$.fn.on=function(t){var a=arguments,f=a[a.length-1];if(this[0]===w&&typeof t==="string"&&/(^|\s)load(\.|\s|$)/.test(t)&&typeof f==="function"){q.load.push([w,function(e){f.call(w,$.Event("load"))}]);return this}return on.apply(this,a)};
$.fn.ready=function(f){if(typeof f==="function"){q.dcl.push([d,function(){f.call(d,$)}]);return this}return rd.apply(this,arguments)};}
function unpatchJq(){if($p&&jqOn){$p.fn.on=jqOn;$p.fn.ready=jqReady}$p=null;jqOn=jqReady=null;}
function call(p,type){var f=p[1],e=new Event(type);try{typeof f==="function"?f.call(p[0],e):f&&f.handleEvent&&f.handleEvent(e)}catch(x){setTimeout(function(){throw x})}}
function next(){
patchJq();
if(!list.length)return finish();
var o=list.shift(),n=d.createElement("script"),src=o.getAttribute("data-aero-src");
for(var i=0;i<o.attributes.length;i++){var a=o.attributes[i];if(a.name!=="type"&&a.name!=="data-aero-src")n.setAttribute(a.name,a.value)}
cur=n;
if(src){n.src=src;n.async=false;n.onload=n.onerror=function(){setTimeout(next,0)};o.parentNode.replaceChild(n,o)}
else{n.text=o.text;o.parentNode.replaceChild(n,o);next()}}
function finish(){
if(full){d.addEventListener=dA;w.addEventListener=wA;d.write=dW;d.writeln=dWl;unpatchJq();
q.dcl.forEach(function(p){call(p,"DOMContentLoaded")});q.rsc.forEach(function(p){call(p,"readystatechange")});
if(w.onload&&w.onload!==prevOnload){try{w.onload(new Event("load"))}catch(x){}}
q.load.forEach(function(p){call(p,"load")});}
w.__aeroDone=1;d.documentElement.classList.add("aero-js-loaded");
w.dispatchEvent(new Event("aero:delayed-js-loaded"));
if(full){d.removeEventListener("click",onClick,true);clicks.forEach(function(t){if(t&&t.isConnected){t.dispatchEvent(new MouseEvent("click",{bubbles:true,cancelable:true,view:w}))}})}}
next();}
E.forEach(function(t){w.addEventListener(t,start,{passive:true})});
__TIMEOUT__
})(window,document);
JS;
	$js = str_replace( '__FULL__', $full ? '1' : '0', $js );
	$js = str_replace( '__TIMEOUT__', $timeout > 0 ? 'w.addEventListener("load",function(){setTimeout(start,' . ( $timeout * 1000 ) . ')});' : '', $js );
	$js = preg_replace( '/\n/', '', $js );
	return '<script data-aero-nodelay>' . $js . '</script>';
}
