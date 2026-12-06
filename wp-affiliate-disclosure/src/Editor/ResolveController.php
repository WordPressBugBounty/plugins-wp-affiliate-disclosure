<?php
declare(strict_types=1);
namespace WPADC\Editor;

defined( 'ABSPATH' ) || exit;

use WPADC\Disclosure\PostOverrides;
use WPADC\Disclosure\Resolver;
use WPADC\Disclosure\RuleResolver;
use WPADC\Disclosure\State;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `/rules/resolve`: GET for the saved post (1.5 fields plus `resolution`,
 * ED-38) and POST for the editor's unsaved state (ED-39). Both answer with
 * Resolver::explain(), the one resolution path.
 */
final class ResolveController {

    const NAMESPACE = 'wpadc/v1';

    public function register_routes(): void {
        register_rest_route( self::NAMESPACE, '/rules/resolve', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [ $this, 'resolve' ],
                'permission_callback' => [ $this, 'permission' ],
                'args'                => [
                    'post_id' => [
                        'required'          => true,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ],
            // ED-39: resolve unsaved editor input. Writes nothing.
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'resolve_unsaved' ],
                'permission_callback' => [ $this, 'permission' ],
                'args'                => self::unsaved_args(),
            ],
        ] );
    }

    /**
     * Schema of the POST body: `post_id`, optional `content`, `meta` (the
     * four override keys, validated as PostMeta registers them; other keys
     * are ignored) and `terms` (taxonomy or REST base => term IDs).
     *
     * @return array
     */
    public static function unsaved_args(): array {
        return [
            'post_id' => [
                'required'          => true,
                'type'              => 'integer',
                'minimum'           => 1,
                'sanitize_callback' => 'absint',
            ],
            'content' => [
                'type' => 'string',
            ],
            'meta'    => [
                'type'       => 'object',
                'properties' => [
                    PostOverrides::META_DISABLE   => [
                        'type' => 'boolean',
                    ],
                    PostOverrides::META_TEXT      => [
                        'type' => 'string',
                    ],
                    PostOverrides::META_PLACEMENT => [
                        'type' => 'string',
                        'enum' => array_merge( [ '' ], PostMeta::VALID_PLACEMENTS, array_keys( PostMeta::PLACEMENT_ALIASES ) ),
                    ],
                    PostOverrides::META_PRESET    => [
                        'type' => 'string',
                        'enum' => array_merge( [ '' ], PostMeta::VALID_PRESETS ),
                    ],
                ],
            ],
            'terms'   => [
                'type'                 => 'object',
                'additionalProperties' => [
                    'type'  => 'array',
                    'items' => [
                        'type'    => 'integer',
                        'minimum' => 0,
                    ],
                ],
            ],
        ];
    }

    /**
     * `edit_post` on `post_id`. An unknown post gets the same 403 as a post
     * the user cannot edit, so the route does not reveal which IDs exist
     * (security review S3); 401 when signed out, as for every route.
     *
     * @param WP_REST_Request $request Request.
     * @return bool
     */
    public function permission( WP_REST_Request $request ): bool {
        $post_id = absint( $request->get_param( 'post_id' ) );
        if ( $post_id <= 0 || ! is_user_logged_in() ) {
            return false;
        }
        return get_post( $post_id ) instanceof WP_Post && current_user_can( 'edit_post', $post_id );
    }

    /**
     * POST /rules/resolve (ED-39): the resolution of the post with the
     * editor's unsaved content, override meta and terms in place of the
     * stored ones. Nothing is written.
     *
     * @param WP_REST_Request $request Request.
     * @return WP_REST_Response
     */
    public function resolve_unsaved( WP_REST_Request $request ): WP_REST_Response {
        $post    = get_post( absint( $request->get_param( 'post_id' ) ) );
        $unsaved = [];

        $content = $request->get_param( 'content' );
        if ( is_string( $content ) ) {
            $unsaved['content'] = $content;
        }
        $meta = $request->get_param( 'meta' );
        if ( is_array( $meta ) ) {
            $unsaved['meta'] = array_intersect_key( $meta, array_flip( PostOverrides::META_KEYS ) );
        }
        $terms = $request->get_param( 'terms' );
        if ( is_array( $terms ) ) {
            $unsaved['terms'] = $terms;
        }

        return new WP_REST_Response(
            [
                'resolution' => Resolver::explain( $post, $unsaved ),
            ]
        );
    }

    public function resolve( WP_REST_Request $request ): WP_REST_Response {
        $post_id = absint( $request->get_param( 'post_id' ) );
        $rule    = RuleResolver::for_post( $post_id );

        if ( ! $rule ) {
            $data = [
                'matched'      => false,
                'rule_id'      => 0,
                'rule_name'    => '',
                'preset'       => '',
                'placement'    => '',
                'positions'    => [],
                'auto_insert'  => false,
                'text_preview' => '',
                'source'       => '',
                'edit_url'     => '',
            ];
        } else {
            $data = [
                'matched'      => true,
                'rule_id'      => $rule->id,
                // Raw, decoded title: Rule::$name may be texturized (fix 04.8).
                'rule_name'    => wp_specialchars_decode( (string) get_post_field( 'post_title', $rule->id, 'raw' ), ENT_QUOTES ),
                'preset'       => $rule->preset,
                // Raw position CSV, for display; `positions` is the parsed list.
                'placement'    => $rule->placement,
                'positions'    => $rule->positions,
                'auto_insert'  => [] !== RuleResolver::auto_positions( $rule ),
                // Strip tags first, then truncate (fix 04.8).
                'text_preview' => TextPreview::excerpt( $rule->text, 120 ),
                'source'       => 'rule',
                // Builder edit screen; only for users who can open it.
                'edit_url'     => current_user_can( 'manage_options' )
                    ? admin_url( 'admin.php?page=wpadc-builder&view=edit&id=' . $rule->id )
                    : '',
            ];
        }

        // Whether the saved post has a disclosure block that will show a
        // disclosure, so the automatic one is skipped (the front-end check:
        // empty and hidden blocks do not count). Read by the sidebar notice.
        $data['block_handles_disclosure'] = State::post_has_disclosure_block( $post_id );

        // ED-38: the ED-39 resolution of the saved post (the same call the
        // Help checker and the Posts column make).
        $post               = get_post( $post_id );
        $data['resolution'] = $post instanceof WP_Post ? Resolver::explain( $post ) : null;

        /**
         * Filters the editor resolve response (fix 04.10).
         *
         * @param array                     $data    Response data.
         * @param int                       $post_id Post ID.
         * @param \WPADC\Disclosure\Rule|null $rule    Matched rule, or null.
         */
        $data = (array) apply_filters( 'wpadc_resolve_response', $data, $post_id, $rule );

        return new WP_REST_Response( $data );
    }
}
