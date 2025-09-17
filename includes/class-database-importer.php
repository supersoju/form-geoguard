<?php declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

class Form_GeoGuard_Database_Importer
{
    private $data_path;

    private $geo_detector;

    public function __construct()
    {
        $this->data_path    = FORM_GEOGUARD_PLUGIN_PATH . 'data/';
        $this->geo_detector = new Form_GeoGuard_Geo_Detector();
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
     * Import bundled database files.
     * Imports bundled data if available, overwriting any existing data.
     *
     * @return bool Success status
     */
    public function import_bundled_database()
    {
        // Check if bundled data exists
        $ipv4_file = $this->data_path . 'geo-ipv4.csv';
        $ipv6_file = $this->data_path . 'geo-ipv6.csv';

        if (! file_exists($ipv4_file) || ! file_exists($ipv6_file)) {
            $this->log('Form GeoGuard: No bundled database files found');
            return false;
        }

        $this->log('Form GeoGuard: Starting bundled database import...');

        return $this->import_bundled_files();
    }

    /**
     * Check if bundled data is newer than current database.
     *
     * @return bool True if bundled data is newer
     */
    public function is_bundled_data_newer(): bool
    {
        if (! $this->is_bundled_database_available()) {
            return false;
        }

        $bundled_info = $this->get_bundled_database_info();
        $bundled_timestamp = $bundled_info['downloaded_at'];

        $current_update = get_option('form_geoguard_last_db_update');
        if (! $current_update) {
            return true; // No database exists
        }

        $current_timestamp = strtotime($current_update);

        return $bundled_timestamp > $current_timestamp;
    }

    /**
     * Check if there's newer data available from remote sources.
     *
     * @return bool True if remote data is likely newer
     */
    public function is_remote_data_newer(): bool
    {
        $current_update = get_option('form_geoguard_last_db_update');
        if (! $current_update) {
            return true; // No database exists
        }

        $current_timestamp = strtotime($current_update);
        $week_ago = time() - (7 * 24 * 60 * 60);

        return $current_timestamp < $week_ago;
    }

    /**
     * Get formatted age of current database.
     *
     * @return string Human-readable age
     */
    public function get_database_age(): string
    {
        $current_update = get_option('form_geoguard_last_db_update');
        if (! $current_update) {
            return 'No database';
        }

        $timestamp = strtotime($current_update);
        $age_seconds = time() - $timestamp;

        if ($age_seconds < 3600) {
            return sprintf('%d minutes ago', floor($age_seconds / 60));
        } elseif ($age_seconds < 86400) {
            return sprintf('%d hours ago', floor($age_seconds / 3600));
        } else {
            return sprintf('%d days ago', floor($age_seconds / 86400));
        }
    }

    /**
     * Get formatted age of bundled data.
     *
     * @return string Human-readable age
     */
    public function get_bundled_data_age(): string
    {
        if (! $this->is_bundled_database_available()) {
            return 'No bundled data';
        }

        $bundled_info = $this->get_bundled_database_info();
        $timestamp = $bundled_info['downloaded_at'];
        $age_seconds = time() - $timestamp;

        if ($age_seconds < 3600) {
            return sprintf('%d minutes ago', floor($age_seconds / 60));
        } elseif ($age_seconds < 86400) {
            return sprintf('%d hours ago', floor($age_seconds / 3600));
        } else {
            return sprintf('%d days ago', floor($age_seconds / 86400));
        }
    }

    /**
     * Check if bundled database is available.
     *
     * @return bool True if bundled database files exist
     */
    public function is_bundled_database_available()
    {
        $ipv4_file = $this->data_path . 'geo-ipv4.csv';
        $ipv6_file = $this->data_path . 'geo-ipv6.csv';

        return file_exists($ipv4_file) && file_exists($ipv6_file);
    }

    /**
     * Get bundled database file sizes.
     *
     * @return array File sizes in bytes
     */
    public function get_bundled_database_sizes()
    {
        $sizes = [];
        $files = ['geo-ipv4.csv', 'geo-ipv6.csv', 'aws-ranges.json', 'gcp-ranges.json'];

        foreach ($files as $file) {
            $file_path = $this->data_path . $file;

            if (file_exists($file_path)) {
                $sizes[$file] = filesize($file_path);
            }
        }

        return $sizes;
    }

    /**
     * Check if the system can gracefully handle missing database.
     *
     * @return bool True if system can handle missing data
     */
    public function can_handle_missing_database()
    {
        global $wpdb;

        // Check if table exists
        $table_exists = $wpdb->get_var($wpdb->prepare(
            'SHOW TABLES LIKE %s',
            $wpdb->prefix . 'form_geoguard_ip_ranges'
        )) === $wpdb->prefix . 'form_geoguard_ip_ranges';

        if (! $table_exists) {
            return false;
        }

        // Check if we have at least some data
        $count = $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}form_geoguard_ip_ranges"
        );

        // Consider it manageable if we have at least 1000 IP ranges
        return $count >= 1000;
    }

    /**
     * Import CSV files from bundled data.
     *
     * @return bool Success status
     */
    private function import_bundled_files()
    {
        $success = true;

        // Ensure geo detector table exists
        $this->geo_detector->create_database_table();

        // Clear existing data before import
        global $wpdb;
        $wpdb->query("TRUNCATE TABLE {$wpdb->prefix}form_geoguard_ip_ranges");

        // Import IPv4 data
        $ipv4_file = $this->data_path . 'geo-ipv4.csv';

        if (file_exists($ipv4_file)) {
            $ipv4_data = file_get_contents($ipv4_file);

            if ($ipv4_data && ! $this->geo_detector->import_csv_data($ipv4_data, 'ipv4')) {
                $success = false;
                $this->log('Form GeoGuard: Failed to import bundled IPv4 data');
            } else {
                $this->log('Form GeoGuard: Successfully imported bundled IPv4 data');
            }
        }

        // Import IPv6 data
        $ipv6_file = $this->data_path . 'geo-ipv6.csv';

        if (file_exists($ipv6_file)) {
            $ipv6_data = file_get_contents($ipv6_file);

            if ($ipv6_data && ! $this->geo_detector->import_csv_data($ipv6_data, 'ipv6')) {
                $success = false;
                $this->log('Form GeoGuard: Failed to import bundled IPv6 data');
            } else {
                $this->log('Form GeoGuard: Successfully imported bundled IPv6 data');
            }
        }

        // Import cloud provider data if available
        $this->import_cloud_provider_data();

        if ($success) {
            $bundled_info = $this->get_bundled_database_info();
            $timestamp = $bundled_info['downloaded_at'];

            // Handle case where timestamp is invalid (e.g., during testing)
            if ($timestamp === false || $timestamp === 0) {
                $timestamp = time();
            }

            update_option(
                'form_geoguard_last_db_update',
                date('Y-m-d H:i:s', $timestamp)
            );

            $this->log('Form GeoGuard: Bundled database import completed successfully');
        } else {
            $this->log('Form GeoGuard: Bundled database import completed with errors');
        }

        return $success;
    }

    /**
     * Import cloud provider IP ranges from bundled JSON files.
     */
    private function import_cloud_provider_data(): void
    {
        // Create cloud provider table if it doesn't exist
        $this->create_cloud_provider_table();

        // Import enhanced cloud provider data (DigitalOcean, Linode, Vultr, etc.)
        $enhanced_file = $this->data_path . 'enhanced-cloud-ranges.json';
        if (file_exists($enhanced_file)) {
            $this->import_enhanced_cloud_ranges($enhanced_file);
        }

        // Import AWS ranges
        $aws_file = $this->data_path . 'aws-ranges.json';
        if (file_exists($aws_file)) {
            $this->import_aws_ranges($aws_file);
        }

        // Import Google Cloud ranges
        $gcp_file = $this->data_path . 'gcp-ranges.json';
        if (file_exists($gcp_file)) {
            $this->import_gcp_ranges($gcp_file);
        }
    }

    /**
     * Create cloud provider IP ranges table.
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
     * Import AWS IP ranges from JSON file.
     *
     * @param string $file_path Path to AWS ranges JSON file
     */
    private function import_aws_ranges($file_path): void
    {
        $json_data = file_get_contents($file_path);

        if (! $json_data) {
            return;
        }

        $data = json_decode($json_data, true);

        if (! $data || ! isset($data['prefixes'])) {
            return;
        }

        global $wpdb;
        $table_name = $wpdb->prefix . 'form_geoguard_cloud_ranges';

        // Clear existing AWS data
        $wpdb->delete($table_name, ['provider' => 'aws']);

        foreach ($data['prefixes'] as $prefix) {
            if (! isset($prefix['ip_prefix'])) {
                continue;
            }

            $cidr  = $prefix['ip_prefix'];
            $range = $this->cidr_to_range($cidr);

            if ($range) {
                $wpdb->insert($table_name, [
                    'provider'     => 'aws',
                    'service'      => $prefix['service'] ?? null,
                    'region'       => $prefix['region'] ?? null,
                    'start_ip'     => $range['start'],
                    'end_ip'       => $range['end'],
                    'start_ip_int' => ip2long($range['start']),
                    'end_ip_int'   => ip2long($range['end']),
                    'cidr'         => $cidr,
                ]);
            }
        }

        $this->log('Form GeoGuard: AWS IP ranges imported successfully');
    }

    /**
     * Import Google Cloud IP ranges from JSON file.
     *
     * @param string $file_path Path to GCP ranges JSON file
     */
    private function import_gcp_ranges($file_path): void
    {
        $json_data = file_get_contents($file_path);

        if (! $json_data) {
            return;
        }

        $data = json_decode($json_data, true);

        if (! $data || ! isset($data['prefixes'])) {
            return;
        }

        global $wpdb;
        $table_name = $wpdb->prefix . 'form_geoguard_cloud_ranges';

        // Clear existing GCP data
        $wpdb->delete($table_name, ['provider' => 'gcp']);

        foreach ($data['prefixes'] as $prefix) {
            $cidr    = null;
            $service = null;

            if (isset($prefix['ipv4Prefix'])) {
                $cidr    = $prefix['ipv4Prefix'];
                $service = $prefix['service'] ?? 'Google Cloud';
            } elseif (isset($prefix['ipv6Prefix'])) {
                $cidr    = $prefix['ipv6Prefix'];
                $service = $prefix['service'] ?? 'Google Cloud';
            }

            if ($cidr && strpos($cidr, ':') === false) { // Only IPv4 for now
                $range = $this->cidr_to_range($cidr);

                if ($range) {
                    $wpdb->insert($table_name, [
                        'provider'     => 'gcp',
                        'service'      => $service,
                        'region'       => null,
                        'start_ip'     => $range['start'],
                        'end_ip'       => $range['end'],
                        'start_ip_int' => ip2long($range['start']),
                        'end_ip_int'   => ip2long($range['end']),
                        'cidr'         => $cidr,
                    ]);
                }
            }
        }

        $this->log('Form GeoGuard: Google Cloud IP ranges imported successfully');
    }

    /**
     * Import enhanced cloud provider ranges from JSON file.
     *
     * @param string $file_path Path to enhanced cloud ranges JSON file
     */
    private function import_enhanced_cloud_ranges($file_path): void
    {
        if (! file_exists($file_path)) {
            return;
        }

        $json_data = file_get_contents($file_path);

        if (! $json_data) {
            return;
        }

        $data = json_decode($json_data, true);

        if (! $data || ! isset($data['ranges'])) {
            return;
        }

        global $wpdb;
        $table_name = $wpdb->prefix . 'form_geoguard_cloud_ranges';

        // Get list of providers from the data
        $providers_in_data = [];
        foreach ($data['ranges'] as $range) {
            if (isset($range['provider'])) {
                $providers_in_data[] = $range['provider'];
            }
        }
        $providers_in_data = array_unique($providers_in_data);

        // Clear existing data for these providers
        foreach ($providers_in_data as $provider) {
            $wpdb->delete($table_name, ['provider' => $provider]);
        }

        $imported_count = 0;
        foreach ($data['ranges'] as $range) {
            if (! isset($range['provider']) || ! isset($range['cidr'])) {
                continue;
            }

            // Only process IPv4 ranges for now
            if (strpos($range['cidr'], ':') !== false) {
                continue;
            }

            $cidr_range = $this->cidr_to_range($range['cidr']);

            if ($cidr_range) {
                $result = $wpdb->insert($table_name, [
                    'provider'     => $range['provider'],
                    'service'      => $range['service'] ?? null,
                    'region'       => $range['region'] ?? null,
                    'start_ip'     => $cidr_range['start'],
                    'end_ip'       => $cidr_range['end'],
                    'start_ip_int' => ip2long($cidr_range['start']),
                    'end_ip_int'   => ip2long($cidr_range['end']),
                    'cidr'         => $range['cidr'],
                ]);

                if ($result) {
                    $imported_count++;
                }
            }
        }

        $providers_list = implode(', ', $providers_in_data);
        $this->log("Form GeoGuard: Enhanced cloud providers ({$providers_list}) - {$imported_count} IP ranges imported successfully");
    }

    /**
     * Convert CIDR notation to IP range.
     *
     * @param string $cidr CIDR notation (e.g., "192.168.1.0/24")
     *
     * @return array|false Array with 'start' and 'end' IP addresses
     */
    private function cidr_to_range($cidr)
    {
        if (strpos($cidr, '/') === false) {
            return false;
        }

        [$ip, $prefix_length] = explode('/', $cidr);

        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }

        $ip_long       = ip2long($ip);
        $prefix_length = (int) $prefix_length;

        if ($prefix_length < 0 || $prefix_length > 32) {
            return false;
        }

        $network_mask = -1 << (32 - $prefix_length);
        $network      = $ip_long & $network_mask;
        $broadcast    = $network | (~$network_mask);

        return [
            'start' => long2ip($network),
            'end'   => long2ip($broadcast),
        ];
    }

    /**
     * Get bundled database metadata.
     *
     * @return array Database information
     */
    private function get_bundled_database_info()
    {
        $info_file = $this->data_path . 'database-info.txt';
        $info      = [
            'downloaded_at' => time(),
            'source'        => 'bundled',
            'version'       => '1.0.0',
        ];

        if (file_exists($info_file)) {
            $lines = file($info_file, FILE_IGNORE_NEW_LINES);

            foreach ($lines as $line) {
                if (strpos($line, '=') !== false) {
                    [$key, $value] = explode('=', $line, 2);

                    if ($key === 'downloaded_at') {
                        $info['downloaded_at'] = strtotime(str_replace('_', ' ', $value));
                    } else {
                        $info[$key] = $value;
                    }
                }
            }
        }

        return $info;
    }

    /**
     * Fallback to online database update when bundled data is unavailable.
     *
     * @return bool Success status of fallback operation
     */
    private function fallback_to_online_update()
    {
        // Check if we have an empty database that needs initial data
        global $wpdb;
        $table_exists = $wpdb->get_var($wpdb->prepare(
            'SHOW TABLES LIKE %s',
            $wpdb->prefix . 'form_geoguard_ip_ranges'
        )) === $wpdb->prefix . 'form_geoguard_ip_ranges';

        if (! $table_exists) {
            $this->log('Form GeoGuard: Database table does not exist, creating table first');
            $this->geo_detector->create_database_table();
        }

        $existing_count = $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}form_geoguard_ip_ranges"
        );

        // Only attempt online update if database is empty or has very few entries
        if ($existing_count > 100) {
            $this->log('Form GeoGuard: Existing database has sufficient data (' . $existing_count . ' entries), skipping fallback');

            return true;
        }

        $this->log('Form GeoGuard: Database is empty or insufficient (' . $existing_count . ' entries), attempting online update');

        // Attempt to use the geo detector's update mechanism
        try {
            $success = $this->geo_detector->update_ip_database();

            if ($success) {
                $this->log('Form GeoGuard: Fallback to online update successful');
                return true;
            }
            $this->log('Form GeoGuard: Fallback to online update failed, plugin will function with limited data');

            return false;
        } catch (Exception $e) {
            $this->log('Form GeoGuard: Fallback update exception: ' . $e->getMessage());

            return false;
        }
    }
}
