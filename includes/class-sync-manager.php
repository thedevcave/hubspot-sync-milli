<?php
/**
 * Sync manager class
 *
 * @package HubSpot_Sync_Milli
 * @since 1.0.0
 */

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class HubSpot_Sync_Milli_Sync_Manager {
    
    /**
     * Plugin settings
     */
    private $settings;
    
    /**
     * HubSpot client
     */
    private $hubspot_client;
    
    /**
     * HubSpot API wrapper
     */
    private $api;
    
    /**
     * Constructor
     */
    public function __construct( $settings, $hubspot_client = null ) {
        $this->settings = $settings;
        $this->hubspot_client = $hubspot_client;
        
        if ( ! class_exists( 'HubSpot_Sync_Milli_HubSpot_API' ) ) {
            return;
        }
        
        $this->api = new HubSpot_Sync_Milli_HubSpot_API( $this->settings );
    }
    
    /**
     * Sync an order to HubSpot
     */
    public function sync_order( $order_id, $trigger = 'manual' ) {
        $order = wc_get_order( $order_id );
        
        if ( ! $order ) {
            return array(
                'success' => false,
                'message' => 'Order not found'
            );
        }
        
        $this->log_debug( "Starting sync for order {$order_id} (trigger: {$trigger})" );
        
        $results = array(
            'order_id' => $order_id,
            'trigger' => $trigger,
            'contact' => null,
            'deal' => null,
            'success' => false,
            'errors' => array()
        );
        
        try {
            // Sync contact if enabled
            if ( $this->settings['sync_contact_fields'] ?? true ) {
                $contact_result = $this->sync_contact( $order );
                $results['contact'] = $contact_result;
                
                if ( ! $contact_result['success'] ) {
                    $results['errors'][] = 'Contact sync failed: ' . $contact_result['message'];
                }
            }
            
            // Sync deal if enabled  
            if ( $this->settings['sync_deal_fields'] ?? true ) {
                $deal_result = $this->sync_deal( $order );
                $results['deal'] = $deal_result;
                
                if ( ! $deal_result['success'] ) {
                    $results['errors'][] = 'Deal sync failed: ' . $deal_result['message'];
                }
            }
            
            // Sync devices if enabled and order has serial numbers
            $device_result = $this->sync_order_devices( $order );
            if ( $device_result !== null ) {
                $results['devices'] = $device_result;
                
                if ( ! $device_result['success'] ) {
                    $results['errors'][] = 'Device sync failed: ' . $device_result['message'];
                }
            }
            
            // Overall success if at least one sync succeeded
            $results['success'] = ( $results['contact']['success'] ?? false ) || ( $results['deal']['success'] ?? false ) || ( $results['devices']['success'] ?? false );
            
            $this->log_debug( "Sync completed for order {$order_id}. Success: " . ( $results['success'] ? 'Yes' : 'No' ) );
            
        } catch ( Exception $e ) {
            $results['errors'][] = 'Sync exception: ' . $e->getMessage();
            $this->log_error( "Sync exception for order {$order_id}: " . $e->getMessage() );
        }
        
        return $results;
    }
    
    /**
     * Sync contact data
     */
    private function sync_contact( $order ) {
        $email = $order->get_billing_email();
        
        if ( ! filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
            return array(
                'success' => false,
                'message' => 'Invalid email address'
            );
        }
        
        try {
            // Get custom field values
            $class_name = defined( 'HUBSPOT_SYNC_MILLI_USE_SIMPLE_CHECKOUT' ) && HUBSPOT_SYNC_MILLI_USE_SIMPLE_CHECKOUT 
                ? 'HubSpot_Sync_Milli_Checkout_Fields_Simple' 
                : 'HubSpot_Sync_Milli_Checkout_Fields';
                
            if ( ! class_exists( $class_name ) ) {
                return array(
                    'success' => false,
                    'message' => 'Checkout fields class not found'
                );
            }
            
            $checkout_fields = new $class_name( $this->settings );
            $custom_fields = $checkout_fields->get_order_field_values( $order->get_id() );
            
            // Search for existing contact
            $existing_contact = $this->api->search_contact( $email );
            
            // Prepare contact data
            $contact_data = array_merge( $custom_fields, array(
                'email' => $email,
                'firstname' => $order->get_billing_first_name(),
                'lastname' => $order->get_billing_last_name(),
                'phone' => $this->format_phone_number( $order->get_billing_phone() ),
                'address' => $order->get_billing_address_1(),
                'city' => $order->get_billing_city(),
                'state' => $order->get_billing_state(),
                'zip' => $order->get_billing_postcode(),
                'country' => $order->get_billing_country()
            ) );
            
            // Add owner if specified
            if ( ! empty( $this->settings['owner_id'] ) ) {
                $contact_data['hubspot_owner_id'] = $this->settings['owner_id'];
            }

            // Flag demo unit buyers. Only ever set to true, never cleared.
            if ( HubSpot_Sync_Milli_Order_Types::order_has_demo_unit( $order ) ) {
                $contact_data['purchased_demo_unit'] = 'true';
            }
            
            // Filter out empty values
            $contact_data = array_filter( $contact_data, function( $value ) {
                return $value !== '' && $value !== null;
            } );
            
            $this->log_debug( "Contact data for order {$order->get_id()}: " . wp_json_encode( $contact_data ) );
            
            // Create or update contact
            $contact_id = $existing_contact ? $existing_contact->getId() : null;
            $contact = $this->api->upsert_contact( $contact_data, $contact_id );
            
            if ( $contact ) {
                // Store contact ID in order meta
                $order->update_meta_data( 'hubspot_contact_id', $contact->getId() );
                $order->save();
                
                return array(
                    'success' => true,
                    'message' => $contact_id ? 'Contact updated' : 'Contact created',
                    'contact_id' => $contact->getId(),
                    'data' => $contact_data
                );
            } else {
                return array(
                    'success' => false,
                    'message' => 'Failed to create/update contact'
                );
            }
            
        } catch ( Exception $e ) {
            return array(
                'success' => false,
                'message' => 'Contact sync error: ' . $e->getMessage()
            );
        }
    }
    
    /**
     * Sync deal data
     */
    private function sync_deal( $order ) {
        try {
            // Check if this order came from an abandoned cart conversion
            $abandoned_cart_hash = $order->get_meta( 'hubspot_cart_hash' );
            
            if ( ! empty( $abandoned_cart_hash ) ) {
                // This order came from an abandoned cart - use the cart hash to find the existing deal
                $this->log_debug( "Order {$order->get_id()} came from abandoned cart with hash: {$abandoned_cart_hash}" );
                $existing_deal = $this->search_deal_by_cart_hash( $abandoned_cart_hash );
                
                // For abandoned cart conversions, we want to update the existing deal
                if ( $existing_deal ) {
                    $this->log_debug( "Found existing abandoned cart deal {$existing_deal['id']} - will update with order data" );
                    
                    // Prepare deal data for completed order
                    $deal_data = array(
                        'dealname' => $this->generate_deal_name( $order ),
                        'amount' => $order->get_total(),
                        'tax_amount' => $order->get_total_tax(),
                        'closedate' => $order->get_date_paid() ? $order->get_date_paid()->format( 'Y-m-d' ) : null,
                        'pipeline' => $this->settings['deal_pipeline'] ?? 'default',
                        'dealstage' => $this->get_deal_stage( $order ),
                        'order_number' => $order->get_id(),
                        'deal_notes' => $order->get_customer_note(),
                        'cart_hash' => $abandoned_cart_hash,
                        'order_source' => 'abandoned_cart_conversion'
                    );
                } else {
                    $this->log_debug( "Abandoned cart hash {$abandoned_cart_hash} not found - treating as new order" );
                    $existing_deal = null;
                    $deal_data = $this->prepare_standard_deal_data( $order );
                }
            } else {
                // Regular order - use standard unique cart ID logic
                $unique_cart_id = $this->generate_unique_cart_id( $order );
                $existing_deal = $this->api->search_deal( $unique_cart_id );
                $deal_data = $this->prepare_standard_deal_data( $order, $unique_cart_id );
            }
            
            // Add coupon information
            $coupons = $order->get_coupons();
            if ( ! empty( $coupons ) ) {
                $coupon_codes = array();
                $coupon_amount = 0;
                
                foreach ( $coupons as $coupon ) {
                    $coupon_codes[] = $coupon->get_code();
                    $coupon_amount += $coupon->get_discount();
                }
                
                $deal_data['unific_coupon_code_used_text'] = implode( ', ', $coupon_codes );
                $deal_data['coupon_amount'] = $coupon_amount;
                $deal_data['discount_amount'] = $coupon_amount;
            }
            
            // Deal Type and VA Station ID
            $deal_data = array_merge( $deal_data, $this->get_order_type_deal_properties( $order ) );

            // Add shipping information
            $deal_data = array_merge( $deal_data, array(
                'shipping_first_name' => $order->get_shipping_first_name() ?: $order->get_billing_first_name(),
                'shipping_last_name' => $order->get_shipping_last_name() ?: $order->get_billing_last_name(),
                'shipping_company' => $order->get_shipping_company() ?: $order->get_billing_company(),
                'shipping_address_line_1' => $order->get_shipping_address_1() ?: $order->get_billing_address_1(),
                'shipping_address_line_2' => $order->get_shipping_address_2() ?: $order->get_billing_address_2(),
                'shipping_city' => $order->get_shipping_city() ?: $order->get_billing_city(),
                'shipping_state' => $order->get_shipping_state() ?: $order->get_billing_state(),
                'shipping_postcode' => $order->get_shipping_postcode() ?: $order->get_billing_postcode(),
                'shipping_country' => $order->get_shipping_country() ?: $order->get_billing_country(),
                'shipping_phone' => $order->get_meta( '_shipping_phone' ) ?: $order->get_billing_phone()
            ) );
            
            // Add owner if specified
            if ( ! empty( $this->settings['owner_id'] ) ) {
                $deal_data['hubspot_owner_id'] = $this->settings['owner_id'];
            }
            
            // Filter out empty values
            $deal_data = array_filter( $deal_data, function( $value ) {
                return $value !== '' && $value !== null;
            } );
            
            $this->log_debug( "Deal data for order {$order->get_id()}: " . wp_json_encode( $deal_data ) );
            
            // Prepare associations
            $associations = array();
            
            // Associate with contact
            $contact_id = $order->get_meta( 'hubspot_contact_id' );
            if ( $contact_id ) {
                $association_spec = new \HubSpot\Client\Crm\Deals\Model\AssociationSpec();
                $association_spec->setAssociationCategory( 'HUBSPOT_DEFINED' );
                $association_spec->setAssociationTypeId( 3 );
                
                $to_object = new \HubSpot\Client\Crm\Deals\Model\PublicObjectId();
                $to_object->setId( $contact_id );
                
                $association = new \HubSpot\Client\Crm\Deals\Model\PublicAssociationsForObject();
                $association->setTypes( [$association_spec] );
                $association->setTo( $to_object );
                
                $associations[] = $association;
            }
            
            // Create or update deal
            $deal_id = $existing_deal ? ( is_array( $existing_deal ) ? $existing_deal['id'] : $existing_deal->getId() ) : null;
            $deal = $this->api->upsert_deal( $deal_data, $deal_id, $associations );
            
            if ( $deal ) {
                // Store deal ID in order meta
                $order->update_meta_data( 'hubspot_deal_id', $deal->getId() );
                $order->save();

                // Line items and company association are added with their own
                // API calls: deal updates don't apply associations.
                $line_items_result = $this->sync_order_line_items( $order, $deal->getId() );
                $company_result    = $this->sync_order_company( $order, $deal->getId() );
                
                return array(
                    'success' => true,
                    'message' => $deal_id ? 'Deal updated' : 'Deal created',
                    'deal_id' => $deal->getId(),
                    'unique_cart_id' => $abandoned_cart_hash ?? $unique_cart_id ?? '',
                    'data' => $deal_data,
                    'line_items' => $line_items_result,
                    'company' => $company_result
                );
            } else {
                return array(
                    'success' => false,
                    'message' => 'Failed to create/update deal'
                );
            }
            
        } catch ( Exception $e ) {
            return array(
                'success' => false,
                'message' => 'Deal sync error: ' . $e->getMessage()
            );
        }
    }
    
    /**
     * Prepare standard deal data for non-abandoned cart orders
     */
    private function prepare_standard_deal_data( $order, $unique_cart_id = null ) {
        if ( ! $unique_cart_id ) {
            $unique_cart_id = $this->generate_unique_cart_id( $order );
        }
        
        return array(
            'dealname' => $this->generate_deal_name( $order ),
            'amount' => $order->get_total(),
            'tax_amount' => $order->get_total_tax(),
            'closedate' => $order->get_date_paid() ? $order->get_date_paid()->format( 'Y-m-d' ) : null,
            'pipeline' => $this->settings['deal_pipeline'] ?? 'default',
            'dealstage' => $this->get_deal_stage( $order ),
            'order_number' => $order->get_id(),
            'deal_notes' => $order->get_customer_note(),
            'woocommerce_unique_cart_id' => $unique_cart_id
        );
    }
    
    /**
     * Generate unique cart ID
     */
    private function generate_unique_cart_id( $order ) {
        $email = $order->get_billing_email();
        $site_prefix = $this->get_site_prefix();
        $unique_identifier = "order_{$order->get_id()}";
        
        return md5( $email . $site_prefix . $unique_identifier );
    }
    
    /**
     * Generate deal name
     */
    private function generate_deal_name( $order ) {
        $site_prefix = $this->get_site_prefix();
        return "{" . $site_prefix . "} Order #" . $order->get_order_number();
    }
    
    /**
     * Get site prefix
     */
    private function get_site_prefix() {
        if ( ! empty( $this->settings['site_prefix'] ) ) {
            return $this->settings['site_prefix'];
        }
        
        $environment = $this->settings['site_environment'] ?? 'staging';
        return ucfirst( $environment );
    }
    
    /**
     * Get deal stage based on order status
     */
    private function get_deal_stage( $order ) {
        $status = $order->get_status();
        $deal_stages = $this->settings['deal_stages'] ?? array();
        
        // Map order status to deal stage
        $status_mapping = array(
            'completed' => 'won',
            'processing' => 'processing',
            'cancelled' => 'cancelled',
            'refunded' => 'refunded',
            'failed' => 'failed'
        );
        
        $stage_key = $status_mapping[ $status ] ?? 'processing';
        
        return $deal_stages[ $stage_key ] ?? '';
    }
    
    /**
     * Sync devices for an order
     */
    public function sync_order_devices( $order ) {
        // Check if order has serial numbers
        $serial_numbers_data = $order->get_meta( 'serial_numbers' );
        if ( empty( $serial_numbers_data ) ) {
            return null; // No devices to sync
        }
        
        $this->log_debug( "Starting device sync for order {$order->get_id()}" );
        
        try {
            $serial_numbers = explode( ',', $serial_numbers_data );
            $synced_devices = array();
            $errors = array();
            
            foreach ( $serial_numbers as $serial_number ) {
                $serial_number = trim( $serial_number );
                
                if ( empty( $serial_number ) || $serial_number === 'N/A' ) {
                    continue;
                }
                
                $device_result = $this->create_hubspot_device( $order, $serial_number );
                
                if ( $device_result['success'] ) {
                    $synced_devices[] = $serial_number;
                    
                    // Small delay to avoid rate limiting
                    usleep( 110000 ); // 110ms
                } else {
                    $errors[] = "Device {$serial_number}: {$device_result['message']}";
                }
            }
            
            $total_devices = count( array_filter( $serial_numbers, function( $sn ) {
                return ! empty( trim( $sn ) ) && trim( $sn ) !== 'N/A';
            }));
            
            if ( count( $synced_devices ) > 0 ) {
                $this->log_debug( "Successfully synced " . count( $synced_devices ) . " devices for order {$order->get_id()}" );
                
                return array(
                    'success' => true,
                    'message' => sprintf( 'Synced %d of %d devices', count( $synced_devices ), $total_devices ),
                    'synced_devices' => $synced_devices,
                    'errors' => $errors
                );
            } else {
                return array(
                    'success' => false,
                    'message' => 'No devices were successfully synced',
                    'errors' => $errors
                );
            }
            
        } catch ( Exception $e ) {
            $this->log_error( "Device sync exception for order {$order->get_id()}: " . $e->getMessage() );
            
            return array(
                'success' => false,
                'message' => 'Device sync exception: ' . $e->getMessage()
            );
        }
    }
    
    /**
     * Create HubSpot device custom object
     */
    private function create_hubspot_device( $order, $serial_number ) {
        try {
            // Get HubSpot contact ID from order
            $contact_id = $order->get_meta( 'hubspot_contact_id' );
            if ( empty( $contact_id ) ) {
                // Try to get contact by email
                $email = $order->get_billing_email();
                if ( ! empty( $email ) ) {
                    $contact = $this->api->search_contact( $email );
                    if ( $contact ) {
                        $contact_id = $contact->getId();
                    }
                }
            }
            
            // Create device object properties
            $device_properties = array(
                'serial_numbers' => $serial_number
            );
            
            // Get device associations
            $associations = $this->get_device_associations( $order, $contact_id );
            
            // Create device via API
            $device = $this->api->create_device( $device_properties, $associations );
            
            if ( $device ) {
                $this->log_debug( "Created device {$serial_number} for order {$order->get_id()}" );
                
                return array(
                    'success' => true,
                    'message' => 'Device created successfully',
                    'device_id' => $device->getId()
                );
            } else {
                return array(
                    'success' => false,
                    'message' => 'Failed to create device'
                );
            }
            
        } catch ( Exception $e ) {
            $this->log_error( "Device creation exception: " . $e->getMessage() );
            
            return array(
                'success' => false,
                'message' => 'Device creation failed: ' . $e->getMessage()
            );
        }
    }
    
    /**
     * Get device associations for contact, deal, and company
     */
    private function get_device_associations( $order, $contact_id = null ) {
        $associations = array();
        $association_ids = $this->settings['association_ids'] ?? array();
        
        // Contact to Device association
        if ( ! empty( $contact_id ) && ! empty( $association_ids['contact_to_device'] ) ) {
            $associations[] = array(
                'to' => array( 'id' => $contact_id ),
                'types' => array(
                    array(
                        'associationCategory' => 'USER_DEFINED',
                        'associationTypeId' => (int) $association_ids['contact_to_device']
                    )
                )
            );
        }
        
        // Deal to Device association
        $deal_id = $order->get_meta( 'hubspot_deal_id' );
        if ( ! empty( $deal_id ) && ! empty( $association_ids['deal_to_device'] ) ) {
            $associations[] = array(
                'to' => array( 'id' => $deal_id ),
                'types' => array(
                    array(
                        'associationCategory' => 'USER_DEFINED',
                        'associationTypeId' => (int) $association_ids['deal_to_device']
                    )
                )
            );
        }
        
        // Company to Device association
        $company_id = $order->get_meta( 'associated_company_id' );
        if ( ! empty( $company_id ) && ! empty( $association_ids['company_to_device'] ) ) {
            $associations[] = array(
                'to' => array( 'id' => $company_id ),
                'types' => array(
                    array(
                        'associationCategory' => 'USER_DEFINED',
                        'associationTypeId' => (int) $association_ids['company_to_device']
                    )
                )
            );
        }
        
        return $associations;
    }
    
    /**
     * Update device company association when company is linked to order
     */
    public function update_device_company_association( $order_id, $company_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return false;
        }
        
        // Get serial numbers from order
        $serial_numbers_data = $order->get_meta( 'serial_numbers' );
        if ( empty( $serial_numbers_data ) ) {
            return false;
        }
        
        $association_id = $this->settings['association_ids']['company_to_device'] ?? '';
        if ( empty( $association_id ) ) {
            $this->log_debug( "No company_to_device association ID configured" );
            return false;
        }
        
        try {
            $serial_numbers = explode( ',', $serial_numbers_data );
            $success_count = 0;
            
            foreach ( $serial_numbers as $serial_number ) {
                $serial_number = trim( $serial_number );
                
                if ( empty( $serial_number ) || $serial_number === 'N/A' ) {
                    continue;
                }
                
                // Get device by serial number
                $device = $this->api->get_device_by_serial( $serial_number );
                
                if ( $device ) {
                    // Create association
                    $association_result = $this->api->create_device_association(
                        $device->getId(),
                        $company_id,
                        'company',
                        (int) $association_id
                    );
                    
                    if ( $association_result ) {
                        $success_count++;
                        $this->log_debug( "Updated company association for device {$serial_number}" );
                    }
                }
            }
            
            return $success_count > 0;
            
        } catch ( Exception $e ) {
            $this->log_error( "Device company association update failed: " . $e->getMessage() );
            return false;
        }
    }
    
    /**
     * Deal properties that depend on what was ordered.
     *
     * @param WC_Order $order
     * @return array
     */
    private function get_order_type_deal_properties( $order ) {
        $properties = array(
            'dealtype' => HubSpot_Sync_Milli_Order_Types::get_order_deal_type( $order ),
        );

        $station_id = HubSpot_Sync_Milli_Order_Types::get_order_station_id( $order );
        if ( '' !== $station_id ) {
            $properties['va_station_id'] = $station_id;
        }

        return $properties;
    }

    /**
     * Get the order's items as plain rows (no API calls).
     *
     * @param WC_Order $order
     * @return array
     */
    private function get_order_line_item_rows( $order ) {
        $rows = array();

        foreach ( $order->get_items() as $item ) {
            $quantity = (int) $item->get_quantity();
            if ( $quantity <= 0 ) {
                continue;
            }

            $rows[] = array(
                'sku'      => HubSpot_Sync_Milli_Order_Types::get_item_sku( $item ),
                'name'     => $item->get_name(),
                'quantity' => $quantity,
                'subtotal' => (float) $item->get_subtotal(),
                'total'    => (float) $item->get_total(),
            );
        }

        return $rows;
    }

    /**
     * Get the cart's items as plain rows (no API calls).
     *
     * @param array $cart_items WC()->cart->get_cart() contents.
     * @return array
     */
    private function get_cart_line_item_rows( $cart_items ) {
        $rows = array();

        foreach ( (array) $cart_items as $cart_item ) {
            if ( ! isset( $cart_item['data'] ) || ! is_a( $cart_item['data'], 'WC_Product' ) ) {
                continue;
            }

            $quantity = (int) ( $cart_item['quantity'] ?? 0 );
            if ( $quantity <= 0 ) {
                continue;
            }

            $rows[] = array(
                'sku'      => trim( (string) $cart_item['data']->get_sku() ),
                'name'     => $cart_item['data']->get_name(),
                'quantity' => $quantity,
                'subtotal' => (float) ( $cart_item['line_subtotal'] ?? 0 ),
                'total'    => (float) ( $cart_item['line_total'] ?? 0 ),
            );
        }

        return $rows;
    }

    /**
     * Turn item rows into HubSpot line items (looks up products by SKU).
     *
     * @param array $rows
     * @return array
     */
    private function build_line_items( $rows ) {
        $line_items = array();

        foreach ( $rows as $row ) {
            $line_items[] = $this->build_line_item( $row['sku'], $row['name'], $row['quantity'], $row['subtotal'], $row['total'] );
        }

        return $line_items;
    }

    /**
     * Build one line item: linked to the HubSpot product with the same SKU,
     * priced at what the customer paid (unit price plus per-unit discount).
     *
     * @return array
     */
    private function build_line_item( $sku, $name, $quantity, $subtotal, $total ) {
        $unit_price = round( $subtotal / $quantity, 2 );
        $discount   = round( ( $subtotal - $total ) / $quantity, 2 );

        $properties = array(
            'quantity' => (string) $quantity,
            'price'    => (string) $unit_price,
            'name'     => sanitize_text_field( $name ),
        );

        if ( $discount > 0 ) {
            $properties['discount'] = (string) $discount;
        }

        $product_id = $this->api->get_product_id_by_sku( $sku );
        if ( '' !== $product_id ) {
            $properties['hs_product_id'] = $product_id;
        } elseif ( '' !== $sku ) {
            $properties['hs_sku'] = $sku;
        }

        return array(
            'sku'        => $sku,
            'linked'     => '' !== $product_id,
            'properties' => $properties,
        );
    }

    /**
     * Replace a deal's line items with the given ones.
     *
     * @param string $deal_id
     * @param array  $line_items From build_line_item().
     * @return array [ 'created' => int, 'unlinked' => string[] SKUs/names with no HubSpot product ]
     */
    private function replace_deal_line_items( $deal_id, $line_items ) {
        $existing = $this->api->get_associations( 'deals', $deal_id, 'line_items' );

        foreach ( (array) $existing as $association ) {
            $this->api->delete_line_item( $association['id'] );
        }

        $created  = 0;
        $unlinked = array();

        foreach ( $line_items as $line_item ) {
            if ( $this->api->create_deal_line_item( $line_item['properties'], $deal_id ) ) {
                $created++;
            }

            if ( ! $line_item['linked'] ) {
                $unlinked[] = '' !== $line_item['sku'] ? $line_item['sku'] : $line_item['properties']['name'];
            }
        }

        return array(
            'created'  => $created,
            'unlinked' => $unlinked,
        );
    }

    /**
     * Sync an order's line items to its deal.
     *
     * Skipped when nothing changed since the last sync, so status changes
     * don't delete and recreate the same line items.
     *
     * @param WC_Order $order
     * @param string   $deal_id
     * @return array
     */
    private function sync_order_line_items( $order, $deal_id ) {
        try {
            $rows      = $this->get_order_line_item_rows( $order );
            $signature = md5( $deal_id . wp_json_encode( $rows ) );

            if ( $order->get_meta( '_hubspot_line_items_signature', true ) === $signature ) {
                return array( 'success' => true, 'message' => 'Line items unchanged' );
            }

            $line_items = $this->build_line_items( $rows );
            $result = $this->replace_deal_line_items( $deal_id, $line_items );

            if ( $result['created'] === count( $line_items ) ) {
                $order->update_meta_data( '_hubspot_line_items_signature', $signature );
                $order->save();
            }

            if ( ! empty( $result['unlinked'] ) ) {
                $this->add_order_note_once(
                    $order,
                    'line_items_unlinked',
                    sprintf(
                        /* translators: %s: comma-separated SKUs */
                        __( 'HubSpot: no HubSpot product found for SKU(s) %s. The line items were added to the deal without a product link.', 'hubspot-sync-milli' ),
                        implode( ', ', array_unique( $result['unlinked'] ) )
                    )
                );
            }

            $this->log_debug( "Synced {$result['created']} of " . count( $line_items ) . " line items for order {$order->get_id()} to deal {$deal_id}" );

            return array(
                'success' => $result['created'] === count( $line_items ),
                'message' => sprintf( 'Created %d of %d line items', $result['created'], count( $line_items ) ),
            );

        } catch ( Exception $e ) {
            $this->log_error( "Line item sync failed for order {$order->get_id()}: " . $e->getMessage() );
            return array( 'success' => false, 'message' => $e->getMessage() );
        }
    }

    /**
     * Sync a cart's line items to its abandoned cart deal, only when the cart changed.
     *
     * @param array  $cart_data
     * @param string $deal_id
     */
    private function sync_cart_line_items( $cart_data, $deal_id ) {
        try {
            $rows      = $this->get_cart_line_item_rows( $cart_data['cart_items'] ?? array() );
            $signature = md5( $deal_id . wp_json_encode( $rows ) );
            $session   = function_exists( 'WC' ) && WC()->session ? WC()->session : null;

            if ( $session && $session->get( 'hubspot_line_items_signature' ) === $signature ) {
                return;
            }

            $line_items = $this->build_line_items( $rows );
            $result = $this->replace_deal_line_items( $deal_id, $line_items );

            if ( $session && $result['created'] === count( $line_items ) ) {
                $session->set( 'hubspot_line_items_signature', $signature );
            }

        } catch ( Exception $e ) {
            $this->log_error( "Cart line item sync failed for deal {$deal_id}: " . $e->getMessage() );
        }
    }

    /**
     * Associate the deal with the order's company.
     *
     * - Orders with a VA Station ID: the company whose `station` matches it.
     * - HCP Drop-Ship and Demo Unit orders: the contact's company (by email domain).
     * - eCommerce orders: no company.
     *
     * The company is saved as `associated_company_id` so devices are linked to it too.
     *
     * @param WC_Order $order
     * @param string   $deal_id
     * @return array|null
     */
    private function sync_order_company( $order, $deal_id ) {
        try {
            $station_id = HubSpot_Sync_Milli_Order_Types::get_order_station_id( $order );
            $deal_type  = HubSpot_Sync_Milli_Order_Types::get_order_deal_type( $order );

            if ( '' !== $station_id ) {
                $company_id = $this->find_station_company( $order, $station_id );
            } elseif ( in_array( $deal_type, array( HubSpot_Sync_Milli_Order_Types::DEAL_TYPE_HCP, HubSpot_Sync_Milli_Order_Types::DEAL_TYPE_DEMO ), true ) ) {
                $company_id = $this->find_contact_company( $order );
            } elseif ( HubSpot_Sync_Milli_Order_Types::DEAL_TYPE_VA === $deal_type ) {
                // VA order without a Station ID (e.g. placed by an admin in wp-admin).
                $this->add_order_note_once(
                    $order,
                    'station_missing',
                    __( 'HubSpot: this VA order has no Station ID, so the deal was not associated with a company. Add the Station ID on this order and run "Sync to HubSpot".', 'hubspot-sync-milli' )
                );
                return array( 'success' => false, 'message' => 'VA order without Station ID' );
            } else {
                return null; // eCommerce orders aren't associated with a company.
            }

            if ( ! $company_id ) {
                return array( 'success' => false, 'message' => 'No company found' );
            }

            $previous_company_id = (string) $order->get_meta( '_hubspot_deal_company_id', true );
            $previous_deal_id    = (string) $order->get_meta( '_hubspot_deal_company_deal_id', true );

            if ( $previous_company_id === $company_id && $previous_deal_id === (string) $deal_id ) {
                $associated = true;
            } else {
                // The Station ID was changed: unlink the old company first.
                if ( $previous_company_id && $previous_deal_id === (string) $deal_id ) {
                    $this->api->remove_association( 'deals', $deal_id, 'companies', $previous_company_id );
                }

                $associated = $this->api->associate( 'deals', $deal_id, 'companies', $company_id, HubSpot_Sync_Milli_HubSpot_API::ASSOC_DEAL_TO_COMPANY_PRIMARY );

                if ( $associated ) {
                    $order->update_meta_data( '_hubspot_deal_company_id', $company_id );
                    $order->update_meta_data( '_hubspot_deal_company_deal_id', (string) $deal_id );
                }
            }

            $order->update_meta_data( 'associated_company_id', $company_id );
            $order->save();

            if ( HubSpot_Sync_Milli_Order_Types::order_has_demo_unit( $order ) ) {
                $this->api->update_company( $company_id, array( 'purchased_demo_unit' => 'true' ) );
            }

            $this->log_debug( "Order {$order->get_id()} deal {$deal_id} company {$company_id}: " . ( $associated ? 'associated' : 'association failed' ) );

            return array(
                'success'    => (bool) $associated,
                'company_id' => $company_id,
            );

        } catch ( Exception $e ) {
            $this->log_error( "Company association failed for order {$order->get_id()}: " . $e->getMessage() );
            return array( 'success' => false, 'message' => $e->getMessage() );
        }
    }

    /**
     * Find the company whose `station` property matches the Station ID.
     *
     * @param WC_Order $order
     * @param string   $station_id
     * @return string|null Company ID.
     */
    private function find_station_company( $order, $station_id ) {
        $company_ids = $this->api->search_company_ids_by_property( 'station', $station_id );

        if ( null === $company_ids ) {
            // API error: don't add a "not found" note, the next sync will retry.
            return null;
        }

        if ( empty( $company_ids ) ) {
            $this->add_order_note_once(
                $order,
                'station_not_found_' . $station_id,
                sprintf(
                    /* translators: %s: VA Station ID */
                    __( 'HubSpot: no company found with Station %s. The deal was synced without a company. Fix the Station ID on this order or in HubSpot, then run "Sync to HubSpot".', 'hubspot-sync-milli' ),
                    $station_id
                )
            );
            return null;
        }

        if ( count( $company_ids ) > 1 ) {
            $this->add_order_note_once(
                $order,
                'station_multiple_' . $station_id,
                sprintf(
                    /* translators: 1: VA Station ID, 2: HubSpot company IDs, 3: chosen company ID */
                    __( 'HubSpot: more than one company has Station %1$s (%2$s). The deal was associated with company %3$s.', 'hubspot-sync-milli' ),
                    $station_id,
                    implode( ', ', $company_ids ),
                    $company_ids[0]
                )
            );
        }

        return $company_ids[0];
    }

    /**
     * Find the contact's company: its primary company in HubSpot, else a
     * company whose domain matches the billing email's domain.
     *
     * HubSpot links new contacts to companies by domain a few seconds after
     * they're created, so the domain search covers the first sync.
     *
     * @param WC_Order $order
     * @return string|null Company ID.
     */
    private function find_contact_company( $order ) {
        $contact_id = (string) $order->get_meta( 'hubspot_contact_id', true );

        if ( $contact_id ) {
            $associations = $this->api->get_associations( 'contacts', $contact_id, 'companies' );

            foreach ( (array) $associations as $association ) {
                if ( in_array( HubSpot_Sync_Milli_HubSpot_API::ASSOC_CONTACT_TO_COMPANY_PRIMARY, $association['type_ids'], true ) ) {
                    return $association['id'];
                }
            }

            if ( ! empty( $associations ) ) {
                return $associations[0]['id'];
            }
        }

        $email  = $order->get_billing_email();
        $domain = strtolower( (string) substr( strrchr( (string) $email, '@' ), 1 ) );

        $free_domains = apply_filters( 'hubspot_sync_milli_free_email_domains', array(
            'gmail.com', 'yahoo.com', 'hotmail.com', 'outlook.com', 'live.com', 'msn.com',
            'aol.com', 'icloud.com', 'me.com', 'mac.com', 'comcast.net', 'att.net', 'protonmail.com',
        ) );

        if ( '' !== $domain && ! in_array( $domain, $free_domains, true ) ) {
            $company_ids = $this->api->search_company_ids_by_property( 'domain', $domain );

            if ( null === $company_ids ) {
                return null; // API error, retry on next sync.
            }

            if ( ! empty( $company_ids ) ) {
                return $company_ids[0];
            }
        }

        $this->add_order_note_once(
            $order,
            'contact_company_not_found',
            sprintf(
                /* translators: %s: email address */
                __( 'HubSpot: no company found for %s (by email domain). The deal was synced without a company. It will be retried on the next sync.', 'hubspot-sync-milli' ),
                $email
            )
        );

        return null;
    }

    /**
     * Add a private order note once per key, so repeated syncs don't repeat it.
     *
     * @param WC_Order $order
     * @param string   $key
     * @param string   $note
     */
    private function add_order_note_once( $order, $key, $note ) {
        $added = $order->get_meta( '_hubspot_sync_notes', true );
        $added = is_array( $added ) ? $added : array();

        if ( in_array( $key, $added, true ) ) {
            return;
        }

        $order->add_order_note( $note );

        $added[] = $key;
        $order->update_meta_data( '_hubspot_sync_notes', $added );
        $order->save();
    }
    
    /**
     * Log debug message
     */
    private function log_debug( $message ) {
        if ( ( defined( 'WP_DEBUG' ) && WP_DEBUG ) || ( $this->settings['debug_logging'] ?? false ) ) {
            error_log( '[HubSpot Sync - Milli] DEBUG: ' . $message );
        }
    }
    
    /**
     * Log error message
     */
    private function log_error( $message ) {
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            error_log( '[HubSpot Sync - Milli] ERROR: ' . $message );
        }
    }
    
    /**
     * Process serial numbers and add them to orders
     * This method handles incoming serial number data and creates device records
     */
    public function process_serial_numbers( $serial_numbers_data ) {
        if ( empty( $serial_numbers_data ) || ! is_array( $serial_numbers_data ) ) {
            $this->log_error( 'Invalid serial numbers data provided' );
            return false;
        }
        
        $processed_count = 0;
        
        foreach ( $serial_numbers_data as $serial_data ) {
            $order_id = $serial_data['Order ID'] ?? '';
            $serial_number = $serial_data['Product Serial Number Shipped'] ?? '';
            
            if ( empty( $order_id ) || empty( $serial_number ) ) {
                continue;
            }
            
            if ( $this->update_serial_number( $order_id, $serial_number ) ) {
                $processed_count++;
            }
        }
        
        $this->log_debug( "Processed {$processed_count} serial numbers" );
        return $processed_count > 0;
    }
    
    /**
     * Update serial number for a specific order
     */
    public function update_serial_number( $order_id, $serial_number ) {
        $order = wc_get_order( $order_id );
        if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
            $this->log_error( "Order not found: {$order_id}" );
            return false;
        }
        
        $this->log_debug( "Processing serial number {$serial_number} for order {$order_id}" );
        
        $updated = false;
        $order_serial_numbers = array();

        // Already on one of the order's device items?
        if ( HubSpot_Sync_Milli_Order_Types::find_item_with_serial( $order, $serial_number ) ) {
            $this->log_debug( "Serial number {$serial_number} already exists on order {$order_id}" );
            return true;
        }

        // Device items are matched by exact SKU (or the Milli Vaginal Dilator name).
        // Fill each item up to its quantity before moving to the next one.
        $item = HubSpot_Sync_Milli_Order_Types::get_next_device_item( $order );

        if ( $item ) {
            $item->add_meta_data( 'Serial number', $serial_number );
            $item->save();

            if ( $serial_number !== 'N/A' ) {
                $order_serial_numbers[] = $serial_number;
                $updated = true;

                $this->log_debug( "Added serial number {$serial_number} to item {$item->get_id()}" );

                // Create HubSpot device record
                $device_result = $this->create_hubspot_device( $order, $serial_number );

                if ( $device_result['success'] ) {
                    $this->log_debug( "Created HubSpot device for serial number {$serial_number}" );
                } else {
                    $this->log_error( "Failed to create HubSpot device: " . $device_result['message'] );
                }
            }
        } else {
            $this->log_error( "No device item found on order {$order_id} for serial number {$serial_number}" );
        }

        if ( $updated ) {
            // Update order meta with all serial numbers
            $existing_serial_numbers = $order->get_meta( 'serial_numbers' );
            $all_serial_numbers = $existing_serial_numbers ? explode( ',', $existing_serial_numbers ) : array();
            $all_serial_numbers = array_values( array_filter( array_map( 'trim', $all_serial_numbers ), function( $sn ) {
                return $sn !== '' && $sn !== 'N/A';
            } ) );
            
            // Add new serial numbers that aren't already present
            foreach ( $order_serial_numbers as $sn ) {
                if ( ! in_array( $sn, $all_serial_numbers ) ) {
                    $all_serial_numbers[] = $sn;
                }
            }
            
            $new_serial_numbers = implode( ',', $all_serial_numbers );

            if ( $new_serial_numbers !== (string) $existing_serial_numbers ) {
                $order->update_meta_data( 'serial_numbers', $new_serial_numbers );
                $order->save();
                $this->log_debug( "Updated order {$order_id} with serial numbers: {$new_serial_numbers}" );
            } else {
                $this->log_debug( "Order {$order_id} serial_numbers unchanged, skipping meta save" );
            }
            
            // Trigger device sync for this order
            $this->sync_order_devices( $order );
            
            return true;
        }
        
        // Only mark N/A when the order has no serial numbers at all, so a
        // serial written by ShipHero is never overwritten.
        if ( empty( $order_serial_numbers ) && '' === trim( (string) $order->get_meta( 'serial_numbers' ) ) ) {
            $order->update_meta_data( 'serial_numbers', 'N/A' );
            $order->save();
            $this->log_debug( "Set serial numbers to N/A for order {$order_id}" );
        }
        
        return false;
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
     * Batch process orders and update their serial numbers from external source
     */
    public function batch_update_serial_numbers( $order_limit = 100 ) {
        $this->log_debug( 'Starting batch serial number update process' );
        
        // Get recent orders that might need serial number updates
        $date_query = '>' . ( time() - ( 2 * DAY_IN_SECONDS ) ); // Last 2 days
        
        $orders = wc_get_orders( array(
            'type' => 'shop_order',
            'status' => array( 'processing', 'completed' ),
            'date_created' => $date_query,
            'limit' => $order_limit
        ) );
        
        $processed_count = 0;
        
        foreach ( $orders as $order ) {
            $serial_numbers = $order->get_meta( 'serial_numbers' );
            
            // Only process if serial numbers exist
            if ( ! empty( $serial_numbers ) && $serial_numbers !== 'N/A' ) {
                $order_id = $order->get_id();
                $serial_numbers_array = explode( ',', $serial_numbers );
                
                foreach ( $serial_numbers_array as $serial_number ) {
                    $serial_number = trim( $serial_number );
                    if ( ! empty( $serial_number ) && $serial_number !== 'N/A' ) {
                        // Process each serial number
                        $device_result = $this->create_hubspot_device( $order, $serial_number );
                        
                        if ( $device_result['success'] ) {
                            $this->log_debug( "Processed device {$serial_number} for order {$order_id}" );
                            $processed_count++;
                        } else {
                            $this->log_error( "Failed to process device {$serial_number} for order {$order_id}: " . $device_result['message'] );
                        }
                        
                        // Small delay to avoid rate limiting
                        usleep( 110000 );
                    }
                }
            }
        }
        
        $this->log_debug( "Batch processing completed. Processed {$processed_count} devices from " . count( $orders ) . " orders" );
        return $processed_count;
    }
    
    /**
     * Sync abandoned cart data to HubSpot
     */
    public function sync_abandoned_cart( $cart_data ) {
        try {
            $this->log_debug( "Starting abandoned cart sync for hash: {$cart_data['cart_hash']}" );
            
            // Search for existing deal with this cart hash to prevent duplicates
            $existing_deal = $this->search_deal_by_cart_hash( $cart_data['cart_hash'] );
            
            // Create or update contact
            $contact_result = $this->api->create_or_update_contact( 
                $cart_data['email'], 
                $this->prepare_contact_data( $cart_data )
            );
            
            if ( ! $contact_result['success'] ) {
                return array(
                    'success' => false,
                    'message' => 'Failed to create/update contact: ' . $contact_result['message']
                );
            }
            
            $contact_id = $contact_result['contact_id'];
            
            // Prepare deal data
            $deal_data = $this->prepare_abandoned_cart_deal_data( $cart_data );
            
            if ( $existing_deal ) {
                // Update existing abandoned cart deal
                $deal_result = $this->api->update_deal( $existing_deal['id'], $deal_data );
                $deal_id = $existing_deal['id'];
                $this->log_debug( "Updated existing abandoned cart deal: {$deal_id}" );
            } else {
                // Prepare associations for deal creation
                $associations = array();
                
                // Create contact association
                $association_spec = new \HubSpot\Client\Crm\Deals\Model\AssociationSpec();
                $association_spec->setAssociationCategory( 'HUBSPOT_DEFINED' );
                $association_spec->setAssociationTypeId( 3 ); // Deal to contact
                
                $to_object = new \HubSpot\Client\Crm\Deals\Model\PublicObjectId();
                $to_object->setId( $contact_id );
                
                $association = new \HubSpot\Client\Crm\Deals\Model\PublicAssociationsForObject();
                $association->setTypes( array( $association_spec ) );
                $association->setTo( $to_object );
                
                $associations[] = $association;
                
                // Create new abandoned cart deal with associations
                $deal_result = $this->api->create_deal_with_associations( $deal_data, $associations );
                if ( ! $deal_result['success'] ) {
                    return array(
                        'success' => false,
                        'message' => 'Failed to create deal: ' . $deal_result['message']
                    );
                }
                $deal_id = $deal_result['deal_id'];
                $this->log_debug( "Created new abandoned cart deal with contact association: {$deal_id}" );
            }
            
            // Line items for the cart (only rewritten when the cart changes)
            $this->sync_cart_line_items( $cart_data, $deal_id );
            
            return array(
                'success' => true,
                'deal_id' => $deal_id,
                'contact_id' => $contact_id,
                'is_update' => $existing_deal ? true : false
            );
            
        } catch ( Exception $e ) {
            $this->log_error( "Exception in sync_abandoned_cart: " . $e->getMessage() );
            return array(
                'success' => false,
                'message' => 'Exception: ' . $e->getMessage()
            );
        }
    }
    
    /**
     * Convert abandoned cart to completed order
     */
    public function convert_abandoned_cart_to_order( $cart_hash, $order ) {
        try {
            $this->log_debug( "Converting abandoned cart {$cart_hash} to order {$order->get_id()}" );
            
            // Search for existing abandoned cart deal
            $existing_deal = $this->search_deal_by_cart_hash( $cart_hash );
            
            if ( ! $existing_deal ) {
                // No existing deal found, sync as new order
                $this->log_debug( "No abandoned cart found for hash {$cart_hash}, syncing as new order" );
                return $this->sync_order( $order->get_id(), 'abandoned_cart_conversion' );
            }
            
            // Update contact with order data
            $contact_result = $this->api->create_or_update_contact( 
                $order->get_billing_email(), 
                $this->prepare_contact_data_from_order( $order )
            );
            
            if ( ! $contact_result['success'] ) {
                return array(
                    'success' => false,
                    'message' => 'Failed to update contact: ' . $contact_result['message']
                );
            }
            
            // Prepare updated deal data for completed order
            $deal_data = $this->prepare_completed_order_deal_data( $order, $cart_hash );
            
            // Update the existing deal
            $deal_result = $this->api->update_deal( $existing_deal['id'], $deal_data );
            
            if ( ! $deal_result['success'] ) {
                return array(
                    'success' => false,
                    'message' => 'Failed to convert deal: ' . $deal_result['message']
                );
            }
            
            $this->log_debug( "Successfully converted abandoned cart to order. Deal ID: {$existing_deal['id']}" );
            
            return array(
                'success' => true,
                'deal_id' => $existing_deal['id'],
                'contact_id' => $contact_result['contact_id'],
                'converted' => true
            );
            
        } catch ( Exception $e ) {
            $this->log_error( "Exception in convert_abandoned_cart_to_order: " . $e->getMessage() );
            return array(
                'success' => false,
                'message' => 'Exception: ' . $e->getMessage()
            );
        }
    }
    
    /**
     * Search for deal by cart hash
     */
    private function search_deal_by_cart_hash( $cart_hash ) {
        $this->log_debug( "Searching for existing deal with cart hash: {$cart_hash}" );
        
        $search_result = $this->api->search_deals( array(
            'filters' => array(
                array(
                    'propertyName' => 'cart_hash', // Use standard property name
                    'operator' => 'EQ',
                    'value' => $cart_hash
                )
            ),
            'properties' => array( 'id', 'dealname', 'dealstage', 'cart_hash' )
        ));
        
        $this->log_debug( "Deal search result: " . wp_json_encode( $search_result ) );
        
        if ( $search_result['success'] && ! empty( $search_result['deals'] ) ) {
            // Check for duplicate deals with same cart hash
            if ( count( $search_result['deals'] ) > 1 ) {
                $deal_ids = array_column( $search_result['deals'], 'id' );
                $this->log_error( "WARNING: Found " . count( $search_result['deals'] ) . " duplicate deals with cart hash {$cart_hash}: " . implode( ', ', $deal_ids ) . " - using first deal" );
            }
            
            $existing_deal = $search_result['deals'][0];
            $this->log_debug( "Found existing deal: " . $existing_deal['id'] . " - " . $existing_deal['dealname'] );
            return $existing_deal; // Return first match
        }
        
        $this->log_debug( "No existing deal found for cart hash: {$cart_hash}" );
        return null;
    }
    
    /**
     * Format phone number for HubSpot
     */
    private function format_phone_number( $phone ) {
        // Remove all non-numeric characters except +
        $phone = preg_replace( '/[^0-9+]/', '', $phone );
        
        // If phone is empty after cleaning, return empty string
        if ( empty( $phone ) ) {
            return '';
        }
        
        // If phone doesn't start with +, assume US number and add +1
        if ( ! str_starts_with( $phone, '+' ) ) {
            // If it's a 10-digit US number, add +1
            if ( strlen( $phone ) === 10 ) {
                $phone = '+1' . $phone;
            }
            // If it's an 11-digit number starting with 1, add +
            elseif ( strlen( $phone ) === 11 && str_starts_with( $phone, '1' ) ) {
                $phone = '+' . $phone;
            }
            // Otherwise, assume US and add +1
            else {
                $phone = '+1' . $phone;
            }
        }
        
        return $phone;
    }

    /**
     * Prepare contact data from cart data
     */
    private function prepare_contact_data( $cart_data ) {
        $contact_data = array(
            'email' => $cart_data['email'],
            'firstname' => $cart_data['first_name'] ?? '',
            'lastname' => $cart_data['last_name'] ?? ''
        );
        
        // Format phone number properly for HubSpot
        if ( ! empty( $cart_data['phone'] ) ) {
            $contact_data['phone'] = $this->format_phone_number( $cart_data['phone'] );
        }
        
        // Only add company if not empty
        if ( ! empty( $cart_data['company'] ) ) {
            $contact_data['company'] = $cart_data['company'];
        }
        
        // Add address data if available
        if ( ! empty( $cart_data['checkout_data'] ) ) {
            $checkout_data = $cart_data['checkout_data'];
            
            // Only add address fields if they have values
            if ( ! empty( $checkout_data['billing_city'] ) ) {
                $contact_data['city'] = $checkout_data['billing_city'];
            }
            if ( ! empty( $checkout_data['billing_state'] ) ) {
                $contact_data['state'] = $checkout_data['billing_state'];
            }
            if ( ! empty( $checkout_data['billing_postcode'] ) ) {
                $contact_data['zip'] = $checkout_data['billing_postcode'];
            }
            if ( ! empty( $checkout_data['billing_country'] ) ) {
                $contact_data['country'] = $checkout_data['billing_country'];
            }
            
            // Build address string only if we have components
            $address_parts = array_filter( array(
                $checkout_data['billing_address_1'] ?? '',
                $checkout_data['billing_address_2'] ?? '',
                $checkout_data['billing_city'] ?? '',
                $checkout_data['billing_state'] ?? '',
                $checkout_data['billing_postcode'] ?? '',
                $checkout_data['billing_country'] ?? ''
            ));
            
            if ( ! empty( $address_parts ) ) {
                $contact_data['address'] = implode( ', ', $address_parts );
            }
        }
        
        return $contact_data;
    }
    
    /**
     * Prepare contact data from order
     */
    private function prepare_contact_data_from_order( $order ) {
        return array(
            'email' => $order->get_billing_email(),
            'firstname' => $order->get_billing_first_name(),
            'lastname' => $order->get_billing_last_name(),
            'phone' => $this->format_phone_number( $order->get_billing_phone() ),
            'company' => $order->get_billing_company(),
            'address' => implode( ', ', array_filter( array(
                $order->get_billing_address_1(),
                $order->get_billing_address_2(),
                $order->get_billing_city(),
                $order->get_billing_state(),
                $order->get_billing_postcode(),
                $order->get_billing_country()
            ))),
            'city' => $order->get_billing_city(),
            'state' => $order->get_billing_state(),
            'zip' => $order->get_billing_postcode(),
            'country' => $order->get_billing_country()
        );
    }
    
    /**
     * Prepare abandoned cart deal data
     */
    private function prepare_abandoned_cart_deal_data( $cart_data ) {
        $settings = $this->settings;
        $site_prefix = $settings['site_prefix'] ?? '';
        
        $deal_data = array(
            'dealname' => '{' . $site_prefix . '} cart #' . substr( $cart_data['cart_hash'], 0, 8 ),
            'amount' => (string) round( floatval( $cart_data['cart_total'] ), 2 ),
            'dealstage' => $settings['deal_stages']['abandoned'] ?? '',
            'cart_hash' => $cart_data['cart_hash'], // Use standard property name
            'order_source' => 'abandoned_cart',
            'dealtype' => HubSpot_Sync_Milli_Order_Types::get_deal_type_for_skus(
                HubSpot_Sync_Milli_Order_Types::get_cart_skus( $cart_data['cart_items'] ?? array() )
            )
        );
        
        // Only add pipeline if it's configured
        if ( ! empty( $settings['deal_pipeline'] ) ) {
            $deal_data['pipeline'] = $settings['deal_pipeline'];
        }
        
        // Add deal owner if configured
        if ( ! empty( $settings['owner_id'] ) ) {
            $deal_data['hubspot_owner_id'] = $settings['owner_id'];
        }
        
        // Add tax and discount information if available
        if ( isset( $cart_data['cart_tax'] ) && $cart_data['cart_tax'] > 0 ) {
            $deal_data['tax_amount'] = (string) round( floatval( $cart_data['cart_tax'] ), 2 );
        }
        
        if ( isset( $cart_data['discount_total'] ) && $cart_data['discount_total'] > 0 ) {
            $deal_data['discount_amount'] = (string) round( floatval( $cart_data['discount_total'] ), 2 );
        }
        
        // Add coupon codes if available
        if ( ! empty( $cart_data['applied_coupons'] ) ) {
            $deal_data['coupon_codes'] = implode( ', ', $cart_data['applied_coupons'] );
        }
        
        // Add cart items information if available
        if ( ! empty( $cart_data['cart_items'] ) ) {
            $product_names = array();
            foreach ( $cart_data['cart_items'] as $cart_item ) {
                if ( isset( $cart_item['data'] ) ) {
                    // Clean product name and limit length to prevent API errors
                    $product_name = $cart_item['data']->get_name();
                    $product_name = sanitize_text_field( $product_name );
                    $product_names[] = $product_name . ' (x' . $cart_item['quantity'] . ')';
                }
            }
            if ( ! empty( $product_names ) ) {
                $products_string = implode( '; ', $product_names );
                // Limit to 1000 characters to prevent HubSpot field length errors
                if ( strlen( $products_string ) > 1000 ) {
                    $products_string = substr( $products_string, 0, 997 ) . '...';
                }
                $deal_data['products'] = $products_string;
            }
        }
        
        // Remove any empty values that could cause validation errors
        $deal_data = array_filter( $deal_data, function( $value ) {
            return $value !== '' && $value !== null && $value !== array();
        } );
        
        // Log the deal data being sent for debugging
        error_log( '[HubSpot Sync - Milli] DEBUG: Deal data being sent: ' . wp_json_encode( $deal_data ) );
        
        // Verify cart_hash is present in deal data
        if ( empty( $deal_data['cart_hash'] ) ) {
            error_log( '[HubSpot Sync - Milli] WARNING: cart_hash is missing from deal data!' );
        } else {
            error_log( '[HubSpot Sync - Milli] DEBUG: cart_hash in deal data: ' . $deal_data['cart_hash'] );
        }
        
        return $deal_data;
    }
    
    /**
     * Prepare completed order deal data
     */
    private function prepare_completed_order_deal_data( $order, $cart_hash ) {
        $settings = $this->settings;
        $site_prefix = $settings['site_prefix'] ?? '';
        
        $deal_data = array(
            'dealname' => '{' . $site_prefix . '} Order #' . $order->get_order_number(),
            'amount' => (string) round( floatval( $order->get_total() ), 2 ),
            'dealstage' => $this->get_deal_stage_for_order_status( $order->get_status() ),
            'cart_hash' => $cart_hash, // Keep cart hash for tracking - use consistent property name
            'woocommerce_order_id' => (string) $order->get_id(),
            'order_source' => 'converted_from_abandoned_cart',
            'order_status' => $order->get_status(),
            'order_date' => $order->get_date_created()->format( 'Y-m-d H:i:s' ),
            'order_total' => $order->get_total(),
            'tax_amount' => $order->get_total_tax()
        );
        
        // Add discount information
        if ( $order->get_total_discount() > 0 ) {
            $deal_data['discount_amount'] = $order->get_total_discount();
        }
        
        // Add coupon codes
        $coupons = $order->get_coupon_codes();
        if ( ! empty( $coupons ) ) {
            $deal_data['coupon_codes'] = implode( ', ', $coupons );
        }

        // Deal Type and VA Station ID
        $deal_data = array_merge( $deal_data, $this->get_order_type_deal_properties( $order ) );
        
        return $deal_data;
    }
    
    /**
     * Get deal stage for order status
     */
    private function get_deal_stage_for_order_status( $status ) {
        $stages = $this->settings['deal_stages'] ?? array();
        
        switch ( $status ) {
            case 'completed':
                return $stages['won'] ?? '';
            case 'processing':
                return $stages['processing'] ?? $stages['won'] ?? '';
            case 'cancelled':
                return $stages['cancelled'] ?? '';
            case 'refunded':
                return $stages['refunded'] ?? '';
            case 'failed':
                return $stages['failed'] ?? '';
            default:
                return $stages['processing'] ?? '';
        }
    }
}