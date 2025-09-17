<?php declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

class Form_GeoGuard_Logger
{
    private static $instance;

    private $table_name;

    private function __construct()
    {
        global $wpdb;
        $this->table_name = $wpdb->prefix . 'form_geoguard_logs';

        // Ensure table exists
        $this->maybe_create_table();
    }

    public static function get_instance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Create the logs table.
     */
    public static function create_table(): void
    {
        global $wpdb;

        $table_name      = $wpdb->prefix . 'form_geoguard_logs';
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$table_name} (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            timestamp datetime DEFAULT CURRENT_TIMESTAMP,
            ip_address varchar(45) NOT NULL,
            anonymized_ip varchar(45) NOT NULL,
            country_code char(2) DEFAULT NULL,
            country_name varchar(100) DEFAULT NULL,
            form_type varchar(50) NOT NULL,
            form_id varchar(100) DEFAULT NULL,
            form_title varchar(255) DEFAULT NULL,
            strategy enum('allowlist', 'blocklist') NOT NULL,
            allowed_countries text DEFAULT NULL,
            blocked_countries text DEFAULT NULL,
            result enum('allowed', 'blocked', 'error', 'rate_limited') NOT NULL,
            user_agent text DEFAULT NULL,
            referer varchar(500) DEFAULT NULL,
            user_id bigint(20) UNSIGNED DEFAULT NULL,
            session_id varchar(100) DEFAULT NULL,
            details text DEFAULT NULL,
            PRIMARY KEY (id),
            KEY timestamp (timestamp),
            KEY ip_address (anonymized_ip),
            KEY country_code (country_code),
            KEY result (result),
            KEY form_type (form_type)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    /**
     * Drop the logs table.
     */
    public static function drop_table(): void
    {
        global $wpdb;
        $table_name = $wpdb->prefix . 'form_geoguard_logs';
        $wpdb->query("DROP TABLE IF EXISTS {$table_name}");
    }

    /**
     * Log a form submission check.
     *
     * @param array $data Log data
     */
    public function log_form_check($data)
    {
        global $wpdb;

        // Don't log if logging is disabled
        if (! get_option('form_geoguard_enable_logging', 0)) {
            return;
        }

        // Prepare log entry
        $log_data = wp_parse_args($data, [
            'ip_address'   => '',
            'country_code' => null,
            'country_name' => null,
            'form_type'    => 'unknown',
            'form_id'      => null,
            'form_title'   => null,
            'strategy'     => get_option('form_geoguard_mode', 'allowlist'),
            'result'       => 'error',
            'user_agent'   => $_SERVER['HTTP_USER_AGENT'] ?? null,
            'referer'      => $_SERVER['HTTP_REFERER'] ?? null,
            'user_id'      => get_current_user_id() ?: null,
            'session_id'   => $this->get_session_id(),
            'details'      => null,
        ]);

        // Anonymize IP for GDPR compliance
        $log_data['anonymized_ip'] = $this->anonymize_ip($log_data['ip_address']);

        // Get country lists for context
        $log_data['allowed_countries'] = maybe_serialize(get_option('form_geoguard_allowed_countries', []));
        $log_data['blocked_countries'] = maybe_serialize(get_option('form_geoguard_blocked_countries', []));

        // Insert log entry
        $result = $wpdb->insert(
            $this->table_name,
            [
                'ip_address'        => $log_data['ip_address'],
                'anonymized_ip'     => $log_data['anonymized_ip'],
                'country_code'      => $log_data['country_code'],
                'country_name'      => $log_data['country_name'],
                'form_type'         => $log_data['form_type'],
                'form_id'           => $log_data['form_id'],
                'form_title'        => $log_data['form_title'],
                'strategy'          => $log_data['strategy'],
                'allowed_countries' => $log_data['allowed_countries'],
                'blocked_countries' => $log_data['blocked_countries'],
                'result'            => $log_data['result'],
                'user_agent'        => $log_data['user_agent'],
                'referer'           => $log_data['referer'],
                'user_id'           => $log_data['user_id'],
                'session_id'        => $log_data['session_id'],
                'details'           => $log_data['details'],
            ],
            [
                '%s', // ip_address
                '%s', // anonymized_ip
                '%s', // country_code
                '%s', // country_name
                '%s', // form_type
                '%s', // form_id
                '%s', // form_title
                '%s', // strategy
                '%s', // allowed_countries
                '%s', // blocked_countries
                '%s', // result
                '%s', // user_agent
                '%s', // referer
                '%d', // user_id
                '%s', // session_id
                '%s',  // details
            ]
        );

        // Clean old logs periodically
        if (rand(1, 100) === 1) { // 1% chance
            $this->cleanup_old_logs();
        }

        return $result !== false;
    }

    /**
     * Get logs with filtering and pagination.
     *
     * @param array $args Query arguments
     *
     * @return array
     */
    public function get_logs($args = [])
    {
        global $wpdb;

        $defaults = [
            'per_page'     => 50,
            'page'         => 1,
            'orderby'      => 'timestamp',
            'order'        => 'DESC',
            'result'       => null,
            'country_code' => null,
            'form_type'    => null,
            'date_from'    => null,
            'date_to'      => null,
            'search'       => null,
        ];

        $args = wp_parse_args($args, $defaults);

        $where_clauses = [];
        $where_values  = [];

        // Filter by result
        if ($args['result']) {
            $where_clauses[] = 'result = %s';
            $where_values[]  = $args['result'];
        }

        // Filter by country
        if ($args['country_code']) {
            $where_clauses[] = 'country_code = %s';
            $where_values[]  = $args['country_code'];
        }

        // Filter by form type
        if ($args['form_type']) {
            $where_clauses[] = 'form_type = %s';
            $where_values[]  = $args['form_type'];
        }

        // Filter by date range
        if ($args['date_from']) {
            $where_clauses[] = 'timestamp >= %s';
            $where_values[]  = $args['date_from'] . ' 00:00:00';
        }

        if ($args['date_to']) {
            $where_clauses[] = 'timestamp <= %s';
            $where_values[]  = $args['date_to'] . ' 23:59:59';
        }

        // Search functionality
        if ($args['search']) {
            $search_term     = '%' . $wpdb->esc_like($args['search']) . '%';
            $where_clauses[] = '(form_title LIKE %s OR country_name LIKE %s OR details LIKE %s)';
            $where_values[]  = $search_term;
            $where_values[]  = $search_term;
            $where_values[]  = $search_term;
        }

        // Build WHERE clause
        $where_sql = '';

        if (! empty($where_clauses)) {
            $where_sql = 'WHERE ' . implode(' AND ', $where_clauses);
        }

        // Calculate offset
        $offset = ($args['page'] - 1) * $args['per_page'];

        // Build ORDER BY clause
        $order_sql = sprintf(
            'ORDER BY %s %s',
            sanitize_sql_orderby($args['orderby']),
            $args['order'] === 'ASC' ? 'ASC' : 'DESC'
        );

        // Get total count
        $count_query = "SELECT COUNT(*) FROM {$this->table_name} {$where_sql}";

        if (! empty($where_values)) {
            $count_query = $wpdb->prepare($count_query, $where_values);
        }
        $total_items = (int) $wpdb->get_var($count_query);

        // Get logs
        $logs_query   = "SELECT * FROM {$this->table_name} {$where_sql} {$order_sql} LIMIT %d OFFSET %d";
        $query_values = array_merge($where_values, [$args['per_page'], $offset]);

        $logs_query = $wpdb->prepare($logs_query, $query_values);
        $logs       = $wpdb->get_results($logs_query);

        // Process logs
        foreach ($logs as $log) {
            $log->allowed_countries = maybe_unserialize($log->allowed_countries);
            $log->blocked_countries = maybe_unserialize($log->blocked_countries);
        }

        return [
            'logs'         => $logs,
            'total_items'  => $total_items,
            'total_pages'  => ceil($total_items / $args['per_page']),
            'current_page' => $args['page'],
        ];
    }

    /**
     * Get logging statistics.
     *
     * @return array
     */
    public function get_stats()
    {
        global $wpdb;

        $stats = [];

        // Total logs
        $stats['total_logs'] = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$this->table_name}");

        // Logs by result
        $results = $wpdb->get_results("
            SELECT result, COUNT(*) as count
            FROM {$this->table_name}
            GROUP BY result
        ");

        $stats['by_result'] = [];

        foreach ($results as $result) {
            $stats['by_result'][$result->result] = (int) $result->count;
        }

        // Logs by country (top 10)
        $countries = $wpdb->get_results("
            SELECT country_code, country_name, COUNT(*) as count
            FROM {$this->table_name}
            WHERE country_code IS NOT NULL
            GROUP BY country_code
            ORDER BY count DESC
            LIMIT 10
        ");

        $stats['top_countries'] = $countries;

        // Recent activity (last 24 hours)
        $stats['recent_activity'] = (int) $wpdb->get_var("
            SELECT COUNT(*)
            FROM {$this->table_name}
            WHERE timestamp >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
        ");

        return $stats;
    }

    /**
     * Clear all logs.
     */
    public function clear_logs()
    {
        global $wpdb;

        return $wpdb->query("TRUNCATE TABLE {$this->table_name}");
    }

    /**
     * Export logs as CSV.
     *
     * @param array $args Query arguments
     *
     * @return string CSV content
     */
    public function export_logs_csv($args = [])
    {
        $args['per_page'] = -1; // Get all logs
        $result           = $this->get_logs($args);

        $csv_output = "Timestamp,IP Address,Country,Form Type,Form ID,Form Title,Strategy,Result,User Agent,Referer\n";

        foreach ($result['logs'] as $log) {
            $csv_output .= sprintf(
                "%s,%s,%s,%s,%s,%s,%s,%s,%s,%s\n",
                $log->timestamp,
                $log->anonymized_ip,
                $log->country_name ?: $log->country_code,
                $log->form_type,
                $log->form_id,
                '"' . str_replace('"', '""', $log->form_title) . '"',
                $log->strategy,
                $log->result,
                '"' . str_replace('"', '""', substr($log->user_agent, 0, 100)) . '"',
                '"' . str_replace('"', '""', $log->referer) . '"'
            );
        }

        return $csv_output;
    }

    /**
     * Check if table exists and create if needed.
     */
    private function maybe_create_table(): void
    {
        global $wpdb;

        // Proper table existence check using SHOW TABLES
        $table_exists = $wpdb->get_var($wpdb->prepare(
            'SHOW TABLES LIKE %s',
            $this->table_name
        )) === $this->table_name;

        if (! $table_exists) {
            self::create_table();
        }
    }

    /**
     * Clean up old logs based on retention policy.
     */
    private function cleanup_old_logs(): void
    {
        global $wpdb;

        $retention_days = get_option('form_geoguard_log_retention_days', 30);

        if ($retention_days > 0) {
            $wpdb->query($wpdb->prepare("
                DELETE FROM {$this->table_name}
                WHERE timestamp < DATE_SUB(NOW(), INTERVAL %d DAY)
            ", $retention_days));
        }
    }

    /**
     * Anonymize IP address for GDPR compliance.
     *
     * @param string $ip IP address
     *
     * @return string Anonymized IP
     */
    private function anonymize_ip($ip)
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return preg_replace('/\.\d+$/', '.xxx', $ip);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $parts = explode(':', $ip);

            if (count($parts) >= 4) {
                return implode(':', array_slice($parts, 0, 4)) . '::xxxx';
            }
        }

        return 'unknown';
    }

    /**
     * Get session ID for tracking.
     *
     * @return string
     */
    private function get_session_id()
    {
        if (! session_id()) {
            return wp_generate_uuid4();
        }

        return session_id();
    }
}
