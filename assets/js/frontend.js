(function($) {
    'use strict';

    var FormGeoGuard = {
        cache: {},
        cacheDuration: 5 * 60 * 1000, // 5 minutes in milliseconds
        
        init: function() {
            this.bindEvents();
            this.checkCachedResult();
        },
        
        bindEvents: function() {
            // Generic form handling
            $(document).on('submit', 'form[data-geoguard="true"]', this.handleFormSubmit);
            
            // Auto-initialize forms with geoguard class
            $('form.form-geoguard-enabled').each(function() {
                FormGeoGuard.initializeForm($(this));
            });
        },
        
        initializeForm: function($form) {
            var self = this;
            
            // Add loading state
            $form.addClass('form-geoguard-checking');
            
            // Show checking message if there's a status element
            var $status = $form.find('.form-geoguard-status');
            if ($status.length) {
                $status.text(formGeoGuardAjax.checkingMessage || 'Checking your location...');
            }
            
            // Check geolocation
            this.checkGeolocation(function(result) {
                $form.removeClass('form-geoguard-checking');
                self.handleGeolocationResult($form, result);
            });
        },
        
        handleFormSubmit: function(e) {
            var $form = $(this);
            var self = FormGeoGuard;
            
            // Check if we already have a cached result
            var cachedResult = self.getCachedResult();
            if (cachedResult) {
                if (!cachedResult.allowed) {
                    e.preventDefault();
                    self.showBlockedMessage($form, cachedResult.message);
                    return false;
                }
                return true;
            }
            
            // Prevent form submission while checking
            e.preventDefault();
            
            $form.addClass('form-geoguard-checking');
            
            self.checkGeolocation(function(result) {
                $form.removeClass('form-geoguard-checking');
                
                if (result.allowed) {
                    // Re-submit the form
                    $form.off('submit').submit();
                } else {
                    // Handle rate limiting with special logic
                    if (result.country === 'rate_limited') {
                        self.handleRateLimitError($form);
                    } else {
                        self.showBlockedMessage($form, result.message);
                    }
                }
            });
            
            return false;
        },
        
        handleGeolocationResult: function($form, result) {
            if (result.allowed) {
                $form.addClass('form-geoguard-allowed').removeClass('form-geoguard-blocked');
                
                // Update hidden field if present
                var $hiddenField = $form.find('input[name*="geoguard"]');
                if ($hiddenField.length) {
                    $hiddenField.val(result.country || 'allowed');
                }
                
                // Clear any existing error messages
                $form.find('.form-geoguard-error').remove();
                
            } else {
                $form.addClass('form-geoguard-blocked').removeClass('form-geoguard-allowed');
                this.showBlockedMessage($form, result.message);
                
                // Disable form submission
                $form.find('input[type="submit"], button[type="submit"]').prop('disabled', true);
            }
            
            // Update status element
            var $status = $form.find('.form-geoguard-status');
            if ($status.length) {
                if (result.allowed) {
                    $status.text('').hide();
                } else {
                    $status.text(result.message).show();
                }
            }
            
            // Trigger custom event
            $form.trigger('formGeoGuardChecked', [result]);
        },
        
        showBlockedMessage: function($form, message) {
            // Remove existing error messages
            $form.find('.form-geoguard-error').remove();
            
            // Create error message element
            var $error = $('<div class="form-geoguard-error" style="color: #d63638; margin: 10px 0; padding: 10px; border: 1px solid #d63638; background-color: #fcf2f3; border-radius: 4px;">')
                .text(message);
            
            // Insert error message
            var $submitButton = $form.find('input[type="submit"], button[type="submit"]').first();
            if ($submitButton.length) {
                $error.insertBefore($submitButton);
            } else {
                $form.append($error);
            }
            
            // Scroll to error message
            $('html, body').animate({
                scrollTop: $error.offset().top - 50
            }, 500);
        },
        
        checkGeolocation: function(callback) {
            var self = this;
            
            // Check cache first
            var cachedResult = this.getCachedResult();
            if (cachedResult) {
                callback(cachedResult);
                return;
            }
            
            // Make AJAX request
            $.ajax({
                url: formGeoGuardAjax.ajaxurl,
                type: 'POST',
                data: {
                    action: formGeoGuardAjax.action,
                    nonce: formGeoGuardAjax.nonce
                },
                dataType: 'json',
                timeout: 10000,
                success: function(response) {
                    if (response && typeof response.allowed !== 'undefined') {
                        self.setCachedResult(response);
                        callback(response);
                    } else {
                        self.handleError(callback);
                    }
                },
                error: function(xhr, status, error) {
                    console.log('Form GeoGuard AJAX Error:', status, error, xhr.status);
                    
                    // Handle rate limiting specifically
                    if (xhr.status === 429) {
                        console.log('Rate limit exceeded');
                        // Clear cache to prevent stale data
                        try {
                            localStorage.removeItem('formGeoGuard_result');
                        } catch (e) {
                            // Ignore localStorage errors
                        }
                        
                        // Return rate limit error
                        var rateLimitResult = {
                            allowed: false,
                            country: 'rate_limited',
                            message: formGeoGuardAjax.rateLimitMessage || 'Too many requests. Please wait a moment and try again.'
                        };
                        callback(rateLimitResult);
                    } else {
                        self.handleError(callback);
                    }
                }
            });
        },
        
        handleError: function(callback) {
            // On error, allow the form submission but log the issue
            var errorResult = {
                allowed: true,
                country: 'unknown',
                message: formGeoGuardAjax.errorMessage || 'Unable to verify location'
            };
            
            callback(errorResult);
        },
        
        handleRateLimitError: function($form) {
            // Handle rate limiting with user-friendly message
            var message = formGeoGuardAjax.rateLimitMessage || 'Too many requests. Please wait a moment and try again.';
            
            $form.removeClass('form-geoguard-checking');
            this.showBlockedMessage($form, message);
            
            // Re-enable form after a delay
            setTimeout(function() {
                $form.find('input[type="submit"], button[type="submit"]').prop('disabled', false);
                $form.find('.form-geoguard-error').fadeOut();
            }, 30000); // 30 seconds
        },
        
        getCachedResult: function() {
            try {
                var cached = localStorage.getItem('formGeoGuard_result');
                if (cached) {
                    var data = JSON.parse(cached);
                    if (Date.now() - data.timestamp < this.cacheDuration) {
                        return data.result;
                    } else {
                        localStorage.removeItem('formGeoGuard_result');
                    }
                }
            } catch (e) {
                // Ignore localStorage errors
            }
            return null;
        },
        
        setCachedResult: function(result) {
            try {
                var cacheData = {
                    result: result,
                    timestamp: Date.now()
                };
                localStorage.setItem('formGeoGuard_result', JSON.stringify(cacheData));
            } catch (e) {
                // Ignore localStorage errors
            }
        },
        
        checkCachedResult: function() {
            // Initialize any forms that need immediate checking
            var self = this;
            
            $('.form-geoguard-enabled').each(function() {
                var $form = $(this);
                if (!$form.hasClass('form-geoguard-initialized')) {
                    $form.addClass('form-geoguard-initialized');
                    self.initializeForm($form);
                }
            });
        },
        
        // Public API methods
        forceCheck: function(callback) {
            // Clear cache and force a new check
            try {
                localStorage.removeItem('formGeoGuard_result');
            } catch (e) {
                // Ignore
            }
            this.checkGeolocation(callback);
        },
        
        getCurrentResult: function() {
            return this.getCachedResult();
        }
    };
    
    // Initialize when DOM is ready
    $(document).ready(function() {
        FormGeoGuard.init();
    });
    
    // Expose FormGeoGuard globally for other scripts
    window.FormGeoGuard = FormGeoGuard;
    
})(jQuery);