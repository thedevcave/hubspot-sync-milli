<?php
/**
 * HubSpot API wrapper class
 *
 * @package HubSpot_Sync_Milli
 * @since 1.0.0
 */

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class HubSpot_Sync_Milli_HubSpot_API {
    
    /**
     * API settings
     */
    private $settings;
    
    /**
     * HubSpot client
     */
    private $client;
    
    /**
     * Constructor
     */
    public function __construct( $settings ) {
        $this->settings = $settings;
        $this->init_client();
    }
    
    /**
     * Initialize HubSpot client
     */
    private function init_client() {
        if ( empty( $this->settings['api_token'] ) ) {
            return;
        }
        
        if ( ! class_exists( 'HubSpot\Factory' ) ) {
            error_log( '[HubSpot Sync - Milli] ERROR: HubSpot SDK not found. Make sure vendor/autoload.php is loaded.' );
            return;
        }
        
        try {
            $this->client = HubSpot\Factory::createWithAccessToken( $this->settings['api_token'] );
        } catch ( Exception $e ) {
            error_log( '[HubSpot Sync - Milli] ERROR: Failed to initialize HubSpot client: ' . $e->getMessage() );
        }
    }
    
    /**
     * Test API connection.
     *
     * Reads one record of each object type the plugin uses, so a Service Key
     * missing a scope is caught here instead of when an order fails to sync.
     * Write scopes can't be checked without writing data.
     */
    public function test_connection() {
        if ( ! $this->client ) {
            return array(
                'success' => false,
                'message' => __( 'Could not initialize HubSpot client. Check your HubSpot Service Key.', 'hubspot-sync-milli' )
            );
        }

        $client = $this->client;
        $checks = array(
            'contacts' => array(
                'label'  => __( 'Contacts', 'hubspot-sync-milli' ),
                'scopes' => 'crm.objects.contacts.read / write',
                'call'   => function() use ( $client ) { $client->crm()->contacts()->basicApi()->getPage( 1 ); },
            ),
            'companies' => array(
                'label'  => __( 'Companies', 'hubspot-sync-milli' ),
                'scopes' => 'crm.objects.companies.read / write',
                'call'   => function() use ( $client ) { $client->crm()->companies()->basicApi()->getPage( 1 ); },
            ),
            'deals' => array(
                'label'  => __( 'Deals', 'hubspot-sync-milli' ),
                'scopes' => 'crm.objects.deals.read / write',
                'call'   => function() use ( $client ) { $client->crm()->deals()->basicApi()->getPage( 1 ); },
            ),
            'line_items' => array(
                'label'  => __( 'Line items', 'hubspot-sync-milli' ),
                'scopes' => 'crm.objects.line_items.read / write',
                'call'   => function() use ( $client ) { $client->crm()->lineItems()->basicApi()->getPage( 1 ); },
            ),
            'products' => array(
                'label'  => __( 'Products', 'hubspot-sync-milli' ),
                'scopes' => 'e-commerce',
                'call'   => function() use ( $client ) { $client->crm()->products()->basicApi()->getPage( 1 ); },
            ),
            'devices' => array(
                'label'  => __( 'Devices (custom object)', 'hubspot-sync-milli' ),
                'scopes' => 'crm.objects.custom.read / write',
                'call'   => function() use ( $client ) { $client->crm()->objects()->basicApi()->getPage( 'devices', 1 ); },
            ),
        );

        $results = array();
        $failed  = array();

        foreach ( $checks as $key => $check ) {
            try {
                call_user_func( $check['call'] );
                $results[ $key ] = array( 'label' => $check['label'], 'ok' => true );
            } catch ( Exception $e ) {
                $code = (int) $e->getCode();

                if ( 401 === $code ) {
                    return array(
                        'success' => false,
                        'message' => __( 'HubSpot rejected the key (401). Check that the Service Key is correct and has not been rotated or deleted.', 'hubspot-sync-milli' )
                    );
                }

                $reason = 403 === $code
                    /* translators: %s: HubSpot scope names */
                    ? sprintf( __( 'missing scope: %s', 'hubspot-sync-milli' ), $check['scopes'] )
                    : $e->getMessage();

                $results[ $key ] = array( 'label' => $check['label'], 'ok' => false, 'reason' => $reason );
                $failed[]        = $check['label'] . ' (' . $reason . ')';
            }
        }

        if ( ! empty( $failed ) ) {
            return array(
                'success' => false,
                /* translators: %s: list of failed checks */
                'message' => sprintf( __( 'Connected, but the key can\'t read: %s', 'hubspot-sync-milli' ), implode( '; ', $failed ) ),
                'checks'  => $results
            );
        }

        return array(
            'success' => true,
            'message' => __( 'Connection successful! The key can read contacts, companies, deals, line items, products and devices.', 'hubspot-sync-milli' ),
            'checks'  => $results
        );
    }
    
    /**
     * Search for contact by email
     */
    public function search_contact( $email ) {
        if ( ! $this->client ) {
            return null;
        }
        
        try {
            $filter = new \HubSpot\Client\Crm\Contacts\Model\Filter();
            $filter->setOperator( 'EQ' )
                   ->setPropertyName( 'email' )
                   ->setValue( $email );
                   
            $filter_group = new \HubSpot\Client\Crm\Contacts\Model\FilterGroup();
            $filter_group->setFilters( [$filter] );
            
            $search_request = new \HubSpot\Client\Crm\Contacts\Model\PublicObjectSearchRequest();
            $search_request->setFilterGroups( [$filter_group] );
            
            $results = $this->client->crm()->contacts()->searchApi()->doSearch( $search_request );
            $contacts = $results->getResults();
            
            return ! empty( $contacts ) ? $contacts[0] : null;
            
        } catch ( Exception $e ) {
            error_log( 'HubSpot Search Contact Error: ' . $e->getMessage() );
            return null;
        }
    }
    
    /**
     * Create or update contact
     */
    public function upsert_contact( $contact_data, $contact_id = null ) {
        if ( ! $this->client ) {
            return false;
        }
        
        try {
            if ( $contact_id ) {
                // Update existing contact
                $contact_input = new \HubSpot\Client\Crm\Contacts\Model\SimplePublicObjectInput();
                $contact_input->setProperties( $contact_data );
                
                $contact = $this->client->crm()->contacts()->basicApi()->update( $contact_id, $contact_input );
            } else {
                // Create new contact
                $contact_input = new \HubSpot\Client\Crm\Contacts\Model\SimplePublicObjectInputForCreate();
                $contact_input->setProperties( $contact_data );
                
                $contact = $this->client->crm()->contacts()->basicApi()->create( $contact_input );
            }
            
            return $contact;
            
        } catch ( Exception $e ) {
            // Log complete error response for debugging
            $error_message = $e->getMessage();
            error_log( 'HubSpot Upsert Contact Error: ' . $error_message );
            
            // Try to extract full response body if available
            if ( method_exists( $e, 'getResponse' ) && $e->getResponse() ) {
                $response_body = (string) $e->getResponse()->getBody();
                error_log( 'HubSpot Upsert Contact Full Response: ' . $response_body );
            }
            
            return false;
        }
    }
    
    /**
     * Search for deal by unique cart ID
     */
    public function search_deal( $unique_cart_id ) {
        if ( ! $this->client ) {
            return null;
        }
        
        try {
            $filter = new \HubSpot\Client\Crm\Deals\Model\Filter();
            $filter->setOperator( 'EQ' )
                   ->setPropertyName( 'woocommerce_unique_cart_id' )
                   ->setValue( $unique_cart_id );
                   
            $filter_group = new \HubSpot\Client\Crm\Deals\Model\FilterGroup();
            $filter_group->setFilters( [$filter] );
            
            $search_request = new \HubSpot\Client\Crm\Deals\Model\PublicObjectSearchRequest();
            $search_request->setFilterGroups( [$filter_group] );
            
            $results = $this->client->crm()->deals()->searchApi()->doSearch( $search_request );
            $deals = $results->getResults();
            
            return ! empty( $deals ) ? $deals[0] : null;
            
        } catch ( Exception $e ) {
            error_log( 'HubSpot Search Deal Error: ' . $e->getMessage() );
            return null;
        }
    }
    
    /**
     * Create or update deal
     */
    public function upsert_deal( $deal_data, $deal_id = null, $associations = array() ) {
        if ( ! $this->client ) {
            return false;
        }
        
        try {
            if ( $deal_id ) {
                // Update existing deal
                $deal_input = new \HubSpot\Client\Crm\Deals\Model\SimplePublicObjectInput();
                $deal_input->setProperties( $deal_data );
                
                $deal = $this->client->crm()->deals()->basicApi()->update( $deal_id, $deal_input );
            } else {
                // Create new deal
                $deal_input = new \HubSpot\Client\Crm\Deals\Model\SimplePublicObjectInputForCreate();
                $deal_input->setProperties( $deal_data );
                
                if ( ! empty( $associations ) ) {
                    $deal_input->setAssociations( $associations );
                }
                
                $deal = $this->client->crm()->deals()->basicApi()->create( $deal_input );
            }
            
            return $deal;
            
        } catch ( Exception $e ) {
            // Log complete error response for debugging
            $error_message = $e->getMessage();
            error_log( 'HubSpot Upsert Deal Error: ' . $error_message );
            
            // Try to extract full response body if available
            if ( method_exists( $e, 'getResponse' ) && $e->getResponse() ) {
                $response_body = (string) $e->getResponse()->getBody();
                error_log( 'HubSpot Upsert Deal Full Response: ' . $response_body );
            }
            
            return false;
        }
    }
    
    /**
     * Search for company by name
     */
    public function search_company( $company_name ) {
        if ( ! $this->client ) {
            return null;
        }
        
        try {
            $filter = new \HubSpot\Client\Crm\Companies\Model\Filter();
            $filter->setOperator( 'EQ' )
                   ->setPropertyName( 'name' )
                   ->setValue( $company_name );
                   
            $filter_group = new \HubSpot\Client\Crm\Companies\Model\FilterGroup();
            $filter_group->setFilters( [$filter] );
            
            $search_request = new \HubSpot\Client\Crm\Companies\Model\PublicObjectSearchRequest();
            $search_request->setFilterGroups( [$filter_group] );
            
            $results = $this->client->crm()->companies()->searchApi()->doSearch( $search_request );
            $companies = $results->getResults();
            
            return ! empty( $companies ) ? $companies[0] : null;
            
        } catch ( Exception $e ) {
            error_log( 'HubSpot Search Company Error: ' . $e->getMessage() );
            return null;
        }
    }
    
    /**
     * Create company
     */
    public function create_company( $company_data ) {
        if ( ! $this->client ) {
            return false;
        }
        
        try {
            $company_input = new \HubSpot\Client\Crm\Companies\Model\SimplePublicObjectInputForCreate();
            $company_input->setProperties( $company_data );
            
            $company = $this->client->crm()->companies()->basicApi()->create( $company_input );
            return $company;
            
        } catch ( Exception $e ) {
            error_log( 'HubSpot Create Company Error: ' . $e->getMessage() );
            return false;
        }
    }
    
    /**
     * Create device custom object
     */
    public function create_device( $device_properties, $associations = array() ) {
        if ( ! $this->client ) {
            return false;
        }
        
        try {
            $device_input = new \HubSpot\Client\Crm\Objects\Model\SimplePublicObjectInputForCreate();
            $device_input->setProperties( $device_properties );
            
            // Add associations if provided
            if ( ! empty( $associations ) ) {
                $association_objects = array();
                
                foreach ( $associations as $association ) {
                    $association_obj = new \HubSpot\Client\Crm\Objects\Model\PublicAssociationsForObject();
                    
                    $to_object = new \HubSpot\Client\Crm\Objects\Model\PublicObjectId();
                    $to_object->setId( $association['to']['id'] );
                    $association_obj->setTo( $to_object );
                    
                    $association_types = array();
                    foreach ( $association['types'] as $type ) {
                        $association_spec = new \HubSpot\Client\Crm\Objects\Model\AssociationSpec();
                        $association_spec->setAssociationCategory( $type['associationCategory'] );
                        $association_spec->setAssociationTypeId( $type['associationTypeId'] );
                        $association_types[] = $association_spec;
                    }
                    
                    $association_obj->setTypes( $association_types );
                    $association_objects[] = $association_obj;
                }
                
                $device_input->setAssociations( $association_objects );
            }
            
            // Create device using custom object type 'devices'
            $device = $this->client->crm()->objects()->basicApi()->create( 'devices', $device_input );
            return $device;
            
        } catch ( Exception $e ) {
            error_log( 'HubSpot Create Device Error: ' . $e->getMessage() );
            return false;
        }
    }
    
    /**
     * Get device by serial number
     */
    public function get_device_by_serial( $serial_number ) {
        if ( ! $this->client ) {
            return false;
        }
        
        try {
            $search_request = new \HubSpot\Client\Crm\Objects\Model\PublicObjectSearchRequest();
            
            // Create filter for serial_numbers property
            $filter = new \HubSpot\Client\Crm\Objects\Model\Filter();
            $filter->setOperator( 'EQ' );
            $filter->setPropertyName( 'serial_numbers' );
            $filter->setValue( $serial_number );
            
            $filter_group = new \HubSpot\Client\Crm\Objects\Model\FilterGroup();
            $filter_group->setFilters( [ $filter ] );
            
            $search_request->setFilterGroups( [ $filter_group ] );
            $search_request->setProperties( [ 'serial_numbers' ] );
            $search_request->setLimit( 1 );
            
            $response = $this->client->crm()->objects()->searchApi()->doSearch( 'devices', $search_request );
            
            if ( $response->getResults() && count( $response->getResults() ) > 0 ) {
                return $response->getResults()[0];
            }
            
            return false;
            
        } catch ( Exception $e ) {
            error_log( 'HubSpot Get Device Error: ' . $e->getMessage() );
            return false;
        }
    }
    
    /**
     * Create association between device and other object
     */
    public function create_device_association( $device_id, $target_id, $target_type, $association_type_id ) {
        if ( ! $this->client ) {
            return false;
        }
        
        try {
            $association_spec = new \HubSpot\Client\Crm\Associations\V4\Model\PublicAssociationMultiPost();
            $association_spec->setFromObjectType( 'devices' );
            $association_spec->setToObjectType( $target_type );
            $association_spec->setFromObjectId( $device_id );
            $association_spec->setToObjectId( $target_id );
            $association_spec->setAssociationTypeId( $association_type_id );
            
            $result = $this->client->crm()->associations()->v4()->basicApi()->create( $association_spec );
            return $result;
            
        } catch ( Exception $e ) {
            error_log( 'HubSpot Create Device Association Error: ' . $e->getMessage() );
            return false;
        }
    }
    
    /**
     * Get client instance
     */
    public function get_client() {
        return $this->client;
    }
    
    /**
     * Search for deals with flexible filtering
     */
    public function search_deals( $search_params ) {
        if ( ! $this->client ) {
            return array( 'success' => false, 'message' => 'No HubSpot client' );
        }
        
        try {
            error_log( '[HubSpot Sync - Milli] DEBUG: Searching deals with params: ' . wp_json_encode( $search_params ) );
            
            $filter_groups = array();
            
            if ( isset( $search_params['filters'] ) ) {
                $filters = array();
                foreach ( $search_params['filters'] as $filter_data ) {
                    $filter = new \HubSpot\Client\Crm\Deals\Model\Filter();
                    $filter->setOperator( $filter_data['operator'] )
                           ->setPropertyName( $filter_data['propertyName'] )
                           ->setValue( $filter_data['value'] );
                    $filters[] = $filter;
                }
                
                $filter_group = new \HubSpot\Client\Crm\Deals\Model\FilterGroup();
                $filter_group->setFilters( $filters );
                $filter_groups[] = $filter_group;
            }
            
            $search_request = new \HubSpot\Client\Crm\Deals\Model\PublicObjectSearchRequest();
            $search_request->setFilterGroups( $filter_groups );
            
            if ( isset( $search_params['properties'] ) ) {
                $search_request->setProperties( $search_params['properties'] );
            }
            
            $results = $this->client->crm()->deals()->searchApi()->doSearch( $search_request );
            $deals = $results->getResults();
            
            error_log( '[HubSpot Sync - Milli] DEBUG: Found ' . count( $deals ) . ' deals in search results' );
            
            $formatted_deals = array();
            foreach ( $deals as $deal ) {
                $properties = $deal->getProperties();
                
                // Format deal data to match expected structure
                $formatted_deal = array(
                    'id' => $deal->getId(),
                    'dealname' => $properties['dealname'] ?? '',
                    'dealstage' => $properties['dealstage'] ?? '',
                    'cart_hash' => $properties['cart_hash'] ?? ''
                );
                
                $formatted_deals[] = $formatted_deal;
                error_log( '[HubSpot Sync - Milli] DEBUG: Found deal: ' . wp_json_encode( $formatted_deal ) );
            }
            
            return array( 
                'success' => true, 
                'deals' => $formatted_deals 
            );
            
        } catch ( Exception $e ) {
            $error_message = $e->getMessage();
            error_log( 'HubSpot Search Deals Error: ' . $error_message );
            
            // Try to extract full response body if available
            if ( method_exists( $e, 'getResponse' ) && $e->getResponse() ) {
                $response_body = (string) $e->getResponse()->getBody();
                error_log( 'HubSpot Search Deals Full Response: ' . $response_body );
            }
            
            return array( 
                'success' => false, 
                'message' => $error_message 
            );
        }
    }
    
    /**
     * Create or update contact
     */
    public function create_or_update_contact( $email, $contact_data ) {
        if ( ! $this->client ) {
            return array( 'success' => false, 'message' => 'No HubSpot client' );
        }
        
        try {
            // First, search for existing contact
            $existing_contact = $this->search_contact( $email );
            
            if ( $existing_contact ) {
                // Update existing contact
                $result = $this->upsert_contact( $contact_data, $existing_contact->getId() );
                return array( 
                    'success' => true, 
                    'contact_id' => $existing_contact->getId(),
                    'is_update' => true
                );
            } else {
                // Create new contact
                $result = $this->upsert_contact( $contact_data );
                if ( $result ) {
                    return array( 
                        'success' => true, 
                        'contact_id' => $result->getId(),
                        'is_update' => false
                    );
                }
            }
            
            return array( 'success' => false, 'message' => 'Failed to create/update contact' );
            
        } catch ( Exception $e ) {
            error_log( 'HubSpot Create/Update Contact Error: ' . $e->getMessage() );
            return array( 
                'success' => false, 
                'message' => $e->getMessage() 
            );
        }
    }
    
    /**
     * Create deal with associations
     */
    public function create_deal_with_associations( $deal_data, $associations = array() ) {
        if ( ! $this->client ) {
            return array( 'success' => false, 'message' => 'No HubSpot client' );
        }
        
        try {
            $result = $this->upsert_deal( $deal_data, null, $associations );
            if ( $result ) {
                return array( 
                    'success' => true, 
                    'deal_id' => $result->getId() 
                );
            }
            
            return array( 'success' => false, 'message' => 'Failed to create deal' );
            
        } catch ( Exception $e ) {
            error_log( 'HubSpot Create Deal with Associations Error: ' . $e->getMessage() );
            return array( 
                'success' => false, 
                'message' => $e->getMessage() 
            );
        }
    }

    /**
     * Create deal
     */
    public function create_deal( $deal_data ) {
        if ( ! $this->client ) {
            return array( 'success' => false, 'message' => 'No HubSpot client' );
        }
        
        try {
            $result = $this->upsert_deal( $deal_data );
            if ( $result ) {
                return array( 
                    'success' => true, 
                    'deal_id' => $result->getId() 
                );
            }
            
            return array( 'success' => false, 'message' => 'Failed to create deal' );
            
        } catch ( Exception $e ) {
            error_log( 'HubSpot Create Deal Error: ' . $e->getMessage() );
            return array( 
                'success' => false, 
                'message' => $e->getMessage() 
            );
        }
    }
    
    /**
     * Update deal
     */
    public function update_deal( $deal_id, $deal_data ) {
        if ( ! $this->client ) {
            return array( 'success' => false, 'message' => 'No HubSpot client' );
        }
        
        try {
            $result = $this->upsert_deal( $deal_data, $deal_id );
            return array( 'success' => true, 'deal_id' => $deal_id );
            
        } catch ( Exception $e ) {
            error_log( 'HubSpot Update Deal Error: ' . $e->getMessage() );
            return array( 
                'success' => false, 
                'message' => $e->getMessage() 
            );
        }
    }
    
    /**
     * Create association between objects
     */
    public function create_association( $from_object_type, $from_id, $to_object_type, $to_id, $association_type ) {
        if ( ! $this->client ) {
            return array( 'success' => false, 'message' => 'No HubSpot client' );
        }
        
        try {
            $association_spec = new \HubSpot\Client\Crm\Associations\V4\Model\AssociationSpec();
            $association_spec->setAssociationCategory( \HubSpot\Client\Crm\Associations\V4\Model\AssociationSpec::ASSOCIATION_CATEGORY_HUBSPOT_DEFINED )
                            ->setAssociationTypeId( $this->get_association_type_id( $association_type ) );
                            
            $batch_input = new \HubSpot\Client\Crm\Associations\V4\Model\BatchInputPublicAssociationMultiPost();
            $batch_input->setFrom( array( 'id' => $from_id ) )
                       ->setTo( array( 'id' => $to_id ) )
                       ->setTypes( array( $association_spec ) );
                       
            $this->client->crm()->associations()->v4()->batchApi()->create( 
                $from_object_type,
                $to_object_type, 
                array( $batch_input )
            );
            
            return array( 'success' => true );
            
        } catch ( Exception $e ) {
            // Log complete error response for debugging  
            $error_message = $e->getMessage();
            error_log( 'HubSpot Create Association Error: ' . $error_message );
            
            // Try to extract full response body if available
            if ( method_exists( $e, 'getResponse' ) && $e->getResponse() ) {
                $response_body = (string) $e->getResponse()->getBody();
                error_log( 'HubSpot Association Full Response: ' . $response_body );
            }
            
            return array( 
                'success' => false, 
                'message' => $error_message 
            );
        }
    }
    
    /**
     * HubSpot-defined association type IDs used by the order sync.
     */
    const ASSOC_DEAL_TO_COMPANY_PRIMARY    = 5;
    const ASSOC_LINE_ITEM_TO_DEAL          = 20;
    const ASSOC_CONTACT_TO_COMPANY_PRIMARY = 1;

    /**
     * Search companies where a property equals a value.
     *
     * @param string $property Company property name.
     * @param string $value    Value to match.
     * @return array Company IDs (may be empty). Null on API error.
     */
    public function search_company_ids_by_property( $property, $value ) {
        if ( ! $this->client || '' === (string) $value ) {
            return array();
        }

        try {
            $filter = new \HubSpot\Client\Crm\Companies\Model\Filter();
            $filter->setOperator( 'EQ' )
                   ->setPropertyName( $property )
                   ->setValue( (string) $value );

            $filter_group = new \HubSpot\Client\Crm\Companies\Model\FilterGroup();
            $filter_group->setFilters( array( $filter ) );

            $search_request = new \HubSpot\Client\Crm\Companies\Model\PublicObjectSearchRequest();
            $search_request->setFilterGroups( array( $filter_group ) );
            $search_request->setProperties( array( 'name', $property ) );
            $search_request->setLimit( 10 );

            $results = $this->client->crm()->companies()->searchApi()->doSearch( $search_request );

            $ids = array();
            foreach ( (array) $results->getResults() as $company ) {
                $ids[] = (string) $company->getId();
            }

            return $ids;

        } catch ( Exception $e ) {
            $this->log_api_exception( "Search companies by {$property}", $e );
            return null;
        }
    }

    /**
     * Update company properties.
     *
     * @param string $company_id
     * @param array  $properties
     * @return bool
     */
    public function update_company( $company_id, $properties ) {
        if ( ! $this->client ) {
            return false;
        }

        try {
            $input = new \HubSpot\Client\Crm\Companies\Model\SimplePublicObjectInput();
            $input->setProperties( $properties );

            $this->client->crm()->companies()->basicApi()->update( $company_id, $input );
            return true;

        } catch ( Exception $e ) {
            $this->log_api_exception( "Update company {$company_id}", $e );
            return false;
        }
    }

    /**
     * Get the IDs of objects associated with a record (v4 associations).
     *
     * @param string $from_type e.g. deals, contacts.
     * @param string $from_id
     * @param string $to_type   e.g. companies, line_items.
     * @return array|null List of [ 'id' => string, 'type_ids' => int[] ], null on API error.
     */
    public function get_associations( $from_type, $from_id, $to_type ) {
        if ( ! $this->client ) {
            return null;
        }

        try {
            $associations = array();
            $after        = null;

            do {
                $page = $this->client->crm()->associations()->v4()->basicApi()->getPage( $from_type, $from_id, $to_type, $after, 500 );

                foreach ( (array) $page->getResults() as $result ) {
                    $type_ids = array();
                    foreach ( (array) $result->getAssociationTypes() as $type ) {
                        $type_ids[] = (int) $type->getTypeId();
                    }

                    $associations[] = array(
                        'id'       => (string) $result->getToObjectId(),
                        'type_ids' => $type_ids,
                    );
                }

                $paging = $page->getPaging();
                $after  = ( $paging && $paging->getNext() ) ? $paging->getNext()->getAfter() : null;
            } while ( $after );

            return $associations;

        } catch ( Exception $e ) {
            $this->log_api_exception( "Get {$from_type} {$from_id} -> {$to_type} associations", $e );
            return null;
        }
    }

    /**
     * Associate two records with a HubSpot-defined association type (v4).
     *
     * @return bool
     */
    public function associate( $from_type, $from_id, $to_type, $to_id, $association_type_id ) {
        if ( ! $this->client ) {
            return false;
        }

        try {
            $spec = new \HubSpot\Client\Crm\Associations\V4\Model\AssociationSpec();
            $spec->setAssociationCategory( \HubSpot\Client\Crm\Associations\V4\Model\AssociationSpec::ASSOCIATION_CATEGORY_HUBSPOT_DEFINED )
                 ->setAssociationTypeId( (int) $association_type_id );

            $this->client->crm()->associations()->v4()->basicApi()->create( $from_type, $from_id, $to_type, $to_id, array( $spec ) );
            return true;

        } catch ( Exception $e ) {
            $this->log_api_exception( "Associate {$from_type} {$from_id} -> {$to_type} {$to_id}", $e );
            return false;
        }
    }

    /**
     * Remove all associations between two records (v4).
     *
     * @return bool
     */
    public function remove_association( $from_type, $from_id, $to_type, $to_id ) {
        if ( ! $this->client ) {
            return false;
        }

        try {
            $this->client->crm()->associations()->v4()->basicApi()->archive( $from_type, $from_id, $to_type, $to_id );
            return true;

        } catch ( Exception $e ) {
            $this->log_api_exception( "Remove association {$from_type} {$from_id} -> {$to_type} {$to_id}", $e );
            return false;
        }
    }

    /**
     * Find a HubSpot product ID by SKU (cached per request).
     *
     * @param string $sku
     * @return string Product ID, or '' when not found.
     */
    public function get_product_id_by_sku( $sku ) {
        static $cache = array();

        $sku = trim( (string) $sku );
        if ( ! $this->client || '' === $sku ) {
            return '';
        }

        if ( array_key_exists( $sku, $cache ) ) {
            return $cache[ $sku ];
        }

        try {
            $filter = new \HubSpot\Client\Crm\Products\Model\Filter();
            $filter->setOperator( 'EQ' )
                   ->setPropertyName( 'hs_sku' )
                   ->setValue( $sku );

            $filter_group = new \HubSpot\Client\Crm\Products\Model\FilterGroup();
            $filter_group->setFilters( array( $filter ) );

            $search_request = new \HubSpot\Client\Crm\Products\Model\PublicObjectSearchRequest();
            $search_request->setFilterGroups( array( $filter_group ) );
            $search_request->setProperties( array( 'name', 'hs_sku' ) );
            $search_request->setLimit( 10 );

            $results = $this->client->crm()->products()->searchApi()->doSearch( $search_request );

            // HubSpot's EQ search is case-insensitive; require an exact SKU match.
            $cache[ $sku ] = '';
            foreach ( (array) $results->getResults() as $product ) {
                $properties = $product->getProperties();
                if ( isset( $properties['hs_sku'] ) && $properties['hs_sku'] === $sku ) {
                    $cache[ $sku ] = (string) $product->getId();
                    break;
                }
            }

            return $cache[ $sku ];

        } catch ( Exception $e ) {
            $this->log_api_exception( "Search product by SKU {$sku}", $e );
            return '';
        }
    }

    /**
     * Create a line item associated with a deal.
     *
     * @param array  $properties Line item properties.
     * @param string $deal_id
     * @return string|false Line item ID.
     */
    public function create_deal_line_item( $properties, $deal_id ) {
        if ( ! $this->client ) {
            return false;
        }

        try {
            $spec = new \HubSpot\Client\Crm\LineItems\Model\AssociationSpec();
            $spec->setAssociationCategory( 'HUBSPOT_DEFINED' )
                 ->setAssociationTypeId( self::ASSOC_LINE_ITEM_TO_DEAL );

            $to = new \HubSpot\Client\Crm\LineItems\Model\PublicObjectId();
            $to->setId( (string) $deal_id );

            $association = new \HubSpot\Client\Crm\LineItems\Model\PublicAssociationsForObject();
            $association->setTypes( array( $spec ) )
                        ->setTo( $to );

            $input = new \HubSpot\Client\Crm\LineItems\Model\SimplePublicObjectInputForCreate();
            $input->setProperties( $properties )
                  ->setAssociations( array( $association ) );

            $line_item = $this->client->crm()->lineItems()->basicApi()->create( $input );
            return (string) $line_item->getId();

        } catch ( Exception $e ) {
            $this->log_api_exception( "Create line item for deal {$deal_id}", $e );
            return false;
        }
    }

    /**
     * Delete (archive) a line item.
     *
     * @param string $line_item_id
     * @return bool
     */
    public function delete_line_item( $line_item_id ) {
        if ( ! $this->client ) {
            return false;
        }

        try {
            $this->client->crm()->lineItems()->basicApi()->archive( $line_item_id );
            return true;

        } catch ( Exception $e ) {
            $this->log_api_exception( "Delete line item {$line_item_id}", $e );
            return false;
        }
    }

    /**
     * Log an API exception with the response body when available.
     *
     * @param string    $context
     * @param Exception $e
     */
    private function log_api_exception( $context, $e ) {
        error_log( '[HubSpot Sync - Milli] ERROR: ' . $context . ' failed: ' . $e->getMessage() );

        if ( method_exists( $e, 'getResponseBody' ) && $e->getResponseBody() ) {
            $body = $e->getResponseBody();
            error_log( '[HubSpot Sync - Milli] ERROR: ' . $context . ' response: ' . ( is_string( $body ) ? $body : wp_json_encode( $body ) ) );
        }
    }

    /**
     * Get association type ID for common association types
     */
    private function get_association_type_id( $association_type ) {
        $association_map = array(
            'deal_to_contact' => 3,
            'contact_to_deal' => 4,
            'deal_to_company' => 5,
            'company_to_deal' => 6
        );
        
        return $association_map[ $association_type ] ?? 3;
    }
}