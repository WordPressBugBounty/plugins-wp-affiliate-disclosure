<?php
/**
 * The 2.0 admin app: menu, page roots, assets, boot data and redirects.
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\Admin;

defined( 'ABSPATH' ) || exit;

use WPADC\API\InfoController;
use WPADC\API\NoticesController;
use WPADC\API\OptinController;
use WPADC\API\SettingsController;
use WPADC\Disclosure\AccessibleView;
use WPADC\Disclosure\Markup;
use WPADC\Styling\CssGenerator;
use WPADC\Styling\Presets;
use WPADC\Templates\TemplateLibrary;

/**
 * One top-level menu, four submenu pages and one React root per page
 * (APP-1, APP-2, APP-3, APP-7, APP-8).
 *
 * Only registered at or above the WordPress floor (see Plugin). Below the
 * floor FloorPage owns the menu.
 *
 * Every screen is the app's own: each prints the root and nothing else.
 */
final class App {

	const SLUG_RULES = 'wpadc-builder';
	const SLUG_STYLE = 'wpadc-style';
	const SLUG_TOOLS = 'wpadc-tools';
	const SLUG_HELP  = 'wpadc-help';

	/**
	 * Legacy start wizard page slug, redirected to the rules screen (APP-3).
	 */
	const SLUG_LEGACY_WIZARD = 'wpadc-start-wizard';

	/**
	 * Script and style handle.
	 */
	const HANDLE = 'wpadc-admin';

	/**
	 * Page hook suffix (from add_menu_page / add_submenu_page) => screen.
	 * Hook names depend on the parent menu title, so they are never hard-coded.
	 *
	 * @var array<string,string>
	 */
	private $hooks = array();

	/**
	 * Hook the menu, the enqueue and the redirect.
	 *
	 * Priority 15 on `admin_menu` runs before Freemius adds Account and Upgrade.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_pages' ), 15 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_init', array( $this, 'maybe_redirect' ) );
		// WordPress denies an unregistered page before admin_init runs; catch it there too.
		add_action( 'admin_page_access_denied', array( $this, 'maybe_redirect' ) );
	}

	/**
	 * Screen slug => page slug, in submenu order.
	 *
	 * @return array<string,string>
	 */
	public static function pages(): array {
		return array(
			'rules' => self::SLUG_RULES,
			'style' => self::SLUG_STYLE,
			'tools' => self::SLUG_TOOLS,
			'help'  => self::SLUG_HELP,
		);
	}

	/**
	 * Add the top-level menu and the four submenu pages, in order. The first
	 * submenu uses the top-level slug, so "Disclosure rules" replaces the
	 * automatic copy of the plugin name (L-2). No "Getting Started" item.
	 */
	public function add_pages(): void {
		$this->hooks = array();

		$menu_title = __( 'WP Affiliate Disclosure', 'wp-affiliate-disclosure' );
		$callback   = array( $this, 'render_page' );

		$hook = add_menu_page(
			$menu_title,
			$menu_title,
			'manage_options',
			self::SLUG_RULES,
			$callback,
			'dashicons-format-aside'
		);
		if ( $hook ) {
			$this->hooks[ $hook ] = 'rules';
		}

		$submenus = array(
			array( 'rules', __( 'Disclosure rules', 'wp-affiliate-disclosure' ), self::SLUG_RULES ),
			array( 'style', __( 'Style', 'wp-affiliate-disclosure' ), self::SLUG_STYLE ),
			array( 'tools', __( 'Tools', 'wp-affiliate-disclosure' ), self::SLUG_TOOLS ),
			array( 'help', __( 'Help', 'wp-affiliate-disclosure' ), self::SLUG_HELP ),
		);
		foreach ( $submenus as $row ) {
			$hook = add_submenu_page( self::SLUG_RULES, $row[1], $row[1], 'manage_options', $row[2], $callback );
			if ( $hook ) {
				$this->hooks[ $hook ] = $row[0];
			}
		}
	}

	/**
	 * The screen the current request asks for, '' when it is not a plugin page.
	 */
	private function requested_screen(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reads the page slug only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$map  = array_flip( self::pages() );
		return isset( $map[ $page ] ) ? $map[ $page ] : '';
	}

	/**
	 * Print the app root (APP-2) and the no-JavaScript line (APP-7).
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'wp-affiliate-disclosure' ), 403 );
		}

		$screen = $this->requested_screen();
		if ( '' === $screen ) {
			$screen = 'rules';
		}

		// The header marker tells core's admin JS where notices from core and other plugins go: above the app,
		// not after the first heading it finds, which is the page title inside the app (APP-10, APP-38).
		echo '<div class="wrap"><hr class="wp-header-end"><div id="wpadc-app" class="wpadc-app" data-screen="' . esc_attr( $screen ) . '">';

		echo '</div>';
		echo '<noscript><p>' . esc_html__( 'WP Affiliate Disclosure needs JavaScript to manage rules. Your disclosures still show on the site.', 'wp-affiliate-disclosure' ) . '</p></noscript>';
		echo '</div>';
	}

	/**
	 * Enqueue the app on the plugin's own page hooks only (APP-2, DS-4).
	 *
	 * @param string $hook Admin page hook suffix.
	 */
	public function enqueue( $hook ): void {
		$hook = (string) $hook;
		if ( ! isset( $this->hooks[ $hook ] ) ) {
			return;
		}
		$screen = $this->hooks[ $hook ];

		$asset_file = WPADC_PATH . 'build/admin/index.asset.php';
		if ( ! file_exists( $asset_file ) ) {
			// Source checkout without a build: the page prints its root and the noscript line only.
			return;
		}
		$asset = require $asset_file;
		$deps  = isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
		$ver   = isset( $asset['version'] ) ? $asset['version'] : WPADC_VERSION;

		wp_enqueue_script( self::HANDLE, WPADC_URL . 'build/admin/index.js', $deps, $ver, true );
		wp_set_script_translations( self::HANDLE, 'wp-affiliate-disclosure', WPADC_PATH . 'lang' );

		// Boot data runs before the bundle. HEX_TAG and HEX_AMP keep a "</script>" in a rule or CSS string inert.
		wp_add_inline_script(
			self::HANDLE,
			'window.wpadcBoot = ' . wp_json_encode( $this->boot_data( $screen ), JSON_HEX_TAG | JSON_HEX_AMP ) . ';',
			'before'
		);

		wp_enqueue_style( self::HANDLE, WPADC_URL . 'build/admin/index.css', array( 'wp-components' ), $ver );
		wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
	}

	/**
	 * Redirect the legacy wizard page to the rules screen (APP-3), before
	 * WordPress denies the unknown page.
	 */
	public function maybe_redirect(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reads the page slug only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( self::SLUG_LEGACY_WIZARD !== $page ) {
			return;
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG_RULES ), 302 );
		exit;
	}

	/**
	 * What the bundle needs before its first request (boot.js reads it).
	 *
	 * @param string $screen rules|style|tools|help.
	 * @return array
	 */
	public function boot_data( string $screen ): array {
		$info = new InfoController();

		$templates = array();
		foreach ( TemplateLibrary::get_all() as $id => $template ) {
			$templates[ $id ] = array(
				'id'         => (string) $id,
				'name'       => (string) $template['name'],
				'short_text' => (string) $template['short_text'],
				'long_text'  => (string) $template['long_text'],
			);
		}

		$urls = array();
		foreach ( self::pages() as $key => $slug ) {
			$urls[ $key ] = admin_url( 'admin.php?page=' . $slug );
		}
		$urls['posts']      = admin_url( 'edit.php' );
		$urls['appearance'] = admin_url( 'themes.php' );
		$urls['pricing']    = $info->upgrade_url();

		// The user's dismissed notice IDs (ENG-25); an unknown or malformed entry never reaches the page.
		$dismissed = get_user_meta( get_current_user_id(), NoticesController::META_KEY, true );
		$dismissed = is_array( $dismissed )
			? array_values( array_filter( $dismissed, array( $this, 'is_notice_id' ) ) )
			: array();

		return array(
			'screen'            => $screen,
			'urls'              => $urls,
			'limits'            => $info->limits(),
			// Help guides (HLP-2): base URL of the annotated screenshots, `<id>.webp` each.
			'helpImagesUrl'     => esc_url_raw( WPADC_URL . 'assets/images/help/' ),
			'siteName'          => html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ),
			// WordPress's own pattern, so the app can rewrite document.title as core does.
			// phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- Core string, translated by core.
			'titlePattern'      => html_entity_decode( __( '%1$s &lsaquo; %2$s &#8212; WordPress' ), ENT_QUOTES, 'UTF-8' ),
			'canManage'         => current_user_can( 'manage_options' ),
			'accessibleMarkup'  => ( new SettingsController() )->accessible_markup(),
			'templates'         => $templates,
			// Preset rules for in-app previews (no front-end stylesheet request, TC-041).
			'presetCss'         => ( new CssGenerator() )->preview_css(),
			// Style screen (APP-74): one specimen per site-style preset in the current markup, and the colours it prints.
			'stylePresets'      => $this->style_presets(),
			// Style screen (FE-17): what each preset prints in both markups, from the real views, for the Markup section's code sample.
			'markupSamples'     => $this->markup_samples(),
			// APP-36: the prompt is due while the site is not registered and it was not dismissed (a Live rule is checked by the screen).
			'optin_due'         => ( new OptinController() )->is_due(),
			// APP-79: how many published rules the upgrade set to Draft; 0 once the notice was dismissed.
			'upgrade_unranked'  => max( 0, (int) get_option( NoticesController::OPT_UNRANKED, 0 ) ),
			'dismissed_notices' => $dismissed,
		);
	}

	/**
	 * The Style screen's specimens (APP-74), in tile order: one per site-style
	 * preset, made by the front-end view in the site's current markup so they
	 * match what readers see. `tokens` are the colours the preset prints in
	 * that markup (what the contrast check reads, APP-75, FE-16); `match`
	 * prints its class and leaves every visual to the theme, so it has none.
	 *
	 * The specimens follow the site's markup (FE-19): Markup::render_statement()
	 * picks the 1.5 view or the accessible view, as the front end does.
	 *
	 * @return array<int,array{id:string,slug:string,html:string,tokens:array}>
	 */
	private function style_presets(): array {
		$text       = $this->sample_text();
		$all        = Presets::get_all();
		$accessible = Markup::is_accessible();
		$tokens_a   = Presets::accessible_tokens();

		$out = array();
		foreach ( Presets::UI_TO_SLUG as $id => $slug ) {
			$html = Markup::render_statement(
				array(
					'disclosure_statement' => $text,
					'selected'             => 'before-content',
					'style_class'          => Presets::legacy_class( $slug ),
					// A specimen is the site style: the accessible markup marks it
					// `wpadc-style-site`, so the site colours reach it (FE-10).
					'style_source'         => 'site',
				)
			);

			$tokens = array();
			if ( $accessible && isset( $tokens_a[ $id ] ) && 'match' !== $id ) {
				// The accessible markup prints these as --wpadc-* tokens (FE-9): `ink` is the text colour, `line` the border.
				$tokens = array(
					'bg'       => (string) $tokens_a[ $id ]['bg'],
					'text'     => (string) $tokens_a[ $id ]['ink'],
					'link'     => (string) $tokens_a[ $id ]['link'],
					'border'   => (string) $tokens_a[ $id ]['line'],
					'boundary' => (string) $tokens_a[ $id ]['boundary'],
				);
			} elseif ( ! $accessible && isset( $all[ $slug ] ) ) {
				// The 1.5 markup: fixed preset colours; links are the theme's, so there is no link colour.
				$preset   = $all[ $slug ];
				$bg       = (string) $preset['bg_color'];
				$boundary = 'line';
				if ( 'none' === $preset['border_style'] ) {
					$boundary = '' !== $bg && 'transparent' !== $bg ? 'fill' : 'none';
				}
				$tokens = array(
					'bg'       => $bg,
					'text'     => (string) $preset['text_color'],
					'link'     => '',
					'border'   => (string) $preset['border_color'],
					'boundary' => $boundary,
				);
			}

			$out[] = array(
				'id'     => (string) $id,
				'slug'   => (string) $slug,
				'html'   => wp_kses_post( trim( (string) $html ) ),
				'tokens' => $tokens,
			);
		}
		return $out;
	}

	/**
	 * What one disclosure prints in each markup, for the Markup section's code
	 * sample (FE-17): per preset (`soft`, `outline`, `banner`, `inline`,
	 * `match`, and `none` for No style), the 2.0 form (FE-2) and the 1.5 form,
	 * made by the two views themselves so the sample cannot drift.
	 *
	 * The 1.5 view prints `id="wpadc-wrapper"` on the first wrapper of a
	 * request only. The sample shows the first disclosure of a page, so the id
	 * is added when this request has already printed it (on the specimens).
	 * The sample is a disclosure that follows the site style, so the 2.0 form
	 * carries `wpadc-style-site`.
	 *
	 * @return array<string,array{accessible:string,legacy:string}>
	 */
	private function markup_samples(): array {
		$text    = $this->sample_text();
		$classes = array( 'none' => '' );
		foreach ( Presets::UI_TO_SLUG as $id => $slug ) {
			$classes[ $id ] = Presets::legacy_class( $slug );
		}

		$legacy_view = new \WPADC_Disclosure_Statement_View();
		$out         = array();
		foreach ( $classes as $id => $class ) {
			$rule   = array(
				'disclosure_statement' => $text,
				'selected'             => 'before-content',
				'style_class'          => $class,
				'style_source'         => 'site',
			);
			$legacy = trim( (string) $legacy_view->render_statement( $rule ) );
			if ( '' !== $legacy && false === strpos( $legacy, ' id="wpadc-wrapper"' ) ) {
				$legacy = preg_replace( '/^<div/', '<div id="wpadc-wrapper"', $legacy, 1 );
			}
			$out[ (string) $id ] = array(
				'accessible' => trim( AccessibleView::automatic( $rule ) ),
				'legacy'     => (string) $legacy,
			);
		}
		return $out;
	}

	/**
	 * The text of the specimens and code samples: the FTC template.
	 *
	 * @return string
	 */
	private function sample_text(): string {
		$templates = TemplateLibrary::get_all();
		return isset( $templates['ftc']['short_text'] ) ? (string) $templates['ftc']['short_text'] : '';
	}

	/**
	 * Whether a stored dismissal is a known notice ID (API-16).
	 *
	 * @param mixed $id Stored value.
	 * @return bool
	 */
	public function is_notice_id( $id ): bool {
		return is_string( $id ) && 1 === preg_match( NoticesController::ID_PATTERN, $id );
	}
}
