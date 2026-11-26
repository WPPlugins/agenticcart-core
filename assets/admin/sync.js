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

    function num(value) {
        return (Number(value) || 0).toLocaleString(document.documentElement.lang || undefined);
    }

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

        // Only the label changes, and only as text: it is translated and must
        // never be parsed as markup. The icon beside it stays.
        function setStartButton(disabled, loading, label) {
            $btnStart.prop('disabled', disabled).toggleClass('loading', loading)
                .find('.agc-btn-l').text(label);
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
                var clean = data.status === 'completed' && !(Number(data.errors) > 0);
                $indicator.addClass(clean ? 'completed' : 'error');
                $statusText.text(data.status === 'partial' ? t.planLimitStopped : (clean ? t.syncCompleted : t.syncWithErrors));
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
            if (data.plan_limit_reached && data.plan_limit_error) {
                $('#plan-limit-message').text(String(data.plan_limit_error));
            }
            $('#plan-limit-banner').toggle(!!data.plan_limit_reached);

            $('#completed-synced').text(num(data.synced));
            $('#completed-skipped').text(num(data.skipped));
            $('#completed-errors').text(num(data.errors));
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
            $('.agc-meter[role="progressbar"]').attr('aria-valuenow', percentage);
            $('#stat-elapsed').text(data.elapsed_formatted || '--');
            $('#stat-eta').text(data.eta_formatted || '--');
            $('#stat-speed').text((data.products_per_second || 0).toFixed(1));
            $('#stat-memory').text(data.memory_current_formatted || '--');
            $('#stat-processed').text(num(data.processed));
            $('#stat-total').text(num(data.total));
            $('#stat-synced').text(num(data.synced));
            $('#stat-skipped').text(num(data.skipped));
            $('#stat-errors').text(num(data.errors));
            $('#stat-batch').text(data.current_batch || 0);
            $('#stat-batches').text(data.total_batches || 0);
            $('#stat-peak').text(data.memory_peak_formatted || '--');
        }

        pollProgress();
    });

})(jQuery);
