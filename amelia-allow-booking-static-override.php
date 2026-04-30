<?php
/**
 * Plugin Name: Amelia Allow Booking If Not Min - Static Override
 * Description: Applies per-service allowBookingIfNotMin overrides from a static map via MU-plugin.
 * Author: Nathaniel Smith
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('amelia_allow_booking_log')) {
    /**
     * Write debug logs for this MU-plugin when enabled.
     *
     * Enable with either:
     * - define('AMELIA_ALLOW_BOOKING_DEBUG', true);
     * - or WP_DEBUG set to true.
     *
     * @param string               $message
     * @param array<string, mixed> $context
     *
     * @return void
     */
    function amelia_allow_booking_log($message, $context = [])
    {
        $enabled = (defined('AMELIA_ALLOW_BOOKING_DEBUG') && AMELIA_ALLOW_BOOKING_DEBUG) ||
            (defined('WP_DEBUG') && WP_DEBUG);

        if (!$enabled) {
            return;
        }

        $payload = '[AMELIA-ALLOW-BOOKING] ' . $message;

        if (!empty($context)) {
            $json = wp_json_encode($context);
            if (is_string($json)) {
                $payload .= ' | ' . $json;
            }
        }

        error_log($payload);
    }
}

if (!function_exists('amelia_allow_booking_override_map')) {
    /**
     * Static service override map.
     *
     * Key: Amelia service ID (int)
     * Value: bool
     *
     * Example:
     * 123 => true,  // Force allow booking when below min capacity
     * 456 => false, // Force disallow booking when below min capacity
     *
     * @return array<int, bool>
     */
    function amelia_allow_booking_override_map()
    {
        if (defined('AMELIA_ALLOW_BOOKING_OVERRIDE_MAP') && is_array(AMELIA_ALLOW_BOOKING_OVERRIDE_MAP)) {
            amelia_allow_booking_log('Using override map from AMELIA_ALLOW_BOOKING_OVERRIDE_MAP constant.', [
                'map' => AMELIA_ALLOW_BOOKING_OVERRIDE_MAP,
            ]);

            return AMELIA_ALLOW_BOOKING_OVERRIDE_MAP;
        }

        $env = function_exists('wp_get_environment_type') ? wp_get_environment_type() : 'production';

        if ($env === 'local' || $env === 'development') {
            $map = [
                // Local example: 123 => true,
                2 => true, // Replace with actual service ID and desired override value
            ];

            amelia_allow_booking_log('Using local/development override map.', [
                'env' => $env,
                'map' => $map,
            ]);

            return $map;
        }

        $map = [
            // Production example: 456 => true,
             2 => true,
        ];

        amelia_allow_booking_log('Using production override map.', [
            'env' => $env,
            'map' => $map,
        ]);

        return $map;
    }
}

if (!function_exists('amelia_allow_booking_normalize_service_id')) {
    /**
     * Normalize service ID from Amelia payload.
     *
     * @param mixed $serviceId
     *
     * @return int
     */
    function amelia_allow_booking_normalize_service_id($serviceId)
    {
        if (is_numeric($serviceId)) {
            return (int) $serviceId;
        }

        return 0;
    }
}

if (!function_exists('amelia_allow_booking_sync_mapped_services')) {
    /**
     * Sync minCapacity for mapped services so frontend additional-people UI can go below original min.
     *
     * Amelia frontend currently calculates the min selector value from service/provider minCapacity
     * using the global allowBookingIfNotMin flag. Since we keep global untouched, mapped services
     * need minCapacity forced to 1 to allow the same behavior service-by-service.
     *
     * @param int  $serviceId
     * @param bool $value
     *
     * @return void
     */
    function amelia_allow_booking_sync_service_min_capacity($serviceId, $value)
    {
        global $wpdb;

        $serviceId = amelia_allow_booking_normalize_service_id($serviceId);
        if ($serviceId <= 0) {
            return;
        }

        if (!(bool) $value) {
            amelia_allow_booking_log('Skipping minCapacity sync because mapped override is false.', [
                'serviceId' => $serviceId,
            ]);

            return;
        }

        $servicesTable = $wpdb->prefix . 'amelia_services';
        $providerServicesTable = $wpdb->prefix . 'amelia_providers_to_services';

        $wpdb->update(
            $servicesTable,
            ['minCapacity' => 1],
            ['id' => $serviceId],
            ['%d'],
            ['%d']
        );

        $wpdb->update(
            $providerServicesTable,
            ['minCapacity' => 1],
            ['serviceId' => $serviceId],
            ['%d'],
            ['%d']
        );

        amelia_allow_booking_log('minCapacity sync executed for mapped service.', [
            'serviceId' => $serviceId,
            'forcedMinCapacity' => 1,
        ]);
    }

    /**
     * Sync one service override value into Amelia services table.
     *
     * @param int  $serviceId
     * @param bool $value
     *
     * @return bool
     */
    function amelia_allow_booking_sync_service_override($serviceId, $value)
    {
        global $wpdb;

        $serviceId = amelia_allow_booking_normalize_service_id($serviceId);
        if ($serviceId <= 0) {
            amelia_allow_booking_log('Skipping sync due to invalid serviceId.', [
                'serviceId' => $serviceId,
            ]);

            return false;
        }

        $table = $wpdb->prefix . 'amelia_services';
        $hasTable = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        if ($hasTable !== $table) {
            amelia_allow_booking_log('Skipping sync because services table was not found.', [
                'table' => $table,
            ]);

            return false;
        }

        $column = $wpdb->get_var(
            $wpdb->prepare(
                "SHOW COLUMNS FROM {$table} LIKE %s",
                'allowBookingIfNotMin'
            )
        );

        if ($column !== 'allowBookingIfNotMin') {
            amelia_allow_booking_log('Skipping sync because allowBookingIfNotMin column was not found.', [
                'table' => $table,
            ]);

            return false;
        }

        $updated = $wpdb->update(
            $table,
            ['allowBookingIfNotMin' => (int) ((bool) $value)],
            ['id' => $serviceId],
            ['%d'],
            ['%d']
        );

        amelia_allow_booking_log('Service override sync executed.', [
            'serviceId' => $serviceId,
            'value' => (bool) $value,
            'updated' => $updated,
            'lastError' => isset($wpdb->last_error) ? $wpdb->last_error : '',
        ]);

        return $updated !== false;
    }

    /**
     * Sync mapped override values into Amelia services table when available.
     *
     * @return void
     */
    function amelia_allow_booking_sync_mapped_services()
    {
        $map = amelia_allow_booking_override_map();
        if (!$map) {
            amelia_allow_booking_log('Init sync skipped because override map is empty.');

            return;
        }

        amelia_allow_booking_log('Running init sync for mapped services.', [
            'map' => $map,
        ]);

        foreach ($map as $serviceId => $value) {
            amelia_allow_booking_sync_service_override($serviceId, (bool) $value);
            amelia_allow_booking_sync_service_min_capacity($serviceId, (bool) $value);
        }
    }
}

add_filter(
    'amelia_before_get_timeslots_filter',
    function ($props) {
        if (!is_array($props) || empty($props['serviceId'])) {
            amelia_allow_booking_log('Timeslot hook invoked without valid serviceId.', [
                'propsType' => gettype($props),
                'hasServiceId' => is_array($props) && !empty($props['serviceId']),
            ]);

            return $props;
        }

        $serviceId = amelia_allow_booking_normalize_service_id($props['serviceId']);
        if ($serviceId <= 0) {
            amelia_allow_booking_log('Timeslot hook skipping invalid normalized serviceId.', [
                'rawServiceId' => $props['serviceId'],
                'serviceId' => $serviceId,
            ]);

            return $props;
        }

        $map = amelia_allow_booking_override_map();
        if (!array_key_exists($serviceId, $map)) {
            amelia_allow_booking_log('Timeslot hook skipping non-mapped service (no override applied).', [
                'serviceId' => $serviceId,
                'mapKeys' => array_keys($map),
            ]);

            return $props;
        }

        $mappedValue = (bool) $map[$serviceId];

        amelia_allow_booking_log('Timeslot hook applying mapped override.', [
            'serviceId' => $serviceId,
            'mappedValue' => $mappedValue,
        ]);

        // Ensure Amelia service entity reads the mapped value in this same request.
        amelia_allow_booking_sync_service_override($serviceId, $mappedValue);
        amelia_allow_booking_sync_service_min_capacity($serviceId, $mappedValue);

        $props['allowBookingIfNotMin'] = $mappedValue;

        return $props;
    },
    9999,
    1
);

add_action('init', 'amelia_allow_booking_sync_mapped_services', 25);
