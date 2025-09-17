<?php declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

class Form_GeoGuard_Email_Filter
{
    public function __construct()
    {
        // Hook into form processing early to filter emails
        add_action('init', [$this, 'init_email_filtering'], 1);
    }

    public function init_email_filtering(): void
    {
        // Email filtering is disabled for silent filtering approach
        // The check_email_blocked() method remains available for potential future use
        // but no validation hooks are set up to avoid showing error messages to users
        return;
    }

    /**
     * Check if email should be blocked based on regex patterns.
     *
     * @param string $email Email address to check
     *
     * @return array Result with blocked status and matched pattern
     */
    public function check_email_blocked($email)
    {
        if (empty($email) || ! is_email($email)) {
            return [
                'blocked'         => false,
                'reason'          => 'Invalid email format',
                'matched_pattern' => null,
            ];
        }

        $blocked_patterns = get_option('form_geoguard_blocked_email_patterns', []);

        if (empty($blocked_patterns)) {
            return [
                'blocked'         => false,
                'reason'          => 'No patterns configured',
                'matched_pattern' => null,
            ];
        }

        foreach ($blocked_patterns as $pattern) {
            if (empty($pattern)) {
                continue;
            }

            // Ensure pattern is safe and valid
            $pattern = $this->sanitize_regex_pattern($pattern);

            if (! $pattern) {
                continue;
            }

            // Check if email matches the pattern
            if (preg_match($pattern, $email)) {
                do_action('form_geoguard_email_blocked', $email, $pattern);

                return [
                    'blocked'         => true,
                    'reason'          => 'Email matches blocked pattern',
                    'matched_pattern' => $pattern,
                    'email'           => $email,
                ];
            }
        }

        return [
            'blocked'         => false,
            'reason'          => 'Email allowed',
            'matched_pattern' => null,
        ];
    }

    /**
     * Contact Form 7 email filtering.
     *
     * @param mixed $result
     * @param mixed $tags
     */
    public function filter_cf7_email($result, $tags)
    {
        if (! $result->is_valid()) {
            return $result; // Already has errors
        }

        $submission  = WPCF7_Submission::get_instance();
        $posted_data = $submission->get_posted_data();

        // Find email fields
        $email_fields = [];

        foreach ($tags as $tag) {
            if ($tag->basetype == 'email') {
                $email_fields[] = $tag->name;
            }
        }

        // Check each email field
        foreach ($email_fields as $field_name) {
            if (isset($posted_data[$field_name])) {
                $email        = $posted_data[$field_name];
                $check_result = $this->check_email_blocked($email);

                if ($check_result['blocked']) {
                    $result->invalidate($field_name, $this->get_block_message());
                    break;
                }
            }
        }

        return $result;
    }

    /**
     * Gravity Forms email filtering.
     *
     * @param mixed $validation_result
     */
    public function filter_gravity_forms_email($validation_result)
    {
        $form = $validation_result['form'];

        foreach ($form['fields'] as $field) {
            if ($field->type == 'email') {
                $value = rgpost('input_' . $field->id);

                if (! empty($value)) {
                    $check_result = $this->check_email_blocked($value);

                    if ($check_result['blocked']) {
                        $field->failed_validation      = true;
                        $field->validation_message     = $this->get_block_message();
                        $validation_result['is_valid'] = false;
                        break;
                    }
                }
            }
        }

        return $validation_result;
    }

    /**
     * WPForms email filtering.
     *
     * @param mixed $fields
     * @param mixed $entry
     * @param mixed $form_data
     */
    public function filter_wpforms_email($fields, $entry, $form_data): void
    {
        foreach ($fields as $field_id => $field) {
            if (isset($field['type']) && $field['type'] === 'email') {
                $email = $field['value'];

                if (! empty($email)) {
                    $check_result = $this->check_email_blocked($email);

                    if ($check_result['blocked']) {
                        wpforms()->process->errors[$form_data['id']][$field_id] = $this->get_block_message();
                        break;
                    }
                }
            }
        }
    }

    /**
     * Ninja Forms email filtering.
     *
     * @param mixed $form_data
     */
    public function filter_ninja_forms_email($form_data): void
    {
        if (! isset($form_data['fields']) || ! is_array($form_data['fields'])) {
            return;
        }

        foreach ($form_data['fields'] as $field) {
            if (isset($field['type']) && $field['type'] === 'email') {
                $email = $field['value'] ?? '';

                if (! empty($email)) {
                    $check_result = $this->check_email_blocked($email);

                    if ($check_result['blocked']) {
                        // Stop submission processing
                        wp_die($this->get_block_message());
                    }
                }
            }
        }
    }

    /**
     * Forminator email filtering.
     *
     * @param mixed $errors
     * @param mixed $form_id
     * @param mixed $field_data_array
     */
    public function filter_forminator_email($errors, $form_id, $field_data_array)
    {
        foreach ($field_data_array as $field_data) {
            if (isset($field_data['field_type']) && $field_data['field_type'] === 'email') {
                $email = $field_data['value'] ?? '';

                if (! empty($email)) {
                    $check_result = $this->check_email_blocked($email);

                    if ($check_result['blocked']) {
                        $field_id          = $field_data['name'] ?? 'email';
                        $errors[$field_id] = $this->get_block_message();
                        break;
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * Get email filtering statistics.
     *
     * @return array Statistics about email filtering
     */
    public function get_filtering_stats()
    {
        $patterns = get_option('form_geoguard_blocked_email_patterns', []);
        $patterns = array_filter($patterns); // Remove empty patterns

        return [
            'total_patterns' => count($patterns),
            'enabled'        => get_option('form_geoguard_enable_email_filtering', false),
            'patterns'       => $patterns,
        ];
    }

    /**
     * Validate email patterns for admin interface.
     *
     * @param array $patterns Array of regex patterns
     *
     * @return array Validation results
     */
    public function validate_patterns($patterns)
    {
        $results     = [];
        $valid_count = 0;

        foreach ($patterns as $index => $pattern) {
            if (empty($pattern)) {
                $results[$index] = [
                    'valid'   => false,
                    'message' => __('Pattern is empty', 'form-geoguard'),
                ];
                continue;
            }

            $sanitized = $this->sanitize_regex_pattern($pattern);

            if ($sanitized) {
                $results[$index] = [
                    'valid'     => true,
                    'sanitized' => $sanitized,
                    'message'   => __('Pattern is valid', 'form-geoguard'),
                ];
                ++$valid_count;
            } else {
                $results[$index] = [
                    'valid'   => false,
                    'message' => __('Invalid regex pattern', 'form-geoguard'),
                ];
            }
        }

        return [
            'patterns'    => $results,
            'valid_count' => $valid_count,
            'total_count' => count($patterns),
        ];
    }

    /**
     * Setup email filtering hooks for enabled form builders.
     */
    private function setup_integration_hooks(): void
    {
        // Contact Form 7
        if (get_option('form_geoguard_enable_cf7', false)) {
            add_filter('wpcf7_validate', [$this, 'filter_cf7_email'], 10, 2);
        }

        // Gravity Forms
        if (get_option('form_geoguard_enable_gf', false) && class_exists('GFForms')) {
            add_filter('gform_validation', [$this, 'filter_gravity_forms_email'], 10, 1);
        }

        // WPForms
        if (get_option('form_geoguard_enable_wpforms', false)) {
            add_action('wpforms_process_before', [$this, 'filter_wpforms_email'], 10, 3);
        }

        // Ninja Forms
        if (get_option('form_geoguard_enable_ninjaforms', false)) {
            add_action('ninja_forms_before_save_submission', [$this, 'filter_ninja_forms_email'], 10, 1);
        }

        // Forminator
        if (get_option('form_geoguard_enable_forminator', false)) {
            add_filter('forminator_custom_form_submit_errors', [$this, 'filter_forminator_email'], 10, 3);
        }
    }

    /**
     * Sanitize and validate regex pattern.
     *
     * @param string $pattern Raw regex pattern
     *
     * @return string|false Sanitized pattern or false if invalid
     */
    private function sanitize_regex_pattern($pattern)
    {
        // Remove leading/trailing whitespace
        $pattern = trim($pattern);

        if (empty($pattern)) {
            return false;
        }

        // If pattern doesn't have delimiters, add them
        if (! preg_match('/^[\/\#\~\|\!].*[\/\#\~\|\!][imsxADSUXJu]*$/', $pattern)) {
            // Escape special regex characters in the pattern for safety
            $escaped_pattern = preg_quote($pattern, '/');
            $pattern         = '/^' . $escaped_pattern . '$/i';
        }

        // Test if pattern is valid
        $test_result = @preg_match($pattern, 'test@example.com');

        if ($test_result === false) {
            $this->log('Form GeoGuard: Invalid email regex pattern: ' . $pattern);

            return false;
        }

        return $pattern;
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

}
