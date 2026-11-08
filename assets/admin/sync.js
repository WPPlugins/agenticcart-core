/**
 * AgenticCart - Product Sync screen.
 *
 * Lifted out of an inline <script> block in admin/sync.php. WordPress.org
 * requires scripts to be enqueued rather than printed into the page, and the
 * values this needs (ajax URL, nonce, translated strings) now arrive through
 * wp_localize_script as `agenticcartSync` instead of being interpolated by PHP.
 * Several strings were hardcoded English before and could not be translated.
 */

(function($) {
    'use strict';

    if (typeof agenticcartSync === 'undefined') {
        return;
    }

    var cfg = agenticcartSync;
    var t = cfg.i18n || {};

    $(document).ready(function() {
        var pollInterval = null;
        var isRunning = false;

        var $btnStart = $('#btn-start-sync');
        var $btnClear = $('#btn-clear-status');
        var $indicator = $('#sync-indicator');
        var $statusText = $('#sync-status-text');
        var $progressSection = $('#progress-section');
        var $idleSection = $('#idle-section');
        var $completedSection = $('#completed-section');

        // Nothing to drive on this screen (no API key configured yet).
        if (!$btnStart.length) {
            return;
        }

        function getResponseError(response, fallback) {
            if (response && response.data && response.data.error) {
                return String(response.data.error);
            }

            return fallback;
        }

        // Built from nodes rather than an HTML string: the label is translated
        // text and must never be parsed as markup.
        function setStartButton(disabled, loading, label) {
            $btnStart.prop('disabled', disabled).toggleClass('loading', loading).empty()
                .append($('<span>').addClass('dashicons dashicons-update'))
                .append(document.createTextNode(' ' + label));
        }

        $btnStart.on('click', function() {
            if (isRunning) {
                return;
            }

            setStartButton(true, true, t.starting);

            $.post(cfg.ajaxUrl, {
                action: 'agenticcart_start_async_sync',
                nonce: cfg.nonce
            }, function(response) {
                if (response && response.success) {
                    window.location.reload();
                } else {
                    window.alert(t.errorPrefix + getResponseError(response, t.unknownError));
                    setStartButton(false, false, t.startSync);
                }
            }).fail(function() {
                window.alert(t.errorPrefix + t.requestFailed);
                setStartButton(false, false, t.startSync);
            });
        });

        $btnClear.on('click', function() {
            $.post(cfg.ajaxUrl, {
                action: 'agenticcart_clear_sync_progress',
                nonce: cfg.nonce
            }, function(response) {
                if (response && response.success) {
                    window.location.reload();
                }
            });
        });

        function pollProgress() {
            $.post(cfg.ajaxUrl, {
                action: 'agenticcart_poll_sync_progress',
                nonce: cfg.nonce
            }, function(response) {
                if (response && response.success && response.data) {
                    updateUI(response.data);
                }
            }).always(function() {
                if (isRunning) {
                    pollInterval = setTimeout(pollProgress, 1000);
                }
            });
        }

        function updateUI(data) {
            if (!data || typeof data !== 'object') {
                return;
            }

            isRunning = !!data.is_running;
            $indicator.removeClass('running completed error');

            if (data.status === 'running') {
                $indicator.addClass('running');
                $statusText.text(t.syncingStatus);
                setStartButton(true, true, t.syncing);
                $btnClear.hide();
                showProgress();
                updateStats(data);
                if (!pollInterval) {
                    pollInterval = setTimeout(pollProgress, 1000);
                }
            } else if (data.status === 'completed' || data.status === 'partial') {
                $indicator.addClass(data.status === 'partial' ? 'error' : 'completed');
                $statusText.text(data.status === 'partial' ? t.planLimitStopped : t.syncCompleted);
                setStartButton(false, false, t.startSync);
                $btnClear.show();
                showCompleted(data);
                clearTimeout(pollInterval);
                pollInterval = null;
            } else {
                $statusText.text(t.readyToSync);
                setStartButton(false, false, t.startSync);
                $btnClear.hide();
                showIdle();
                clearTimeout(pollInterval);
                pollInterval = null;
            }
        }

        function showProgress() {
            $progressSection.show();
            $idleSection.hide();
            $completedSection.hide();
        }

        function showIdle() {
            $progressSection.hide();
            $idleSection.show();
            $completedSection.hide();
        }

        function showCompleted(data) {
            if (!data || typeof data !== 'object') {
                return;
            }

            $progressSection.hide();
            $idleSection.hide();
            $completedSection.show();

            // Swap the completion header when the sync was capped by the plan
            // limit, so the user sees a clear "partial" state rather than a
            // green success screen that implies everything went through.
            if (data.plan_limit_reached) {
                $('#completed-icon-wrap').css('background', 'var(--ac-warning-light, #fef3c7)');
                $('#completed-icon')
                    .removeClass('dashicons-yes-alt').addClass('dashicons-warning')
                    .css('color', 'var(--ac-warning, #b45309)');
                $('#completed-title').text(t.planLimitStopped);
                if (data.plan_limit_error) {
                    $('#plan-limit-message').text(String(data.plan_limit_error));
                }
                $('#plan-limit-banner').show();
            } else {
                $('#completed-icon-wrap').css('background', 'var(--ac-success-light)');
                $('#completed-icon')
                    .removeClass('dashicons-warning').addClass('dashicons-yes-alt')
                    .css('color', 'var(--ac-success)');
                $('#completed-title').text(t.syncCompletedTitle);
                $('#plan-limit-banner').hide();
            }

            $('#completed-synced').text(data.synced || 0);
            $('#completed-skipped').text(data.skipped || 0);
            $('#completed-errors').text(data.errors || 0);
            $('#completed-duration').text(data.elapsed_formatted || '--');

            if (data.errors > 0 && data.errors_detail && data.errors_detail.length > 0) {
                var $errorList = $('#error-list');
                $errorList.empty();

                data.errors_detail.forEach(function(err) {
                    var $row = $('<div>').css('padding', '4px 0');

                    if (err.product_id) {
                        $('<strong>')
                            .text(t.productLabel.replace('%s', String(err.product_id)))
                            .appendTo($row);
                    }

                    $row.append(document.createTextNode(err.error || t.unknownError));
                    $errorList.append($row);
                });
                $('#error-details').show();
            } else {
                $('#error-details').hide();
            }
        }

        function updateStats(data) {
            if (!data || typeof data !== 'object') {
                return;
            }

            var percentage = Math.min(100, Math.max(0, Number(data.percentage) || 0));
            $('#progress-bar').css('width', percentage + '%');
            $('#progress-percent').text(percentage + '%');
            $('.ac-progress[role="progressbar"]').attr('aria-valuenow', percentage);
            $('#stat-elapsed').text(data.elapsed_formatted || '--');
            $('#stat-eta').text(data.eta_formatted || '--');
            $('#stat-speed').text((data.products_per_second || 0).toFixed(1));
            $('#stat-memory').text(data.memory_current_formatted || '--');
            $('#stat-processed').text(data.processed || 0);
            $('#stat-total').text(data.total || 0);
            $('#stat-synced').text(data.synced || 0);
            $('#stat-skipped').text(data.skipped || 0);
            $('#stat-errors').text(data.errors || 0);
            $('#stat-batch').text(data.current_batch || 0);
            $('#stat-batches').text(data.total_batches || 0);
            $('#stat-peak').text(data.memory_peak_formatted || '--');
        }

        pollProgress();
    });

})(jQuery);
