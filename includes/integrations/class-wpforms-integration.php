<?php declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

class Form_GeoGuard_WPForms_Integration
{
    public const MIN_WPFORMS_VERSION         = '1.6.0';
    public const RECOMMENDED_WPFORMS_VERSION = '1.8.0';

    private $geo_detector;

    private $blocked_forms = []; // Track forms that should be blocked

    public function __construct()
    {
        if (! Form_GeoGuard_Utils::should_init_integration('wpforms', 'wpforms', self::MIN_WPFORMS_VERSION, 'WPForms', self::RECOMMENDED_WPFORMS_VERSION, [$this, 'show_wpforms_version_notice'])) {
            return;
        }

        $this->geo_detector = new Form_GeoGuard_Geo_Detector();

        // Silent filtering approach - check before processing but allow entry creation
        add_action('wpforms_process_before', [$this, 'check_geolocation_before_submission'], 1, 2);
        add_filter('wpforms_process_filter', [$this, 'maybe_block_submission'], 10, 3);
        add_action('wpforms_process_complete', [$this, 'handle_blocked_entry'], 10, 4);

        // Block email notifications for filtered submissions
        add_filter('wpforms_disable_all_emails', [$this, 'maybe_disable_all_emails'], 10, 2);
        add_filter('wpforms_entry_email_data', [$this, 'maybe_block_entry_email_data'], 10, 3);
    }

    /**
     * Show admin notice for incompatible WPForms version.
     */
    public function show_wpforms_version_notice(): void
    {
        Form_GeoGuard_Utils::show_form_builder_version_notice('wpforms', 'WPForms', self::MIN_WPFORMS_VERSION, self::RECOMMENDED_WPFORMS_VERSION);
    }

    public function enqueue_wpforms_scripts(): void
    {
        Form_GeoGuard_Utils::enqueue_integration_scripts('wpforms', [
            'handle'       => 'form-geoguard-wpforms',
            'file'         => 'wpforms-integration.js',
            'dependencies' => ['jquery', 'wpforms-builder'],
            'object_name'  => 'formGeoGuardWPForms',
            'shortcodes'   => ['wpforms'],
        ]);
    }

    /**
     * Check geolocation before form submission processing
     * This is called before WPForms processes the submission.
     *
     * @param array $fields Form fields data
     * @param array $entry Form entry data
     * @param array $form_data Form configuration data
     */
    public function check_geolocation_before_submission($fields, $entry, $form_data = null): void
    {
        // Handle different parameter structures from WPForms
        if ($form_data === null) {
            // If only 2 parameters are passed, $entry might contain form data
            $form_data = $entry;
            $entry     = null;
        }

        if (! $form_data || ! $this->is_geolocation_required($form_data)) {
            return;
        }

        $user_ip    = Form_GeoGuard_Utils::get_user_ip();
        $geo_result = $this->geo_detector->check_ip_allowed($user_ip);

        // Get form info for logging
        $form_id    = $form_data['id'] ?? 'unknown';
        $form_title = $form_data['settings']['form_title'] ?? 'WPForms #' . $form_id;

        // Log the form check
        Form_GeoGuard_Utils::log_form_check($user_ip, $geo_result, 'wpforms', $form_id, $form_title, 'pre_submission');

        if (! $geo_result['allowed']) {
            // Mark this form as blocked for notification filtering
            $this->blocked_forms[$form_id] = [
                'ip'       => $user_ip,
                'country'  => $geo_result['country'],
                'message'  => $geo_result['message'],
                'entry_id' => null, // Will be set later if entry is created
            ];

            // Fire action for developers who want to hook into blocked submissions
            do_action('form_geoguard_wpforms_blocked_silently', $user_ip, $geo_result['country'], $form_data);
        }
    }

    /**
     * Maybe block form submission processing
     * This allows the form to appear successful but prevents actual processing.
     *
     * @param array $fields Form fields data
     * @param array $entry Form entry data
     * @param array $form_data Form configuration data
     *
     * @return array Modified fields (potentially empty for blocked submissions)
     */
    public function maybe_block_submission($fields, $entry, $form_data)
    {
        $form_id = $form_data['id'];

        if (isset($this->blocked_forms[$form_id])) {
            // For WPForms, we'll let the entry be created but handle it in the complete hook
            // This maintains the appearance of a successful submission to the user
            return $fields;
        }

        return $fields;
    }

    /**
     * Handle blocked entry according to configuration
     * Called after submission is complete to handle the entry.
     *
     * @param array $fields Form fields data
     * @param array $entry Form entry data
     * @param array $form_data Form configuration data
     * @param int $entry_id Created entry ID
     */
    public function handle_blocked_entry($fields, $entry, $form_data, $entry_id): void
    {
        $form_id = $form_data['id'];

        if (isset($this->blocked_forms[$form_id])) {
            $blocked_data             = $this->blocked_forms[$form_id];
            $blocked_data['entry_id'] = $entry_id;

            // For WPForms, we'll delete the entry to maintain privacy
            // Unlike Gravity Forms, WPForms doesn't have built-in spam/trash status
            if (function_exists('wpforms') && $entry_id) {
                wpforms()->entry->delete($entry_id);
            }

            // Clean up tracking
            unset($this->blocked_forms[$form_id]);

            // Fire action after handling
            do_action('form_geoguard_wpforms_entry_handled', $entry_id, 'deleted', $blocked_data, $form_data);
        }
    }

    /**
     * Disable all emails for blocked forms.
     *
     * @param bool $disable_all_emails Current disable status
     * @param object|null $notifications_object Notifications object (optional)
     *
     * @return bool True to disable all emails for blocked forms
     */
    public function maybe_disable_all_emails($disable_all_emails, $notifications_object = null)
    {
        // Extract form ID from notifications object if available
        $form_id = null;

        if (is_object($notifications_object)) {
            // Use form_data property directly since it's publicly available
            if (isset($notifications_object->form_data['id'])) {
                $form_id = $notifications_object->form_data['id'];
            }
        } elseif (is_array($notifications_object) && isset($notifications_object['id'])) {
            $form_id = $notifications_object['id'];
        }

        if ($form_id && isset($this->blocked_forms[$form_id])) {
            return true; // Disable all emails for blocked forms
        }

        return $disable_all_emails;
    }

    /**
     * Block entry email data for blocked forms.
     *
     * @param array $email_data Entry data for emails
     * @param array $fields Form fields data
     * @param array $form_data Form configuration data
     *
     * @return array Empty array for blocked forms to prevent email content
     */
    public function maybe_block_entry_email_data($email_data, $fields, $form_data)
    {
        $form_id = $form_data['id'] ?? null;

        if ($form_id && isset($this->blocked_forms[$form_id])) {
            return []; // Return empty data to prevent email content
        }

        return $email_data;
    }

    public static function get_usage_instructions()
    {
        return [
            'automatic' => [
                'title'       => __('Automatic Protection (Default)', 'form-geoguard'),
                'description' => __('All WPForms forms are automatically protected by Form GeoGuard. No modifications needed!', 'form-geoguard'),
                'code'        => '<!-- No code needed - automatic protection -->',
            ],
            'disable' => [
                'title'       => __('Disable for Specific Forms', 'form-geoguard'),
                'description' => __('To disable geolocation checking for a specific form, add a custom field with CSS class "geoguard-disable".', 'form-geoguard'),
                'code'        => 'Add field with CSS class: geoguard-disable',
            ],
            'manual' => [
                'title'       => __('Manual Control (Advanced)', 'form-geoguard'),
                'description' => __('Add a custom field with CSS class "geoguard-enable" for explicit control.', 'form-geoguard'),
                'code'        => 'Add field with CSS class: geoguard-enable',
            ],
            'example' => [
                'title'       => __('Example WPForms Configuration', 'form-geoguard'),
                'description' => __('WPForms automatically protects all forms. Use field CSS classes for granular control.', 'form-geoguard'),
                'code'        => 'Form Builder > Field Options > Advanced > CSS Classes
Add: geoguard-disable (to disable)
Or: geoguard-enable (to explicitly enable)',
            ],
        ];
    }

    public function get_integration_status()
    {
        return Form_GeoGuard_Utils::get_integration_status('wpforms', 'wpforms', self::MIN_WPFORMS_VERSION);
    }

    public function get_protected_forms_count()
    {
        if (! $this->is_wpforms_active()) {
            return 0;
        }

        if (! function_exists('wpforms')) {
            return 0;
        }

        // Get all WPForms forms
        $forms           = wpforms()->form->get();
        $protected_count = 0;

        if (! empty($forms)) {
            foreach ($forms as $form) {
                $form_data = wpforms_decode($form->post_content);

                if ($this->is_geolocation_required($form_data)) {
                    ++$protected_count;
                }
            }
        }

        return $protected_count;
    }

    private function is_wpforms_active()
    {
        return Form_GeoGuard_Utils::is_form_builder_active('wpforms');
    }

    /**
     * Check if geolocation is required for this form.
     *
     * @param array $form_data Form configuration data
     *
     * @return bool True if geolocation check is required
     */
    private function is_geolocation_required($form_data)
    {
        // Check if geolocation is explicitly disabled in form settings
        if (isset($form_data['settings']['form_geoguard_disabled']) && $form_data['settings']['form_geoguard_disabled']) {
            return false;
        }

        // Check for disable field in form fields
        if (isset($form_data['fields'])) {
            foreach ($form_data['fields'] as $field) {
                if (isset($field['geoguard_disable']) && $field['geoguard_disable']) {
                    return false;
                }
            }
        }

        // Check for enable field in form fields (explicit enable)
        $has_enable_field = false;

        if (isset($form_data['fields'])) {
            foreach ($form_data['fields'] as $field) {
                if (isset($field['geoguard_enable']) && $field['geoguard_enable']) {
                    $has_enable_field = true;
                    break;
                }
            }
        }

        // If there's an explicit enable field, require it
        if ($has_enable_field) {
            return true;
        }

        // By default, enable geolocation for all WPForms unless disabled
        return apply_filters('form_geoguard_wpforms_always_check', true, $form_data);
    }
}
