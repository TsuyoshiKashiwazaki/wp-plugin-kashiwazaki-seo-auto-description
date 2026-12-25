/**
 * 編集画面のパネル: ディスクリプションの生成・手直し・コピー。
 */
(function ($) {
    'use strict';

    $(function () {
        var cfg = window.kashiwazakiSeoDescription;
        var $box = $('#ksad-box');

        if (!cfg || !$box.length) {
            return;
        }

        var $text = $('#ksad-text');
        var $count = $('#ksad-count');
        var $generate = $('#ksad-generate');
        var $copy = $('#ksad-copy');
        var $status = $('#ksad-status');
        var $logBody = $('#ksad-log-body');

        var canGenerate = !$generate.prop('disabled');
        var busy = false;
        var savedText = $text.val();
        var logLines = [];

        /**
         * 経過時間を測るための時刻（ミリ秒）。
         * パソコンの時計が途中で合わせ直されても戻らない時計を使う。
         */
        function tick() {
            return (window.performance && typeof window.performance.now === 'function') ? window.performance.now() : Date.now();
        }

        /**
         * ログに付ける時刻（24 時間の HH:MM:SS。ブラウザの言語設定で形が変わらないようにする）。
         */
        function clock() {
            var d = new Date();
            var two = function (n) { return (n < 10 ? '0' : '') + n; };
            return two(d.getHours()) + ':' + two(d.getMinutes()) + ':' + two(d.getSeconds());
        }

        function log(message) {
            var line = '[' + clock() + '] ' + message;
            logLines.push(line);
            $('<div>').text(line).appendTo($logBody);
            if ($logBody.length) {
                $logBody.scrollTop($logBody[0].scrollHeight);
            }
        }

        function countChars(value) {
            return Array.from(String(value)).length;
        }

        function updateCount() {
            var value = $text.val();
            $count.text(countChars(value));
            $copy.prop('disabled', $.trim(value) === '');
        }

        function setStatus(message, type, linkUrl, linkText, note) {
            $status.removeClass('is-error is-success is-busy').empty();

            if (!message) {
                return;
            }
            if (type) {
                $status.addClass('is-' + type);
            }
            if (type === 'busy') {
                $('<span class="spinner is-active ksad-spinner"></span>').appendTo($status);
            }
            $('<span></span>').text(message).appendTo($status);

            if (note) {
                $('<span class="ksad-warning"></span>').text(note).appendTo($status);
            }
            if (linkUrl) {
                $status.append(' ');
                $('<a></a>').attr('href', linkUrl).text(linkText).appendTo($status);
            }
        }

        function showError(message, code) {
            var needsSettings = $.inArray(code, ['no_api_key', 'invalid_api_key', 'model_not_found']) !== -1;
            if (needsSettings && cfg.settingsUrl) {
                setStatus(message, 'error', cfg.settingsUrl, '設定画面を開く');
            } else {
                setStatus(message, 'error');
            }
        }

        /**
         * 編集中の（まだ保存していない）タイトルと本文を集める。
         * 取れなかった項目は送らず、サーバー側で保存済みの内容を使う。
         */
        function getEditorData() {
            var data = {};

            try {
                if (document.body.classList.contains('block-editor-page') && window.wp && wp.data && wp.data.select) {
                    var editor = wp.data.select('core/editor');
                    if (editor && typeof editor.getEditedPostContent === 'function') {
                        var content = editor.getEditedPostContent();
                        if (typeof content === 'string') {
                            data.content = content;
                            data.title = String(editor.getEditedPostAttribute('title') || '');
                            data.excerpt = String(editor.getEditedPostAttribute('excerpt') || '');
                        }
                    }
                }
            } catch (error) {
                data = {};
                log('編集中の内容を読み取れなかったため、保存済みの内容をもとにします。');
            }

            if (typeof data.content !== 'string') {
                var $title = $('#title');
                var $content = $('#content');
                var $excerpt = $('#excerpt');

                if ($title.length) {
                    data.title = $title.val();
                }
                if ($content.length) {
                    var mce = (window.tinymce && typeof window.tinymce.get === 'function') ? window.tinymce.get('content') : null;
                    data.content = (mce && !mce.isHidden()) ? mce.getContent() : $content.val();
                }
                if ($excerpt.length) {
                    data.excerpt = $excerpt.val();
                }
            }

            if (typeof data.content === 'string') {
                data.content = data.content.slice(0, 200000);
            }

            return data;
        }

        function generate() {
            if (busy || !canGenerate) {
                return;
            }

            if ($.trim($text.val()) !== '' &&
                !window.confirm('いまのディスクリプションを、新しく生成した文章に置き換えます。よろしいですか？')) {
                return;
            }

            var started = tick();
            var payload = $.extend({
                action: 'kashiwazaki_seo_description_generate',
                nonce: cfg.nonce,
                post_id: $box.data('postId')
            }, getEditorData());

            busy = true;
            $generate.prop('disabled', true);
            setStatus('AI が文章を作っています…', 'busy');
            log('生成を始めました（投稿 ID: ' + payload.post_id + '）。');

            $.ajax({
                url: cfg.ajaxUrl,
                type: 'POST',
                dataType: 'json',
                timeout: cfg.timeout,
                data: payload
            }).done(function (response) {
                var seconds = (Math.max(0, tick() - started) / 1000).toFixed(1);
                var data = (response && response.data) ? response.data : {};

                if (response && response.success && typeof data.description === 'string') {
                    $text.val(data.description);
                    savedText = data.description;
                    updateCount();
                    if (data.notice) {
                        // 設定とは別のモデルで生成したときは、そのことを知らせる
                        setStatus('生成して保存しました。', 'success', cfg.settingsUrl, '設定画面を開く', data.notice);
                        log(data.notice);
                    } else {
                        setStatus('生成して保存しました。', 'success');
                    }

                    var usage = (data.usage && data.usage.total_tokens) ? '・' + data.usage.total_tokens + ' トークン' : '';
                    log('生成して保存しました（' + seconds + ' 秒・' + data.length + ' 文字・モデル: ' + data.model + usage + '）。');
                    return;
                }

                var message = data.message || '生成に失敗しました。もう一度お試しください。';
                showError(message, data.code);
                log('失敗しました（' + seconds + ' 秒）: ' + message);
            }).fail(function (xhr, textStatus) {
                var message;

                if (textStatus === 'timeout') {
                    message = '時間内に応答がありませんでした。少し待ってから、もう一度お試しください。';
                } else if (xhr && xhr.status === 403) {
                    message = 'ページを開いてから時間がたったため、確認に失敗しました。ページを再読み込みしてから、もう一度お試しください。';
                } else {
                    message = '通信に失敗しました（' + ((xhr && xhr.status) ? 'HTTP ' + xhr.status : textStatus) + '）。もう一度お試しください。';
                }

                showError(message);
                log('失敗しました: ' + message);
            }).always(function () {
                busy = false;
                $generate.prop('disabled', false);
            });
        }

        function copyToClipboard(text, done) {
            function fallback() {
                var $temp = $('<textarea></textarea>')
                    .val(text)
                    .attr('readonly', 'readonly')
                    .css({ position: 'fixed', top: 0, left: 0, opacity: 0 })
                    .appendTo(document.body);
                var copied = false;

                $temp[0].select();
                try {
                    copied = document.execCommand('copy');
                } catch (error) {
                    copied = false;
                }
                $temp.remove();
                done(copied);
            }

            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(function () {
                    done(true);
                }, fallback);
            } else {
                fallback();
            }
        }

        $generate.on('click', generate);

        $copy.on('click', function () {
            var value = $.trim($text.val());
            if (value === '') {
                return;
            }
            copyToClipboard(value, function (copied) {
                if (copied) {
                    setStatus('コピーしました。', 'success');
                } else {
                    setStatus('コピーできませんでした。文章を選んで、手でコピーしてください。', 'error');
                }
            });
        });

        $text.on('input', function () {
            updateCount();
            if (busy) {
                return;
            }
            if ($text.val() !== savedText) {
                setStatus('手で直した内容は、投稿を保存すると反映されます。');
            } else {
                setStatus('');
            }
        });

        $('#ksad-log-copy').on('click', function () {
            var $button = $(this);
            if (!logLines.length) {
                return;
            }
            copyToClipboard(logLines.join('\n'), function (copied) {
                $button.text(copied ? 'コピーしました' : 'コピーできませんでした');
                window.setTimeout(function () {
                    $button.text('ログをコピー');
                }, 2000);
            });
        });

        updateCount();
    });
})(jQuery);
