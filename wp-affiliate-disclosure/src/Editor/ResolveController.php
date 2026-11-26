<?php
declare(strict_types=1);
namespace WPADC\Editor;

use WPADC\Disclosure\RuleResolver;
use WPADC\Disclosure\State;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

final class ResolveController {

    const NAMESPACE = 'wpadc/v1';

    public function register_routes(): void {
        register_rest_route( self::NAMESPACE, '/rules/resolve', [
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
        ] );
    }

    public function permission( WP_REST_Request $request ): bool {
        $post_id = absint( $request->get_param( 'post_id' ) );
        return $post_id > 0 && current_user_can( 'edit_post', $post_id );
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
