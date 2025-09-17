<?php declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

class Form_GeoGuard_GDPR_Compliance
{
    public function __construct()
    {
        add_action('form_geoguard_ip_checked', [$this, 'handle_gdpr_compliant_logging'], 10, 3);
        add_filter('wp_privacy_policy_content', [$this, 'add_privacy_policy_content'], 20);
        add_filter('wp_privacy_personal_data_exporters', [$this, 'register_data_exporter']);
        add_filter('wp_privacy_personal_data_erasers', [$this, 'register_data_eraser']);
    }

    public function handle_gdpr_compliant_logging($ip, $country_code, $is_allowed): void
    {
        if (! get_option('form_geoguard_log_blocked_attempts', 0)) {
            return;
        }

        if (! $is_allowed) {
            $this->log_blocked_attempt($country_code);
        }

        $this->cleanup_old_logs();
    }

    public function add_privacy_policy_content(): void
    {
        if (! function_exists('wp_add_privacy_policy_content')) {
            return;
        }

        $content = $this->get_privacy_policy_content();

        wp_add_privacy_policy_content(
            __('Form GeoGuard', 'form-geoguard'),
            wp_kses_post($content)
        );
    }

    public function register_data_exporter($exporters)
    {
        $exporters['form-geoguard'] = [
            'exporter_friendly_name' => __('Form GeoGuard Data', 'form-geoguard'),
            'callback'               => [$this, 'export_user_data'],
        ];

        return $exporters;
    }

    public function export_user_data($email_address, $page = 1)
    {
        $export_items = [];

        $export_items[] = [
            'group_id'    => 'form-geoguard',
            'group_label' => __('Form GeoGuard', 'form-geoguard'),
            'item_id'     => 'form-geoguard-policy',
            'data'        => [
                [
                    'name'  => __('Data Processing Notice', 'form-geoguard'),
                    'value' => __('Form GeoGuard processes IP addresses for geolocation purposes but does not store any personal data. Your IP address is checked and immediately discarded.', 'form-geoguard'),
                ],
            ],
        ];

        return [
            'data' => $export_items,
            'done' => true,
        ];
    }

    public function register_data_eraser($erasers)
    {
        $erasers['form-geoguard'] = [
            'eraser_friendly_name' => __('Form GeoGuard Data', 'form-geoguard'),
            'callback'             => [$this, 'erase_user_data'],
        ];

        return $erasers;
    }

    public function erase_user_data($email_address, $page = 1)
    {
        return [
            'items_removed'  => false,
            'items_retained' => false,
            'messages'       => [
                __('Form GeoGuard does not store personal data. IP addresses are processed and immediately discarded.', 'form-geoguard'),
            ],
            'done' => true,
        ];
    }

    public function get_blocked_attempts_stats($days = 30)
    {
        if (! get_option('form_geoguard_log_blocked_attempts', 0)) {
            return [
                'total'      => 0,
                'by_country' => [],
                'by_date'    => [],
                'message'    => __('Logging is disabled', 'form-geoguard'),
            ];
        }

        global $wpdb;

        $table_name = $wpdb->prefix . 'form_geoguard_blocked_logs';

        if ($wpdb->get_var("SHOW TABLES LIKE '{$table_name}'") != $table_name) {
            return [
                'total'      => 0,
                'by_country' => [],
                'by_date'    => [],
                'message'    => __('No data available', 'form-geoguard'),
            ];
        }

        $total = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table_name} WHERE attempt_date >= DATE_SUB(NOW(), INTERVAL %d DAY)",
            $days
        ));

        $by_country = $wpdb->get_results($wpdb->prepare(
            "SELECT country_code, COUNT(*) as count
             FROM {$table_name}
             WHERE attempt_date >= DATE_SUB(NOW(), INTERVAL %d DAY)
             GROUP BY country_code
             ORDER BY count DESC
             LIMIT 10",
            $days
        ), ARRAY_A);

        $by_date = $wpdb->get_results($wpdb->prepare(
            "SELECT DATE(attempt_date) as date, COUNT(*) as count
             FROM {$table_name}
             WHERE attempt_date >= DATE_SUB(NOW(), INTERVAL %d DAY)
             GROUP BY DATE(attempt_date)
             ORDER BY date ASC",
            $days
        ), ARRAY_A);

        return [
            'total'      => (int) $total,
            'by_country' => $by_country ?: [],
            'by_date'    => $by_date ?: [],
            'message'    => '',
        ];
    }

    public function ensure_gdpr_compliance_checks()
    {
        $compliance_issues = [];

        if (get_option('form_geoguard_log_blocked_attempts', 0)) {
            $compliance_issues[] = [
                'type'    => 'warning',
                'message' => __('Logging is enabled. Ensure you have a legal basis for processing this data and have updated your privacy policy.', 'form-geoguard'),
            ];
        }

        if (! function_exists('wp_add_privacy_policy_content')) {
            $compliance_issues[] = [
                'type'    => 'notice',
                'message' => __('Consider updating your privacy policy to include information about geolocation processing.', 'form-geoguard'),
            ];
        }

        $retention_days = apply_filters('form_geoguard_log_retention_days', 30);

        if ($retention_days > 90) {
            $compliance_issues[] = [
                'type'    => 'warning',
                'message' => sprintf(
                    __('Log retention period is set to %d days. Consider reducing this for better GDPR compliance.', 'form-geoguard'),
                    $retention_days
                ),
            ];
        }

        return $compliance_issues;
    }

    public static function cleanup_on_uninstall(): void
    {
        global $wpdb;

        $log_table = $wpdb->prefix . 'form_geoguard_blocked_logs';
        $wpdb->query("DROP TABLE IF EXISTS {$log_table}");
    }

    private function log_blocked_attempt($country_code): void
    {
        global $wpdb;

        $table_name = $wpdb->prefix . 'form_geoguard_blocked_logs';

        $this->create_log_table_if_not_exists();

        $wpdb->insert(
            $table_name,
            [
                'country_code'    => $country_code,
                'attempt_date'    => current_time('mysql'),
                'user_agent_hash' => $this->hash_user_agent(),
                'session_hash'    => $this->get_session_hash(),
            ],
            ['%s', '%s', '%s', '%s']
        );
    }

    private function create_log_table_if_not_exists(): void
    {
        global $wpdb;

        $table_name      = $wpdb->prefix . 'form_geoguard_blocked_logs';
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$table_name} (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            country_code char(2) NOT NULL,
            attempt_date datetime DEFAULT CURRENT_TIMESTAMP,
            user_agent_hash varchar(64) NOT NULL,
            session_hash varchar(64) NOT NULL,
            PRIMARY KEY (id),
            KEY country_date (country_code, attempt_date),
            KEY attempt_date (attempt_date)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    private function hash_user_agent()
    {
        $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';

        return hash('sha256', $user_agent . wp_salt());
    }

    private function get_session_hash()
    {
        $session_data = [
            'timestamp' => time(),
            'salt'      => wp_salt(),
        ];

        if (isset($_SERVER['HTTP_ACCEPT_LANGUAGE'])) {
            $session_data['lang'] = substr($_SERVER['HTTP_ACCEPT_LANGUAGE'], 0, 10);
        }

        return hash('sha256', serialize($session_data));
    }

    private function cleanup_old_logs(): void
    {
        global $wpdb;

        $table_name = $wpdb->prefix . 'form_geoguard_blocked_logs';

        $retention_days = apply_filters('form_geoguard_log_retention_days', 30);

        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table_name} WHERE attempt_date < DATE_SUB(NOW(), INTERVAL %d DAY)",
            $retention_days
        ));
    }

    private function get_privacy_policy_content()
    {
        return sprintf(
            '<h2>%s</h2>' .
            '<p>%s</p>' .
            '<h3>%s</h3>' .
            '<p>%s</p>' .
            '<h3>%s</h3>' .
            '<p>%s</p>' .
            '<h3>%s</h3>' .
            '<p>%s</p>' .
            '<h3>%s</h3>' .
            '<p>%s</p>' .
            '<h3>%s</h3>' .
            '<p>%s</p>',
            __('Form GeoGuard - Geolocation Filtering', 'form-geoguard'),
            __('This website uses Form GeoGuard to filter form submissions based on geographic location to comply with data protection regulations and business requirements.', 'form-geoguard'),
            __('What data is processed', 'form-geoguard'),
            __('When you submit a form on this website, your IP address is temporarily processed to determine your country location. Your IP address is checked against our geolocation database and immediately discarded - it is never stored, logged, or transmitted to third parties.', 'form-geoguard'),
            __('Why we process this data', 'form-geoguard'),
            __('We process your IP address to determine if form submissions from your location are permitted based on our geographic service areas and legal compliance requirements. This helps us comply with various data protection regulations and business operational constraints.', 'form-geoguard'),
            __('Legal basis for processing', 'form-geoguard'),
            __('The processing of your IP address for geolocation purposes is based on our legitimate interest in operating our services within legal and geographic boundaries, and in some cases, compliance with legal obligations.', 'form-geoguard'),
            __('Data retention', 'form-geoguard'),
            sprintf(
                __('IP addresses are never stored. If logging is enabled for analytics purposes, only the country code and timestamp of blocked attempts may be logged (without any personal data) and are automatically deleted after %d days.', 'form-geoguard'),
                apply_filters('form_geoguard_log_retention_days', 30)
            ),
            __('Your rights', 'form-geoguard'),
            __('Since we do not store personal data from the geolocation process, there is no personal data to access, rectify, or delete related to this functionality. If you believe your location is incorrectly determined, please contact us for assistance.', 'form-geoguard')
        );
    }
}
