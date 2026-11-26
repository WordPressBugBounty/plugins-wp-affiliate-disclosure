<?php
declare(strict_types=1);
namespace WPADC\Disclosure;

use WPADC\Blocks\NoticeRenderer;

/**
 * Detects whether a post contains an affiliate-disclosure/notice block that
 * will actually render (fix 06.2, D10).
 *
 * Fail-safe: a block counts only when NoticeRenderer::will_render() says it
 * produces output (the same resolver the render callback uses), so an empty,
 * unknown-template or bound-to-a-missing-rule block never suppresses the
 * automatic disclosure. Reusable blocks (`core/block` refs, synced patterns)
 * count only when the referenced `wp_block` post is published and not
 * password-protected, mirroring core's render_block_core_block(). The walk
 * keeps a visited-ref set and stops at MAX_DEPTH, so cycles cannot recurse.
 *
 * Hidden blocks (WP 6.9+ "Hide" / WP 7.0 per-viewport visibility, stored as
 * `metadata.blockVisibility`) never count: a block whose blockVisibility is
 * anything but absent or `true` is skipped with all its inner blocks, so a
 * notice that is hidden, or inside a hidden container, does not suppress the
 * automatic disclosure (a viewport-hidden one may give a duplicate on the
 * viewports where it shows; never a missing disclosure).
 *
 * On a paginated post (`<!--nextpage-->`) detection reads only the page being
 * displayed (the `$pages` / `$page` globals setup_postdata() sets), and a
 * post that still needs its password counts as having no block (the content
 * is the password form). Results are cached per post and page.
 *
 * Known limit: blocks in FSE templates or template parts are not in
 * post_content, so the walk cannot see them. A notice block in a header
 * template part renders before the content and marks the post (see
 * track_render()), so the automatic disclosure is skipped; one in a footer
 * renders after `the_content`, so both may show (a duplicate, never a missing
 * disclosure). Use the `wpadc_post_has_disclosure_block` filter, the
 * per-post "Disable" toggle, or a shortcode-only rule to stop the duplicate.
 *
 * Caches are per-request only (no transients).
 */
final class State {

    /** Maximum nesting depth walked; counts innerBlocks levels and core/block hops. */
    const MAX_DEPTH = 10;

    const BLOCK_NAME = 'affiliate-disclosure/notice';

    /** @var array<string,bool> Per-request walk results keyed by "{post ID}:{page}" (page 0 = whole post). */
    private static array $cache = [];

    /** @var array<int,bool> Per-request cache of reusable-block (wp_block) results keyed by ref. */
    private static array $ref_cache = [];

    /**
     * Render-time marks: post ID => mark key => the rendered WP_Block (kept so
     * its object id cannot be reused while the mark exists) or true.
     *
     * @var array<int,array<string,mixed>>
     */
    private static array $marks = [];

    /**
     * Whether the given post contains an affiliate-disclosure/notice block
     * that will render. Handles nested containers (core/group, …) and reusable
     * blocks / synced patterns (core/block).
     *
     * A walk result, once computed, is authoritative for that post and page:
     * a notice rendered later in the request (e.g. inside a hidden container
     * of the content itself) cannot turn it into "present". Before the walk
     * runs, a notice already rendered visibly for the post (a header template
     * part) counts as present.
     *
     * @param int $post_id
     * @return bool
     */
    public static function post_has_disclosure_block( int $post_id ): bool {
        $post = get_post( $post_id );
        list( $content, $page ) = $post instanceof \WP_Post ? self::displayed_content( $post ) : array( '', 0 );
        $key = $post_id . ':' . $page;

        if ( isset( self::$cache[ $key ] ) ) {
            return self::$cache[ $key ];
        }
        if ( ! empty( self::$marks[ $post_id ] ) ) {
            return true;
        }

        $result = false;

        if ( '' !== $content && ! post_password_required( $post ) ) {
            // Cheap negative path: no notice block and no reusable block → no parse.
            if ( has_block( self::BLOCK_NAME, $content ) || has_block( 'core/block', $content ) ) {
                $seen   = array();
                $result = self::walk( parse_blocks( $content ), $seen, 0 );
            }
        }

        /**
         * Filters whether a post contains a disclosure block that replaces the
         * automatic disclosure.
         *
         * Escape hatch for what detection cannot see: blocks in FSE templates
         * or template parts. A notice block in a header template part already
         * suppresses the automatic disclosure (it renders first); one in a
         * footer template part renders after the content, so both may show.
         * Return true for the affected posts to stop that duplicate.
         *
         * @param bool $result  Whether a renderable notice block was found.
         * @param int  $post_id Post ID.
         */
        $result = (bool) apply_filters( 'wpadc_post_has_disclosure_block', $result, $post_id );

        self::$cache[ $key ] = $result;
        return $result;
    }

    /**
     * The content the_content() shows for a post, and its page number.
     *
     * Mirrors get_the_content(): when setup_postdata() has set up this post
     * as a multi-page post, only the current page is shown. Otherwise the
     * whole post_content (page 0).
     *
     * @param \WP_Post $post
     * @return array{0:string,1:int}
     */
    private static function displayed_content( \WP_Post $post ): array {
        $pages = $GLOBALS['pages'] ?? null;
        if ( ! empty( $GLOBALS['multipage'] )
            && (int) ( $GLOBALS['id'] ?? 0 ) === (int) $post->ID
            && is_array( $pages ) && array() !== $pages ) {
            $page = max( 1, (int) ( $GLOBALS['page'] ?? 1 ) );
            if ( $page > count( $pages ) ) {
                $page = count( $pages );
            }
            return array( (string) $pages[ $page - 1 ], $page );
        }
        return array( (string) $post->post_content, 0 );
    }

    /**
     * Whether a parsed block is hidden by block visibility: its
     * `metadata.blockVisibility` is set to anything but `true` (boolean
     * false = hidden everywhere, WP 6.9; an object = hidden on some
     * viewports, WP 7.0). Fail-safe: any such block counts as not shown.
     *
     * @param array $block Parsed block.
     * @return bool
     */
    public static function is_hidden( array $block ): bool {
        $metadata = $block['attrs']['metadata'] ?? null;
        if ( ! is_array( $metadata ) || ! array_key_exists( 'blockVisibility', $metadata ) ) {
            return false;
        }
        $visibility = $metadata['blockVisibility'];
        return null !== $visibility && true !== $visibility;
    }

    /**
     * Walk a block tree looking for a notice block that will render.
     *
     * @param array           $blocks Output of parse_blocks().
     * @param array<int,bool> $seen   Reusable-block refs already followed on this walk.
     * @param int             $depth  Current depth.
     * @return bool
     */
    private static function walk( array $blocks, array &$seen, int $depth ): bool {
        if ( $depth > self::MAX_DEPTH ) {
            return false; // Too deep: fail safe, the automatic disclosure runs.
        }

        foreach ( $blocks as $block ) {
            if ( ! is_array( $block ) || self::is_hidden( $block ) ) {
                continue; // A hidden block renders nothing, inner blocks included.
            }
            $name  = (string) ( $block['blockName'] ?? '' );
            $attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();

            if ( self::BLOCK_NAME === $name && NoticeRenderer::will_render( $attrs ) ) {
                return true;
            }

            if ( 'core/block' === $name ) {
                $ref = (int) ( $attrs['ref'] ?? 0 );
                if ( $ref > 0 && ! isset( $seen[ $ref ] ) ) {
                    $seen[ $ref ] = true;
                    if ( self::ref_has_block( $ref, $seen, $depth + 1 ) ) {
                        return true;
                    }
                }
            }

            if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] )
                && self::walk( $block['innerBlocks'], $seen, $depth + 1 ) ) {
                return true;
            }
        }
        return false;
    }
    /**
     * Whether a reusable block (wp_block post) contains a renderable notice
     * block. Mirrors core's render_block_core_block(): only published,
     * non-password-protected `wp_block` posts render.
     *
     * @param int             $ref   wp_block post ID.
     * @param array<int,bool> $seen  Refs already followed on this walk.
     * @param int             $depth Depth of the reusable block's own blocks.
     * @return bool
     */
    private static function ref_has_block( int $ref, array &$seen, int $depth ): bool {
        if ( isset( self::$ref_cache[ $ref ] ) ) {
            return self::$ref_cache[ $ref ];
        }

        $post = get_post( $ref );
        if ( ! $post
            || 'wp_block' !== $post->post_type
            || 'publish' !== $post->post_status
            || '' !== (string) $post->post_password ) {
            self::$ref_cache[ $ref ] = false;
            return false;
        }

        $result = self::walk( parse_blocks( (string) $post->post_content ), $seen, $depth );

        // Cache only results that cannot depend on this walk's path: a true
        // result always holds; a false one is cached only when computed from
        // the top of a walk (depth 1, no other refs seen yet), because deeper
        // results can be cut short by the depth limit or by refs visited on
        // the way here.
        if ( $result || ( 1 === $depth && 1 === count( $seen ) ) ) {
            self::$ref_cache[ $ref ] = $result;
        }

        return $result;
    }

    /**
     * Watch block rendering so a notice that ends up visible on the page marks
     * its post (fix 06.3). Called from NoticeRenderer::render(), i.e. before
     * core applies the `render_block` filters to that block; registers the
     * two late filters once (has_filter(), so a reset hook table re-adds them).
     *
     * The mark is taken from the block's final output, after every
     * `render_block` / `render_block_{name}` filter (core's block visibility
     * support, `wpadc_block_render`, third parties), and only when it is
     * non-empty and the block itself is not hidden. A container that ends up
     * hidden or empty revokes the marks of the notices rendered inside it.
     */
    public static function track_render(): void {
        $filters = array(
            array( 'render_block_' . self::BLOCK_NAME, 'on_notice_rendered' ),
            array( 'render_block', 'on_block_rendered' ),
        );
        foreach ( $filters as list( $hook, $method ) ) {
            if ( false === has_filter( $hook, array( self::class, $method ) ) ) {
                add_filter( $hook, array( self::class, $method ), PHP_INT_MAX, 3 );
            }
        }
    }

    /**
     * `render_block_affiliate-disclosure/notice` (last): mark the post when
     * the notice's final output shows something.
     *
     * Uses the block's `postId` context (query loops), else get_the_ID(): for
     * a block in a header template part on a singular view that is the
     * queried post, which is the intended target.
     *
     * @param mixed          $content      Final block HTML.
     * @param mixed          $parsed_block Parsed block.
     * @param \WP_Block|null $instance     Block instance.
     * @return mixed Unchanged $content.
     */
    public static function on_notice_rendered( $content, $parsed_block = array(), $instance = null ) {
        if ( ! is_string( $content ) || '' === trim( wp_strip_all_tags( $content ) )
            || ! is_array( $parsed_block ) || self::is_hidden( $parsed_block ) ) {
            return $content;
        }
        $post_id = 0;
        if ( $instance instanceof \WP_Block && isset( $instance->context['postId'] ) ) {
            $post_id = (int) $instance->context['postId'];
        }
        if ( $post_id <= 0 ) {
            $post_id = (int) get_the_ID();
        }
        if ( $post_id > 0 ) {
            if ( $instance instanceof \WP_Block ) {
                self::$marks[ $post_id ][ 'b' . spl_object_id( $instance ) ] = $instance;
            } else {
                self::$marks[ $post_id ]['manual'] = true;
            }
        }
        return $content;
    }

    /**
     * `render_block` (last): a block that is hidden (block visibility) or
     * whose final output is empty hides every notice rendered inside it, so
     * revoke their marks.
     *
     * @param mixed          $content      Final block HTML.
     * @param mixed          $parsed_block Parsed block.
     * @param \WP_Block|null $instance     Block instance.
     * @return mixed Unchanged $content.
     */
    public static function on_block_rendered( $content, $parsed_block = array(), $instance = null ) {
        if ( array() === self::$marks || ! $instance instanceof \WP_Block || ! is_array( $parsed_block ) ) {
            return $content;
        }
        if ( self::is_hidden( $parsed_block ) || ( is_string( $content ) && '' === trim( $content ) ) ) {
            self::revoke_marks_in( $instance->inner_blocks );
        }
        return $content;
    }

    /**
     * Remove the marks of the notice block instances in a rendered block tree.
     *
     * @param iterable $blocks WP_Block_List or array of WP_Block.
     */
    private static function revoke_marks_in( iterable $blocks ): void {
        foreach ( $blocks as $block ) {
            if ( ! $block instanceof \WP_Block ) {
                continue;
            }
            if ( self::BLOCK_NAME === $block->name ) {
                $key = 'b' . spl_object_id( $block );
                foreach ( self::$marks as $post_id => $marks ) {
                    if ( isset( $marks[ $key ] ) && $marks[ $key ] === $block ) {
                        unset( self::$marks[ $post_id ][ $key ] );
                        if ( array() === self::$marks[ $post_id ] ) {
                            unset( self::$marks[ $post_id ] );
                        }
                    }
                }
            }
            if ( ! empty( $block->inner_blocks ) ) {
                self::revoke_marks_in( $block->inner_blocks );
            }
        }
    }

    /**
     * Mark that a disclosure is on the page for a post (a notice block was
     * rendered visibly before detection ran for it). Normally done by
     * track_render(); kept for direct callers.
     *
     * @param int|null $post_id
     */
    public static function mark_block_rendered( ?int $post_id ): void {
        if ( null !== $post_id && $post_id > 0 ) {
            self::$marks[ $post_id ]['manual'] = true;
        }
    }

    /**
     * Clear the per-request caches and marks (useful in tests).
     */
    public static function reset_cache(): void {
        self::$cache     = [];
        self::$ref_cache = [];
        self::$marks     = [];
    }
}
