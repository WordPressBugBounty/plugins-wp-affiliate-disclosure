<?php
declare(strict_types=1);
namespace WPADC\Editor;

defined( 'ABSPATH' ) || exit;

/**
 * Plain-text excerpts of disclosure HTML for the editor (fix 04.1, 04.8).
 */
final class TextPreview {

    /**
     * Strip tags first, then decode entities, collapse whitespace and cut to
     * `$max` characters (plus an ellipsis when cut). Stripping before
     * truncating keeps markup from eating the budget or leaving half a tag.
     *
     * @param string $html Disclosure text or HTML.
     * @param int    $max  Maximum characters before the ellipsis.
     * @return string Plain text (not HTML-escaped; JSON consumers escape on output).
     */
    public static function excerpt( string $html, int $max = 120 ): string {
        $text = wp_strip_all_tags( $html );
        $text = wp_specialchars_decode( $text, ENT_QUOTES );
        $text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $collapsed = preg_replace( '/[\s\x{00A0}]+/u', ' ', $text );
        $text      = trim( null === $collapsed ? $text : $collapsed );

        if ( $max > 0 && mb_strlen( $text ) > $max ) {
            $text = rtrim( mb_substr( $text, 0, $max ) ) . '…';
        }
        return $text;
    }
}
