<?php declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

class Form_GeoGuard_Forminator_Integration
{
    public const MIN_FORMINATOR_VERSION         = '1.15.0';
    public const RECOMMENDED_FORMINATOR_VERSION = '1.24.0';

    private $geo_detector;

    private $blocked_forms = []; // Track forms that should be blocked

    public function __construct()
    {
        if (! Form_GeoGuard_Utils::should_init_integration('forminator', 'forminator/forminator.php', self::MIN_FORMINATOR_VERSION, 'Forminator', self::RECOMMENDED_FORMINATOR_VERSION, [$this, 'show_forminator_version_notice'])) {
            return;
        }

        $this->geo_detector = new Form_GeoGuard_Geo_Detector();

        // Silent filtering approach - check before processing but allow form to appear successful
        add_filter('forminator_custom_form_submit_field_data', [$this, 'check_geolocation_before_submission'], 5, 2);
        add_filter('forminator_custom_form_mail_admin_message', [$this, 'maybe_block_admin_email'], 10, 5);
        add_action('forminator_form_after_save_entry', [$this, 'handle_blocked_entry'], 10, 2);
    }

    /**
     * Show admin notice for incompatible Forminator version.
     */
    public function show_forminator_version_notice(): void
    {
        Form_GeoGuard_Utils::show_form_builder_version_notice('forminator', 'Forminator', self::MIN_FORMINATOR_VERSION, self::RECOMMENDED_FORMINATOR_VERSION);
    }

    public function enqueue_forminator_scripts(): void
    {
        Form_GeoGuard_Utils::enqueue_integration_scripts('forminator', [
            'handle'       => 'form-geoguard-forminator',
            'file'         => 'forminator-integration.js',
            'dependencies' => ['jquery'],
            'object_name'  => 'formGeoGuardForminator',
            'shortcodes'   => ['forminator_form'],
        ]);
    }

    /**
     * Check geolocation before form submission processing
     * This is called early in the submission process via forminator_custom_form_submit_field_data filter.
     *
     * @param array $field_data_array Submitted field data
     * @param int $form_id Form ID
     *
     * @return array Field data array (unmodified to prevent errors)
     */
    public function check_geolocation_before_submission($field_data_array, $form_id)
    {
        if (! $this->is_geolocation_required($field_data_array, $form_id)) {
            return $field_data_array;
        }

        $user_ip    = Form_GeoGuard_Utils::get_user_ip();
        $geo_result = $this->geo_detector->check_ip_allowed($user_ip);

        // Get form title for logging
        $form_title = $this->get_form_title($form_id);

        // Log the form check
        Form_GeoGuard_Utils::log_form_check($user_ip, $geo_result, 'forminator', (string) $form_id, $form_title, 'pre_submission');

        if (! $geo_result['allowed']) {
            // Mark this form as blocked for later hooks
            $this->blocked_forms[$form_id] = [
                'ip'         => $user_ip,
                'country'    => $geo_result['country'],
                'message'    => $geo_result['message'],
                'form_title' => $form_title,
            ];

            // Fire action for developers who want to hook into blocked submissions
            do_action('form_geoguard_forminator_blocked_silently', $user_ip, $geo_result['country'], $field_data_array, $form_id);
        }

        // Always return original data to prevent form errors
        return $field_data_array;
    }

    /**
     * Block admin email notifications for blocked submissions.
     *
     * @param string $message Email message content
     * @param object $custom_form Form object
     * @param array $data Form submission data
     * @param object $entry Entry object
     * @param object $instance Email instance
     *
     * @return string|false Email message or false to block
     */
    public function maybe_block_admin_email($message, $custom_form, $data, $entry, $instance)
    {
        $form_id = $custom_form->id;

        if (isset($this->blocked_forms[$form_id])) {
            // Block the admin email for this blocked submission
            return false;
        }

        return $message;
    }

    /**
     * Handle blocked entries after they're saved to database
     * Delete entries that should be blocked to maintain privacy.
     *
     * @param int $form_id Form ID
     * @param array $response Submission response data
     */
    public function handle_blocked_entry($form_id, $response): void
    {
        if (isset($this->blocked_forms[$form_id])) {
            $blocked_data = $this->blocked_forms[$form_id];

            // Delete the entry if it was successfully saved
            if ($response['success'] && isset($response['entry_id'])) {
                if (class_exists('Forminator_API')) {
                    Forminator_API::delete_entry($response['entry_id']);
                }
            }

            // Fire action after handling
            do_action('form_geoguard_forminator_entry_handled', $response['entry_id'] ?? null, 'blocked', $blocked_data, $response);

            // Clean up tracking
            unset($this->blocked_forms[$form_id]);
        }
    }

    public static function get_usage_instructions()
    {
        return [
            'automatic' => [
                'title'       => __('Automatic Protection (Default)', 'form-geoguard'),
                'description' => __('All Forminator forms are automatically protected by Form GeoGuard. No modifications needed!', 'form-geoguard'),
                'code'        => '<!-- No code needed - automatic protection -->',
            ],
            'disable' => [
                'title'       => __('Disable for Specific Forms', 'form-geoguard'),
                'description' => __('To disable geolocation checking for a specific form, add a hidden field with the name "geoguard_disable" and value "1".', 'form-geoguard'),
                'code'        => 'Add Hidden field: Name="geoguard_disable", Default Value="1"',
            ],
            'manual' => [
                'title'       => __('Manual Control (Advanced)', 'form-geoguard'),
                'description' => __('Add a hidden field with name "geoguard_enable" and value "1" for explicit control.', 'form-geoguard'),
                'code'        => 'Add Hidden field: Name="geoguard_enable", Default Value="1"',
            ],
            'example' => [
                'title'       => __('Example Forminator Configuration', 'form-geoguard'),
                'description' => __('Forminator automatically protects all forms. Use hidden fields for granular control.', 'form-geoguard'),
                'code'        => 'Form Builder > Add Element > Hidden Field
Name: geoguard_disable (to disable)
Default Value: 1
Or: Name: geoguard_enable (to explicitly enable)
Default Value: 1',
            ],
        ];
    }

    public function get_integration_status()
    {
        return Form_GeoGuard_Utils::get_integration_status('forminator', 'forminator/forminator.php', self::MIN_FORMINATOR_VERSION);
    }

    public function get_protected_forms_count()
    {
        if (! $this->is_forminator_active()) {
            return 0;
        }

        if (! class_exists('Forminator_API')) {
            return 0;
        }

        // Get all Forminator forms
        $forms           = Forminator_API::get_forms(null, 1, 999); // Get up to 999 forms
        $protected_count = 0;

        if (! empty($forms)) {
            foreach ($forms as $form) {
                // For Forminator, we'll assume all forms are protected by default
                // since we don't have easy access to form settings here
                ++$protected_count;
            }
        }

        return $protected_count;
    }

    private function is_forminator_active()
    {
        return Form_GeoGuard_Utils::is_form_builder_active('forminator');
    }

    /**
     * Get form title for a given form ID.
     *
     * @param int $form_id Form ID
     *
     * @return string Form title
     */
    private function get_form_title($form_id)
    {
        if (class_exists('Forminator_API')) {
            $form = Forminator_API::get_form($form_id);

            if ($form && isset($form->settings['formName'])) {
                return $form->settings['formName'];
            }
        }

        return 'Forminator Form #' . $form_id;
    }

    /**
     * Check if geolocation is required for this form.
     *
     * @param array $field_data_array Submitted field data
     * @param int $form_id Form ID
     *
     * @return bool True if geolocation check is required
     */
    private function is_geolocation_required($field_data_array, $form_id)
    {
        // Check for disable field in form data
        foreach ($field_data_array as $field) {
            if (isset($field['name'])) {
                if ($field['name'] === 'geoguard_disable' && ! empty($field['value'])) {
                    return false;
                }
            }
        }

        // Check for enable field in form data (explicit enable)
        $has_enable_field = false;

        foreach ($field_data_array as $field) {
            if (isset($field['name'])) {
                if ($field['name'] === 'geoguard_enable' && ! empty($field['value'])) {
                    $has_enable_field = true;
                    break;
                }
            }
        }

        // If there's an explicit enable field, require it
        if ($has_enable_field) {
            return true;
        }

        // By default, enable geolocation for all Forminator forms unless disabled
        return apply_filters('form_geoguard_forminator_always_check', true, $field_data_array, $form_id);
    }
}
