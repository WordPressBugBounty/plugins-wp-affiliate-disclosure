<?php
declare(strict_types=1);
namespace WPADC\Blocks;

defined( 'ABSPATH' ) || exit;

use WPADC\API\SettingsController;
use WPADC\Styling\Presets;
use WPADC\Styling\SiteStyle;
use WPADC\Styling\StyleResolver;
use WPADC\Templates\TemplateLibrary;

/**
 * Data the block editor script reads from `window.wpAdcBlock` (fix 04.2), so
 * preset and template lists live in PHP only.
 */
final class EditorData {

    /**
     * `siteStyle` is the site default style the canvas shows for a block with
     * `preset: ""` (`ui` is the option value, `slug` the stored slug that
     * becomes the `wpadc-preset-<slug>` class, '' for No style). `markup`
     * follows the site's markup setting (FE-1) and `label` is the visible
     * label of the accessible markup (FE-4).
     *
     * @return array{presets: array<int, array{value:string,label:string}>, templates: array<string, array{name:string,short:string,long:string}>, siteStyle: array{ui:string,slug:string}, markup: string, label: string}
     */
    public static function build(): array {
        $presets = [];
        foreach ( Presets::get_all() as $slug => $preset ) {
            $presets[] = [
                'value' => (string) $slug,
                'label' => (string) $preset['label'],
            ];
        }

        $templates = [];
        foreach ( TemplateLibrary::get_all() as $id => $template ) {
            $templates[ (string) $id ] = [
                'name'  => (string) $template['name'],
                'short' => TemplateLibrary::get_text( (string) $id, 'short' ),
                'long'  => TemplateLibrary::get_text( (string) $id, 'long' ),
            ];
        }

        $ui = (string) SiteStyle::get()['preset'];

        return [
            'presets'   => $presets,
            'templates' => $templates,
            'siteStyle' => [
                'ui'   => $ui,
                'slug' => (string) ( Presets::slug_for_ui( $ui ) ?? '' ),
            ],
            'markup'    => ( new SettingsController() )->accessible_markup() ? 'accessible' : 'legacy',
            'label'     => StyleResolver::default_label(),
        ];
    }

    /**
     * Preset options for the sidebar override select: the built-ins plus the
     * rule's custom style.
     *
     * @return array<int, array{value:string,label:string}>
     */
    public static function sidebar_presets(): array {
        $presets   = self::build()['presets'];
        $presets[] = [
            'value' => Presets::CUSTOM,
            'label' => __( "Custom (rule's custom style)", 'wp-affiliate-disclosure' ),
        ];
        return $presets;
    }
}
