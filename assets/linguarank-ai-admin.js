(function ($) {
    'use strict';

    var quickPostId = null;

    function messageFromResponse(response) {
        if (response && response.data && response.data.message) {
            return response.data.message;
        }

        return LinguaRankAIAdmin.strings.failed;
    }

    function setResult(postId, text, isError) {
        var $targets = $('[data-linguarank-ai-result-for="' + postId + '"]');
        if (String(postId) === quickPostId) {
            $targets = $targets.add('[data-linguarank-ai-global-result]');
        }

        $targets
            .text(text)
            .toggleClass('is-error', !!isError)
            .toggleClass('is-ok', !isError && !!text);
    }

    function escapeHtml(text) {
        return String(text || '').replace(/[&<>"']/g, function (character) {
            return {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            }[character];
        });
    }

    function setButtonBusy($button, busy) {
        if (!$button.data('defaultText')) {
            $button.data('defaultText', $button.text());
        }

        $button
            .prop('disabled', busy)
            .toggleClass('is-busy', busy)
            .text(busy ? LinguaRankAIAdmin.strings.working : $button.data('defaultText'));
    }

    function updateStatuses(postId, html) {
        if (!html) {
            return;
        }

        $('[data-linguarank-ai-status-shell="' + postId + '"]').html(html);
    }

    function showQuickTranslations(postId, response) {
        if (String(postId) !== quickPostId) {
            return;
        }

        var $results = $('[data-linguarank-ai-quick-translations]').html(response.statusesHtml || '');
        $results.find('li.linguarank-ai-source').remove();
        $results.find('.linguarank-ai-post-link').text($results.attr('data-open-label'));
    }

    function updateProgress(postId, html) {
        if (!html) {
            return;
        }

        $('[data-linguarank-ai-progress-for="' + postId + '"]').html(html);
        if (String(postId) === quickPostId) {
            $('[data-linguarank-ai-progress-global]').html(html);
        }
    }

    function updateQuality(postId, html) {
        if (typeof html === 'undefined') {
            return;
        }

        $('[data-linguarank-ai-qa-for="' + postId + '"]').html(html || '');
    }

    function startProgressPolling(postId) {
        var stopped = false;
        var request = null;

        function poll() {
            if (stopped || request || document.hidden) {
                return;
            }

            request = $.ajax({
                method: 'POST',
                url: LinguaRankAIAdmin.ajaxUrl,
                dataType: 'json',
                data: {
                    action: 'linguarank_ai_get_translation_progress',
                    nonce: LinguaRankAIAdmin.nonce,
                    post_id: postId
                }
            }).done(function (response) {
                if (stopped || !response || !response.success) {
                    return;
                }

                updateProgress(postId, response.data.progressHtml);

                if (response.data.progress && response.data.progress.done) {
                    stopped = true;
                }
            }).always(function () {
                request = null;
            });
        }

        poll();
        var timer = window.setInterval(function () {
            if (stopped) {
                window.clearInterval(timer);
                return;
            }
            poll();
        }, 1800);

        return function () {
            stopped = true;
            window.clearInterval(timer);
            if (request) {
                request.abort();
            }
        };
    }

    function processTranslationJob(postId, $button, stopPolling, callback) {
        $.ajax({
            method: 'POST',
            url: LinguaRankAIAdmin.ajaxUrl,
            dataType: 'json',
            data: {
                action: 'linguarank_ai_process_translation_job',
                nonce: LinguaRankAIAdmin.nonce,
                post_id: postId
            }
        }).done(function (response) {
            if (!response || !response.success) {
                setResult(postId, messageFromResponse(response), true);
                if (stopPolling) {
                    stopPolling();
                }
                setButtonBusy($button, false);
                if (callback) { callback(false); }
                return;
            }

            updateStatuses(postId, response.data.statusesHtml);
            updateProgress(postId, response.data.progressHtml);
            updateQuality(postId, response.data.qaHtml);

            if (response.data.done || !response.data.jobRunning) {
                showQuickTranslations(postId, response.data);
                setResult(postId, response.data.message || LinguaRankAIAdmin.strings.done, !!response.data.hasErrors);
                if (stopPolling) {
                    stopPolling();
                }
                setButtonBusy($button, false);
                if (callback) { callback(true); }
                return;
            }

            window.setTimeout(function () {
                processTranslationJob(postId, $button, stopPolling, callback);
            }, 450);
        }).fail(function (xhr) {
            if (xhr.responseJSON && xhr.responseJSON.data) {
                showQuickTranslations(postId, xhr.responseJSON.data);
            }
            setResult(postId, messageFromResponse(xhr.responseJSON || null), true);
            if (stopPolling) {
                stopPolling();
            }
            setButtonBusy($button, false);
            if (callback) { callback(false); }
        });
    }

    function runAction(postId, action, $button, callback) {
        if (!postId) {
            setResult(postId || 'global', LinguaRankAIAdmin.strings.failed, true);
            return;
        }

        setButtonBusy($button, true);
        setResult(postId, '', false);
        var isTranslationAction = action === 'linguarank_ai_generate_post_translations' || action === 'linguarank_ai_retry_failed_translations';
        var stopPolling = isTranslationAction ? startProgressPolling(postId) : null;
        var handedOffToJob = false;

        $.ajax({
            method: 'POST',
            url: LinguaRankAIAdmin.ajaxUrl,
            dataType: 'json',
            data: {
                action: action,
                nonce: LinguaRankAIAdmin.nonce,
                post_id: postId
            }
        }).done(function (response) {
            if (!response || !response.success) {
                setResult(postId, messageFromResponse(response), true);
                if (callback) { callback(false); }
                return;
            }

            updateStatuses(postId, response.data.statusesHtml);
            updateProgress(postId, response.data.progressHtml);
            updateQuality(postId, response.data.qaHtml);

            if (isTranslationAction && response.data.jobRunning && !response.data.done) {
                handedOffToJob = true;
                setResult(postId, response.data.message || LinguaRankAIAdmin.strings.working, false);
                processTranslationJob(postId, $button, stopPolling, callback);
                return;
            }

            if (isTranslationAction) {
                showQuickTranslations(postId, response.data);
            }
            setResult(postId, response.data.message || LinguaRankAIAdmin.strings.done, false);
            if (callback) { callback(true); }
        }).fail(function (xhr) {
            var response = xhr.responseJSON || null;
            setResult(postId, messageFromResponse(response), true);
            if (callback) { callback(false); }
        }).always(function () {
            if (handedOffToJob) {
                return;
            }
            if (stopPolling) {
                stopPolling();
            }
            setButtonBusy($button, false);
        });
    }



    var bulkState = {
        paused: false,
        running: false,
        queue: [],
        action: ''
    };

    function selectedBulkPostIds() {
        var ids = [];
        $('[data-linguarank-ai-bulk-post]:checked').each(function () {
            var id = parseInt($(this).val(), 10);
            if (id && ids.indexOf(id) === -1) {
                ids.push(id);
            }
        });
        return ids;
    }

    function updateBulkState(text) {
        var $activity = $('[data-linguarank-ai-bulk-state]');
        var $toolbar = $activity.closest('.linguarank-ai-bulk-toolbar');
        $activity.find('.linguarank-ai-bulk-state-label').text(text || '');
        $activity.toggleClass('is-active', bulkState.running && !bulkState.paused);
        $toolbar.toggleClass('is-running', bulkState.running).toggleClass('is-paused', bulkState.paused);
    }

    function runNextBulkItem($button) {
        if (!bulkState.running) {
            setButtonBusy($button, false);
            return;
        }
        if (bulkState.paused) {
            updateBulkState(LinguaRankAIAdmin.strings.queueStatusRunning + ' / paused');
            setButtonBusy($button, false);
            return;
        }
        if (!bulkState.queue.length) {
            bulkState.running = false;
            updateBulkState(LinguaRankAIAdmin.strings.bulkQueueDone || LinguaRankAIAdmin.strings.done);
            setButtonBusy($button, false);
            return;
        }
        var postId = bulkState.queue.shift();
        updateBulkState((LinguaRankAIAdmin.strings.queueStatusRunning || 'Running') + ': #' + postId + ' (' + bulkState.queue.length + ')');
        runAction(postId, bulkState.action, $button, function () {
            window.setTimeout(function () {
                runNextBulkItem($button);
            }, 450);
        });
    }

    function ajaxSimpleAction(action, data, $button, targetSelector, htmlKey) {
        setButtonBusy($button, true);
        $.ajax({
            method: 'POST',
            url: LinguaRankAIAdmin.ajaxUrl,
            dataType: 'json',
            data: $.extend({ action: action, nonce: LinguaRankAIAdmin.nonce }, data || {})
        }).done(function (response) {
            if (!response || !response.success) {
                $(targetSelector).html('<div class="linguarank-ai-ajax-result is-error">' + escapeHtml(messageFromResponse(response)) + '</div>');
                return;
            }
            if (htmlKey && response.data && response.data[htmlKey]) {
                $(targetSelector).html(response.data[htmlKey]);
            } else {
                $(targetSelector).html('<div class="linguarank-ai-ajax-result is-ok">' + escapeHtml(response.data.message || LinguaRankAIAdmin.strings.done) + '</div>');
            }
        }).fail(function (xhr) {
            $(targetSelector).html('<div class="linguarank-ai-ajax-result is-error">' + escapeHtml(messageFromResponse(xhr.responseJSON || null)) + '</div>');
        }).always(function () {
            setButtonBusy($button, false);
        });
    }

    function runMemoryClear($button) {
        setButtonBusy($button, true);
        $('[data-linguarank-ai-memory-result]').text('').removeClass('is-ok is-error');

        $.ajax({
            method: 'POST',
            url: LinguaRankAIAdmin.ajaxUrl,
            dataType: 'json',
            data: {
                action: 'linguarank_ai_clear_translation_memory',
                nonce: LinguaRankAIAdmin.nonce
            }
        }).done(function (response) {
            if (!response || !response.success) {
                $('[data-linguarank-ai-memory-result]')
                    .text(messageFromResponse(response))
                    .addClass('is-error')
                    .removeClass('is-ok');
                return;
            }

            $('[data-linguarank-ai-memory-count]').text(LinguaRankAIAdmin.strings.memoryFragments || '0');
            $('[data-linguarank-ai-memory-result]')
                .text(response.data.message || LinguaRankAIAdmin.strings.cleared)
                .addClass('is-ok')
                .removeClass('is-error');
        }).fail(function (xhr) {
            $('[data-linguarank-ai-memory-result]')
                .text(messageFromResponse(xhr.responseJSON || null))
                .addClass('is-error')
                .removeClass('is-ok');
        }).always(function () {
            setButtonBusy($button, false);
        });
    }

    function runOpenAITest($button) {
        setButtonBusy($button, true);
        $button.text(LinguaRankAIAdmin.strings.testing);
        $('[data-linguarank-ai-memory-result]').text('').removeClass('is-ok is-error');

        $.ajax({
            method: 'POST',
            url: LinguaRankAIAdmin.ajaxUrl,
            dataType: 'json',
            data: {
                action: 'linguarank_ai_test_openai_connection',
                nonce: LinguaRankAIAdmin.nonce
            }
        }).done(function (response) {
            if (!response || !response.success) {
                $('[data-linguarank-ai-memory-result]')
                    .text(messageFromResponse(response))
                    .addClass('is-error')
                    .removeClass('is-ok');
                return;
            }

            $('[data-linguarank-ai-memory-result]')
                .text(response.data.message || LinguaRankAIAdmin.strings.chainReady)
                .addClass('is-ok')
                .removeClass('is-error');
        }).fail(function (xhr) {
            $('[data-linguarank-ai-memory-result]')
                .text(messageFromResponse(xhr.responseJSON || null))
                .addClass('is-error')
                .removeClass('is-ok');
        }).always(function () {
            setButtonBusy($button, false);
        });
    }

    function runHealthCheck($button) {
        setButtonBusy($button, true);
        $button.text(LinguaRankAIAdmin.strings.healthChecking || LinguaRankAIAdmin.strings.testing);

        $.ajax({
            method: 'POST',
            url: LinguaRankAIAdmin.ajaxUrl,
            dataType: 'json',
            data: {
                action: 'linguarank_ai_run_health_check',
                nonce: LinguaRankAIAdmin.nonce
            }
        }).done(function (response) {
            if (!response || !response.success) {
                $('[data-linguarank-ai-health-output]').html('<div class="linguarank-ai-ajax-result is-error">' + escapeHtml(messageFromResponse(response)) + '</div>');
                return;
            }

            $('[data-linguarank-ai-health-output]').html(response.data.healthHtml || '');
        }).fail(function (xhr) {
            $('[data-linguarank-ai-health-output]').html('<div class="linguarank-ai-ajax-result is-error">' + escapeHtml(messageFromResponse(xhr.responseJSON || null)) + '</div>');
        }).always(function () {
            setButtonBusy($button, false);
        });
    }

    function activateDashboardTab(tab) {
        tab = tab || 'overview';

        var $target = $('[data-linguarank-ai-tab-panel="' + tab + '"]');
        if (!$target.length) {
            tab = 'overview';
            $target = $('[data-linguarank-ai-tab-panel="overview"]');
        }

        $('[data-linguarank-ai-tab]').toggleClass('is-active', false).attr('aria-current', 'false');
        $('[data-linguarank-ai-tab="' + tab + '"]').toggleClass('is-active', true).attr('aria-current', 'page');

        $('[data-linguarank-ai-tab-panel]').prop('hidden', true).removeClass('is-active');
        $target.prop('hidden', false).addClass('is-active');
    }

    function activateSettingsSection(section) {
        var $workspace = $('[data-linguarank-ai-settings-workspace]');
        var $target = $('[data-linguarank-ai-settings-panel="' + section + '"]');

        if (!$workspace.length) {
            return;
        }
        if (!$target.length) {
            section = 'providers';
            $target = $('[data-linguarank-ai-settings-panel="providers"]');
        }

        $workspace.find('[data-linguarank-ai-settings-tab]')
            .removeClass('is-active')
            .attr({ 'aria-selected': 'false', tabindex: '-1' });
        $workspace.find('[data-linguarank-ai-settings-tab="' + section + '"]')
            .addClass('is-active')
            .attr({ 'aria-selected': 'true', tabindex: '0' });
        $workspace.find('[data-linguarank-ai-settings-panel]')
            .prop('hidden', true)
            .removeClass('is-active');
        $target.prop('hidden', false).addClass('is-active');

        try {
            window.sessionStorage.setItem('linguarank-ai-settings-section', section);
        } catch (error) {
            // The settings navigation still works when storage is unavailable.
        }
    }

    function settingsControlState(element) {
        var $element = $(element);
        var type = String($element.attr('type') || '').toLowerCase();

        if (type === 'checkbox' || type === 'radio') {
            return element.checked ? '1' : '0';
        }
        if ($element.is('select[multiple]')) {
            return JSON.stringify($element.val() || []);
        }
        return String($element.val() || '');
    }

    function updateSettingsDirtyCount() {
        var $form = $('#linguarank-ai-settings-form');
        var changed = 0;

        if (!$form.length || !$form.data('linguarank-ai-settings-ready')) {
            return;
        }

        $form.find(':input[name]').not(':button, [type="submit"], [type="hidden"]').each(function () {
            if (settingsControlState(this) !== String($(this).data('linguarank-ai-initial-state'))) {
                changed += 1;
            }
        });

        $('[data-linguarank-ai-settings-dirty-count]').text(changed);
        $('.linguarank-ai-settings-heading-actions').toggleClass('has-changes', changed > 0);
    }

    function prepareSettingsWorkspace() {
        var $workspace = $('[data-linguarank-ai-settings-workspace]');
        var $form = $('#linguarank-ai-settings-form');
        var section = 'providers';

        if (!$workspace.length || !$form.length) {
            return;
        }

        $form.find('[data-linguarank-ai-settings-section]').each(function () {
            var target = String($(this).data('linguarank-ai-settings-section') || 'advanced');
            var $destination = $workspace.find('[data-linguarank-ai-settings-target="' + target + '"]');
            if ($destination.length) {
                if (target === 'advanced' && $(this).is('details')) {
                    $(this).prop('open', true);
                }
                $(this).appendTo($destination);
            }
        });

        $form.find('[data-linguarank-ai-settings-source]').prop('hidden', true);
        $workspace.prop('hidden', false);

        try {
            section = window.sessionStorage.getItem('linguarank-ai-settings-section') || section;
        } catch (error) {
            section = 'providers';
        }
        activateSettingsSection(section);

        $form.find(':input[name]').not(':button, [type="submit"], [type="hidden"]').each(function () {
            $(this).data('linguarank-ai-initial-state', settingsControlState(this));
        });
        $form.data('linguarank-ai-settings-ready', true);
        updateSettingsDirtyCount();
    }

    function normalizeThirdPartyNotices() {
        var $header = $('.linguarank-ai-dashboard .linguarank-ai-header');
        var $notices = $header.find('.notice, .updated, .error').filter(function () {
            return !$(this).hasClass('linguarank-ai-ajax-result');
        });

        if (!$header.length || !$notices.length) {
            return;
        }

        var $stack = $('.linguarank-ai-dashboard > .linguarank-ai-notice-stack');
        if (!$stack.length) {
            $stack = $('<div class="linguarank-ai-notice-stack" aria-live="polite"></div>');
            $stack.insertAfter($header);
        }
        $notices.detach().appendTo($stack);
    }

    function tabFromHash() {
        var hash = String(window.location.hash || '').replace(/^#linguarank-ai-/, '').replace(/^#/, '');
        return hash || 'overview';
    }

    function filterLanguagePicker($input) {
        var query = String($input.val() || '').toLowerCase().trim();
        var $picker = $input.closest('.linguarank-ai-language-picker');
        var visibleCount = 0;

        $picker.find('[data-linguarank-ai-language-card]').each(function () {
            var $card = $(this);
            var matches = !query || String($card.data('linguarank-ai-search') || '').indexOf(query) !== -1;
            $card.toggle(matches);
            if (matches) {
                visibleCount += 1;
            }
        });

        $picker.find('[data-linguarank-ai-language-empty]').prop('hidden', visibleCount > 0);
    }

    $(function () {
        activateDashboardTab(tabFromHash());
        prepareSettingsWorkspace();
        normalizeThirdPartyNotices();
        window.setTimeout(normalizeThirdPartyNotices, 350);
        var dashboardHeader = document.querySelector('.linguarank-ai-dashboard .linguarank-ai-header');
        if (dashboardHeader && window.MutationObserver) {
            new window.MutationObserver(normalizeThirdPartyNotices).observe(dashboardHeader, { childList: true, subtree: true });
        }
        $('[data-linguarank-ai-language-search]').each(function () {
            filterLanguagePicker($(this));
        });
    });

    $(window).on('hashchange', function () {
        activateDashboardTab(tabFromHash());
    });

    $(document).on('click', '[data-linguarank-ai-tab]', function (event) {
        event.preventDefault();
        var tab = $(this).data('linguarank-ai-tab') || 'overview';
        activateDashboardTab(tab);
        if (history.pushState) {
            history.pushState(null, '', '#linguarank-ai-' + tab);
        } else {
            window.location.hash = 'linguarank-ai-' + tab;
        }
    });

    $(document).on('click', '[data-linguarank-ai-settings-tab]', function (event) {
        event.preventDefault();
        activateSettingsSection(String($(this).data('linguarank-ai-settings-tab') || 'providers'));
    });

    $(document).on('input change', '#linguarank-ai-settings-form :input', function () {
        updateSettingsDirtyCount();
    });

    $(document).on('input', '[data-linguarank-ai-language-search]', function () {
        filterLanguagePicker($(this));
    });

    $(document).on('change', '[data-linguarank-ai-language-card] input[type="checkbox"]', function () {
        $(this).closest('[data-linguarank-ai-language-card]').toggleClass('is-selected', this.checked);
    });

    function estimateTranslation(postId) {
        var $output = $('[data-linguarank-ai-estimate]');
        if (!$output.length) {
            return;
        }
        if (!postId) {
            $output.removeClass('is-ready is-error').find('span').text(LinguaRankAIAdmin.strings.estimateHint || '');
            return;
        }
        $output.addClass('is-loading').removeClass('is-ready is-error');
        $.ajax({
            method: 'POST',
            url: LinguaRankAIAdmin.ajaxUrl,
            dataType: 'json',
            data: { action: 'linguarank_ai_estimate_translation', nonce: LinguaRankAIAdmin.nonce, post_id: postId }
        }).done(function (response) {
            if (!response || !response.success) {
                $output.addClass('is-error').find('span').text(messageFromResponse(response));
                return;
            }
            $output.addClass('is-ready').find('span').text(response.data.message || '');
        }).fail(function (xhr) {
            $output.addClass('is-error').find('span').text(messageFromResponse(xhr.responseJSON || null));
        }).always(function () {
            $output.removeClass('is-loading');
        });
    }

    $(document).on('change', '#linguarank_ai_quick_post', function () {
        quickPostId = null;
        $('[data-linguarank-ai-quick-translations], [data-linguarank-ai-progress-global], [data-linguarank-ai-global-result]').empty();
        estimateTranslation($(this).val());
    });

    $(document).on('click', '.linguarank-ai-add-glossary-row', function () {
        var $root = $(this).closest('[data-linguarank-ai-glossary]');
        var template = $root.find('[data-linguarank-ai-glossary-template]').html() || '';
        var index = Date.now().toString(36) + Math.floor(Math.random() * 1000).toString(36);
        $root.find('[data-linguarank-ai-glossary-rows]').append(template.replace(/__INDEX__/g, index));
    });

    $(document).on('click', '.linguarank-ai-remove-glossary-row', function () {
        $(this).closest('[data-linguarank-ai-glossary-row]').remove();
    });

    $(document).on('change', '.linguarank-ai-glossary-import-form input[type="file"]', function () {
        if (this.files && this.files.length && this.form) {
            this.form.submit();
        }
    });

    function updateGlossaryPresetPreview(select) {
        var $select = $(select);
        var option = select.options[select.selectedIndex];
        var $preview = $select.closest('aside').find('[data-linguarank-ai-glossary-preset-preview]');
        var rules = option ? String(option.getAttribute('data-preset-rules') || '').trim() : '';
        var label = option ? String(option.textContent || '').trim() : '';
        var emptyText = String($preview.attr('data-empty-text') || '');

        $preview.toggleClass('is-empty', !rules);
        $preview.find('[data-linguarank-ai-glossary-preset-label]').text(label);
        $preview.find('[data-linguarank-ai-glossary-preset-rules]').text(rules || emptyText);
    }

    $(document).on('change', '[data-linguarank-ai-glossary-preset]', function () {
        updateGlossaryPresetPreview(this);
    });

    $('[data-linguarank-ai-glossary-preset]').each(function () {
        updateGlossaryPresetPreview(this);
    });

    $(document).on('change', '.linguarank-ai-token-mode input[type="radio"]', function () {
        $(this).closest('.linguarank-ai-token-mode').find('label').removeClass('is-selected');
        $(this).closest('label').addClass('is-selected');
    });

    $(document).on('change', '[data-linguarank-ai-reviewer]', function () {
        var $select = $(this);
        $select.prop('disabled', true);
        $.ajax({
            method: 'POST',
            url: LinguaRankAIAdmin.ajaxUrl,
            dataType: 'json',
            data: {
                action: 'linguarank_ai_assign_reviewer',
                nonce: LinguaRankAIAdmin.nonce,
                post_id: $select.data('post-id'),
                language: $select.data('language'),
                user_id: $select.val()
            }
        }).fail(function (xhr) {
            window.alert(messageFromResponse(xhr.responseJSON || null));
        }).always(function () {
            $select.prop('disabled', false);
        });
    });

    $(document).on('click', '.linguarank-ai-toggle-lock', function (event) {
        event.preventDefault();
        var $button = $(this);
        var shouldLock = String($button.data('locked')) !== '1';
        setButtonBusy($button, true);
        $.ajax({
            method: 'POST',
            url: LinguaRankAIAdmin.ajaxUrl,
            dataType: 'json',
            data: {
                action: 'linguarank_ai_toggle_translation_lock',
                nonce: LinguaRankAIAdmin.nonce,
                translation_id: $button.data('translation-id'),
                locked: shouldLock ? 1 : 0
            }
        }).done(function (response) {
            if (!response || !response.success) {
                return;
            }
            $button.data('locked', response.data.locked ? '1' : '0')
                .attr('data-locked', response.data.locked ? '1' : '0')
                .toggleClass('is-locked', !!response.data.locked)
                .text(response.data.label || '');
        }).always(function () {
            setButtonBusy($button, false);
        });
    });

    $(document).on('click', '.linguarank-ai-load-compatibility', function (event) {
        event.preventDefault();
        var $button = $(this);
        setButtonBusy($button, true);
        ajaxSimpleAction('linguarank_ai_elementor_matrix', {}, $button, '[data-linguarank-ai-compatibility-output]', 'matrixHtml');
    });

    $(document).on('click', '[data-linguarank-ai-material-filter]', function () {
        var $button = $(this);
        var filter = String($button.data('linguarank-ai-material-filter') || 'all');

        $('[data-linguarank-ai-material-filter]').removeClass('is-active');
        $button.addClass('is-active');
        $('[data-linguarank-ai-material-state]').each(function () {
            var state = String($(this).data('linguarank-ai-material-state') || 'need');
            var visible = filter === 'all' || state === filter || (filter === 'need' && state === 'running');
            $(this).prop('hidden', !visible);
            if (!visible) {
                $(this).find('input[data-linguarank-ai-bulk-post]').prop('checked', false);
            }
        });
    });

    $(document).on('toggle', '.linguarank-ai-row-menu', function () {
        if (!this.open) {
            return;
        }
        $('.linguarank-ai-row-menu').not(this).prop('open', false);
    });

    $(document).on('click', function (event) {
        if (!$(event.target).closest('.linguarank-ai-row-menu').length) {
            $('.linguarank-ai-row-menu').prop('open', false);
        }
    });

    $(document).on('click', '.linguarank-ai-run-translate', function (event) {
        event.preventDefault();
        if ($(this).hasClass('is-busy')) {
            return;
        }
        runAction($(this).data('post-id'), 'linguarank_ai_generate_post_translations', $(this));
    });

    $(document).on('click', '.linguarank-ai-retry-errors', function (event) {
        event.preventDefault();
        if ($(this).hasClass('is-busy')) {
            return;
        }
        runAction($(this).data('post-id'), 'linguarank_ai_retry_failed_translations', $(this));
    });


    $(document).on('click', '.linguarank-ai-clear-translations', function (event) {
        event.preventDefault();
        if ($(this).hasClass('is-busy')) {
            return;
        }
        if (LinguaRankAIAdmin.strings.confirmDeleteTranslations && !window.confirm(LinguaRankAIAdmin.strings.confirmDeleteTranslations)) {
            return;
        }
        runAction($(this).data('post-id'), 'linguarank_ai_clear_post_translations', $(this));
    });

    $(document).on('click', '.linguarank-ai-cancel-job', function (event) {
        event.preventDefault();
        if ($(this).hasClass('is-busy')) {
            return;
        }
        runAction($(this).data('post-id'), 'linguarank_ai_cancel_translation_job', $(this));
    });

    $(document).on('click', '.linguarank-ai-run-selected', function () {
        if ($(this).hasClass('is-busy')) {
            return;
        }

        var postId = $('#linguarank_ai_quick_post').val();
        if (!postId) {
            $('[data-linguarank-ai-global-result]')
                .text(LinguaRankAIAdmin.strings.choosePost)
                .addClass('is-error')
                .removeClass('is-ok');
            return;
        }

        quickPostId = String(postId);
        $('[data-linguarank-ai-quick-translations], [data-linguarank-ai-progress-global]').empty();
        runAction(postId, 'linguarank_ai_generate_post_translations', $(this));
    });

    $(document).on('click', '.linguarank-ai-clear-memory', function () {
        if ($(this).hasClass('is-busy')) {
            return;
        }

        runMemoryClear($(this));
    });

    $(document).on('click', '.linguarank-ai-test-openai', function () {
        if ($(this).hasClass('is-busy')) {
            return;
        }

        runOpenAITest($(this));
    });

    $(document).on('click', '.linguarank-ai-health-check', function () {
        if ($(this).hasClass('is-busy')) {
            return;
        }

        runHealthCheck($(this));
    });


    $(document).on('change', '[data-linguarank-ai-select-visible]', function () {
        var checked = this.checked;
        $(this).closest('.linguarank-ai-tab-panel, .linguarank-ai-panel, table').find('[data-linguarank-ai-bulk-post]').prop('checked', checked);
    });

    $(document).on('click', '.linguarank-ai-run-bulk', function (event) {
        event.preventDefault();
        if (bulkState.running) {
            return;
        }
        var ids = selectedBulkPostIds();
        if (!ids.length) {
            updateBulkState(LinguaRankAIAdmin.strings.bulkQueueEmpty || LinguaRankAIAdmin.strings.choosePost);
            return;
        }
        bulkState.queue = ids.slice(0);
        bulkState.action = $(this).data('linguarank-ai-bulk-action') || 'linguarank_ai_generate_post_translations';
        bulkState.paused = false;
        bulkState.running = true;
        runNextBulkItem($(this));
    });

    $(document).on('click', '.linguarank-ai-bulk-pause', function (event) {
        event.preventDefault();
        bulkState.paused = true;
        updateBulkState(LinguaRankAIAdmin.strings.queueStatusRunning + ' / paused');
    });

    $(document).on('click', '.linguarank-ai-bulk-resume', function (event) {
        event.preventDefault();
        if (!bulkState.running || !bulkState.paused) {
            return;
        }
        bulkState.paused = false;
        updateBulkState(LinguaRankAIAdmin.strings.queueStatusRunning || 'Running');
        runNextBulkItem($(this));
    });

    $(document).on('click', '.linguarank-ai-insert-glossary-example', function (event) {
        event.preventDefault();
        var $textarea = $(this).closest('.linguarank-ai-glossary-code-editor').find('textarea');
        var example = 'FOB = preserve exactly\nSEO: adapt Title and Meta Description to target-language search intent.';
        var current = String($textarea.val() || '').trim();
        if (current.indexOf('FOB = preserve exactly') === -1) {
            $textarea.val((current ? current + '\n' : '') + example).trigger('input').trigger('change').focus();
        }
    });

    $(document).on('click', '.linguarank-ai-review-action', function (event) {
        event.preventDefault();
        var $button = $(this);
        var $status = $button.closest('.linguarank-ai-review-card').find('[data-linguarank-ai-review-status]');
        setButtonBusy($button, true);
        $.ajax({
            method: 'POST',
            url: LinguaRankAIAdmin.ajaxUrl,
            dataType: 'json',
            data: {
                action: $button.data('review-action'),
                nonce: LinguaRankAIAdmin.nonce,
                post_id: $button.data('post-id'),
                language: $button.data('language')
            }
        }).done(function (response) {
            if (!response || !response.success) {
                $status.text(messageFromResponse(response));
                return;
            }
            var label = response.data.statusLabel || response.data.message || LinguaRankAIAdmin.strings.reviewSaved;
            var className = $button.data('review-action') === 'linguarank_ai_approve_translation_review' ? 'is-approved' : 'is-needs_work';
            $status.removeClass('is-needs_review is-approved is-needs_work').addClass(className).text(label);
            if (response.data.statusesHtml) {
                updateStatuses($button.data('post-id'), response.data.statusesHtml);
            }
        }).fail(function (xhr) {
            $status.text(messageFromResponse(xhr.responseJSON || null));
        }).always(function () {
            setButtonBusy($button, false);
        });
    });

    $(document).on('click', '.linguarank-ai-restore-snapshot', function (event) {
        event.preventDefault();
        ajaxSimpleAction('linguarank_ai_restore_translation_snapshot', {
            translation_id: $(this).data('translation-id')
        }, $(this), $(this).closest('.linguarank-ai-review-card').find('[data-linguarank-ai-review-status]'), null);
    });

    $(document).on('click', '.linguarank-ai-run-benchmark', function (event) {
        event.preventDefault();
        ajaxSimpleAction('linguarank_ai_benchmark_providers', {}, $(this), '[data-linguarank-ai-benchmark-output]', 'benchmarkHtml');
    });

    $(document).on('click', '.linguarank-ai-translate-strings', function (event) {
        event.preventDefault();
        ajaxSimpleAction('linguarank_ai_translate_polylang_strings', {}, $(this), '[data-linguarank-ai-strings-result]', null);
    });

    // Test exactly one provider with its saved settings.
    $(document).on('click', '.linguarank-ai-test-provider', function (event) {
        event.preventDefault();
        var $button = $(this);
        var provider = String($button.data('provider') || '');
        var $output = $('[data-linguarank-ai-test-output="' + provider + '"]');
        var dirty = parseInt($('[data-linguarank-ai-settings-dirty-count]').first().text(), 10) || 0;
        if (dirty > 0) {
            $output.text(LinguaRankAIAdmin.strings.testSaveFirst).addClass('is-error').removeClass('is-ok');
            return;
        }
        setButtonBusy($button, true);
        $output.text(LinguaRankAIAdmin.strings.testRunning).removeClass('is-ok is-error');
        $.ajax({
            method: 'POST',
            url: LinguaRankAIAdmin.ajaxUrl,
            dataType: 'json',
            data: { action: 'linguarank_ai_test_provider_connection', nonce: LinguaRankAIAdmin.nonce, provider: provider }
        }).done(function (response) {
            var ok = !!(response && response.success);
            $output.text(ok ? response.data.message : messageFromResponse(response)).toggleClass('is-ok', ok).toggleClass('is-error', !ok);
        }).fail(function (xhr) {
            $output.text(messageFromResponse(xhr.responseJSON || null)).addClass('is-error').removeClass('is-ok');
        }).always(function () {
            setButtonBusy($button, false);
        });
    });

    // Fill an endpoint field with a documented example address.
    $(document).on('click', '.linguarank-ai-use-endpoint', function (event) {
        event.preventDefault();
        var $field = $($(this).data('target'));
        $field.val(String($(this).data('endpoint') || '')).removeAttr('aria-invalid').trigger('input').trigger('change').trigger('focus');
    });

    // Removing a saved key is explicit and confirmed.
    $(document).on('change', '.linguarank-ai-remove-key input[type="checkbox"]', function () {
        var question = String($(this).data('confirm') || '');
        if (this.checked && question && !window.confirm(question)) {
            this.checked = false;
        }
    });

    // Escape closes an open row menu and returns focus to its toggle.
    $(document).on('keydown', function (event) {
        if (event.key !== 'Escape') {
            return;
        }
        $('details.linguarank-ai-row-menu[open]').each(function () {
            this.open = false;
            $(this).children('summary').trigger('focus');
        });
    });

    // Keep help tooltips inside the viewport.
    $(document).on('mouseenter focusin', '.linguarank-ai-help', function () {
        var rect = this.getBoundingClientRect();
        var half = Math.min(170, (window.innerWidth - 32) / 2);
        $(this)
            .toggleClass('is-align-end', rect.left + rect.width / 2 + half > window.innerWidth - 12)
            .toggleClass('is-align-start', rect.left + rect.width / 2 - half < 12);
    });

})(jQuery);
