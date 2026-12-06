<?php
declare(strict_types=1);
namespace WPADC\Disclosure;

defined( 'ABSPATH' ) || exit;

use WPADC\Blocks\NoticeRenderer;
use WPADC\Styling\StyleResolver;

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
 * Synced patterns and other authors (security review S19): a notice that
 * comes from a `wp_block` counts for a post only when the author of every
 * pattern on the way can override that post's disclosure
 * (PostMeta::user_can_override(), `edit_post` by default, filter
 * `wpadc_override_capability`, context `synced_pattern`). A pattern with no
 * author (site-made: only editors and up can edit it) counts. Detection and
 * the render-time marks apply the same rule, so an Author cannot remove the
 * disclosure from other users' posts by editing a pattern they embed. A
 * notice written into the post content itself is not checked against that
 * capability: whoever can edit the post can add one (see
 * PostMeta::user_can_override()).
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

    /** @var array<string,bool> Per-request cache of reusable-block (wp_block) results keyed by "{host post}:{ref}". */
    private static array $ref_cache = [];

    /** @var array<string,bool> Per-request cache of pattern_counts_for() keyed by "{host post}:{ref}". */
    private static array $author_cache = [];

    /** @var int[] Refs of the `core/block` blocks being rendered, outermost first. */
    private static array $ref_stack = [];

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
            $result = self::detect( $content, $post_id );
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
     * Whether the given content (for example the editor's unsaved post
     * content) contains a notice block that will render, for a post.
     *
     * The same rules as post_has_disclosure_block(): the same walk, hidden
     * blocks and their inner blocks skipped, published, password-free
     * reusable blocks followed, the same depth limit, a post that still
     * needs its password counts as having no block, and the
     * `wpadc_post_has_disclosure_block` filter runs with the same arguments.
     * Nothing is cached (the content is not the stored one) and render-time
     * marks are not consulted.
     *
     * @param string $content Post content (block markup).
     * @param int    $post_id Post the content belongs to.
     * @return bool
     */
    public static function content_has_disclosure_block( string $content, int $post_id ): bool {
        $post   = get_post( $post_id );
        $result = false;
        if ( '' !== $content && ! ( $post instanceof \WP_Post && post_password_required( $post ) ) ) {
            $result = self::detect( $content, $post_id );
        }

        /** This filter is documented in src/Disclosure/State.php (post_has_disclosure_block()). */
        return (bool) apply_filters( 'wpadc_post_has_disclosure_block', $result, $post_id );
    }

    /**
     * Whether a notice block that renders in the content takes its look from
     * the site style (ENG-22): a linked block whose rule follows the site
     * style, or an unlinked block with an explicit empty preset. Same walk
     * as detection (hidden blocks skipped, reusable blocks followed).
     *
     * @param string $content Post content (block markup).
     * @return bool
     */
    public static function content_takes_site_look( string $content ): bool {
        if ( ! self::may_hold_notice( $content ) ) {
            return false;
        }
        $seen = array();
        return self::walk(
            parse_blocks( $content ),
            $seen,
            0,
            static function ( array $block ): bool {
                $attrs    = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
                $resolved = NoticeRenderer::resolve( $attrs );
                if ( null === $resolved ) {
                    return false;
                }
                if ( $resolved['rule_id'] > 0 ) {
                    return StyleResolver::MODE_SITE === StyleResolver::mode( (int) $resolved['rule_id'] );
                }
                return array_key_exists( 'preset', $attrs ) && '' === $attrs['preset'];
            },
            array()
        );
    }

    /**
     * Every notice block the walk reaches in the content, in document order,
     * hidden ones included (the editor sidebar and the Help checker list them).
     *
     * Each entry: `attrs` (raw parsed attributes), `html` (saved inner HTML,
     * the `.wpadc-fallback` copy), `hidden` ('' shown, `all` hidden
     * everywhere, `viewport` hidden on some viewports; inherited from a
     * hidden container), `position` (top-level paragraph blocks before the
     * block or before its top-level container), `nested` (inside a
     * container or a reusable block) and `counts` (false when a synced
     * pattern on the way does not count for `$host`, see below).
     *
     * With `$host`, every synced pattern is followed, and the notices of a
     * pattern that does not count for that post (pattern_counts_for(), the
     * same rule as detection) are listed with `counts` false, so the sidebar
     * can say why such a notice does not replace the automatic disclosure.
     *
     * @param string $content Post content (block markup).
     * @param int    $host    Post the content belongs to, or 0 to follow every pattern.
     * @return array[]
     */
    public static function notice_blocks( string $content, int $host = 0 ): array {
        $found = array();
        if ( ! self::may_hold_notice( $content ) ) {
            return $found;
        }
        $opts = array( 'hidden' => true );
        if ( $host > 0 ) {
            $opts['note_host'] = $host;
        }
        $seen = array();
        self::walk(
            parse_blocks( $content ),
            $seen,
            0,
            static function ( array $block, array $where ) use ( &$found ): bool {
                $found[] = array(
                    'attrs'    => isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array(),
                    'html'     => (string) ( $block['innerHTML'] ?? '' ),
                    'hidden'   => $where['hidden'],
                    'position' => $where['position'],
                    'nested'   => $where['nested'],
                    'counts'   => $where['counts'],
                );
                return false;
            },
            $opts
        );
        return $found;
    }

    /**
     * Whether a renderable notice block is in the content (the detection walk).
     *
     * @param string $content Post content.
     * @param int    $host    Post the content belongs to (synced pattern authors are checked against it).
     * @return bool
     */
    private static function detect( string $content, int $host ): bool {
        // Cheap negative path: no notice block and no reusable block → no parse.
        if ( ! self::may_hold_notice( $content ) ) {
            return false;
        }
        $seen = array();
        return self::walk(
            parse_blocks( $content ),
            $seen,
            0,
            static function ( array $block ): bool {
                return NoticeRenderer::will_render( isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array() );
            },
            array(
                'cache' => true,
                'host'  => $host,
            )
        );
    }

    /**
     * Whether content can hold a notice block at all (a notice or a reusable block).
     *
     * @param string $content Post content.
     * @return bool
     */
    private static function may_hold_notice( string $content ): bool {
        return '' !== $content && ( has_block( self::BLOCK_NAME, $content ) || has_block( 'core/block', $content ) );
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
     * How a parsed block is hidden: '' (not hidden), `all` (hidden
     * everywhere) or `viewport` (hidden on some viewports). See is_hidden().
     *
     * @param array $block Parsed block.
     * @return string
     */
    private static function hidden_kind( array $block ): string {
        if ( ! self::is_hidden( $block ) ) {
            return '';
        }
        return is_array( $block['attrs']['metadata']['blockVisibility'] ) ? 'viewport' : 'all';
    }

    /**
     * The one block walk: visit the notice blocks of a block tree in document
     * order, following inner blocks and reusable blocks (`core/block` refs to
     * published, password-free `wp_block` posts, each ref once per walk) down
     * to MAX_DEPTH. Hidden blocks and everything inside them are skipped
     * unless `$opts['hidden']` is set (then visited with `hidden` set).
     *
     * @param array           $blocks Output of parse_blocks().
     * @param array<int,bool> $seen   Reusable-block refs already followed on this walk.
     * @param int             $depth  Current depth.
     * @param callable        $visit  fn( array $block, array $where ): bool, true stops the walk.
     *                                `$where`: `hidden`, `position`, `nested`, `counts` (see notice_blocks()).
     * @param array           $opts   `hidden` (bool) visit hidden blocks too; `cache` (bool) use the
     *                                per-request reusable-block cache (detection only); `host` (int)
     *                                follow a reusable block only when its author may override this
     *                                post (detection, see pattern_counts_for()); `note_host` (int)
     *                                follow every reusable block, with `counts` false inside one
     *                                that does not count for this post (notice_blocks()).
     * @param array|null      $where  Position of the enclosing top-level block; null at the top.
     * @return bool Whether a visit stopped the walk.
     */
    private static function walk( array $blocks, array &$seen, int $depth, callable $visit, array $opts, ?array $where = null ): bool {
        if ( $depth > self::MAX_DEPTH ) {
            return false; // Too deep: fail safe, the automatic disclosure runs.
        }

        $top        = null === $where;
        $paragraphs = 0;

        foreach ( $blocks as $block ) {
            if ( ! is_array( $block ) ) {
                continue;
            }
            $hidden = self::hidden_kind( $block );
            if ( '' !== $hidden && empty( $opts['hidden'] ) ) {
                continue; // A hidden block renders nothing, inner blocks included.
            }
            $name  = (string) ( $block['blockName'] ?? '' );
            $attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();

            $here = $top
                ? array( 'hidden' => '', 'position' => $paragraphs, 'nested' => false, 'counts' => true )
                : $where;
            if ( 'all' === $hidden || 'all' === $here['hidden'] ) {
                $here['hidden'] = 'all';
            } elseif ( '' !== $hidden ) {
                $here['hidden'] = 'viewport';
            }
            $inner = array_merge( $here, array( 'nested' => true ) );

            // Refs followed inside a hidden subtree do not count as seen for
            // the visible rest of the walk.
            $scratch = $seen;
            if ( '' === $here['hidden'] ) {
                $refs = &$seen;
            } else {
                $refs = &$scratch;
            }

            if ( self::BLOCK_NAME === $name && $visit( $block, $here ) ) {
                return true;
            }

            if ( 'core/block' === $name ) {
                $ref = (int) ( $attrs['ref'] ?? 0 );
                if ( $ref > 0 && ! isset( $refs[ $ref ] ) ) {
                    $refs[ $ref ] = true;
                    if ( self::follow_ref( $ref, $refs, $depth + 1, $visit, $opts, $inner ) ) {
                        return true;
                    }
                }
            }

            if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] )
                && self::walk( $block['innerBlocks'], $refs, $depth + 1, $visit, $opts, $inner ) ) {
                return true;
            }
            unset( $refs );

            if ( $top && 'core/paragraph' === $name ) {
                ++$paragraphs;
            }
        }
        return false;
    }

    /**
     * Walk a reusable block (wp_block post). Mirrors core's
     * render_block_core_block(): only published, non-password-protected
     * `wp_block` posts render.
     *
     * @param int             $ref   wp_block post ID.
     * @param array<int,bool> $seen  Refs already followed on this walk.
     * @param int             $depth Depth of the reusable block's own blocks.
     * @param callable        $visit See walk().
     * @param array           $opts  See walk().
     * @param array           $where See walk().
     * @return bool
     */
    private static function follow_ref( int $ref, array &$seen, int $depth, callable $visit, array $opts, array $where ): bool {
        $cache     = ! empty( $opts['cache'] );
        $host      = isset( $opts['host'] ) ? (int) $opts['host'] : null;
        $cache_key = (int) $host . ':' . $ref;
        if ( $cache && isset( self::$ref_cache[ $cache_key ] ) ) {
            return self::$ref_cache[ $cache_key ];
        }

        $post = get_post( $ref );
        if ( ! $post
            || 'wp_block' !== $post->post_type
            || 'publish' !== $post->post_status
            || '' !== (string) $post->post_password
            || ( null !== $host && ! self::pattern_counts_for( $post, $host ) ) ) {
            if ( $cache ) {
                self::$ref_cache[ $cache_key ] = false;
            }
            return false;
        }
        $note = isset( $opts['note_host'] ) ? (int) $opts['note_host'] : 0;
        if ( $note > 0 && ! self::pattern_counts_for( $post, $note ) ) {
            $where['counts'] = false;
        }

        $result = self::walk( parse_blocks( (string) $post->post_content ), $seen, $depth, $visit, $opts, $where );

        // Cache only detection results that cannot depend on this walk's
        // path: a true result always holds; a false one is cached only when
        // computed from the top of a walk (depth 1, no other refs seen yet),
        // because deeper results can be cut short by the depth limit or by
        // refs visited on the way here.
        if ( $cache && ( $result || ( 1 === $depth && 1 === count( $seen ) ) ) ) {
            self::$ref_cache[ $cache_key ] = $result;
        }

        return $result;
    }

    /**
     * Whether a notice inside a synced pattern may stand in for a post's
     * automatic disclosure: the pattern has no author, or its author may
     * override the post's disclosure (PostMeta::user_can_override(),
     * context `synced_pattern`, filter `wpadc_override_capability`).
     *
     * @param \WP_Post $pattern The wp_block post.
     * @param int      $host    The post the disclosure belongs to.
     */
    private static function pattern_counts_for( \WP_Post $pattern, int $host ): bool {
        $author = (int) $pattern->post_author;
        if ( $author <= 0 ) {
            return true;
        }
        $key = $host . ':' . (int) $pattern->ID;
        if ( ! isset( self::$author_cache[ $key ] ) ) {
            self::$author_cache[ $key ] = \WPADC\Editor\PostMeta::user_can_override( $author, $host, 'synced_pattern' );
        }
        return self::$author_cache[ $key ];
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
     * A notice rendered inside a synced pattern marks a post only when
     * pattern_counts_for() allows it for that post (the `core/block` blocks
     * being rendered are kept in a stack: pushed on `render_block_data`,
     * popped on `render_block`, see register()).
     */
    public static function track_render(): void {
        self::add_last_filters(
            array(
                array( 'render_block_' . self::BLOCK_NAME, 'on_notice_rendered' ),
                array( 'render_block', 'on_block_rendered' ),
            )
        );
        self::register();
    }

    /**
     * Keep the stack of `core/block` blocks being rendered from the start of
     * the request (Plugin::register_v15_services()), so a notice rendered
     * inside a synced pattern knows it (see track_render()). Idempotent.
     *
     * The ref is pushed on `render_block_data` (last), which core runs only
     * for a block that really renders (not when a `pre_render_block` filter
     * short-circuits it) and which sees the final `ref` after other filters
     * rewrote it (a translated pattern, say). Every `core/block` that reaches
     * `render_block` pops one entry, whatever its ref, so the stack cannot
     * keep a stale entry for the rest of the request (security review R2-F5).
     */
    public static function register(): void {
        self::add_last_filters(
            array(
                array( 'render_block_data', 'on_block_data' ),
                array( 'render_block', 'on_block_rendered' ),
            )
        );
    }

    /**
     * Add `[ hook, method ]` filters at PHP_INT_MAX, each once.
     *
     * @param array[] $filters Hook and State method pairs.
     */
    private static function add_last_filters( array $filters ): void {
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
        if ( $post_id > 0 && ! self::rendered_patterns_count_for( $post_id ) ) {
            return $content;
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
        if ( array() !== self::$ref_stack && is_array( $parsed_block ) && 'core/block' === ( $parsed_block['blockName'] ?? '' ) ) {
            array_pop( self::$ref_stack );
        }
        if ( array() === self::$marks || ! $instance instanceof \WP_Block || ! is_array( $parsed_block ) ) {
            return $content;
        }
        if ( self::is_hidden( $parsed_block ) || ( is_string( $content ) && '' === trim( $content ) ) ) {
            self::revoke_marks_in( $instance->inner_blocks );
        }
        return $content;
    }

    /**
     * `render_block_data` (last): a `core/block` that is about to render goes
     * on the ref stack with its final ref (on_block_rendered() takes it off).
     *
     * @param mixed $parsed_block Parsed block, after the other filters.
     * @return mixed Unchanged $parsed_block.
     */
    public static function on_block_data( $parsed_block ) {
        if ( is_array( $parsed_block ) && 'core/block' === ( $parsed_block['blockName'] ?? '' ) ) {
            self::$ref_stack[] = (int) ( $parsed_block['attrs']['ref'] ?? 0 );
        }
        return $parsed_block;
    }

    /**
     * Whether every synced pattern being rendered may stand in for the
     * post's disclosure (pattern_counts_for()); true outside any pattern.
     *
     * @param int $post_id Post the notice would mark.
     */
    private static function rendered_patterns_count_for( int $post_id ): bool {
        foreach ( self::$ref_stack as $ref ) {
            $pattern = $ref > 0 ? get_post( $ref ) : null;
            if ( $pattern instanceof \WP_Post && 'wp_block' === $pattern->post_type && ! self::pattern_counts_for( $pattern, $post_id ) ) {
                return false;
            }
        }
        return true;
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
        self::$cache        = [];
        self::$ref_cache    = [];
        self::$author_cache = [];
        self::$ref_stack    = [];
        self::$marks        = [];
    }
}
