<?php declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

class Form_GeoGuard_CF7_Integration
{
    public const MIN_CF7_VERSION         = '5.0.0';
    public const RECOMMENDED_CF7_VERSION = '5.4.0';

    private $geo_detector;

    private $blocked_forms = []; // Track forms that should be blocked

    public function __construct()
    {
        if (! Form_GeoGuard_Utils::should_init_integration('cf7', 'cf7', self::MIN_CF7_VERSION, 'Contact Form 7', self::RECOMMENDED_CF7_VERSION, [$this, 'show_cf7_version_notice'])) {
            return;
        }

        $this->geo_detector = new Form_GeoGuard_Geo_Detector();

        add_action('wpcf7_init', [$this, 'add_form_tags']);
        // Removed frontend scripts and validation for silent filtering
        // add_action('wp_enqueue_scripts', array($this, 'enqueue_cf7_scripts'));
        // add_filter('wpcf7_validate', array($this, 'validate_geolocation'), 10, 2);

        // Use multiple hooks to ensure email blocking works completely
        add_action('wpcf7_before_send_mail', [$this, 'check_geolocation_before_send'], 1); // High priority
        add_filter('wpcf7_skip_mail', [$this, 'maybe_skip_mail'], 10, 2);
        add_filter('wpcf7_mail_components', [$this, 'maybe_block_mail_components'], 1, 3);

        // Removed form class addition to prevent frontend checking
        // add_filter('wpcf7_form_class_attr', array($this, 'add_geoguard_class'), 10, 2);
    }

    /**
     * Show admin notice for incompatible Contact Form 7 version.
     */
    public function show_cf7_version_notice(): void
    {
        Form_GeoGuard_Utils::show_form_builder_version_notice('cf7', 'Contact Form 7', self::MIN_CF7_VERSION, self::RECOMMENDED_CF7_VERSION);
    }

    public function add_form_tags(): void
    {
        if (function_exists('wpcf7_add_form_tag')) {
            wpcf7_add_form_tag('geoguard', [$this, 'render_geoguard_tag'], ['name-attr' => true]);
            wpcf7_add_form_tag('geoguard-disable', [$this, 'render_geoguard_disable_tag'], ['name-attr' => false]);
        }
    }

    public function render_geoguard_tag($tag)
    {
        if (empty($tag->name)) {
            return '';
        }

        $atts = [];

        $atts['type']     = 'hidden';
        $atts['name']     = $tag->name;
        $atts['class']    = 'form-geoguard-field';
        $atts['id']       = $tag->get_id_option();
        $atts['tabindex'] = $tag->get_option('tabindex', 'signed_int', true);

        if ($tag->has_option('readonly')) {
            $atts['readonly'] = 'readonly';
        }

        $atts = wpcf7_format_atts($atts);

        return sprintf('<input %s />', $atts);
    }

    public function render_geoguard_disable_tag($tag)
    {
        // This tag doesn't render anything - it's just a marker to disable geolocation for this form
        return '<!-- Form GeoGuard disabled for this form -->';
    }

    public function enqueue_cf7_scripts(): void
    {
        Form_GeoGuard_Utils::enqueue_integration_scripts('cf7', [
            'handle'       => 'form-geoguard-cf7',
            'file'         => 'cf7-integration.js',
            'dependencies' => ['jquery', 'contact-form-7'],
            'object_name'  => 'formGeoGuardCF7',
            'shortcodes'   => ['contact-form-7'],
        ]);
    }

    public function validate_geolocation($result, $tags)
    {
        // Debug logging
        error_log('Form GeoGuard: CF7 validate_geolocation called');

        if (! $this->is_geolocation_required($tags)) {
            error_log('Form GeoGuard: CF7 geolocation not required for this form');

            return $result;
        }

        error_log('Form GeoGuard: CF7 geolocation check starting');

        $user_ip    = Form_GeoGuard_Utils::get_user_ip();
        $geo_result = $this->geo_detector->check_ip_allowed($user_ip);

        error_log('Form GeoGuard: CF7 IP check result - IP: ' . $user_ip . ', Allowed: ' . ($geo_result['allowed'] ? 'YES' : 'NO'));

        // Get form context for logging
        $contact_form = wpcf7_get_current_contact_form();
        $form_id      = $contact_form ? $contact_form->id() : null;
        $form_title   = $contact_form ? $contact_form->title() : 'Unknown CF7 Form';

        // Log the form check
        Form_GeoGuard_Utils::log_form_check($user_ip, $geo_result, 'contact_form_7', $form_id, $form_title, 'validation');

        if (! $geo_result['allowed']) {
            error_log('Form GeoGuard: CF7 blocking form submission');
            $result->invalidate(
                $this->get_geoguard_field_name($tags),
                $geo_result['message']
            );

            do_action('form_geoguard_cf7_blocked', $user_ip, $geo_result['country'], $tags);
        }

        return $result;
    }

    public function check_geolocation_before_send($contact_form): void
    {
        $user_ip    = Form_GeoGuard_Utils::get_user_ip();
        $geo_result = $this->geo_detector->check_ip_allowed($user_ip);

        // Always log form checks regardless of whether blocking is enabled
        $form_id    = $contact_form->id();
        $form_title = $contact_form->title();

        Form_GeoGuard_Utils::log_form_check($user_ip, $geo_result, 'contact_form_7', $form_id, $form_title, 'silent_filter');

        $tags = $contact_form->scan_form_tags();

        // Only apply geolocation blocking if required for this form
        if (! $this->is_geolocation_required($tags)) {
            return;
        }

        if (! $geo_result['allowed']) {
            // Mark this form as blocked
            $this->blocked_forms[$form_id] = true;

            // Skip sending the email but show success message to user
            $contact_form->skip_mail = true;

            // Note: By not adding a custom message filter, CF7 will show its default success message
            // The user thinks their submission was successful, but no email is sent

            do_action('form_geoguard_cf7_blocked_silently', $user_ip, $geo_result['country'], $contact_form);
        }
    }

    /**
     * Additional hook to ensure mail is skipped.
     *
     * @param bool $skip_mail Current skip mail status
     * @param WPCF7_ContactForm $contact_form Contact form object
     *
     * @return bool True to skip mail
     */
    public function maybe_skip_mail($skip_mail, $contact_form)
    {
        $form_id = $contact_form->id();

        if (isset($this->blocked_forms[$form_id])) {
            return true; // Force skip mail for blocked forms
        }

        return $skip_mail;
    }

    /**
     * Block mail components for blocked forms
     * This prevents email logging plugins from capturing the email.
     *
     * @param array $components Mail components
     * @param WPCF7_ContactForm $contact_form Contact form object
     * @param WPCF7_Mail $mail Mail object
     *
     * @return array Modified components (empty for blocked forms)
     */
    public function maybe_block_mail_components($components, $contact_form, $mail)
    {
        $form_id = $contact_form->id();

        if (isset($this->blocked_forms[$form_id])) {
            // Return empty components to prevent any email processing
            return [
                'recipient'          => '',
                'sender'             => '',
                'subject'            => '',
                'body'               => '',
                'additional_headers' => '',
                'attachments'        => [],
            ];
        }

        return $components;
    }

    public function add_geoguard_class($class, $contact_form = null)
    {
        // Handle different CF7 versions - sometimes only class is passed
        if ($contact_form !== null) {
            $tags = $contact_form->scan_form_tags();

            if ($this->is_geolocation_required($tags)) {
                $class .= ' form-geoguard-enabled';
            }
        } else {
            // Fallback: if no contact_form object, try to get current form
            $contact_form = wpcf7_get_current_contact_form();

            if ($contact_form) {
                $tags = $contact_form->scan_form_tags();

                if ($this->is_geolocation_required($tags)) {
                    $class .= ' form-geoguard-enabled';
                }
            } else {
                // If we can't determine the form, add the class to be safe
                // This ensures geolocation checking happens
                $class .= ' form-geoguard-enabled';
            }
        }

        return $class;
    }

    public static function get_usage_instructions()
    {
        return [
            'automatic' => [
                'title'       => __('Automatic Protection (Default)', 'form-geoguard'),
                'description' => __('All Contact Form 7 forms are automatically protected by Form GeoGuard. No modifications needed!', 'form-geoguard'),
                'code'        => '<!-- No code needed - automatic protection -->',
            ],
            'disable' => [
                'title'       => __('Disable for Specific Forms', 'form-geoguard'),
                'description' => __('To disable geolocation checking for a specific form, add this tag to the form editor.', 'form-geoguard'),
                'code'        => '[geoguard-disable]',
            ],
            'manual' => [
                'title'       => __('Manual Control (Advanced)', 'form-geoguard'),
                'description' => __('Add the [geoguard] tag for explicit control or custom field naming.', 'form-geoguard'),
                'code'        => '[geoguard geoguard-field]',
            ],
            'example' => [
                'title'       => __('Example Contact Form 7 Form', 'form-geoguard'),
                'description' => __('Here\'s an example of a complete Contact Form 7 form with geolocation protection:', 'form-geoguard'),
                'code'        => '[geoguard geoguard-check]

<label> Your Name (required)
    [text* your-name] </label>

<label> Your Email (required)
    [email* your-email] </label>

<label> Subject
    [text your-subject] </label>

<label> Your Message
    [textarea your-message] </label>

[submit "Send"]',
            ],
        ];
    }

    public function get_integration_status()
    {
        return Form_GeoGuard_Utils::get_integration_status('cf7', 'cf7', self::MIN_CF7_VERSION);
    }

    private function is_geolocation_required($tags)
    {
        // Check if geolocation is explicitly disabled for this form
        foreach ($tags as $tag) {
            if ($tag->type === 'geoguard-disable') {
                return false;
            }
        }

        // Check if there's an explicit geoguard tag
        foreach ($tags as $tag) {
            if ($tag->type === 'geoguard') {
                return true;
            }
        }

        // By default, enable geolocation for all CF7 forms unless disabled
        return apply_filters('form_geoguard_cf7_always_check', true);
    }

    private function get_geoguard_field_name($tags)
    {
        foreach ($tags as $tag) {
            if ($tag->type === 'geoguard') {
                return $tag->name;
            }
        }

        return 'geoguard';
    }
}
