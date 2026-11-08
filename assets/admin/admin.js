/**
 * AgenticCart Admin JavaScript
 */

(function($) {
    'use strict';

    function isAgenticCartScreen() {
        return $('.ac-wrap').length > 0;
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
        var $input = $('#connect_code');
        if (!$input.length) {
            return;
        }

        var rawValue = String($input.val() || '').toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 8);
        if (rawValue.length > 4) {
            rawValue = rawValue.slice(0, 4) + '-' + rawValue.slice(4);
        }

        $input.val(rawValue);
    }

    /**
     * Mobile sidebar toggle. Was an inline <script> in admin/partials/layout-end.php.
     */
    function bindSidebarToggle() {
        var $sidebar = $('#ac-sidebar');
        var $overlay = $('#ac-sidebar-overlay');
        var $toggle = $('#ac-mobile-toggle');

        function setSidebarOpen(open, returnFocus) {
            $sidebar.toggleClass('open', open);
            $overlay.toggleClass('open', open);
            $toggle.attr('aria-expanded', open ? 'true' : 'false');
            if (!open && returnFocus) {
                $toggle.trigger('focus');
            }
        }

        $toggle.on('click', function() {
            setSidebarOpen(!$sidebar.hasClass('open'), false);
        });

        $overlay.on('click', function() {
            setSidebarOpen(false, false);
        });

        $(document).on('keydown', function(event) {
            if (event.key === 'Escape' && $sidebar.hasClass('open')) {
                setSidebarOpen(false, true);
            }
        });
    }

    function bindIntegrationWarningDismissal() {
        $(document).on('click', '.ac-dismiss-integration-warning', function() {
            var cfg = typeof agenticcartAdmin !== 'undefined' ? agenticcartAdmin : {};
            $(this).closest('.ac-alert').fadeOut();
            if (cfg.ajaxUrl && cfg.dismissWarningNonce) {
                $.post(cfg.ajaxUrl, {
                    action: 'agenticcart_dismiss_integration_warning',
                    nonce: cfg.dismissWarningNonce
                });
            }
        });
    }

    $(document).ready(function() {
        hideForeignNotices();
        formatConnectCodeInput();
        bindSidebarToggle();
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

        $(document).on('input', '#connect_code', function() {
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
