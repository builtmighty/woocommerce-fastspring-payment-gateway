<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * WC_Gateway_FastSpring_Orders Class
 * 
 * Handles the creation of temporary and actual orders
 * 
 * @class WC_Gateway_FastSpring_Orders
 * 
 * @package WooCommerce_FastSpring/Classes
 * 
 * @version 1.0.0
 * 
 * @since 1.0.0
 *
 */
class WC_Gateway_FastSpring_Orders
{

    /**
     * @var Singleton The reference the *Singleton* instance of this class
     */
    private static $instance;

    /**
     * @var WC_Gateway_FastSpring_Checkout The FastSpring Checkout object
     */
    private $checkout;

    /**
     * @var string The WP-Cron hook of the temporary order cleanup
     */
    const CLEANUP_HOOK = 'wc_fs_delete_old_temp_orders';

    /**
     * @var string The WP-Cron schedule used when the deletion time is under an hour
     */
    const CLEANUP_INTERVAL = 'wc_fs_temp_order_interval';

    /**
     * Returns the *Singleton* instance of this class.
     *
     * @return Singleton The *Singleton* instance.
     */
    public static function get_instance()
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor
     * 
     * @return void
     */
    public function __construct(){
        // Initialize the FastSpring Checkout object
        $this->checkout = new WC_Gateway_FastSpring_Checkout();

        // Register the cleanup's custom interval on every request, so WP-Cron always recognizes it
        add_filter( 'cron_schedules', array( $this, 'add_cleanup_interval' ) );

        // Schedule events on init
        add_action( 'init', array( $this, 'schedule_events' ) );

        // Hook into the scheduled event
        add_action( self::CLEANUP_HOOK, array( $this, 'delete_old_temp_orders' ) );

        // Hook into WooCommerce login and registration actions
        add_action('woocommerce_login', array($this, 'transfer_order_session'), 10, 2);
        add_action('woocommerce_created_customer', array($this, 'transfer_order_session'), 10, 1);

        // Ajax Action for creating temporary order
        add_action('wp_ajax_wc_fs_create_temp_order', array( $this, 'create_temp_order_cb') );
        add_action('wp_ajax_nopriv_wc_fs_create_temp_order', array( $this, 'create_temp_order_cb') );

        // Ajax Action for creating actual order
        add_action('wp_ajax_wc_fs_create_actual_order', array( $this, 'create_actual_order') );
        add_action('wp_ajax_nopriv_wc_fs_create_actual_order', array( $this, 'create_actual_order') );

        // Ajax Action for deleting temporary order
        add_action( 'wp_ajax_nopriv_wc_fs_delete_temp_order', array( $this, 'handle_delete_temp_order' ) );
        add_action( 'wp_ajax_wc_fs_delete_temp_order', array( $this, 'handle_delete_temp_order' ) );

        // Tell a customer who was sent to a paid order's receipt why they are there
        add_action( 'woocommerce_before_thankyou', array( $this, 'show_already_paid_notice' ) );

        // Delete temporary order when cart is emptied
        add_action('woocommerce_cart_emptied', array($this, 'cart_emptied'));
    }


    /**
     * Is Temporary Order
     * 
     * @param int|WC_Order $order_or_id - The Order ID or WC_Order object
     * 
     * @return bool - True if the order is temporary, false otherwise
     */
    public static function is_temp_order( $order_or_id ) {
        if ( is_numeric( $order_or_id ) ) :
            $order = wc_get_order( $order_or_id );
        elseif ( is_a( $order_or_id, 'WC_Order' ) ) :
            $order = $order_or_id;
        else :
            return false;
        endif;

        if ( ! $order )
            return false;

        return $order->get_meta( '_is_temp_order' ) === 'yes';
    }

    /**
     * Get Cleanup Interval
     *
     * @return string - The WP-Cron schedule of the cleanup: hourly, or the custom
     *                  interval when the deletion time is under an hour
     */
    public static function get_cleanup_interval() {
        return ( WC_Gateway_FastSpring::get_temp_order_timeout() < HOUR_IN_SECONDS ) ?
            self::CLEANUP_INTERVAL :
            'hourly';
    }

    /**
     * Add Cleanup Interval
     *
     * Registers the custom interval when the deletion time is under an hour.
     *
     * @param array $schedules - The WP-Cron schedules
     *
     * @return array - The WP-Cron schedules
     *
     * @hook filter cron_schedules
     */
    public function add_cleanup_interval( $schedules ) {
        $deletion_time = WC_Gateway_FastSpring::get_temp_order_timeout();

        if ( $deletion_time < HOUR_IN_SECONDS ) :
            $schedules[ self::CLEANUP_INTERVAL ] = array(
                'interval' => $deletion_time,
                'display'  => sprintf(
                    __( 'Every %d seconds', 'woocommerce-gateway-fastspring' ),
                    $deletion_time
                ),
            );
        endif;

        return $schedules;
    }

    /**
     * Schedule Delete Old Temporary Orders
     *
     * Replaces every scheduled copy of the cleanup with a single event on the
     * current interval. wp_unschedule_hook() removes all copies in one write.
     *
     * @return void
     */
    public function schedule_delete_old_temp_orders() {
        if ( function_exists( 'wp_unschedule_hook' ) ) :
            wp_unschedule_hook( self::CLEANUP_HOOK );
        else :
            wp_clear_scheduled_hook( self::CLEANUP_HOOK );
        endif;

        wp_schedule_event( time(), self::get_cleanup_interval(), self::CLEANUP_HOOK );
    }

    /**
     * Schedule Events
     *
     * Leaves the cron option alone unless the cleanup is missing, scheduled
     * more than once, or on the wrong interval. Rescheduling on every request
     * rewrote the cron option twice per request and left duplicate copies,
     * each of which ran the cleanup.
     *
     * @return void
     *
     * @hook init
     */
    public function schedule_events() {
        $interval = self::get_cleanup_interval();
        $copies   = 0;
        $mismatch = false;

        foreach ( (array) _get_cron_array() as $hooks ) :
            if ( ! is_array( $hooks ) || empty( $hooks[ self::CLEANUP_HOOK ] ) )
                continue;

            foreach ( (array) $hooks[ self::CLEANUP_HOOK ] as $event ) :
                $copies++;

                if ( ! isset( $event['schedule'] ) || $event['schedule'] !== $interval )
                    $mismatch = true;
            endforeach;
        endforeach;

        if ( 1 === $copies && ! $mismatch )
            return;

        $this->schedule_delete_old_temp_orders();
    }

    /**
     * Validate Form Data
     * 
     * @param array $form_data - The Checkout Form Data
     * 
     * @return array - An array of error messages if validation fails, empty array otherwise
     */
    public function validate_form_data($form_data) {
        // Initialize WooCommerce checkout object
        $checkout = $this->checkout;

        // Backup the original $_POST data
        $original_post_data = $_POST;

        // Set the $_POST data to the form data
        $_POST = $form_data;

        $_POST['_wpnonce'] = wp_create_nonce('woocommerce-process_checkout');

        // Validate the checkout form data
        $valid_checkout = $checkout->fs_validate_checkout();

        // Restore the original $_POST data
        $_POST = $original_post_data;

        // Convert validation errors to an array of messages
        $error_messages = array();
        if (is_wp_error($valid_checkout)) :
            $error_messages = $valid_checkout->get_error_messages();
        endif;

        return $error_messages;
    }

    /**
     * Transfer the order_awaiting_payment session variable when the user logs in or creates an account.
     *
     * @param int $user_id The user ID.
     * @param WP_User|null $user The user object (optional).
     * 
     * @return void
     * 
     * @since 1.3.0
     * 
     * @hook action woocommerce_login
     * @hook action woocommerce_created_customer
     */
    public function transfer_order_session( $user_id, $user = null ) {
        if ( is_null($user ) )
            $user = get_user_by('id', $user_id);

        if ( ! $user )
            return;

        $order_awaiting_payment = WC()->session->get('order_awaiting_payment');

        // Set the session for the logged-in user
        WC()->session->set_customer_session_cookie(true);
        WC()->session->set('order_awaiting_payment', $order_awaiting_payment);
    }

    /**
     * Ensure the order is associated with the current logged-in user.
     *
     * @param WC_Order $order
     * 
     * @return void
     */
    public function ensure_order_customer_is_current_user( $order ) {
        $current_user_id = get_current_user_id();
        if (
            $current_user_id &&
            $order->get_customer_id() != $current_user_id
        )
            $order->set_customer_id( $current_user_id );
    }

    /**
     * Keep the login cookie of this request
     *
     * wp_set_auth_cookie() sends the cookie to the browser but leaves $_COOKIE alone, so a
     * nonce made later in the same request isn't tied to the new session and fails when the
     * browser sends it back. That refused the return from FastSpring for customers whose
     * account was created at checkout: they had paid, saw an error, and could pay again.
     * WooCommerce's Store API does the same (Authentication::set_logged_in_cookie()).
     *
     * @param string $cookie - The logged-in cookie value
     *
     * @return void
     *
     * @hook action set_logged_in_cookie
     */
    public function keep_logged_in_cookie( $cookie ) {
        $_COOKIE[ LOGGED_IN_COOKIE ] = $cookie;
    }

    /**
     * Get Repeat Payment Window
     *
     * How long after a payment a second one for the same product counts as a possible
     * duplicate. 0 turns off both the checkout guard and the possible-duplicate alert.
     *
     * @return int - Seconds
     */
    public static function get_repeat_payment_window() {
        /**
         * Repeat Payment Window Filter
         *
         * @param int $window - Seconds, default 24 hours
         *
         * @hook filter wc_fs_repeat_payment_window
         */
        return max( 0, (int) apply_filters( 'wc_fs_repeat_payment_window', DAY_IN_SECONDS ) );
    }

    /**
     * Get Product IDs
     *
     * @param WC_Order $order - The Order Object
     *
     * @return int[] - The variation ID, or else the product ID, of each line item
     */
    public static function get_order_product_ids( $order ) {
        $ids = array();

        foreach ( $order->get_items() as $item ) :
            $ids[] = (int) ( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() );
        endforeach;

        return array_values( array_unique( array_filter( $ids ) ) );
    }

    /**
     * Get Recent Paid Orders
     *
     * @param int   $customer_id - The Customer ID
     * @param array $args        - Additional wc_get_orders() arguments
     *
     * @return WC_Order[] - The customer's FastSpring orders paid within the repeat payment window, newest first
     */
    public static function get_recent_paid_orders( $customer_id, $args = array() ) {
        $window = self::get_repeat_payment_window();

        if ( ! $customer_id || ! $window )
            return array();

        return wc_get_orders( array_merge( array(
            'type'           => 'shop_order',
            'customer_id'    => (int) $customer_id,
            'payment_method' => 'fastspring',
            'status'         => array( 'wc-completed', 'wc-processing' ),
            'date_paid'      => '>' . ( time() - $window ),
            'orderby'        => 'ID',
            'order'          => 'DESC',
            'limit'          => 5,
        ), $args ) );
    }

    /**
     * Find Unseen Paid Order
     *
     * Finds a paid order for a product in the cart whose receipt the customer never got
     * to see. An order keeps its temporary flag when only the webhook completed it, so the
     * flag tells a customer who saw an error after paying from one who saw the receipt
     * and wants another copy.
     *
     * @return WC_Order|null - The paid order, or null if there's nothing to stop
     */
    private function find_unseen_paid_order() {
        $window = self::get_repeat_payment_window();

        if ( ! $window )
            return null;

        $cart_ids = array();

        foreach ( WC()->cart->get_cart() as $cart_item ) :
            $cart_ids[] = (int) ( ! empty( $cart_item['variation_id'] ) ? $cart_item['variation_id'] : $cart_item['product_id'] );
        endforeach;

        // The order in the session is this customer's own, logged in or not.
        $session_order = wc_get_order( absint( WC()->session->get( 'order_awaiting_payment' ) ) );
        $orders        = $session_order instanceof WC_Order ? array( $session_order ) : array();

        // WooCommerce empties the cart and drops the order from the session on the next page view, so look at the account too.
        $orders = array_merge( $orders, self::get_recent_paid_orders( get_current_user_id(), array(
            'meta_key'   => '_is_temp_order',
            'meta_value' => 'yes',
        ) ) );

        foreach ( $orders as $order ) :
            if (
                $order->has_status( array( 'completed', 'processing' ) ) &&
                $order->get_date_paid() &&
                $order->get_date_paid()->getTimestamp() > time() - $window &&
                self::is_temp_order( $order ) &&
                ! $order->get_meta( '_fs_receipt_offered' ) &&
                array_intersect( $cart_ids, self::get_order_product_ids( $order ) )
            )
                return $order;
        endforeach;

        return null;
    }

    /**
     * Show Already Paid Notice
     *
     * @return void
     *
     * @hook action woocommerce_before_thankyou
     */
    public function show_already_paid_notice() {
        if ( ! isset( $_GET['fs_already_paid'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only shows a fixed message.
            return;

        wc_print_notice(
            __( 'Your earlier payment for this order went through, so we haven\'t charged you again. If you\'d like another copy, or had something else in your cart, please add it again and check out as usual.', 'woocommerce-gateway-fastspring' ),
            'notice'
        );
    }

    /**
     * Can Reuse Order
     *
     * Whether a new payment may go to the order in the session. One that is paid,
     * refunded or on hold must not take another payment.
     *
     * @param WC_Order|bool $order - The Order Object
     *
     * @return bool - True if the order is still waiting for its first payment
     */
    private function can_reuse_order( $order ) {
        return $order instanceof WC_Order &&
            $order->has_status( array( 'pending', 'failed', 'cancelled', 'checkout-draft' ) ) &&
            ! self::has_payment_record( $order );
    }

    /**
     * Update Existing Order
     * 
     * @param int $order_id - The Order ID
     * @param array $form_data - The Checkout Form Data
     * 
     * @return void
     */
    public function update_existing_order( $order_id, $form_data ) {
        $order               = wc_get_order( $order_id );
        $disallowed_statuses = [ 'completed', 'refunded' ];

        /**
         * Statuses Not Allowed to Update Existing Order Filter
         * 
         * @param array $disallowed_statuses - The allowed statuses to update the existing order
         * 
         * @return array - The allowed statuses to update the existing order
         * 
         * @hook filter wc_fastspring_disallowed_statuses_to_update_existing_order
         */
        $disallowed_statuses = apply_filters( 'wc_fastspring_disallowed_statuses_to_update_existing_order', $disallowed_statuses );

        // Check if the order exists and is not in a disallowed status
        if (
            ! $order ||
            in_array( $order->get_status(), $disallowed_statuses, true )
        )
            return;

        // Ensure the order is associated with the current logged-in user
        $this->ensure_order_customer_is_current_user( $order );

        // Update the order with customer data
        $this->update_order_with_customer_data( $order, $form_data );

        // Update the order with the current cart contents
        $order->remove_order_items();
        foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) :

            $item = new WC_Order_Item_Product();

            if ( isset( $cart_item['product_id'] ) )
                $item->set_product_id( $cart_item['product_id'] );

            if ( isset( $cart_item['variation_id'] ) )
                $item->set_variation_id( $cart_item['variation_id'] );

            if ( isset( $cart_item['variation'] ) )
                $item->set_variation( $cart_item['variation'] );

            if (
                isset( $cart_item['data'] ) &&
                $product_name = $cart_item['data']->get_name()
            )
                $item->set_name( $product_name );

            if ( isset( $cart_item['quantity'] ) )
                $item->set_quantity( $cart_item['quantity'] );

            if ( isset( $cart_item['line_subtotal'] ) )
                $item->set_subtotal( $cart_item['line_subtotal'] );

            if ( isset( $cart_item['line_tax_data'] ) )
                $item->set_taxes( $cart_item['line_tax_data'] );

            if ( isset( $cart_item['line_total'] ) )
                $item->set_total( $cart_item['line_total'] );

            if ( isset( $cart_item['line_tax'] ) )
                $item->set_subtotal_tax( $cart_item['line_tax'] );

            if ( isset( $cart_item['line_subtotal_tax'] ) )
                $item->set_total_tax( $cart_item['line_subtotal_tax'] );


            // Transfer metadata from cart item to order item
            if ( isset( $cart_item['meta_data'] ) ) :
                foreach ($cart_item['meta_data'] as $meta_key => $meta_value) :
                    $item->add_meta_data( $meta_key, $meta_value, true );
                endforeach;
            endif;

            // Trigger the woocommerce_checkout_create_order_line_item filter
            apply_filters( 'woocommerce_checkout_create_order_line_item', $item, $cart_item_key, $cart_item, $order );

            $order->add_item( $item );
        endforeach;

        // Save the updated order
        $order->calculate_totals();
        $order->save();
    }

    /**
     * Create Temporary Order
     * 
     * @param array $form_data - The Checkout Form Data
     * @param WC_Gateway_FastSpring_Checkout $wc_checkout - The FastSpring Checkout object
     * 
     * @return int|bool - The Order ID if successful, false otherwise
     */
    public function create_temp_order( $form_data, $wc_checkout ) {
        // Backup applied coupons
        $applied_discounts = [
            'applied_coupons' => WC()->cart->get_applied_coupons(),
        ];

        WC()->session->set( 'wc_fs_applied_discounts', $applied_discounts );

        // Remove all coupons
        foreach ( $applied_discounts['applied_coupons'] as $code ) :
            WC()->cart->remove_coupon( $code );
        endforeach;

        do_action( 'wc_fs_before_create_temp_order', WC()->cart );

        // Create the order
        $order_id = $wc_checkout->create_order( $form_data );
        $order    = wc_get_order( $order_id );

        // Restore coupons to cart/session
        foreach ( $applied_discounts['applied_coupons'] as $code ) :
            WC()->cart->apply_coupon( $code );
        endforeach;

        do_action( 'wc_fs_after_create_temp_order', WC()->cart );

        if ( ! $order )
            return false;

        // Add custom meta to mark as temporary
        // NOTE: We are not storing this in the Temp Order Data Array to ensure it is easily queryable with a meta query.
        $order->update_meta_data( '_is_temp_order', 'yes' );

        // Timestamp the FS checkout start so the cleanup cron can exempt orders
        // whose FastSpring session may still be in flight (VAL-879).
        $order->update_meta_data( '_fs_checkout_started_at', time() );

        // Add an order note.
        $order->add_order_note( 'Temporary order created.' );

        $temp_order_id = $order->save();

        // Store the order ID in the session
        WC()->session->set('order_awaiting_payment', $temp_order_id );

        return $temp_order_id;
    }
    
    /**
     * Create or Update Temporary Order
     * 
     * @param array $form_data - The Checkout Form Data
     * 
     * @return int|array - The Order ID if successful, array of error messages otherwise
     */
    public function create_or_update_temp_order( $form_data ) {
        // Check if temporary order id is set in session
        $existing_temp_order_id = WC()->session->get( 'order_awaiting_payment' );

        // Validate the form data before creating the order
        $validation_errors = $this->validate_form_data( $form_data );

        if ( ! empty( $validation_errors ) )
            return $validation_errors;

        // $order = wc_create_order( $order_args );
        $wc_checkout = new WC_Gateway_FastSpring_Checkout();

        // Process customer to create account and log in the user if needed
        $customer_result = $wc_checkout->fs_process_customer( $form_data );

        if ( isset( $customer_result['error'] ) )
            return array( $customer_result['error'] );

        // A new payment needs a new order once the session's order has been paid, or no longer exists
        if ( $existing_temp_order_id && ! $this->can_reuse_order( wc_get_order( $existing_temp_order_id ) ) ) :
            $existing_temp_order_id = null;
            WC()->session->set( 'order_awaiting_payment', null );
        endif;

         // If a temporary order already exists, update it
        if ( $existing_temp_order_id ) :
            $this->update_existing_order( $existing_temp_order_id, $form_data );
            $temp_order_id = $existing_temp_order_id;
        else : // Else Create a new temporary order
            $temp_order_id = $this->create_temp_order( $form_data, $wc_checkout );

            // Bail if the order creation failed
            if ( ! $temp_order_id )
                return array( 'Failed to create order' );
        endif; // endif ( $existing_temp_order_id ) :

        $order = wc_get_order( $temp_order_id );

        // Store applied coupons and discount totals in order meta
        $temp_order_data = [
            'applied_coupons' => WC()->cart->get_applied_coupons(),
            'discount_totals' => WC()->cart->get_coupon_discount_totals(),
        ];

        /**
         * Temporary Order Data Filter
         *
         * @param array $temp_order_data - The Temporary Order Data
         * @param WC_Order $order - The Order Object
         * @param array $form_data - The Checkout Form Data
         *
         * @return array - The filtered Temporary Order Data
         *
         * @hook filter wc_fs_temp_order_data
         */
        $temp_order_data = apply_filters( 'wc_fs_temp_order_data', $temp_order_data, $order, $form_data );
        
        $order->update_meta_data( '_fs_temp_order_data', $temp_order_data );


        /**
         * Update Temporary Order Meta Action
         *
         * @param WC_Order $order - The Order Object
         * @param array $form_data - The Checkout Form Data
         *
         * @return void
         *
         * @hook action wc_fs_update_temp_order_meta
         */
        do_action( 'wc_fs_update_temp_order_meta', $order, $form_data );
        $order->save();

        // Generate a new create actual order nonce
        $temp_order_nonce = wp_create_nonce( 'wc-fastspring-create-actual-order' );

        $temp_order_data  = array(
            'temp_order_id'    => $temp_order_id,
            'temp_order_nonce' => $temp_order_nonce,
            // The page's own receipt nonce stops working when this request created the account
            'receipt_nonce'    => wp_create_nonce( 'wc-fastspring-receipt' ),
        );

        return $temp_order_data;
    }

    /**
     * Create Temporary Order Callback
     * 
     * @return void
     * 
     * @hook wp_ajax_wc_fs_create_temp_order
     * @hook wp_ajax_nopriv_wc_fs_create_temp_order
     */
    public function create_temp_order_cb() {
        // Verify nonce
        if (
            ! isset( $_POST['nonce'] ) ||
            ! wp_verify_nonce( $_POST['nonce'], 'wc-fastspring-receipt' )
        ) :
            wp_send_json_error( 'Invalid nonce' );
            return;
        endif;

        // Unserialize the form data.
        parse_str( $_POST['form_data'], $form_data );

        $payment_method = $form_data['payment_method'];

        if ( $payment_method !== 'fastspring' )
            return wp_send_json_error( 'Invalid payment method' );

        // Check for empty cart
        if ( WC()->cart->is_empty() ) :
            $message = __( 'Your cart is empty. Please add items to your cart before attempting to checkout.', 'woocommerce-gateway-fastspring' );
            wp_send_json_success( [
                'result'   => 'error',
                'type'     => 'empty_cart',
                'messages' => [ $message ],
            ]);
            return;
        endif;

        // Default condition to allow temp order creation
        $default_temp_order_control = array(
            'allow'   => true,
            'result'  => 'success',
            'message' => '',
            'type'    => 'temp_order_created',
        );

        /**
         * Allow plugins/themes to control temp order creation and customize the response
         *
         * @param array $temp_order_control - Array controlling temp order creation and response structure.
         *               [
         *                'allow'   => bool, Whether to allow temp order creation.
         *                'result'  => string, The result status.
         *                'message' => string, The response message.
         *                'type'    => string, The response type.
         *               ]
         * 
         * @param array $form_data - The Checkout Form Data.
         *
         * @return array|WP_Error - Array with 'allow' key to control creation, or WP_Error object.
         *
         * @hook filter wc_fastspring_temp_order_condition
         */
        $temp_order_control = apply_filters(
            'wc_fastspring_temp_order_control',
            $default_temp_order_control,
            $form_data
        );
        if ( is_wp_error( $temp_order_control ) ) :
            wp_send_json_success( [
                'result'   => 'error',
                'type'     => 'temp_order_blocked',
                'messages' => [ $temp_order_control->get_error_message() ],
            ]);

            return;
        endif;

        // If not allowed, use the provided structure for the response
        if (
            is_array( $temp_order_control ) &&
            isset( $temp_order_control['allow'] ) &&
            ! $temp_order_control['allow']
        ) :
            $result = isset( $temp_order_control['result'] ) ?
                sanitize_text_field( $temp_order_control['result'] ) :
                'error';
            $message = isset( $temp_order_control['message'] ) ?
                wp_kses_post( $temp_order_control['message'] ) :
                __( 'You must be logged in to checkout with these products.', 'woocommerce-gateway-fastspring' );
            $type = isset( $temp_order_control['type'] ) ?
                sanitize_text_field( $temp_order_control['type'] ) :
                'temp_order_blocked';

            wp_send_json_success( [
                'result'   => $result,
                'type'     => $type,
                'messages' => [ $message ],
            ]);

            return;
        endif;

        // Send a customer who has already paid, but never saw the receipt, to that receipt. This happens
        // once per order, so someone who does want another copy can buy it on the next try.
        $paid_order = $this->find_unseen_paid_order();

        if ( $paid_order ) :
            $paid_order->update_meta_data( '_fs_receipt_offered', time() );
            $paid_order->save_meta_data();
            $paid_order->add_order_note( __( 'The customer tried to pay for this again. They were sent to this order\'s receipt instead and were not charged.', 'woocommerce-gateway-fastspring' ) );

            WC()->session->set( 'order_awaiting_payment', null );

            WC_FastSpring::log( sprintf( 'Repeat payment stopped: order %d is already paid, sent the customer to its receipt', $paid_order->get_id() ) );

            wp_send_json_success( array(
                'result'       => 'already_paid',
                'redirect_url' => add_query_arg( array( 'fs_already_paid' => '1', 'fs_force_reload' => '1' ), WC_Gateway_FastSpring_Handler::get_return_url( $paid_order ) ),
            ) );
            return;
        endif;

        // Keep nonces valid if this request creates the customer's account and logs them in
        add_action( 'set_logged_in_cookie', array( $this, 'keep_logged_in_cookie' ) );

        // Create the placeholder order
        $temp_order_data = $this->create_or_update_temp_order( $form_data );

        if ( ! isset( $temp_order_data['temp_order_id'] ) ) :
            // Validation errors
            $response = array(
                'result'   => 'error',
                'type'     => 'validation',
                'messages' => $temp_order_data,
            );

            wp_send_json_success( $response );
            return;
        endif;

        $response = array(
            'result'          => 'success',
            'session'         => WC_Gateway_FastSpring_Builder::get_secure_json_payload(),
            'temp_order_data' => $temp_order_data,
        );

        /**
         * Allow plugins/themes to modify the response before sending it
         *
         * @param array $response - The response data
         * @param array $form_data - The Checkout Form Data
         *
         * @return array - The modified response data
         *
         * @hook filter wc_fastspring_create_temp_order_response
         */
        $response = apply_filters(
            'wc_fastspring_create_temp_order_response',
            $response,
            $form_data
        );

        wp_send_json_success( $response );
    }

    /**
     * Has Payment Record
     *
     * Whether an order shows any sign of a payment: a paid date, a transaction
     * ID or a FastSpring order ID. Such an order is never deleted, whatever its
     * status.
     *
     * @param WC_Order $order - The Order Object
     *
     * @return bool - True if the order has a payment record, false otherwise
     */
    public static function has_payment_record( $order ) {
        return null !== $order->get_date_paid() ||
            '' !== (string) $order->get_transaction_id() ||
            '' !== (string) $order->get_meta( '_fastspring_order_id' );
    }

    /**
     * Delete Temporary Order
     *
     * Deletes the order only if it is an unpaid temporary order: never one that
     * is completed, processing, on-hold or refunded, or has a payment record.
     *
     * @param int $order_id - The Order ID
     *
     * @return bool - True if the order was deleted, false otherwise
     */
    public function delete_temp_order( $order_id ) {
        $order = wc_get_order( $order_id );

        if (
            ! $order ||
            in_array( $order->get_status(), array( 'completed', 'processing', 'on-hold', 'refunded' ), true ) ||
            ! self::is_temp_order( $order ) ||
            self::has_payment_record( $order )
        )
            return false;

        // Clear the order from the session
        if (
            isset( WC()->session ) &&
            method_exists( WC()->session, 'set' )
        ) :
            WC()->session->set( 'order_awaiting_payment', null );
        endif;

        // Delete the order. WC_Data::delete() returns true on success, or whatever a pre-delete filter returns.
        return true === $order->delete( true );
    }

    /**
     * Handle FastSpring Delete Temporary Order
     * 
     * @return void
     * 
     * @hook wp_ajax_wc_fs_delete_temp_order
     * @hook wp_ajax_nopriv_wc_fs_delete_temp_order
     */
    public function handle_delete_temp_order() {
        // Verify nonce
        if (
            ! isset( $_POST['nonce'] ) ||
            ! wp_verify_nonce( $_POST['nonce'], 'wc-fastspring-receipt' )
        ) :
            wp_send_json_error( 'Invalid nonce' );
            return;
        endif;
    
        // Get the order ID from the session
        $order_id = WC()->session->get( 'order_awaiting_payment' );

        if ( $order_id ) :
            $this->delete_temp_order( $order_id );
            WC()->session->set( 'order_awaiting_payment', null );
            $response = array(
                'message'  => 'Order deleted',
                'order_id' => $order_id,
            );
            wp_send_json_success( $response );
        else :
            wp_send_json_error( 'No order found' );
        endif;
    }

    /**
     * Cart Emptied
     * 
     * @return void
     * 
     * @hook woocommerce_cart_emptied
     */
    public function cart_emptied() {
        $order_id = WC()->session->get( 'order_awaiting_payment' );

        // Check if the order ID exists and if the 'shop_order' post type exists.
        // Sometimes the cart_emptied action is triggered before the custom post type is registered.
        if ( $order_id && post_type_exists( 'shop_order' ) ) :
            $this->delete_temp_order( $order_id );
            WC()->session->set( 'order_awaiting_payment', null );
        endif;
    }

    /**
     * Get the exemption window for in-flight FastSpring checkout sessions (VAL-879).
     *
     * Temp orders whose `_fs_checkout_started_at` timestamp falls within this
     * window are skipped by the cleanup cron, so an active FastSpring popup
     * session can never have its underlying Woo order deleted out from under it.
     *
     * Defaults to 7 days. Filter `wc_fs_session_exemption_window` to override.
     *
     * @return int Exemption window in seconds.
     */
    public static function get_fs_session_exemption_window() {
        return (int) apply_filters( 'wc_fs_session_exemption_window', 7 * DAY_IN_SECONDS );
    }

    /**
     * Delete Old Temporary Orders
     *
     * Deletes unpaid temporary orders (pending, failed or cancelled) once they
     * are past both the deletion time and the in-flight window, oldest first.
     * It reads order IDs a batch at a time and stops after a time limit or a
     * number of deletions, so memory stays flat and a backlog is cleared over
     * several runs.
     *
     * @return void
     *
     * @hook wc_fs_delete_old_temp_orders
     */
    public function delete_old_temp_orders() {
        // Duplicate copies due in the same cron request run once.
        static $has_run = false;

        if ( $has_run )
            return;

        $has_run = true;
        $started = microtime( true );

        // VAL-879: orders whose FS checkout started within the exemption window
        // are still considered potentially in-flight and must not be deleted.
        $exemption_window    = self::get_fs_session_exemption_window();
        $exemption_threshold = time() - $exemption_window;

        // An order is old enough once it is past both the deletion time (default 24h) and the exemption window.
        $cutoff = time() - max( WC_Gateway_FastSpring::get_temp_order_timeout(), $exemption_window );

        /**
         * Temporary Order Cleanup Limit Filters
         *
         * @param int $value - Order IDs read per query (50), deletions per run (1000), seconds per run (60)
         *
         * @hook filter wc_fs_temp_order_cleanup_batch_size
         * @hook filter wc_fs_temp_order_cleanup_max_per_run
         * @hook filter wc_fs_temp_order_cleanup_time_limit
         */
        $batch_size  = max( 1, (int) apply_filters( 'wc_fs_temp_order_cleanup_batch_size', 50 ) );
        $max_per_run = max( 1, (int) apply_filters( 'wc_fs_temp_order_cleanup_max_per_run', 1000 ) );
        $time_limit  = max( 1, (int) apply_filters( 'wc_fs_temp_order_cleanup_time_limit', 60 ) );

        // Stop well before PHP's memory limit, as a safety valve.
        $memory_limit = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
        $memory_stop  = ( $memory_limit > 0 ) ? (int) ( $memory_limit * 0.75 ) : 0;

        // Query only the unpaid temporary orders the cleanup may delete, as IDs, oldest first.
        $args = array(
            'type'         => 'shop_order',
            'status'       => array( 'wc-pending', 'wc-failed', 'wc-cancelled' ),
            'meta_key'     => '_is_temp_order',
            'meta_value'   => 'yes',
            'date_created' => '<' . $cutoff,
            'orderby'      => 'ID',
            'order'        => 'ASC',
            'limit'        => $batch_size,
            'return'       => 'ids',
        );

        $deleted   = 0;
        $in_flight = 0;
        $paid      = 0;
        $failed    = 0;
        $offset    = 0; // Orders kept so far. Deleted orders drop out of the next query on their own.
        $stopped   = 'done';

        do {
            $order_ids = wc_get_orders( array_merge( $args, array( 'offset' => $offset ) ) );

            foreach ( $order_ids as $order_id ) :
                if ( $deleted >= $max_per_run ) :
                    $stopped = 'limit';
                    break 2;
                endif;

                if ( microtime( true ) - $started >= $time_limit ) :
                    $stopped = 'time';
                    break 2;
                endif;

                if ( $memory_stop && memory_get_usage( true ) >= $memory_stop ) :
                    $stopped = 'memory';
                    break 2;
                endif;

                try {
                    $order = wc_get_order( $order_id );

                    if ( ! $order ) :
                        $offset++;
                        continue;
                    endif;

                    // Skip orders with an FS checkout session inside the exemption window (VAL-879).
                    $fs_started_at = (int) $order->get_meta( '_fs_checkout_started_at' );

                    if ( $fs_started_at > 0 && $fs_started_at > $exemption_threshold ) :
                        $in_flight++;
                        $offset++;
                        continue;
                    endif;

                    // Never delete an order that shows a payment.
                    if ( self::has_payment_record( $order ) ) :
                        $paid++;
                        $offset++;
                        continue;
                    endif;

                    if ( $this->delete_temp_order( $order_id ) ) :
                        $deleted++;
                    else :
                        $offset++;
                    endif;
                } catch ( \Throwable $e ) {
                    // One order that can't be deleted must not hold up the others.
                    $failed++;
                    $offset++;

                    WC_FastSpring::log(
                        sprintf( 'Temporary order cleanup could not delete order %d: %s', $order_id, $e->getMessage() ),
                        'warning'
                    );
                }
            endforeach;
        } while ( count( $order_ids ) === $batch_size );

        // Log the runs that deleted something, failed or stopped early.
        if ( ! $deleted && ! $failed && 'done' === $stopped )
            return;

        $reasons = array(
            'done'   => 'nothing left to delete',
            'limit'  => 'reached the per-run limit',
            'time'   => 'reached the time limit',
            'memory' => 'stopped near the memory limit',
        );

        $summary = $reasons[ $stopped ];

        if ( 'done' !== $stopped ) :
            $waiting  = wc_get_orders( array_merge( $args, array( 'limit' => 1, 'paginate' => true ) ) );
            $summary .= sprintf( ', %d still to check', is_object( $waiting ) ? (int) $waiting->total : 0 );
        endif;

        WC_FastSpring::log(
            sprintf(
                'Temporary order cleanup: deleted %1$d in %2$.1f s (peak memory %3$d MB); kept %4$d with a payment record and %5$d in flight; %6$d failed; %7$s.',
                $deleted,
                microtime( true ) - $started,
                (int) round( memory_get_peak_usage( true ) / MB_IN_BYTES ),
                $paid,
                $in_flight,
                $failed,
                $summary
            ),
            ( 'memory' === $stopped || $failed ) ? 'warning' : 'notice'
        );
    }

    /**
     * Redeem the gift cards
     *
     * @param WC_Order $order
     * @return void
     */
    private function redeem_gift_cards($order) {
        global $pw_gift_cards_redeeming;
        if ( ! $pw_gift_cards_redeeming )
            return;

        $pw_gift_cards_redeeming->debit_gift_cards( $order->get_id(), $order, "order_id: {$order->get_id()} processing" );
    }


    /**
     * Apply discounts, gift cards, and coupons to the order
     *
     * @param WC_Order $order
     * 
     * @return void
     * 
     */
    private function apply_discounts_to_order( $order ) {
        // Apply WooCommerce coupons stored in temp order meta
        $temp_order_data = $order->get_meta( '_fs_temp_order_data', true );
        if (
            isset( $temp_order_data['applied_coupons'] ) &&
            is_array( $temp_order_data['applied_coupons'] )
        ) :
            foreach ( $temp_order_data['applied_coupons'] as $code ) :
                $order->apply_coupon( $code );
            endforeach;
        endif;

        /**
         * Apply Discounts to Order Action
         * 
         * @param WC_Order $order - The Order Object
         * @param array $args - Additional arguments
         * 
         * @hook action wc_fs_apply_discounts_to_order
         */
        do_action( 'wc_fs_apply_discounts_to_order', $order, array() );

        // Calculate totals again to ensure discounts are applied
        $order->calculate_totals();
    }

    /**
     * Update Order with Customer Data
     * 
     * @param WC_Order $order - The Order Object
     * @param array $form_data - The Checkout Form Data
     * 
     * @return void
     */
    public function update_order_with_customer_data( $order, $form_data ) {
        // Update the order with the full details
        if ( isset( $form_data['billing_first_name'] ) )
            $order->set_billing_first_name( $form_data['billing_first_name'] );

        if ( isset( $form_data['billing_last_name'] ) )
            $order->set_billing_last_name( $form_data['billing_last_name'] );

        if ( isset( $form_data['billing_email'] ) )
            $order->set_billing_email( $form_data['billing_email'] );

        if ( isset( $form_data['billing_company'] ) )
            $order->set_billing_company( $form_data['billing_company'] );

        if ( isset( $form_data['billing_country'] ) )
            $order->set_billing_country( $form_data['billing_country'] );

        if ( isset( $form_data['billing_state'] ) )
            $order->set_billing_state( $form_data['billing_state'] );

        if ( isset( $form_data['billing_city'] ) )
            $order->set_billing_city( $form_data['billing_city'] );

        if ( isset( $form_data['billing_postcode'] ) )
            $order->set_billing_postcode( $form_data['billing_postcode'] );

        if ( isset( $form_data['billing_address_1'] ) )
            $order->set_billing_address_1( $form_data['billing_address_1'] );

        if ( isset( $form_data['billing_address_2'] ) )
            $order->set_billing_address_2( $form_data['billing_address_2'] );

        if ( isset( $form_data['billing_phone'] ) )
            $order->set_billing_phone( $form_data['billing_phone'] );

        if ( isset( $form_data['shipping_first_name'] ) )
            $order->set_shipping_first_name( $form_data['shipping_first_name'] );

        if ( isset( $form_data['shipping_last_name'] ) )
            $order->set_shipping_last_name( $form_data['shipping_last_name'] );

        if ( isset( $form_data['shipping_company'] ) )
            $order->set_shipping_company( $form_data['shipping_company'] );

        if ( isset( $form_data['shipping_country'] ) )
            $order->set_shipping_country( $form_data['shipping_country'] );

        if ( isset( $form_data['shipping_state'] ) )
            $order->set_shipping_state( $form_data['shipping_state'] );

        if ( isset( $form_data['shipping_city'] ) )
            $order->set_shipping_city( $form_data['shipping_city'] );

        if ( isset( $form_data['shipping_postcode'] ) )
            $order->set_shipping_postcode( $form_data['shipping_postcode'] );

        if ( isset( $form_data['shipping_address_1'] ) )
            $order->set_shipping_address_1( $form_data['shipping_address_1'] );

        if ( isset( $form_data['shipping_address_2'] ) )
            $order->set_shipping_address_2( $form_data['shipping_address_2'] );

        if ( isset( $form_data['shipping_phone'] ) )
            $order->set_shipping_phone( $form_data['billing_phone'] );

        if ( isset( $form_data['customer_note'] ) )
            $order->set_customer_note( $form_data['customer_note'] );

        if ( isset( $form_data['payment_method'] ) )
            $order->set_payment_method( $form_data['payment_method'] );

        if ( isset( $form_data['payment_method_title'] ) )
            $order->set_payment_method_title( $form_data['payment_method_title'] );

        // Ensure the order is associated with the current logged-in user
        $this->ensure_order_customer_is_current_user( $order );
    }

    /**
     * Create Actual Order Callback
     * 
     * @return void
     * 
     * @hook wp_ajax_wc_fs_create_actual_order
     * @hook wp_ajax_nopriv_wc_fs_create_actual_order
     */
    public function create_actual_order() {
        // Verify nonce
        if (
            ! isset( $_POST['nonce'] ) ||
            ! wp_verify_nonce( $_POST['nonce'], 'wc-fastspring-create-actual-order' )
        ) :
            wp_send_json_error( 'Invalid nonce' );
            return;
        endif;

        // Retrieve the order ID from the session
        $order_id = WC()->session->get( 'order_awaiting_payment' );

        // A customer who paid on another page, such as PayPal's, comes back to a newly loaded checkout. If the
        // webhook was faster, WooCommerce has already emptied the cart and dropped the order from the session.
        $dropped = ! $order_id;

        if ( $dropped && isset( $_POST['fastspring_order_id'] ) )
            $order_id = $this->find_order_by_reference( sanitize_text_field( wp_unslash( $_POST['fastspring_order_id'] ) ) );

        WC()->session->set('current_order', $order_id);

        if ( ! $order_id ) :
            wp_send_json_error( 'Order ID not found in session' );
            return;
        endif;

        // Unserialize the form data.
        parse_str( $_POST['form_data'], $form_data );

        // Retrieve the order object
        $order = wc_get_order( $order_id );

        if ( ! $order ) :
            wp_send_json_error( 'Order not found' );
            return;
        endif;

        // Create Response. The receipt's address is for a page whose next request fails.
        $response = array(
            'result'       => 'success',
            'order_id'     => $order_id,
            'redirect_url' => WC_Gateway_FastSpring_Handler::get_return_url( $order ),
        );

        // FastSpring can report the same payment twice. The order is converted only once.
        if ( $dropped && ! self::is_temp_order( $order ) ) :
            wp_send_json_success( $response );
            return;
        endif;

        // Update the order with the customer data
        $this->update_order_with_customer_data( $order, $form_data );

        // Set Order Created Via
        $order->set_created_via( 'checkout' );

        // Apply discounts
        $this->apply_discounts_to_order( $order );

        // Clean up applied discounts session variable
        WC()->session->set( 'wc_fs_applied_discounts', null );

        // Remove the temporary order flag
        $order->delete_meta_data( '_is_temp_order' );

        // Remove temporary order data
        $order->delete_meta_data( '_fs_temp_order_data' );

        // VAL-882: Clean up the FS checkout timestamp that VAL-879 writes in
        // create_temp_order(). Once the temp order has been converted to an
        // actual order the cron exemption no longer applies — leaving the meta
        // behind clutters completed orders with stale data.
        $order->delete_meta_data( '_fs_checkout_started_at' );

        // Calculate totals
        $order->calculate_totals();

        // Clear the order from the session
        WC()->session->set( 'order_awaiting_payment', null );


        // Add FastSpring Order ID to WooCommerce Order
        if ( isset( $_POST['fastspring_order_id'] ) ) :
            $fastspring_order_id = sanitize_text_field( $_POST['fastspring_order_id'] );

            // Add FastSpring Order ID as order meta data
            $order->update_meta_data( '_fastspring_order_id', $fastspring_order_id );

            // Add FastSpring Order ID as order note
            $order->add_order_note( 'FastSpring Order ID: ' . $fastspring_order_id );
        endif;

        /**
         * Create Order Action
         * 
         * @param WC_Order $order - The Order Object
         * @param array $form_data - The Checkout Form Data
         * @param array $args - Additional arguments
         * 
         * @hook action wc_fastspring_create_order
         */
        do_action( 'wc_fastspring_create_order', $order, $form_data, array() );

        // Add an order note.
        $order->add_order_note( 'Temporary Order converted to Actual Order.' );

        // Save the order
        $order->save();

        wp_send_json_success( $response );
    }

    /**
     * Find Order By Reference
     *
     * @param string $reference - The FastSpring order reference, which is the transaction ID of a paid order
     *
     * @return int|null - The ID of the logged-in customer's order with this payment, or null
     */
    private function find_order_by_reference( $reference ) {
        if ( ! is_user_logged_in() || '' === $reference )
            return null;

        $order_ids = wc_get_orders( array(
            'type'           => 'shop_order',
            'customer_id'    => get_current_user_id(),
            'payment_method' => 'fastspring',
            'transaction_id' => $reference,
            'limit'          => 1,
            'return'         => 'ids',
        ) );

        return $order_ids ? (int) $order_ids[0] : null;
    }


}

WC_Gateway_FastSpring_Orders::get_instance();