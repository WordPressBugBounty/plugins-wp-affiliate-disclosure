<?php
declare(strict_types=1);
namespace WPADC\Disclosure;

defined( 'ABSPATH' ) || exit;

/**
 * Value object representing a matched disclosure rule.
 *
 * Treat as immutable; PHP 7.4 has no `readonly`. Instances are only created
 * complete through from_array() / from_post(); nothing may write to them.
 */
final class Rule {

    /**
     * Placement values a rule may store in `_wpadc_statement_position` (the
     * builder form, start-wizard step 4 and RulesController write these).
     * Single source of truth (fix 04.2 / 05.3); Schema, PostMeta and
     * RulesController read it.
     */
    const PLACEMENTS = [ 'before-content', 'after-content', 'after_p1', 'after_p2', 'after_p3', 'shortcode', 'widget' ];

    /**
     * Placements a per-post override may choose: every rule placement except
     * `widget`, which is not a position inside the post content.
     */
    const OVERRIDE_PLACEMENTS = [ 'before-content', 'after-content', 'after_p1', 'after_p2', 'after_p3', 'shortcode' ];

    /** Input-only spellings, mapped to the canonical (hyphen) form. */
    const PLACEMENT_ALIASES = [
        'before_content' => 'before-content',
        'after_content'  => 'after-content',
    ];

    /** Rule post statuses that count as rules (export, backup, Replace, rule post types; D11). */
    const STATUSES = [ 'publish', 'draft', 'pending', 'private' ];

    public int    $id;
    public string $name;
    public string $text;
    /** Raw `_wpadc_statement_position` CSV, for display. */
    public string $placement;
    /** @var string[] Trimmed, de-duplicated positions from $placement (may be empty). */
    public array  $positions;
    public string $preset;

    private function __construct(
        int    $id,
        string $name,
        string $text,
        string $placement,
        string $preset
    ) {
        $this->id        = $id;
        $this->name      = $name;
        $this->text      = $text;
        $this->placement = $placement;
        $this->positions = self::parse_positions( $placement );
        $this->preset    = $preset;
    }

    /**
     * Build from legacy rule array returned by WPADC_Disclosure_Statement_Model.
     *
     * @param array $data
     * @return self
     */
    public static function from_array( array $data ): self {
        $id = (int) ( $data['id'] ?? 0 );
        return new self(
            $id,
            (string) ( $data['post_title'] ?? get_post_field( 'post_title', $id, 'raw' ) ),
            (string) ( $data['disclosure_statement'] ?? '' ),
            (string) ( $data['statement_position'] ?? '' ),
            (string) ( $data['style_preset'] ?? '' )
        );
    }

    /**
     * Build from a WP_Post (fallback when legacy model unavailable).
     *
     * @param \WP_Post $post
     * @return self
     */
    public static function from_post( \WP_Post $post ): self {
        return new self(
            $post->ID,
            $post->post_title,
            (string) get_post_meta( $post->ID, '_wpadc_disclosure_statement', true ),
            (string) get_post_meta( $post->ID, '_wpadc_statement_position', true ),
            (string) get_post_meta( $post->ID, '_wpadc_style_preset', true )
        );
    }

    /**
     * Split a v1.4 position CSV ('before-content,after-content', ...) into its parts.
     * No default: an empty value gives an empty list (v1.4 renders nothing).
     *
     * @param string $raw
     * @return string[]
     */
    public static function parse_positions( string $raw ): array {
        $parts = array_filter(
            array_map( 'trim', explode( ',', $raw ) ),
            static function ( $part ) {
                return '' !== $part;
            }
        );
        return array_values( array_unique( $parts ) );
    }
}
