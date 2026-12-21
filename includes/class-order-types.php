<?php
/**
 * Order type helpers
 *
 * Classifies orders and carts by exact product SKU (eCommerce, VA, HCP Drop-Ship,
 * Demo Unit) and finds the order items that carry device serial numbers.
 *
 * @package HubSpot_Sync_Milli
 * @since 1.1.0
 */

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class HubSpot_Sync_Milli_Order_Types {

    /**
     * HubSpot `dealtype` values.
     */
    const DEAL_TYPE_ECOMMERCE = 'eCommerce';
    const DEAL_TYPE_VA        = 'VA';
    const DEAL_TYPE_HCP       = 'HCP Drop-Ship';
    const DEAL_TYPE_DEMO      = 'Demo Unit';

    /**
     * Clinic product SKUs.
     */
    const SKU_VA_DROPSHIP  = 'FG0330_Clinics-VA';
    const SKU_HCP_DROPSHIP = 'FG0330_Clinics';
    const SKU_DEMO_UNIT    = 'FG0330_D';
    const SKU_STANDARD     = 'FG0330_';

    /**
     * Order meta key for the VA Station ID entered at checkout.
     */
    const STATION_META_KEY = '_va_station_id';

    /**
     * Role that orders on behalf of VA centers and must enter a Station ID.
     */
    const STATION_ROLE = 'materna_admin';

    /**
     * Exact SKU => deal type. Any SKU not listed is eCommerce.
     *
     * @return array
     */
    public static function get_sku_deal_types() {
        return apply_filters( 'hubspot_sync_milli_sku_deal_types', array(
            self::SKU_VA_DROPSHIP  => self::DEAL_TYPE_VA,
            self::SKU_HCP_DROPSHIP => self::DEAL_TYPE_HCP,
            self::SKU_DEMO_UNIT    => self::DEAL_TYPE_DEMO,
        ) );
    }

    /**
     * Deal types from highest to lowest priority, used when a cart mixes types.
     *
     * @return array
     */
    public static function get_deal_type_priority() {
        return array(
            self::DEAL_TYPE_VA,
            self::DEAL_TYPE_HCP,
            self::DEAL_TYPE_DEMO,
            self::DEAL_TYPE_ECOMMERCE,
        );
    }

    /**
     * SKUs of products that ship with a serialized device.
     *
     * @return array
     */
    public static function get_device_skus() {
        return apply_filters( 'hubspot_sync_milli_device_skus', array(
            self::SKU_STANDARD,
            self::SKU_DEMO_UNIT,
            self::SKU_HCP_DROPSHIP,
            self::SKU_VA_DROPSHIP,
        ) );
    }

    /**
     * Pick the deal type for a list of SKUs.
     *
     * @param array $skus Product SKUs.
     * @return string
     */
    public static function get_deal_type_for_skus( $skus ) {
        $map   = self::get_sku_deal_types();
        $found = array();

        foreach ( (array) $skus as $sku ) {
            if ( isset( $map[ $sku ] ) ) {
                $found[] = $map[ $sku ];
            }
        }

        foreach ( self::get_deal_type_priority() as $type ) {
            if ( in_array( $type, $found, true ) ) {
                return $type;
            }
        }

        return self::DEAL_TYPE_ECOMMERCE;
    }

    /**
     * Get the SKU of an order item (variation SKU first, then parent).
     *
     * @param WC_Order_Item_Product $item
     * @return string
     */
    public static function get_item_sku( $item ) {
        if ( ! is_a( $item, 'WC_Order_Item_Product' ) ) {
            return '';
        }

        $product = $item->get_product();

        return $product ? trim( (string) $product->get_sku() ) : '';
    }

    /**
     * Get all product SKUs in an order.
     *
     * @param WC_Order $order
     * @return array
     */
    public static function get_order_skus( $order ) {
        $skus = array();

        foreach ( $order->get_items() as $item ) {
            $sku = self::get_item_sku( $item );
            if ( '' !== $sku ) {
                $skus[] = $sku;
            }
        }

        return array_values( array_unique( $skus ) );
    }

    /**
     * Get all product SKUs in a cart (WC()->cart->get_cart() contents).
     *
     * @param array $cart_items
     * @return array
     */
    public static function get_cart_skus( $cart_items ) {
        $skus = array();

        foreach ( (array) $cart_items as $cart_item ) {
            if ( isset( $cart_item['data'] ) && is_a( $cart_item['data'], 'WC_Product' ) ) {
                $sku = trim( (string) $cart_item['data']->get_sku() );
                if ( '' !== $sku ) {
                    $skus[] = $sku;
                }
            }
        }

        return array_values( array_unique( $skus ) );
    }

    /**
     * Deal type for an order.
     *
     * @param WC_Order $order
     * @return string
     */
    public static function get_order_deal_type( $order ) {
        return self::get_deal_type_for_skus( self::get_order_skus( $order ) );
    }

    /**
     * Whether an order contains the demo unit.
     *
     * @param WC_Order $order
     * @return bool
     */
    public static function order_has_demo_unit( $order ) {
        return in_array( self::SKU_DEMO_UNIT, self::get_order_skus( $order ), true );
    }

    /**
     * VA Station ID saved on the order.
     *
     * @param WC_Order $order
     * @return string
     */
    public static function get_order_station_id( $order ) {
        return trim( (string) $order->get_meta( self::STATION_META_KEY, true ) );
    }

    /**
     * Whether a user (default: current) must enter a Station ID at checkout.
     *
     * @param WP_User|null $user
     * @return bool
     */
    public static function user_requires_station_id( $user = null ) {
        $user = $user ?: wp_get_current_user();

        return $user && $user->exists() && in_array( self::STATION_ROLE, (array) $user->roles, true );
    }

    /**
     * Whether an order item is a serialized device.
     *
     * Matches the exact device SKUs, and falls back to the product name used
     * before SKU matching existed so older products keep working.
     *
     * @param WC_Order_Item $item
     * @return bool
     */
    public static function is_device_item( $item ) {
        if ( ! is_a( $item, 'WC_Order_Item_Product' ) ) {
            return false;
        }

        if ( in_array( self::get_item_sku( $item ), self::get_device_skus(), true ) ) {
            return true;
        }

        return false !== stripos( $item->get_name(), 'Milli Vaginal Dilator' );
    }

    /**
     * Get the device items in an order.
     *
     * @param WC_Order $order
     * @return WC_Order_Item_Product[]
     */
    public static function get_device_items( $order ) {
        return array_filter( $order->get_items(), array( __CLASS__, 'is_device_item' ) );
    }

    /**
     * Get the serial numbers stored on an order item.
     *
     * @param WC_Order_Item $item
     * @return array
     */
    public static function get_item_serials( $item ) {
        $serials = array();

        foreach ( (array) $item->get_meta( 'Serial number', false ) as $meta ) {
            $value = $meta;
            if ( is_object( $meta ) ) {
                $data  = method_exists( $meta, 'get_data' ) ? $meta->get_data() : array();
                $value = $data['value'] ?? '';
            }

            if ( is_scalar( $value ) ) {
                foreach ( explode( ',', (string) $value ) as $serial ) {
                    $serial = trim( $serial );
                    if ( '' !== $serial && 'N/A' !== $serial ) {
                        $serials[] = $serial;
                    }
                }
            }
        }

        return $serials;
    }

    /**
     * Find the device item already holding a serial number.
     *
     * @param WC_Order $order
     * @param string   $serial_number
     * @return WC_Order_Item_Product|null
     */
    public static function find_item_with_serial( $order, $serial_number ) {
        foreach ( self::get_device_items( $order ) as $item ) {
            if ( in_array( (string) $serial_number, self::get_item_serials( $item ), true ) ) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Pick the device item that should receive the next serial number:
     * the first one with fewer serials than its quantity, else the first one.
     *
     * @param WC_Order $order
     * @return WC_Order_Item_Product|null
     */
    public static function get_next_device_item( $order ) {
        $items = self::get_device_items( $order );

        if ( empty( $items ) ) {
            return null;
        }

        foreach ( $items as $item ) {
            if ( count( self::get_item_serials( $item ) ) < (int) $item->get_quantity() ) {
                return $item;
            }
        }

        return reset( $items );
    }
}
