<?php declare(strict_types=1);

/**
 * Plugin Name: Form GeoGuard
 * Plugin URI: https://github.com/supersoju/form-geoguard
 * Description: Filters form submissions based on IP geolocation for spam prevention and GDPR compliance. Prevents data collection from regions you don't serve using privacy-by-design principles.
 * Version: 1.0.0
 * Author: Soju Studios
 * Author URI: https://supersoju.com
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: form-geoguard
 * Domain Path: /languages
 * Requires at least: 5.8
 * Tested up to: 6.4
 * Requires PHP: 7.4
 * Network: false.
 */
if (! defined('ABSPATH')) {
    exit;
}

define('FORM_GEOGUARD_VERSION', '1.0.0');
define('FORM_GEOGUARD_PLUGIN_FILE', __FILE__);
define('FORM_GEOGUARD_PLUGIN_PATH', plugin_dir_path(__FILE__));
define('FORM_GEOGUARD_PLUGIN_URL', plugin_dir_url(__FILE__));

require_once FORM_GEOGUARD_PLUGIN_PATH . 'includes/class-form-geoguard.php';

function form_geoguard_init()
{
    return Form_GeoGuard::get_instance();
}

register_activation_hook(__FILE__, ['Form_GeoGuard', 'activate']);
register_deactivation_hook(__FILE__, ['Form_GeoGuard', 'deactivate']);
register_uninstall_hook(__FILE__, ['Form_GeoGuard', 'uninstall']);

add_action('plugins_loaded', 'form_geoguard_init');
