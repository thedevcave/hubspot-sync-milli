<?php
/**
 * Plugin Name: ShipHero Serial Backfill
 * Description: Upload a ShipHero CSV and restore missing serial numbers to WooCommerce orders.
 * Version: 1.0.0
 * Author: HelloMilli
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_action( 'admin_menu', 'hubspot_sync_milli_serial_backfill_admin_menu' );
add_action( 'admin_post_hubspot_sync_milli_serial_backfill_upload', 'hubspot_sync_milli_serial_backfill_handle_upload' );

function hubspot_sync_milli_serial_backfill_admin_menu() {
    add_submenu_page(
        'woocommerce',
        'ShipHero Serial Backfill',
        'Serial Backfill',
        'manage_woocommerce',
        'shiphero-serial-backfill',
        'hubspot_sync_milli_serial_backfill_page'
    );
}

function hubspot_sync_milli_serial_backfill_page() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        return;
    }

    $notice = '';
    $dry_run = ! empty( $_GET['dry_run'] );
    $matched = absint( $_GET['matched'] ?? 0 );
    $updated = absint( $_GET['updated'] ?? 0 );
    $not_found = absint( $_GET['not_found'] ?? 0 );
    $skipped = absint( $_GET['skipped'] ?? 0 );
    $skip_reasons = array();
    $row_results = array();

    if ( isset( $_GET['results_key'] ) ) {
        $results_key = sanitize_key( wp_unslash( $_GET['results_key'] ) );
        if ( $results_key ) {
            $row_results = get_transient( 'hubspot_sync_milli_serial_backfill_' . $results_key );
            if ( ! is_array( $row_results ) ) {
                $row_results = array();
            }
        }
    }

    if ( empty( $row_results ) && isset( $_GET['row_results'] ) ) {
        $row_results = json_decode( wp_unslash( $_GET['row_results'] ), true );
        if ( ! is_array( $row_results ) ) {
            $row_results = array();
        }
    }

    if ( empty( $skip_reasons ) && ! empty( $row_results ) ) {
        foreach ( $row_results as $result ) {
            if ( ! empty( $result['reason'] ) ) {
                $skip_reasons[] = $result['reason'];
            }
        }
    }

    if ( isset( $_GET['status'] ) ) {
        if ( 'success' === $_GET['status'] ) {
            $notice = $dry_run ? 'Dry run completed successfully.' : 'Upload processed successfully.';
        }
        if ( 'error' === $_GET['status'] ) {
            $notice = 'There was a problem processing the CSV.';
        }
    }
    ?>
    <div class="wrap">
        <h1>ShipHero Serial Backfill</h1>

        <?php if ( $notice ) : ?>
            <div class="notice notice-info"><p><?php echo esc_html( $notice ); ?></p></div>
        <?php endif; ?>

        <?php if ( isset( $_GET['status'] ) && 'success' === $_GET['status'] ) : ?>
            <div class="notice notice-success">
                <p>
                    <strong>Results:</strong>
                    Matched: <?php echo esc_html( $matched ); ?> |
                    Updated: <?php echo esc_html( $updated ); ?> |
                    Not found: <?php echo esc_html( $not_found ); ?> |
                    Skipped: <?php echo esc_html( $skipped ); ?>
                </p>
            </div>

            <?php if ( ! empty( $row_results ) ) : ?>
                <div class="notice notice-warning">
                    <p><strong>Row-by-row results:</strong></p>
                    <table class="widefat striped" style="margin-top: 10px;">
                        <thead>
                            <tr>
                                <th>Order</th>
                                <th>Serial</th>
                                <th>CSV SKU</th>
                                <th>Matched SKU</th>
                                <th>Compare</th>
                                <th>Status</th>
                                <th>Reason</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ( $row_results as $result ) : ?>
                                <tr>
                                    <td><?php echo esc_html( $result['order_number'] ?? '—' ); ?></td>
                                    <td><?php echo esc_html( $result['serial_number'] ?? '—' ); ?></td>
                                    <td><?php echo esc_html( $result['csv_sku'] ?? $result['sku'] ?? '—' ); ?></td>
                                    <td><?php echo esc_html( $result['matched_product_sku'] ?? '—' ); ?></td>
                                    <td><?php echo esc_html( $result['compare'] ?? '—' ); ?></td>
                                    <td><?php echo esc_html( $result['status'] ?? '—' ); ?></td>
                                    <td><?php echo esc_html( $result['reason'] ?? '—' ); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php elseif ( ! empty( $skip_reasons ) ) : ?>
                <div class="notice notice-warning">
                    <p><strong>Skip reasons:</strong></p>
                    <ul>
                        <?php foreach ( $skip_reasons as $reason ) : ?>
                            <li><?php echo esc_html( $reason ); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <p>Upload the ShipHero CSV export. The script matches rows by the custom WooCommerce order number in the <strong>order_number</strong> column and writes the serial numbers back to the matching order/item.</p>
        <p><strong>Recommended:</strong> keep <em>Dry Run</em> checked the first time to review what would be written.</p>

        <form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <?php wp_nonce_field( 'hubspot_sync_milli_serial_backfill_upload', 'hubspot_sync_milli_serial_backfill_nonce' ); ?>
            <input type="hidden" name="action" value="hubspot_sync_milli_serial_backfill_upload" />

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="csv_file">CSV file</label></th>
                    <td>
                        <input type="file" name="csv_file" id="csv_file" accept=".csv,text/csv" required />
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="dry_run">Dry run</label></th>
                    <td>
                        <label>
                            <input type="checkbox" name="dry_run" id="dry_run" value="1" checked />
                            Preview only; do not write to orders
                        </label>
                    </td>
                </tr>
            </table>

            <?php submit_button( 'Process CSV' ); ?>
        </form>
    </div>
    <?php
}

function hubspot_sync_milli_serial_backfill_handle_upload() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_die( 'Insufficient permissions.' );
    }

    check_admin_referer( 'hubspot_sync_milli_serial_backfill_upload', 'hubspot_sync_milli_serial_backfill_nonce' );

    if ( empty( $_FILES['csv_file']['tmp_name'] ) ) {
        wp_redirect( add_query_arg( array( 'page' => 'shiphero-serial-backfill', 'status' => 'error' ), admin_url( 'admin.php' ) ) );
        exit;
    }

    $dry_run = ! empty( $_POST['dry_run'] );
    $csv_path = $_FILES['csv_file']['tmp_name'];

    $results = hubspot_sync_milli_parse_serial_backfill_csv( $csv_path, $dry_run );

    $results_key = wp_generate_uuid4();
    set_transient( 'hubspot_sync_milli_serial_backfill_' . $results_key, $results['row_results'], HOUR_IN_SECONDS );

    $query = array(
        'page' => 'shiphero-serial-backfill',
        'status' => 'success',
        'dry_run' => $dry_run ? '1' : '0',
        'matched' => (string) $results['matched'],
        'updated' => (string) $results['updated'],
        'not_found' => (string) $results['not_found'],
        'skipped' => (string) $results['skipped'],
        'results_key' => $results_key,
        'row_results' => wp_json_encode( $results['row_results'] ),
    );

    wp_redirect( add_query_arg( $query, admin_url( 'admin.php' ) ) );
    exit;
}

function hubspot_sync_milli_parse_serial_backfill_csv( $csv_path, $dry_run = true ) {
    $summary = array(
        'matched' => 0,
        'updated' => 0,
        'not_found' => 0,
        'skipped' => 0,
        'skip_reasons' => array(),
        'row_results' => array(),
    );

    if ( ! file_exists( $csv_path ) ) {
        return $summary;
    }

    $handle = fopen( $csv_path, 'r' );
    if ( ! $handle ) {
        return $summary;
    }

    $header = fgetcsv( $handle );
    if ( ! is_array( $header ) ) {
        fclose( $handle );
        return $summary;
    }

    $header_map = array_map( 'strtolower', array_map( 'trim', $header ) );

    while ( ( $row = fgetcsv( $handle ) ) !== false ) {
        if ( ! is_array( $row ) ) {
            continue;
        }

        $record = array();
        foreach ( $header_map as $index => $key ) {
            $record[ $key ] = $row[ $index ] ?? '';
        }

        $order_number = trim( (string) hubspot_sync_milli_lookup_csv_value( $record, array( 'order_number', 'order number', 'custom_order_number', 'custom order number' ) ) );
        $serial_number = trim( (string) hubspot_sync_milli_lookup_csv_value( $record, array( 'serial_number', 'serial number', 'product serial number shipped', 'serial' ) ) );
        $sku = trim( (string) hubspot_sync_milli_lookup_csv_value( $record, array( 'sku', 'product sku' ) ) );
        $scanned_value = trim( strtolower( (string) hubspot_sync_milli_lookup_csv_value( $record, array( 'scanned', 'is_scanned', 'scan_status' ) ) ) );

        if ( '' === $order_number || '' === $serial_number ) {
            $reason = 'Missing order number or serial number: ' . wp_json_encode( $record );
            $summary['skipped']++;
            $summary['skip_reasons'][] = $reason;
            $summary['row_results'][] = array(
                'order_number' => $order_number,
                'serial_number' => $serial_number,
                'sku' => $sku,
                'csv_sku' => $sku,
                'matched_product_sku' => '',
                'compare' => '',
                'status' => 'skipped',
                'reason' => $reason,
            );
            continue;
        }

        // if ( '' !== $scanned_value && ! in_array( $scanned_value, array( 'true', '1', 'yes', 'y' ), true ) ) {
        //     $reason = 'Skipped because scanned flag is not true: order=' . $order_number . ', serial=' . $serial_number;
        //     $summary['skipped']++;
        //     $summary['skip_reasons'][] = $reason;
        //     $summary['row_results'][] = array(
        //         'order_number' => $order_number,
        //         'serial_number' => $serial_number,
        //         'sku' => $sku,
        //         'status' => 'skipped',
        //         'reason' => $reason,
        //     );
        //     continue;
        // }

        $orders = wc_get_orders(
            array(
                'limit' => 20,
                'status' => 'any',
                'meta_key' => '_order_number',
                'meta_value' => $order_number,
            )
        );

        if ( empty( $orders ) ) {
            $reason = 'No matching WooCommerce order found for order_number=' . $order_number . ' and serial=' . $serial_number;
            $summary['not_found']++;
            $summary['skip_reasons'][] = $reason;
            $summary['row_results'][] = array(
                'order_number' => $order_number,
                'serial_number' => $serial_number,
                'sku' => $sku,
                'csv_sku' => $sku,
                'matched_product_sku' => '',
                'compare' => '',
                'status' => 'not_found',
                'reason' => $reason,
            );
            continue;
        }

        $item_match_found = false;
        $row_updated = false;
        $matched_product_sku = '';
        $comparison_debug = '';

        foreach ( $orders as $order ) {
            $order_id = $order->get_id();
            $items = $order->get_items();

            foreach ( $items as $item ) {
                $product = wc_get_product( $item->get_product_id() );
                $product_sku = $product ? $product->get_sku() : '';
                $comparison_debug = hubspot_sync_milli_sku_debug( $product_sku, $sku );

                if ( '' !== $sku && ! hubspot_sync_milli_sku_matches( $product_sku, $sku ) ) {
                    continue;
                }

                $item_match_found = true;
                $matched_product_sku = $product_sku;
                $existing_item_serials = array_filter( array_map( 'trim', explode( ',', (string) $item->get_meta( 'Serial number', true ) ) ) );
                $existing_order_serials = array_filter( array_map( 'trim', explode( ',', (string) $order->get_meta( 'serial_numbers', true ) ) ) );

                $incoming_serials = array_filter( array_map( 'trim', preg_split( '/[\r\n,]+/', $serial_number ) ) );
                $combined_item_serials = array_values( array_unique( array_merge( $existing_item_serials, $incoming_serials ) ) );
                $combined_order_serials = array_values( array_unique( array_merge( $existing_order_serials, $incoming_serials ) ) );

                if ( $dry_run ) {
                    continue;
                }

                if ( ! empty( $combined_item_serials ) ) {
                    $item->update_meta_data( 'Serial number', implode( ',', $combined_item_serials ) );
                    $item->save();
                    $row_updated = true;
                }

                if ( ! empty( $combined_order_serials ) ) {
                    $order->update_meta_data( 'serial_numbers', implode( ',', $combined_order_serials ) );
                    $order->save();
                }
            }
        }

        if ( $item_match_found ) {
            $summary['matched']++;
            $summary['row_results'][] = array(
                'order_number' => $order_number,
                'serial_number' => $serial_number,
                'sku' => $sku,
                'csv_sku' => $sku,
                'matched_product_sku' => $matched_product_sku,
                'compare' => $comparison_debug,
                'status' => 'matched',
                'reason' => $row_updated ? 'Matched order and serial number and wrote to the item meta.' : ( $dry_run ? 'Matched order and serial number in dry run.' : 'Matched order and serial number.' ),
            );
            if ( $row_updated ) {
                $summary['updated']++;
            }
        } else {
            $reason = 'Order was found for order_number=' . $order_number . ' but no matching product/item was found for SKU=' . ( $sku !== '' ? $sku : '(blank)' ) . ' and serial=' . $serial_number;
            $summary['skipped']++;
            $summary['skip_reasons'][] = $reason;
            $summary['row_results'][] = array(
                'order_number' => $order_number,
                'serial_number' => $serial_number,
                'sku' => $sku,
                'csv_sku' => $sku,
                'matched_product_sku' => $matched_product_sku,
                'compare' => $comparison_debug,
                'status' => 'skipped',
                'reason' => $reason,
            );
        }
    }

    fclose( $handle );

    return $summary;
}

function hubspot_sync_milli_lookup_csv_value( $record, $keys ) {
    foreach ( $keys as $key ) {
        if ( isset( $record[ strtolower( trim( $key ) ) ] ) ) {
            return $record[ strtolower( trim( $key ) ) ];
        }
    }

    return '';
}

function hubspot_sync_milli_sku_matches( $product_sku, $csv_sku ) {
    $product_sku = trim( (string) $product_sku );
    $csv_sku = trim( (string) $csv_sku );

    if ( '' === $csv_sku ) {
        return true;
    }

    if ( '' === $product_sku ) {
        return false;
    }

    $product_lower = strtolower( $product_sku );
    $csv_lower = strtolower( $csv_sku );

    if ( $product_lower === $csv_lower ) {
        return true;
    }

    $product_norm = preg_replace( '/[^a-z0-9]+/i', '', $product_lower );
    $csv_norm = preg_replace( '/[^a-z0-9]+/i', '', $csv_lower );

    if ( $product_norm === '' || $csv_norm === '' ) {
        return false;
    }

    // Exact match only: prefix matching would treat FG0330_ as FG0330_D,
    // FG0330_Clinics and FG0330_Clinics-VA, which are different products.
    return $product_norm === $csv_norm;
}

function hubspot_sync_milli_sku_debug( $product_sku, $csv_sku ) {
    $product_sku = trim( (string) $product_sku );
    $csv_sku = trim( (string) $csv_sku );

    if ( '' === $csv_sku ) {
        return 'CSV SKU empty';
    }

    if ( '' === $product_sku ) {
        return 'Product SKU empty';
    }

    $product_lower = strtolower( $product_sku );
    $csv_lower = strtolower( $csv_sku );
    $product_norm = preg_replace( '/[^a-z0-9]+/i', '', $product_lower );
    $csv_norm = preg_replace( '/[^a-z0-9]+/i', '', $csv_lower );

    if ( $product_lower === $csv_lower ) {
        return 'exact';
    }

    if ( $product_norm === $csv_norm ) {
        return 'normalized exact';
    }

    if ( 0 === strpos( $product_norm, $csv_norm ) || 0 === strpos( $csv_norm, $product_norm ) ) {
        return 'no match (shared prefix only): ' . $product_norm . ' vs ' . $csv_norm;
    }

    return $product_sku . ' vs ' . $csv_sku . ' | normalized: ' . $product_norm . ' vs ' . $csv_norm;
}
