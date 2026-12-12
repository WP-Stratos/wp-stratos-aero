<?php
/**
 * Aero — Setup wizard.
 *
 * Four short steps: what Aero found on this site → how aggressive to be →
 * caching & images → review. Applying runs the same preset code as the
 * settings screen, configures the WP Stratos cache layers, clears page caches
 * and starts the warmer, then shows next steps.
 *
 * @package Aero
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'admin_menu', 'aero_setup_register', 20 );
function aero_setup_register() {
	add_submenu_page( '', __( 'Aero Setup', 'aero' ), __( 'Aero Setup', 'aero' ), 'manage_options', 'aero-setup', 'aero_setup_render' );
}

// Redirect to the wizard right after activation.
add_action( 'admin_init', 'aero_setup_maybe_redirect', 1 );
function aero_setup_maybe_redirect() {
	if ( ! get_transient( 'aero_setup_redirect' ) ) {
		return;
	}
	delete_transient( 'aero_setup_redirect' );
	if ( wp_doing_ajax() || is_network_admin() || isset( $_GET['activate-multi'] ) || ! current_user_can( 'manage_options' ) ) { // phpcs:ignore
		return;
	}
	wp_safe_redirect( admin_url( 'admin.php?page=aero-setup' ) );
	exit;
}

// Upgraders: one dismissible notice outside Aero's own screens.
add_action( 'admin_notices', 'aero_setup_upgrade_notice' );
function aero_setup_upgrade_notice() {
	if ( 'pending-upgrade' !== get_option( 'aero_setup_done' ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( ( function_exists( 'aero_ui_is_aero_screen' ) && aero_ui_is_aero_screen() ) || get_user_meta( get_current_user_id(), 'aero_setup_notice_dismissed', true ) ) {
		return;
	}
	$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=aero_setup_dismiss' ), 'aero_setup_dismiss' );
	echo '<div class="notice notice-info"><p><strong>Aero 2.11</strong> &mdash; ' . esc_html__( 'A new optimization engine is ready (remove unused CSS, smarter JavaScript, device-aware hero images). Run the two-minute setup to turn it on.', 'aero' )
		. ' &nbsp;<a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=aero-setup' ) ) . '">' . esc_html__( 'Run setup', 'aero' ) . '</a>'
		. ' <a class="button-link" style="margin-left:8px" href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Not now', 'aero' ) . '</a></p></div>';
}

add_action( 'admin_post_aero_setup_dismiss', function () {
	check_admin_referer( 'aero_setup_dismiss' );
	update_user_meta( get_current_user_id(), 'aero_setup_notice_dismissed', 1 );
	wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
	exit;
} );

add_action( 'admin_enqueue_scripts', function ( $hook ) {
	if ( 'admin_page_aero-setup' !== $hook ) {
		return;
	}
	$css = AERO_CM_DIR . 'assets/admin-ui.css';
	wp_enqueue_style( 'aero-admin-ui', AERO_CM_URL . 'assets/admin-ui.css', array(), file_exists( $css ) ? filemtime( $css ) : AERO_PLUGIN_VERSION_NUM );
} );

// Hidden admin pages get no document title by default.
add_filter( 'admin_title', function ( $admin_title, $title ) {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( $screen && 'admin_page_aero-setup' === $screen->id ) {
		return __( 'Aero Setup', 'aero' ) . ' ' . $admin_title;
	}
	return $admin_title;
}, 10, 2 );

add_filter( 'admin_body_class', function ( $classes ) {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( $screen && 'admin_page_aero-setup' === $screen->id ) {
		$classes .= ' aero-admin-page aero-setup-page';
	}
	return $classes;
} );

// ─── Environment ──────────────────────────────────────────────────────────────

/**
 * What the wizard knows about this site.
 */
function aero_setup_environment() {
	$dropins  = function_exists( 'aero_check_dropins' ) ? aero_check_dropins() : array( 'advanced_cache' => false, 'object_cache' => false );
	$edge_av  = class_exists( 'Edge_Cache_Plugin' );
	$hosting  = function_exists( 'aero_check_hosting_environment' ) ? aero_check_hosting_environment() : array( 'is_wpstratos' => false );
	$platform = $edge_av || ! empty( $hosting['is_wpstratos'] );

	$conflicts = array();
	$known     = array(
		'wp-rocket/wp-rocket.php'                     => 'WP Rocket',
		'perfmatters/perfmatters.php'                 => 'Perfmatters',
		'autoptimize/autoptimize.php'                 => 'Autoptimize',
		'litespeed-cache/litespeed-cache.php'         => 'LiteSpeed Cache',
		'w3-total-cache/w3-total-cache.php'           => 'W3 Total Cache',
		'wp-fastest-cache/wpFastestCache.php'         => 'WP Fastest Cache',
		'flying-press/flying-press.php'               => 'FlyingPress',
		'sg-cachepress/sg-cachepress.php'             => 'Speed Optimizer',
		'hummingbird-performance/wp-hummingbird.php'  => 'Hummingbird',
		'jetpack-boost/jetpack-boost.php'             => 'Jetpack Boost',
		'nitropack/main.php'                          => 'NitroPack',
		'wp-asset-clean-up/wpacu.php'                 => 'Asset CleanUp',
		'wp-asset-clean-up-pro/wpacu.php'             => 'Asset CleanUp Pro',
		'wp-optimize/wp-optimize.php'                 => 'WP-Optimize',
		'swift-performance-lite/performance.php'      => 'Swift Performance',
		'flying-scripts/flying-scripts.php'           => 'Flying Scripts',
	);
	$active = (array) get_option( 'active_plugins', array() );
	foreach ( $known as $file => $name ) {
		if ( in_array( $file, $active, true ) ) {
			$conflicts[] = $name;
		}
	}

	$edge_on = aero_cm_edge_enabled();

	return array(
		'platform'  => $platform,
		'batcache'  => (bool) $dropins['advanced_cache'],
		'object'    => (bool) $dropins['object_cache'],
		'edge_av'   => $edge_av,
		'edge_on'   => $edge_on,
		'builder'   => function_exists( 'aero_detect_page_builder' ) ? aero_detect_page_builder() : false,
		'theme'     => wp_get_theme()->get( 'Name' ),
		'conflicts' => $conflicts,
		'images'    => function_exists( 'aero_io_is_enabled' ) && aero_io_is_enabled(),
		'warmer'    => function_exists( 'aero_cw_enabled' ) && aero_cw_enabled(),
	);
}

/**
 * How much JavaScript the home page makes a phone download before it can
 * show anything. Deferring only changes when scripts run, not when they
 * download: on a mobile connection a few hundred KB of scripts compete with
 * the HTML, fonts and hero image, and that — not render-blocking — is what
 * holds back the largest paint. Holding scripts until the first interaction
 * (Aggressive) is the only thing that removes them from that window.
 *
 * @return array{kb:int,count:int,recommend:string}
 */
function aero_setup_js_profile() {
	$cached = get_transient( 'aero_setup_js_profile' );
	if ( is_array( $cached ) ) {
		return $cached;
	}
	$profile = array( 'kb' => 0, 'count' => 0, 'recommend' => 'balanced' );
	$res     = wp_remote_get( add_query_arg( 'aero-off', '1', home_url( '/' ) ), array( 'timeout' => 8, 'redirection' => 3, 'sslverify' => false ) );
	if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
		$html  = wp_remote_retrieve_body( $res );
		$bytes = 0;
		if ( preg_match_all( '/<script\b[^>]*\ssrc\s*=\s*["\']([^"\']+)["\']/i', $html, $m ) ) {
			foreach ( array_unique( $m[1] ) as $src ) {
				$src = html_entity_decode( $src );
				if ( ! function_exists( 'aero_is_local_url' ) || ! aero_is_local_url( $src ) ) {
					continue;
				}
				$path = function_exists( 'aero_url_to_path' ) ? aero_url_to_path( $src ) : '';
				if ( $path && is_readable( $path ) ) {
					$bytes += (int) filesize( $path );
					$profile['count']++;
				}
			}
		}
		$profile['kb'] = (int) round( $bytes / 1024 );
		// ~250 KB of first-party script is where it reliably outweighs the
		// rest of the critical path on a throttled mobile connection.
		if ( $profile['kb'] >= (int) apply_filters( 'aero_setup_heavy_js_kb', 250 ) ) {
			$profile['recommend'] = 'aggressive';
		}
	}
	set_transient( 'aero_setup_js_profile', $profile, HOUR_IN_SECONDS );
	return $profile;
}

// ─── Apply ────────────────────────────────────────────────────────────────────

add_action( 'admin_post_aero_setup_apply', 'aero_setup_apply' );
function aero_setup_apply() {
	check_admin_referer( 'aero_setup_apply' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to do this.', 'aero' ) );
	}
	$in     = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	$preset = isset( $in['aero_preset'] ) ? sanitize_key( $in['aero_preset'] ) : 'balanced';
	if ( ! isset( aero_opt_presets()[ $preset ] ) ) {
		$preset = 'balanced';
	}
	$done = array();

	aero_opt_apply_preset( $preset );
	$done[] = sprintf( /* translators: %s preset */ __( '%s optimization level applied', 'aero' ), aero_opt_presets()[ $preset ]['label'] );

	// Edge Cache.
	if ( ! empty( $in['edge'] ) ) {
		update_option( 'edge-cache-enabled', 'enabled' );
		if ( class_exists( 'Edge_Cache_Plugin' ) ) {
			$ec = Edge_Cache_Plugin::get_instance();
			if ( method_exists( $ec, 'get_ec_status' ) && defined( 'Edge_Cache_Plugin::EC_DISABLED' ) && Edge_Cache_Plugin::EC_DISABLED === $ec->get_ec_status() && method_exists( $ec, 'query_ec_backend' ) ) {
				$ec->query_ec_backend( 'on', array( 'wp_action' => 'manual_dashboard_set' ) );
			}
		}
		$done[] = __( 'Edge Cache on', 'aero' );
	}

	// Cache warmer.
	if ( function_exists( 'aero_cw_opts' ) ) {
		$cw                     = aero_cw_opts();
		$cw['enabled']          = ! empty( $in['warmer'] ) ? '1' : '';
		$cw['auto_after_flush'] = ! empty( $in['warmer'] ) ? '1' : $cw['auto_after_flush'];
		update_option( 'aero_cw_options', $cw );
		if ( ! empty( $in['warmer'] ) ) {
			$done[] = __( 'Cache warmer on', 'aero' );
		}
	}

	// Batcache configuration.
	if ( ! empty( $in['batcache'] ) && function_exists( 'aero_check_batcache_config' ) ) {
		$cfg = aero_check_batcache_config();
		if ( empty( $cfg['exists'] ) && function_exists( 'aero_add_batcache_config' ) && aero_add_batcache_config() ) {
			$done[] = __( 'Batcache configured', 'aero' );
		}
	}

	// Image optimizer.
	if ( ! empty( $in['images'] ) && function_exists( 'aero_io_is_enabled' ) && ! aero_io_is_enabled() ) {
		update_option( 'aero_io_enabled', '1' );
		if ( function_exists( 'aero_io_ensure_dirs' ) ) {
			aero_io_ensure_dirs();
		}
		if ( class_exists( 'Aero_IO_Image_Meta_V2' ) ) {
			Aero_IO_Image_Meta_V2::ensure_table();
		}
		if ( function_exists( 'aero_io_enforce_server_delivery' ) ) {
			aero_io_enforce_server_delivery();
		}
		delete_option( 'aero_io_optin_notice' );
		$done[] = __( 'WebP & AVIF conversion on', 'aero' );
	}

	update_option( 'aero_setup_done', 'done' );
	update_option( 'aero_setup_summary', $done, false );
	update_option(
		'aero_setup_last_run',
		array(
			'time'  => time(),
			'user'  => get_current_user_id(),
			'level' => $preset,
		),
		false
	);

	// New output everywhere: clear page caches; the warmer rebuilds them.
	if ( function_exists( 'aero_cm_run_sequential_flush' ) ) {
		aero_cm_run_sequential_flush( 'aero-setup-wizard' );
	}

	wp_safe_redirect( admin_url( 'admin.php?page=aero-setup&step=done' ) );
	exit;
}

// ─── Render ───────────────────────────────────────────────────────────────────

function aero_setup_render() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to view this page.', 'aero' ) );
	}
	$env      = aero_setup_environment();
	$presets  = aero_opt_presets();
	$is_done  = isset( $_GET['step'] ) && 'done' === $_GET['step']; // phpcs:ignore
	if ( isset( $_GET['rerun'] ) ) { // phpcs:ignore
		delete_transient( 'aero_setup_js_profile' ); // measure the site as it is now
	}
	$js       = $is_done ? array( 'kb' => 0, 'count' => 0, 'recommend' => 'balanced' ) : aero_setup_js_profile();
	$logo     = function_exists( 'aero_ui_logo_svg' ) ? aero_ui_logo_svg() : '';
	$check    = function ( $ok, $label, $hint, $warn = false ) {
		echo '<li class="aero-wz-check"><span class="aero-dot ' . ( $ok ? 'ok' : ( $warn ? 'warn' : 'idle' ) ) . '"></span><span class="aero-wz-check-label">' . esc_html( $label ) . '</span><span class="aero-wz-check-hint">' . esc_html( $hint ) . '</span></li>';
	};
	?>
	<div class="wrap" id="aero-root">
		<div class="aero-wz">
			<div class="aero-wz-brand">
				<span class="aero-logo"><?php echo $logo; // phpcs:ignore ?></span>
				<span class="aero-heading">Aero</span>
				<span class="aero-subheading"><?php esc_html_e( 'Setup', 'aero' ); ?></span>
				<a class="aero-wz-skip" href="<?php echo esc_url( admin_url( 'admin.php?page=aero' ) ); ?>"><?php echo $is_done ? esc_html__( 'Go to settings', 'aero' ) : ( 'done' === get_option( 'aero_setup_done' ) ? esc_html__( 'Cancel', 'aero' ) : esc_html__( 'Skip setup', 'aero' ) ); ?></a>
			</div>

			<?php if ( $is_done ) : ?>
				<?php $summary = (array) get_option( 'aero_setup_summary', array() ); ?>
				<div class="aero-wz-card aero-wz-done">
					<div class="aero-wz-done-mark" aria-hidden="true"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></div>
					<h1 class="aero-wz-title"><?php esc_html_e( 'Aero is optimizing this site', 'aero' ); ?></h1>
					<p class="aero-wz-lead"><?php esc_html_e( 'Page caches were cleared and are being rebuilt in the background with the new settings.', 'aero' ); ?></p>
					<ul class="aero-wz-summary">
						<?php foreach ( $summary as $line ) : ?>
							<li><?php echo esc_html( $line ); ?></li>
						<?php endforeach; ?>
					</ul>
					<div class="aero-wz-next">
						<div class="aero-wz-next-item">
							<strong><?php esc_html_e( '1. Check a few pages', 'aero' ); ?></strong>
							<span><?php esc_html_e( 'Open the home page and a key landing page in a private window: menus, sliders, forms.', 'aero' ); ?></span>
							<a href="<?php echo esc_url( home_url( '/' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open the site →', 'aero' ); ?></a>
						</div>
						<div class="aero-wz-next-item">
							<strong><?php esc_html_e( '2. Measure', 'aero' ); ?></strong>
							<span><?php esc_html_e( 'Give the warmer a minute, then test the mobile score.', 'aero' ); ?></span>
							<a href="<?php echo esc_url( 'https://pagespeed.web.dev/analysis?url=' . rawurlencode( home_url( '/' ) ) . '&form_factor=mobile' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Run PageSpeed Insights →', 'aero' ); ?></a>
						</div>
						<?php if ( $env['images'] ) : ?>
						<div class="aero-wz-next-item">
							<strong><?php esc_html_e( '3. Convert existing images', 'aero' ); ?></strong>
							<span><?php esc_html_e( 'New uploads convert automatically. Start the bulk run for the existing library.', 'aero' ); ?></span>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=aero-images' ) ); ?>"><?php esc_html_e( 'Open Images →', 'aero' ); ?></a>
						</div>
						<?php endif; ?>
					</div>
					<p class="aero-hint"><?php esc_html_e( 'Something looks off? Switch to the Safe level on the Optimization screen, or add the script or stylesheet to an exclusion list there. You can compare any page unoptimized by adding ?aero-off=1 to its URL.', 'aero' ); ?></p>
				</div>
			<?php else : ?>

			<ol class="aero-wz-steps" aria-label="<?php esc_attr_e( 'Setup steps', 'aero' ); ?>">
				<li class="is-current" data-step-ind="1"><?php esc_html_e( 'Your site', 'aero' ); ?></li>
				<li data-step-ind="2"><?php esc_html_e( 'Optimization level', 'aero' ); ?></li>
				<li data-step-ind="3"><?php esc_html_e( 'Caching & images', 'aero' ); ?></li>
				<li data-step-ind="4"><?php esc_html_e( 'Review', 'aero' ); ?></li>
			</ol>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="aero-wz-form">
				<?php wp_nonce_field( 'aero_setup_apply' ); ?>
				<input type="hidden" name="action" value="aero_setup_apply">

				<!-- Step 1 -->
				<div class="aero-wz-card" data-step="1">
					<h1 class="aero-wz-title"><?php esc_html_e( 'Here’s what Aero found', 'aero' ); ?></h1>
					<p class="aero-wz-lead"><?php esc_html_e( 'Aero works with the WP Stratos caching layers that are already running and adds front-end optimization on top.', 'aero' ); ?></p>
					<ul class="aero-wz-checks">
						<?php
						$check( $env['platform'], __( 'WP Stratos platform', 'aero' ), $env['platform'] ? __( 'Detected', 'aero' ) : __( 'Not detected — cache features may be limited', 'aero' ), ! $env['platform'] );
						$check( $env['batcache'], __( 'Page cache (Batcache)', 'aero' ), $env['batcache'] ? __( 'Active', 'aero' ) : __( 'Not active', 'aero' ), true );
						$check( $env['object'], __( 'Object cache', 'aero' ), $env['object'] ? __( 'Active', 'aero' ) : __( 'Not active', 'aero' ), true );
						$check( $env['edge_av'], __( 'Edge Cache', 'aero' ), $env['edge_av'] ? ( $env['edge_on'] ? __( 'On', 'aero' ) : __( 'Available — will be turned on', 'aero' ) ) : __( 'Not available on this server', 'aero' ), true );
						$check( true, __( 'Theme', 'aero' ), $env['theme'] . ( $env['builder'] ? ' · ' . $env['builder'] : '' ) );
						if ( $js['kb'] ) {
							/* translators: 1: kilobytes, 2: file count */
							$check( 'aggressive' !== $js['recommend'], __( 'JavaScript on the home page', 'aero' ), sprintf( __( '%1$s KB in %2$s files', 'aero' ), number_format_i18n( $js['kb'] ), number_format_i18n( $js['count'] ) ) . ( 'aggressive' === $js['recommend'] ? ' — ' . __( 'heavy for phones', 'aero' ) : '' ), true );
						}
						?>
					</ul>
					<?php if ( ! empty( $env['conflicts'] ) ) : ?>
						<div class="aero-notice aero-notice-warn" style="margin:16px 0 0;">
							<?php
							/* translators: %s plugin list */
							echo esc_html( sprintf( __( 'Also active: %s. Two plugins rewriting the same CSS or JavaScript conflict — turn off minify, defer, delay and unused-CSS features in the other plugin (asset unloading features can stay).', 'aero' ), implode( ', ', $env['conflicts'] ) ) );
							?>
						</div>
					<?php endif; ?>
				</div>

				<!-- Step 2 -->
				<div class="aero-wz-card" data-step="2" hidden>
					<h1 class="aero-wz-title"><?php esc_html_e( 'How hard should Aero work?', 'aero' ); ?></h1>
					<?php
					$rec = $js['recommend'];
					// Re-running: start from the level the site is on now.
					$sel = $rec;
					if ( 'done' === get_option( 'aero_setup_done' ) && function_exists( 'aero_opt_detect_preset' ) && isset( $presets[ aero_opt_detect_preset() ] ) ) {
						$sel = aero_opt_detect_preset();
					}
					?>
					<?php if ( 'aggressive' === $rec ) : ?>
						<p class="aero-wz-lead"><?php esc_html_e( 'Every level is reversible in one click.', 'aero' ); ?></p>
						<div class="aero-wz-note">
							<?php
							/* translators: 1: kilobytes, 2: number of files */
							echo esc_html( sprintf( __( 'Your home page loads %1$s KB of its own JavaScript (%2$s files). Deferring it does not stop phones from downloading all of it before the page settles, and on a mobile connection that is what holds back your score. Aggressive waits for the first tap or scroll, which takes it out of the way entirely. After applying, open the site in a private window and check the menu, forms and anything that moves.', 'aero' ), number_format_i18n( $js['kb'] ), number_format_i18n( $js['count'] ) ) );
							?>
						</div>
					<?php else : ?>
						<p class="aero-wz-lead"><?php esc_html_e( 'Every level is reversible in one click. Balanced is right for almost every site.', 'aero' ); ?></p>
					<?php endif; ?>
					<div class="aero-preset-grid aero-wz-presets" role="radiogroup">
						<?php foreach ( $presets as $slug => $p ) : ?>
							<label class="aero-preset<?php echo $sel === $slug ? ' is-active' : ''; ?>">
								<input type="radio" name="aero_preset" value="<?php echo esc_attr( $slug ); ?>" <?php checked( $sel, $slug ); ?>>
								<span class="aero-preset-name"><?php echo esc_html( $p['label'] ); ?><?php echo $rec === $slug ? ' <span class="aero-tag ok">' . esc_html( 'aggressive' === $rec ? __( 'Best for this site', 'aero' ) : __( 'Recommended', 'aero' ) ) . '</span>' : ''; ?></span>
								<span class="aero-preset-tag"><?php echo esc_html( $p['tagline'] ); ?></span>
								<ul class="aero-preset-points">
									<?php foreach ( $p['points'] as $pt ) : ?>
										<li><?php echo esc_html( $pt ); ?></li>
									<?php endforeach; ?>
								</ul>
							</label>
						<?php endforeach; ?>
					</div>
				</div>

				<!-- Step 3 -->
				<div class="aero-wz-card" data-step="3" hidden>
					<h1 class="aero-wz-title"><?php esc_html_e( 'Caching & images', 'aero' ); ?></h1>
					<p class="aero-wz-lead"><?php esc_html_e( 'The fastest page is one served from cache close to the visitor, with images in modern formats.', 'aero' ); ?></p>
					<div class="aero-wz-options">
						<?php
						$opt = function ( $name, $on, $title, $desc, $disabled = false ) {
							?>
							<label class="aero-set-row<?php echo $disabled ? ' is-disabled' : ''; ?>">
								<span class="aero-set-text"><span class="aero-set-title"><?php echo esc_html( $title ); ?></span><span class="aero-set-desc"><?php echo esc_html( $desc ); ?></span></span>
								<span class="aero-switch"><input type="checkbox" role="switch" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( $on ); ?> <?php disabled( $disabled ); ?>><span class="aero-switch-track" aria-hidden="true"></span></span>
							</label>
							<?php
						};
						$opt( 'edge', true, __( 'Edge Cache', 'aero' ), __( 'Serves cached pages from the WP Stratos edge location nearest each visitor. On by default on WP Stratos.', 'aero' ), ! $env['edge_av'] );
						$opt( 'warmer', true, __( 'Cache warmer', 'aero' ), __( 'Rebuilds your key pages in the background after every cache clear, so visitors never wait for a cold page.', 'aero' ) );
						$bc        = function_exists( 'aero_check_batcache_config' ) ? aero_check_batcache_config() : array( 'exists' => true );
						if ( empty( $bc['exists'] ) ) {
							$opt( 'batcache', $env['batcache'], __( 'Tune Batcache', 'aero' ), __( 'Keeps pages cached for 24 hours instead of minutes (adds a small block to wp-config.php).', 'aero' ), ! $env['batcache'] );
						}
						$opt( 'images', true, __( 'Convert images to WebP & AVIF', 'aero' ), $env['images'] ? __( 'Already on.', 'aero' ) : __( 'Converted on this server; originals are never modified. New uploads convert automatically.', 'aero' ), $env['images'] );
						?>
					</div>
				</div>

				<!-- Step 4 -->
				<div class="aero-wz-card" data-step="4" hidden>
					<h1 class="aero-wz-title"><?php esc_html_e( 'Ready to go', 'aero' ); ?></h1>
					<p class="aero-wz-lead"><?php esc_html_e( 'Applying takes a few seconds. Page caches are cleared and rebuilt in the background.', 'aero' ); ?></p>
					<ul class="aero-wz-summary" id="aero-wz-review"></ul>
				</div>

				<div class="aero-wz-nav">
					<button type="button" class="aero-btn aero-btn-ghost" id="aero-wz-back" hidden><?php esc_html_e( 'Back', 'aero' ); ?></button>
					<span class="aero-wz-progress" id="aero-wz-progress">1 / 4</span>
					<button type="button" class="aero-btn aero-btn-primary" id="aero-wz-next"><?php esc_html_e( 'Continue', 'aero' ); ?></button>
					<button type="submit" class="aero-btn aero-btn-primary" id="aero-wz-apply" hidden><?php esc_html_e( 'Apply & optimize', 'aero' ); ?></button>
				</div>
			</form>
			<script>
			(function(){
				var step = 1, max = 4, form = document.getElementById('aero-wz-form');
				var back = document.getElementById('aero-wz-back'), next = document.getElementById('aero-wz-next'), apply = document.getElementById('aero-wz-apply'), prog = document.getElementById('aero-wz-progress');
				var LABELS = <?php echo wp_json_encode( array_map( function ( $p ) { return $p['label']; }, $presets ) ); ?>;
				var T = <?php echo wp_json_encode( array(
					'level'  => __( 'Optimization level: %s', 'aero' ),
					'edge'   => __( 'Edge Cache on', 'aero' ),
					'warmer' => __( 'Cache warmer on', 'aero' ),
					'batcache' => __( 'Batcache tuned for 24-hour caching', 'aero' ),
					'images' => __( 'WebP & AVIF conversion on', 'aero' ),
					'flush'  => __( 'Page caches cleared and rebuilt', 'aero' ),
				) ); ?>;
				function show(n){
					step = n;
					form.querySelectorAll('[data-step]').forEach(function(c){ c.hidden = +c.getAttribute('data-step') !== n; });
					document.querySelectorAll('[data-step-ind]').forEach(function(li){
						var i = +li.getAttribute('data-step-ind');
						li.classList.toggle('is-current', i === n); li.classList.toggle('is-done', i < n);
					});
					back.hidden = n === 1; next.hidden = n === max; apply.hidden = n !== max;
					prog.textContent = n + ' / ' + max;
					if (n === max) review();
					var card = form.querySelector('[data-step="' + n + '"] .aero-wz-title'); if (card) { card.setAttribute('tabindex','-1'); card.focus(); }
				}
				function review(){
					var ul = document.getElementById('aero-wz-review'), items = [];
					var p = form.querySelector('input[name=aero_preset]:checked');
					items.push(T.level.replace('%s', LABELS[p ? p.value : 'balanced']));
					['edge','warmer','batcache','images'].forEach(function(k){ var el = form.querySelector('input[name=' + k + ']'); if (el && el.checked && !el.disabled) items.push(T[k]); });
					items.push(T.flush);
					ul.innerHTML = ''; items.forEach(function(t){ var li = document.createElement('li'); li.textContent = t; ul.appendChild(li); });
				}
				form.querySelectorAll('input[name=aero_preset]').forEach(function(r){
					r.addEventListener('change', function(){ form.querySelectorAll('.aero-wz-presets .aero-preset').forEach(function(l){ l.classList.toggle('is-active', l.querySelector('input').checked); }); });
				});
				next.addEventListener('click', function(){ show(Math.min(max, step + 1)); });
				back.addEventListener('click', function(){ show(Math.max(1, step - 1)); });
				form.addEventListener('submit', function(){ apply.disabled = true; apply.textContent = <?php echo wp_json_encode( __( 'Applying…', 'aero' ) ); ?>; });
			})();
			</script>
			<?php endif; ?>
		</div>
	</div>
	<?php
}

/**
 * "Last completed … by …" for the setup wizard, or '' if it never ran.
 *
 * @return string
 */
function aero_setup_last_run_text() {
	$run = get_option( 'aero_setup_last_run' );
	if ( ! is_array( $run ) || empty( $run['time'] ) ) {
		return '';
	}
	$when    = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $run['time'] );
	$user    = ! empty( $run['user'] ) ? get_userdata( (int) $run['user'] ) : false;
	$presets = function_exists( 'aero_opt_presets' ) ? aero_opt_presets() : array();
	$level   = isset( $run['level'], $presets[ $run['level'] ] ) ? $presets[ $run['level'] ]['label'] : '';
	/* translators: %s: date and time */
	$text = sprintf( __( 'Last completed %s', 'aero' ), $when );
	if ( $user ) {
		/* translators: %s: user display name */
		$text .= ' ' . sprintf( __( 'by %s', 'aero' ), $user->display_name );
	}
	if ( $level ) {
		/* translators: %s: optimization level */
		$text .= ' · ' . sprintf( __( '%s level', 'aero' ), $level );
	}
	return $text;
}
