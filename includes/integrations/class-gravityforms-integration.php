<?php

if (! defined('ABSPATH')) {
    exit;
}

class Form_GeoGuard_GravityForms_Integration
{
    public const MIN_GF_VERSION         = '2.4.0';
    public const RECOMMENDED_GF_VERSION = '2.6.0';

    private $geo_detector;

    private $blocked_forms = []; // Track forms that should be blocked

    public function __construct()
    {
        if (! Form_GeoGuard_Utils::should_init_integration('gf', 'gf', self::MIN_GF_VERSION, 'Gravity Forms', self::RECOMMENDED_GF_VERSION, [$this, 'show_gf_version_notice'])) {
            return;
        }

        $this->geo_detector = new Form_GeoGuard_Geo_Detector();

        // Silent filtering approach - check before processing but allow entry creation
        add_action('gform_pre_submission', [$this, 'check_geolocation_before_submission'], 1);
        add_filter('gform_disable_notification', [$this, 'maybe_disable_notifications'], 10, 4);
        add_filter('gform_disable_admin_notification', [$this, 'maybe_disable_admin_notifications'], 10, 3);
        add_filter('gform_disable_user_notification', [$this, 'maybe_disable_user_notifications'], 10, 3);
        add_action('gform_after_submission', [$this, 'handle_blocked_entry'], 10, 2);

        // Add custom field type for manual control (optional)
        add_action('gform_field_standard_settings', [$this, 'add_geoguard_field_settings'], 10, 2);
        add_action('gform_editor_js', [$this, 'add_geoguard_field_js']);
        add_filter('gform_tooltips', [$this, 'add_geoguard_tooltip']);
    }

    /**
     * Add GeoGuard tooltip for Gravity Forms admin.
     *
     * @param array $tooltips Existing tooltips
     *
     * @return array Modified tooltips array
     */
    public function add_geoguard_tooltip($tooltips)
    {
        $tooltips['form_geoguard'] = '<h6>' . __('GeoGuard Protection', 'form-geoguard') . '</h6>' .
            __('Enable geolocation filtering to block form submissions from specific countries based on your Form GeoGuard settings.', 'form-geoguard');

        return $tooltips;
    }

    /**
     * Show admin notice for incompatible Gravity Forms version.
     */
    public function show_gf_version_notice(): void
    {
        Form_GeoGuard_Utils::show_form_builder_version_notice('gf', 'Gravity Forms', self::MIN_GF_VERSION, self::RECOMMENDED_GF_VERSION);
    }

    public function add_geoguard_field_button($field_groups)
    {
        foreach ($field_groups as &$group) {
            if ($group['name'] === 'advanced_fields') {
                $group['fields'][] = [
                    'class'     => 'button',
                    'value'     => __('GeoGuard', 'form-geoguard'),
                    'data-type' => 'geoguard',
                    'onclick'   => "StartAddField('geoguard');",
                ];
                break;
            }
        }

        return $field_groups;
    }

    public function geoguard_field_title($type)
    {
        if ($type === 'geoguard') {
            return __('GeoGuard Location Check', 'form-geoguard');
        }

        return $type;
    }

    public function add_geoguard_field_settings($position, $form_id): void
    {
        if ($position == 25) {
            ?>
            <li class="geoguard_setting field_setting">
                <label for="field_geoguard_enable" class="section_label">
                    <?php _e('GeoGuard Settings', 'form-geoguard'); ?>
                </label>
                <input type="checkbox" id="field_geoguard_enable" onclick="SetFieldProperty('geoguardEnable', this.checked);" />
                <label for="field_geoguard_enable" class="inline">
                    <?php _e('Enable geolocation checking for this field', 'form-geoguard'); ?>
                </label>
                <br/>
                <label for="field_geoguard_message" class="section_label">
                    <?php _e('Custom Block Message', 'form-geoguard'); ?>
                </label>
                <textarea id="field_geoguard_message" class="fieldwidth-3" onkeyup="SetFieldProperty('geoguardMessage', this.value);" placeholder="<?php _e('Leave empty to use default message', 'form-geoguard'); ?>"></textarea>
            </li>
            <?php
        }
    }

    public function add_geoguard_field_js(): void
    {
        ?>
        <script type="text/javascript">
            // Add GeoGuard field to appropriate field types
            fieldSettings.geoguard = '.label_setting, .description_setting, .css_class_setting, .visibility_setting, .geoguard_setting';

            // Bind settings to the field
            jQuery(document).bind('gform_load_field_settings', function(event, field, form) {
                if (field.type === 'geoguard') {
                    jQuery('#field_geoguard_enable').prop('checked', field.geoguardEnable == true);
                    jQuery('#field_geoguard_message').val(field.geoguardMessage || '');
                }
            });
        </script>
        <?php
    }

    public function render_geoguard_field($input, $field, $value, $lead_id, $form_id)
    {
        if ($field->type !== 'geoguard') {
            return $input;
        }

        $id        = $field->id;
        $field_id  = 'input_' . $form_id . '_' . $id;
        $tabindex  = GFCommon::get_tabindex();
        $css_class = 'form-geoguard-field gfield_geoguard';

        if (! empty($field->cssClass)) {
            $css_class .= ' ' . $field->cssClass;
        }

        $input = sprintf(
            '<input type="hidden" id="%s" name="input_%s" class="%s" value="" %s />',
            $field_id,
            $id,
            $css_class,
            $tabindex
        );

        // Add status display element
        $input .= sprintf(
            '<div class="form-geoguard-status" id="geoguard_status_%s_%s" style="margin-top: 10px;"></div>',
            $form_id,
            $id
        );

        return $input;
    }

    public function add_form_settings($settings, $form)
    {
        $settings['Form Options']['form_geoguard_enable'] = '
            <tr>
                <th><label for="form_geoguard_enable">' . __('GeoGuard Protection', 'form-geoguard') . '</label></th>
                <td>
                    <input type="checkbox" id="form_geoguard_enable" name="form_geoguard_enable" value="1" ' .
                    checked(rgar($form, 'form_geoguard_enable'), 1, false) . ' />
                    <label for="form_geoguard_enable">' . __('Enable geolocation filtering for this form', 'form-geoguard') . '</label>
                </td>
            </tr>';

        $settings['Form Options']['form_geoguard_message'] = '
            <tr>
                <th><label for="form_geoguard_message">' . __('Block Message', 'form-geoguard') . '</label></th>
                <td>
                    <textarea id="form_geoguard_message" name="form_geoguard_message" class="fieldwidth-3">' .
                    esc_textarea(rgar($form, 'form_geoguard_message', '')) . '</textarea>
                    <br/><span class="description">' . __('Custom message for blocked users. Leave empty to use global setting.', 'form-geoguard') . '</span>
                </td>
            </tr>';

        return $settings;
    }

    public function save_form_settings($form)
    {
        $form['form_geoguard_enable']  = rgpost('form_geoguard_enable') ? 1 : 0;
        $form['form_geoguard_message'] = rgpost('form_geoguard_message');

        return $form;
    }

    public function add_geoguard_form_attributes($form_tag, $form)
    {
        if ($this->is_geolocation_required($form)) {
            $form_tag = str_replace('<form', '<form class="form-geoguard-enabled gform-geoguard"', $form_tag);
        }

        return $form_tag;
    }

    public function enqueue_gf_scripts(): void
    {
        Form_GeoGuard_Utils::enqueue_integration_scripts('gf', [
            'handle'       => 'form-geoguard-gravityforms',
            'file'         => 'gravityforms-integration.js',
            'dependencies' => ['jquery', 'gform_gravityforms'],
            'object_name'  => 'formGeoGuardGF',
            'shortcodes'   => ['gravityform', 'gravityforms'],
        ]);
    }

    public function validate_geolocation($validation_result)
    {
        $form = $validation_result['form'];

        if (! $this->is_geolocation_required($form)) {
            return $validation_result;
        }

        $user_ip    = Form_GeoGuard_Utils::get_user_ip();
        $geo_result = $this->geo_detector->check_ip_allowed($user_ip);

        if (! $geo_result['allowed']) {
            $validation_result['is_valid'] = false;

            // Find the geoguard field or create a form-level error
            $geoguard_field = $this->find_geoguard_field($form);

            if ($geoguard_field) {
                $geoguard_field->failed_validation  = true;
                $geoguard_field->validation_message = $this->get_block_message($form, $geo_result['message']);
            } else {
                // Add form-level error
                $validation_result['form']['validation_message'] = $this->get_block_message($form, $geo_result['message']);
            }

            do_action('form_geoguard_gf_blocked', $user_ip, $geo_result['country'], $form);
        }

        return $validation_result;
    }

    /**
     * Check geolocation before form submission processing
     * This is called after validation but before notifications/database storage.
     *
     * @param array $form The form object
     */
    public function check_geolocation_before_submission($form): void
    {
        if (! $this->is_geolocation_required($form)) {
            return;
        }

        $user_ip    = Form_GeoGuard_Utils::get_user_ip();
        $geo_result = $this->geo_detector->check_ip_allowed($user_ip);

        // Get form info for logging
        $form_id    = $form['id'];
        $form_title = $form['title'] ?? 'Gravity Form #' . $form_id;

        // Log the form check
        Form_GeoGuard_Utils::log_form_check($user_ip, $geo_result, 'gravity_forms', $form_id, $form_title, 'pre_submission', ['entry_action' => get_option('form_geoguard_gf_entry_action', 'spam')]);

        if (! $geo_result['allowed']) {
            // Mark this form as blocked for notification filtering
            $this->blocked_forms[$form_id] = [
                'ip'      => $user_ip,
                'country' => $geo_result['country'],
                'message' => $geo_result['message'],
            ];

            // Fire action for developers who want to hook into blocked submissions
            do_action('form_geoguard_gf_blocked_silently', $user_ip, $geo_result['country'], $form);
        }
    }

    /**
     * Disable all notifications for blocked forms.
     *
     * @param bool $is_disabled Current disabled status
     * @param array $notification Notification object
     * @param array $form Form object
     * @param array $entry Entry object
     *
     * @return bool True to disable notification
     */
    public function maybe_disable_notifications($is_disabled, $notification, $form, $entry)
    {
        $form_id = $form['id'];

        if (isset($this->blocked_forms[$form_id])) {
            return true; // Disable all notifications for blocked forms
        }

        return $is_disabled;
    }

    /**
     * Disable admin notifications for blocked forms.
     *
     * @param bool $is_disabled Current disabled status
     * @param array $form Form object
     * @param array $entry Entry object
     *
     * @return bool True to disable notification
     */
    public function maybe_disable_admin_notifications($is_disabled, $form, $entry)
    {
        $form_id = $form['id'];

        if (isset($this->blocked_forms[$form_id])) {
            return true;
        }

        return $is_disabled;
    }

    /**
     * Disable user notifications for blocked forms.
     *
     * @param bool $is_disabled Current disabled status
     * @param array $form Form object
     * @param array $entry Entry object
     *
     * @return bool True to disable notification
     */
    public function maybe_disable_user_notifications($is_disabled, $form, $entry)
    {
        $form_id = $form['id'];

        if (isset($this->blocked_forms[$form_id])) {
            return true;
        }

        return $is_disabled;
    }

    /**
     * Handle blocked entry according to user configuration
     * Called after submission is complete to handle the entry.
     *
     * @param array $entry Entry object
     * @param array $form Form object
     */
    public function handle_blocked_entry($entry, $form): void
    {
        $form_id = $form['id'];

        if (isset($this->blocked_forms[$form_id])) {
            $blocked_data = $this->blocked_forms[$form_id];

            // Get the entry handling option from plugin settings
            $entry_action = get_option('form_geoguard_gf_entry_action', 'spam');

            switch ($entry_action) {
                case 'discard':
                    // Delete the entry completely
                    if (class_exists('GFAPI')) {
                        GFAPI::delete_entry($entry['id']);
                    }
                    break;

                case 'spam':
                    // Mark entry as spam (default)
                    if (class_exists('GFAPI')) {
                        GFAPI::update_entry_property($entry['id'], 'status', 'spam');
                    }
                    break;

                case 'trash':
                    // Move entry to trash
                    if (class_exists('GFAPI')) {
                        GFAPI::update_entry_property($entry['id'], 'status', 'trash');
                    }
                    break;
            }

            // Clean up tracking
            unset($this->blocked_forms[$form_id]);

            // Fire action after handling
            do_action('form_geoguard_gf_entry_handled', $entry['id'], $entry_action, $blocked_data, $form);
        }
    }

    public static function get_usage_instructions()
    {
        return [
            'form_setting' => [
                'title'       => __('Form-Level Protection (Recommended)', 'form-geoguard'),
                'description' => __('Enable GeoGuard protection in the form settings under "Form Options" to automatically protect the entire form.', 'form-geoguard'),
                'steps'       => [
                    __('Edit your Gravity Form', 'form-geoguard'),
                    __('Go to Form Settings', 'form-geoguard'),
                    __('Check "Enable geolocation filtering for this form"', 'form-geoguard'),
                    __('Optionally add a custom block message', 'form-geoguard'),
                    __('Save the form', 'form-geoguard'),
                ],
            ],
            'field_method' => [
                'title'       => __('Field-Based Protection', 'form-geoguard'),
                'description' => __('Add a GeoGuard field to your form for more granular control.', 'form-geoguard'),
                'steps'       => [
                    __('Edit your Gravity Form', 'form-geoguard'),
                    __('Click "Add Field" and select "GeoGuard" from Advanced Fields', 'form-geoguard'),
                    __('Configure the field settings as needed', 'form-geoguard'),
                    __('Save the form', 'form-geoguard'),
                ],
            ],
            'global_setting' => [
                'title'       => __('Global Protection', 'form-geoguard'),
                'description' => __('Enable automatic protection for all Gravity Forms through the plugin settings.', 'form-geoguard'),
                'steps'       => [
                    __('Go to Form GeoGuard settings', 'form-geoguard'),
                    __('Enable "Always check geolocation for Gravity Forms"', 'form-geoguard'),
                    __('All Gravity Forms will be automatically protected', 'form-geoguard'),
                ],
            ],
        ];
    }

    public function get_integration_status()
    {
        return Form_GeoGuard_Utils::get_integration_status('gf', 'gf', self::MIN_GF_VERSION);
    }

    public function get_protected_forms_count()
    {
        if (! $this->is_gf_active()) {
            return 0;
        }

        if (! class_exists('GFAPI')) {
            return 0;
        }

        $forms           = GFAPI::get_forms();
        $protected_count = 0;

        foreach ($forms as $form) {
            if ($this->is_geolocation_required($form)) {
                ++$protected_count;
            }
        }

        return $protected_count;
    }

    private function is_gf_active()
    {
        return Form_GeoGuard_Utils::is_form_builder_active('gf');
    }

    /**
     * Check if geolocation is required for this form.
     *
     * @param array $form Form object
     *
     * @return bool True if geolocation check is required
     */
    private function is_geolocation_required($form)
    {
        // Check if geolocation is explicitly disabled in form settings
        if (isset($form['formGeoGuardDisabled']) && $form['formGeoGuardDisabled']) {
            return false;
        }

        // Check for disable field in form fields
        if (isset($form['fields'])) {
            foreach ($form['fields'] as $field) {
                if (isset($field->geoguardDisable) && $field->geoguardDisable) {
                    return false;
                }
            }
        }

        // Check for enable field in form fields (explicit enable)
        $has_enable_field = false;

        if (isset($form['fields'])) {
            foreach ($form['fields'] as $field) {
                if (isset($field->geoguardEnable) && $field->geoguardEnable) {
                    $has_enable_field = true;
                    break;
                }
            }
        }

        // If there's an explicit enable field, require it
        if ($has_enable_field) {
            return true;
        }

        // By default, enable geolocation for all GF forms unless disabled
        return apply_filters('form_geoguard_gf_always_check', true, $form);
    }

    private function find_geoguard_field($form)
    {
        foreach ($form['fields'] as $field) {
            if ($field->type === 'geoguard') {
                return $field;
            }
        }

        return null;
    }

    private function get_block_message($form, $default_message)
    {
        // Check form-specific message
        if (! empty($form['form_geoguard_message'])) {
            return $form['form_geoguard_message'];
        }

        // Check field-specific message
        $geoguard_field = $this->find_geoguard_field($form);

        if ($geoguard_field && ! empty($geoguard_field->geoguardMessage)) {
            return $geoguard_field->geoguardMessage;
        }

        // Return default message
        return $default_message;
    }
}
