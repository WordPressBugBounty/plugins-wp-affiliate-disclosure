<?php
declare(strict_types=1);
namespace WPADC\Editor;

defined( 'ABSPATH' ) || exit;

use WPADC\Blocks\NoticeRenderer;
use WPADC\Disclosure\RuleResolver;
use WPADC\Styling\StyleResolver;
use WP_Error;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Read-only rule list for the block inspector's rule picker (fix 04.1, D9).
 *
 * `GET /wpadc/v1/rules/picker`, gated on `edit_posts`, returns only
 * `{ id, title, preview, text, html, label, preset, style, status }` per
 * published rule: `text` is the rule's full text sanitized with
 * `wp_kses_post`, `html` the same as the front end prints it, `preset` and
 * `style` the resolved style of a linked block (ED-10). Draft rules are not
 * listed, so their text never reaches `edit_posts` users. The `wpadc` post
 * type stays out of `/wp/v2`, and the `manage_options` CRUD route
 * `/wpadc/v1/rules` (RulesController) is unchanged.
 */
final class RulePickerController {

    const NAMESPACE = 'wpadc/v1';

    public function register_routes(): void {
        register_rest_route( self::NAMESPACE, '/rules/picker', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ $this, 'get_items' ],
            'permission_callback' => [ $this, 'permission' ],
        ] );
    }

    /**
     * 401 when logged out, 403 without `edit_posts`.
     *
     * @return true|WP_Error
     */
    public function permission() {
        if ( ! is_user_logged_in() ) {
            return new WP_Error(
                'rest_forbidden',
                __( 'You must be logged in to list disclosure rules.', 'wp-affiliate-disclosure' ),
                [ 'status' => 401 ]
            );
        }
        if ( ! current_user_can( 'edit_posts' ) ) {
            return new WP_Error(
                'rest_forbidden',
                __( 'You do not have permission to list disclosure rules.', 'wp-affiliate-disclosure' ),
                [ 'status' => 403 ]
            );
        }
        return true;
    }

    public function get_items( WP_REST_Request $request ): WP_REST_Response {
        /**
         * Filters how many rules the block rule picker lists.
         *
         * @param int $limit Maximum rules. Default 500.
         */
        $limit = (int) apply_filters( 'wpadc_rule_picker_limit', 500 );

        $query = new WP_Query( [
            'post_type'              => 'wpadc',
            'post_status'            => 'publish',
            'orderby'                => 'title',
            'order'                  => 'ASC',
            'posts_per_page'         => $limit > 0 ? $limit : 500,
            'no_found_rows'          => true,
            'update_post_term_cache' => false,
            'suppress_filters'       => true,
        ] );

        $items = [];
        foreach ( $query->posts as $post ) {
            $id        = (int) $post->ID;
            $statement = (string) get_post_meta( $id, '_wpadc_disclosure_statement', true );
            $rule      = RuleResolver::find( $id );
            $view      = $rule ? NoticeRenderer::linked_view( $rule ) : array(
                'html'   => wpautop( wp_kses_post( $statement ) ),
                'preset' => '',
                'site'   => false,
                'style'  => '',
            );
            $items[] = [
                'id'      => $id,
                'title'   => wp_specialchars_decode( (string) get_post_field( 'post_title', $id, 'raw' ), ENT_QUOTES ),
                'preview' => TextPreview::excerpt( $statement, 120 ),
                // Full text, sanitized: the canvas of a linked block and the block's saved fallback copy read it.
                'text'    => wp_kses_post( $rule ? $rule->text : $statement ),
                'html'    => $view['html'],
                'label'   => StyleResolver::label( $id ),
                'preset'  => $view['preset'],
                // The rule follows the site style: the canvas marks the box `wpadc-style-site` (accessible markup).
                'site'    => $view['site'],
                'style'   => $view['style'],
                'status'  => (string) $post->post_status,
            ];
        }

        return new WP_REST_Response( $items );
    }
}
