(function($) {
    'use strict';

    var FormGeoGuardCF7 = {
        init: function() {
            this.bindEvents();
            this.initializeForms();
        },
        
        bindEvents: function() {
            // CF7 form events
            $(document).on('wpcf7invalid', 'form.wpcf7-form', this.handleValidationError);
            $(document).on('wpcf7spam', 'form.wpcf7-form', this.handleSpam);
            $(document).on('wpcf7mailfailed', 'form.wpcf7-form', this.handleMailFailed);
            $(document).on('wpcf7mailsent', 'form.wpcf7-form', this.handleMailSent);
            $(document).on('wpcf7submit', 'form.wpcf7-form', this.handleSubmit);
            
            // Before CF7 validation
            $(document).on('wpcf7beforesubmit', 'form.wpcf7-form', this.handleBeforeSubmit);
            
            // CF7 DOM events
            $(document).on('wpcf7:loaded', this.initializeForms);
        },
        
        initializeForms: function() {
            $('.wpcf7-form.form-geoguard-enabled').each(function() {
                var $form = $(this);
                if (!$form.hasClass('form-geoguard-cf7-initialized')) {
                    $form.addClass('form-geoguard-cf7-initialized');
                    FormGeoGuardCF7.initializeForm($form);
                }
            });
        },
        
        initializeForm: function($form) {
            var self = this;
            
            // Add CF7-specific classes and data
            $form.addClass('form-geoguard-cf7-checking');
            
            // Find the geoguard field
            var $geoguardField = $form.find('input.form-geoguard-field');
            
            // Show checking status
            this.showStatus($form, formGeoGuardCF7.checkingMessage || 'Checking your location...');
            
            // Check geolocation using the main FormGeoGuard functionality
            if (window.FormGeoGuard) {
                FormGeoGuard.checkGeolocation(function(result) {
                    $form.removeClass('form-geoguard-cf7-checking');
                    self.handleGeolocationResult($form, result, $geoguardField);
                });
            } else {
                // Fallback to direct AJAX call
                this.checkGeolocationDirect(function(result) {
                    $form.removeClass('form-geoguard-cf7-checking');
                    self.handleGeolocationResult($form, result, $geoguardField);
                });
            }
        },
        
        handleGeolocationResult: function($form, result, $geoguardField) {
            // Update the hidden geoguard field
            if ($geoguardField.length) {
                $geoguardField.val(result.allowed ? (result.country || 'allowed') : 'blocked');
            }
            
            if (result.allowed) {
                $form.addClass('form-geoguard-allowed').removeClass('form-geoguard-blocked');
                this.clearStatus($form);
                
                // Enable form submission
                $form.find('input[type="submit"]').prop('disabled', false);
                
            } else {
                $form.addClass('form-geoguard-blocked').removeClass('form-geoguard-allowed');
                this.showBlockedMessage($form, result.message);
                
                // Disable form submission
                $form.find('input[type="submit"]').prop('disabled', true);
                
                // Add CF7-specific blocked class
                $form.addClass('wpcf7-geoguard-blocked');
            }
            
            // Trigger CF7-specific event
            $form.trigger('wpcf7:geoguardChecked', [result]);
        },
        
        handleBeforeSubmit: function(event) {
            var $form = $(event.target);
            
            if (!$form.hasClass('form-geoguard-enabled')) {
                return;
            }
            
            // If the form is blocked, prevent submission
            if ($form.hasClass('form-geoguard-blocked')) {
                event.preventDefault();
                FormGeoGuardCF7.showBlockedMessage($form, formGeoGuardCF7.blockMessage);
                return false;
            }
            
            // If still checking, prevent submission
            if ($form.hasClass('form-geoguard-cf7-checking')) {
                event.preventDefault();
                FormGeoGuardCF7.showStatus($form, formGeoGuardCF7.checkingMessage);
                return false;
            }
        },
        
        handleValidationError: function(event) {
            var $form = $(event.target);
            
            if (!$form.hasClass('form-geoguard-enabled')) {
                return;
            }
            
            // Check if the error is related to geolocation
            var $geoguardField = $form.find('input.form-geoguard-field');
            if ($geoguardField.length && $geoguardField.hasClass('wpcf7-not-valid')) {
                // Handle geoguard-specific validation error
                var errorMessage = $form.find('.wpcf7-not-valid-tip').text();
                if (errorMessage) {
                    FormGeoGuardCF7.showBlockedMessage($form, errorMessage);
                }
            }
        },
        
        handleSpam: function(event) {
            // CF7 detected spam - this could be related to geolocation blocking
            var $form = $(event.target);
            if ($form.hasClass('form-geoguard-blocked')) {
                FormGeoGuardCF7.showBlockedMessage($form, formGeoGuardCF7.blockMessage);
            }
        },
        
        handleMailFailed: function(event) {
            // Mail failed - could be due to geolocation blocking
            var $form = $(event.target);
            if ($form.hasClass('form-geoguard-blocked')) {
                FormGeoGuardCF7.showBlockedMessage($form, formGeoGuardCF7.blockMessage);
            }
        },
        
        handleMailSent: function(event) {
            var $form = $(event.target);
            
            // Clear any geolocation-related status
            if ($form.hasClass('form-geoguard-enabled')) {
                FormGeoGuardCF7.clearStatus($form);
            }
        },
        
        handleSubmit: function(event) {
            var $form = $(event.target);
            
            if ($form.hasClass('form-geoguard-enabled')) {
                // Log the submission attempt
                console.log('CF7 form with geolocation submitted');
            }
        },
        
        showStatus: function($form, message) {
            var $status = this.getOrCreateStatusElement($form);
            $status.removeClass('form-geoguard-error').addClass('form-geoguard-checking')
                   .html('<span class="form-geoguard-spinner"></span> ' + message).show();
        },
        
        showBlockedMessage: function($form, message) {
            var $status = this.getOrCreateStatusElement($form);
            $status.removeClass('form-geoguard-checking').addClass('form-geoguard-error')
                   .html('<span class="form-geoguard-icon-error">⚠</span> ' + message).show();
            
            // Scroll to the message
            $('html, body').animate({
                scrollTop: $status.offset().top - 50
            }, 500);
        },
        
        clearStatus: function($form) {
            var $status = $form.find('.form-geoguard-cf7-status');
            if ($status.length) {
                $status.hide().removeClass('form-geoguard-checking form-geoguard-error');
            }
        },
        
        getOrCreateStatusElement: function($form) {
            var $status = $form.find('.form-geoguard-cf7-status');
            
            if (!$status.length) {
                $status = $('<div class="form-geoguard-cf7-status wpcf7-response-output" style="display: none;"></div>');
                
                // Insert before submit button or at the end
                var $submit = $form.find('input[type="submit"]').first();
                if ($submit.length) {
                    $status.insertBefore($submit);
                } else {
                    $form.append($status);
                }
            }
            
            return $status;
        },
        
        checkGeolocationDirect: function(callback) {
            $.ajax({
                url: formGeoGuardCF7.ajaxurl,
                type: 'POST',
                data: {
                    action: formGeoGuardCF7.action,
                    nonce: formGeoGuardCF7.nonce
                },
                dataType: 'json',
                timeout: 10000,
                success: function(response) {
                    if (response && typeof response.allowed !== 'undefined') {
                        callback(response);
                    } else {
                        callback({
                            allowed: true,
                            country: 'unknown',
                            message: formGeoGuardCF7.errorMessage
                        });
                    }
                },
                error: function() {
                    callback({
                        allowed: true,
                        country: 'unknown',
                        message: formGeoGuardCF7.errorMessage
                    });
                }
            });
        },
        
        // Public API for CF7 integration
        recheckForm: function($form) {
            if ($form.hasClass('form-geoguard-enabled')) {
                $form.removeClass('form-geoguard-cf7-initialized form-geoguard-allowed form-geoguard-blocked');
                this.initializeForm($form);
            }
        }
    };
    
    // Initialize when DOM is ready
    $(document).ready(function() {
        FormGeoGuardCF7.init();
    });
    
    // Re-initialize when CF7 loads new forms via AJAX
    $(document).ajaxComplete(function(event, xhr, settings) {
        if (settings.data && settings.data.indexOf('_wpcf7') !== -1) {
            setTimeout(function() {
                FormGeoGuardCF7.initializeForms();
            }, 100);
        }
    });
    
    // Expose CF7 integration globally
    window.FormGeoGuardCF7 = FormGeoGuardCF7;
    
})(jQuery);