<?php

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Form GeoGuard Utilities Class.
 *
 * Provides shared utility methods used across all integrations
 */
class Form_GeoGuard_Utils
{
    /**
     * Get user IP address with proper header checking.
     *
     * @return string User IP address
     */
    public static function get_user_ip()
    {
        $ip_keys = [
            'HTTP_CF_CONNECTING_IP',     // Cloudflare
            'HTTP_X_FORWARDED_FOR',      // Load balancers/proxies
            'HTTP_X_FORWARDED',          // Proxies
            'HTTP_X_CLUSTER_CLIENT_IP',  // Cluster/load balancers
            'HTTP_FORWARDED_FOR',        // Proxies
            'HTTP_FORWARDED',            // Proxies
            'REMOTE_ADDR',                // Direct connection
        ];

        foreach ($ip_keys as $key) {
            if (array_key_exists($key, $_SERVER) && ! empty($_SERVER[$key])) {
                $ip = $_SERVER[$key];

                // Handle comma-separated IPs (X-Forwarded-For can contain multiple IPs)
                if (strpos($ip, ',') !== false) {
                    $ip = explode(',', $ip)[0];
                }

                $ip = trim($ip);

                // Validate IP and exclude private/reserved ranges for public detection
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                    return $ip;
                }
            }
        }

        // Fallback to REMOTE_ADDR (may be private/local IP)
        return $_SERVER['REMOTE_ADDR'] ?? '';
    }

    /**
     * Anonymize IP address for GDPR compliance.
     *
     * @param string $ip IP address to anonymize
     *
     * @return string Anonymized IP address
     */
    public static function anonymize_ip($ip)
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

    /**
     * Log a form submission check.
     *
     * @param string $ip_address User IP address
     * @param array $geo_result Geo detection result
     * @param string $form_type Form type (contact_form_7, gravity_forms, etc.)
     * @param string|null $form_id Form ID
     * @param string $form_title Form title
     * @param string $context Context (validation, pre_submission, etc.)
     * @param array $additional_details Additional details to include in log
     */
    public static function log_form_check($ip_address, $geo_result, $form_type, $form_id, $form_title, $context, $additional_details = [])
    {
        $logger = Form_GeoGuard_Logger::get_instance();

        $base_details = [
            'context'          => $context,
            'strategy_used'    => get_option('form_geoguard_mode', 'allowlist'),
            'user_agent_short' => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 100),
        ];

        // Merge additional details
        $details = array_merge($base_details, $additional_details);

        $log_data = [
            'ip_address'   => $ip_address,
            'country_code' => $geo_result['country'] ?? null,
            'country_name' => $geo_result['country_name'] ?? null,
            'form_type'    => $form_type,
            'form_id'      => $form_id,
            'form_title'   => $form_title,
            'result'       => $geo_result['allowed'] ? 'allowed' : 'blocked',
            'details'      => json_encode($details),
        ];

        return $logger->log_form_check($log_data);
    }

    /**
     * Check if a form integration is enabled.
     *
     * @param string $integration_key Integration option key (e.g., 'cf7', 'gf')
     *
     * @return bool True if integration is enabled
     */
    public static function is_integration_enabled($integration_key)
    {
        return (bool) get_option("form_geoguard_enable_{$integration_key}", 1);
    }

    /**
     * Get form builder version for compatibility checking with comprehensive fallbacks.
     *
     * @param string $builder Form builder identifier (cf7, gf, wpforms, etc.)
     *
     * @return string|false Version string or false if not available
     */
    public static function get_form_builder_version($builder)
    {
        switch ($builder) {
            case 'cf7':
                // Try multiple CF7 version detection methods
                if (defined('WPCF7_VERSION')) {
                    return WPCF7_VERSION;
                }

                if (class_exists('WPCF7') && defined('WPCF7::VERSION')) {
                    return WPCF7::VERSION;
                }

                // Fallback: check plugin data
                return self::get_plugin_version_fallback('contact-form-7/wp-contact-form-7.php');

            case 'gf':
                // Try multiple GF version detection methods
                if (class_exists('GFCommon') && property_exists('GFCommon', 'version')) {
                    return GFCommon::$version;
                }

                if (defined('GF_VERSION')) {
                    return GF_VERSION;
                }

                // Fallback: check plugin data
                return self::get_plugin_version_fallback('gravityforms/gravityforms.php');

            case 'wpforms':
                if (defined('WPFORMS_VERSION')) {
                    return WPFORMS_VERSION;
                }

                if (class_exists('WPForms') && defined('WPForms::VERSION')) {
                    return WPForms::VERSION;
                }

                // Fallback: check plugin data
                return self::get_plugin_version_fallback('wpforms/wpforms.php');

            case 'ninjaforms':
            case 'ninja-forms/ninja-forms.php':
                // Try Ninja Forms version detection methods
                if (defined('NF_PLUGIN_VERSION')) {
                    return NF_PLUGIN_VERSION;
                }

                if (class_exists('Ninja_Forms') && defined('Ninja_Forms::VERSION')) {
                    return Ninja_Forms::VERSION;
                }

                // Fallback: check plugin data
                return self::get_plugin_version_fallback('ninja-forms/ninja-forms.php');

            case 'forminator':
            case 'forminator/forminator.php':
                // Try Forminator version detection methods
                if (defined('FORMINATOR_VERSION')) {
                    return FORMINATOR_VERSION;
                }

                if (class_exists('Forminator') && defined('Forminator::VERSION')) {
                    return Forminator::VERSION;
                }

                // Fallback: check plugin data
                return self::get_plugin_version_fallback('forminator/forminator.php');
        }

        return false;
    }

    /**
     * Check if form builder version is compatible with minimum requirements.
     *
     * @param string $builder Form builder identifier
     * @param string $min_version Minimum required version
     *
     * @return bool True if compatible version is installed
     */
    public static function is_form_builder_version_compatible($builder, $min_version)
    {
        $current_version = self::get_form_builder_version($builder);

        if (! $current_version) {
            return false;
        }

        return version_compare($current_version, $min_version, '>=');
    }

    /**
     * Display form builder version compatibility notice.
     *
     * @param string $builder Form builder identifier (cf7, gf, etc.)
     * @param string $builder_name Display name (e.g., 'Contact Form 7', 'Gravity Forms')
     * @param string $min_version Minimum required version
     * @param string $recommended_version Recommended version
     */
    public static function show_form_builder_version_notice($builder, $builder_name, $min_version, $recommended_version): void
    {
        if (! current_user_can('manage_options')) {
            return;
        }

        $current_version      = self::get_form_builder_version($builder);
        $is_below_recommended = $current_version && version_compare($current_version, $recommended_version, '<');

        ?>
        <div class="notice notice-<?= $is_below_recommended ? 'warning' : 'error'; ?>">
            <p>
                <strong><?php printf(__('Form GeoGuard - %s Compatibility', 'form-geoguard'), esc_html($builder_name)); ?></strong>
            </p>
            <p>
                <?php
                if (! $current_version) {
                    printf(
                        __('%1$s version could not be determined. Form GeoGuard requires %1$s version %2$s or higher.', 'form-geoguard'),
                        esc_html($builder_name),
                        esc_html($min_version)
                    );
                } elseif (version_compare($current_version, $min_version, '<')) {
                    printf(
                        __('%1$s version %2$s detected. Form GeoGuard requires version %3$s or higher for proper functionality. Please update %1$s.', 'form-geoguard'),
                        esc_html($builder_name),
                        esc_html($current_version),
                        esc_html($min_version)
                    );
                } elseif ($is_below_recommended) {
                    printf(
                        __('%1$s version %2$s detected. While compatible, we recommend version %3$s or higher for the best experience.', 'form-geoguard'),
                        esc_html($builder_name),
                        esc_html($current_version),
                        esc_html($recommended_version)
                    );
                }
        ?>
            </p>
            <p>
                <a href="<?= admin_url('plugins.php'); ?>" class="button button-primary">
                    <?php _e('Manage Plugins', 'form-geoguard'); ?>
                </a>
                <a href="<?= admin_url('admin.php?page=form-geoguard'); ?>" class="button">
                    <?php _e('Form GeoGuard Settings', 'form-geoguard'); ?>
                </a>
            </p>
        </div>
        <?php
    }

    /**
     * Check if a form builder plugin is active.
     *
     * @param string $builder Form builder identifier
     *
     * @return bool True if active
     */
    public static function is_form_builder_active($builder)
    {
        switch ($builder) {
            case 'cf7':
                return function_exists('wpcf7_add_form_tag') || class_exists('WPCF7_ContactForm');

            case 'gf':
                return class_exists('GFForms') || class_exists('RGFormsModel');

            case 'wpforms':
                return class_exists('WPForms') || function_exists('wpforms');

            case 'ninjaforms':
            case 'ninja-forms/ninja-forms.php':
                return class_exists('Ninja_Forms') || function_exists('ninja_forms_get_form_by_id');

            case 'forminator':
                return class_exists('Forminator') || class_exists('Forminator_API');

            case 'forminator/forminator.php':
                return class_exists('Forminator') || class_exists('Forminator_API');
        }

        return false;
    }

    /**
     * Enqueue form builder integration scripts with standardized configuration.
     *
     * @param string $builder Form builder identifier (cf7, gf, etc.)
     * @param array $config Script configuration array with keys:
     *                      - 'handle': Script handle
     *                      - 'file': Script file name
     *                      - 'dependencies': Array of script dependencies
     *                      - 'object_name': Name for localized script object
     *                      - 'shortcodes': Array of shortcodes to check for
     */
    public static function enqueue_integration_scripts($builder, $config): void
    {
        if (! self::should_load_integration_scripts($config['shortcodes'] ?? [])) {
            return;
        }

        wp_enqueue_script(
            $config['handle'],
            FORM_GEOGUARD_PLUGIN_URL . 'assets/js/' . $config['file'],
            $config['dependencies'],
            FORM_GEOGUARD_VERSION,
            true
        );

        wp_localize_script(
            $config['handle'],
            $config['object_name'],
            [
                'ajaxurl'         => admin_url('admin-ajax.php'),
                'nonce'           => wp_create_nonce('form_geoguard_nonce'),
                'action'          => 'form_geoguard_check_ip',
                'blockMessage'    => get_option('form_geoguard_block_message', __('Sorry, form submissions are not accepted from your location.', 'form-geoguard')),
                'checkingMessage' => __('Checking your location...', 'form-geoguard'),
                'errorMessage'    => __('Unable to verify your location. Please try again.', 'form-geoguard'),
            ]
        );
    }

    /**
     * Check if integration scripts should be loaded based on current page context.
     *
     * @param array $shortcodes Array of shortcodes to check for
     *
     * @return bool True if scripts should be loaded
     */
    public static function should_load_integration_scripts($shortcodes = [])
    {
        if (is_admin()) {
            return false;
        }

        global $post;

        // Check if any specified shortcodes are present
        if (is_a($post, 'WP_Post') && ! empty($shortcodes)) {
            foreach ($shortcodes as $shortcode) {
                if (has_shortcode($post->post_content, $shortcode)) {
                    return true;
                }
            }
        }

        // Fallback: check if we're on a page that might have forms
        if (is_page() || is_single() || is_front_page()) {
            return true;
        }

        return false;
    }

    /**
     * Get standardized integration status array.
     *
     * @param string $builder Form builder identifier
     * @param string $builder_key Integration option key
     * @param string $min_version Minimum required version
     *
     * @return array Integration status information
     */
    public static function get_integration_status($builder, $builder_key, $min_version)
    {
        return [
            $builder . '_active'  => self::is_form_builder_active($builder),
            'integration_enabled' => self::is_integration_enabled($builder_key),
            $builder . '_version' => self::get_form_builder_version($builder) ?: 'unknown',
            'supported'           => self::is_form_builder_active($builder) && self::is_form_builder_version_compatible($builder, $min_version),
        ];
    }

    /**
     * Perform common integration initialization checks.
     *
     * @param string $integration_key Integration option key (cf7, gf, etc.)
     * @param string $builder Form builder identifier for is_form_builder_active()
     * @param string $min_version Minimum required version
     * @param string $builder_name Display name for admin notices
     * @param string $recommended_version Recommended version for admin notices
     * @param callable $notice_callback Callback for showing version notice
     *
     * @return bool True if integration should continue, false if should return early
     */
    public static function should_init_integration($integration_key, $builder, $min_version, $builder_name, $recommended_version, $notice_callback)
    {
        // Check if integration is enabled
        if (! get_option("form_geoguard_enable_{$integration_key}", 1)) {
            return false;
        }

        // Check if form builder is active
        if (! self::is_form_builder_active($builder)) {
            return false;
        }

        // Check version compatibility and show admin notice if needed
        if (! self::is_form_builder_version_compatible($builder, $min_version)) {
            add_action('admin_notices', $notice_callback);
            // Continue with integration for debugging purposes
        }

        return true;
    }

    /**
     * Sanitize and validate form data.
     *
     * @param mixed $data Data to sanitize
     * @param string $type Data type (text, email, url, int, array)
     *
     * @return mixed Sanitized data
     */
    public static function sanitize_form_data($data, $type = 'text')
    {
        switch ($type) {
            case 'text':
                return sanitize_text_field($data);

            case 'email':
                return sanitize_email($data);

            case 'url':
                return sanitize_url($data);

            case 'int':
                return intval($data);

            case 'array':
                return is_array($data) ? array_map('sanitize_text_field', $data) : [];

            default:
                return sanitize_text_field($data);
        }
    }

    /**
     * Get plugin version from plugin file as fallback method.
     *
     * @param string $plugin_file Plugin file path relative to plugins directory
     *
     * @return string|false Version string or false if not available
     */
    private static function get_plugin_version_fallback($plugin_file)
    {
        if (function_exists('get_plugin_data')) {
            $plugin_path = WP_PLUGIN_DIR . '/' . $plugin_file;

            if (file_exists($plugin_path)) {
                if (! function_exists('get_plugin_data')) {
                    require_once ABSPATH . 'wp-admin/includes/plugin.php';
                }
                $plugin_data = get_plugin_data($plugin_path);

                return $plugin_data['Version'] ?? false;
            }
        }

        return false;
    }
}
