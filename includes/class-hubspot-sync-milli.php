<?php
/**
 * Main plugin class
 *
 * @package HubSpot_Sync_Milli
 * @since 1.0.0
 */

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class HubSpot_Sync_Milli {
    
    /**
     * Single instance
     */
    private static $instance = null;
    
    /**
     * Plugin settings
     */
    private $settings;
    
    /**
     * HubSpot client
     */
    private $hubspot_client;
    
    /**
     * Get singleton instance
     */
    public static function get_instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * Constructor
     */
    private function __construct() {
        $this->settings = get_option( 'hubspot_sync_milli_settings', array() );
        $this->init();
    }
    
    /**
     * Initialize plugin
     */
    private function init() {
        // Load dependencies
        $this->load_dependencies();
        
        // Initialize HubSpot client if API token is available
        if ( ! empty( $this->settings['api_token'] ) ) {
            $this->init_hubspot_client();
        }
        
        // Hook into WordPress
        add_action( 'init', array( $this, 'init_hooks' ), 10 );
        add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
        add_action( 'admin_init', array( $this, 'register_settings' ) );
        add_action( 'admin_init', array( $this, 'handle_settings_redirect' ) );
        
        // WooCommerce hooks
        add_action( 'woocommerce_checkout_order_processed', array( $this, 'on_order_processed' ), 20, 3 );
        add_action( 'woocommerce_order_status_changed', array( $this, 'on_order_status_changed' ), 10, 4 );
        
        // Custom checkout fields. The simple checkout class always handles the
        // materna_admin Station ID field and checks the referral question's
        // settings itself; the full checkout fields only load when enabled.
        $use_simple_checkout = defined( 'HUBSPOT_SYNC_MILLI_USE_SIMPLE_CHECKOUT' ) && HUBSPOT_SYNC_MILLI_USE_SIMPLE_CHECKOUT;
        if ( $use_simple_checkout || ! empty( $this->settings['enable_checkout_fields'] ) ) {
            add_action( 'woocommerce_after_order_notes', array( $this, 'add_checkout_fields' ) );
            add_action( 'woocommerce_checkout_update_order_meta', array( $this, 'save_checkout_fields' ) );
        }

        // VA Station ID: required at checkout for materna_admin, editable on the order screen
        add_action( 'woocommerce_checkout_process', array( $this, 'validate_station_id' ) );
        add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'render_admin_station_id' ) );
        add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save_admin_station_id' ), 20 );
        
        // Async processing
        add_action( 'hubspot_sync_milli_cron', array( $this, 'process_sync' ) );
        
        // Device sync hook
        add_action( 'hubspot_sync_milli_add_serial_numbers', array( $this, 'update_hubspot_device_data' ) );
        add_action( 'hubspot_sync_milli_process_serial_number', array( $this, 'process_single_serial_number' ), 10, 2 );
        add_action( 'woocommerce_order_item_add_action', array( $this, 'on_order_item_added' ), 10, 3 );
        
        // Monitor ShipHero serial number updates with storage-specific hooks.
        if ( $this->is_hpos_enabled() ) {
            add_action( 'woocommerce_after_order_object_save', array( $this, 'on_order_object_saved' ), 10, 2 );
        } else {
            add_action( 'updated_post_meta', array( $this, 'on_order_meta_updated_legacy' ), 10, 4 );
        }
        
        // Admin order actions
        add_filter( 'woocommerce_order_actions', array( $this, 'add_order_actions' ) );
        add_action( 'woocommerce_order_action_hubspot_sync_milli_sync', array( $this, 'manual_sync_order' ) );
        add_action( 'woocommerce_order_action_hubspot_sync_milli_sync_devices', array( $this, 'manual_sync_devices' ) );
        
        // AJAX endpoints
        add_action( 'wp_ajax_hubspot_sync_milli_test_connection', array( $this, 'test_connection' ) );
        add_action( 'admin_post_hubspot_sync_milli_cleanup_serial_duplicates', array( $this, 'handle_cleanup_serial_duplicates' ) );
        
        // Add scripts and styles
        add_action( 'admin_enqueue_scripts', array( $this, 'admin_scripts' ) );
        add_action( 'wp_enqueue_scripts', array( $this, 'frontend_scripts' ) );
    }
    
    /**
     * Load dependencies
     */
    private function load_dependencies() {
        
        // Load admin classes
        require_once HUBSPOT_SYNC_MILLI_PLUGIN_DIR . 'includes/class-admin-settings.php';
        require_once HUBSPOT_SYNC_MILLI_PLUGIN_DIR . 'includes/class-hubspot-api.php';
        
        // Load checkout fields class based on configuration
        if ( defined( 'HUBSPOT_SYNC_MILLI_USE_SIMPLE_CHECKOUT' ) && HUBSPOT_SYNC_MILLI_USE_SIMPLE_CHECKOUT ) {
            require_once HUBSPOT_SYNC_MILLI_PLUGIN_DIR . 'includes/class-checkout-fields-simple.php';
        } else {
            require_once HUBSPOT_SYNC_MILLI_PLUGIN_DIR . 'includes/class-checkout-fields.php';
        }
        
        require_once HUBSPOT_SYNC_MILLI_PLUGIN_DIR . 'includes/class-order-types.php';
        require_once HUBSPOT_SYNC_MILLI_PLUGIN_DIR . 'includes/class-sync-manager.php';
        require_once HUBSPOT_SYNC_MILLI_PLUGIN_DIR . 'includes/class-serial-number-manager.php';
        require_once HUBSPOT_SYNC_MILLI_PLUGIN_DIR . 'includes/class-abandoned-cart-tracker.php';
        
        // Load vendor autoloader if exists (for HubSpot SDK)
        $autoload_file = HUBSPOT_SYNC_MILLI_PLUGIN_DIR . 'vendor/autoload.php';
        if ( file_exists( $autoload_file ) ) {
            require_once $autoload_file;
        }
    }
    
    /**
     * Initialize HubSpot client
     */
    private function init_hubspot_client() {
        if ( ! class_exists( 'HubSpot\Factory' ) ) {
            $this->log_error( 'HubSpot SDK not available: HubSpot\Factory class not found. Please ensure vendor/autoload.php is loaded and HubSpot SDK is installed.' );
            return;
        }
        
        if ( empty( $this->settings['api_token'] ) ) {
            $this->log_error( 'Cannot initialize HubSpot client: API token is empty' );
            return;
        }
        
        try {
            $this->hubspot_client = HubSpot\Factory::createWithAccessToken( $this->settings['api_token'] );
            $this->log_debug( 'HubSpot client initialized successfully' );
        } catch ( Exception $e ) {
            $this->log_error( 'Failed to initialize HubSpot client: ' . $e->getMessage() );
        }
    }
    
    /**
     * Initialize hooks
     */
    public function init_hooks() {
        // Initialize abandoned cart tracker
        if ( class_exists( 'HubSpot_Sync_Milli_Abandoned_Cart_Tracker' ) ) {
            new HubSpot_Sync_Milli_Abandoned_Cart_Tracker();
        }
        
        // Add any additional hooks that need to run after init
    }
    
    /**
     * Add admin menu
     */
    public function add_admin_menu() {
        add_submenu_page(
            'woocommerce',
            __( 'HubSpot Sync - Milli', 'hubspot-sync-milli' ),
            __( 'HubSpot Sync', 'hubspot-sync-milli' ),
            'manage_options',
            'hubspot-sync-milli',
            array( $this, 'admin_page' )
        );
    }
    
    /**
     * Register settings
     */
    public function register_settings() {
        // Register the setting
        register_setting( 
            'hubspot_sync_milli_settings_group', 
            'hubspot_sync_milli_settings', 
            array(
                'sanitize_callback' => array( $this, 'sanitize_settings' )
            )
        );
        
        // Register sections for each tab
        add_settings_section(
            'hubspot_sync_milli_general',
            '',
            '__return_false',
            'hubspot_sync_milli_general'
        );
        
        add_settings_section(
            'hubspot_sync_milli_contact_sync',
            '',
            '__return_false',
            'hubspot_sync_milli_contact_sync'
        );
        
        add_settings_section(
            'hubspot_sync_milli_deal_sync',
            '',
            '__return_false',
            'hubspot_sync_milli_deal_sync'
        );
        
        add_settings_section(
            'hubspot_sync_milli_advanced',
            '',
            '__return_false',
            'hubspot_sync_milli_advanced'
        );
    }
    
    /**
     * Handle settings page redirect to maintain active tab
     */
    public function handle_settings_redirect() {
        // Check if we're processing our settings
        if ( isset( $_GET['settings-updated'] ) && 
             isset( $_GET['page'] ) && 
             $_GET['page'] === 'hubspot-sync-milli' ) {
            
            // Get the active tab from POST data or URL parameter
            $active_tab = 'general';
            if ( isset( $_POST['current_tab'] ) ) {
                $active_tab = sanitize_text_field( $_POST['current_tab'] );
            } elseif ( isset( $_GET['tab'] ) ) {
                $active_tab = sanitize_text_field( $_GET['tab'] );
            }
            
            // Remove settings-updated to prevent duplicate notifications
            $redirect_url = remove_query_arg( 'settings-updated' );
            $redirect_url = add_query_arg( array(
                'page' => 'hubspot-sync-milli',
                'tab' => $active_tab,
                'updated' => '1'
            ), admin_url( 'admin.php' ) );
            
            wp_redirect( $redirect_url );
            exit;
        }
        
        // Show custom success message
        if ( isset( $_GET['updated'] ) && $_GET['updated'] === '1' && 
             isset( $_GET['page'] ) && $_GET['page'] === 'hubspot-sync-milli' ) {
            add_action( 'admin_notices', array( $this, 'settings_updated_notice' ) );
        }
    }
    
    /**
     * Display custom settings updated notice
     */
    public function settings_updated_notice() {
        ?>
        <div class="notice notice-success is-dismissible">
            <p><?php esc_html_e( 'Settings saved successfully.', 'hubspot-sync-milli' ); ?></p>
        </div>
        <?php
    }
    
    /**
     * Settings page
     */
    public function admin_page() {
        if ( ! class_exists( 'HubSpot_Sync_Milli_Admin_Settings' ) ) {
            return;
        }
        
        $admin_settings = new HubSpot_Sync_Milli_Admin_Settings( $this->settings );
        $admin_settings->render_page();
    }
    
    /**
     * Sanitize settings
     */
    public function sanitize_settings( $input ) {
        // Start with existing settings to preserve values from other tabs
        $existing_settings = get_option( 'hubspot_sync_milli_settings', array() );
        $sanitized = $existing_settings;
        
        // Determine which tab is being saved
        $active_tab = isset( $input['_active_tab'] ) ? $input['_active_tab'] : 'general';
        
        // Only update fields that are actually present in the input
        // This allows each tab to only update its own fields
        
        // General tab fields
        if ( isset( $input['api_token'] ) ) {
            $sanitized['api_token'] = sanitize_text_field( $input['api_token'] );
        }
        if ( isset( $input['site_environment'] ) ) {
            $sanitized['site_environment'] = sanitize_text_field( $input['site_environment'] );
        }
        if ( isset( $input['site_prefix'] ) ) {
            $sanitized['site_prefix'] = sanitize_text_field( $input['site_prefix'] );
        }
        if ( isset( $input['owner_id'] ) ) {
            $sanitized['owner_id'] = sanitize_text_field( $input['owner_id'] );
        }
        if ( isset( $input['deal_pipeline'] ) ) {
            $sanitized['deal_pipeline'] = sanitize_text_field( $input['deal_pipeline'] );
        }
        
        // Handle debug logging checkbox for general tab
        if ( $active_tab === 'general' ) {
            $sanitized['debug_logging'] = ! empty( $input['debug_logging'] );
        } elseif ( isset( $input['debug_logging'] ) ) {
            $sanitized['debug_logging'] = ! empty( $input['debug_logging'] );
        }
        
        // Deal stages - only update if present
        if ( isset( $input['deal_stages'] ) && is_array( $input['deal_stages'] ) ) {
            $sanitized['deal_stages'] = array();
            foreach ( $input['deal_stages'] as $key => $value ) {
                $sanitized['deal_stages'][ sanitize_key( $key ) ] = sanitize_text_field( $value );
            }
        }
        
        // Contact field mapping - only update if present  
        if ( isset( $input['contact_field_mapping'] ) && is_array( $input['contact_field_mapping'] ) ) {
            $sanitized['contact_field_mapping'] = array();
            foreach ( $input['contact_field_mapping'] as $key => $value ) {
                $sanitized['contact_field_mapping'][ sanitize_key( $key ) ] = sanitize_text_field( $value );
            }
        }
        
        // Handle contact sync checkbox for contact-sync tab
        if ( $active_tab === 'contact-sync' ) {
            $sanitized['sync_contact_fields'] = ! empty( $input['sync_contact_fields'] );
        } elseif ( isset( $input['sync_contact_fields'] ) ) {
            $sanitized['sync_contact_fields'] = ! empty( $input['sync_contact_fields'] );
        }
        
        // Handle checkout fields checkbox for contact-sync tab
        if ( $active_tab === 'contact-sync' ) {
            $sanitized['enable_checkout_fields'] = ! empty( $input['enable_checkout_fields'] );
        } elseif ( isset( $input['enable_checkout_fields'] ) ) {
            $sanitized['enable_checkout_fields'] = ! empty( $input['enable_checkout_fields'] );
        }
        
        // Handle deal sync checkbox for deal-sync tab  
        if ( $active_tab === 'deal-sync' ) {
            $sanitized['sync_deal_fields'] = ! empty( $input['sync_deal_fields'] );
        } elseif ( isset( $input['sync_deal_fields'] ) ) {
            $sanitized['sync_deal_fields'] = ! empty( $input['sync_deal_fields'] );
        }
        
        // Association IDs - only update if present
        if ( isset( $input['association_ids'] ) && is_array( $input['association_ids'] ) ) {
            $sanitized['association_ids'] = array();
            foreach ( $input['association_ids'] as $key => $value ) {
                $sanitized['association_ids'][ sanitize_key( $key ) ] = sanitize_text_field( $value );
            }
        }
        
        // Serial numbers folder ID
        if ( isset( $input['serial_numbers_folder_id'] ) ) {
            $sanitized['serial_numbers_folder_id'] = sanitize_text_field( $input['serial_numbers_folder_id'] );
        }
        
        // Sync triggers - only update if present
        if ( isset( $input['sync_on_status_change'] ) && is_array( $input['sync_on_status_change'] ) ) {
            $sanitized['sync_on_status_change'] = array();
            foreach ( $input['sync_on_status_change'] as $status ) {
                $sanitized['sync_on_status_change'][] = sanitize_text_field( $status );
            }
        }
        
        // Clean up the internal field
        unset( $sanitized['_active_tab'] );
        
        return $sanitized;
    }
    
    /**
     * Handle order processed
     */
    public function on_order_processed( $order_id, $posted_data, $order ) {
        // Ensure HubSpot client is initialized if not already
        if ( empty( $this->hubspot_client ) && ! empty( $this->settings['api_token'] ) ) {
            $this->init_hubspot_client();
        }
        
        if ( ! $this->should_sync() ) {
            return;
        }
        
        $this->schedule_sync( $order_id, 'order_processed' );
    }
    
    /**
     * Handle order status change
     */
    public function on_order_status_changed( $order_id, $old_status, $new_status, $order ) {
        // Ensure HubSpot client is initialized if not already
        if ( empty( $this->hubspot_client ) && ! empty( $this->settings['api_token'] ) ) {
            $this->init_hubspot_client();
        }
        
        if ( ! $this->should_sync() ) {
            $this->log_debug( "Order {$order_id} status changed to {$new_status} but sync skipped. API token: " . ( ! empty( $this->settings['api_token'] ) ? 'set' : 'not set' ) . ", HubSpot client: " . ( ! empty( $this->hubspot_client ) ? 'initialized' : 'not initialized' ) );
            return;
        }
        
        $sync_statuses = $this->settings['sync_on_status_change'] ?? array( 'processing', 'completed', 'pending-payment', 'on-hold' );
        
        if ( in_array( $new_status, $sync_statuses, true ) ) {
            $this->log_debug( "Order {$order_id} status changed to {$new_status}. Scheduling sync." );
            $this->schedule_sync( $order_id, 'status_change' );
        }
    }
    
    /**
     * Add checkout fields
     */
    public function add_checkout_fields( $checkout ) {
        $class_name = defined( 'HUBSPOT_SYNC_MILLI_USE_SIMPLE_CHECKOUT' ) && HUBSPOT_SYNC_MILLI_USE_SIMPLE_CHECKOUT 
            ? 'HubSpot_Sync_Milli_Checkout_Fields_Simple' 
            : 'HubSpot_Sync_Milli_Checkout_Fields';
            
        if ( ! class_exists( $class_name ) ) {
            return;
        }
        
        $checkout_fields = new $class_name( $this->settings );
        $checkout_fields->render_fields( $checkout );
    }
    
    /**
     * Save checkout fields
     */
    public function save_checkout_fields( $order_id ) {
        $class_name = defined( 'HUBSPOT_SYNC_MILLI_USE_SIMPLE_CHECKOUT' ) && HUBSPOT_SYNC_MILLI_USE_SIMPLE_CHECKOUT 
            ? 'HubSpot_Sync_Milli_Checkout_Fields_Simple' 
            : 'HubSpot_Sync_Milli_Checkout_Fields';
            
        if ( ! class_exists( $class_name ) ) {
            return;
        }
        
        $checkout_fields = new $class_name( $this->settings );
        $checkout_fields->save_fields( $order_id );
    }
    
    /**
     * Require a Station ID at checkout for materna_admin users.
     */
    public function validate_station_id() {
        if ( ! HubSpot_Sync_Milli_Order_Types::user_requires_station_id() ) {
            return;
        }

        $station_id = isset( $_POST['va_station_id'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['va_station_id'] ) ) ) : '';

        if ( '' === $station_id ) {
            wc_add_notice( __( 'Please enter the Station ID for this order.', 'hubspot-sync-milli' ), 'error' );
        }
    }

    /**
     * Show an editable Station ID field on the admin order screen for VA orders.
     *
     * @param WC_Order $order
     */
    public function render_admin_station_id( $order ) {
        $station_id = HubSpot_Sync_Milli_Order_Types::get_order_station_id( $order );
        $customer   = $order->get_customer_id() ? get_userdata( $order->get_customer_id() ) : null;

        if ( '' === $station_id
            && ! ( $customer && HubSpot_Sync_Milli_Order_Types::user_requires_station_id( $customer ) )
            && HubSpot_Sync_Milli_Order_Types::DEAL_TYPE_VA !== HubSpot_Sync_Milli_Order_Types::get_order_deal_type( $order )
        ) {
            return;
        }

        wp_nonce_field( 'hubspot_sync_milli_station_id', 'hubspot_sync_milli_station_id_nonce' );
        ?>
        <p class="form-field form-field-wide">
            <label for="hubspot_sync_milli_va_station_id"><?php esc_html_e( 'VA Station ID', 'hubspot-sync-milli' ); ?></label>
            <input type="text" id="hubspot_sync_milli_va_station_id" name="hubspot_sync_milli_va_station_id" value="<?php echo esc_attr( $station_id ); ?>" />
            <span class="description"><?php esc_html_e( 'After changing it, run "Sync to HubSpot" to update the deal\'s company.', 'hubspot-sync-milli' ); ?></span>
        </p>
        <?php
    }

    /**
     * Save the Station ID edited on the admin order screen.
     *
     * @param int $order_id
     */
    public function save_admin_station_id( $order_id ) {
        if ( ! isset( $_POST['hubspot_sync_milli_station_id_nonce'], $_POST['hubspot_sync_milli_va_station_id'] )
            || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['hubspot_sync_milli_station_id_nonce'] ) ), 'hubspot_sync_milli_station_id' )
            || ! current_user_can( 'edit_shop_orders' )
        ) {
            return;
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }

        $station_id = trim( sanitize_text_field( wp_unslash( $_POST['hubspot_sync_milli_va_station_id'] ) ) );

        if ( $station_id !== HubSpot_Sync_Milli_Order_Types::get_order_station_id( $order ) ) {
            $order->update_meta_data( HubSpot_Sync_Milli_Order_Types::STATION_META_KEY, $station_id );
            $order->save();
        }
    }

    /**
     * Add order actions
     */
    public function add_order_actions( $actions ) {
        $actions['hubspot_sync_milli_sync'] = __( 'Sync to HubSpot', 'hubspot-sync-milli' );
        $actions['hubspot_sync_milli_sync_devices'] = __( 'Sync Devices to HubSpot', 'hubspot-sync-milli' );
        return $actions;
    }
    
    /**
     * Manual sync order
     */
    public function manual_sync_order( $order ) {
        if ( ! $this->should_sync() ) {
            return;
        }
        
        $order_id = $order->get_id();
        $this->process_sync( $order_id );
        
        // Add admin notice
        add_action( 'admin_notices', function() {
            echo '<div class="notice notice-success"><p>';
            echo esc_html__( 'Order synced to HubSpot successfully.', 'hubspot-sync-milli' );
            echo '</p></div>';
        } );
    }
    
    /**
     * Manual sync devices for an order
     */
    public function manual_sync_devices( $order ) {
        // Ensure HubSpot client is initialized if not already
        if ( empty( $this->hubspot_client ) && ! empty( $this->settings['api_token'] ) ) {
            $this->init_hubspot_client();
        }
        
        if ( ! $this->should_sync() ) {
            return;
        }
        
        $order_id = $order->get_id();
        $this->log_debug( "Manual device sync triggered for order {$order_id}" );
        
        // Get sync manager and sync devices
        $sync_manager = new HubSpot_Sync_Milli_Sync_Manager( $this->settings, $this->hubspot_client );
        $result = $sync_manager->sync_order_devices( $order );
        
        // Add admin notice based on result
        if ( $result && $result['success'] ) {
            add_action( 'admin_notices', function() use ( $result ) {
                echo '<div class="notice notice-success"><p>';
                echo esc_html( sprintf( __( 'Devices synced successfully: %s', 'hubspot-sync-milli' ), $result['message'] ) );
                echo '</p></div>';
            } );
            $this->log_debug( "Manual device sync completed successfully for order {$order_id}" );
        } else {
            add_action( 'admin_notices', function() use ( $result ) {
                echo '<div class="notice notice-error"><p>';
                echo esc_html( sprintf( __( 'Device sync failed: %s', 'hubspot-sync-milli' ), $result['message'] ?? 'Unknown error' ) );
                echo '</p></div>';
            } );
            $this->log_error( "Manual device sync failed for order {$order_id}: " . ( $result['message'] ?? 'Unknown error' ) );
        }
    }

    /**
     * Handle one-time cleanup request for duplicate serial numbers.
     */
    public function handle_cleanup_serial_duplicates() {
        if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Insufficient permissions to run serial cleanup.', 'hubspot-sync-milli' ) );
        }

        check_admin_referer( 'hubspot_sync_milli_cleanup_serial_duplicates' );

        $dry_run = isset( $_GET['dry_run'] ) && $_GET['dry_run'] === '1';
        $page = isset( $_GET['cleanup_page'] ) ? max( 1, absint( $_GET['cleanup_page'] ) ) : 1;

        $result = $this->cleanup_duplicate_serial_numbers( $dry_run, $page );

        $redirect_url = add_query_arg(
            array(
                'page' => 'hubspot-sync-milli',
                'tab' => 'advanced',
                'serial_cleanup' => 'done',
                'serial_cleanup_mode' => $dry_run ? 'dry-run' : 'apply',
                'serial_cleanup_has_more' => ! empty( $result['has_more'] ) ? '1' : '0',
                'serial_cleanup_next_page' => (int) ( $result['next_page'] ?? 1 ),
                'orders_scanned' => (int) $result['orders_scanned'],
                'orders_updated' => (int) $result['orders_updated'],
                'items_updated' => (int) $result['items_updated'],
                'duplicates_removed' => (int) $result['duplicates_removed'],
                'first_updated_order_number' => (string) ( $result['first_updated_order_number'] ?? '' ),
                'first_updated_order_date' => (string) ( $result['first_updated_order_date'] ?? '' ),
                'last_updated_order_number' => (string) ( $result['last_updated_order_number'] ?? '' ),
                'last_updated_order_date' => (string) ( $result['last_updated_order_date'] ?? '' ),
            ),
            admin_url( 'admin.php' )
        );

        wp_safe_redirect( $redirect_url );
        exit;
    }

    /**
     * One-time cleanup to remove duplicate serial numbers from historical orders.
     *
     * @param bool $dry_run When true, calculate changes without saving.
     * @param int  $start_page Results page to begin processing from.
    * @return array
     */
    private function cleanup_duplicate_serial_numbers( $dry_run = false, $start_page = 1 ) {
        $orders_scanned = 0;
        $orders_updated = 0;
        $items_updated = 0;
        $duplicates_removed = 0;
        $first_updated_order_number = '';
        $first_updated_order_date = '';
        $last_updated_order_number = '';
        $last_updated_order_date = '';
        $page = max( 1, (int) $start_page );
        $limit = (int) apply_filters( 'hubspot_sync_milli_cleanup_page_size', 10 );
        $max_orders_per_run = (int) apply_filters( 'hubspot_sync_milli_cleanup_max_orders_per_run', 40 );
        if ( $limit < 1 ) {
            $limit = 1;
        }
        if ( $max_orders_per_run < 1 ) {
            $max_orders_per_run = 1;
        }
        $processed_this_run = 0;
        $has_more = false;
        $hit_run_limit = false;

        while ( $processed_this_run < $max_orders_per_run ) {
            $order_ids = wc_get_orders(
                array(
                    'type' => 'shop_order',
                    'limit' => $limit,
                    'paged' => $page,
                    'orderby' => 'ID',
                    'order' => 'DESC',
                    // Do not restrict by order-level serial meta.
                    // Some affected orders only have duplicate item meta values.
                    'return' => 'ids',
                )
            );

            if ( empty( $order_ids ) ) {
                break;
            }

            foreach ( $order_ids as $order_id ) {
                if ( $processed_this_run >= $max_orders_per_run ) {
                    $has_more = true;
                    $hit_run_limit = true;
                    break;
                }

                $order = wc_get_order( $order_id );
                if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
                    continue;
                }

                $orders_scanned++;
                $processed_this_run++;
                $order_changed = false;
                $order_had_updates = false;

                $existing_serials_raw = (string) $order->get_meta( 'serial_numbers', true );
                $existing_serials = $this->normalize_serial_list( $existing_serials_raw );
                $unique_serials = array_values( array_unique( $existing_serials ) );

                if ( count( $existing_serials ) > count( $unique_serials ) ) {
                    $duplicates_removed += count( $existing_serials ) - count( $unique_serials );
                }

                $normalized_serials_value = empty( $unique_serials ) ? 'N/A' : implode( ',', $unique_serials );
                if ( $normalized_serials_value !== $existing_serials_raw ) {
                    if ( ! $dry_run ) {
                        $order->update_meta_data( 'serial_numbers', $normalized_serials_value );
                    }
                    $order_changed = true;
                    $order_had_updates = true;
                }

                foreach ( $order->get_items() as $item ) {
                    $item_serial_meta_values = $item->get_meta( 'Serial number', false );
                    $current_item_serials = $this->normalize_serial_list( $item_serial_meta_values );

                    if ( empty( $current_item_serials ) ) {
                        continue;
                    }

                    $unique_item_serials = array_values( array_unique( $current_item_serials ) );

                    if ( count( $current_item_serials ) <= count( $unique_item_serials ) ) {
                        continue;
                    }

                    $duplicates_removed += count( $current_item_serials ) - count( $unique_item_serials );

                    if ( ! $dry_run ) {
                        $item->delete_meta_data( 'Serial number' );
                        foreach ( $unique_item_serials as $serial_value ) {
                            $item->add_meta_data( 'Serial number', $serial_value );
                        }
                        $item->save();
                    }

                    $items_updated++;
                    $order_had_updates = true;
                }

                if ( $order_had_updates ) {
                    $order_number = (string) $order->get_order_number();
                    $order_date = $order->get_date_created();
                    $order_date_string = $order_date ? $order_date->date_i18n( 'Y-m-d H:i:s' ) : '';

                    if ( $first_updated_order_number === '' ) {
                        $first_updated_order_number = $order_number;
                        $first_updated_order_date = $order_date_string;
                    }

                    $last_updated_order_number = $order_number;
                    $last_updated_order_date = $order_date_string;
                    $orders_updated++;
                }

                if ( $order_changed ) {
                    if ( ! $dry_run ) {
                        $order->save();
                    }
                }

                unset( $order );
            }

            if ( count( $order_ids ) < $limit ) {
                break;
            }

            $page++;
            unset( $order_ids );

            if ( function_exists( 'gc_collect_cycles' ) ) {
                gc_collect_cycles();
            }
        }

        // If we stopped because this run reached its safety cap,
        // continuation is required even if the last processed page was full.
        if ( $processed_this_run >= $max_orders_per_run ) {
            $has_more = true;
            $hit_run_limit = true;
        }

        if ( $hit_run_limit ) {
            $this->log_debug( sprintf( 'Serial cleanup paused after safety limit (%d orders) at page %d.', $max_orders_per_run, $page ) );
        }

        $next_page = $page;

        if ( $dry_run ) {
            $this->log_debug( sprintf( 'Serial cleanup dry run complete. Orders scanned: %d, Orders that would be updated: %d, Items that would be updated: %d, Duplicates that would be removed: %d, Has more: %s, Next page: %d', $orders_scanned, $orders_updated, $items_updated, $duplicates_removed, $has_more ? 'yes' : 'no', $next_page ) );
        } else {
            $this->log_debug( sprintf( 'Serial cleanup complete. Orders scanned: %d, Orders updated: %d, Items updated: %d, Duplicates removed: %d, Has more: %s, Next page: %d', $orders_scanned, $orders_updated, $items_updated, $duplicates_removed, $has_more ? 'yes' : 'no', $next_page ) );
        }

        return array(
            'orders_scanned' => $orders_scanned,
            'orders_updated' => $orders_updated,
            'items_updated' => $items_updated,
            'duplicates_removed' => $duplicates_removed,
            'first_updated_order_number' => $first_updated_order_number,
            'first_updated_order_date' => $first_updated_order_date,
            'last_updated_order_number' => $last_updated_order_number,
            'last_updated_order_date' => $last_updated_order_date,
            'has_more' => $has_more,
            'next_page' => $next_page,
        );
    }

    /**
     * Normalize any serial representation into a clean serial array.
     *
     * @param mixed $serial_value Raw serial data.
     * @return array
     */
    private function normalize_serial_list( $serial_value ) {
        $raw_values = array();

        if ( is_array( $serial_value ) ) {
            foreach ( $serial_value as $value ) {
                $raw_values[] = $this->normalize_meta_serial_value( $value );
            }
        } else {
            $raw_values[] = $this->normalize_meta_serial_value( $serial_value );
        }

        $serials = array();
        foreach ( $raw_values as $raw_value ) {
            foreach ( explode( ',', (string) $raw_value ) as $serial ) {
                $serial = trim( $serial );
                if ( $serial === '' || strtoupper( $serial ) === 'N/A' ) {
                    continue;
                }
                $serials[] = $serial;
            }
        }

        return $serials;
    }
    
    /**
     * Schedule sync
     */
    private function schedule_sync( $order_id, $trigger = 'manual' ) {
        if ( ! wp_next_scheduled( 'hubspot_sync_milli_cron', array( $order_id, $trigger ) ) ) {
            wp_schedule_single_event( time() + 60, 'hubspot_sync_milli_cron', array( $order_id, $trigger ) );
        }
    }
    
    /**
     * Process sync
     */
    public function process_sync( $order_id, $trigger = 'manual' ) {
        // Ensure HubSpot client is initialized if not already
        if ( empty( $this->hubspot_client ) && ! empty( $this->settings['api_token'] ) ) {
            $this->init_hubspot_client();
        }
        
        if ( ! $this->should_sync() ) {
            $this->log_debug( "Sync for order {$order_id} skipped (trigger: {$trigger}). API token: " . ( ! empty( $this->settings['api_token'] ) ? 'set' : 'not set' ) . ", HubSpot client: " . ( ! empty( $this->hubspot_client ) ? 'initialized' : 'not initialized' ) );
            return;
        }
        
        if ( ! class_exists( 'HubSpot_Sync_Milli_Sync_Manager' ) ) {
            $this->log_error( "Sync manager class not found" );
            return;
        }
        
        $sync_manager = new HubSpot_Sync_Milli_Sync_Manager( $this->settings, $this->hubspot_client );
        $result = $sync_manager->sync_order( $order_id, $trigger );
        
        if ( $this->settings['debug_logging'] ?? false ) {
            $this->log_debug( "Sync completed for order {$order_id}: " . wp_json_encode( $result ) );
        }
        
        return $result;
    }
    
    /**
     * Check if sync should run
     */
    private function should_sync() {
        return ! empty( $this->settings['api_token'] ) && ! empty( $this->hubspot_client );
    }
    
    /**
     * Test HubSpot connection
     */
    public function test_connection() {
        // Verify nonce
        if ( ! wp_verify_nonce( $_POST['nonce'] ?? '', 'hubspot_sync_milli_test' ) ) {
            wp_die( 'Invalid nonce' );
        }
        
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Insufficient permissions' );
        }
        
        $api_token = sanitize_text_field( $_POST['api_token'] ?? '' );
        
        if ( empty( $api_token ) ) {
            wp_send_json_error( 'A HubSpot Service Key is required' );
        }
        
        // Test API connection
        if ( ! class_exists( 'HubSpot_Sync_Milli_HubSpot_API' ) ) {
            wp_send_json_error( 'HubSpot API class not found' );
        }
        
        $api = new HubSpot_Sync_Milli_HubSpot_API( array( 'api_token' => $api_token ) );
        $result = $api->test_connection();
        
        if ( $result['success'] ) {
            wp_send_json_success( $result );
        } else {
            wp_send_json_error( $result['message'] ?? 'Connection failed' );
        }
    }
    
    /**
     * Enqueue admin scripts
     */
    public function admin_scripts( $hook_suffix ) {
        if ( 'settings_page_hubspot-sync-milli' !== $hook_suffix ) {
            return;
        }
        
        wp_enqueue_script(
            'hubspot-sync-milli-admin',
            HUBSPOT_SYNC_MILLI_PLUGIN_URL . 'assets/js/admin.js',
            array( 'jquery' ),
            HUBSPOT_SYNC_MILLI_VERSION,
            true
        );
        
        wp_localize_script( 'hubspot-sync-milli-admin', 'hubspotSyncMilli', array(
            'ajax_url' => admin_url( 'admin-ajax.php' ),
            'nonce' => wp_create_nonce( 'hubspot_sync_milli_test' ),
            'strings' => array(
                'testing' => __( 'Testing connection...', 'hubspot-sync-milli' ),
                'success' => __( 'Connection successful!', 'hubspot-sync-milli' ),
                'error' => __( 'Connection failed.', 'hubspot-sync-milli' ),
            )
        ) );
        
        wp_enqueue_style(
            'hubspot-sync-milli-admin',
            HUBSPOT_SYNC_MILLI_PLUGIN_URL . 'assets/css/admin.css',
            array(),
            HUBSPOT_SYNC_MILLI_VERSION
        );
    }
    
    /**
     * Enqueue frontend scripts
     */
    public function frontend_scripts() {
        if ( ! is_checkout() ) {
            return;
        }
        
        wp_enqueue_script(
            'hubspot-sync-milli-checkout',
            HUBSPOT_SYNC_MILLI_PLUGIN_URL . 'assets/js/checkout.js',
            array( 'jquery' ),
            HUBSPOT_SYNC_MILLI_VERSION,
            true
        );
        
        wp_enqueue_style(
            'hubspot-sync-milli-checkout',
            HUBSPOT_SYNC_MILLI_PLUGIN_URL . 'assets/css/checkout.css',
            array(),
            HUBSPOT_SYNC_MILLI_VERSION
        );
    }
    
    /**
     * Handle device sync hook
     */
    public function update_hubspot_device_data( $date_range = null ) {
        $this->log_debug( 'Starting device sync process' );
        
        // Get sync manager
        $sync_manager = new HubSpot_Sync_Milli_Sync_Manager( $this->settings, $this->hubspot_client );
        
        // Determine date range (default to last 2 days like old plugin)
        if ( ! $date_range ) {
            $date_range = array(
                'start' => date( 'Y-m-d', strtotime( '-2 days' ) ),
                'end' => date( 'Y-m-d' )
            );
        }
        
        // Get orders with serial numbers from the specified date range
        $orders = wc_get_orders( array(
            'status' => array( 'wc-processing', 'wc-completed', 'wc-on-hold' ),
            'date_created' => $date_range['start'] . '...' . $date_range['end'],
            'meta_key' => 'serial_numbers',
            'meta_compare' => 'EXISTS',
            'limit' => -1
        ) );
        
        $this->log_debug( sprintf( 'Found %d orders with serial numbers for device sync', count( $orders ) ) );
        
        if ( empty( $orders ) ) {
            $this->log_debug( 'No orders with serial numbers found for sync' );
            return;
        }
        
        $synced_orders = 0;
        $error_count = 0;
        
        foreach ( $orders as $order ) {
            try {
                $result = $sync_manager->sync_order_devices( $order );
                
                if ( $result && $result['success'] ) {
                    $synced_orders++;
                    $this->log_debug( sprintf( 'Successfully synced devices for order %d', $order->get_id() ) );
                } else if ( $result ) {
                    $error_count++;
                    $this->log_error( sprintf( 'Device sync failed for order %d: %s', $order->get_id(), $result['message'] ) );
                }
                
                // Rate limiting delay
                usleep( 100000 ); // 100ms
                
            } catch ( Exception $e ) {
                $error_count++;
                $this->log_error( sprintf( 'Device sync exception for order %d: %s', $order->get_id(), $e->getMessage() ) );
            }
        }
        
        $this->log_debug( sprintf( 'Device sync completed. Success: %d, Errors: %d', $synced_orders, $error_count ) );
    }
    
    /**
     * Update device company association when company is linked to order
     */
    public function update_device_company_association( $order_id, $company_id ) {
        $sync_manager = new HubSpot_Sync_Milli_Sync_Manager( $this->settings, $this->hubspot_client );
        return $sync_manager->update_device_company_association( $order_id, $company_id );
    }
    
    /**
     * Process a single serial number for an order
     * This hook allows external systems to add serial numbers to orders
     */
    public function process_single_serial_number( $order_id, $serial_number ) {
        // Ensure HubSpot client is initialized if not already
        if ( empty( $this->hubspot_client ) && ! empty( $this->settings['api_token'] ) ) {
            $this->init_hubspot_client();
        }
        
        if ( ! $this->should_sync() ) {
            $this->log_debug( "Serial number processing skipped for {$serial_number} on order {$order_id}. HubSpot sync disabled." );
            return;
        }
        
        $this->log_debug( "Processing single serial number {$serial_number} for order {$order_id}" );
        
        $sync_manager = new HubSpot_Sync_Milli_Sync_Manager( $this->settings, $this->hubspot_client );
        
        $result = $sync_manager->update_serial_number( $order_id, $serial_number );
        
        if ( $result ) {
            $this->mark_serial_number_processed( $order_id, $serial_number );
            $this->log_debug( "Successfully processed serial number {$serial_number} for order {$order_id}" );
        } else {
            $this->log_error( "Failed to process serial number {$serial_number} for order {$order_id}" );
        }
        
        return $result;
    }
    
    /**
     * Handle when order items are added (hook for external systems)
     */
    public function on_order_item_added( $item_id, $item, $order_id ) {
        // This hook can be used by external systems to trigger serial number processing
        // when new items are added to orders
        
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }
        
        $product_name = $item->get_name();
        
        // Check if this is a device product that needs serial number processing
        if ( HubSpot_Sync_Milli_Order_Types::is_device_item( $item ) ) {
            $this->log_debug( "Milli product added to order {$order_id}, item {$item_id}" );
            
            // Hook for external systems to add serial numbers
            do_action( 'hubspot_sync_milli_milli_product_added', $order_id, $item_id, $product_name );
        }
    }
    
    /**
     * Monitor order saves to detect ShipHero serial number updates.
     *
     * @param WC_Order $order WooCommerce order object.
     * @param mixed $data_store WooCommerce order data store.
     */
    public function on_order_object_saved( $order, $data_store ) {
        if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
            return;
        }

        $meta_value = $order->get_meta( 'serial_numbers', true );
        if ( empty( $meta_value ) ) {
            return;
        }

        $this->process_order_serial_numbers_meta( $order, $meta_value );
    }

    /**
     * Monitor legacy post meta updates to detect ShipHero serial number updates.
     *
     * @param int $meta_id Meta ID.
     * @param int $object_id Object (order) ID.
     * @param string $meta_key Updated meta key.
     * @param mixed $meta_value Updated meta value.
     */
    public function on_order_meta_updated_legacy( $meta_id, $object_id, $meta_key, $meta_value ) {
        if ( 'serial_numbers' !== $meta_key ) {
            return;
        }

        $order = wc_get_order( $object_id );
        if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
            return;
        }

        $this->process_order_serial_numbers_meta( $order, (string) $meta_value );
    }

    /**
     * Check whether WooCommerce HPOS custom order tables are enabled.
     *
     * @return bool
     */
    private function is_hpos_enabled() {
        if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' ) && method_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil', 'custom_orders_table_usage_is_enabled' ) ) {
            return \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
        }

        return false;
    }

    /**
     * Process serial number meta values and trigger device sync.
     *
     * @param WC_Order $order WooCommerce order object.
     * @param string $meta_value Serial numbers meta value.
     */
    private function process_order_serial_numbers_meta( $order, $meta_value ) {
        $order_id = $order->get_id();

        // Skip if HubSpot sync is disabled
        if ( ! $this->should_sync() ) {
            $this->log_debug( "ShipHero serial number detected for order {$order_id} but HubSpot sync is disabled" );
            return;
        }

        $this->log_debug( "ShipHero serial number update detected for order {$order_id}: {$meta_value}" );

        // Parse serial numbers (could be comma-separated)
        $serial_numbers = array_filter( array_map( 'trim', explode( ',', $meta_value ) ) );

        foreach ( $serial_numbers as $serial_number ) {
            if ( empty( $serial_number ) || $serial_number === 'N/A' ) {
                continue;
            }

            if ( $this->is_serial_number_processed( $order_id, $serial_number ) ) {
                $this->log_debug( "Serial number {$serial_number} already marked as processed for order {$order_id}" );
                continue;
            }

            // Check if this serial number was already processed
            $existing_devices = $order->get_meta( '_hubspot_device_ids', true );
            if ( is_array( $existing_devices ) && in_array( $serial_number, array_keys( $existing_devices ), true ) ) {
                $this->log_debug( "Serial number {$serial_number} already processed for order {$order_id}" );
                $this->mark_serial_number_processed( $order_id, $serial_number );
                continue;
            }

            $this->log_debug( "Triggering HubSpot device creation for serial: {$serial_number} from order {$order_id}" );

            // Trigger the existing device creation system
            do_action( 'hubspot_sync_milli_process_serial_number', $order_id, $serial_number );
        }
    }

    /**
     * Get serial numbers already processed for HubSpot device creation.
     *
     * @param int $order_id WooCommerce order ID.
     * @return array
     */
    private function get_processed_serial_numbers( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
            return array();
        }

        $processed = $order->get_meta( '_hubspot_processed_serial_numbers', true );

        if ( empty( $processed ) ) {
            return array();
        }

        if ( is_string( $processed ) ) {
            $processed = array_filter( array_map( 'trim', explode( ',', $processed ) ) );
        }

        if ( ! is_array( $processed ) ) {
            return array();
        }

        $normalized = array_values( array_filter( array_map( array( $this, 'normalize_meta_serial_value' ), $processed ), 'strlen' ) );

        return array_values( array_unique( $normalized ) );
    }

    /**
     * Check whether an order/serial pair has already been processed.
     *
     * @param int $order_id WooCommerce order ID.
     * @param string $serial_number Serial number.
     * @return bool
     */
    private function is_serial_number_processed( $order_id, $serial_number ) {
        $serial_number = (string) $serial_number;
        if ( $serial_number === '' ) {
            return true;
        }

        $processed_serials = $this->get_processed_serial_numbers( $order_id );
        return in_array( $serial_number, $processed_serials, true );
    }

    /**
     * Mark an order/serial pair as processed.
     *
     * @param int $order_id WooCommerce order ID.
     * @param string $serial_number Serial number.
     */
    private function mark_serial_number_processed( $order_id, $serial_number ) {
        $serial_number = (string) $serial_number;
        if ( $serial_number === '' || $serial_number === 'N/A' ) {
            return;
        }

        $order = wc_get_order( $order_id );
        if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
            return;
        }

        $processed_serials = $this->get_processed_serial_numbers( $order_id );
        if ( in_array( $serial_number, $processed_serials, true ) ) {
            return;
        }

        $processed_serials[] = $serial_number;
        $order->update_meta_data( '_hubspot_processed_serial_numbers', array_values( $processed_serials ) );
        $order->save();
    }

    /**
     * Normalize WooCommerce meta values to a serial string.
     *
     * @param mixed $meta_value Raw meta value.
     * @return string
     */
    private function normalize_meta_serial_value( $meta_value ) {
        if ( is_object( $meta_value ) ) {
            if ( method_exists( $meta_value, 'get_data' ) ) {
                $data = $meta_value->get_data();
                if ( is_array( $data ) && isset( $data['value'] ) ) {
                    return (string) $data['value'];
                }
            }

            if ( isset( $meta_value->value ) ) {
                return (string) $meta_value->value;
            }

            return '';
        }

        if ( is_array( $meta_value ) ) {
            return '';
        }

        return (string) $meta_value;
    }
    
    /**
     * Batch update serial numbers from external data
     * This method can be called by external systems or cron jobs
     */
    public function batch_update_serial_numbers( $serial_numbers_data ) {
        if ( ! $this->should_sync() ) {
            return false;
        }
        
        $this->log_debug( 'Starting batch serial number update' );
        
        $sync_manager = new HubSpot_Sync_Milli_Sync_Manager( $this->settings, $this->hubspot_client );
        $result = $sync_manager->process_serial_numbers( $serial_numbers_data );
        
        if ( $result ) {
            $this->log_debug( 'Batch serial number update completed successfully' );
        } else {
            $this->log_error( 'Batch serial number update failed' );
        }
        
        return $result;
    }
    
    /**
     * Log error message
     */
    public function log_error( $message ) {
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            error_log( '[HubSpot Sync - Milli] ERROR: ' . $message );
        }
    }
    
    /**
     * Log debug message
     */
    public function log_debug( $message ) {
        if ( ( defined( 'WP_DEBUG' ) && WP_DEBUG ) || ( $this->settings['debug_logging'] ?? false ) ) {
            error_log( '[HubSpot Sync - Milli] DEBUG: ' . $message );
        }
    }
    
    /**
     * Get plugin settings
     */
    public function get_settings() {
        return $this->settings;
    }
    
    /**
     * Get HubSpot client
     */
    public function get_hubspot_client() {
        return $this->hubspot_client;
    }
}