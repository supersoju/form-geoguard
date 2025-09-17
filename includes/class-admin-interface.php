<?php

if (! defined('ABSPATH')) {
    exit;
}

class Form_GeoGuard_Admin_Interface
{
    public function __construct()
    {
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_init', [$this, 'handle_admin_actions']);
        add_action('admin_init', [$this, 'handle_settings_save']);
        add_action('wp_ajax_form_geoguard_security_test', [$this, 'handle_security_test']);
        add_action('wp_ajax_form_geoguard_search_countries', [$this, 'handle_country_search']);
    }

    public function add_admin_menu(): void
    {
        // Add top-level menu for Form GeoGuard
        add_menu_page(
            __('Form GeoGuard', 'form-geoguard'),
            __('Form GeoGuard', 'form-geoguard'),
            'manage_options',
            'form-geoguard',
            [$this, 'admin_page'],
            'dashicons-shield-alt',
            30
        );

        // Add settings submenu (same page as main menu but with different title)
        add_submenu_page(
            'form-geoguard',
            __('Form GeoGuard Settings', 'form-geoguard'),
            __('Settings', 'form-geoguard'),
            'manage_options',
            'form-geoguard',
            [$this, 'admin_page']
        );

        // Add activity logs submenu (always accessible to admins)
        add_submenu_page(
            'form-geoguard',
            __('Form GeoGuard Activity Logs', 'form-geoguard'),
            __('Activity Logs', 'form-geoguard'),
            'manage_options',
            'form-geoguard-logs',
            [$this, 'logs_page']
        );
    }

    public function register_settings(): void
    {
        register_setting('form_geoguard_settings', 'form_geoguard_mode');
        register_setting('form_geoguard_settings', 'form_geoguard_allowed_countries');
        register_setting('form_geoguard_settings', 'form_geoguard_blocked_countries');
        register_setting('form_geoguard_settings', 'form_geoguard_enable_cf7');
        register_setting('form_geoguard_settings', 'form_geoguard_enable_gf');
        register_setting('form_geoguard_settings', 'form_geoguard_gf_entry_action');
        register_setting('form_geoguard_settings', 'form_geoguard_enable_wpforms');
        register_setting('form_geoguard_settings', 'form_geoguard_enable_ninjaforms');
        register_setting('form_geoguard_settings', 'form_geoguard_enable_forminator');
        register_setting('form_geoguard_settings', 'form_geoguard_log_blocked_attempts');
        register_setting('form_geoguard_settings', 'form_geoguard_enable_logging');
        register_setting('form_geoguard_settings', 'form_geoguard_log_retention_days');
        register_setting('form_geoguard_settings', 'form_geoguard_block_cloud_providers');
        register_setting('form_geoguard_settings', 'form_geoguard_enable_email_filtering');
        register_setting('form_geoguard_settings', 'form_geoguard_blocked_email_patterns');
    }

    public function handle_admin_actions(): void
    {
        if (! current_user_can('manage_options')) {
            return;
        }

        if (isset($_GET['page']) && $_GET['page'] === 'form-geoguard' && isset($_GET['action'])) {
            switch ($_GET['action']) {
                case 'update-database':
                    $this->handle_database_update();
                    break;
                case 'clear-database':
                    $this->handle_database_clear();
                    break;
                case 'create-logs-table':
                    $this->handle_create_logs_table();
                    break;
            }
        }
    }

    public function handle_settings_save(): void
    {
        // Handle form submission early in admin_init to avoid headers already sent
        if (isset($_POST['submit']) && isset($_GET['page']) && $_GET['page'] === 'form-geoguard') {
            if (check_admin_referer('form_geoguard_settings', 'form_geoguard_nonce') &&
                current_user_can('manage_options')) {
                $this->save_settings();

                // Determine which tab to redirect to
                $redirect_tab = sanitize_text_field($_POST['active_tab'] ?? 'countries');

                $redirect_url = add_query_arg([
                    'page'             => 'form-geoguard',
                    'settings-updated' => 'true',
                    'tab'              => $redirect_tab,
                ], admin_url('admin.php'));

                wp_redirect($redirect_url);
                exit;
            }
        }
    }

    public function admin_page(): void
    {
        // Check for settings update message
        if (isset($_GET['settings-updated']) && $_GET['settings-updated'] === 'true') {
            add_settings_error(
                'form_geoguard_messages',
                'settings_updated',
                __('Settings saved successfully.', 'form-geoguard'),
                'updated'
            );
        }

        // Determine which tab to show
        $active_tab = 'countries'; // default

        if (isset($_GET['tab'])) {
            $active_tab = sanitize_text_field($_GET['tab']);
        }

        $geo_detector = new Form_GeoGuard_Geo_Detector();
        $db_stats     = $geo_detector->get_database_stats();
        $countries    = $this->get_country_list();

        ?>
        <div class="wrap">
            <h1><?= esc_html(get_admin_page_title()); ?></h1>

            <?php settings_errors('form_geoguard_messages'); ?>

            <div class="nav-tab-wrapper">
                <a href="<?= admin_url('admin.php?page=form-geoguard&tab=countries'); ?>" class="nav-tab <?= $active_tab === 'countries' ? 'nav-tab-active' : ''; ?>" data-tab="countries"><?php _e('Country Settings', 'form-geoguard'); ?></a>
                <a href="<?= admin_url('admin.php?page=form-geoguard&tab=advanced'); ?>" class="nav-tab <?= $active_tab === 'advanced' ? 'nav-tab-active' : ''; ?>" data-tab="advanced"><?php _e('Advanced Filters', 'form-geoguard'); ?></a>
                <a href="<?= admin_url('admin.php?page=form-geoguard&tab=database'); ?>" class="nav-tab <?= $active_tab === 'database' ? 'nav-tab-active' : ''; ?>" data-tab="database"><?php _e('Database', 'form-geoguard'); ?></a>
                <a href="<?= admin_url('admin.php?page=form-geoguard&tab=integrations'); ?>" class="nav-tab <?= $active_tab === 'integrations' ? 'nav-tab-active' : ''; ?>" data-tab="integrations"><?php _e('Integrations', 'form-geoguard'); ?></a>
            </div>

            <form method="post" action="">
                <?php wp_nonce_field('form_geoguard_settings', 'form_geoguard_nonce'); ?>
                <input type="hidden" name="active_tab" id="active_tab" value="<?= esc_attr($active_tab); ?>" />

                <div id="tab-countries" class="tab-content <?= $active_tab === 'countries' ? 'active' : ''; ?>" style="<?= $active_tab !== 'countries' ? 'display: none !important;' : ''; ?>">
                    <h2><?php _e('Country Settings', 'form-geoguard'); ?></h2>

                    <!-- Filter Mode Selection -->
                    <div class="filter-mode-section" style="margin-top: 30px; padding: 20px; background: #fff; border: 1px solid #ccd0d4; border-radius: 4px;">
                        <h3><?php _e('Filter Mode', 'form-geoguard'); ?></h3>

                        <table class="form-table">
                            <tr>
                                <th scope="row"><?php _e('Filter Mode', 'form-geoguard'); ?></th>
                                <td>
                                    <?php $mode = get_option('form_geoguard_mode', 'allowlist'); ?>
                                    <fieldset>
                                        <label>
                                            <input type="radio" name="form_geoguard_mode" value="allowlist" <?php checked($mode, 'allowlist'); ?> />
                                            <?php _e('Allow List (only allow selected countries)', 'form-geoguard'); ?>
                                        </label><br>
                                        <label>
                                            <input type="radio" name="form_geoguard_mode" value="blocklist" <?php checked($mode, 'blocklist'); ?> />
                                            <?php _e('Block List (block selected countries)', 'form-geoguard'); ?>
                                        </label>
                                    </fieldset>
                                </td>
                            </tr>
                        </table>
                    </div>

                    <!-- Country Selection -->
                    <div class="country-selection-section" style="margin-top: 30px; padding: 20px; background: #fff; border: 1px solid #ccd0d4; border-radius: 4px;">
                        <div id="allowlist-countries" style="<?= $mode === 'allowlist' ? '' : 'display:none;'; ?>">
                            <h3><?php _e('Allowed Countries', 'form-geoguard'); ?></h3>

                            <?php $allowed_countries = get_option('form_geoguard_allowed_countries', []); ?>

                            <p><?php _e('Select countries that are allowed to submit forms:', 'form-geoguard'); ?></p>
                            <?php $this->render_enhanced_country_selector('form_geoguard_allowed_countries', $allowed_countries, $countries); ?>
                        </div>

                        <div id="blocklist-countries" style="<?= $mode === 'blocklist' ? '' : 'display:none;'; ?>">
                            <h3><?php _e('Blocked Countries', 'form-geoguard'); ?></h3>

                            <?php $blocked_countries = get_option('form_geoguard_blocked_countries', []); ?>

                            <p><?php _e('Select countries that are blocked from submitting forms:', 'form-geoguard'); ?></p>
                            <?php $this->render_enhanced_country_selector('form_geoguard_blocked_countries', $blocked_countries, $countries); ?>
                        </div>
                    </div>

                    <?php submit_button(); ?>
                </div>

                <div id="tab-database" class="tab-content <?= $active_tab === 'database' ? 'active' : ''; ?>" style="<?= $active_tab !== 'database' ? 'display: none !important;' : ''; ?>">
                    <h2><?php _e('IP Geolocation Database', 'form-geoguard'); ?></h2>

                    <!-- Database Status -->
                    <div class="database-status-section" style="margin-top: 30px; padding: 20px; background: #fff; border: 1px solid #ccd0d4; border-radius: 4px;">
                        <h3><?php _e('Database Status', 'form-geoguard'); ?></h3>

                        <p><strong><?php _e('Total IP Ranges:', 'form-geoguard'); ?></strong> <?= number_format($db_stats['total_ranges']); ?></p>
                        <p><strong><?php _e('IPv4 Ranges:', 'form-geoguard'); ?></strong> <?= number_format($db_stats['ipv4_ranges']); ?></p>
                        <p><strong><?php _e('IPv6 Ranges:', 'form-geoguard'); ?></strong> <?= number_format($db_stats['ipv6_ranges']); ?></p>
                        <p><strong><?php _e('Countries:', 'form-geoguard'); ?></strong> <?= $db_stats['countries']; ?></p>
                        <p><strong><?php _e('Last Updated:', 'form-geoguard'); ?></strong> <?= $db_stats['last_update'] ? date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($db_stats['last_update'])) : __('Never', 'form-geoguard'); ?></p>

                        <?php $this->render_cloud_provider_stats($db_stats['cloud_providers']); ?>
                        <?php $this->render_database_health_status($geo_detector); ?>
                        <?php $this->render_database_source_info(); ?>
                    </div>

                    <!-- Database Management -->
                    <div class="database-management-section" style="margin-top: 30px; padding: 20px; background: #fff; border: 1px solid #ccd0d4; border-radius: 4px;">
                        <h3><?php _e('Database Management', 'form-geoguard'); ?></h3>

                        <table class="form-table">
                            <tr>
                                <th scope="row"><?php _e('Database Actions', 'form-geoguard'); ?></th>
                                <td>
                                    <p>
                                        <a href="<?= wp_nonce_url(admin_url('options-general.php?page=form-geoguard&action=update-database'), 'form_geoguard_update_db'); ?>" class="button button-secondary">
                                            <?php _e('Update Database', 'form-geoguard'); ?>
                                        </a>
                                        <span class="description"><?php _e('Download and import the latest IP geolocation data from ip-location-db.', 'form-geoguard'); ?></span>
                                    </p>
                                    <p>
                                        <a href="<?= wp_nonce_url(admin_url('options-general.php?page=form-geoguard&action=clear-database'), 'form_geoguard_clear_db'); ?>" class="button button-secondary" onclick="return confirm('<?php _e('Are you sure you want to clear the database?', 'form-geoguard'); ?>')">
                                            <?php _e('Clear Database', 'form-geoguard'); ?>
                                        </a>
                                        <span class="description"><?php _e('Remove all IP geolocation data from the database.', 'form-geoguard'); ?></span>
                                    </p>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><?php _e('Automatic Updates', 'form-geoguard'); ?></th>
                                <td>
                                    <p><?php _e('The database is automatically updated weekly. Next scheduled update:', 'form-geoguard'); ?>
                                    <?php
                                    $next_update = wp_next_scheduled('form_geoguard_update_ip_database');
            echo $next_update ? date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $next_update) : __('Not scheduled', 'form-geoguard');
            ?>
                                    </p>
                                </td>
                            </tr>
                        </table>
                    </div>
                </div>

                <div id="tab-integrations" class="tab-content <?= $active_tab === 'integrations' ? 'active' : ''; ?>" style="<?= $active_tab !== 'integrations' ? 'display: none !important;' : ''; ?>">
                    <h2><?php _e('Form Builder Integrations', 'form-geoguard'); ?></h2>

                    <!-- Important Email Notification Notice (applies to all integrations) -->
                    <div style="background: #e7f3ff; border: 1px solid #b3d9ff; padding: 15px; border-radius: 4px; margin: 15px 0 25px 0;">
                        <p style="margin: 0; font-weight: 600; color: #0073aa; font-size: 14px;">
                            <span class="dashicons dashicons-info" style="vertical-align: middle;"></span>
                            <?php _e('Important: Email Notification Blocking', 'form-geoguard'); ?>
                        </p>
                        <p style="margin: 8px 0 0 0; font-size: 13px; line-height: 1.4;">
                            <?php _e('When a form submission is blocked by geolocation filtering, <strong>ALL email notifications will be disabled</strong> regardless of your form settings. This includes admin notifications, user confirmations, and any custom notifications. Users will see a success message, but no emails will be sent and entries may be deleted or marked as spam depending on the form builder.', 'form-geoguard'); ?>
                        </p>
                    </div>

                    <!-- Form Builder Integration Settings -->
                    <div class="form-integrations-section" style="margin-top: 30px; padding: 20px; background: #fff; border: 1px solid #ccd0d4; border-radius: 4px;">
                        <h3><?php _e('Supported Form Builders', 'form-geoguard'); ?></h3>

                        <table class="form-table">
                        <tr>
                            <th scope="row"><?php _e('Contact Form 7', 'form-geoguard'); ?></th>
                            <td>
                                <fieldset>
                                    <?php $cf7_is_active = is_plugin_active('contact-form-7/wp-contact-form-7.php'); ?>
                                    <label>
                                        <input type="checkbox"
                                               name="form_geoguard_enable_cf7"
                                               value="1"
                                               <?php checked(get_option('form_geoguard_enable_cf7', 0)); ?>
                                               <?= ! $cf7_is_active ? 'disabled' : ''; ?> />
                                        <?php _e('Enable geolocation filtering for Contact Form 7', 'form-geoguard'); ?>
                                        <?php if (! $cf7_is_active) { ?>
                                            <span style="color: #dc3232; font-weight: normal;"> (<?php _e('Requires active Contact Form 7 plugin', 'form-geoguard'); ?>)</span>
                                        <?php } ?>
                                    </label>
                                    <p class="description">
                                        <?php
                if (is_plugin_active('contact-form-7/wp-contact-form-7.php')) {
                    $cf7_version         = $this->get_cf7_version();
                    $min_version         = '5.0.0';
                    $recommended_version = '5.4.0';
                    $is_compatible       = $cf7_version && version_compare($cf7_version, $min_version, '>=');
                    $is_recommended      = $cf7_version && version_compare($cf7_version, $recommended_version, '>=');
                    ?>
                                            <span style="color: <?= $is_compatible ? 'green' : 'red'; ?>;">
                                                <?= $is_compatible ? '✓' : '✗'; ?> <?php _e('Contact Form 7 is active', 'form-geoguard'); ?>
                                            </span>
                                            <?php if ($cf7_version) { ?>
                                                <br/><small>
                                                    <?php printf(__('Version: %s', 'form-geoguard'), esc_html($cf7_version)); ?>
                                                    <?php if (! $is_compatible) { ?>
                                                        <span style="color: red;">
                                                            (<?php printf(__('Requires %s+', 'form-geoguard'), $min_version); ?>)
                                                        </span>
                                                    <?php } elseif (! $is_recommended) { ?>
                                                        <span style="color: orange;">
                                                            (<?php printf(__('Recommend %s+', 'form-geoguard'), $recommended_version); ?>)
                                                        </span>
                                                    <?php } else { ?>
                                                        <span style="color: green;">(<?php _e('Compatible', 'form-geoguard'); ?>)</span>
                                                    <?php } ?>
                                                </small>
                                            <?php } ?>
                                        <?php } else { ?>
                                            <span style="color: orange;">⚠ <?php _e('Contact Form 7 is not active', 'form-geoguard'); ?></span>
                                        <?php } ?>
                                    </p>
                                </fieldset>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php _e('Gravity Forms', 'form-geoguard'); ?></th>
                            <td>
                                <fieldset>
                                    <?php $gf_is_active = class_exists('GFForms'); ?>
                                    <label>
                                        <input type="checkbox"
                                               name="form_geoguard_enable_gf"
                                               value="1"
                                               <?php checked(get_option('form_geoguard_enable_gf', 0)); ?>
                                               <?= ! $gf_is_active ? 'disabled' : ''; ?> />
                                        <?php _e('Enable geolocation filtering for Gravity Forms', 'form-geoguard'); ?>
                                        <?php if (! $gf_is_active) { ?>
                                            <span style="color: #dc3232; font-weight: normal;"> (<?php _e('Requires active Gravity Forms plugin', 'form-geoguard'); ?>)</span>
                                        <?php } ?>
                                    </label>
                                    <p class="description">
                                        <?php if (class_exists('GFForms')) { ?>
                                            <span style="color: green;">✓ <?php _e('Gravity Forms is active', 'form-geoguard'); ?></span>
                                            <?php if (class_exists('GFCommon')) { ?>
                                                <br/><small><?php printf(__('Version: %s', 'form-geoguard'), GFCommon::$version); ?></small>
                                            <?php } ?>
                                        <?php } else { ?>
                                            <span style="color: orange;">⚠ <?php _e('Gravity Forms is not active', 'form-geoguard'); ?></span>
                                        <?php } ?>
                                    </p>

                                    <?php if ($gf_is_active && get_option('form_geoguard_enable_gf', 0)) { ?>
                                    <div style="margin-top: 15px;">
                                        <label style="font-weight: 600; display: block; margin-bottom: 5px;">
                                            <?php _e('Blocked Entry Handling', 'form-geoguard'); ?>
                                        </label>
                                        <label style="display: block; margin: 5px 0;">
                                            <input type="radio"
                                                   name="form_geoguard_gf_entry_action"
                                                   value="discard"
                                                   <?php checked(get_option('form_geoguard_gf_entry_action', 'spam'), 'discard'); ?> />
                                            <?php _e('Discard entry completely (delete)', 'form-geoguard'); ?>
                                        </label>
                                        <label style="display: block; margin: 5px 0;">
                                            <input type="radio"
                                                   name="form_geoguard_gf_entry_action"
                                                   value="spam"
                                                   <?php checked(get_option('form_geoguard_gf_entry_action', 'spam'), 'spam'); ?> />
                                            <?php _e('Mark entry as spam (recommended)', 'form-geoguard'); ?>
                                        </label>
                                        <label style="display: block; margin: 5px 0;">
                                            <input type="radio"
                                                   name="form_geoguard_gf_entry_action"
                                                   value="trash"
                                                   <?php checked(get_option('form_geoguard_gf_entry_action', 'spam'), 'trash'); ?> />
                                            <?php _e('Move entry to trash', 'form-geoguard'); ?>
                                        </label>
                                        <p class="description" style="margin-top: 8px;">
                                            <?php _e('Choose how blocked Gravity Forms entries should be handled.', 'form-geoguard'); ?>
                                        </p>
                                    </div>
                                    <?php } ?>
                                </fieldset>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php _e('WPForms', 'form-geoguard'); ?></th>
                            <td>
                                <fieldset>
                                    <?php $wpforms_is_active = (class_exists('WPForms') || function_exists('wpforms')); ?>
                                    <label>
                                        <input type="checkbox"
                                               name="form_geoguard_enable_wpforms"
                                               value="1"
                                               <?php checked(get_option('form_geoguard_enable_wpforms', 0)); ?>
                                               <?= ! $wpforms_is_active ? 'disabled' : ''; ?> />
                                        <?php _e('Enable geolocation filtering for WPForms', 'form-geoguard'); ?>
                                        <?php if (! $wpforms_is_active) { ?>
                                            <span style="color: #dc3232; font-weight: normal;"> (<?php _e('Requires active WPForms plugin', 'form-geoguard'); ?>)</span>
                                        <?php } ?>
                                    </label>
                                    <p class="description">
                                        <?php
                    if (class_exists('WPForms') || function_exists('wpforms')) {
                        $wpforms_version     = $this->get_wpforms_version();
                        $min_version         = '1.6.0';
                        $recommended_version = '1.8.0';
                        $is_compatible       = $wpforms_version && version_compare($wpforms_version, $min_version, '>=');
                        $is_recommended      = $wpforms_version && version_compare($wpforms_version, $recommended_version, '>=');
                        ?>
                                            <span style="color: <?= $is_compatible ? 'green' : 'red'; ?>;">
                                                <?= $is_compatible ? '✓' : '✗'; ?> <?php _e('WPForms is active', 'form-geoguard'); ?>
                                            </span>
                                            <?php if ($wpforms_version) { ?>
                                                <br/><small>
                                                    <?php printf(__('Version: %s', 'form-geoguard'), esc_html($wpforms_version)); ?>
                                                    <?php if (! $is_compatible) { ?>
                                                        <span style="color: red;">
                                                            (<?php printf(__('Requires %s+', 'form-geoguard'), $min_version); ?>)
                                                        </span>
                                                    <?php } elseif (! $is_recommended) { ?>
                                                        <span style="color: orange;">
                                                            (<?php printf(__('Recommend %s+', 'form-geoguard'), $recommended_version); ?>)
                                                        </span>
                                                    <?php } else { ?>
                                                        <span style="color: green;">(<?php _e('Compatible', 'form-geoguard'); ?>)</span>
                                                    <?php } ?>
                                                </small>
                                            <?php } ?>
                                        <?php } else { ?>
                                            <span style="color: orange;">⚠ <?php _e('WPForms is not active', 'form-geoguard'); ?></span>
                                        <?php } ?>
                                    </p>

                                </fieldset>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php _e('Forminator', 'form-geoguard'); ?></th>
                            <td>
                                <fieldset>
                                    <?php $forminator_is_active = is_plugin_active('forminator/forminator.php'); ?>
                                    <label>
                                        <input type="checkbox"
                                               name="form_geoguard_enable_forminator"
                                               value="1"
                                               <?php checked(get_option('form_geoguard_enable_forminator', 0)); ?>
                                               <?= ! $forminator_is_active ? 'disabled' : ''; ?> />
                                        <?php _e('Enable geolocation filtering for Forminator', 'form-geoguard'); ?>
                                        <?php if (! $forminator_is_active) { ?>
                                            <span style="color: #dc3232; font-weight: normal;"> (<?php _e('Requires active Forminator plugin', 'form-geoguard'); ?>)</span>
                                        <?php } ?>
                                    </label>
                                    <p class="description">
                                        <?php
                        if (is_plugin_active('forminator/forminator.php')) {
                            $forminator_version  = $this->get_forminator_version();
                            $min_version         = '1.15.0';
                            $recommended_version = '1.24.0';
                            $is_compatible       = $forminator_version && version_compare($forminator_version, $min_version, '>=');
                            $is_recommended      = $forminator_version && version_compare($forminator_version, $recommended_version, '>=');
                            ?>
                                            <span style="color: <?= $is_compatible ? 'green' : 'red'; ?>;">
                                                <?= $is_compatible ? '✓' : '✗'; ?> <?php _e('Forminator is active', 'form-geoguard'); ?>
                                            </span>
                                            <?php if ($forminator_version) { ?>
                                                <br/><small>
                                                    <?php printf(__('Version: %s', 'form-geoguard'), esc_html($forminator_version)); ?>
                                                    <?php if (! $is_compatible) { ?>
                                                        <span style="color: red;">
                                                            (<?php printf(__('Requires %s+', 'form-geoguard'), $min_version); ?>)
                                                        </span>
                                                    <?php } elseif (! $is_recommended) { ?>
                                                        <span style="color: orange;">
                                                            (<?php printf(__('Recommended: %s+', 'form-geoguard'), $recommended_version); ?>)
                                                        </span>
                                                    <?php } else { ?>
                                                        <span style="color: green;">(<?php _e('Compatible', 'form-geoguard'); ?>)</span>
                                                    <?php } ?>
                                                </small>
                                            <?php } ?>
                                        <?php } else { ?>
                                            <span style="color: orange;">⚠ <?php _e('Forminator is not active', 'form-geoguard'); ?></span>
                                        <?php } ?>
                                    </p>

                                </fieldset>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php _e('Ninja Forms', 'form-geoguard'); ?></th>
                            <td>
                                <fieldset>
                                    <?php $ninjaforms_is_active = is_plugin_active('ninja-forms/ninja-forms.php'); ?>
                                    <label>
                                        <input type="checkbox"
                                               name="form_geoguard_enable_ninjaforms"
                                               value="1"
                                               <?php checked(get_option('form_geoguard_enable_ninjaforms', 0)); ?>
                                               <?= ! $ninjaforms_is_active ? 'disabled' : ''; ?> />
                                        <?php _e('Enable geolocation filtering for Ninja Forms', 'form-geoguard'); ?>
                                        <?php if (! $ninjaforms_is_active) { ?>
                                            <span style="color: #dc3232; font-weight: normal;"> (<?php _e('Requires active Ninja Forms plugin', 'form-geoguard'); ?>)</span>
                                        <?php } ?>
                                    </label>
                                    <p class="description">
                                        <?php
                            if (is_plugin_active('ninja-forms/ninja-forms.php')) {
                                $ninjaforms_version  = $this->get_ninjaforms_version();
                                $min_version         = '3.4.0';
                                $recommended_version = '3.6.0';
                                $is_compatible       = $ninjaforms_version && version_compare($ninjaforms_version, $min_version, '>=');
                                $is_recommended      = $ninjaforms_version && version_compare($ninjaforms_version, $recommended_version, '>=');
                                ?>
                                            <span style="color: <?= $is_compatible ? 'green' : 'red'; ?>;">
                                                <?= $is_compatible ? '✓' : '✗'; ?> <?php _e('Ninja Forms is active', 'form-geoguard'); ?>
                                            </span>
                                            <?php if ($ninjaforms_version) { ?>
                                                <br/><small>
                                                    <?php printf(__('Version: %s', 'form-geoguard'), esc_html($ninjaforms_version)); ?>
                                                    <?php if (! $is_compatible) { ?>
                                                        <span style="color: red;">
                                                            (<?php printf(__('Requires %s+', 'form-geoguard'), $min_version); ?>)
                                                        </span>
                                                    <?php } elseif (! $is_recommended) { ?>
                                                        <span style="color: orange;">
                                                            (<?php printf(__('Recommend %s+', 'form-geoguard'), $recommended_version); ?>)
                                                        </span>
                                                    <?php } else { ?>
                                                        <span style="color: green;">(<?php _e('Compatible', 'form-geoguard'); ?>)</span>
                                                    <?php } ?>
                                                </small>
                                            <?php } ?>
                                        <?php } else { ?>
                                            <span style="color: orange;">⚠ <?php _e('Ninja Forms is not active', 'form-geoguard'); ?></span>
                                        <?php } ?>
                                    </p>

                                </fieldset>
                            </td>
                        </tr>
                        </table>
                    </div>

                    <?php submit_button(); ?>
                </div>

                <div id="tab-advanced" class="tab-content <?= $active_tab === 'advanced' ? 'active' : ''; ?>" style="<?= $active_tab !== 'advanced' ? 'display: none !important;' : ''; ?>">
                    <h2><?php _e('Advanced Filters', 'form-geoguard'); ?></h2>

                    <!-- Cloud Provider Blocking -->
                    <div class="cloud-provider-section" style="margin-top: 30px; padding: 20px; background: #fff; border: 1px solid #ccd0d4; border-radius: 4px;">
                        <h3><?php _e('Cloud Provider Blocking', 'form-geoguard'); ?></h3>

                        <?php $block_cloud_providers = get_option('form_geoguard_block_cloud_providers', false); ?>

                        <table class="form-table">
                            <tr>
                                <th scope="row"><?php _e('Block Cloud Providers', 'form-geoguard'); ?></th>
                                <td>
                                    <fieldset>
                                        <label>
                                            <input type="checkbox" name="form_geoguard_block_cloud_providers" value="1" <?php checked($block_cloud_providers, 1); ?> />
                                            <?php _e('Block form submissions from cloud hosting services', 'form-geoguard'); ?>
                                        </label>
                                        <p class="description">
                                            <?php _e('When enabled, form submissions from cloud hosting providers (AWS, Google Cloud, Azure, DigitalOcean, Linode, Vultr, Hetzner, Oracle Cloud, Cloudflare, and others) will be blocked to prevent automated bot submissions.', 'form-geoguard'); ?>
                                        </p>
                                    </fieldset>
                                </td>
                            </tr>
                        </table>

                        <?php if ($db_stats['cloud_providers']['total_ranges'] > 0) { ?>
                            <div class="cloud-provider-stats-summary" style="margin-top: 15px;">
                                <h4><?php _e('Available Cloud Provider Data', 'form-geoguard'); ?></h4>
                                <p class="description">
                                    <?php printf(
                                        __('Database contains %s cloud provider IP ranges covering %s providers.', 'form-geoguard'),
                                        number_format($db_stats['cloud_providers']['total_ranges']),
                                        count($db_stats['cloud_providers']['providers'])
                                    ); ?>
                                </p>
                                <div class="provider-list">
                                    <?php foreach ($db_stats['cloud_providers']['providers'] as $provider => $count) { ?>
                                        <span class="provider-tag" style="display: inline-block; margin: 2px 4px 2px 0; padding: 3px 6px; background: #007cba; color: white; border-radius: 3px; font-size: 11px;">
                                            <?= esc_html($this->get_provider_display_name($provider)); ?>: <?= number_format($count); ?>
                                        </span>
                                    <?php } ?>
                                </div>
                            </div>
                        <?php } else { ?>
                            <div class="notice notice-warning inline" style="margin-top: 15px;">
                                <p><?php _e('No cloud provider data is currently available. Cloud provider blocking will not function until the database is updated with cloud provider ranges.', 'form-geoguard'); ?></p>
                            </div>
                        <?php } ?>
                    </div>

                    <!-- Email Pattern Filtering -->
                    <div class="email-filtering-section" style="margin-top: 30px; padding: 20px; background: #fff; border: 1px solid #ccd0d4; border-radius: 4px;">
                        <h3><?php _e('Email Pattern Filtering', 'form-geoguard'); ?></h3>

                        <?php $enable_email_filtering = get_option('form_geoguard_enable_email_filtering', false); ?>

                        <table class="form-table">
                            <tr>
                                <th scope="row"><?php _e('Enable Email Filtering', 'form-geoguard'); ?></th>
                                <td>
                                    <fieldset>
                                        <label>
                                            <input type="checkbox" name="form_geoguard_enable_email_filtering" value="1" <?php checked($enable_email_filtering, 1); ?> />
                                            <?php _e('Block form submissions based on email address patterns', 'form-geoguard'); ?>
                                        </label>
                                        <p class="description">
                                            <?php _e('When enabled, form submissions will be blocked if the email address matches any of the blocked patterns below.', 'form-geoguard'); ?>
                                        </p>
                                    </fieldset>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><?php _e('Blocked Email Patterns', 'form-geoguard'); ?></th>
                                <td>
                                    <?php $this->render_email_patterns_field(); ?>
                                </td>
                            </tr>
                        </table>
                    </div>

                    <?php submit_button(); ?>
                </div>

            </form>
        </div>

        <script>
        jQuery(document).ready(function($) {
            $('.nav-tab').click(function(e) {
                // Update the hidden field with the current tab before navigation
                var tabName = $(this).data('tab');
                $('#active_tab').val(tabName);

                // Let the browser handle the navigation - no preventDefault
                // This allows the URL to change and maintains tab state
            });

            $('input[name="form_geoguard_mode"]').change(function() {
                if ($(this).val() === 'allowlist') {
                    $('#allowlist-countries').show();
                    $('#blocklist-countries').hide();
                } else {
                    $('#allowlist-countries').hide();
                    $('#blocklist-countries').show();
                }
            });

            // Toggle logging retention settings visibility
            $('input[name="form_geoguard_enable_logging"]').change(function() {
                if ($(this).is(':checked')) {
                    $('#logging-retention').show();
                    $('.logging-retention-row').show();
                } else {
                    $('#logging-retention').hide();
                    $('.logging-retention-row').hide();
                }
            });

            // Enhanced Country Selector functionality
            initEnhancedCountrySelector();

            function initEnhancedCountrySelector() {

            var searchTimeout;
            var currentSelector = null;

            // Convert country code to Unicode flag emoji
            function getCountryFlag(countryCode) {
                countryCode = countryCode.toUpperCase().trim();

                // Handle special cases
                var specialCases = {
                    'UK': 'GB',
                    'EN': 'GB'
                };

                if (specialCases[countryCode]) {
                    countryCode = specialCases[countryCode];
                }

                // Validate country code format
                if (countryCode.length !== 2 || !/^[A-Z]{2}$/.test(countryCode)) {
                    return '🌍'; // Fallback to globe
                }

                // Convert to Unicode flag emoji using Regional Indicator Symbols
                var flagOffset = 127397; // Base offset for Regional Indicator Symbols
                var firstChar = countryCode.charCodeAt(0) + flagOffset;
                var secondChar = countryCode.charCodeAt(1) + flagOffset;

                try {
                    return String.fromCodePoint(firstChar, secondChar);
                } catch (e) {
                    return '🌍'; // Fallback to globe if conversion fails
                }
            }

            // Handle search input
            $(document).on('input', '.geoguard-country-search', function() {
                var $input = $(this);
                var $selector = $input.closest('.geoguard-enhanced-selector');
                var $results = $input.siblings('.geoguard-search-results');
                var searchTerm = $input.val().trim();

                currentSelector = $selector;

                clearTimeout(searchTimeout);
                searchTimeout = setTimeout(function() {
                    if (searchTerm.length >= 1) {
                        searchCountries(searchTerm, $selector, $results);
                    } else {
                        $results.removeClass('show');
                    }
                }, 300);
            });

            // Handle clicking on search results
            $(document).on('click', '.country-result', function() {
                var $result = $(this);
                var $selector = $result.closest('.geoguard-enhanced-selector');
                var countryCode = $result.data('code');
                var countryName = $result.data('name');

                if (!$result.hasClass('selected')) {
                    addCountryTag($selector, countryCode, countryName);
                    $result.addClass('selected');

                    // Check and hide the corresponding checkbox
                    var $checkbox = $selector.find('.geoguard-country-checkbox[data-code="' + countryCode + '"]');
                    $checkbox.find('input[type="checkbox"]').prop('checked', true);
                    $checkbox.hide();
                }

                // Clear search and hide results
                $selector.find('.geoguard-country-search').val('');
                $selector.find('.geoguard-search-results').removeClass('show');
            });

            // Handle removing country tags
            $(document).on('click', '.remove-tag', function() {
                var $tag = $(this).closest('.geoguard-country-tag');
                var $selector = $tag.closest('.geoguard-enhanced-selector');
                var countryCode = $tag.data('code');

                $tag.remove();

                // Show and uncheck the corresponding checkbox
                var $checkbox = $selector.find('.geoguard-country-checkbox[data-code="' + countryCode + '"]');
                $checkbox.show().find('input[type="checkbox"]').prop('checked', false);

                // Update any visible search results
                $selector.find('.country-result[data-code="' + countryCode + '"]').removeClass('selected');
            });

            // Hide results when clicking outside
            $(document).on('click', function(e) {
                if (!$(e.target).closest('.geoguard-enhanced-selector').length) {
                    $('.geoguard-search-results').removeClass('show');
                }
            });

            // Handle input focus
            $(document).on('focus', '.geoguard-country-search', function() {
                var $input = $(this);
                if ($input.val().trim().length >= 1) {
                    $input.siblings('.geoguard-search-results').addClass('show');
                }
            });
            }

            function searchCountries(searchTerm, $selector, $results) {
                var selectedCodes = [];
                $selector.find('.geoguard-country-tag').each(function() {
                    selectedCodes.push($(this).data('code'));
                });

                var data = {
                    action: 'form_geoguard_search_countries',
                    nonce: '<?= wp_create_nonce('form_geoguard_country_search'); ?>',
                    search: searchTerm,
                    selected: selectedCodes
                };

                $.post(ajaxurl, data, function(response) {
                    if (response.success && response.data) {
                        displaySearchResults(response.data, $results);
                    } else {
                        $results.html('<div class="no-results"><?php _e('No countries found', 'form-geoguard'); ?></div>');
                        $results.addClass('show');
                    }
                });
            }

            function displaySearchResults(countries, $results) {
                var html = '';

                if (countries.length === 0) {
                    html = '<div class="no-results"><?php _e('No countries found', 'form-geoguard'); ?></div>';
                } else {
                    countries.forEach(function(country) {
                        var selectedClass = country.selected ? ' selected' : '';
                        html += '<div class="country-result' + selectedClass + '" data-code="' + country.code + '" data-name="' + country.name + '">';
                        html += '<span class="country-flag">' + getCountryFlag(country.code) + '</span>';
                        html += '<span class="country-name">' + country.name + '</span>';
                        html += '<span class="country-code">' + country.code + '</span>';
                        html += '</div>';
                    });
                }

                $results.html(html);
                $results.addClass('show');
            }

            function addCountryTag($selector, countryCode, countryName) {
                var $tagsContainer = $selector.find('.geoguard-selected-tags');
                var selectorName = $selector.data('name');

                // Check if already exists
                if ($selector.find('.geoguard-country-tag[data-code="' + countryCode + '"]').length > 0) {
                    return;
                }

                var tagHtml = '<span class="geoguard-country-tag" data-code="' + countryCode + '">';
                tagHtml += '<span class="country-flag">' + getCountryFlag(countryCode) + '</span>';
                tagHtml += '<span class="country-name">' + countryName + '</span>';
                tagHtml += '<span class="remove-tag" title="<?php _e('Remove country', 'form-geoguard'); ?>">&times;</span>';
                tagHtml += '<input type="hidden" name="' + selectorName + '[]" value="' + countryCode + '">';
                tagHtml += '</span>';

                $tagsContainer.append(tagHtml);
            }

            // Handle checkbox selections
            $(document).on('change', '.geoguard-country-checkbox input[type="checkbox"]', function() {
                var $checkbox = $(this);
                var $label = $checkbox.closest('.geoguard-country-checkbox');
                var $selector = $label.closest('.geoguard-enhanced-selector');
                var countryCode = $label.data('code');
                var countryName = $label.find('.country-name').text();

                if ($checkbox.prop('checked')) {
                    // Add the selected country as a tag
                    addCountryTag($selector, countryCode, countryName);

                    // Hide the checkbox
                    $label.hide();
                } else {
                    // Remove the tag if unchecked
                    $selector.find('.geoguard-country-tag[data-code="' + countryCode + '"]').remove();
                }
            });

            // Handle Select All button
            $(document).on('click', '.geoguard-select-all', function() {
                var $selector = $(this).closest('.geoguard-enhanced-selector');
                var $checkboxes = $selector.find('.geoguard-country-checkbox:visible input[type="checkbox"]');

                $checkboxes.each(function() {
                    var $checkbox = $(this);
                    if (!$checkbox.prop('checked')) {
                        $checkbox.prop('checked', true).trigger('change');
                    }
                });
            });

            // Handle Deselect All button
            $(document).on('click', '.geoguard-deselect-all', function() {
                var $selector = $(this).closest('.geoguard-enhanced-selector');

                // Remove all tags
                $selector.find('.geoguard-country-tag').remove();

                // Show all checkboxes and uncheck them
                $selector.find('.geoguard-country-checkbox').show().find('input[type="checkbox"]').prop('checked', false);
            });

            // Basic country selector functions for fallback
            $(document).on('click', '[id^="select-all-"]', function() {
                $(this).closest('.country-selector').find('input[type="checkbox"]').prop('checked', true);
            });

            $(document).on('click', '[id^="deselect-all-"]', function() {
                $(this).closest('.country-selector').find('input[type="checkbox"]').prop('checked', false);
            });

            // Email pattern management
            var patternIndex = $('.pattern-field').length;

            // Add new pattern field
            $(document).on('click', '#add-email-pattern', function() {
                var newField = '<div class="pattern-field" style="margin-bottom: 8px; display: flex; align-items: center; gap: 8px;">' +
                    '<input type="text" name="form_geoguard_blocked_email_patterns[]" value="" ' +
                    'placeholder="<?= esc_attr__('Enter regex pattern', 'form-geoguard'); ?>" ' +
                    'class="regular-text" style="flex: 1;" />' +
                    '<button type="button" class="button remove-pattern" style="color: #dc3232;">' +
                    '<?= esc_js(__('Remove', 'form-geoguard')); ?></button>' +
                    '</div>';
                $('#email-patterns-list').append(newField);
                patternIndex++;
            });

            // Remove pattern field
            $(document).on('click', '.remove-pattern', function() {
                $(this).closest('.pattern-field').remove();
            });
        });
        </script>

        <style>
        .nav-tab-wrapper { margin-bottom: 20px; }
        body.wp-admin .wrap .tab-content { display: none !important; }
        body.wp-admin .wrap .tab-content.active { display: block !important; }

        /* Ensure tab content is hidden by default with maximum specificity */
        .wp-admin .wrap #tab-countries:not(.active),
        .wp-admin .wrap #tab-advanced:not(.active),
        .wp-admin .wrap #tab-database:not(.active),
        .wp-admin .wrap #tab-integrations:not(.active) {
            display: none !important;
        }
        .country-selector { max-height: 300px; overflow-y: auto; border: 1px solid #ddd; padding: 10px; }
        .country-checkbox { display: inline-block; width: 200px; margin: 5px 0; }

        /* Country tags styling */
        .geoguard-country-tags {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }
        .geoguard-country-tag {
            display: inline-flex !important;
            align-items: center;
            padding: 6px 12px;
            border-radius: 16px;
            font-size: 12px;
            font-weight: 500;
            white-space: nowrap;
        }
        .geoguard-country-tag.geoguard-allowed {
            background: #e8f5e8;
            color: #2e7d32;
            border: 1px solid #46b450;
        }
        .geoguard-country-tag.geoguard-blocked {
            background: #ffeaea;
            color: #d32f2f;
            border: 1px solid #dc3232;
        }
        .geoguard-country-tag .dashicons {
            font-size: 14px;
            margin-right: 4px;
            line-height: 1;
        }

        /* Enhanced Country Selector */
        .geoguard-enhanced-selector {
            max-width: 600px;
        }

        .geoguard-enhanced-selector .geoguard-selected-tags {
            display: flex !important;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 15px;
            min-height: 40px;
            padding: 10px;
            border: 1px solid #ddd;
            border-radius: 4px;
            background: #fafafa;
        }

        .geoguard-selected-tags:empty::after {
            content: "No countries selected";
            color: #666;
            font-style: italic;
            display: flex;
            align-items: center;
        }

        .geoguard-enhanced-selector .geoguard-country-tag {
            display: inline-flex !important;
            align-items: center;
            padding: 6px 10px;
            background: #fff;
            border: 1px solid #ddd;
            border-radius: 16px;
            font-size: 13px;
            cursor: default;
            transition: all 0.2s ease;
        }

        .geoguard-country-tag:hover {
            border-color: #999;
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
        }

        .country-flag {
            margin-right: 6px;
            font-size: 14px;
        }

        .remove-tag {
            margin-left: 8px;
            color: #dc3232;
            font-weight: bold;
            cursor: pointer;
            padding: 0 4px;
            border-radius: 50%;
            line-height: 1;
        }

        .remove-tag:hover {
            background: #dc3232;
            color: white;
        }

        .geoguard-search-container {
            position: relative;
            margin-bottom: 15px;
        }

        .geoguard-country-search {
            width: 100%;
            padding: 10px 12px;
            border: 1px solid #ddd;
            border-radius: 4px;
            font-size: 14px;
        }

        .geoguard-country-search:focus {
            border-color: #0073aa;
            box-shadow: 0 0 0 1px #0073aa;
            outline: none;
        }

        .geoguard-search-results {
            position: absolute;
            top: 100%;
            left: 0;
            right: 0;
            background: white;
            border: 1px solid #ddd;
            border-top: none;
            border-radius: 0 0 4px 4px;
            max-height: 300px;
            overflow-y: auto;
            z-index: 1000;
            display: none;
        }

        .geoguard-search-results.show {
            display: block;
        }

        /* Traditional Checkbox Grid */
        .geoguard-checkbox-container {
            margin-bottom: 15px;
        }

        .geoguard-checkbox-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 10px;
            padding-bottom: 8px;
            border-bottom: 1px solid #ddd;
        }

        .geoguard-checkbox-label {
            font-weight: 600;
            color: #555;
            font-size: 13px;
            margin: 0;
        }

        .geoguard-checkbox-actions {
            display: flex;
            gap: 8px;
        }

        .geoguard-enhanced-selector .geoguard-checkbox-grid {
            max-height: 300px;
            overflow-y: auto;
            border: 1px solid #ddd;
            border-radius: 4px;
            padding: 15px;
            background: #f9f9f9;
            display: grid !important;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 8px;
        }

        .geoguard-country-checkbox {
            display: flex;
            align-items: center;
            padding: 6px 8px;
            margin: 0;
            cursor: pointer;
            border-radius: 3px;
            transition: background-color 0.15s ease;
            font-size: 13px;
        }

        .geoguard-country-checkbox:hover {
            background-color: #e8f4f8;
        }

        .geoguard-country-checkbox input[type="checkbox"] {
            margin: 0 8px 0 0;
        }

        .geoguard-country-checkbox .country-flag {
            margin-right: 6px;
            font-size: 14px;
        }

        .geoguard-country-checkbox .country-code {
            margin-left: 4px;
            color: #666;
            font-size: 11px;
        }

        .country-result {
            padding: 10px 12px;
            cursor: pointer;
            border-bottom: 1px solid #f0f0f1;
            display: flex;
            align-items: center;
            transition: background-color 0.15s ease;
        }

        .country-result:hover {
            background: #f0f0f1;
        }

        .country-result.selected {
            background: #e8f4f9;
            color: #0073aa;
        }

        .country-result .country-flag {
            margin-right: 8px;
        }

        .country-result .country-code {
            margin-left: auto;
            font-size: 12px;
            color: #666;
        }

        .geoguard-search-results .no-results {
            padding: 15px;
            text-align: center;
            color: #666;
            font-style: italic;
        }

        /* Mobile optimization */
        @media (max-width: 768px) {
            .geoguard-enhanced-selector {
                max-width: 100%;
            }

            .geoguard-selected-tags {
                padding: 8px;
            }

            .geoguard-country-tag {
                font-size: 12px;
                padding: 4px 8px;
            }
        }

        /* Strategy and result badges */
        .strategy-badge, .result-badge {
            padding: 2px 8px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: bold;
            text-transform: uppercase;
        }
        .strategy-allowlist { background: #e6f3ff; color: #0073aa; }
        .strategy-blocklist { background: #ffe6e6; color: #d63638; }
        .result-allowed { background: #e6ffe6; color: #46b450; }
        .result-blocked { background: #ffe6e6; color: #d63638; }
        .result-error { background: #fff3cd; color: #856404; }
        .result-rate_limited { background: #f0f0f1; color: #646970; }
        </style>
        <?php
    }

    /**
     * Activity logs page.
     */
    public function logs_page(): void
    {
        // Handle logging settings form submission
        if (isset($_POST['save_logging_settings'])) {
            if (check_admin_referer('form_geoguard_logging_settings', 'form_geoguard_logging_nonce') &&
                current_user_can('manage_options')) {
                $enable_logging     = isset($_POST['form_geoguard_enable_logging']) ? 1 : 0;
                $log_retention_days = (int) ($_POST['form_geoguard_log_retention_days'] ?? 30);
                $log_retention_days = max(1, min(365, $log_retention_days));

                update_option('form_geoguard_enable_logging', $enable_logging);
                update_option('form_geoguard_log_retention_days', $log_retention_days);

                add_settings_error('form_geoguard_logs', 'logging_settings_updated', __('Logging settings updated successfully.', 'form-geoguard'), 'updated');
            }
        }

        $logger = Form_GeoGuard_Logger::get_instance();

        // Handle actions
        if (isset($_POST['action'])) {
            if ($_POST['action'] === 'clear_logs' && wp_verify_nonce($_POST['_wpnonce'], 'form_geoguard_clear_logs')) {
                $logger->clear_logs();
                add_settings_error('form_geoguard_logs', 'logs_cleared', __('All logs have been cleared.', 'form-geoguard'), 'updated');
            } elseif ($_POST['action'] === 'export_logs' && wp_verify_nonce($_POST['_wpnonce'], 'form_geoguard_export_logs')) {
                $this->export_logs_csv();

                return;
            }
        }

        // Get filter parameters
        $filters = [
            'per_page'     => 50,
            'page'         => isset($_GET['paged']) ? max(1, intval($_GET['paged'])) : 1,
            'result'       => isset($_GET['result']) ? sanitize_text_field($_GET['result']) : '',
            'country_code' => isset($_GET['country']) ? sanitize_text_field($_GET['country']) : '',
            'form_type'    => isset($_GET['form_type']) ? sanitize_text_field($_GET['form_type']) : '',
            'date_from'    => isset($_GET['date_from']) ? sanitize_text_field($_GET['date_from']) : '',
            'date_to'      => isset($_GET['date_to']) ? sanitize_text_field($_GET['date_to']) : '',
            'search'       => isset($_GET['search']) ? sanitize_text_field($_GET['search']) : '',
        ];

        $logs_data = $logger->get_logs($filters);
        $stats     = $logger->get_stats();

        ?>
        <div class="wrap">
            <h1><?= esc_html(get_admin_page_title()); ?></h1>

            <?php settings_errors('form_geoguard_logs'); ?>

            <!-- Logging Settings -->
            <div class="geoguard-logging-settings" style="background: #fff; padding: 20px; border: 1px solid #ccd0d4; margin: 20px 0; border-radius: 4px;">
                <form method="post" action="">
                    <?php wp_nonce_field('form_geoguard_logging_settings', 'form_geoguard_logging_nonce'); ?>

                    <h3 style="margin: 0 0 15px 0;"><?php _e('Activity Logging Settings', 'form-geoguard'); ?></h3>

                    <table class="form-table" style="margin: 0;">
                        <tr>
                            <th scope="row" style="width: 180px;"><?php _e('Enable Logging', 'form-geoguard'); ?></th>
                            <td>
                                <fieldset>
                                    <label>
                                        <input type="checkbox" name="form_geoguard_enable_logging" value="1" <?php checked(get_option('form_geoguard_enable_logging', 0)); ?> />
                                        <?php _e('Enable detailed activity logging', 'form-geoguard'); ?>
                                    </label>
                                    <p class="description"><?php _e('Log all form submission checks (allowed and blocked). IP addresses are anonymized for GDPR compliance.', 'form-geoguard'); ?></p>
                                </fieldset>
                            </td>
                        </tr>
                        <tr class="logging-retention-row" style="<?= get_option('form_geoguard_enable_logging', 0) ? '' : 'display:none;'; ?>">
                            <th scope="row"><?php _e('Log Retention', 'form-geoguard'); ?></th>
                            <td>
                                <input type="number" name="form_geoguard_log_retention_days" value="<?= esc_attr(get_option('form_geoguard_log_retention_days', 30)); ?>" min="1" max="365" style="width: 80px;" />
                                <span><?php _e('days', 'form-geoguard'); ?></span>
                                <p class="description"><?php _e('Logs older than this will be automatically deleted (default: 30 days)', 'form-geoguard'); ?></p>
                            </td>
                        </tr>
                    </table>

                    <p class="submit" style="margin: 15px 0 0 0;">
                        <input type="submit" name="save_logging_settings" class="button button-primary" value="<?php _e('Save Logging Settings', 'form-geoguard'); ?>" />
                    </p>
                </form>
            </div>

            <?php if (! get_option('form_geoguard_enable_logging', 0)) { ?>
                <div class="notice notice-warning">
                    <p><?php _e('Activity logging is currently disabled. Enable it above to start collecting logs.', 'form-geoguard'); ?></p>
                </div>
            <?php } ?>

            <!-- Statistics Dashboard -->
            <div class="geoguard-stats-dashboard" style="display: flex; gap: 20px; margin: 20px 0;">
                <div class="geoguard-stat-box" style="background: #fff; padding: 20px; border: 1px solid #ccd0d4; border-radius: 4px; flex: 1;">
                    <h3 style="margin: 0 0 10px 0;"><?php _e('Total Checks', 'form-geoguard'); ?></h3>
                    <p style="font-size: 24px; font-weight: bold; margin: 0; color: #0073aa;"><?= number_format($stats['total_logs']); ?></p>
                </div>
                <div class="geoguard-stat-box" style="background: #fff; padding: 20px; border: 1px solid #ccd0d4; border-radius: 4px; flex: 1;">
                    <h3 style="margin: 0 0 10px 0;"><?php _e('Allowed', 'form-geoguard'); ?></h3>
                    <p style="font-size: 24px; font-weight: bold; margin: 0; color: #46b450;"><?= number_format($stats['by_result']['allowed'] ?? 0); ?></p>
                </div>
                <div class="geoguard-stat-box" style="background: #fff; padding: 20px; border: 1px solid #ccd0d4; border-radius: 4px; flex: 1;">
                    <h3 style="margin: 0 0 10px 0;"><?php _e('Blocked', 'form-geoguard'); ?></h3>
                    <p style="font-size: 24px; font-weight: bold; margin: 0; color: #dc3232;"><?= number_format($stats['by_result']['blocked'] ?? 0); ?></p>
                </div>
                <div class="geoguard-stat-box" style="background: #fff; padding: 20px; border: 1px solid #ccd0d4; border-radius: 4px; flex: 1;">
                    <h3 style="margin: 0 0 10px 0;"><?php _e('Last 24h', 'form-geoguard'); ?></h3>
                    <p style="font-size: 24px; font-weight: bold; margin: 0; color: #0073aa;"><?= number_format($stats['recent_activity']); ?></p>
                </div>
            </div>

            <!-- Filters -->
            <div class="geoguard-filters" style="background: #fff; padding: 15px; border: 1px solid #ccd0d4; margin: 20px 0;">
                <form method="get">
                    <input type="hidden" name="page" value="form-geoguard-logs" />

                    <div style="display: flex; gap: 10px; flex-wrap: wrap; align-items: end;">
                        <div>
                            <label><?php _e('Search', 'form-geoguard'); ?></label><br>
                            <input type="text" name="search" value="<?= esc_attr($filters['search']); ?>" placeholder="<?php _e('Form title, country...', 'form-geoguard'); ?>" />
                        </div>

                        <div>
                            <label><?php _e('Result', 'form-geoguard'); ?></label><br>
                            <select name="result">
                                <option value=""><?php _e('All Results', 'form-geoguard'); ?></option>
                                <option value="allowed" <?php selected($filters['result'], 'allowed'); ?>><?php _e('Allowed', 'form-geoguard'); ?></option>
                                <option value="blocked" <?php selected($filters['result'], 'blocked'); ?>><?php _e('Blocked', 'form-geoguard'); ?></option>
                                <option value="error" <?php selected($filters['result'], 'error'); ?>><?php _e('Error', 'form-geoguard'); ?></option>
                                <option value="rate_limited" <?php selected($filters['result'], 'rate_limited'); ?>><?php _e('Rate Limited', 'form-geoguard'); ?></option>
                            </select>
                        </div>

                        <div>
                            <label><?php _e('Form Type', 'form-geoguard'); ?></label><br>
                            <select name="form_type">
                                <option value=""><?php _e('All Types', 'form-geoguard'); ?></option>
                                <option value="contact_form_7" <?php selected($filters['form_type'], 'contact_form_7'); ?>><?php _e('Contact Form 7', 'form-geoguard'); ?></option>
                                <option value="gravity_forms" <?php selected($filters['form_type'], 'gravity_forms'); ?>><?php _e('Gravity Forms', 'form-geoguard'); ?></option>
                                <option value="generic" <?php selected($filters['form_type'], 'generic'); ?>><?php _e('Generic', 'form-geoguard'); ?></option>
                            </select>
                        </div>

                        <div>
                            <label><?php _e('Date From', 'form-geoguard'); ?></label><br>
                            <input type="date" name="date_from" value="<?= esc_attr($filters['date_from']); ?>" />
                        </div>

                        <div>
                            <label><?php _e('Date To', 'form-geoguard'); ?></label><br>
                            <input type="date" name="date_to" value="<?= esc_attr($filters['date_to']); ?>" />
                        </div>

                        <div>
                            <button type="submit" class="button"><?php _e('Filter', 'form-geoguard'); ?></button>
                            <a href="<?= admin_url('options-general.php?page=form-geoguard-logs'); ?>" class="button"><?php _e('Reset', 'form-geoguard'); ?></a>
                        </div>
                    </div>
                </form>
            </div>

            <!-- Actions -->
            <div class="geoguard-actions" style="margin: 20px 0;">
                <form method="post" style="display: inline;">
                    <?php wp_nonce_field('form_geoguard_export_logs'); ?>
                    <input type="hidden" name="action" value="export_logs" />
                    <button type="submit" class="button"><?php _e('Export CSV', 'form-geoguard'); ?></button>
                </form>

                <form method="post" style="display: inline; margin-left: 10px;" onsubmit="return confirm('<?php _e('Are you sure you want to clear all logs?', 'form-geoguard'); ?>')">
                    <?php wp_nonce_field('form_geoguard_clear_logs'); ?>
                    <input type="hidden" name="action" value="clear_logs" />
                    <button type="submit" class="button button-secondary"><?php _e('Clear All Logs', 'form-geoguard'); ?></button>
                </form>
            </div>

            <!-- Logs Table -->
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th><?php _e('Date/Time', 'form-geoguard'); ?></th>
                        <th><?php _e('IP Address', 'form-geoguard'); ?></th>
                        <th><?php _e('Country', 'form-geoguard'); ?></th>
                        <th><?php _e('Form', 'form-geoguard'); ?></th>
                        <th><?php _e('Strategy', 'form-geoguard'); ?></th>
                        <th><?php _e('Result', 'form-geoguard'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($logs_data['logs'])) { ?>
                        <tr>
                            <td colspan="6" style="text-align: center; padding: 20px;">
                                <?php _e('No logs found.', 'form-geoguard'); ?>
                            </td>
                        </tr>
                    <?php } else { ?>
                        <?php foreach ($logs_data['logs'] as $log) { ?>
                            <tr>
                                <td>
                                    <?= esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($log->timestamp))); ?>
                                </td>
                                <td>
                                    <code><?= esc_html($log->anonymized_ip); ?></code>
                                </td>
                                <td>
                                    <?php if ($log->country_code) { ?>
                                        <span class="flag-icon"><?= esc_html($log->country_code); ?></span>
                                        <?= esc_html($log->country_name ?: $log->country_code); ?>
                                    <?php } else { ?>
                                        <span style="color: #666;"><?php _e('Unknown', 'form-geoguard'); ?></span>
                                    <?php } ?>
                                </td>
                                <td>
                                    <strong><?= esc_html($log->form_title); ?></strong><br>
                                    <small style="color: #666;">
                                        <?= esc_html(ucwords(str_replace('_', ' ', $log->form_type))); ?>
                                        <?php if ($log->form_id) { ?>
                                            (ID: <?= esc_html($log->form_id); ?>)
                                        <?php } ?>
                                    </small>
                                </td>
                                <td>
                                    <span class="strategy-badge strategy-<?= esc_attr($log->strategy); ?>">
                                        <?= esc_html(ucfirst($log->strategy)); ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="result-badge result-<?= esc_attr($log->result); ?>">
                                        <?php
                                        switch ($log->result) {
                                            case 'allowed':
                                                echo '✅ ' . __('Allowed', 'form-geoguard');
                                                break;
                                            case 'blocked':
                                                echo '🚫 ' . __('Blocked', 'form-geoguard');
                                                break;
                                            case 'error':
                                                echo '⚠️ ' . __('Error', 'form-geoguard');
                                                break;
                                            case 'rate_limited':
                                                echo '⏱️ ' . __('Rate Limited', 'form-geoguard');
                                                break;
                                        }
                            ?>
                                    </span>
                                </td>
                            </tr>
                        <?php } ?>
                    <?php } ?>
                </tbody>
            </table>

            <!-- Pagination -->
            <?php if ($logs_data['total_pages'] > 1) { ?>
                <div class="tablenav">
                    <div class="tablenav-pages">
                        <?php
                        $pagination_args = [
                            'base'      => add_query_arg('paged', '%#%'),
                            'format'    => '',
                            'prev_text' => __('&laquo; Previous'),
                            'next_text' => __('Next &raquo;'),
                            'total'     => $logs_data['total_pages'],
                            'current'   => $logs_data['current_page'],
                        ];
                echo paginate_links($pagination_args);
                ?>
                    </div>
                </div>
            <?php } ?>
        </div>

        <?php
    }

    /**
     * Handle AJAX country search for enhanced country selector.
     */
    public function handle_country_search(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(__('Permission denied', 'form-geoguard'), '', 403);
        }

        check_ajax_referer('form_geoguard_country_search', 'nonce');

        $search_term = sanitize_text_field($_POST['search'] ?? '');
        $selected    = array_map(fn ($item) => sanitize_text_field($item), $_POST['selected'] ?? []);

        $countries = $this->get_country_list();
        $results   = [];

        // Filter countries based on search term
        foreach ($countries as $code => $name) {
            if (empty($search_term) ||
                stripos($name, $search_term) !== false ||
                stripos($code, $search_term) !== false) {
                $results[] = [
                    'code'     => $code,
                    'name'     => $name,
                    'selected' => in_array($code, $selected),
                ];
            }
        }

        // Sort results: selected first, then alphabetically
        usort($results, function ($a, $b) {
            if ($a['selected'] && ! $b['selected']) {
                return -1;
            }

            if (! $a['selected'] && $b['selected']) {
                return 1;
            }

            return strcmp($a['name'], $b['name']);
        });

        // Limit results for performance
        $results = array_slice($results, 0, 50);

        wp_send_json_success($results);
    }

    private function handle_database_update(): void
    {
        if (! check_admin_referer('form_geoguard_update_db')) {
            wp_die(__('Security check failed', 'form-geoguard'));
        }

        $geo_detector = new Form_GeoGuard_Geo_Detector();
        $success      = $geo_detector->update_ip_database();

        if ($success) {
            add_settings_error(
                'form_geoguard_messages',
                'database_updated',
                __('IP geolocation database updated successfully.', 'form-geoguard'),
                'updated'
            );
        } else {
            add_settings_error(
                'form_geoguard_messages',
                'database_update_failed',
                __('Failed to update IP geolocation database. Please check the error log.', 'form-geoguard'),
                'error'
            );
        }

        wp_redirect(admin_url('options-general.php?page=form-geoguard'));
        exit;
    }

    private function handle_database_clear(): void
    {
        if (! check_admin_referer('form_geoguard_clear_db')) {
            wp_die(__('Security check failed', 'form-geoguard'));
        }

        global $wpdb;
        $wpdb->query("TRUNCATE TABLE {$wpdb->prefix}form_geoguard_ip_ranges");

        add_settings_error(
            'form_geoguard_messages',
            'database_cleared',
            __('IP geolocation database cleared successfully.', 'form-geoguard'),
            'updated'
        );

        wp_redirect(admin_url('options-general.php?page=form-geoguard'));
        exit;
    }


    private function handle_create_logs_table(): void
    {
        if (! check_admin_referer('form_geoguard_create_logs_table')) {
            wp_die(__('Security check failed', 'form-geoguard'));
        }

        Form_GeoGuard_Logger::create_table();

        add_settings_error(
            'form_geoguard_messages',
            'logs_table_created',
            __('Activity logs table created successfully.', 'form-geoguard'),
            'updated'
        );

        wp_redirect(admin_url('options-general.php?page=form-geoguard'));
        exit;
    }

    private function render_enhanced_country_selector($name, $selected, $countries): void
    {
        $selected_countries = [];

        foreach ($selected as $code) {
            if (isset($countries[$code])) {
                $selected_countries[] = [
                    'code' => $code,
                    'name' => $countries[$code],
                ];
            }
        }
        ?>

        <div class="geoguard-enhanced-selector" data-name="<?= esc_attr($name); ?>">
            <!-- Selected Countries Tags -->
            <div class="geoguard-selected-tags" id="selected-<?= esc_attr($name); ?>">
                <?php foreach ($selected_countries as $country) { ?>
                    <span class="geoguard-country-tag" data-code="<?= esc_attr($country['code']); ?>">
                        <span class="country-flag"><?= $this->get_country_flag($country['code']); ?></span>
                        <span class="country-name"><?= esc_html($country['name']); ?></span>
                        <span class="remove-tag" title="<?php _e('Remove country', 'form-geoguard'); ?>">&times;</span>
                        <input type="hidden" name="<?= esc_attr($name); ?>[]" value="<?= esc_attr($country['code']); ?>">
                    </span>
                <?php } ?>
            </div>

            <!-- Search Input -->
            <div class="geoguard-search-container">
                <input type="text"
                       class="geoguard-country-search"
                       placeholder="<?php _e('Search countries...', 'form-geoguard'); ?>"
                       autocomplete="off">
                <div class="geoguard-search-results" id="results-<?= esc_attr($name); ?>"></div>
            </div>

            <!-- Traditional Checkbox Grid -->
            <div class="geoguard-checkbox-container">
                <div class="geoguard-checkbox-header">
                    <label class="geoguard-checkbox-label">
                        <?php _e('Or select from all countries:', 'form-geoguard'); ?>
                    </label>
                    <div class="geoguard-checkbox-actions">
                        <button type="button" class="button button-small geoguard-select-all"><?php _e('Select All', 'form-geoguard'); ?></button>
                        <button type="button" class="button button-small geoguard-deselect-all"><?php _e('Deselect All', 'form-geoguard'); ?></button>
                    </div>
                </div>
                <div class="geoguard-checkbox-grid">
                    <?php foreach ($countries as $code => $country_name) { ?>
                        <label class="geoguard-country-checkbox" data-code="<?= esc_attr($code); ?>">
                            <input type="checkbox"
                                   value="<?= esc_attr($code); ?>"
                                   <?= in_array($code, $selected) ? 'checked style="display:none;"' : ''; ?> />
                            <span class="country-flag"><?= $this->get_country_flag($code); ?></span>
                            <span class="country-name"><?= esc_html($country_name); ?></span>
                            <span class="country-code">(<?= esc_html($code); ?>)</span>
                        </label>
                    <?php } ?>
                </div>
            </div>

            <!-- Fallback for non-JS users -->
            <noscript>
                <div class="geoguard-fallback">
                    <p><?php _e('JavaScript is required for the enhanced country selector. Please enable JavaScript or use the basic selector below:', 'form-geoguard'); ?></p>
                    <?php $this->render_country_selector($name, $selected, $countries); ?>
                </div>
            </noscript>
        </div>

        <?php
    }

    private function render_country_selector($name, $selected, $countries): void
    {
        ?>
        <div class="country-selector">
            <p>
                <button type="button" id="select-all-<?= $name; ?>" class="button button-small"><?php _e('Select All', 'form-geoguard'); ?></button>
                <button type="button" id="deselect-all-<?= $name; ?>" class="button button-small"><?php _e('Deselect All', 'form-geoguard'); ?></button>
            </p>
            <?php foreach ($countries as $code => $country_name) { ?>
                <label class="country-checkbox">
                    <input type="checkbox" name="<?= $name; ?>[]" value="<?= esc_attr($code); ?>" <?php checked(in_array($code, $selected)); ?> />
                    <?= esc_html($country_name); ?> (<?= esc_html($code); ?>)
                </label>
            <?php } ?>
        </div>

        <?php
    }

    private function save_settings(): void
    {
        // Security check: Verify user has proper capabilities
        if (! current_user_can('manage_options')) {
            wp_die(__('Sorry, you are not allowed to manage options for this site.', 'form-geoguard'));
        }

        $mode = sanitize_text_field($_POST['form_geoguard_mode'] ?? 'allowlist');
        // Only allow enabling integrations if the corresponding plugin is active
        $enable_cf7            = (isset($_POST['form_geoguard_enable_cf7']) && is_plugin_active('contact-form-7/wp-contact-form-7.php')) ? 1 : 0;
        $enable_gf             = (isset($_POST['form_geoguard_enable_gf']) && class_exists('GFForms')) ? 1 : 0;
        $gf_entry_action       = sanitize_text_field($_POST['form_geoguard_gf_entry_action'] ?? 'spam');
        $enable_wpforms        = (isset($_POST['form_geoguard_enable_wpforms']) && (class_exists('WPForms') || function_exists('wpforms'))) ? 1 : 0;
        $enable_ninjaforms     = (isset($_POST['form_geoguard_enable_ninjaforms']) && is_plugin_active('ninja-forms/ninja-forms.php')) ? 1 : 0;
        $enable_forminator     = (isset($_POST['form_geoguard_enable_forminator']) && is_plugin_active('forminator/forminator.php')) ? 1 : 0;
        $log_blocked           = isset($_POST['form_geoguard_log_blocked_attempts']) ? 1 : 0;
        $block_cloud_providers = isset($_POST['form_geoguard_block_cloud_providers']) ? 1 : 0;
        $enable_email_filtering = isset($_POST['form_geoguard_enable_email_filtering']) ? 1 : 0;

        // Handle email patterns array
        $email_patterns = [];

        if (isset($_POST['form_geoguard_blocked_email_patterns']) && is_array($_POST['form_geoguard_blocked_email_patterns'])) {
            $email_patterns = array_map(fn ($item) => sanitize_text_field($item), $_POST['form_geoguard_blocked_email_patterns']);
            $email_patterns = array_filter($email_patterns); // Remove empty patterns
        }

        // Validate GF entry action
        $valid_gf_actions = ['discard', 'spam', 'trash'];

        if (! in_array($gf_entry_action, $valid_gf_actions)) {
            $gf_entry_action = 'spam'; // Default fallback
        }

        $allowed_countries = array_map(fn ($item) => sanitize_text_field($item), $_POST['form_geoguard_allowed_countries'] ?? []);
        $blocked_countries = array_map(fn ($item) => sanitize_text_field($item), $_POST['form_geoguard_blocked_countries'] ?? []);

        update_option('form_geoguard_mode', $mode);
        update_option('form_geoguard_enable_cf7', $enable_cf7);
        update_option('form_geoguard_enable_gf', $enable_gf);
        update_option('form_geoguard_gf_entry_action', $gf_entry_action);
        update_option('form_geoguard_enable_wpforms', $enable_wpforms);
        update_option('form_geoguard_enable_ninjaforms', $enable_ninjaforms);
        update_option('form_geoguard_enable_forminator', $enable_forminator);
        update_option('form_geoguard_log_blocked_attempts', $log_blocked);
        update_option('form_geoguard_block_cloud_providers', $block_cloud_providers);
        update_option('form_geoguard_enable_email_filtering', $enable_email_filtering);
        update_option('form_geoguard_blocked_email_patterns', $email_patterns);
        update_option('form_geoguard_allowed_countries', $allowed_countries);
        update_option('form_geoguard_blocked_countries', $blocked_countries);
    }

    private function get_country_list()
    {
        return [
            'AD' => __('Andorra', 'form-geoguard'),
            'AE' => __('United Arab Emirates', 'form-geoguard'),
            'AF' => __('Afghanistan', 'form-geoguard'),
            'AG' => __('Antigua and Barbuda', 'form-geoguard'),
            'AI' => __('Anguilla', 'form-geoguard'),
            'AL' => __('Albania', 'form-geoguard'),
            'AM' => __('Armenia', 'form-geoguard'),
            'AO' => __('Angola', 'form-geoguard'),
            'AQ' => __('Antarctica', 'form-geoguard'),
            'AR' => __('Argentina', 'form-geoguard'),
            'AS' => __('American Samoa', 'form-geoguard'),
            'AT' => __('Austria', 'form-geoguard'),
            'AU' => __('Australia', 'form-geoguard'),
            'AW' => __('Aruba', 'form-geoguard'),
            'AX' => __('Åland Islands', 'form-geoguard'),
            'AZ' => __('Azerbaijan', 'form-geoguard'),
            'BA' => __('Bosnia and Herzegovina', 'form-geoguard'),
            'BB' => __('Barbados', 'form-geoguard'),
            'BD' => __('Bangladesh', 'form-geoguard'),
            'BE' => __('Belgium', 'form-geoguard'),
            'BF' => __('Burkina Faso', 'form-geoguard'),
            'BG' => __('Bulgaria', 'form-geoguard'),
            'BH' => __('Bahrain', 'form-geoguard'),
            'BI' => __('Burundi', 'form-geoguard'),
            'BJ' => __('Benin', 'form-geoguard'),
            'BL' => __('Saint Barthélemy', 'form-geoguard'),
            'BM' => __('Bermuda', 'form-geoguard'),
            'BN' => __('Brunei', 'form-geoguard'),
            'BO' => __('Bolivia', 'form-geoguard'),
            'BQ' => __('Caribbean Netherlands', 'form-geoguard'),
            'BR' => __('Brazil', 'form-geoguard'),
            'BS' => __('Bahamas', 'form-geoguard'),
            'BT' => __('Bhutan', 'form-geoguard'),
            'BV' => __('Bouvet Island', 'form-geoguard'),
            'BW' => __('Botswana', 'form-geoguard'),
            'BY' => __('Belarus', 'form-geoguard'),
            'BZ' => __('Belize', 'form-geoguard'),
            'CA' => __('Canada', 'form-geoguard'),
            'CC' => __('Cocos Islands', 'form-geoguard'),
            'CD' => __('Democratic Republic of the Congo', 'form-geoguard'),
            'CF' => __('Central African Republic', 'form-geoguard'),
            'CG' => __('Republic of the Congo', 'form-geoguard'),
            'CH' => __('Switzerland', 'form-geoguard'),
            'CI' => __('Ivory Coast', 'form-geoguard'),
            'CK' => __('Cook Islands', 'form-geoguard'),
            'CL' => __('Chile', 'form-geoguard'),
            'CM' => __('Cameroon', 'form-geoguard'),
            'CN' => __('China', 'form-geoguard'),
            'CO' => __('Colombia', 'form-geoguard'),
            'CR' => __('Costa Rica', 'form-geoguard'),
            'CU' => __('Cuba', 'form-geoguard'),
            'CV' => __('Cape Verde', 'form-geoguard'),
            'CW' => __('Curaçao', 'form-geoguard'),
            'CX' => __('Christmas Island', 'form-geoguard'),
            'CY' => __('Cyprus', 'form-geoguard'),
            'CZ' => __('Czech Republic', 'form-geoguard'),
            'DE' => __('Germany', 'form-geoguard'),
            'DJ' => __('Djibouti', 'form-geoguard'),
            'DK' => __('Denmark', 'form-geoguard'),
            'DM' => __('Dominica', 'form-geoguard'),
            'DO' => __('Dominican Republic', 'form-geoguard'),
            'DZ' => __('Algeria', 'form-geoguard'),
            'EC' => __('Ecuador', 'form-geoguard'),
            'EE' => __('Estonia', 'form-geoguard'),
            'EG' => __('Egypt', 'form-geoguard'),
            'EH' => __('Western Sahara', 'form-geoguard'),
            'ER' => __('Eritrea', 'form-geoguard'),
            'ES' => __('Spain', 'form-geoguard'),
            'ET' => __('Ethiopia', 'form-geoguard'),
            'FI' => __('Finland', 'form-geoguard'),
            'FJ' => __('Fiji', 'form-geoguard'),
            'FK' => __('Falkland Islands', 'form-geoguard'),
            'FM' => __('Micronesia', 'form-geoguard'),
            'FO' => __('Faroe Islands', 'form-geoguard'),
            'FR' => __('France', 'form-geoguard'),
            'GA' => __('Gabon', 'form-geoguard'),
            'GB' => __('United Kingdom', 'form-geoguard'),
            'GD' => __('Grenada', 'form-geoguard'),
            'GE' => __('Georgia', 'form-geoguard'),
            'GF' => __('French Guiana', 'form-geoguard'),
            'GG' => __('Guernsey', 'form-geoguard'),
            'GH' => __('Ghana', 'form-geoguard'),
            'GI' => __('Gibraltar', 'form-geoguard'),
            'GL' => __('Greenland', 'form-geoguard'),
            'GM' => __('Gambia', 'form-geoguard'),
            'GN' => __('Guinea', 'form-geoguard'),
            'GP' => __('Guadeloupe', 'form-geoguard'),
            'GQ' => __('Equatorial Guinea', 'form-geoguard'),
            'GR' => __('Greece', 'form-geoguard'),
            'GS' => __('South Georgia', 'form-geoguard'),
            'GT' => __('Guatemala', 'form-geoguard'),
            'GU' => __('Guam', 'form-geoguard'),
            'GW' => __('Guinea-Bissau', 'form-geoguard'),
            'GY' => __('Guyana', 'form-geoguard'),
            'HK' => __('Hong Kong', 'form-geoguard'),
            'HM' => __('Heard Island', 'form-geoguard'),
            'HN' => __('Honduras', 'form-geoguard'),
            'HR' => __('Croatia', 'form-geoguard'),
            'HT' => __('Haiti', 'form-geoguard'),
            'HU' => __('Hungary', 'form-geoguard'),
            'ID' => __('Indonesia', 'form-geoguard'),
            'IE' => __('Ireland', 'form-geoguard'),
            'IL' => __('Israel', 'form-geoguard'),
            'IM' => __('Isle of Man', 'form-geoguard'),
            'IN' => __('India', 'form-geoguard'),
            'IO' => __('British Indian Ocean Territory', 'form-geoguard'),
            'IQ' => __('Iraq', 'form-geoguard'),
            'IR' => __('Iran', 'form-geoguard'),
            'IS' => __('Iceland', 'form-geoguard'),
            'IT' => __('Italy', 'form-geoguard'),
            'JE' => __('Jersey', 'form-geoguard'),
            'JM' => __('Jamaica', 'form-geoguard'),
            'JO' => __('Jordan', 'form-geoguard'),
            'JP' => __('Japan', 'form-geoguard'),
            'KE' => __('Kenya', 'form-geoguard'),
            'KG' => __('Kyrgyzstan', 'form-geoguard'),
            'KH' => __('Cambodia', 'form-geoguard'),
            'KI' => __('Kiribati', 'form-geoguard'),
            'KM' => __('Comoros', 'form-geoguard'),
            'KN' => __('Saint Kitts and Nevis', 'form-geoguard'),
            'KP' => __('North Korea', 'form-geoguard'),
            'KR' => __('South Korea', 'form-geoguard'),
            'KW' => __('Kuwait', 'form-geoguard'),
            'KY' => __('Cayman Islands', 'form-geoguard'),
            'KZ' => __('Kazakhstan', 'form-geoguard'),
            'LA' => __('Laos', 'form-geoguard'),
            'LB' => __('Lebanon', 'form-geoguard'),
            'LC' => __('Saint Lucia', 'form-geoguard'),
            'LI' => __('Liechtenstein', 'form-geoguard'),
            'LK' => __('Sri Lanka', 'form-geoguard'),
            'LR' => __('Liberia', 'form-geoguard'),
            'LS' => __('Lesotho', 'form-geoguard'),
            'LT' => __('Lithuania', 'form-geoguard'),
            'LU' => __('Luxembourg', 'form-geoguard'),
            'LV' => __('Latvia', 'form-geoguard'),
            'LY' => __('Libya', 'form-geoguard'),
            'MA' => __('Morocco', 'form-geoguard'),
            'MC' => __('Monaco', 'form-geoguard'),
            'MD' => __('Moldova', 'form-geoguard'),
            'ME' => __('Montenegro', 'form-geoguard'),
            'MF' => __('Saint Martin', 'form-geoguard'),
            'MG' => __('Madagascar', 'form-geoguard'),
            'MH' => __('Marshall Islands', 'form-geoguard'),
            'MK' => __('North Macedonia', 'form-geoguard'),
            'ML' => __('Mali', 'form-geoguard'),
            'MM' => __('Myanmar', 'form-geoguard'),
            'MN' => __('Mongolia', 'form-geoguard'),
            'MO' => __('Macao', 'form-geoguard'),
            'MP' => __('Northern Mariana Islands', 'form-geoguard'),
            'MQ' => __('Martinique', 'form-geoguard'),
            'MR' => __('Mauritania', 'form-geoguard'),
            'MS' => __('Montserrat', 'form-geoguard'),
            'MT' => __('Malta', 'form-geoguard'),
            'MU' => __('Mauritius', 'form-geoguard'),
            'MV' => __('Maldives', 'form-geoguard'),
            'MW' => __('Malawi', 'form-geoguard'),
            'MX' => __('Mexico', 'form-geoguard'),
            'MY' => __('Malaysia', 'form-geoguard'),
            'MZ' => __('Mozambique', 'form-geoguard'),
            'NA' => __('Namibia', 'form-geoguard'),
            'NC' => __('New Caledonia', 'form-geoguard'),
            'NE' => __('Niger', 'form-geoguard'),
            'NF' => __('Norfolk Island', 'form-geoguard'),
            'NG' => __('Nigeria', 'form-geoguard'),
            'NI' => __('Nicaragua', 'form-geoguard'),
            'NL' => __('Netherlands', 'form-geoguard'),
            'NO' => __('Norway', 'form-geoguard'),
            'NP' => __('Nepal', 'form-geoguard'),
            'NR' => __('Nauru', 'form-geoguard'),
            'NU' => __('Niue', 'form-geoguard'),
            'NZ' => __('New Zealand', 'form-geoguard'),
            'OM' => __('Oman', 'form-geoguard'),
            'PA' => __('Panama', 'form-geoguard'),
            'PE' => __('Peru', 'form-geoguard'),
            'PF' => __('French Polynesia', 'form-geoguard'),
            'PG' => __('Papua New Guinea', 'form-geoguard'),
            'PH' => __('Philippines', 'form-geoguard'),
            'PK' => __('Pakistan', 'form-geoguard'),
            'PL' => __('Poland', 'form-geoguard'),
            'PM' => __('Saint Pierre and Miquelon', 'form-geoguard'),
            'PN' => __('Pitcairn', 'form-geoguard'),
            'PR' => __('Puerto Rico', 'form-geoguard'),
            'PS' => __('Palestine', 'form-geoguard'),
            'PT' => __('Portugal', 'form-geoguard'),
            'PW' => __('Palau', 'form-geoguard'),
            'PY' => __('Paraguay', 'form-geoguard'),
            'QA' => __('Qatar', 'form-geoguard'),
            'RE' => __('Réunion', 'form-geoguard'),
            'RO' => __('Romania', 'form-geoguard'),
            'RS' => __('Serbia', 'form-geoguard'),
            'RU' => __('Russia', 'form-geoguard'),
            'RW' => __('Rwanda', 'form-geoguard'),
            'SA' => __('Saudi Arabia', 'form-geoguard'),
            'SB' => __('Solomon Islands', 'form-geoguard'),
            'SC' => __('Seychelles', 'form-geoguard'),
            'SD' => __('Sudan', 'form-geoguard'),
            'SE' => __('Sweden', 'form-geoguard'),
            'SG' => __('Singapore', 'form-geoguard'),
            'SH' => __('Saint Helena', 'form-geoguard'),
            'SI' => __('Slovenia', 'form-geoguard'),
            'SJ' => __('Svalbard and Jan Mayen', 'form-geoguard'),
            'SK' => __('Slovakia', 'form-geoguard'),
            'SL' => __('Sierra Leone', 'form-geoguard'),
            'SM' => __('San Marino', 'form-geoguard'),
            'SN' => __('Senegal', 'form-geoguard'),
            'SO' => __('Somalia', 'form-geoguard'),
            'SR' => __('Suriname', 'form-geoguard'),
            'SS' => __('South Sudan', 'form-geoguard'),
            'ST' => __('São Tomé and Príncipe', 'form-geoguard'),
            'SV' => __('El Salvador', 'form-geoguard'),
            'SX' => __('Sint Maarten', 'form-geoguard'),
            'SY' => __('Syria', 'form-geoguard'),
            'SZ' => __('Eswatini', 'form-geoguard'),
            'TC' => __('Turks and Caicos Islands', 'form-geoguard'),
            'TD' => __('Chad', 'form-geoguard'),
            'TF' => __('French Southern Territories', 'form-geoguard'),
            'TG' => __('Togo', 'form-geoguard'),
            'TH' => __('Thailand', 'form-geoguard'),
            'TJ' => __('Tajikistan', 'form-geoguard'),
            'TK' => __('Tokelau', 'form-geoguard'),
            'TL' => __('East Timor', 'form-geoguard'),
            'TM' => __('Turkmenistan', 'form-geoguard'),
            'TN' => __('Tunisia', 'form-geoguard'),
            'TO' => __('Tonga', 'form-geoguard'),
            'TR' => __('Turkey', 'form-geoguard'),
            'TT' => __('Trinidad and Tobago', 'form-geoguard'),
            'TV' => __('Tuvalu', 'form-geoguard'),
            'TW' => __('Taiwan', 'form-geoguard'),
            'TZ' => __('Tanzania', 'form-geoguard'),
            'UA' => __('Ukraine', 'form-geoguard'),
            'UG' => __('Uganda', 'form-geoguard'),
            'UM' => __('United States Minor Outlying Islands', 'form-geoguard'),
            'US' => __('United States', 'form-geoguard'),
            'UY' => __('Uruguay', 'form-geoguard'),
            'UZ' => __('Uzbekistan', 'form-geoguard'),
            'VA' => __('Vatican City', 'form-geoguard'),
            'VC' => __('Saint Vincent and the Grenadines', 'form-geoguard'),
            'VE' => __('Venezuela', 'form-geoguard'),
            'VG' => __('British Virgin Islands', 'form-geoguard'),
            'VI' => __('United States Virgin Islands', 'form-geoguard'),
            'VN' => __('Vietnam', 'form-geoguard'),
            'VU' => __('Vanuatu', 'form-geoguard'),
            'WF' => __('Wallis and Futuna', 'form-geoguard'),
            'WS' => __('Samoa', 'form-geoguard'),
            'YE' => __('Yemen', 'form-geoguard'),
            'YT' => __('Mayotte', 'form-geoguard'),
            'ZA' => __('South Africa', 'form-geoguard'),
            'ZM' => __('Zambia', 'form-geoguard'),
            'ZW' => __('Zimbabwe', 'form-geoguard'),
        ];
    }

    /**
     * Export logs as CSV.
     */
    private function export_logs_csv(): void
    {
        $logger      = Form_GeoGuard_Logger::get_instance();
        $csv_content = $logger->export_logs_csv();

        $filename = 'form-geoguard-logs-' . date('Y-m-d-H-i-s') . '.csv';

        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        echo $csv_content;
        exit;
    }

    /**
     * Get Contact Form 7 version for admin display.
     *
     * @return string|false CF7 version or false if not available
     */
    private function get_wpforms_version()
    {
        if (defined('WPFORMS_VERSION')) {
            return WPFORMS_VERSION;
        }

        if (class_exists('WPForms') && defined('WPForms::VERSION')) {
            return WPForms::VERSION;
        }

        // Fallback: check plugin data
        $wpforms_file = WP_PLUGIN_DIR . '/wpforms/wpforms.php';

        if (file_exists($wpforms_file)) {
            if (! function_exists('get_plugin_data')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            $plugin_data = get_plugin_data($wpforms_file);

            return $plugin_data['Version'] ?? false;
        }

        return false;
    }

    private function get_cf7_version()
    {
        // Try multiple methods to get CF7 version
        if (defined('WPCF7_VERSION')) {
            return WPCF7_VERSION;
        }

        if (class_exists('WPCF7') && defined('WPCF7::VERSION')) {
            return WPCF7::VERSION;
        }

        // Fallback: check plugin data
        $cf7_file = WP_PLUGIN_DIR . '/contact-form-7/wp-contact-form-7.php';

        if (file_exists($cf7_file)) {
            if (! function_exists('get_plugin_data')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            $plugin_data = get_plugin_data($cf7_file);

            return $plugin_data['Version'] ?? false;
        }

        return false;
    }

    /**
     * Get Ninja Forms version.
     *
     * @return string|false Version string or false if not available
     */
    private function get_ninjaforms_version()
    {
        if (! function_exists('get_plugin_data')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $plugin_file = WP_PLUGIN_DIR . '/ninja-forms/ninja-forms.php';

        if (file_exists($plugin_file)) {
            $plugin_data = get_plugin_data($plugin_file);

            return $plugin_data['Version'];
        }

        return false;
    }

    /**
     * Get Forminator version.
     *
     * @return string|false Version string or false if not available
     */
    private function get_forminator_version()
    {
        if (! function_exists('get_plugin_data')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $plugin_file = WP_PLUGIN_DIR . '/forminator/forminator.php';

        if (file_exists($plugin_file)) {
            $plugin_data = get_plugin_data($plugin_file);

            return $plugin_data['Version'];
        }

        return false;
    }

    /**
     * Render database information.
     */
    private function render_database_source_info(): void
    {
        $last_update = get_option('form_geoguard_last_db_update');

        echo '<div class="database-source-info" style="margin-top: 15px; padding: 15px; background: #f8f9fa; border-left: 4px solid #0073aa; border-radius: 3px;">';
        echo '<h4 style="margin-top: 0;">' . __('Database Information', 'form-geoguard') . '</h4>';

        echo '<p>';
        echo '<span class="dashicons dashicons-database" style="color: #2271b1; margin-right: 5px;"></span>';
        echo '<strong style="color: #2271b1;">' . __('IP Geolocation Database', 'form-geoguard') . '</strong>';
        echo '</p>';

        if ($last_update) {
            echo '<p class="description">' . sprintf(
                __('Database loaded from ip-location-db. Last updated: %s', 'form-geoguard'),
                date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($last_update))
            ) . '</p>';
        } else {
            echo '<p class="description">' . __('Database source: ip-location-db. Data is updated automatically or manually via the Update Database button.', 'form-geoguard') . '</p>';
        }

        echo '</div>';
    }

    /**
     * Render cloud provider statistics.
     *
     * @param array $cloud_stats Cloud provider statistics
     */
    private function render_cloud_provider_stats($cloud_stats): void
    {
        if (! $cloud_stats || $cloud_stats['total_ranges'] == 0) {
            return;
        }

        echo '<div class="cloud-provider-stats" style="margin-top: 15px; padding: 15px; background: #f0f6fc; border-left: 4px solid #0969da; border-radius: 3px;">';
        echo '<h4 style="margin-top: 0;">' . __('Cloud Provider Ranges', 'form-geoguard') . '</h4>';
        echo '<p><strong>' . __('Total Cloud Ranges:', 'form-geoguard') . '</strong> ' . number_format($cloud_stats['total_ranges']) . '</p>';

        if (! empty($cloud_stats['providers'])) {
            echo '<div class="provider-breakdown">';

            foreach ($cloud_stats['providers'] as $provider => $count) {
                $provider_name = $this->get_provider_display_name($provider);
                echo '<span class="provider-badge" style="display: inline-block; margin: 2px 5px 2px 0; padding: 4px 8px; background: #0969da; color: white; border-radius: 12px; font-size: 11px; font-weight: 500;">';
                echo esc_html($provider_name) . ': ' . number_format($count);
                echo '</span>';
            }
            echo '</div>';
        }

        echo '<p class="description" style="margin-top: 10px;">' . __('Cloud provider IP ranges can be used to block automated traffic from cloud hosting services.', 'form-geoguard') . '</p>';
        echo '</div>';
    }

    /**
     * Get display name for cloud provider.
     *
     * @param string $provider Provider code
     *
     * @return string Display name
     */
    private function get_provider_display_name($provider)
    {
        $names = [
            'aws'          => 'Amazon AWS',
            'gcp'          => 'Google Cloud',
            'azure'        => 'Microsoft Azure',
            'digitalocean' => 'DigitalOcean',
            'linode'       => 'Linode',
            'vultr'        => 'Vultr',
            'hetzner'      => 'Hetzner',
            'oracle'       => 'Oracle Cloud',
            'ovh'          => 'OVH Cloud',
            'scaleway'     => 'Scaleway',
            'contabo'      => 'Contabo',
        ];

        return $names[$provider] ?? ucfirst($provider);
    }

    /**
     * Render database health status indicator.
     *
     * @param Form_GeoGuard_Geo_Detector $geo_detector Geo detector instance
     */
    private function render_database_health_status($geo_detector): void
    {
        // Get database health status via reflection since the method is private
        $reflection = new ReflectionClass($geo_detector);
        $method     = $reflection->getMethod('check_database_health');
        $method->setAccessible(true);
        $health_status = $method->invoke($geo_detector);

        echo '<div class="database-health-status" style="margin-top: 15px; padding: 12px; border-radius: 4px; ';

        if ($health_status['healthy']) {
            echo 'background: #d1eddb; border-left: 4px solid #00a32a;">';
            echo '<h4 style="margin-top: 0; color: #00a32a;">';
            echo '<span class="dashicons dashicons-yes-alt" style="vertical-align: middle;"></span> ';
            echo __('Database Health: Good', 'form-geoguard');
            echo '</h4>';
            echo '<p style="margin-bottom: 0;">' . esc_html($health_status['reason']) . '</p>';

            if (isset($health_status['health_score'])) {
                echo '<p style="margin-bottom: 0;"><strong>' . __('Health Score:', 'form-geoguard') . '</strong> ' . $health_status['health_score'] . '%</p>';
            }
        } else {
            echo 'background: #fef7f0; border-left: 4px solid #dba617;">';
            echo '<h4 style="margin-top: 0; color: #dba617;">';
            echo '<span class="dashicons dashicons-warning" style="vertical-align: middle;"></span> ';
            echo __('Database Health: Needs Attention', 'form-geoguard');
            echo '</h4>';
            echo '<p style="margin-bottom: 8px;"><strong>' . __('Issue:', 'form-geoguard') . '</strong> ' . esc_html($health_status['reason']) . '</p>';

            if (! empty($health_status['suggestions'])) {
                echo '<p style="margin-bottom: 0;"><strong>' . __('Recommendations:', 'form-geoguard') . '</strong></p>';
                echo '<ul style="margin-top: 5px; margin-bottom: 0;">';

                foreach ($health_status['suggestions'] as $suggestion) {
                    switch ($suggestion) {
                        case 'emergency_recovery':
                            echo '<li>' . __('Database is empty. Try updating the database or using bundled data.', 'form-geoguard') . '</li>';
                            break;
                        case 'update_database':
                            echo '<li>' . __('Update the database to improve geolocation accuracy.', 'form-geoguard') . '</li>';
                            break;
                        case 'create_table':
                            echo '<li>' . __('Database table needs to be created.', 'form-geoguard') . '</li>';
                            break;
                        case 'consider_update':
                            echo '<li>' . __('Consider updating the database for better coverage.', 'form-geoguard') . '</li>';
                            break;
                        default:
                            echo '<li>' . esc_html($suggestion) . '</li>';
                    }
                }
                echo '</ul>';
            }
        }

        echo '</div>';
    }

    /**
     * Render email patterns input field.
     */
    private function render_email_patterns_field(): void
    {
        $patterns = get_option('form_geoguard_blocked_email_patterns', []);

        echo '<div class="email-patterns-container">';
        echo '<div class="patterns-list" id="email-patterns-list">';

        // Render existing patterns
        if (! empty($patterns)) {
            foreach ($patterns as $index => $pattern) {
                $this->render_single_pattern_field($index, $pattern);
            }
        }

        // Always show at least one empty field
        if (empty($patterns)) {
            $this->render_single_pattern_field(0, '');
        }

        echo '</div>';

        // Add pattern button
        echo '<p>';
        echo '<button type="button" class="button" id="add-email-pattern">' . __('Add Pattern', 'form-geoguard') . '</button>';
        echo '</p>';

        // Instructions
        echo '<div class="patterns-help" style="margin-top: 15px; padding: 12px; background: #f0f6fc; border-left: 4px solid #0969da; border-radius: 3px;">';
        echo '<h4 style="margin-top: 0;">' . __('Pattern Examples:', 'form-geoguard') . '</h4>';
        echo '<ul style="margin: 8px 0 0 20px;">';
        echo '<li><code>.*@tempmail\\.com</code> - ' . __('Block all emails from tempmail.com', 'form-geoguard') . '</li>';
        echo '<li><code>.*@.*\\.temp</code> - ' . __('Block all emails ending with .temp', 'form-geoguard') . '</li>';
        echo '<li><code>spam.*@.*</code> - ' . __('Block emails starting with "spam"', 'form-geoguard') . '</li>';
        echo '<li><code>.*\\+.*@.*</code> - ' . __('Block emails containing "+" character (plus addressing)', 'form-geoguard') . '</li>';
        echo '</ul>';
        echo '<p style="margin: 8px 0 0 0; font-size: 12px; color: #666;">';
        echo __('Patterns use regular expressions. Test your patterns carefully before deploying.', 'form-geoguard');
        echo '</p>';
        echo '</div>';

        echo '</div>';
    }

    /**
     * Render a single pattern input field.
     *
     * @param int $index Field index
     * @param string $value Current value
     */
    private function render_single_pattern_field($index, $value): void
    {
        echo '<div class="pattern-field" style="margin-bottom: 8px; display: flex; align-items: center; gap: 8px;">';
        echo '<input type="text" name="form_geoguard_blocked_email_patterns[]" ';
        echo 'value="' . esc_attr($value) . '" ';
        echo 'placeholder="' . esc_attr__('Enter regex pattern', 'form-geoguard') . '" ';
        echo 'class="regular-text" style="flex: 1;" />';

        if ($index > 0 || ! empty($value)) {
            echo '<button type="button" class="button remove-pattern" style="color: #dc3232;">' . __('Remove', 'form-geoguard') . '</button>';
        }
        echo '</div>';
    }

    /**
     * Convert country code to Unicode flag emoji.
     *
     * @param string $country_code ISO 3166-1 alpha-2 country code
     * @return string Unicode flag emoji or globe fallback
     */
    private function get_country_flag($country_code): string
    {
        $country_code = strtoupper(trim($country_code));

        // Handle special cases and common variations
        $special_cases = [
            'UK' => 'GB', // United Kingdom -> Great Britain
            'EN' => 'GB', // England -> Great Britain
        ];

        if (isset($special_cases[$country_code])) {
            $country_code = $special_cases[$country_code];
        }

        // Validate country code format
        if (strlen($country_code) !== 2 || !ctype_alpha($country_code)) {
            return '🌍'; // Fallback to globe
        }

        // Convert to Unicode flag emoji using Regional Indicator Symbols
        // A = U+1F1E6 (127462), B = U+1F1E7 (127463), etc.
        $flag_offset = 127397; // Base offset for Regional Indicator Symbols
        $first_char = ord($country_code[0]) + $flag_offset;
        $second_char = ord($country_code[1]) + $flag_offset;

        // Convert to UTF-8 encoded flag emoji
        $flag = mb_convert_encoding(
            '&#' . $first_char . ';&#' . $second_char . ';',
            'UTF-8',
            'HTML-ENTITIES'
        );

        return $flag ?: '🌍'; // Fallback to globe if conversion fails
    }
}
