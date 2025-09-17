(function($) {
    'use strict';

    var FormGeoGuardGF = {
        init: function() {
            this.bindEvents();
            this.initializeForms();
        },
        
        bindEvents: function() {
            // Gravity Forms events
            $(document).on('gform_post_render', this.handleFormRendered);
            $(document).on('gform_page_loaded', this.handlePageLoaded);
            $(document).on('gform_post_conditional_logic', this.handleConditionalLogic);
            
            // Form submission events
            $(document).bind('gform_pre_submission', this.handlePreSubmission);
            $(document).bind('gform_confirmation_loaded', this.handleConfirmationLoaded);
            
            // Page navigation in multi-page forms
            $(document).on('gform_page_loaded', function(event, form_id, current_page) {
                FormGeoGuardGF.checkFormPageProtection(form_id, current_page);
            });
        },
        
        initializeForms: function() {
            $('.gform_wrapper form.form-geoguard-enabled').each(function() {
                var $form = $(this);
                if (!$form.hasClass('form-geoguard-gf-initialized')) {
                    $form.addClass('form-geoguard-gf-initialized');
                    FormGeoGuardGF.initializeForm($form);
                }
            });
        },
        
        handleFormRendered: function(event, form_id, current_page) {
            var $form = $('#gform_' + form_id);
            if ($form.hasClass('form-geoguard-enabled') && !$form.hasClass('form-geoguard-gf-initialized')) {
                $form.addClass('form-geoguard-gf-initialized');
                FormGeoGuardGF.initializeForm($form);
            }
        },
        
        handlePageLoaded: function(event, form_id, current_page) {
            FormGeoGuardGF.checkFormPageProtection(form_id, current_page);
        },
        
        handleConditionalLogic: function(event, form_id, fields, is_init) {
            // Re-check geolocation when conditional logic changes field visibility
            if (!is_init) {
                var $form = $('#gform_' + form_id);
                if ($form.hasClass('form-geoguard-enabled')) {
                    FormGeoGuardGF.updateFormProtection($form);
                }
            }
        },
        
        initializeForm: function($form) {
            var self = this;
            var form_id = this.getFormId($form);
            
            // Add GF-specific classes
            $form.addClass('form-geoguard-gf-checking');
            
            // Find geoguard fields
            var $geoguardFields = $form.find('input.gfield_geoguard');
            
            // Show checking status
            this.showStatus($form, formGeoGuardGF.checkingMessage || 'Checking your location...');
            
            // Check geolocation using main FormGeoGuard or fallback
            if (window.FormGeoGuard) {
                FormGeoGuard.checkGeolocation(function(result) {
                    $form.removeClass('form-geoguard-gf-checking');
                    self.handleGeolocationResult($form, result, $geoguardFields);
                });
            } else {
                this.checkGeolocationDirect(function(result) {
                    $form.removeClass('form-geoguard-gf-checking');
                    self.handleGeolocationResult($form, result, $geoguardFields);
                });
            }
        },
        
        handleGeolocationResult: function($form, result, $geoguardFields) {
            var form_id = this.getFormId($form);
            
            // Update hidden geoguard fields
            if ($geoguardFields.length > 0) {
                $geoguardFields.val(result.allowed ? (result.country || 'allowed') : 'blocked');
            }
            
            if (result.allowed) {
                $form.addClass('form-geoguard-allowed').removeClass('form-geoguard-blocked');
                this.clearStatus($form);
                
                // Enable form elements
                this.enableForm($form);
                
                // Remove any existing validation errors
                this.clearValidationErrors($form);
                
            } else {
                $form.addClass('form-geoguard-blocked').removeClass('form-geoguard-allowed');
                this.showBlockedMessage($form, result.message);
                
                // Disable form elements
                this.disableForm($form);
                
                // Add validation errors to geoguard fields
                this.addValidationErrors($form, $geoguardFields, result.message);
            }
            
            // Trigger GF-specific event
            $form.trigger('gform_geoguard_checked', [result, form_id]);
        },
        
        handlePreSubmission: function(event) {
            var $form = $(event.target);
            var form_id = FormGeoGuardGF.getFormId($form);
            
            if (!$form.hasClass('form-geoguard-enabled')) {
                return true;
            }
            
            // If form is blocked, prevent submission
            if ($form.hasClass('form-geoguard-blocked')) {
                event.preventDefault();
                FormGeoGuardGF.showBlockedMessage($form, formGeoGuardGF.blockMessage);
                
                // Scroll to error message
                FormGeoGuardGF.scrollToError($form);
                return false;
            }
            
            // If still checking, prevent submission
            if ($form.hasClass('form-geoguard-gf-checking')) {
                event.preventDefault();
                FormGeoGuardGF.showStatus($form, formGeoGuardGF.checkingMessage);
                return false;
            }
            
            return true;
        },
        
        handleConfirmationLoaded: function(event, form_id) {
            // Clear any geolocation status after successful submission
            var $form = $('#gform_' + form_id);
            if ($form.hasClass('form-geoguard-enabled')) {
                FormGeoGuardGF.clearStatus($form);
            }
        },
        
        checkFormPageProtection: function(form_id, current_page) {
            var $form = $('#gform_' + form_id);
            
            if ($form.hasClass('form-geoguard-enabled') && $form.hasClass('form-geoguard-blocked')) {
                // If form is blocked, disable current page
                this.disableFormPage($form, current_page);
                this.showBlockedMessage($form, formGeoGuardGF.blockMessage);
            }
        },
        
        showStatus: function($form, message) {
            var $status = this.getOrCreateStatusElement($form);
            $status.removeClass('gfield_error').addClass('form-geoguard-checking')
                   .html('<span class="form-geoguard-spinner"></span> ' + message).show();
        },
        
        showBlockedMessage: function($form, message) {
            var $status = this.getOrCreateStatusElement($form);
            $status.removeClass('form-geoguard-checking').addClass('gfield_error gf-geoguard-blocked')
                   .html('<div class="validation_message">' + message + '</div>').show();
            
            this.scrollToError($form);
        },
        
        clearStatus: function($form) {
            var $status = $form.find('.form-geoguard-gf-status');
            if ($status.length) {
                $status.hide().removeClass('form-geoguard-checking gfield_error gf-geoguard-blocked');
            }
        },
        
        getOrCreateStatusElement: function($form) {
            var $status = $form.find('.form-geoguard-gf-status');
            
            if (!$status.length) {
                $status = $('<li class="gfield form-geoguard-gf-status gf_left_half" style="display: none;"></li>');
                
                // Insert at the top of the form or before submit
                var $firstField = $form.find('.gform_fields li:first');
                var $submitField = $form.find('.gform_footer');
                
                if ($firstField.length) {
                    $status.insertBefore($firstField);
                } else if ($submitField.length) {
                    $submitField.before($status);
                } else {
                    $form.prepend($status);
                }
            }
            
            return $status;
        },
        
        enableForm: function($form) {
            $form.find('input, select, textarea, button').prop('disabled', false);
            $form.find('.ginput_container').removeClass('form-geoguard-disabled');
            $form.removeClass('gform-geoguard-disabled');
        },
        
        disableForm: function($form) {
            // Disable all form controls except hidden fields
            $form.find('input:not([type="hidden"]), select, textarea').prop('disabled', true);
            $form.find('input[type="submit"], button[type="submit"]').prop('disabled', true);
            $form.find('.ginput_container').addClass('form-geoguard-disabled');
            $form.addClass('gform-geoguard-disabled');
        },
        
        disableFormPage: function($form, page_number) {
            var $currentPage = $form.find('#gform_page_' + this.getFormId($form) + '_' + page_number);
            if ($currentPage.length) {
                $currentPage.find('input:not([type="hidden"]), select, textarea').prop('disabled', true);
                $currentPage.find('.ginput_container').addClass('form-geoguard-disabled');
            }
        },
        
        addValidationErrors: function($form, $geoguardFields, message) {
            var self = this;
            
            $geoguardFields.each(function() {
                var $field = $(this);
                var $fieldContainer = $field.closest('.gfield');
                
                $fieldContainer.addClass('gfield_error');
                
                // Add validation message if not exists
                if (!$fieldContainer.find('.validation_message').length) {
                    var $validationMsg = $('<div class="gfield_description validation_message">' + message + '</div>');
                    $fieldContainer.append($validationMsg);
                }
            });
        },
        
        clearValidationErrors: function($form) {
            $form.find('.gfield_error').removeClass('gfield_error');
            $form.find('.validation_message').not('.form-geoguard-gf-status .validation_message').remove();
        },
        
        scrollToError: function($form) {
            var $error = $form.find('.gf-geoguard-blocked, .gfield_error').first();
            if ($error.length) {
                $('html, body').animate({
                    scrollTop: $error.offset().top - 50
                }, 500);
            }
        },
        
        getFormId: function($form) {
            var formId = $form.attr('id');
            if (formId && formId.indexOf('gform_') === 0) {
                return formId.replace('gform_', '');
            }
            
            // Fallback: look for form ID in action URL or data attributes
            var action = $form.attr('action');
            if (action) {
                var match = action.match(/gf_page=preview&id=(\d+)/);
                if (match) {
                    return match[1];
                }
            }
            
            return $form.data('formid') || '0';
        },
        
        updateFormProtection: function($form) {
            // Re-run geolocation check when form changes
            if (!$form.hasClass('form-geoguard-gf-checking')) {
                $form.removeClass('form-geoguard-gf-initialized');
                this.initializeForm($form);
            }
        },
        
        checkGeolocationDirect: function(callback) {
            $.ajax({
                url: formGeoGuardGF.ajaxurl,
                type: 'POST',
                data: {
                    action: formGeoGuardGF.action,
                    nonce: formGeoGuardGF.nonce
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
                            message: formGeoGuardGF.errorMessage
                        });
                    }
                },
                error: function() {
                    callback({
                        allowed: true,
                        country: 'unknown',
                        message: formGeoGuardGF.errorMessage
                    });
                }
            });
        },
        
        // Public API methods
        recheckForm: function(form_id) {
            var $form = $('#gform_' + form_id);
            if ($form.hasClass('form-geoguard-enabled')) {
                this.updateFormProtection($form);
            }
        },
        
        isFormBlocked: function(form_id) {
            var $form = $('#gform_' + form_id);
            return $form.hasClass('form-geoguard-blocked');
        },
        
        getFormResult: function(form_id) {
            if (window.FormGeoGuard) {
                return FormGeoGuard.getCurrentResult();
            }
            return null;
        }
    };
    
    // Initialize when DOM is ready
    $(document).ready(function() {
        FormGeoGuardGF.init();
    });
    
    // Re-initialize when new GF forms are loaded
    $(document).on('gform_post_render', function(event, form_id, current_page) {
        setTimeout(function() {
            FormGeoGuardGF.initializeForms();
        }, 100);
    });
    
    // Handle AJAX form submissions
    $(document).ajaxComplete(function(event, xhr, settings) {
        if (settings.data && (settings.data.indexOf('gform_submit') !== -1 || settings.data.indexOf('gform_ajax') !== -1)) {
            setTimeout(function() {
                FormGeoGuardGF.initializeForms();
            }, 100);
        }
    });
    
    // Expose GravityForms integration globally
    window.FormGeoGuardGF = FormGeoGuardGF;
    
})(jQuery);