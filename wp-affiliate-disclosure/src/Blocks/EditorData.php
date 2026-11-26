<?php
declare(strict_types=1);
namespace WPADC\Blocks;

use WPADC\Styling\Presets;
use WPADC\Templates\TemplateLibrary;

/**
 * Data the block editor script reads from `window.wpAdcBlock` (fix 04.2), so
 * preset and template lists live in PHP only.
 */
final class EditorData {

    /**
     * @return array{presets: array<int, array{value:string,label:string}>, templates: array<string, array{name:string,short:string,long:string}>}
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

        return [
            'presets'   => $presets,
            'templates' => $templates,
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
