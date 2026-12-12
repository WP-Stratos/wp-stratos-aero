<?php
/**
 * Aero — Optimization screen: preset picker, grouped settings, save bar.
 *
 * Everything renders from the option registry (includes/optimizer/settings.php),
 * so presets, defaults and the wizard can never drift apart.
 *
 * @package Aero
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ─── Save ─────────────────────────────────────────────────────────────────────

add_action( 'admin_init', 'aero_opt_handle_save', 5 );
function aero_opt_handle_save() {
	if ( ! isset( $_POST['aero_submit_hidden'] ) || 'Y' !== $_POST['aero_submit_hidden'] ) {
		return;
	}
	if ( ! isset( $_REQUEST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ), 'aero_settings_nonce' ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}

	if ( isset( $_POST['aero_clear_minified'] ) ) {
		ob_start();
		aero_clear_minified_cache();
		ob_end_clean();
		aero_ui_flash_add( __( 'Aero file cache cleared. Pages rebuild their optimized assets on the next visit.', 'aero' ), 'success' );
		aero_ui_redirect( 'aero' );
		return;
	}

	$input   = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	$changed = aero_opt_save_from_input( $input );

	// Site-wide custom CSS.
	$custom = isset( $input['aero_custom_css_normal'] ) ? wp_strip_all_tags( (string) $input['aero_custom_css_normal'] ) : '';
	if ( get_option( 'aero_custom_css_normal', '' ) !== $custom ) {
		$changed[] = 'aero_custom_css_normal';
	}
	update_option( 'aero_custom_css_normal', $custom );

	// WordPress cleanup panel.
	if ( function_exists( 'aero_bloat_defaults' ) ) {
		$prev  = aero_bloat_opts();
		$bloat = aero_bloat_defaults();
		foreach ( array( 'emojis', 'head_cleanup', 'embeds', 'jquery_migrate', 'dashicons', 'xmlrpc' ) as $key ) {
			$bloat[ $key ] = isset( $input['aero_bloat'][ $key ] ) ? 'on' : 'off';
		}
		$hb                 = isset( $input['aero_bloat']['heartbeat'] ) ? sanitize_key( $input['aero_bloat']['heartbeat'] ) : 'frontend';
		$bloat['heartbeat'] = in_array( $hb, array( 'default', 'frontend', 'disable' ), true ) ? $hb : 'frontend';
		$as                 = isset( $input['aero_bloat']['autosave'] ) ? absint( $input['aero_bloat']['autosave'] ) : 60;
		$bloat['autosave']  = (string) ( in_array( $as, array( 60, 120, 300 ), true ) ? $as : 60 );
		$rev                = isset( $input['aero_bloat']['revisions'] ) ? trim( (string) $input['aero_bloat']['revisions'] ) : '';
		$bloat['revisions'] = ( '' === $rev ) ? '' : (string) absint( $rev );
		if ( $bloat !== $prev ) {
			$changed[] = 'aero_bloat';
		}
		update_option( 'aero_bloat', $bloat );
	}

	if ( empty( $changed ) ) {
		aero_ui_flash_add( __( 'No changes to save.', 'aero' ), 'info' );
		aero_ui_redirect( 'aero' );
		return;
	}

	// Cached pages still carry the old output: clear every layer and let the
	// warmer rebuild them with the new settings.
	aero_opt_refresh_caches( 'aero-settings-change' );
	aero_ui_flash_add( __( 'Settings saved. Page caches were cleared and are being rebuilt in the background.', 'aero' ), 'success' );
	aero_ui_redirect( 'aero' );
}

/**
 * Clear page caches (Batcache + Edge) after an output-changing settings
 * change. The warmer re-primes them via its after-flush hook.
 */
function aero_opt_refresh_caches( $context ) {
	if ( function_exists( 'aero_cm_run_sequential_flush' ) ) {
		aero_cm_run_sequential_flush( $context, array( 'batcache', 'edge' ) );
	}
}

// ─── Render helpers ───────────────────────────────────────────────────────────

/**
 * Toggle row.
 *
 * @param string $key   Option.
 * @param string $title Label.
 * @param string $desc  Description.
 * @param array  $args  badge, requires (option key), value (checkbox value for choice-backed toggles), off (hidden value).
 */
function aero_opt_toggle( $key, $title, $desc, $args = array() ) {
	$value   = isset( $args['value'] ) ? $args['value'] : 'on';
	$checked = isset( $args['value'] ) ? ( aero_opt( $key ) === $args['value'] ) : aero_opt_on( $key );
	$id      = 'f-' . $key;
	$classes = 'aero-set-row' . ( ! empty( $args['sub'] ) ? ' aero-set-sub' : '' );
	?>
	<div class="<?php echo esc_attr( $classes ); ?>" data-key="<?php echo esc_attr( $key ); ?>"<?php echo ! empty( $args['requires'] ) ? ' data-requires="' . esc_attr( $args['requires'] ) . '"' : ''; ?>>
		<div class="aero-set-text">
			<label class="aero-set-title" for="<?php echo esc_attr( $id ); ?>">
				<?php echo esc_html( $title ); ?>
				<?php if ( ! empty( $args['badge'] ) ) : ?>
					<span class="aero-tag <?php echo esc_attr( isset( $args['badge_class'] ) ? $args['badge_class'] : 'ok' ); ?>"><?php echo esc_html( $args['badge'] ); ?></span>
				<?php endif; ?>
			</label>
			<p class="aero-set-desc"><?php echo esc_html( $desc ); ?></p>
		</div>
		<span class="aero-switch">
			<?php if ( isset( $args['off'] ) ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $args['off'] ); ?>">
			<?php endif; ?>
			<input type="checkbox" role="switch" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $value ); ?>" <?php checked( $checked ); ?>>
			<span class="aero-switch-track" aria-hidden="true"></span>
		</span>
	</div>
	<?php
}

/**
 * Collapsible group card.
 */
function aero_opt_group_open( $id, $title, $lead, $open = true ) {
	?>
	<section class="aero-group" id="aero-group-<?php echo esc_attr( $id ); ?>" data-open="<?php echo $open ? '1' : '0'; ?>">
		<button type="button" class="aero-group-head" aria-expanded="<?php echo $open ? 'true' : 'false'; ?>">
			<span class="aero-group-title"><?php echo esc_html( $title ); ?></span>
			<span class="aero-group-lead"><?php echo esc_html( $lead ); ?></span>
			<span class="aero-group-count" data-count></span>
			<svg class="aero-acc-chev" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
		</button>
		<div class="aero-group-body">
	<?php
}

function aero_opt_group_close() {
	echo '</div></section>';
}

function aero_opt_textarea( $key, $label, $hint, $placeholder = '', $rows = 4 ) {
	?>
	<div class="aero-field">
		<label class="aero-label" for="f-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label>
		<textarea id="f-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>" class="aero-input aero-code-textarea" rows="<?php echo (int) $rows; ?>" placeholder="<?php echo esc_attr( $placeholder ); ?>"><?php echo esc_textarea( (string) aero_opt( $key ) ); ?></textarea>
		<p class="aero-hint"><?php echo esc_html( $hint ); ?></p>
	</div>
	<?php
}

// ─── Form ─────────────────────────────────────────────────────────────────────

function aero_opt_render_form() {
	$presets = aero_opt_presets();
	$current = aero_opt_detect_preset();
	$map     = array();
	foreach ( array_keys( $presets ) as $p ) {
		$map[ $p ] = aero_opt_preset_values( $p );
	}
	$bloat = function_exists( 'aero_bloat_opts' ) ? aero_bloat_opts() : array();
	?>
	<?php if ( 'done' !== get_option( 'aero_setup_done' ) ) : ?>
		<div class="aero-setup-banner">
			<div>
				<strong><?php echo 'pending-upgrade' === get_option( 'aero_setup_done' ) ? esc_html__( 'Aero 2.11 brings a new optimization engine', 'aero' ) : esc_html__( 'Finish setting up Aero', 'aero' ); ?></strong>
				<span><?php esc_html_e( 'A two-minute guided setup picks the right level for this site and configures caching, images and fonts.', 'aero' ); ?></span>
			</div>
			<a class="aero-btn aero-btn-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=aero-setup&rerun=1' ) ); ?>"><?php esc_html_e( 'Run setup', 'aero' ); ?></a>
		</div>
	<?php else : ?>
		<div class="aero-setup-rerun">
			<div>
				<strong><?php esc_html_e( 'Setup wizard', 'aero' ); ?></strong>
				<span><?php echo esc_html( function_exists( 'aero_setup_last_run_text' ) && aero_setup_last_run_text() ? aero_setup_last_run_text() : __( 'Completed', 'aero' ) ); ?></span>
			</div>
			<a class="aero-btn" href="<?php echo esc_url( admin_url( 'admin.php?page=aero-setup&rerun=1' ) ); ?>"><?php esc_html_e( 'Run setup again', 'aero' ); ?></a>
		</div>
	<?php endif; ?>

	<form method="post" name="options_form" id="aero-opt-form" novalidate>
		<?php wp_nonce_field( 'aero_settings_nonce' ); ?>
		<input type="hidden" name="aero_submit_hidden" value="Y">

		<!-- ═══ Optimization level ═══ -->
		<div class="aero-section aero-level">
			<div class="aero-level-head">
				<div class="aero-eyebrow" style="margin:0;"><?php esc_html_e( 'Optimization level', 'aero' ); ?></div>
				<span class="aero-level-custom" id="aero-level-custom" <?php echo 'custom' === $current ? '' : 'hidden'; ?>><?php esc_html_e( 'Custom settings', 'aero' ); ?></span>
			</div>
			<div class="aero-preset-grid" role="radiogroup" aria-label="<?php esc_attr_e( 'Optimization level', 'aero' ); ?>">
				<?php foreach ( $presets as $slug => $p ) : ?>
					<button type="button" class="aero-preset<?php echo $slug === $current ? ' is-active' : ''; ?>" role="radio" aria-checked="<?php echo $slug === $current ? 'true' : 'false'; ?>" data-preset="<?php echo esc_attr( $slug ); ?>">
						<span class="aero-preset-name"><?php echo esc_html( $p['label'] ); ?>
							<?php if ( 'balanced' === $slug ) : ?><span class="aero-tag ok"><?php esc_html_e( 'Recommended', 'aero' ); ?></span><?php endif; ?>
						</span>
						<span class="aero-preset-tag"><?php echo esc_html( $p['tagline'] ); ?></span>
						<ul class="aero-preset-points">
							<?php foreach ( $p['points'] as $pt ) : ?>
								<li><?php echo esc_html( $pt ); ?></li>
							<?php endforeach; ?>
						</ul>
					</button>
				<?php endforeach; ?>
			</div>
			<p class="aero-hint" style="margin:12px 0 0;"><?php esc_html_e( 'Choosing a level updates the settings below — nothing changes on the site until you save. Fine-tune anything; the level then shows as Custom.', 'aero' ); ?></p>
		</div>

		<!-- ═══ CSS ═══ -->
		<?php aero_opt_group_open( 'css', __( 'CSS', 'aero' ), __( 'Stylesheets off the critical path', 'aero' ) ); ?>
			<?php
			aero_opt_toggle( 'aero_css_mode', __( 'Remove unused CSS', 'aero' ), __( 'Each page gets only the CSS it uses, inlined where each stylesheet was — nothing render-blocking remains. Full stylesheets load on the first interaction for anything scripts add later. Typically the single biggest mobile win.', 'aero' ), array( 'value' => 'rucss', 'off' => 'off', 'badge' => __( 'Biggest impact', 'aero' ) ) );
			aero_opt_toggle( 'aero_combine_css', __( 'Minify CSS files', 'aero' ), __( 'Serves a minified copy of every stylesheet that is not already minified.', 'aero' ) );
			?>
			<details class="aero-adv">
				<summary><?php esc_html_e( 'Advanced CSS options', 'aero' ); ?></summary>
				<div class="aero-field-grid">
					<?php
					aero_opt_textarea( 'aero_rucss_safelist', __( 'Always keep (safelist)', 'aero' ), __( 'Class or id fragments to always keep, one per line — for elements a script shows before the first interaction.', 'aero' ), "my-popup\nheader-shrink" );
					aero_opt_textarea( 'aero_async_css_excludes', __( 'Leave these stylesheets alone', 'aero' ), __( 'URL fragments, one per line. Matching stylesheets load normally. Links can also opt out with data-aero-noasync.', 'aero' ), "/plugins/some-plugin/\ncustom.css" );
					?>
				</div>
				<?php aero_opt_textarea( 'aero_critical_css', __( 'Additional critical CSS', 'aero' ), __( 'Inlined at the top of every page. Rarely needed with Remove unused CSS on.', 'aero' ), '/* .hero { min-height: 80vh } */', 4 ); ?>
				<?php aero_opt_textarea( 'aero_exclude_minify_css', __( 'Do not minify', 'aero' ), __( 'Stylesheet URL fragments, one per line.', 'aero' ), 'fancy-slider', 3 ); ?>
			</details>
		<?php aero_opt_group_close(); ?>

		<!-- ═══ JavaScript ═══ -->
		<?php aero_opt_group_open( 'js', __( 'JavaScript', 'aero' ), __( 'Less main-thread work, faster first interaction', 'aero' ) ); ?>
			<?php
			aero_opt_toggle( 'aero_defer_js', __( 'Defer JavaScript', 'aero' ), __( 'Scripts download in parallel and run after the page is parsed, in their original order. Inline scripts that depend on deferred files are deferred with them, so nothing runs before its library.', 'aero' ) );
			aero_opt_toggle( 'aero_defer_jquery', __( 'Include jQuery', 'aero' ), __( 'Defers jQuery as well, removing ~35 KB of render-blocking script. Safe because dependent inline code keeps its order.', 'aero' ), array( 'requires' => 'aero_defer_js', 'sub' => true ) );
			$delay = aero_opt( 'aero_delay_js_mode' );
			?>
			<div class="aero-set-row aero-set-stack" data-key="aero_delay_js_mode">
				<div class="aero-set-text">
					<span class="aero-set-title"><?php esc_html_e( 'Delay JavaScript until interaction', 'aero' ); ?></span>
					<p class="aero-set-desc"><?php esc_html_e( 'Parked scripts load on the first tap, scroll, mouse move or key press, keeping them out of the initial load entirely.', 'aero' ); ?></p>
				</div>
				<div class="aero-seg" role="radiogroup" aria-label="<?php esc_attr_e( 'Delay JavaScript', 'aero' ); ?>">
					<?php
					$opts = array(
						'off'         => array( __( 'Off', 'aero' ), __( 'Load everything normally.', 'aero' ) ),
						'third_party' => array( __( 'Third-party only', 'aero' ), __( 'Analytics, ad pixels, chat widgets. Nothing on the page depends on them.', 'aero' ) ),
						'all'         => array( __( 'All scripts', 'aero' ), __( 'Maximum effect. Page events and the first click are replayed — check menus, sliders and forms afterwards.', 'aero' ) ),
					);
					foreach ( $opts as $val => $o ) :
						?>
						<label class="aero-seg-opt">
							<input type="radio" name="aero_delay_js_mode" value="<?php echo esc_attr( $val ); ?>" <?php checked( $delay, $val ); ?>>
							<span class="aero-seg-body"><span class="aero-seg-title"><?php echo esc_html( $o[0] ); ?><?php echo 'third_party' === $val ? ' <span class="aero-tag ok">' . esc_html__( 'Recommended', 'aero' ) . '</span>' : ''; ?></span><span class="aero-seg-desc"><?php echo esc_html( $o[1] ); ?></span></span>
						</label>
					<?php endforeach; ?>
				</div>
				<div class="aero-inline-field" data-show-when="aero_delay_js_mode!=off">
					<label class="aero-label" for="f-aero_delay_js_timeout"><?php esc_html_e( 'If nobody interacts', 'aero' ); ?></label>
					<select id="f-aero_delay_js_timeout" class="aero-input" name="aero_delay_js_timeout">
						<option value="0" <?php selected( aero_opt( 'aero_delay_js_timeout' ), '0' ); ?>><?php esc_html_e( 'Wait for interaction', 'aero' ); ?></option>
						<option value="5" <?php selected( aero_opt( 'aero_delay_js_timeout' ), '5' ); ?>><?php esc_html_e( 'Load after 5 seconds', 'aero' ); ?></option>
						<option value="10" <?php selected( aero_opt( 'aero_delay_js_timeout' ), '10' ); ?>><?php esc_html_e( 'Load after 10 seconds', 'aero' ); ?></option>
					</select>
					<span class="aero-hint"><?php esc_html_e( 'A timeout makes analytics count visitors who never interact.', 'aero' ); ?></span>
				</div>
			</div>
			<?php aero_opt_toggle( 'aero_combine_js', __( 'Minify JavaScript files', 'aero' ), __( 'Serves a minified copy of every script that is not already minified.', 'aero' ) ); ?>
			<details class="aero-adv">
				<summary><?php esc_html_e( 'Advanced JavaScript options', 'aero' ); ?></summary>
				<div class="aero-field-grid">
					<?php
					aero_opt_textarea( 'aero_delay_js_excludes', __( 'Never delay', 'aero' ), __( 'Matched against script URLs and inline code, one per line. Scripts can also opt out with data-aero-nodelay.', 'aero' ), "cookie-banner\ninstant-search" );
					aero_opt_textarea( 'aero_delay_js_includes', __( 'Also treat as third-party', 'aero' ), __( 'Extra script URL or code fragments to delay in Third-party mode.', 'aero' ), "widget.example.com\nmyTracker(" );
					aero_opt_textarea( 'aero_exclude_defer', __( 'Never defer', 'aero' ), __( 'Script URL or inline code fragments that must run immediately.', 'aero' ), 'critical-inline.js' );
					aero_opt_textarea( 'aero_exclude_minify_js', __( 'Do not minify', 'aero' ), __( 'Script URL fragments, one per line.', 'aero' ), 'maps-widget.js' );
					?>
				</div>
			</details>
		<?php aero_opt_group_close(); ?>

		<!-- ═══ Images & media ═══ -->
		<?php aero_opt_group_open( 'media', __( 'Images & media', 'aero' ), __( 'Faster Largest Contentful Paint, no layout shifts', 'aero' ) ); ?>
			<?php
			aero_opt_toggle( 'aero_preload_lcp', __( 'Optimize the main (LCP) image', 'aero' ), __( 'Finds the hero image per device — including page-builder background images — and fetches it first. Phones and desktops each get their own hero; no image is ever downloaded twice.', 'aero' ), array( 'badge' => __( 'Biggest impact', 'aero' ) ) );
			aero_opt_toggle( 'aero_lazy_images', __( 'Lazy-load images', 'aero' ), __( 'Images below the fold load as they approach the screen.', 'aero' ) );
			?>
			<div class="aero-set-row aero-set-sub" data-key="aero_lazy_skip" data-requires="aero_lazy_images">
				<div class="aero-set-text">
					<label class="aero-set-title" for="f-aero_lazy_skip"><?php esc_html_e( 'Load the first images immediately', 'aero' ); ?></label>
					<p class="aero-set-desc"><?php esc_html_e( 'How many images at the top of each page skip lazy-loading (logo, header, hero).', 'aero' ); ?></p>
				</div>
				<input type="number" min="0" max="20" class="aero-input aero-input-num" id="f-aero_lazy_skip" name="aero_lazy_skip" value="<?php echo esc_attr( aero_opt( 'aero_lazy_skip' ) ); ?>">
			</div>
			<?php
			aero_opt_toggle( 'aero_image_dimensions', __( 'Add missing image dimensions', 'aero' ), __( 'Fills in width and height from the file so the browser reserves space before images arrive.', 'aero' ) );
			$measured_n = function_exists( 'aero_measure_count' ) ? aero_measure_count() : 0;
			aero_opt_toggle( 'aero_measure', __( 'Learn each page from real visits', 'aero' ), __( 'The first phone and the first desktop visitor to each page measure, in their own browser, which image is the hero and what is visible without scrolling. Aero then fetches exactly those first and lazy-loads the rest. Runs once per page, after the page has loaded.', 'aero' ) . ' ' . sprintf( /* translators: %d: pages */ _n( '%d page measured so far.', '%d pages measured so far.', $measured_n, 'aero' ), $measured_n ), array( 'badge' => __( 'Recommended', 'aero' ) ) );
			aero_opt_toggle( 'aero_lazy_render', __( 'Skip rendering far-below sections', 'aero' ), __( 'Sections well below the fold on both phones and desktops are laid out only when scrolled near, with their measured height reserved. Cuts first-load rendering work on long pages. Sections with sticky or pinned elements are left alone.', 'aero' ), array( 'requires' => 'aero_measure' ) );
			aero_opt_toggle( 'aero_lazy_iframes', __( 'Lazy-load iframes', 'aero' ), __( 'Maps, embeds and widgets in iframes load when scrolled near.', 'aero' ) );
			aero_opt_toggle( 'aero_youtube_facade', __( 'Lightweight YouTube previews', 'aero' ), __( 'Shows the video thumbnail and loads the YouTube player only when clicked — saves ~1 MB of script per embed.', 'aero' ) );
			$io_on = function_exists( 'aero_io_is_enabled' ) && aero_io_is_enabled();
			?>
			<div class="aero-link-card">
				<span class="aero-dot <?php echo $io_on ? 'ok' : 'idle'; ?>"></span>
				<span><strong><?php esc_html_e( 'WebP & AVIF conversion', 'aero' ); ?></strong> — <?php echo $io_on ? esc_html__( 'on. Next-gen formats are served automatically, including for background images.', 'aero' ) : esc_html__( 'off. Converting images is the other half of a fast LCP.', 'aero' ); ?></span>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=aero-images' ) ); ?>"><?php echo $io_on ? esc_html__( 'Manage →', 'aero' ) : esc_html__( 'Turn on →', 'aero' ); ?></a>
			</div>
		<?php aero_opt_group_close(); ?>

		<!-- ═══ Fonts ═══ -->
		<?php aero_opt_group_open( 'fonts', __( 'Fonts', 'aero' ), __( 'Text shows immediately', 'aero' ), false ); ?>
			<?php
			aero_opt_toggle( 'aero_optimize_fonts', __( 'Optimize font loading', 'aero' ), __( 'Text renders right away in a fallback font while web fonts load (font-display: swap).', 'aero' ) );
			aero_opt_toggle( 'aero_fonts_local_google', __( 'Self-host Google Fonts', 'aero' ), __( 'Serves Google Fonts from this site — two third-party connections disappear from the critical path. Falls back automatically if a download fails.', 'aero' ), array( 'requires' => 'aero_optimize_fonts', 'sub' => true ) );
			aero_opt_toggle( 'aero_fonts_inline_css', __( 'Inline font CSS', 'aero' ), __( 'Embeds the @font-face rules in the page instead of a separate request.', 'aero' ), array( 'requires' => 'aero_optimize_fonts', 'sub' => true ) );
			aero_opt_toggle( 'aero_fonts_preload', __( 'Preload primary fonts', 'aero' ), __( 'Fetches the two main font files alongside the page.', 'aero' ), array( 'requires' => 'aero_optimize_fonts', 'sub' => true ) );
			aero_opt_toggle( 'aero_fonts_preconnect', __( 'Preconnect to font providers', 'aero' ), __( 'Only for providers a page actually uses (e.g. Adobe Fonts).', 'aero' ), array( 'requires' => 'aero_optimize_fonts', 'sub' => true ) );
			aero_opt_toggle( 'aero_fonts_disable_google', __( 'Remove Google Fonts entirely', 'aero' ), __( 'For sites that load fonts another way. Text falls back to the theme\'s next font.', 'aero' ), array( 'badge' => __( 'Changes design', 'aero' ), 'badge_class' => 'warn' ) );
			$fstats = function_exists( 'aero_fonts_cache_stats' ) ? aero_fonts_cache_stats() : null;
			if ( $fstats ) :
				?>
				<p class="aero-hint aero-set-foot">
					<?php
					echo $fstats['sheets'] > 0
						/* translators: 1: stylesheets, 2: files, 3: size */
						? esc_html( sprintf( __( 'Local font cache: %1$d stylesheet(s), %2$d file(s), %3$s.', 'aero' ), (int) $fstats['sheets'], (int) $fstats['files'], aero_format_bytes( $fstats['bytes'] ) ) )
						: esc_html__( 'Local font cache is empty — it fills on the first visit to a page that uses Google Fonts.', 'aero' );
					?>
				</p>
			<?php endif; ?>
		<?php aero_opt_group_close(); ?>

		<!-- ═══ HTML & WordPress ═══ -->
		<?php aero_opt_group_open( 'wp', __( 'HTML & WordPress cleanup', 'aero' ), __( 'Leaner pages, fewer requests', 'aero' ), false ); ?>
			<?php aero_opt_toggle( 'aero_compress_html', __( 'Minify HTML', 'aero' ), __( 'Removes comments and whitespace between block elements. Spacing inside text is never touched.', 'aero' ) ); ?>
			<?php if ( ! empty( $bloat ) ) : ?>
				<?php
				$brow = function ( $key, $title, $desc, $badge = '' ) use ( $bloat ) {
					?>
					<div class="aero-set-row" data-key="aero_bloat[<?php echo esc_attr( $key ); ?>]">
						<div class="aero-set-text">
							<label class="aero-set-title" for="f-bloat-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $title ); ?><?php echo $badge ? ' <span class="aero-tag warn">' . esc_html( $badge ) . '</span>' : ''; ?></label>
							<p class="aero-set-desc"><?php echo esc_html( $desc ); ?></p>
						</div>
						<span class="aero-switch"><input type="checkbox" role="switch" id="f-bloat-<?php echo esc_attr( $key ); ?>" name="aero_bloat[<?php echo esc_attr( $key ); ?>]" <?php checked( $bloat[ $key ], 'on' ); ?>><span class="aero-switch-track" aria-hidden="true"></span></span>
					</div>
					<?php
				};
				$brow( 'emojis', __( 'Remove emoji scripts', 'aero' ), __( 'Browsers render emoji natively; the WordPress polyfill is ~15 KB of unused code.', 'aero' ) );
				$brow( 'head_cleanup', __( 'Clean up <head>', 'aero' ), __( 'Removes RSD, Windows Live Writer, shortlink and generator tags.', 'aero' ) );
				$brow( 'embeds', __( 'Disable WordPress embeds', 'aero' ), __( 'Removes wp-embed.js. Keep on if other sites embed your posts.', 'aero' ), __( 'Review', 'aero' ) );
				$brow( 'jquery_migrate', __( 'Remove jQuery Migrate', 'aero' ), __( 'Only very old jQuery code needs it.', 'aero' ), __( 'Review', 'aero' ) );
				$brow( 'dashicons', __( 'Remove Dashicons for visitors', 'aero' ), __( 'Some themes use them on the front end.', 'aero' ), __( 'Review', 'aero' ) );
				$brow( 'xmlrpc', __( 'Disable XML-RPC', 'aero' ), __( 'Jetpack and the WordPress mobile apps still use it.', 'aero' ), __( 'Review', 'aero' ) );
				?>
				<div class="aero-field-grid aero-field-grid-3" style="margin-top:14px;">
					<div class="aero-field">
						<label class="aero-label" for="aero_bloat_heartbeat"><?php esc_html_e( 'Heartbeat', 'aero' ); ?></label>
						<select id="aero_bloat_heartbeat" class="aero-input" name="aero_bloat[heartbeat]">
							<option value="default" <?php selected( $bloat['heartbeat'], 'default' ); ?>><?php esc_html_e( 'WordPress default', 'aero' ); ?></option>
							<option value="frontend" <?php selected( $bloat['heartbeat'], 'frontend' ); ?>><?php esc_html_e( 'Off on the front end', 'aero' ); ?></option>
							<option value="disable" <?php selected( $bloat['heartbeat'], 'disable' ); ?>><?php esc_html_e( 'Off everywhere', 'aero' ); ?></option>
						</select>
					</div>
					<div class="aero-field">
						<label class="aero-label" for="aero_bloat_autosave"><?php esc_html_e( 'Autosave every', 'aero' ); ?></label>
						<select id="aero_bloat_autosave" class="aero-input" name="aero_bloat[autosave]">
							<option value="60" <?php selected( $bloat['autosave'], '60' ); ?>><?php esc_html_e( '1 minute (default)', 'aero' ); ?></option>
							<option value="120" <?php selected( $bloat['autosave'], '120' ); ?>><?php esc_html_e( '2 minutes', 'aero' ); ?></option>
							<option value="300" <?php selected( $bloat['autosave'], '300' ); ?>><?php esc_html_e( '5 minutes', 'aero' ); ?></option>
						</select>
					</div>
					<div class="aero-field">
						<label class="aero-label" for="aero_bloat_revisions"><?php esc_html_e( 'Keep revisions', 'aero' ); ?></label>
						<input type="number" min="0" id="aero_bloat_revisions" class="aero-input" name="aero_bloat[revisions]" value="<?php echo esc_attr( $bloat['revisions'] ); ?>" placeholder="<?php esc_attr_e( 'Unlimited', 'aero' ); ?>">
					</div>
				</div>
			<?php endif; ?>
		<?php aero_opt_group_close(); ?>

		<!-- ═══ Custom CSS ═══ -->
		<?php aero_opt_group_open( 'custom', __( 'Custom CSS', 'aero' ), __( 'Site-wide overrides', 'aero' ), false ); ?>
			<div class="aero-field">
				<label class="aero-label" for="aero_custom_css_normal"><?php esc_html_e( 'Site-wide custom CSS', 'aero' ); ?></label>
				<textarea name="aero_custom_css_normal" id="aero_custom_css_normal" class="aero-input aero-code-textarea" rows="6" placeholder="/* .problem-element { display: none !important; } */"><?php echo esc_textarea( get_option( 'aero_custom_css_normal', '' ) ); ?></textarea>
				<p class="aero-hint"><?php esc_html_e( 'Added to every page for regular visitors. Guest Mode CSS lives on the Experimental screen.', 'aero' ); ?></p>
			</div>
		<?php aero_opt_group_close(); ?>

		<div class="aero-savebar" id="aero-savebar">
			<span class="aero-savebar-state" id="aero-savebar-state" aria-live="polite"><?php esc_html_e( 'All changes saved', 'aero' ); ?></span>
			<span class="aero-savebar-note"><?php esc_html_e( 'Saving clears page caches and rebuilds them in the background.', 'aero' ); ?></span>
			<button type="submit" name="aero_clear_minified" class="aero-btn aero-btn-ghost" formnovalidate><?php esc_html_e( 'Clear file cache', 'aero' ); ?></button>
			<button type="submit" name="submit" class="aero-btn aero-btn-primary" id="aero-save-btn"><?php esc_html_e( 'Save changes', 'aero' ); ?></button>
		</div>
	</form>

	<script>
	(function(){
		var form = document.getElementById('aero-opt-form');
		if (!form) return;
		var PRESETS = <?php echo wp_json_encode( $map ); ?>;
		var dirty = false;
		var state = document.getElementById('aero-savebar-state');
		var bar = document.getElementById('aero-savebar');
		var customTag = document.getElementById('aero-level-custom');

		function field(key){ return form.querySelectorAll('[name="' + key + '"]'); }
		function valueOf(key){
			var els = [].slice.call(field(key)); if (!els.length) return null;
			var radio = els.filter(function(e){ return e.type === 'radio'; });
			if (radio.length) { var r = radio.filter(function(e){ return e.checked; })[0]; return r ? r.value : null; }
			var cb = els.filter(function(e){ return e.type === 'checkbox'; })[0];
			if (cb) {
				if (cb.checked) return cb.value === 'on' ? 'on' : cb.value;
				var hid = els.filter(function(e){ return e.type === 'hidden'; })[0];
				return hid ? hid.value : 'off';
			}
			return els[0].value;
		}
		function setValue(key, val){
			field(key).forEach(function(el){
				if (el.type === 'checkbox') el.checked = (el.value === 'on' ? val === 'on' : el.value === val);
				else if (el.type === 'radio') el.checked = (el.value === val);
				else if (el.type !== 'hidden') el.value = val;
			});
		}
		function matchPreset(){
			for (var p in PRESETS) {
				var ok = true;
				for (var k in PRESETS[p]) { if (valueOf(k) !== PRESETS[p][k]) { ok = false; break; } }
				if (ok) return p;
			}
			return 'custom';
		}
		function paintPreset(){
			var cur = matchPreset();
			form.querySelectorAll('.aero-preset').forEach(function(b){
				var on = b.getAttribute('data-preset') === cur;
				b.classList.toggle('is-active', on);
				b.setAttribute('aria-checked', on ? 'true' : 'false');
			});
			customTag.hidden = cur !== 'custom';
		}
		function paintDeps(){
			form.querySelectorAll('[data-requires]').forEach(function(row){
				var on = valueOf(row.getAttribute('data-requires')) === 'on';
				row.classList.toggle('is-disabled', !on);
				row.setAttribute('aria-disabled', on ? 'false' : 'true');
				row.querySelectorAll('input,select,textarea').forEach(function(el){ el.tabIndex = on ? 0 : -1; });
			});
			form.querySelectorAll('[data-show-when]').forEach(function(el){
				var r = el.getAttribute('data-show-when').split('!=');
				el.hidden = valueOf(r[0]) === r[1];
			});
			form.querySelectorAll('.aero-group').forEach(function(g){
				var t = g.querySelectorAll('.aero-set-row:not(.aero-set-sub) .aero-switch input[type=checkbox]');
				var n = 0; t.forEach(function(c){ if (c.checked) n++; });
				var c = g.querySelector('[data-count]');
				if (c && t.length) c.textContent = n + ' / ' + t.length + ' on';
			});
		}
		function markDirty(){
			dirty = true;
			bar.classList.add('is-dirty');
			state.textContent = <?php echo wp_json_encode( __( 'Unsaved changes', 'aero' ) ); ?>;
		}
		form.addEventListener('change', function(){ paintDeps(); paintPreset(); markDirty(); });
		form.addEventListener('input', function(e){ if (e.target.tagName === 'TEXTAREA' || e.target.type === 'number') markDirty(); });
		form.querySelectorAll('.aero-preset').forEach(function(btn){
			btn.addEventListener('click', function(){
				var p = PRESETS[btn.getAttribute('data-preset')];
				for (var k in p) {
					if (valueOf(k) !== p[k]) {
						setValue(k, p[k]);
						var row = form.querySelector('[data-key="' + k + '"]');
						if (row) { row.classList.remove('is-flash'); void row.offsetWidth; row.classList.add('is-flash'); }
					}
				}
				paintDeps(); paintPreset(); markDirty();
			});
		});
		form.querySelectorAll('.aero-group-head').forEach(function(h){
			h.addEventListener('click', function(){
				var g = h.closest('.aero-group'), open = g.getAttribute('data-open') !== '1';
				g.setAttribute('data-open', open ? '1' : '0');
				h.setAttribute('aria-expanded', open ? 'true' : 'false');
			});
		});
		form.addEventListener('submit', function(){ dirty = false; });
		window.addEventListener('beforeunload', function(e){ if (dirty) { e.preventDefault(); e.returnValue = ''; } });
		paintDeps(); paintPreset();
	})();
	</script>
	<?php
}
