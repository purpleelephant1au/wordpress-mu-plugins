<?php
/**
 * Plugin Name: Amelia Employee Upcoming Appointments Summary
 * Description: Sends daily email summaries of upcoming appointments for the next 3 days to each employee/provider.
 * Author: Nathaniel Smith
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('AMELIA_UPCOMING_SUMMARY_HOOK')) {
    define('AMELIA_UPCOMING_SUMMARY_HOOK', 'amelia_employee_upcoming_summary_send');
}

if (!defined('AMELIA_UPCOMING_SUMMARY_HOUR')) {
    define('AMELIA_UPCOMING_SUMMARY_HOUR', 8);
}

if (!defined('AMELIA_UPCOMING_SUMMARY_DAYS_AHEAD')) {
    define('AMELIA_UPCOMING_SUMMARY_DAYS_AHEAD', 3);
}

if (!defined('AMELIA_UPCOMING_SUMMARY_RECONCILE_HOOK')) {
    define('AMELIA_UPCOMING_SUMMARY_RECONCILE_HOOK', 'amelia_employee_upcoming_summary_reconcile');
}

if (!function_exists('amelia_upcoming_summary_get_tables')) {
    /**
     * Build Amelia table names from WP prefix.
     *
     * @return array<string, string>
     */
    function amelia_upcoming_summary_get_tables()
    {
        global $wpdb;

        return [
            'appointments' => $wpdb->prefix . 'amelia_appointments',
            'customer_bookings' => $wpdb->prefix . 'amelia_customer_bookings',
            'services'     => $wpdb->prefix . 'amelia_services',
            'locations'    => $wpdb->prefix . 'amelia_locations',
            'customers'    => $wpdb->prefix . 'amelia_users',
            'providers'    => $wpdb->prefix . 'amelia_users',
        ];
    }
}

if (!function_exists('amelia_upcoming_summary_tables_exist')) {
    /**
     * Check that required Amelia tables exist.
     *
     * @return bool
     */
    function amelia_upcoming_summary_tables_exist()
    {
        global $wpdb;

        $tables = amelia_upcoming_summary_get_tables();
        $required = [
            $tables['appointments'],
            $tables['customer_bookings'],
            $tables['services'],
            $tables['locations'],
            $tables['customers'],
            $tables['providers'],
        ];

        foreach ($required as $table) {
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
            if ($exists !== $table) {
                return false;
            }
        }

        return true;
    }
}

if (!function_exists('amelia_upcoming_summary_next_run_ts')) {
    /**
     * Compute next run timestamp at configured local hour.
     *
     * @return int
     */
    function amelia_upcoming_summary_next_run_ts()
    {
        $tz = wp_timezone();
        $now = new DateTimeImmutable('now', $tz);
        $next = $now->setTime((int) AMELIA_UPCOMING_SUMMARY_HOUR, 0, 0);

        if ($next <= $now) {
            $next = $next->modify('+1 day');
        }

        return $next->getTimestamp();
    }
}

if (!function_exists('amelia_upcoming_summary_ensure_schedule')) {
    /**
     * Ensure a daily cron event exists.
     *
     * @return void
     */
    function amelia_upcoming_summary_ensure_schedule()
    {
        if (!wp_next_scheduled(AMELIA_UPCOMING_SUMMARY_HOOK)) {
            wp_schedule_event(amelia_upcoming_summary_next_run_ts(), 'daily', AMELIA_UPCOMING_SUMMARY_HOOK);
        }

        if (!wp_next_scheduled(AMELIA_UPCOMING_SUMMARY_RECONCILE_HOOK)) {
            wp_schedule_event(time() + 120, 'hourly', AMELIA_UPCOMING_SUMMARY_RECONCILE_HOOK);
        }
    }
}

if (!function_exists('amelia_upcoming_summary_projection_table')) {
    /**
     * Projection table for summary emails.
     *
     * @return string
     */
    function amelia_upcoming_summary_projection_table()
    {
        global $wpdb;

        return $wpdb->prefix . 'mu_amelia_upcoming_projection';
    }
}

if (!function_exists('amelia_upcoming_summary_ensure_projection_table')) {
    /**
     * Create projection table if it does not exist.
     *
     * @return void
     */
    function amelia_upcoming_summary_ensure_projection_table()
    {
        global $wpdb;

        $table = amelia_upcoming_summary_projection_table();
        $charsetCollate = $wpdb->get_charset_collate();

        $sql = "
            CREATE TABLE IF NOT EXISTS {$table} (
                appointmentId BIGINT UNSIGNED NOT NULL,
                customerId BIGINT UNSIGNED NOT NULL,
                providerId BIGINT UNSIGNED NOT NULL,
                bookingStart DATETIME NOT NULL,
                bookingEnd DATETIME NOT NULL,
                appointmentStatus VARCHAR(32) NOT NULL,
                bookingStatus VARCHAR(32) NOT NULL,
                serviceName VARCHAR(255) NULL,
                locationName VARCHAR(255) NULL,
                customerFirstName VARCHAR(100) NULL,
                customerLastName VARCHAR(100) NULL,
                customerEmail VARCHAR(191) NULL,
                providerFirstName VARCHAR(100) NULL,
                providerLastName VARCHAR(100) NULL,
                providerEmail VARCHAR(191) NULL,
                updatedAt DATETIME NOT NULL,
                PRIMARY KEY (appointmentId, customerId),
                KEY idx_booking_start (bookingStart),
                KEY idx_provider (providerId)
            ) {$charsetCollate}
        ";

        $wpdb->query($sql);
    }
}

if (!function_exists('amelia_upcoming_summary_source_rows')) {
    /**
     * Read appointment rows from Amelia source tables for projection sync.
     *
     * @param string   $startDateTime
     * @param string   $endDateTime
     * @param int|null $appointmentId
     *
     * @return array<int, array<string, mixed>>
     */
    function amelia_upcoming_summary_source_rows($startDateTime, $endDateTime, $appointmentId = null)
    {
        global $wpdb;

        if (!amelia_upcoming_summary_tables_exist()) {
            return [];
        }

        $tables = amelia_upcoming_summary_get_tables();
        $byIdClause = '';

        if ($appointmentId !== null && (int) $appointmentId > 0) {
            $byIdClause = $wpdb->prepare(' AND a.id = %d', (int) $appointmentId);
            if (!is_string($byIdClause)) {
                $byIdClause = '';
            }
        }

        $sql = "
            SELECT
                a.id AS appointmentId,
                cb.customerId,
                a.providerId,
                a.bookingStart,
                a.bookingEnd,
                a.status AS appointmentStatus,
                cb.status AS bookingStatus,
                s.name AS serviceName,
                l.name AS locationName,
                c.firstName AS customerFirstName,
                c.lastName AS customerLastName,
                c.email AS customerEmail,
                p.firstName AS providerFirstName,
                p.lastName AS providerLastName,
                p.email AS providerEmail
            FROM {$tables['appointments']} a
            INNER JOIN {$tables['customer_bookings']} cb ON cb.appointmentId = a.id
            LEFT JOIN {$tables['services']} s ON a.serviceId = s.id
            LEFT JOIN {$tables['locations']} l ON a.locationId = l.id
            LEFT JOIN {$tables['customers']} c ON cb.customerId = c.id
            LEFT JOIN {$tables['providers']} p ON a.providerId = p.id
            WHERE a.bookingStart >= %s
            AND a.bookingStart <= %s
            AND a.parentId IS NULL
            {$byIdClause}
            ORDER BY a.providerId ASC, a.bookingStart ASC
        ";

        $prepared = $wpdb->prepare($sql, $startDateTime, $endDateTime);
        if (!is_string($prepared)) {
            return [];
        }

        $rows = $wpdb->get_results($prepared, ARRAY_A);

        return is_array($rows) ? $rows : [];
    }
}

if (!function_exists('amelia_upcoming_summary_upsert_projection_rows')) {
    /**
     * Upsert source rows into projection table.
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return void
     */
    function amelia_upcoming_summary_upsert_projection_rows($rows)
    {
        global $wpdb;

        if (!$rows) {
            return;
        }

        $table = amelia_upcoming_summary_projection_table();
        $now = current_time('mysql');

        foreach ($rows as $row) {
            $appointmentId = isset($row['appointmentId']) ? (int) $row['appointmentId'] : 0;
            $customerId = isset($row['customerId']) ? (int) $row['customerId'] : 0;
            $providerId = isset($row['providerId']) ? (int) $row['providerId'] : 0;

            if ($appointmentId <= 0 || $customerId <= 0 || $providerId <= 0) {
                continue;
            }

            $wpdb->replace(
                $table,
                [
                    'appointmentId' => $appointmentId,
                    'customerId' => $customerId,
                    'providerId' => $providerId,
                    'bookingStart' => isset($row['bookingStart']) ? (string) $row['bookingStart'] : '0000-00-00 00:00:00',
                    'bookingEnd' => isset($row['bookingEnd']) ? (string) $row['bookingEnd'] : '0000-00-00 00:00:00',
                    'appointmentStatus' => isset($row['appointmentStatus']) ? (string) $row['appointmentStatus'] : '',
                    'bookingStatus' => isset($row['bookingStatus']) ? (string) $row['bookingStatus'] : '',
                    'serviceName' => isset($row['serviceName']) ? (string) $row['serviceName'] : '',
                    'locationName' => isset($row['locationName']) ? (string) $row['locationName'] : '',
                    'customerFirstName' => isset($row['customerFirstName']) ? (string) $row['customerFirstName'] : '',
                    'customerLastName' => isset($row['customerLastName']) ? (string) $row['customerLastName'] : '',
                    'customerEmail' => isset($row['customerEmail']) ? (string) $row['customerEmail'] : '',
                    'providerFirstName' => isset($row['providerFirstName']) ? (string) $row['providerFirstName'] : '',
                    'providerLastName' => isset($row['providerLastName']) ? (string) $row['providerLastName'] : '',
                    'providerEmail' => isset($row['providerEmail']) ? (string) $row['providerEmail'] : '',
                    'updatedAt' => $now,
                ],
                [
                    '%d', '%d', '%d', '%s', '%s', '%s', '%s',
                    '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s'
                ]
            );
        }
    }
}

if (!function_exists('amelia_upcoming_summary_reconcile_projection_window')) {
    /**
     * Rebuild projection rows for a time window.
     *
     * @param int $daysBack
     * @param int $daysAhead
     *
     * @return int
     */
    function amelia_upcoming_summary_reconcile_projection_window($daysBack = 2, $daysAhead = 30)
    {
        $tz = wp_timezone();
        $start = (new DateTimeImmutable('now', $tz))
            ->modify('-' . max(0, (int) $daysBack) . ' days')
            ->setTime(0, 0, 0);
        $end = (new DateTimeImmutable('now', $tz))
            ->modify('+' . max(0, (int) $daysAhead) . ' days')
            ->setTime(23, 59, 59);

        $rows = amelia_upcoming_summary_source_rows(
            $start->format('Y-m-d H:i:s'),
            $end->format('Y-m-d H:i:s')
        );

        amelia_upcoming_summary_upsert_projection_rows($rows);

        return count($rows);
    }
}

if (!function_exists('amelia_upcoming_summary_reconcile_projection')) {
    /**
     * Cron callback to refresh projection data.
     *
     * @return void
     */
    function amelia_upcoming_summary_reconcile_projection()
    {
        amelia_upcoming_summary_ensure_projection_table();
        amelia_upcoming_summary_reconcile_projection_window(2, 45);
    }
}

if (!function_exists('amelia_upcoming_summary_sync_from_booking_hook')) {
    /**
     * Fast path projection sync whenever Amelia saves a booking.
     *
     * @param array<string, mixed> $booking
     * @param array<string, mixed> $service
     * @param array<string, mixed> $appointment
     *
     * @return void
     */
    function amelia_upcoming_summary_sync_from_booking_hook($booking, $service, $appointment)
    {
        if (!is_array($appointment) || empty($appointment['id'])) {
            return;
        }

        $appointmentId = (int) $appointment['id'];
        if ($appointmentId <= 0) {
            return;
        }

        amelia_upcoming_summary_ensure_projection_table();

        // Wide window avoids timezone edge cases when a single appointment is rescheduled.
        $rows = amelia_upcoming_summary_source_rows('1970-01-01 00:00:00', '2100-12-31 23:59:59', $appointmentId);
        amelia_upcoming_summary_upsert_projection_rows($rows);
    }
}

if (!function_exists('amelia_upcoming_summary_get_appointments')) {
    /**
     * Fetch upcoming appointments for the next configured number of days.
     *
     * @return array<int, array<string, mixed>>
     */
    function amelia_upcoming_summary_get_appointments()
    {
        global $wpdb;

        amelia_upcoming_summary_ensure_projection_table();
        amelia_upcoming_summary_reconcile_projection_window(0, (int) AMELIA_UPCOMING_SUMMARY_DAYS_AHEAD + 1);

        $tz = wp_timezone();
        $start = new DateTimeImmutable('now', $tz);
        $end = $start
            ->modify('+' . (int) AMELIA_UPCOMING_SUMMARY_DAYS_AHEAD . ' days')
            ->setTime(23, 59, 59);

        $startDateTime = $start->format('Y-m-d H:i:s');
        $endDateTime = $end->format('Y-m-d H:i:s');

        $table = amelia_upcoming_summary_projection_table();

        $sql = "
            SELECT
                appointmentId,
                providerId,
                bookingStart,
                bookingEnd,
                appointmentStatus AS status,
                serviceName,
                locationName,
                customerFirstName,
                customerLastName,
                customerEmail,
                providerFirstName,
                providerLastName,
                providerEmail
            FROM {$table}
            WHERE bookingStart >= %s
            AND bookingStart <= %s
            AND appointmentStatus IN ('approved', 'pending')
            AND bookingStatus IN ('approved', 'pending')
            ORDER BY providerId ASC, bookingStart ASC
        ";

        $prepared = $wpdb->prepare($sql, $startDateTime, $endDateTime);
        if (!is_string($prepared)) {
            return [];
        }

        $rows = $wpdb->get_results($prepared, ARRAY_A);

        return is_array($rows) ? $rows : [];
    }
}

if (!function_exists('amelia_upcoming_summary_group_by_provider')) {
    /**
     * Group rows by provider ID.
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    function amelia_upcoming_summary_group_by_provider($rows)
    {
        $grouped = [];

        foreach ($rows as $row) {
            $providerId = isset($row['providerId']) ? (int) $row['providerId'] : 0;
            if ($providerId <= 0) {
                continue;
            }

            if (!isset($grouped[$providerId])) {
                $grouped[$providerId] = [];
            }

            $grouped[$providerId][] = $row;
        }

        return $grouped;
    }
}

if (!function_exists('amelia_upcoming_summary_build_html')) {
    /**
     * Build HTML email body for one provider.
     *
     * @param string                           $providerName
     * @param array<int, array<string, mixed>> $appointments
     *
     * @return string
     */
    function amelia_upcoming_summary_build_html($providerName, $appointments)
    {
        $tz = wp_timezone();
        $safeName = esc_html($providerName ?: 'Team Member');
        $groupedByDate = [];

        foreach ($appointments as $row) {
            $startRaw = isset($row['bookingStart']) ? (string) $row['bookingStart'] : '';
            $startTs = $startRaw !== '' ? strtotime($startRaw) : false;
            if (!$startTs) {
                $groupedByDate['unknown'][] = $row;
                continue;
            }

            $dateKey = wp_date('Y-m-d', $startTs, $tz);
            if (!isset($groupedByDate[$dateKey])) {
                $groupedByDate[$dateKey] = [];
            }

            $groupedByDate[$dateKey][] = $row;
        }

        ksort($groupedByDate);

        $html = '';
        $html .= '<!DOCTYPE html>';
        $html .= '<html><head><meta charset="UTF-8">';
        $html .= '<style>';
        $html .= 'body{font-family:Arial,sans-serif;color:#333;background:#f7f7f7;margin:0;padding:0;}';
        $html .= '.container{max-width:680px;margin:0 auto;padding:20px;}';
        $html .= '.header{background:#f5f5f5;border:1px solid #e5e5e5;border-radius:6px;padding:16px 18px;margin-bottom:20px;}';
        $html .= '.header h2{margin:0 0 10px 0;font-size:22px;color:#1e1e1e;}';
        $html .= '.header p{margin:4px 0;}';
        $html .= '.date-group{margin-top:18px;}';
        $html .= '.date-group h3{font-size:17px;margin:0 0 10px 0;color:#2b2b2b;border-bottom:2px solid #4CAF50;padding-bottom:8px;}';
        $html .= '.appointment{background:#fff;border:1px solid #e8e8e8;border-left:4px solid #4CAF50;border-radius:4px;padding:12px 14px;margin-bottom:12px;}';
        $html .= '.row{margin:0 0 6px 0;font-size:14px;line-height:1.5;}';
        $html .= '.label{font-weight:700;display:inline-block;min-width:88px;color:#222;}';
        $html .= '.footer{background:#f5f5f5;border:1px solid #e5e5e5;border-radius:6px;padding:14px 16px;margin-top:20px;font-size:12px;color:#666;text-align:center;}';
        $html .= '</style>';
        $html .= '</head><body><div class="container">';
        $html .= '<div class="header">';
        $html .= '<h2>Upcoming Appointments</h2>';
        $html .= '<p>Hello ' . $safeName . ',</p>';
        $html .= '<p>You have upcoming appointments in the next ' . (int) AMELIA_UPCOMING_SUMMARY_DAYS_AHEAD . ' days. Here is your schedule summary:</p>';
        $html .= '</div>';

        foreach ($groupedByDate as $dateKey => $rowsForDate) {
            $dateTitle = $dateKey === 'unknown'
                ? 'Unscheduled'
                : esc_html(wp_date('l, F j, Y', strtotime($dateKey), $tz));

            $html .= '<div class="date-group">';
            $html .= '<h3>' . $dateTitle . '</h3>';

            foreach ($rowsForDate as $row) {
                $startRaw = isset($row['bookingStart']) ? (string) $row['bookingStart'] : '';
                $startTs = $startRaw !== '' ? strtotime($startRaw) : false;
                $timeText = $startTs ? wp_date('g:i A', $startTs, $tz) : '-';

                $serviceName = isset($row['serviceName']) && $row['serviceName'] !== '' ? (string) $row['serviceName'] : 'N/A';
                $locationName = isset($row['locationName']) && $row['locationName'] !== '' ? (string) $row['locationName'] : 'N/A';

                $customerFirst = isset($row['customerFirstName']) ? (string) $row['customerFirstName'] : '';
                $customerLast = isset($row['customerLastName']) ? (string) $row['customerLastName'] : '';
                $customerName = trim($customerFirst . ' ' . $customerLast);
                if ($customerName === '') {
                    $customerName = isset($row['customerEmail']) && $row['customerEmail'] !== '' ? (string) $row['customerEmail'] : 'N/A';
                }

                $html .= '<div class="appointment">';
                $html .= '<p class="row"><span class="label">Time:</span> ' . esc_html($timeText) . '</p>';
                $html .= '<p class="row"><span class="label">Service:</span> ' . esc_html($serviceName) . '</p>';
                $html .= '<p class="row"><span class="label">Client:</span> ' . esc_html($customerName) . '</p>';
                $html .= '<p class="row"><span class="label">Location:</span> ' . esc_html($locationName) . '</p>';
                $html .= '</div>';
            }

            $html .= '</div>';
        }

        $html .= '<div class="footer">';
        $html .= '<p style="margin:0 0 8px 0;">This is an automated notification. Please do not reply to this email.</p>';
        $html .= '<p style="margin:0;">Generated by your Amelia employee summary job.</p>';
        $html .= '</div>';
        $html .= '</div></body></html>';

        return $html;
    }
}

if (!function_exists('amelia_upcoming_summary_send')) {
    /**
     * Send summary emails to each provider.
     *
     * @return void
     */
    function amelia_upcoming_summary_send()
    {
        $report = [
            'ok' => true,
            'rowsFound' => 0,
            'providersFound' => 0,
            'emailsAttempted' => 0,
            'emailsSent' => 0,
            'timestamp' => current_time('mysql'),
        ];

        $lockKey = 'amelia_upcoming_summary_lock';
        if (get_transient($lockKey)) {
            $report['ok'] = false;
            $report['message'] = 'Skipped because a previous run is still locked.';
            return $report;
        }

        set_transient($lockKey, '1', 15 * MINUTE_IN_SECONDS);

        $rows = amelia_upcoming_summary_get_appointments();
        $report['rowsFound'] = count($rows);

        if (!$rows) {
            delete_transient($lockKey);
            $report['message'] = 'No upcoming appointments found in the configured date range.';
            return $report;
        }

        $grouped = amelia_upcoming_summary_group_by_provider($rows);
        $report['providersFound'] = count($grouped);

        if (!$grouped) {
            delete_transient($lockKey);
            $report['message'] = 'Appointments found but no valid providers were detected.';
            return $report;
        }

        $siteName = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        $subject = sprintf('%s - Upcoming Appointments (Next %d Days)', $siteName, (int) AMELIA_UPCOMING_SUMMARY_DAYS_AHEAD);

        foreach ($grouped as $providerRows) {
            $firstRow = $providerRows[0];
            $providerEmail = isset($firstRow['providerEmail']) ? sanitize_email((string) $firstRow['providerEmail']) : '';
            if (!is_email($providerEmail)) {
                continue;
            }

            $providerFirst = isset($firstRow['providerFirstName']) ? (string) $firstRow['providerFirstName'] : '';
            $providerLast = isset($firstRow['providerLastName']) ? (string) $firstRow['providerLastName'] : '';
            $providerName = trim($providerFirst . ' ' . $providerLast);

            $message = amelia_upcoming_summary_build_html($providerName, $providerRows);

            $headers = [
                'Content-Type: text/html; charset=UTF-8',
            ];

            $report['emailsAttempted']++;

            if (wp_mail($providerEmail, $subject, $message, $headers)) {
                $report['emailsSent']++;
            }
        }

        delete_transient($lockKey);

        $report['message'] = 'Summary run completed.';

        return $report;
    }
}

if (!function_exists('amelia_upcoming_summary_can_trigger')) {
    /**
     * Permission check for manual endpoint.
     *
     * @return bool
     */
    function amelia_upcoming_summary_can_trigger()
    {
        return current_user_can('manage_options');
    }
}

if (!function_exists('amelia_upcoming_summary_manual_trigger_endpoint')) {
    /**
     * Admin-only manual trigger endpoint callback.
     *
     * @param WP_REST_Request $request
     *
     * @return WP_REST_Response
     */
    function amelia_upcoming_summary_manual_trigger_endpoint($request)
    {
        $report = amelia_upcoming_summary_send();

        return new WP_REST_Response(
            [
                'success' => !empty($report['ok']),
                'report' => $report,
            ],
            !empty($report['ok']) ? 200 : 409
        );
    }
}

if (!function_exists('amelia_upcoming_summary_register_routes')) {
    /**
     * Register admin-only route for manual summary triggering.
     *
     * @return void
     */
    function amelia_upcoming_summary_register_routes()
    {
        register_rest_route(
            'amelia-mu/v1',
            '/send-employee-upcoming-summary',
            [
                'methods' => 'POST',
                'callback' => 'amelia_upcoming_summary_manual_trigger_endpoint',
                'permission_callback' => 'amelia_upcoming_summary_can_trigger',
            ]
        );
    }
}

add_action('init', 'amelia_upcoming_summary_ensure_schedule', 20);
add_action('init', 'amelia_upcoming_summary_ensure_projection_table', 20);
add_action(AMELIA_UPCOMING_SUMMARY_HOOK, 'amelia_upcoming_summary_send');
add_action(AMELIA_UPCOMING_SUMMARY_RECONCILE_HOOK, 'amelia_upcoming_summary_reconcile_projection');
add_action('amelia_after_appointment_booking_saved', 'amelia_upcoming_summary_sync_from_booking_hook', 10, 3);
add_action('rest_api_init', 'amelia_upcoming_summary_register_routes');
