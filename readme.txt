=== Form GeoGuard ===
Contributors: supersoju
Tags: geolocation, forms, gdpr, privacy, contact-form-7, gravity-forms, wpforms, ninja-forms, forminator, ip-blocking, cloud-providers, email-filtering
Requires at least: 5.8
Tested up to: 6.4
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Filter form submissions by geolocation with GDPR compliance. Block/allow countries for Contact Form 7, Gravity Forms, WPForms, Ninja Forms, and Forminator.

== Description ==

Form GeoGuard is a WordPress plugin that filters form submissions based on IP geolocation with a strong focus on GDPR compliance. It helps businesses prevent data collection from regions they don't serve while implementing privacy-by-design principles.

**Key Features:**

* **GDPR Compliant**: IP addresses are checked and immediately discarded - no logging or storage
* **Form Builder Support**: Native integration with Contact Form 7, Gravity Forms, WPForms, Ninja Forms, and Forminator
* **Flexible Filtering**: Allow-list or block-list countries with easy selection
* **Cache-Friendly**: AJAX-based detection with 5-minute client-side caching
* **Enhanced Cloud Provider Detection**: Blocks 7 major cloud providers (AWS, GCP, Azure, DigitalOcean, Linode, Vultr, Oracle Cloud)
* **Advanced Email Filtering**: Block submissions based on email regex patterns
* **Free IP Database**: Uses ip-location-db (GitHub-based, no API keys needed)
* **Privacy-First**: No external services, no data collection
* **Easy Management**: Comprehensive admin interface with tabbed settings and activity logging

**Perfect For:**

* GDPR compliance for EU businesses
* Regional service limitations
* Spam prevention from specific countries
* Privacy-conscious website owners
* Businesses with geographic restrictions

**How It Works:**

1. User visits a form on your website
2. Plugin checks their IP address against the geolocation database
3. If location is allowed, form functions normally
4. If location is blocked, the submission is discarded and no email alert is sent
5. IP address is immediately discarded (never stored)

**Supported Form Builders:**

* **Contact Form 7**: Automatic protection or manual form tags
* **Gravity Forms**: Form-level settings or custom GeoGuard fields  
* **WPForms**: Silent filtering with entry deletion and notification blocking
* **Ninja Forms**: Complete silent filtering with action filtering
* **Forminator**: Pre-submission checking with email blocking and entry deletion
* **Advanced Filters**: Cloud provider blocking and email pattern filtering
* **Extensible**: Built for additional form builder integrations

== Installation ==

**Automatic Installation:**

1. Go to Plugins > Add New in your WordPress admin
2. Search for "Form GeoGuard"
3. Click Install Now and then Activate
4. Go to Settings > Form GeoGuard to configure

**Manual Installation:**

1. Download the plugin zip file
2. Upload to `/wp-content/plugins/` directory
3. Activate through the WordPress 'Plugins' menu
4. Configure at Settings > Form GeoGuard

== Frequently Asked Questions ==

= Is this plugin GDPR compliant? =

Yes! Form GeoGuard is built with privacy-by-design principles:
* IP addresses are checked and immediately discarded
* No personal data is stored or logged
* Optional analytics only record country codes and timestamps
* Automatic privacy policy integration
* Full compliance with data protection regulations

= Which form builders are supported? =

Currently supported:
* Contact Form 7 (full integration)
* Gravity Forms (complete integration with custom fields)
* WPForms (silent filtering with entry deletion)
* Ninja Forms (complete silent filtering with action filtering) 
* Forminator (pre-submission checking with email blocking)

Additional form builders may be added in future versions.

= Does it work with caching plugins? =

Yes! Form GeoGuard uses PHP-based detection that works with all major caching plugins including:
* WP Rocket
* W3 Total Cache
* WP Super Cache
* Cloudflare
* Any other caching solution

= Where does the IP geolocation data come from? =

We use multiple sources:
* **Geolocation**: ip-location-db (free, GitHub-based)
* **Cloud Providers**: lord-alfred/ipranges (community-maintained with 1,240+ IP ranges)
* **Coverage**: 7 major cloud providers including AWS, GCP, Azure, DigitalOcean, Linode, Vultr, and Oracle Cloud

No API keys or external services are required, ensuring complete privacy and reliability.

= How accurate is the geolocation? =

The geolocation database provides country-level accuracy of approximately 99.5%. While not perfect, it's highly reliable for country-based filtering.

= Will this slow down my website? =

No! The plugin is designed for performance:
* Client-side caching (5 minutes)
* Optimized database queries
* AJAX requests only when needed
* Minimal server overhead

= Can I use both allow-list and block-list? =

You choose one mode:
* **Allow List**: Only permit submissions from selected countries
* **Block List**: Block submissions from selected countries

= What happens if geolocation fails? =

If the IP cannot be determined or the service is unavailable, the form will work normally (fail-safe approach).

== Screenshots ==

1. **Main Settings** - Configure filtering mode
2. **Country Selection** - Easy country selection with search and bulk actions
3. **Database Management** - Monitor and control the IP geolocation database
4. **Form Integrations** - Enable protection for Contact Form 7, Gravity Forms, WPForms, Ninja Forms, and Forminator
5. **Advanced Filters** - Cloud provider blocking and email pattern filtering
6. **Activity Logs** - GDPR-compliant logging with CSV export

== Changelog ==

= 1.0.0 =
* Initial release
* Contact Form 7 integration
* Gravity Forms integration
* WPForms integration with silent filtering
* Ninja Forms integration with action filtering
* Forminator integration with pre-submission checking
* GDPR compliance features
* Allow-list and block-list functionality
* Automatic IP database updates
* Admin interface with country selector
* Privacy policy integration
* AJAX-based geolocation checking
* Client-side caching
* Performance optimizations
* Comprehensive logging system
* Activity logs with filtering and export
* Enhanced cloud provider detection (7 providers)
* Advanced email pattern filtering
* Silent filtering for improved user experience
* Bundled database handling with automatic import

== Upgrade Notice ==

= 1.0.0 =
Initial release of Form GeoGuard. Install to start protecting your forms with geolocation filtering.

== Privacy Policy ==

Form GeoGuard processes IP addresses solely for geolocation purposes:

* IP addresses are checked against our local database and immediately discarded
* No IP addresses are stored, logged, or transmitted to external services
* Optional analytics may record country codes and timestamps (no personal data)
* The plugin operates entirely on your server with no external dependencies
* Full GDPR compliance with privacy-by-design implementation

== Support ==

For support, please visit:
* [Plugin Documentation](https://github.com/supersoju/form-geoguard/wiki)
* [Support Forum](https://wordpress.org/support/plugin/form-geoguard/)
* [Bug Reports](https://github.com/supersoju/form-geoguard/issues)

== Contributing ==

Form GeoGuard is open source! Contribute on [GitHub](https://github.com/supersoju/form-geoguard).

== Credits ==

* [ip-location-db](https://github.com/sapics/ip-location-db) for providing free IP geolocation data
* [lord-alfred/ipranges](https://github.com/lord-alfred/ipranges) for community-maintained cloud provider IP ranges
* WordPress community for excellent plugin development resources