<?php

if (! defined('ABSPATH')) {
    exit;
}

class Form_GeoGuard_Geo_Detector
{
    private $db_source_urls = [
        'ipv4' => 'https://raw.githubusercontent.com/sapics/ip-location-db/main/geo-whois-asn-country/geo-whois-asn-country-ipv4.csv',
        'ipv6' => 'https://raw.githubusercontent.com/sapics/ip-location-db/main/geo-whois-asn-country/geo-whois-asn-country-ipv6.csv',
    ];

    public function __construct()
    {
        add_action('form_geoguard_update_ip_database', [$this, 'update_ip_database']);
        add_action('admin_init', [$this, 'check_database_status']);
    }

    public function check_ip_allowed($ip)
    {
        if (empty($ip) || ! filter_var($ip, FILTER_VALIDATE_IP)) {
            return [
                'allowed' => true,
                'country' => 'unknown',
                'message' => __('Invalid IP address', 'form-geoguard'),
            ];
        }

        // Check if cloud provider blocking is enabled and IP is from a cloud provider
        $block_cloud_providers = get_option('form_geoguard_block_cloud_providers', false);

        if ($block_cloud_providers) {
            $cloud_provider = $this->get_cloud_provider_by_ip($ip);

            if ($cloud_provider) {
                $result = [
                    'allowed'        => false,
                    'country'        => null,
                    'cloud_provider' => $cloud_provider,
                    // No message for silent filtering
                ];

                do_action('form_geoguard_cloud_provider_blocked', $ip, $cloud_provider);

                return $result;
            }
        }

        $country_code = $this->get_country_by_ip($ip);

        $mode              = get_option('form_geoguard_mode', 'allowlist');
        $allowed_countries = get_option('form_geoguard_allowed_countries', []);
        $blocked_countries = get_option('form_geoguard_blocked_countries', []);

        if (! $country_code) {
            // Check if database is severely limited and suggest recovery
            $db_status = $this->check_database_health();

            if (! $db_status['healthy']) {
                $this->log('Form GeoGuard: Database health check failed - ' . $db_status['reason']);

                // Attempt automatic recovery if database is completely empty
                if ($db_status['total_ranges'] === 0) {
                    $this->attempt_emergency_recovery();
                }
            }

            // Handle unknown countries according to configured strategy
            if ($mode === 'allowlist') {
                // In allowlist mode, unknown countries are blocked by default
                $is_allowed = false;
                $message    = __('Country could not be determined. Access denied in allowlist mode.', 'form-geoguard');
            } else {
                // In blocklist mode, unknown countries are allowed by default
                $is_allowed = true;
                $message    = __('Country could not be determined. Access allowed in blocklist mode.', 'form-geoguard');
            }

            return [
                'allowed'         => $is_allowed,
                'country'         => null,
                'country_name'    => 'Unknown',
                'message'         => $is_allowed ? '' : $message,
                'database_health' => $db_status,
            ];
        }

        $is_allowed = $this->is_country_allowed($country_code, $mode, $allowed_countries, $blocked_countries);

        $result = [
            'allowed' => $is_allowed,
            'country' => $country_code,
            'message' => $is_allowed ? '' : get_option('form_geoguard_block_message', __('Sorry, form submissions are not accepted from your location.', 'form-geoguard')),
        ];

        do_action('form_geoguard_ip_checked', $ip, $country_code, $is_allowed);

        return $result;
    }

    public function update_ip_database()
    {
        if (! current_user_can('manage_options')) {
            return false;
        }

        set_time_limit(300);

        $success = true;

        foreach ($this->db_source_urls as $type => $url) {
            if (! $this->download_and_import_data($url, $type)) {
                $success = false;
            }
        }

        // Also import cloud provider data during manual database updates
        $this->update_cloud_provider_data();

        if ($success) {
            update_option('form_geoguard_last_db_update', current_time('mysql'));
        }

        return $success;
    }

    public function import_csv_data($csv_data, $type)
    {
        global $wpdb;

        // Security: Validate CSV data size to prevent memory exhaustion
        if (strlen($csv_data) > 50 * 1024 * 1024) { // 50MB limit
            $this->log('Form GeoGuard: CSV data too large - ' . strlen($csv_data) . ' bytes');

            return false;
        }

        $lines           = explode("\n", trim($csv_data));
        $batch_size      = 1000;
        $current_batch   = [];
        $success         = true;
        $line_number     = 0;
        $processed_count = 0;
        $skipped_count   = 0;

        // Security: Limit number of lines to prevent DoS
        if (count($lines) > 500000) { // 500k lines limit
            $this->log('Form GeoGuard: Too many CSV lines - ' . count($lines));

            return false;
        }

        foreach ($lines as $line) {
            ++$line_number;
            $line = trim($line);

            if (empty($line)) {
                continue;
            }

            // Security: Check line length to prevent buffer attacks
            if (strlen($line) > 1000) {
                ++$skipped_count;
                $this->log("Form GeoGuard: Line {$line_number} too long, skipped");
                continue;
            }

            $data = str_getcsv($line);

            // Security: Validate CSV structure more strictly
            if (count($data) < 3 || count($data) > 10) {
                ++$skipped_count;
                continue;
            }

            $start_ip     = trim($data[0]);
            $end_ip       = trim($data[1]);
            $country_code = strtoupper(trim($data[2]));

            // Security: Enhanced validation
            if (! $this->validate_csv_row_data($start_ip, $end_ip, $country_code, $type)) {
                ++$skipped_count;
                continue;
            }

            if ($type === 'ipv4') {
                $start_ip_int = ip2long($start_ip);
                $end_ip_int   = ip2long($end_ip);

                if ($start_ip_int === false || $end_ip_int === false) {
                    continue;
                }
            } else {
                $start_ip_int = 0;
                $end_ip_int   = 0;
            }

            $current_batch[] = [
                'start_ip'     => $start_ip,
                'end_ip'       => $end_ip,
                'start_ip_int' => $start_ip_int,
                'end_ip_int'   => $end_ip_int,
                'country_code' => $country_code,
            ];

            ++$processed_count;

            if (count($current_batch) >= $batch_size) {
                if (! $this->insert_batch($current_batch)) {
                    $success = false;
                }
                $current_batch = [];
            }
        }

        if (! empty($current_batch)) {
            if (! $this->insert_batch($current_batch)) {
                $success = false;
            }
        }

        // Log import statistics
        $this->log("Form GeoGuard: Import complete - Processed: {$processed_count}, Skipped: {$skipped_count} rows");

        return $success;
    }

    public function check_database_status(): void
    {
        global $wpdb;

        $count = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}form_geoguard_ip_ranges");

        if ($count == 0) {
            add_action('admin_notices', [$this, 'show_database_empty_notice']);
        }
    }

    public function show_database_empty_notice(): void
    {
        ?>
        <div class="notice notice-warning">
            <p>
                <?php
                printf(
                    __('Form GeoGuard: IP geolocation database is empty. <a href="%s">Click here to import the database</a>.', 'form-geoguard'),
                    wp_nonce_url(admin_url('options-general.php?page=form-geoguard&action=update-database'), 'form_geoguard_update_db')
                );
        ?>
            </p>
        </div>
        <?php
    }

    public function get_database_stats()
    {
        global $wpdb;

        $total_ranges = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}form_geoguard_ip_ranges");
        $ipv4_ranges  = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}form_geoguard_ip_ranges WHERE start_ip NOT LIKE '%:%'");
        $ipv6_ranges  = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}form_geoguard_ip_ranges WHERE start_ip LIKE '%:%'");
        $countries    = $wpdb->get_var("SELECT COUNT(DISTINCT country_code) FROM {$wpdb->prefix}form_geoguard_ip_ranges WHERE country_code IS NOT NULL");
        $last_update  = get_option('form_geoguard_last_db_update', '');

        // Get cloud provider statistics if table exists
        $cloud_stats = $this->get_cloud_provider_stats();

        return [
            'total_ranges'    => (int) $total_ranges,
            'ipv4_ranges'     => (int) $ipv4_ranges,
            'ipv6_ranges'     => (int) $ipv6_ranges,
            'countries'       => (int) $countries,
            'last_update'     => $last_update,
            'cloud_providers' => $cloud_stats,
        ];
    }

    /**
     * Create the IP ranges database table.
     */
    public function create_database_table(): void
    {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}form_geoguard_ip_ranges (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            start_ip varchar(39) NOT NULL,
            end_ip varchar(39) NOT NULL,
            start_ip_int bigint(20) UNSIGNED NOT NULL,
            end_ip_int bigint(20) UNSIGNED NOT NULL,
            country_code char(2) DEFAULT NULL,
            last_updated datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY country_code (country_code),
            KEY ip_range (start_ip_int, end_ip_int)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    /**
     * Check if bundled database should be preferred over online updates.
     *
     * @return bool True if bundled database files exist
     */
    public function should_use_bundled_database()
    {
        $bundled_path = FORM_GEOGUARD_PLUGIN_PATH . 'data/geo-ipv4.csv';

        return file_exists($bundled_path);
    }

    private function is_country_allowed($country_code, $mode, $allowed_countries, $blocked_countries)
    {
        if ($mode === 'allowlist') {
            return in_array($country_code, $allowed_countries);
        }

        return ! in_array($country_code, $blocked_countries);
    }

    private function get_country_by_ip($ip)
    {
        global $wpdb;

        $ip_version = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? 4 : 6;

        if ($ip_version === 4) {
            $ip_long = ip2long($ip);

            if ($ip_long === false) {
                return false;
            }

            $query = $wpdb->prepare(
                "SELECT country_code FROM {$wpdb->prefix}form_geoguard_ip_ranges
                WHERE %d BETWEEN start_ip_int AND end_ip_int
                AND start_ip NOT LIKE '%:%'
                LIMIT 1",
                $ip_long
            );
        } else {
            $ip_bin = inet_pton($ip);

            if ($ip_bin === false) {
                return false;
            }

            $query = $wpdb->prepare(
                "SELECT country_code FROM {$wpdb->prefix}form_geoguard_ip_ranges
                WHERE %s BETWEEN start_ip AND end_ip
                AND start_ip LIKE '%:%'
                LIMIT 1",
                $ip
            );
        }

        $result = $wpdb->get_var($query);

        return $result ? strtoupper($result) : false;
    }

    /**
     * Get cloud provider by IP address.
     *
     * @param string $ip IP address to check
     *
     * @return string|false Cloud provider name or false if not found
     */
    private function get_cloud_provider_by_ip($ip)
    {
        global $wpdb;

        $cloud_table = $wpdb->prefix . 'form_geoguard_cloud_ranges';

        // Check if cloud provider table exists
        $table_exists = $wpdb->get_var($wpdb->prepare(
            'SHOW TABLES LIKE %s',
            $cloud_table
        )) === $cloud_table;

        if (! $table_exists) {
            return false;
        }

        // Only handle IPv4 for now (cloud provider data is primarily IPv4)
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }

        $ip_long = ip2long($ip);

        if ($ip_long === false) {
            return false;
        }

        $query = $wpdb->prepare(
            "SELECT provider FROM {$cloud_table}
            WHERE %d BETWEEN start_ip_int AND end_ip_int
            LIMIT 1",
            $ip_long
        );

        $result = $wpdb->get_var($query);

        return $result ? $result : false;
    }

    private function download_and_import_data($url, $type)
    {
        // Security: Validate URL to prevent SSRF attacks
        if (! $this->validate_download_url($url)) {
            $this->log('Form GeoGuard: Invalid or unsafe URL: ' . $url);

            return false;
        }

        $response = wp_remote_get($url, [
            'timeout'    => 300,
            'sslverify'  => true,
            'user-agent' => 'Form GeoGuard/' . FORM_GEOGUARD_VERSION . ' (WordPress Plugin)',
            'headers'    => [
                'Accept' => 'text/csv, text/plain, application/octet-stream',
            ],
        ]);

        if (is_wp_error($response)) {
            $this->log('Form GeoGuard: Failed to download ' . $type . ' data: ' . $response->get_error_message());

            return false;
        }

        // Security: Check HTTP status code
        $status_code = wp_remote_retrieve_response_code($response);

        if ($status_code !== 200) {
            $this->log('Form GeoGuard: HTTP error ' . $status_code . ' for ' . $type . ' data');

            return false;
        }

        // Security: Validate content type
        $content_type = wp_remote_retrieve_header($response, 'content-type');

        if (! $this->validate_content_type($content_type)) {
            $this->log('Form GeoGuard: Invalid content type: ' . $content_type);

            return false;
        }

        $body = wp_remote_retrieve_body($response);

        if (empty($body)) {
            $this->log('Form GeoGuard: Empty response body for ' . $type . ' data');

            return false;
        }

        // Security: Validate response size
        $body_size = strlen($body);

        if ($body_size > 100 * 1024 * 1024) { // 100MB limit
            $this->log('Form GeoGuard: Response too large: ' . $body_size . ' bytes');

            return false;
        }

        return $this->import_csv_data($body, $type);
    }

    /**
     * Validate download URL for security.
     *
     * @param string $url URL to validate
     *
     * @return bool True if safe
     */
    private function validate_download_url($url)
    {
        // Security: Only allow HTTPS URLs from trusted domain
        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parsed_url = parse_url($url);

        // Security: Require HTTPS
        if ($parsed_url['scheme'] !== 'https') {
            return false;
        }

        // Security: Only allow trusted domains
        $allowed_hosts = [
            'raw.githubusercontent.com',
            'github.com',
        ];

        if (! in_array($parsed_url['host'], $allowed_hosts)) {
            return false;
        }

        // Security: Validate path matches expected repository structure
        $allowed_paths = [
            '/sapics/ip-location-db/main/geo-whois-asn-country/geo-whois-asn-country-ipv4.csv',
            '/sapics/ip-location-db/main/geo-whois-asn-country/geo-whois-asn-country-ipv6.csv',
        ];

        if (! in_array($parsed_url['path'], $allowed_paths)) {
            return false;
        }

        return true;
    }

    /**
     * Validate content type for security.
     *
     * @param string $content_type Content type header
     *
     * @return bool True if acceptable
     */
    private function validate_content_type($content_type)
    {
        if (empty($content_type)) {
            return true; // Some servers don't send content-type
        }

        $allowed_types = [
            'text/csv',
            'text/plain',
            'application/octet-stream',
            'application/csv',
        ];

        foreach ($allowed_types as $type) {
            if (strpos(strtolower($content_type), $type) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validate CSV row data for security and data integrity.
     *
     * @param string $start_ip Starting IP address
     * @param string $end_ip Ending IP address
     * @param string $country_code Country code
     * @param string $type IP type (ipv4 or ipv6)
     *
     * @return bool True if valid, false otherwise
     */
    private function validate_csv_row_data($start_ip, $end_ip, $country_code, $type)
    {
        // Security: Validate input lengths to prevent buffer attacks
        if (strlen($start_ip) > 45 || strlen($end_ip) > 45) { // Max IPv6 length is 45
            return false;
        }

        if (strlen($country_code) !== 2) {
            return false;
        }

        // Security: Validate country code format (only uppercase letters)
        if (! preg_match('/^[A-Z]{2}$/', $country_code)) {
            return false;
        }

        // Security: Comprehensive IP address validation
        if ($type === 'ipv4') {
            // Validate IPv4 addresses
            if (! filter_var($start_ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return false;
            }

            if (! filter_var($end_ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return false;
            }

            // Security: Validate IP range makes sense
            $start_long = ip2long($start_ip);
            $end_long   = ip2long($end_ip);

            if ($start_long === false || $end_long === false) {
                return false;
            }

            if ($start_long > $end_long) {
                return false; // Invalid range
            }

            // Security: Prevent importing private/reserved ranges in production
            if ($this->is_private_ip_range($start_ip, $end_ip)) {
                return false;
            }
        } else {
            // Validate IPv6 addresses
            if (! filter_var($start_ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                return false;
            }

            if (! filter_var($end_ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Check if IP range is private/reserved (security measure).
     *
     * @param string $start_ip Starting IP
     * @param string $end_ip Ending IP
     *
     * @return bool True if private range
     */
    private function is_private_ip_range($start_ip, $end_ip)
    {
        // Check if this is a private IP range that shouldn't be in geolocation data
        $private_ranges = [
            [ip2long('10.0.0.0'), ip2long('10.255.255.255')],
            [ip2long('172.16.0.0'), ip2long('172.31.255.255')],
            [ip2long('192.168.0.0'), ip2long('192.168.255.255')],
            [ip2long('127.0.0.0'), ip2long('127.255.255.255')],
        ];

        $start_long = ip2long($start_ip);
        $end_long   = ip2long($end_ip);

        foreach ($private_ranges as $range) {
            if (($start_long >= $range[0] && $start_long <= $range[1]) ||
                ($end_long >= $range[0] && $end_long <= $range[1])) {
                return true;
            }
        }

        return false;
    }

    private function insert_batch($batch)
    {
        global $wpdb;

        $values       = [];
        $placeholders = [];

        foreach ($batch as $row) {
            $values[]       = $row['start_ip'];
            $values[]       = $row['end_ip'];
            $values[]       = $row['start_ip_int'];
            $values[]       = $row['end_ip_int'];
            $values[]       = $row['country_code'];
            $placeholders[] = '(%s, %s, %d, %d, %s)';
        }

        if (empty($values)) {
            return true;
        }

        $query = "INSERT INTO {$wpdb->prefix}form_geoguard_ip_ranges
                  (start_ip, end_ip, start_ip_int, end_ip_int, country_code)
                  VALUES " . implode(', ', $placeholders) . '
                  ON DUPLICATE KEY UPDATE
                  country_code = VALUES(country_code),
                  last_updated = CURRENT_TIMESTAMP';

        $prepared = $wpdb->prepare($query, $values);

        return $wpdb->query($prepared) !== false;
    }

    /**
     * Get cloud provider statistics.
     *
     * @return array Cloud provider statistics
     */
    private function get_cloud_provider_stats()
    {
        global $wpdb;

        $cloud_table = $wpdb->prefix . 'form_geoguard_cloud_ranges';

        // Check if cloud provider table exists
        $table_exists = $wpdb->get_var($wpdb->prepare(
            'SHOW TABLES LIKE %s',
            $cloud_table
        )) === $cloud_table;

        if (! $table_exists) {
            return [
                'total_ranges' => 0,
                'providers'    => [],
            ];
        }

        $total_cloud_ranges = $wpdb->get_var("SELECT COUNT(*) FROM {$cloud_table}");
        $provider_counts    = $wpdb->get_results("SELECT provider, COUNT(*) as count FROM {$cloud_table} GROUP BY provider", ARRAY_A);

        $providers = [];

        foreach ($provider_counts as $row) {
            $providers[$row['provider']] = (int) $row['count'];
        }

        return [
            'total_ranges' => (int) $total_cloud_ranges,
            'providers'    => $providers,
        ];
    }

    /**
     * Check database health and provide diagnostic information.
     *
     * @return array Database health status and metrics
     */
    private function check_database_health()
    {
        global $wpdb;

        $table_name = $wpdb->prefix . 'form_geoguard_ip_ranges';

        // Check if table exists
        $table_exists = $wpdb->get_var($wpdb->prepare(
            'SHOW TABLES LIKE %s',
            $table_name
        )) === $table_name;

        if (! $table_exists) {
            return [
                'healthy'      => false,
                'reason'       => 'Database table does not exist',
                'total_ranges' => 0,
                'suggestions'  => ['create_table', 'import_data'],
            ];
        }

        $total_ranges = $wpdb->get_var("SELECT COUNT(*) FROM {$table_name}");
        $countries    = $wpdb->get_var("SELECT COUNT(DISTINCT country_code) FROM {$table_name} WHERE country_code IS NOT NULL");

        // Define health thresholds
        $min_ranges     = 1000;      // Minimum ranges for basic functionality
        $min_countries  = 50;     // Minimum countries for reasonable coverage
        $healthy_ranges = 100000; // Ranges for good coverage

        if ($total_ranges === 0) {
            return [
                'healthy'      => false,
                'reason'       => 'Database is completely empty',
                'total_ranges' => 0,
                'countries'    => 0,
                'suggestions'  => ['emergency_recovery'],
            ];
        }

        if ($total_ranges < $min_ranges) {
            return [
                'healthy'      => false,
                'reason'       => "Insufficient data: only {$total_ranges} ranges (minimum {$min_ranges} needed)",
                'total_ranges' => (int) $total_ranges,
                'countries'    => (int) $countries,
                'suggestions'  => ['update_database'],
            ];
        }

        if ($countries < $min_countries) {
            return [
                'healthy'      => false,
                'reason'       => "Limited country coverage: only {$countries} countries (minimum {$min_countries} needed)",
                'total_ranges' => (int) $total_ranges,
                'countries'    => (int) $countries,
                'suggestions'  => ['update_database'],
            ];
        }
        $health_score = min(100, ($total_ranges / $healthy_ranges) * 100);

        return [
            'healthy'      => true,
            'reason'       => 'Database is healthy',
            'total_ranges' => (int) $total_ranges,
            'countries'    => (int) $countries,
            'health_score' => (int) $health_score,
            'suggestions'  => $health_score < 80 ? ['consider_update'] : [],
        ];
    }

    /**
     * Attempt emergency recovery when database is completely empty.
     */
    private function attempt_emergency_recovery()
    {
        // Only run emergency recovery once per day to avoid performance issues
        $last_recovery = get_transient('form_geoguard_last_emergency_recovery');

        if ($last_recovery) {
            $this->log('Form GeoGuard: Emergency recovery already attempted recently, skipping');

            return false;
        }

        $this->log('Form GeoGuard: Attempting emergency database recovery');

        // Set transient to prevent frequent recovery attempts
        set_transient('form_geoguard_last_emergency_recovery', time(), DAY_IN_SECONDS);

        // Try bundled database first, then online update
        require_once FORM_GEOGUARD_PLUGIN_PATH . 'includes/class-database-importer.php';
        $database_importer = new Form_GeoGuard_Database_Importer();

        $success = $database_importer->import_bundled_database();

        if (! $success) {
            $this->log('Form GeoGuard: Bundled database recovery failed, attempting online update');
            $success = $this->update_ip_database();
        }

        if ($success) {
            $this->log('Form GeoGuard: Emergency recovery successful');
            // Clear the recovery transient on success so it can be attempted again if needed
            delete_transient('form_geoguard_last_emergency_recovery');
        } else {
            $this->log('Form GeoGuard: Emergency recovery failed, plugin will operate with limited functionality');
        }

        return $success;
    }

    /**
     * Log message, but suppress during testing
     */
    private function log($message): void
    {
        if (!defined('PHPUNIT_RUNNING') || !PHPUNIT_RUNNING) {
            error_log($message);
        }
    }

    /**
     * Update cloud provider IP ranges during manual database updates.
     */
    private function update_cloud_provider_data(): void
    {
        // Create cloud provider table if it doesn't exist
        $this->create_cloud_provider_table();

        // Download and import AWS ranges
        $this->download_and_import_aws_ranges();

        // Download and import Google Cloud ranges
        $this->download_and_import_gcp_ranges();
    }

    /**
     * Create cloud provider table if it doesn't exist.
     */
    private function create_cloud_provider_table(): void
    {
        global $wpdb;

        $table_name = $wpdb->prefix . 'form_geoguard_cloud_ranges';

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            provider varchar(50) NOT NULL,
            service varchar(100) DEFAULT NULL,
            region varchar(100) DEFAULT NULL,
            start_ip varchar(45) NOT NULL,
            end_ip varchar(45) NOT NULL,
            start_ip_int bigint(20) unsigned DEFAULT NULL,
            end_ip_int bigint(20) unsigned DEFAULT NULL,
            cidr varchar(45) NOT NULL,
            created_at timestamp DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY provider_idx (provider),
            KEY cidr_idx (cidr),
            KEY ip_range_idx (start_ip_int, end_ip_int)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    /**
     * Download and import AWS IP ranges.
     */
    private function download_and_import_aws_ranges(): void
    {
        $url = 'https://ip-ranges.amazonaws.com/ip-ranges.json';

        $response = wp_remote_get($url, ['timeout' => 30]);

        if (is_wp_error($response)) {
            $this->log('Form GeoGuard: Failed to download AWS ranges: ' . $response->get_error_message());
            return;
        }

        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (!$data || !isset($data['prefixes'])) {
            $this->log('Form GeoGuard: Invalid AWS ranges data');
            return;
        }

        global $wpdb;
        $table_name = $wpdb->prefix . 'form_geoguard_cloud_ranges';

        // Clear existing AWS data
        $wpdb->delete($table_name, ['provider' => 'aws']);

        foreach ($data['prefixes'] as $prefix) {
            if (!isset($prefix['ip_prefix'])) {
                continue;
            }

            $cidr = $prefix['ip_prefix'];
            $range = $this->cidr_to_range($cidr);

            if ($range) {
                $wpdb->insert($table_name, [
                    'provider' => 'aws',
                    'service' => $prefix['service'] ?? null,
                    'region' => $prefix['region'] ?? null,
                    'start_ip' => $range['start'],
                    'end_ip' => $range['end'],
                    'start_ip_int' => ip2long($range['start']),
                    'end_ip_int' => ip2long($range['end']),
                    'cidr' => $cidr,
                ]);
            }
        }

        $this->log('Form GeoGuard: AWS IP ranges updated successfully');
    }

    /**
     * Download and import Google Cloud IP ranges.
     */
    private function download_and_import_gcp_ranges(): void
    {
        $url = 'https://www.gstatic.com/ipranges/goog.json';

        $response = wp_remote_get($url, ['timeout' => 30]);

        if (is_wp_error($response)) {
            $this->log('Form GeoGuard: Failed to download GCP ranges: ' . $response->get_error_message());
            return;
        }

        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (!$data || !isset($data['prefixes'])) {
            $this->log('Form GeoGuard: Invalid GCP ranges data');
            return;
        }

        global $wpdb;
        $table_name = $wpdb->prefix . 'form_geoguard_cloud_ranges';

        // Clear existing GCP data
        $wpdb->delete($table_name, ['provider' => 'gcp']);

        foreach ($data['prefixes'] as $prefix) {
            $cidr = null;
            $service = null;

            if (isset($prefix['ipv4Prefix'])) {
                $cidr = $prefix['ipv4Prefix'];
                $service = $prefix['service'] ?? 'Google Cloud';
            } elseif (isset($prefix['ipv6Prefix'])) {
                $cidr = $prefix['ipv6Prefix'];
                $service = $prefix['service'] ?? 'Google Cloud';
            }

            if ($cidr && strpos($cidr, ':') === false) { // Only IPv4 for now
                $range = $this->cidr_to_range($cidr);

                if ($range) {
                    $wpdb->insert($table_name, [
                        'provider' => 'gcp',
                        'service' => $service,
                        'region' => null,
                        'start_ip' => $range['start'],
                        'end_ip' => $range['end'],
                        'start_ip_int' => ip2long($range['start']),
                        'end_ip_int' => ip2long($range['end']),
                        'cidr' => $cidr,
                    ]);
                }
            }
        }

        $this->log('Form GeoGuard: Google Cloud IP ranges updated successfully');
    }

    /**
     * Convert CIDR notation to IP range.
     *
     * @param string $cidr CIDR notation (e.g., "192.168.1.0/24")
     * @return array|false Array with 'start' and 'end' IP addresses
     */
    private function cidr_to_range($cidr)
    {
        if (strpos($cidr, '/') === false) {
            return false;
        }

        [$ip, $prefix_length] = explode('/', $cidr);

        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }

        $ip_long = ip2long($ip);
        $prefix_length = (int) $prefix_length;

        if ($prefix_length < 0 || $prefix_length > 32) {
            return false;
        }

        $network_mask = -1 << (32 - $prefix_length);
        $network = $ip_long & $network_mask;
        $broadcast = $network | (~$network_mask);

        return [
            'start' => long2ip($network),
            'end' => long2ip($broadcast),
        ];
    }
}
