<?php
/**
 * Adds WPADC_Widget widget.
 *
 * @author 		MojofyWP
 * @package 	includes/widgets
 */

defined( 'ABSPATH' ) || exit;

if ( !class_exists('WPADC_Widget') ) :
class WPADC_Widget extends WP_Widget {

    /**
     * Register widget with WordPress.
     */
    function __construct() {
        parent::__construct(
            'wpadc_widget', // Base ID
            esc_html__( 'WP Affiliate Disclosure', 'wp-affiliate-disclosure' ), // Name
            array( 'description' => esc_html__( 'Display FTC-compliant disclosure statement based on the rule(s) defined.', 'wp-affiliate-disclosure' ), ) // Args
        );
    }

    /**
     * Front-end display of widget.
     *
     * @see WP_Widget::widget()
     *
     * @param array $args     Widget arguments.
     * @param array $instance Saved values from database.
     */
    public function widget( $args, $instance ) {
        $component = new WPADC_Disclosure_Statement();
        $output = $component->render( 'widget' );

        // only display if the conditions met
        if ( !empty( $output ) ) {
            echo $args['before_widget'];
                if ( ! empty( $instance['title'] ) ) {
                    echo $args['before_title'] . esc_html( apply_filters( 'widget_title', $instance['title'] ) ) . $args['after_title'];
                }
                echo wpautop( $output );
            echo $args['after_widget'];
        } // end - $output
    }

    /**
     * Back-end widget form.
     *
     * @see WP_Widget::form()
     *
     * @param array $instance Previously saved values from database.
     */
    public function form( $instance ) {
        $title = ! empty( $instance['title'] ) ? $instance['title'] : esc_html__( 'Disclosure', 'wp-affiliate-disclosure' );
        ?>
        <p>
        <label for="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>"><?php esc_attr_e( 'Title:', 'wp-affiliate-disclosure' ); ?></label> 
        <input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'title' ) ); ?>" type="text" value="<?php echo esc_attr( $title ); ?>">
        </p>
        <?php 
    }

    /**
     * Sanitize widget form values as they are saved.
     *
     * @see WP_Widget::update()
     *
     * @param array $new_instance Values just sent to be saved.
     * @param array $old_instance Previously saved values from database.
     *
     * @return array Updated safe values to be saved.
     */
    public function update( $new_instance, $old_instance ) {
        $instance = array();
        $instance['title'] = ( ! empty( $new_instance['title'] ) ) ? sanitize_text_field( $new_instance['title'] ) : '';
        return $instance;
    }

} // class WPADC_Widget

// register widget
register_widget( 'WPADC_Widget' );

endif; // end - !class_exists('WPADC_Widget')

