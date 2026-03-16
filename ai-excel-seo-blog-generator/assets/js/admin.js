/* AI Excel SEO Blog Generator - Admin JS v2.3 (Gemini + OpenRouter + OpenAI) */
(function ($) {
    'use strict';

    if (typeof aiesgData === 'undefined') { return; }

    var ajaxurl = aiesgData.ajaxurl;
    var nonce   = aiesgData.nonce;
    var str     = aiesgData.strings;

    /* ── Notice ──────────────────────────────────────────────────────────── */
    function notice(msg, type) {
        var $n = $('#aiesg-notice');
        if (!$n.length) { return; }
        $n.removeClass('is-ok is-err')
          .addClass(type === 'success' ? 'is-ok' : 'is-err')
          .html(msg).show();
        if (type === 'success') {
            clearTimeout(window._aiesgTimer);
            window._aiesgTimer = setTimeout(function () { $n.fadeOut(400); }, 8000);
        }
    }

    function updateStats(stats) {
        if (!stats) { return; }
        $.each(stats, function (key, val) {
            $('[data-stat="' + key.toLowerCase() + '"]').text(val);
        });
    }

    function doAction(action, $btn, confirm_msg, extra, cb) {
        if (confirm_msg && !window.confirm(confirm_msg)) { return; }
        var orig = $btn.text();
        $btn.prop('disabled', true).text(str.processing);
        $.post(ajaxurl, $.extend({ action: action, nonce: nonce }, extra || {}))
            .done(function (res) {
                if (res.success) {
                    notice(res.data.msg || str.done, 'success');
                    updateStats(res.data.stats);
                    if (typeof cb === 'function') { cb(res.data); }
                } else {
                    notice((res.data && res.data.msg) ? res.data.msg : 'Error.', 'error');
                }
            })
            .fail(function () { notice('Request failed. Please try again.', 'error'); })
            .always(function () { $btn.prop('disabled', false).text(orig); });
    }

    /* ── Dashboard buttons ────────────────────────────────────────────────── */
    $('#aiesg-run-batch').on('click',     function () { doAction('aiesg_run_batch',     $(this), null, null, null); });
    $('#aiesg-retry-failed').on('click',  function () { doAction('aiesg_retry_failed',  $(this), null, null, null); });
    $('#aiesg-refresh-links').on('click', function () { doAction('aiesg_refresh_links', $(this), str.confirm_links, null, null); });
    $('#aiesg-clear-queue').on('click',   function () { doAction('aiesg_clear_queue',   $(this), str.confirm_clear, null, null); });
    $('#aiesg-clear-log').on('click',     function () {
        doAction('aiesg_clear_log', $(this), null, null, function () {
            $('#aiesg-log').html('<p class="aiesg-empty">Log cleared.</p>');
        });
    });

    /* ── Queue: Regenerate ───────────────────────────────────────────────── */
    $(document).on('click', '.aiesg-regen-btn', function () {
        var $btn = $(this), postId = $btn.data('post-id'), title = $btn.data('title');
        if (!window.confirm('Regenerate AI content for:\n"' + title + '"?\n\nA fresh post will be created.')) { return; }
        var orig = $btn.text();
        $btn.prop('disabled', true).text('⏳');
        $.post(ajaxurl, { action: 'aiesg_regenerate_post', nonce: nonce, post_id: postId })
            .done(function (res) {
                if (res.success) {
                    $btn.closest('tr').find('td:nth-child(5)').html('<a href="' + res.data.edit_url + '" target="_blank">#' + res.data.new_id + '</a>');
                    $btn.text('✅').prop('disabled', true);
                    notice(res.data.msg, 'success');
                } else {
                    $btn.prop('disabled', false).text(orig);
                    notice(res.data.msg || 'Failed.', 'error');
                }
            })
            .fail(function () { $btn.prop('disabled', false).text(orig); notice('Request failed.', 'error'); });
    });

    /* ── Queue: Delete ───────────────────────────────────────────────────── */
    $(document).on('click', '.aiesg-delete-btn', function () {
        var $btn = $(this);
        if (!window.confirm('Delete this post and requeue it?')) { return; }
        $btn.prop('disabled', true).text('⏳');
        $.post(ajaxurl, { action: 'aiesg_delete_post', nonce: nonce, post_id: $btn.data('post-id') })
            .done(function (res) {
                if (res.success) {
                    var $row = $btn.closest('tr');
                    $row.find('.aiesg-badge').attr('class', 'aiesg-badge aiesg-badge--queued').text('Queued');
                    $row.find('td:nth-child(5)').html('—');
                    $btn.closest('td').html('—');
                    updateStats(res.data.stats);
                    notice(res.data.msg, 'success');
                } else { $btn.prop('disabled', false).text('🗑'); }
            })
            .fail(function () { $btn.prop('disabled', false).text('🗑'); });
    });

    /* ── Settings: Test API buttons ──────────────────────────────────────── */
    function testApiKey($btn, $result, which) {
        var orig = $btn.text();
        $btn.prop('disabled', true).text('Testing…');
        $result.html('<em style="color:#888">Connecting…</em>');
        $.post(ajaxurl, { action: 'aiesg_test_api', nonce: nonce, which: which })
            .done(function (res) {
                if (res.success) {
                    $result.html('<strong style="color:#2D7A45">' + res.data.msg + '</strong>');
                } else {
                    $result.html('<strong style="color:#C0392B">' + (res.data.msg || 'Failed.') + '</strong>');
                }
            })
            .fail(function () { $result.html('<strong style="color:#C0392B">❌ Network error.</strong>'); })
            .always(function () { $btn.prop('disabled', false).text(orig); });
    }

    $('#aiesg-test-gemini').on('click',      function () { testApiKey($(this), $('#aiesg-gemini-test-result'),      'gemini'); });
    $('#aiesg-test-openrouter').on('click',  function () { testApiKey($(this), $('#aiesg-openrouter-test-result'),  'openrouter'); });
    $('#aiesg-test-openai').on('click',      function () { testApiKey($(this), $('#aiesg-openai-test-result'),      'openai'); });

    /* ── Settings: Provider toggle (show active, dim others) ─────────────── */
    var $sections = {
        'gemini':      $('#aiesg-gemini-section'),
        'openrouter':  $('#aiesg-openrouter-section'),
        'openai':      $('#aiesg-openai-section')
    };

    function toggleProviderSections() {
        var active = $('input[name="ai_provider"]:checked').val() || 'gemini';
        $.each($sections, function (key, $sec) {
            if (key === active) {
                $sec.css('opacity', '1').find('input,select,button').prop('disabled', false);
                $sec.find('.aiesg-active-marker').show();
            } else {
                $sec.css('opacity', '0.45').find('input,select,button').prop('disabled', true);
                $sec.find('.aiesg-active-marker').hide();
            }
        });
    }

    if ($('input[name="ai_provider"]').length) {
        toggleProviderSections();
        $('input[name="ai_provider"]').on('change', toggleProviderSections);
    }

    /* ── Settings: Pexels key toggle ──────────────────────────────────────── */
    function togglePexels() {
        $('#pexels-row').toggle($('#image_source').val() === 'pexels');
    }
    if ($('#image_source').length) { togglePexels(); $('#image_source').on('change', togglePexels); }

    /* ── Live stat polling ────────────────────────────────────────────────── */
    if ($('.aiesg-stats-bar').length) {
        setInterval(function () {
            $.post(ajaxurl, { action: 'aiesg_get_stats', nonce: nonce })
                .done(function (res) { if (res.success) { updateStats(res.data); } });
        }, 30000);
    }

    /* ── Upload: file info ────────────────────────────────────────────────── */
    $('#aiesg_file').on('change', function () {
        var f = this.files && this.files[0];
        if (f) { $(this).next('.description').text('Selected: ' + f.name + ' (' + (f.size/1024).toFixed(1) + ' KB)'); }
    });

}(jQuery));
