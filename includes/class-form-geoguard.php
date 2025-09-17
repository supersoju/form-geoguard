<?php declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

class Form_GeoGuard
{
    private static $instance;

    private $geo_detector;

    private function __construct()
    {
        $this->init();
    }

    public static function get_instance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public function load_textdomain(): void
    {
        load_plugin_textdomain(
            'form-geoguard',
            false,
            dirname(plugin_basename(FORM_GEOGUARD_PLUGIN_FILE)) . '/languages'
        );
    }

    public function enqueue_frontend_scripts(): void
    {
        wp_enqueue_script(
            'form-geoguard-frontend',
            FORM_GEOGUARD_PLUGIN_URL . 'assets/js/frontend.js',
            ['jquery'],
            FORM_GEOGUARD_VERSION,
            true
        );

        wp_localize_script(
            'form-geoguard-frontend',
            'formGeoGuardAjax',
            [
                'ajaxurl'         => admin_url('admin-ajax.php'),
                'nonce'           => wp_create_nonce('form_geoguard_nonce'),
                'action'          => 'form_geoguard_check_ip',
                'checkingMessage' => __('Checking your location...', 'form-geoguard'),
                'errorMessage'    => __('Unable to verify location. Form submission allowed.', 'form-geoguard'),
            ]
        );
    }

    public function enqueue_admin_scripts($hook): void
    {
        if (strpos($hook, 'form-geoguard') === false) {
            return;
        }

        wp_enqueue_style(
            'form-geoguard-admin',
            FORM_GEOGUARD_PLUGIN_URL . 'assets/css/admin.css',
            [],
            FORM_GEOGUARD_VERSION
        );

        wp_enqueue_script(
            'form-geoguard-admin',
            FORM_GEOGUARD_PLUGIN_URL . 'assets/js/admin.js',
            ['jquery'],
            FORM_GEOGUARD_VERSION,
            true
        );
    }

    public function ajax_check_ip(): void
    {
        check_ajax_referer('form_geoguard_nonce', 'nonce');

        $user_ip = Form_GeoGuard_Utils::get_user_ip();
        $result  = $this->geo_detector->check_ip_allowed($user_ip);

        wp_send_json($result);
    }

    public function show_database_update_notices(): void
    {
        // Only show on admin pages
        if (! is_admin()) {
            return;
        }

        // Only show to users who can manage options
        if (! current_user_can('manage_options')) {
            return;
        }

        // Check if notices have been dismissed
        $dismissed_bundled = get_user_meta(get_current_user_id(), 'form_geoguard_dismissed_bundled_notice', true);
        $dismissed_remote = get_user_meta(get_current_user_id(), 'form_geoguard_dismissed_remote_notice', true);

        $database_importer = new Form_GeoGuard_Database_Importer();

        // Check for newer bundled data
        if (! $dismissed_bundled && $database_importer->is_bundled_data_newer()) {
            $this->show_bundled_data_notice($database_importer);
        }

        // Check for newer remote data
        if (! $dismissed_remote && $database_importer->is_remote_data_newer()) {
            $this->show_remote_data_notice($database_importer);
        }
    }

    private function show_bundled_data_notice($database_importer): void
    {
        $current_age = $database_importer->get_database_age();
        $bundled_age = $database_importer->get_bundled_data_age();

        echo '<div class="notice notice-info is-dismissible" data-notice-type="bundled">';
        echo '<p><strong>Form GeoGuard:</strong> Newer IP geolocation data is available.</p>';
        echo '<p>Current database: ' . esc_html($current_age) . ' | Bundled data: ' . esc_html($bundled_age) . '</p>';
        echo '<p>';
        echo '<button class="button button-primary" onclick="formGeoGuardImportBundled()">Import Bundled Data</button> ';
        echo '<button class="button" onclick="formGeoGuardDismissNotice(\'bundled\')">Dismiss</button>';
        echo '</p>';
        echo '</div>';

        $this->enqueue_notice_scripts();
    }

    private function show_remote_data_notice($database_importer): void
    {
        $current_age = $database_importer->get_database_age();

        echo '<div class="notice notice-warning is-dismissible" data-notice-type="remote">';
        echo '<p><strong>Form GeoGuard:</strong> Your IP geolocation database may be outdated.</p>';
        echo '<p>Current database: ' . esc_html($current_age) . '</p>';
        echo '<p>';
        echo '<button class="button button-primary" onclick="formGeoGuardUpdateRemote()">Update from Remote Sources</button> ';
        echo '<button class="button" onclick="formGeoGuardDismissNotice(\'remote\')">Dismiss</button>';
        echo '</p>';
        echo '</div>';

        $this->enqueue_notice_scripts();
    }

    private function enqueue_notice_scripts(): void
    {
        static $scripts_enqueued = false;

        if ($scripts_enqueued) {
            return;
        }

        $scripts_enqueued = true;

        ?>
        <script type="text/javascript">
        function formGeoGuardImportBundled() {
            if (!confirm('Import bundled IP data? This will replace your current database.')) {
                return;
            }

            jQuery.post(ajaxurl, {
                action: 'form_geoguard_import_bundled',
                nonce: '<?php echo wp_create_nonce('form_geoguard_admin'); ?>'
            }).done(function(response) {
                if (response.success) {
                    alert('Bundled data imported successfully!');
                    location.reload();
                } else {
                    alert('Import failed: ' + (response.data || 'Unknown error'));
                }
            }).fail(function() {
                alert('Import failed: Network error');
            });
        }

        function formGeoGuardUpdateRemote() {
            if (!confirm('Update from remote sources? This may take a few minutes.')) {
                return;
            }

            jQuery.post(ajaxurl, {
                action: 'form_geoguard_update_remote',
                nonce: '<?php echo wp_create_nonce('form_geoguard_admin'); ?>'
            }).done(function(response) {
                if (response.success) {
                    alert('Remote data updated successfully!');
                    location.reload();
                } else {
                    alert('Update failed: ' + (response.data || 'Unknown error'));
                }
            }).fail(function() {
                alert('Update failed: Network error');
            });
        }

        function formGeoGuardDismissNotice(type) {
            jQuery.post(ajaxurl, {
                action: 'form_geoguard_dismiss_notice',
                notice_type: type,
                nonce: '<?php echo wp_create_nonce('form_geoguard_admin'); ?>'
            }).done(function() {
                jQuery('[data-notice-type="' + type + '"]').fadeOut();
            });
        }
        </script>
        <?php
    }

    public function ajax_import_bundled_data(): void
    {
        check_ajax_referer('form_geoguard_admin', 'nonce');

        if (! current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions');
        }

        $database_importer = new Form_GeoGuard_Database_Importer();
        $success = $database_importer->import_bundled_database();

        if ($success) {
            // Clear the bundled notice dismissal
            delete_user_meta(get_current_user_id(), 'form_geoguard_dismissed_bundled_notice');
            wp_send_json_success('Bundled data imported successfully');
        } else {
            wp_send_json_error('Failed to import bundled data');
        }
    }

    public function ajax_update_remote_data(): void
    {
        check_ajax_referer('form_geoguard_admin', 'nonce');

        if (! current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions');
        }

        $success = $this->geo_detector->update_ip_database();

        if ($success) {
            // Clear the remote notice dismissal
            delete_user_meta(get_current_user_id(), 'form_geoguard_dismissed_remote_notice');
            wp_send_json_success('Remote data updated successfully');
        } else {
            wp_send_json_error('Failed to update remote data');
        }
    }

    public function ajax_dismiss_notice(): void
    {
        check_ajax_referer('form_geoguard_admin', 'nonce');

        if (! current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions');
        }

        $notice_type = sanitize_text_field($_POST['notice_type'] ?? '');

        if ($notice_type === 'bundled') {
            update_user_meta(get_current_user_id(), 'form_geoguard_dismissed_bundled_notice', time());
        } elseif ($notice_type === 'remote') {
            update_user_meta(get_current_user_id(), 'form_geoguard_dismissed_remote_notice', time());
        }

        wp_send_json_success();
    }

    public static function activate(): void
    {
        if (! current_user_can('activate_plugins')) {
            return;
        }

        $plugin = $_REQUEST['plugin'] ?? '';
        check_admin_referer("activate-plugin_{$plugin}");

        self::create_tables();
        self::set_default_options();

        // Load required classes for activation
        require_once FORM_GEOGUARD_PLUGIN_PATH . 'includes/class-logger.php';
        require_once FORM_GEOGUARD_PLUGIN_PATH . 'includes/class-geo-detector.php';
        require_once FORM_GEOGUARD_PLUGIN_PATH . 'includes/class-database-importer.php';

        // Create logging table
        Form_GeoGuard_Logger::create_table();

        // Note: No longer automatically import bundled database
        // Users will be prompted via admin notices if newer data is available

        if (! wp_next_scheduled('form_geoguard_update_ip_database')) {
            wp_schedule_event(time(), 'weekly', 'form_geoguard_update_ip_database');
        }

        flush_rewrite_rules();
    }

    public static function deactivate(): void
    {
        if (! current_user_can('activate_plugins')) {
            return;
        }

        $plugin = $_REQUEST['plugin'] ?? '';
        check_admin_referer("deactivate-plugin_{$plugin}");

        wp_clear_scheduled_hook('form_geoguard_update_ip_database');
        flush_rewrite_rules();
    }

    public static function uninstall(): void
    {
        if (! current_user_can('activate_plugins')) {
            return;
        }

        self::drop_tables();
        self::remove_options();
        wp_clear_scheduled_hook('form_geoguard_update_ip_database');
    }

    private function init(): void
    {
        add_action('init', [$this, 'load_textdomain']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_frontend_scripts']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_scripts']);
        add_action('wp_ajax_form_geoguard_check_ip', [$this, 'ajax_check_ip']);
        add_action('wp_ajax_nopriv_form_geoguard_check_ip', [$this, 'ajax_check_ip']);
        add_action('admin_notices', [$this, 'show_database_update_notices']);
        add_action('wp_ajax_form_geoguard_import_bundled', [$this, 'ajax_import_bundled_data']);
        add_action('wp_ajax_form_geoguard_update_remote', [$this, 'ajax_update_remote_data']);
        add_action('wp_ajax_form_geoguard_dismiss_notice', [$this, 'ajax_dismiss_notice']);

        $this->load_dependencies();
        $this->init_components();
    }

    private function load_dependencies(): void
    {
        require_once FORM_GEOGUARD_PLUGIN_PATH . 'includes/class-utils.php';
        require_once FORM_GEOGUARD_PLUGIN_PATH . 'includes/class-geo-detector.php';
        require_once FORM_GEOGUARD_PLUGIN_PATH . 'includes/class-admin-interface.php';
        require_once FORM_GEOGUARD_PLUGIN_PATH . 'includes/class-gdpr-compliance.php';
        require_once FORM_GEOGUARD_PLUGIN_PATH . 'includes/class-logger.php';
        require_once FORM_GEOGUARD_PLUGIN_PATH . 'includes/class-database-importer.php';
        require_once FORM_GEOGUARD_PLUGIN_PATH . 'includes/integrations/class-cf7-integration.php';
        require_once FORM_GEOGUARD_PLUGIN_PATH . 'includes/integrations/class-gravityforms-integration.php';
        require_once FORM_GEOGUARD_PLUGIN_PATH . 'includes/integrations/class-wpforms-integration.php';
        require_once FORM_GEOGUARD_PLUGIN_PATH . 'includes/integrations/class-ninjaforms-integration.php';
        require_once FORM_GEOGUARD_PLUGIN_PATH . 'includes/integrations/class-forminator-integration.php';
        require_once FORM_GEOGUARD_PLUGIN_PATH . 'includes/class-email-filter.php';
    }

    private function init_components(): void
    {
        $this->geo_detector = new Form_GeoGuard_Geo_Detector();
        new Form_GeoGuard_Admin_Interface();
        new Form_GeoGuard_GDPR_Compliance();
        new Form_GeoGuard_CF7_Integration();
        new Form_GeoGuard_GravityForms_Integration();
        new Form_GeoGuard_WPForms_Integration();
        new Form_GeoGuard_NinjaForms_Integration();
        new Form_GeoGuard_Forminator_Integration();
        new Form_GeoGuard_Email_Filter();
    }

    private static function create_tables(): void
    {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}form_geoguard_ip_ranges (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            start_ip varchar(39) NOT NULL,
            end_ip varchar(39) NOT NULL,
            start_ip_int bigint(20) UNSIGNED NOT NULL,
            end_ip_int bigint(20) UNSIGNED NOT NULL,
            country_code char(2) NOT NULL,
            last_updated datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY country_code (country_code),
            KEY ip_range (start_ip_int, end_ip_int)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    private static function drop_tables(): void
    {
        global $wpdb;
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}form_geoguard_ip_ranges");
    }

    private static function set_default_options(): void
    {
        $default_options = [
            'form_geoguard_mode'                   => 'allowlist',
            'form_geoguard_allowed_countries'      => [],
            'form_geoguard_blocked_countries'      => [],
            'form_geoguard_enable_cf7'             => 0,
            'form_geoguard_enable_gf'              => 0,
            'form_geoguard_gf_entry_action'        => 'spam',
            'form_geoguard_enable_wpforms'         => 0,
            'form_geoguard_enable_ninjaforms'      => 0,
            'form_geoguard_enable_forminator'      => 0,
            'form_geoguard_log_blocked_attempts'   => 0,
            'form_geoguard_enable_logging'         => 0,
            'form_geoguard_log_retention_days'     => 30,
            'form_geoguard_block_cloud_providers'  => 0,
            'form_geoguard_enable_email_filtering' => 0,
            'form_geoguard_blocked_email_patterns' => [],
        ];

        foreach ($default_options as $option => $value) {
            add_option($option, $value);
        }
    }

    private static function remove_options(): void
    {
        $options = [
            'form_geoguard_mode',
            'form_geoguard_allowed_countries',
            'form_geoguard_blocked_countries',
            'form_geoguard_enable_cf7',
            'form_geoguard_enable_gf',
            'form_geoguard_gf_entry_action',
            'form_geoguard_enable_wpforms',
            'form_geoguard_enable_ninjaforms',
            'form_geoguard_enable_forminator',
            'form_geoguard_log_blocked_attempts',
            'form_geoguard_enable_logging',
            'form_geoguard_log_retention_days',
            'form_geoguard_block_cloud_providers',
            'form_geoguard_enable_email_filtering',
            'form_geoguard_blocked_email_patterns',
        ];

        foreach ($options as $option) {
            delete_option($option);
        }
    }

    /**
     * Anonymize IP address for logging (GDPR compliance).
     *
     * @param string $ip IP address to anonymize
     *
     * @return string Anonymized IP address
     */
    private function anonymize_ip($ip)
    {
        // For IPv4: mask last octet (e.g. 192.168.1.xxx)
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return preg_replace('/\.\d+$/', '.xxx', $ip);
        }

        // For IPv6: mask last 64 bits
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $parts = explode(':', $ip);

            if (count($parts) >= 4) {
                return implode(':', array_slice($parts, 0, 4)) . '::xxxx';
            }
        }

        return 'unknown';
    }
}
