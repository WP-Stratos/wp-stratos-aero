<?php
/**
 * Aero — Optimization settings registry, presets and migration.
 *
 * One source of truth for every front-end optimization option: its type,
 * default, and value in each preset. The settings screen, the setup wizard,
 * the save handler and the pipeline all read from here, so a preset always
 * means exactly the same thing everywhere.
 *
 * @package Aero
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Option registry.
 *
 * type: toggle ('on'|'off'), choice (one of 'choices'), int, text (textarea).
 * presets: value per preset; options without presets keep the user's value
 * when a preset is applied (exclusion lists, custom CSS, timeouts…).
 */
function aero_opt_registry() {
	static $reg = null;
	if ( null !== $reg ) {
		return $reg;
	}
	$reg = array(
		// ── CSS ──
		'aero_combine_css'        => array( 'type' => 'toggle', 'default' => 'on', 'presets' => array( 'safe' => 'on', 'balanced' => 'on', 'aggressive' => 'on' ) ),
		'aero_css_mode'           => array( 'type' => 'choice', 'choices' => array( 'off', 'rucss' ), 'default' => 'rucss', 'presets' => array( 'safe' => 'off', 'balanced' => 'rucss', 'aggressive' => 'rucss' ) ),
		'aero_rucss_safelist'     => array( 'type' => 'text', 'default' => '' ),
		'aero_async_css_excludes' => array( 'type' => 'text', 'default' => '' ),
		'aero_critical_css'       => array( 'type' => 'text', 'default' => '' ),

		// ── JavaScript ──
		'aero_combine_js'         => array( 'type' => 'toggle', 'default' => 'on', 'presets' => array( 'safe' => 'on', 'balanced' => 'on', 'aggressive' => 'on' ) ),
		'aero_defer_js'           => array( 'type' => 'toggle', 'default' => 'on', 'presets' => array( 'safe' => 'on', 'balanced' => 'on', 'aggressive' => 'on' ) ),
		'aero_defer_jquery'       => array( 'type' => 'toggle', 'default' => 'on', 'presets' => array( 'safe' => 'off', 'balanced' => 'on', 'aggressive' => 'on' ) ),
		'aero_delay_js_mode'      => array( 'type' => 'choice', 'choices' => array( 'off', 'third_party', 'all' ), 'default' => 'third_party', 'presets' => array( 'safe' => 'off', 'balanced' => 'third_party', 'aggressive' => 'all' ) ),
		'aero_delay_js_timeout'   => array( 'type' => 'choice', 'choices' => array( '0', '5', '10' ), 'default' => '0' ),
		'aero_delay_js_excludes'  => array( 'type' => 'text', 'default' => '' ),
		'aero_delay_js_includes'  => array( 'type' => 'text', 'default' => '' ),
		'aero_exclude_minify_css' => array( 'type' => 'text', 'default' => '' ),
		'aero_exclude_minify_js'  => array( 'type' => 'text', 'default' => '' ),
		'aero_exclude_defer'      => array( 'type' => 'text', 'default' => '' ),

		// ── Images & media ──
		'aero_preload_lcp'        => array( 'type' => 'toggle', 'default' => 'on', 'presets' => array( 'safe' => 'on', 'balanced' => 'on', 'aggressive' => 'on' ) ),
		'aero_lazy_images'        => array( 'type' => 'toggle', 'default' => 'on', 'presets' => array( 'safe' => 'on', 'balanced' => 'on', 'aggressive' => 'on' ) ),
		'aero_lazy_skip'          => array( 'type' => 'int', 'default' => 3, 'min' => 0, 'max' => 20 ),
		'aero_lazy_iframes'       => array( 'type' => 'toggle', 'default' => 'on', 'presets' => array( 'safe' => 'on', 'balanced' => 'on', 'aggressive' => 'on' ) ),
		'aero_youtube_facade'     => array( 'type' => 'toggle', 'default' => 'on', 'presets' => array( 'safe' => 'off', 'balanced' => 'on', 'aggressive' => 'on' ) ),
		'aero_image_dimensions'   => array( 'type' => 'toggle', 'default' => 'on', 'presets' => array( 'safe' => 'on', 'balanced' => 'on', 'aggressive' => 'on' ) ),
		'aero_measure'            => array( 'type' => 'toggle', 'default' => 'on', 'presets' => array( 'safe' => 'on', 'balanced' => 'on', 'aggressive' => 'on' ) ),
		'aero_lazy_render'        => array( 'type' => 'toggle', 'default' => 'off', 'presets' => array( 'safe' => 'off', 'balanced' => 'off', 'aggressive' => 'on' ) ),

		// ── Fonts ──
		'aero_optimize_fonts'       => array( 'type' => 'toggle', 'default' => 'on', 'presets' => array( 'safe' => 'on', 'balanced' => 'on', 'aggressive' => 'on' ) ),
		'aero_fonts_local_google'   => array( 'type' => 'toggle', 'default' => 'on', 'presets' => array( 'safe' => 'on', 'balanced' => 'on', 'aggressive' => 'on' ) ),
		'aero_fonts_inline_css'     => array( 'type' => 'toggle', 'default' => 'on', 'presets' => array( 'safe' => 'on', 'balanced' => 'on', 'aggressive' => 'on' ) ),
		'aero_fonts_preconnect'     => array( 'type' => 'toggle', 'default' => 'on', 'presets' => array( 'safe' => 'on', 'balanced' => 'on', 'aggressive' => 'on' ) ),
		'aero_fonts_preload'        => array( 'type' => 'toggle', 'default' => 'on', 'presets' => array( 'safe' => 'on', 'balanced' => 'on', 'aggressive' => 'on' ) ),
		'aero_fonts_disable_google' => array( 'type' => 'toggle', 'default' => 'off' ),

		// ── HTML ──
		'aero_compress_html'      => array( 'type' => 'toggle', 'default' => 'on', 'presets' => array( 'safe' => 'on', 'balanced' => 'on', 'aggressive' => 'on' ) ),
	);
	return $reg;
}

/**
 * Preset catalogue: labels and plain-language summaries for the UI.
 */
function aero_opt_presets() {
	return array(
		'safe'       => array(
			'label'   => __( 'Safe', 'aero' ),
			'tagline' => __( 'Zero-risk wins', 'aero' ),
			'points'  => array(
				__( 'Minify CSS, JS & HTML', 'aero' ),
				__( 'Defer scripts (jQuery stays blocking)', 'aero' ),
				__( 'LCP image priority, lazy-loading, image sizes', 'aero' ),
				__( 'Self-hosted fonts', 'aero' ),
			),
		),
		'balanced'   => array(
			'label'   => __( 'Balanced', 'aero' ),
			'tagline' => __( 'Recommended for every site', 'aero' ),
			'points'  => array(
				__( 'Everything in Safe, plus:', 'aero' ),
				__( 'Remove unused CSS — no render-blocking stylesheets', 'aero' ),
				__( 'Defer jQuery and every inline script, in order', 'aero' ),
				__( 'Delay analytics, pixels & chat widgets until interaction', 'aero' ),
				__( 'Lightweight YouTube previews', 'aero' ),
			),
		),
		'aggressive' => array(
			'label'   => __( 'Aggressive', 'aero' ),
			'tagline' => __( 'Maximum scores — verify the site after enabling', 'aero' ),
			'points'  => array(
				__( 'Everything in Balanced, plus:', 'aero' ),
				__( 'Delay all JavaScript until the first interaction', 'aero' ),
				__( 'Clicks made while scripts load are replayed', 'aero' ),
				__( 'Sections far below the fold skip rendering until scrolled near', 'aero' ),
			),
		),
	);
}

/**
 * Read an optimization option with its registry default.
 *
 * @param string $key Option name.
 * @return mixed
 */
function aero_opt( $key ) {
	$reg = aero_opt_registry();
	$def = isset( $reg[ $key ] ) ? $reg[ $key ]['default'] : null;
	$val = get_option( $key, $def );
	if ( isset( $reg[ $key ] ) ) {
		$val = aero_opt_sanitize( $key, $val );
	}
	return $val;
}

/**
 * Is a toggle option on?
 *
 * @param string $key Option name.
 * @return bool
 */
function aero_opt_on( $key ) {
	return 'on' === aero_opt( $key );
}

/**
 * Normalize a raw value for an option.
 *
 * @param string $key Option name.
 * @param mixed  $val Raw value.
 * @return mixed
 */
function aero_opt_sanitize( $key, $val ) {
	$reg = aero_opt_registry();
	if ( ! isset( $reg[ $key ] ) ) {
		return $val;
	}
	$def = $reg[ $key ];
	switch ( $def['type'] ) {
		case 'toggle':
			return ( 'on' === $val || '1' === $val || 1 === $val || true === $val ) ? 'on' : 'off';
		case 'choice':
			$val = (string) $val;
			return in_array( $val, $def['choices'], true ) ? $val : $def['default'];
		case 'int':
			$val = (int) $val;
			return max( $def['min'], min( $def['max'], $val ) );
		case 'text':
		default:
			return is_string( $val ) ? $val : '';
	}
}

/**
 * Values a preset sets, keyed by option.
 *
 * @param string $preset Preset slug.
 * @return array
 */
function aero_opt_preset_values( $preset ) {
	$out = array();
	foreach ( aero_opt_registry() as $key => $def ) {
		if ( isset( $def['presets'][ $preset ] ) ) {
			$out[ $key ] = $def['presets'][ $preset ];
		}
	}
	return $out;
}

/**
 * Apply a preset: writes every preset-controlled option.
 *
 * @param string $preset Preset slug.
 * @return bool
 */
function aero_opt_apply_preset( $preset ) {
	if ( ! isset( aero_opt_presets()[ $preset ] ) ) {
		return false;
	}
	foreach ( aero_opt_preset_values( $preset ) as $key => $val ) {
		update_option( $key, $val );
	}
	update_option( 'aero_preset', $preset );
	return true;
}

/**
 * Which preset do the current values match? 'custom' when none.
 *
 * @return string
 */
function aero_opt_detect_preset() {
	foreach ( array_keys( aero_opt_presets() ) as $preset ) {
		$match = true;
		foreach ( aero_opt_preset_values( $preset ) as $key => $val ) {
			if ( aero_opt( $key ) !== $val ) {
				$match = false;
				break;
			}
		}
		if ( $match ) {
			return $preset;
		}
	}
	return 'custom';
}

/**
 * Migrate pre-2.11 options into the new model, once.
 *
 * Existing sites keep their behavior: nothing that changes how pages render
 * is switched on silently. They are pointed at the setup wizard instead.
 */
function aero_opt_maybe_migrate() {
	if ( get_option( 'aero_opt_schema' ) === '2.11' ) {
		return;
	}

	$is_existing = ( false !== get_option( 'aero_combine_css', false ) ) || ( false !== get_option( 'aero_preload_lcp', false ) );

	if ( $is_existing ) {
		// Delay JS: the old single toggle delayed every script.
		if ( false === get_option( 'aero_delay_js_mode', false ) ) {
			update_option( 'aero_delay_js_mode', 'on' === get_option( 'aero_delay_js', 'off' ) ? 'all' : 'off' );
		}
		// Async CSS (with hand-written critical CSS) becomes Remove Unused CSS.
		if ( false === get_option( 'aero_css_mode', false ) ) {
			update_option( 'aero_css_mode', 'on' === get_option( 'aero_async_css', 'off' ) ? 'rucss' : 'off' );
		}
		// Keep jQuery blocking, exactly as before, until the user opts in.
		if ( false === get_option( 'aero_defer_jquery', false ) ) {
			update_option( 'aero_defer_jquery', 'off' );
		}
		if ( false === get_option( 'aero_youtube_facade', false ) ) {
			update_option( 'aero_youtube_facade', 'off' );
		}
		if ( false === get_option( 'aero_setup_done', false ) ) {
			update_option( 'aero_setup_done', 'pending-upgrade' );
		}
	}

	// Edge Cache is always on at the platform level: reflect it.
	if ( false === get_option( 'edge-cache-enabled', false ) ) {
		update_option( 'edge-cache-enabled', 'enabled' );
	}

	update_option( 'aero_preset', aero_opt_detect_preset() );
	update_option( 'aero_opt_schema', '2.11' );
}
add_action( 'plugins_loaded', 'aero_opt_maybe_migrate', 5 );

/**
 * Save handler input → options. Used by the settings screen and the wizard.
 *
 * @param array $input Raw $_POST subset (unslashed).
 * @return array Changed option keys.
 */
function aero_opt_save_from_input( $input ) {
	$changed = array();
	foreach ( aero_opt_registry() as $key => $def ) {
		if ( 'toggle' === $def['type'] ) {
			$val = isset( $input[ $key ] ) ? 'on' : 'off';
		} elseif ( ! array_key_exists( $key, $input ) ) {
			continue;
		} elseif ( 'text' === $def['type'] ) {
			$raw   = (string) $input[ $key ];
			$lines = preg_split( '/\r\n|\r|\n/', $raw );
			if ( 'aero_critical_css' === $key ) {
				$val = trim( wp_strip_all_tags( $raw ) );
			} else {
				$val = implode( "\n", array_filter( array_map( 'sanitize_text_field', $lines ), 'strlen' ) );
			}
		} else {
			$val = aero_opt_sanitize( $key, $input[ $key ] );
		}
		if ( aero_opt( $key ) !== $val ) {
			$changed[] = $key;
		}
		update_option( $key, $val );
	}
	update_option( 'aero_preset', aero_opt_detect_preset() );
	return $changed;
}

/**
 * Parse a newline/comma separated list option into lowercase tokens.
 *
 * @param string $key Option name.
 * @return string[]
 */
function aero_opt_list( $key ) {
	static $cache = array();
	if ( isset( $cache[ $key ] ) ) {
		return $cache[ $key ];
	}
	$out = array();
	foreach ( preg_split( '/[\r\n,]+/', (string) aero_opt( $key ) ) as $t ) {
		$t = strtolower( trim( $t ) );
		if ( '' !== $t ) {
			$out[] = $t;
		}
	}
	$cache[ $key ] = $out;
	return $out;
}

/**
 * Whether Edge Cache is on for this site.
 *
 * Edge Cache is on by default on WP Stratos, so an unset option means
 * enabled; only an explicit "disabled" (set when it is switched off from the
 * Edge screen) turns per-URL edge purges and edge status off.
 *
 * @return bool
 */
function aero_cm_edge_enabled() {
	return 'disabled' !== get_option( 'edge-cache-enabled', 'enabled' );
}

