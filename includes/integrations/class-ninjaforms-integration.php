<?php declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

class Form_GeoGuard_NinjaForms_Integration
{
    public const MIN_NF_VERSION         = '3.4.0';
    public const RECOMMENDED_NF_VERSION = '3.6.0';

    private $geo_detector;

    private $blocked_forms = []; // Track forms that should be blocked

    public function __construct()
    {
        if (! Form_GeoGuard_Utils::should_init_integration('ninjaforms', 'ninja-forms/ninja-forms.php', self::MIN_NF_VERSION, 'Ninja Forms', self::RECOMMENDED_NF_VERSION, [$this, 'show_ninjaforms_version_notice'])) {
            return;
        }

        $this->geo_detector = new Form_GeoGuard_Geo_Detector();

        // Silent filtering approach - check before processing but allow form to appear successful
        add_filter('ninja_forms_submit_data', [$this, 'check_geolocation_before_submission'], 1);
        add_filter('ninja_forms_submission_actions', [$this, 'maybe_filter_actions'], 10, 2);
        add_action('ninja_forms_after_submission', [$this, 'log_blocked_submission'], 10, 1);
    }

    /**
     * Show admin notice for incompatible Ninja Forms version.
     */
    public function show_ninjaforms_version_notice(): void
    {
        Form_GeoGuard_Utils::show_form_builder_version_notice('ninjaforms', 'Ninja Forms', self::MIN_NF_VERSION, self::RECOMMENDED_NF_VERSION);
    }

    public function enqueue_ninjaforms_scripts(): void
    {
        Form_GeoGuard_Utils::enqueue_integration_scripts('ninjaforms', [
            'handle'       => 'form-geoguard-ninjaforms',
            'file'         => 'ninjaforms-integration.js',
            'dependencies' => ['jquery'],
            'object_name'  => 'formGeoGuardNF',
            'shortcodes'   => ['ninja_form', 'ninja_forms'],
        ]);
    }

    /**
     * Check geolocation before form submission processing
     * This is called early in the submission process via ninja_forms_submit_data filter.
     *
     * @param array $form_data form data array containing field data, form settings, etc
     *
     * @return array Modified form data with geolocation check result
     */
    public function check_geolocation_before_submission($form_data)
    {
        if (! $this->is_geolocation_required($form_data)) {
            return $form_data;
        }

        $user_ip    = Form_GeoGuard_Utils::get_user_ip();
        $geo_result = $this->geo_detector->check_ip_allowed($user_ip);

        // Get form info for logging - try multiple possible keys
        $form_id = 'unknown';

        if (isset($form_data['id']) && ! empty($form_data['id'])) {
            $form_id = $form_data['id'];
        } elseif (isset($form_data['form_id']) && ! empty($form_data['form_id'])) {
            $form_id = $form_data['form_id'];
        }

        $form_title = $form_data['settings']['title'] ?? 'Ninja Form #' . $form_id;

        // Log the form check
        Form_GeoGuard_Utils::log_form_check($user_ip, $geo_result, 'ninja_forms', $form_id, $form_title, 'pre_submission');

        // Store geolocation result in form data for later use
        $form_data['form_geoguard_blocked'] = ! $geo_result['allowed'];
        $form_data['form_geoguard_data']    = [
            'ip'      => $user_ip,
            'country' => $geo_result['country'],
            'message' => $geo_result['message'],
        ];

        if (! $geo_result['allowed']) {
            // Mark this form as blocked for action filtering (using form_id as key)
            $this->blocked_forms[$form_id] = [
                'ip'      => $user_ip,
                'country' => $geo_result['country'],
                'message' => $geo_result['message'],
                'blocked' => true,
            ];

            // Fire action for developers who want to hook into blocked submissions
            do_action('form_geoguard_ninjaforms_blocked_silently', $user_ip, $geo_result['country'], $form_data);
        }

        return $form_data;
    }

    /**
     * Filter out email and save actions for blocked submissions
     * This allows the form to appear successful while preventing data storage and email sending.
     *
     * @param array $actions Array of actions to be processed
     * @param array $form_data Form data array
     *
     * @return array Filtered actions array
     */
    public function maybe_filter_actions($actions, $form_data)
    {
        // Get form ID to check if this form is blocked
        $form_id = $form_data['form_id'] ?? ($form_data['id'] ?? 'unknown');

        // Check if this form is geo-blocked using our class property
        if (empty($this->blocked_forms[$form_id])) {
            return $actions; // Not blocked, proceed normally
        }

        // Filter out email and save actions for blocked submissions
        $filtered_actions = [];

        foreach ($actions as $action) {
            // Ninja Forms stores action type in settings.type, not directly in action.type
            // Handle both array and object formats
            $action_type = '';

            if (is_array($action) && isset($action['settings']['type'])) {
                $action_type = $action['settings']['type'];
            } elseif (is_object($action) && isset($action->settings->type)) {
                $action_type = $action->settings->type;
            } else {
                // Try to convert object to array and check again
                $action_array = (array) $action;

                if (isset($action_array['settings'])) {
                    $settings_array = (array) $action_array['settings'];

                    if (isset($settings_array['type'])) {
                        $action_type = $settings_array['type'];
                    }
                }
            }

            // Skip email and save actions for blocked submissions
            if (in_array($action_type, ['email', 'save', 'successmessage'])) {
                continue; // Skip this action
            }

            $filtered_actions[] = $action;
        }

        // Add a success message action to maintain the illusion of successful submission
        $filtered_actions[] = [
            'type'     => 'successmessage',
            'settings' => [
                'success_msg' => __('Thank you for your submission.', 'form-geoguard'),
            ],
        ];

        return $filtered_actions;
    }

    /**
     * Log blocked submission after processing is complete.
     *
     * @param array $form_data Complete form data after processing
     */
    public function log_blocked_submission($form_data): void
    {
        if (! empty($form_data['form_geoguard_blocked']) && ! empty($form_data['form_geoguard_data'])) {
            $blocked_data = $form_data['form_geoguard_data'];
            $form_id      = $form_data['form_id'] ?? 'unknown';

            // Fire action after handling
            do_action('form_geoguard_ninjaforms_entry_handled', null, 'blocked', $blocked_data, $form_data);

            // Clean up tracking
            if (isset($this->blocked_forms[$form_id])) {
                unset($this->blocked_forms[$form_id]);
            }
        }
    }

    public static function get_usage_instructions()
    {
        return [
            'automatic' => [
                'title'       => __('Automatic Protection (Default)', 'form-geoguard'),
                'description' => __('All Ninja Forms are automatically protected by Form GeoGuard. No modifications needed!', 'form-geoguard'),
                'code'        => '<!-- No code needed - automatic protection -->',
            ],
            'disable' => [
                'title'       => __('Disable for Specific Forms', 'form-geoguard'),
                'description' => __('To disable geolocation checking for a specific form, add a hidden field with the key "geoguard_disable" and value "1".', 'form-geoguard'),
                'code'        => 'Add hidden field: Key="geoguard_disable", Value="1"',
            ],
            'manual' => [
                'title'       => __('Manual Control (Advanced)', 'form-geoguard'),
                'description' => __('Add a hidden field with key "geoguard_enable" and value "1" for explicit control.', 'form-geoguard'),
                'code'        => 'Add hidden field: Key="geoguard_enable", Value="1"',
            ],
            'example' => [
                'title'       => __('Example Ninja Forms Configuration', 'form-geoguard'),
                'description' => __('Ninja Forms automatically protects all forms. Use hidden fields for granular control.', 'form-geoguard'),
                'code'        => 'Form Builder > Add Field > Hidden Field
Key: geoguard_disable (to disable)
Value: 1
Or: Key: geoguard_enable (to explicitly enable)
Value: 1',
            ],
        ];
    }

    public function get_integration_status()
    {
        return Form_GeoGuard_Utils::get_integration_status('ninjaforms', 'ninja-forms/ninja-forms.php', self::MIN_NF_VERSION);
    }

    public function get_protected_forms_count()
    {
        if (! $this->is_ninjaforms_active()) {
            return 0;
        }

        if (! class_exists('Ninja_Forms')) {
            return 0;
        }

        // Get all Ninja Forms forms
        $forms           = Ninja_Forms()->form()->get_forms();
        $protected_count = 0;

        if (! empty($forms)) {
            foreach ($forms as $form) {
                // For Ninja Forms, we'll assume all forms are protected by default
                // since we don't have easy access to form settings here
                ++$protected_count;
            }
        }

        return $protected_count;
    }

    private function is_ninjaforms_active()
    {
        return Form_GeoGuard_Utils::is_form_builder_active('ninjaforms');
    }

    /**
     * Check if geolocation is required for this form.
     *
     * @param array $form_data Form data array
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

        // By default, enable geolocation for all Ninja Forms unless disabled
        return apply_filters('form_geoguard_ninjaforms_always_check', true, $form_data);
    }
}
