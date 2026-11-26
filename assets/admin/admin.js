/**
 * AgenticCart Admin JavaScript
 */

(function($) {
    'use strict';

    function isAgenticCartScreen() {
        return $('.agc').length > 0;
    }

    /**
     * Tidy away routine success/info chatter on AgenticCart screens.
     *
     * Must stay in step with print_notice_hiding_css() in core/plugin.php - the
     * two used to disagree, and the broader one wins. This list previously
     * matched every notice under #wpbody-content, including .update-nag and
     * .error, so a merchant on our screens could not see "WordPress 7.0.3 is
     * available" or a WooCommerce failure. Errors, warnings and update nags are
     * never hidden.
     */
    function hideForeignNotices() {
        if (!isAgenticCartScreen()) {
            return;
        }

        var selectors = [
            '#wpbody-content > .notice.notice-info:not(.agenticcart-notice)',
            '#wpbody-content > .notice.notice-success:not(.agenticcart-notice)',
            '#wpbody-content > .updated:not(.agenticcart-notice)'
        ];

        $(selectors.join(',')).hide();
    }

    function formatConnectCodeInput() {
        $('#connect_code, #connect_code_other_install').each(function() {
            var rawValue = String($(this).val() || '').toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 8);
            if (rawValue.length > 4) {
                rawValue = rawValue.slice(0, 4) + '-' + rawValue.slice(4);
            }

            $(this).val(rawValue);
        });
    }

    /**
     * Switches save themselves; their Save button is only there without JavaScript.
     */
    function bindSwitches() {
        $('.agc').addClass('agc-js');
        $(document).on('change', '.agc-switch[data-autosave]', function() {
            $(this).closest('form').find('button.agc-nojs').first().trigger('click');
        });
    }

    /**
     * Ask before a connection or a key goes.
     */
    function bindConfirms() {
        $(document).on('submit', 'form[data-confirm]', function(event) {
            if (!window.confirm($(this).attr('data-confirm'))) {
                event.preventDefault();
            }
        });
    }

    function bindIntegrationWarningDismissal() {
        $(document).on('click', '.ac-dismiss-integration-warning', function() {
            var cfg = typeof agenticcartAdmin !== 'undefined' ? agenticcartAdmin : {};
            $(this).closest('.agc-note').fadeOut();
            if (cfg.ajaxUrl && cfg.dismissWarningNonce) {
                $.post(cfg.ajaxUrl, {
                    action: 'agenticcart_dismiss_integration_warning',
                    nonce: cfg.dismissWarningNonce
                });
            }
        });
    }

    /**
     * The preview before the store is connected: the conversation builds up, the scenes take turns.
     * Stands still with reduced motion, while the pointer is on it, and once someone picked a scene.
     */
    function bindPreview() {
        var $pv = $('.agc-pv');
        if (!$pv.length) {
            return;
        }

        var scenes = ['chat', 'store', 'feed'];
        var holds = [500, 900, 1300, 1900, 1500, 3800];
        var still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        var picked = false;
        var timer = null;

        function show(scene) {
            $pv.attr('data-scene', scene).find('.agc-pv-tabs button').each(function() {
                $(this).attr('aria-pressed', $(this).attr('data-to') === scene ? 'true' : 'false');
            });
        }

        function wait(ms, next) {
            clearTimeout(timer);
            timer = setTimeout(function() {
                if (document.hidden || $pv.is(':hover')) {
                    wait(600, next);
                    return;
                }
                next();
            }, ms);
        }

        function chat(step) {
            $pv.attr('data-step', step);
            if (step < holds.length) {
                wait(holds[step], function() { chat(step + 1); });
            } else if (!picked) {
                wait(holds[holds.length - 1], function() { turn(1); });
            }
        }

        function turn(index) {
            show(scenes[index]);
            if (index === 0) {
                chat(0);
            } else {
                wait(4200, function() { turn((index + 1) % scenes.length); });
            }
        }

        $pv.find('.agc-pv-tabs button').on('click', function() {
            picked = true;
            clearTimeout(timer);
            show($(this).attr('data-to'));
            if ($(this).attr('data-to') === 'chat' && !still) {
                chat(0);
            }
        });

        if (!still) {
            $pv.addClass('play');
            turn(0);
        }
    }

    $(document).ready(function() {
        bindPreview();
        hideForeignNotices();
        formatConnectCodeInput();
        bindSwitches();
        bindConfirms();
        bindIntegrationWarningDismissal();

        if (isAgenticCartScreen() && typeof MutationObserver !== 'undefined') {
            var wpBodyContent = document.getElementById('wpbody-content');
            if (wpBodyContent) {
                new MutationObserver(function() {
                    hideForeignNotices();
                }).observe(wpBodyContent, {
                    childList: true,
                    subtree: true
                });
            }
        }

        $(document).on('input', '#connect_code, #connect_code_other_install', function() {
            formatConnectCodeInput();
        });

        // Auto-dismiss routine confirmations after 5 seconds. Errors and warnings
        // are excluded: a message telling the merchant something went wrong should
        // not disappear on its own before they have read it.
        setTimeout(function() {
            $('.notice.is-dismissible').not('.notice-error, .notice-warning').fadeOut();
        }, 5000);
    });

})(jQuery);
