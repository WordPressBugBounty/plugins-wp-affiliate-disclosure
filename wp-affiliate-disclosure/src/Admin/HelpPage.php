<?php
/**
 * Admin help enhancements.
 *
 * @package WP_Affiliate_Disclosure
 */

declare(strict_types=1);

namespace WPADC\Admin;

defined( 'ABSPATH' ) || exit;

use WP_Screen;

/**
 * Contextual help (HLP-14): the WordPress "Help" tab at the top of each plugin
 * screen holds one tab with two sentences and a link to the matching guide;
 * Disclosure rules also has a "Troubleshooting" tab that links to the checker.
 */
final class HelpPage {

	/**
	 * Register help tabs for plugin screens.
	 */
	public function register_contextual_help(): void {
		$screen = get_current_screen();

		if ( ! $screen instanceof WP_Screen || false === strpos( (string) $screen->id, 'wpadc' ) ) {
			return;
		}

		$key = $this->screen_key( (string) $screen->id );
		if ( '' === $key ) {
			return;
		}
		$info = $this->screens()[ $key ];

		$screen->add_help_tab(
			array(
				'id'      => 'wpadc-help-' . $key,
				'title'   => $info['title'],
				'content' => '<p>' . esc_html( $info['text'] ) . '</p>'
					. '<p><a href="' . esc_url( self::help_url( 'guides', $info['guide'] ) ) . '">' . esc_html( $info['link'] ) . '</a></p>',
			)
		);

		if ( 'rules' === $key ) {
			$screen->add_help_tab(
				array(
					'id'      => 'wpadc-troubleshooting',
					'title'   => __( 'Troubleshooting', 'wp-affiliate-disclosure' ),
					'content' => '<p>' . esc_html__( "If a disclosure doesn't show on a post, the checker lists every reason and a link to fix each one. Pick the post and it shows what the plugin checked.", 'wp-affiliate-disclosure' ) . '</p>'
						. '<p><a href="' . esc_url( self::help_url( 'checker' ) ) . '">' . esc_html__( "Open the checker: Why isn't it showing?", 'wp-affiliate-disclosure' ) . '</a></p>',
				)
			);
		}

		$screen->set_help_sidebar(
			'<p><strong>' . esc_html__( 'WP Affiliate Disclosure', 'wp-affiliate-disclosure' ) . '</strong></p>' .
			'<p><a href="' . esc_url( self::help_url( 'faq' ) ) . '">' . esc_html__( 'Open the FAQ', 'wp-affiliate-disclosure' ) . '</a></p>'
		);
	}

	/**
	 * The Help screen URL for a tab, with an optional guide to open.
	 *
	 * @param string $tab   guides|checker|faq|new.
	 * @param string $guide Guide ID (the `guide` query argument), '' for none.
	 * @return string
	 */
	public static function help_url( string $tab, string $guide = '' ): string {
		$args = array(
			'page' => App::SLUG_HELP,
			'tab'  => $tab,
		);
		if ( '' !== $guide ) {
			$args['guide'] = $guide;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * The plugin screen a screen ID belongs to: rules, style, tools, help or ''.
	 *
	 * @param string $screen_id WP_Screen ID.
	 * @return string
	 */
	private function screen_key( string $screen_id ): string {
		$slugs = array_flip( App::pages() );
		foreach ( $slugs as $slug => $key ) {
			if ( 'toplevel_page_' . $slug === $screen_id || '_page_' . $slug === substr( $screen_id, -strlen( '_page_' . $slug ) ) ) {
				return $key;
			}
		}
		return '';
	}

	/**
	 * Per screen: the tab title, two sentences, the guide to open and the link text.
	 *
	 * @return array<string,array{title:string,text:string,guide:string,link:string}>
	 */
	private function screens(): array {
		return array(
			'rules' => array(
				'title' => __( 'Disclosure rules', 'wp-affiliate-disclosure' ),
				'text'  => __( 'Disclosure rules decide which disclosure shows on which posts, and where. A new rule starts as a Draft and shows nowhere until you turn it on.', 'wp-affiliate-disclosure' ),
				'guide' => 'first',
				'link'  => __( 'Read the guide: Add your first disclosure', 'wp-affiliate-disclosure' ),
			),
			'style' => array(
				'title' => __( 'Style', 'wp-affiliate-disclosure' ),
				'text'  => __( 'Style sets how every disclosure looks on your site. The contrast check warns when the text is hard to read.', 'wp-affiliate-disclosure' ),
				'guide' => 'style',
				'link'  => __( 'Read the guide: Choose the look', 'wp-affiliate-disclosure' ),
			),
			'tools' => array(
				'title' => __( 'Tools', 'wp-affiliate-disclosure' ),
				'text'  => __( 'Tools copies your rules and style to another site. An import shows what it would change before anything changes, and Replace keeps a backup you can restore.', 'wp-affiliate-disclosure' ),
				'guide' => 'tools',
				'link'  => __( 'Read the guide: Copy your setup to another site', 'wp-affiliate-disclosure' ),
			),
			'help'  => array(
				'title' => __( 'Help', 'wp-affiliate-disclosure' ),
				'text'  => __( "Help has short guides, a checker that says why a disclosure does or doesn't show on a post, and answers to common questions. Start with the guide that matches what you want to do.", 'wp-affiliate-disclosure' ),
				'guide' => 'first',
				'link'  => __( 'Read the guide: Add your first disclosure', 'wp-affiliate-disclosure' ),
			),
		);
	}
}
