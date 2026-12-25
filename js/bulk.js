/**
 * 「一括ディスクリプション生成＆登録」タブ。
 */
(function ($) {
    'use strict';

    $(function () {
        var cfg = window.kashiwazakiSeoDescriptionBulk;
        var $rows = $('#ksad-rows');

        if (!cfg || !$rows.length) {
            return;
        }

        var $generate = $('#ksad-bulk-generate');
        var $excerpt = $('#ksad-bulk-excerpt');
        var $cancel = $('#ksad-bulk-cancel');
        var $checkAll = $('#ksad-cb-all');
        var $selected = $('#ksad-selected-count');
        var $progress = $('#ksad-progress');
        var $progressTitle = $('#ksad-progress-title');
        var $progressText = $('#ksad-progress-text');
        var $progressTrack = $('#ksad-progress-track');
        var $progressBar = $('#ksad-progress-bar');
        var $log = $('#ksad-progress-log');

        // 処理中だけ値が入る: { mode, items, index, ok, failed, skipped, cancelled, streak, stopReason }
        var run = null;

        function checkboxes() {
            return $rows.find('.ksad-cb');
        }

        function countChars(value) {
            return Array.from(String(value)).length;
        }

        /* ---------- 選択 ---------- */

        function updateSelection() {
            var $all = checkboxes();
            var count = $all.filter(':checked').length;

            $selected.text(count + ' 件を選択中');
            $checkAll.prop('checked', $all.length > 0 && count === $all.length);
            $checkAll.prop('indeterminate', count > 0 && count < $all.length);

            if (!run) {
                $generate.prop('disabled', count === 0 || !cfg.hasApiKey);
                $excerpt.prop('disabled', count === 0);
            }
        }

        $checkAll.on('click', function () {
            checkboxes().not(':disabled').prop('checked', this.checked);
            updateSelection();
        });

        // 範囲選択（Shift + クリック）は WordPress 本体が後から反映するので、少し待ってから数える
        $rows.on('click change', '.ksad-cb', function () {
            window.setTimeout(updateSelection, 0);
        });

        $('[data-ksad-select]').on('click', function () {
            if (run) {
                return;
            }
            var mode = $(this).attr('data-ksad-select');

            checkboxes().each(function () {
                var has = $(this).closest('tr').attr('data-has-description') === '1';
                this.checked = mode === 'all' ||
                    (mode === 'missing' && !has) ||
                    (mode === 'generated' && has);
            });
            updateSelection();
        });

        /* ---------- 文章のセル ---------- */

        // 3 行に収まっていない文章にだけ「全文を表示」を出す
        function refreshClips($scope) {
            ($scope || $rows).find('.ksad-clip').each(function () {
                var $clip = $(this);
                var $more = $clip.siblings('.ksad-more');

                if ($clip.hasClass('is-open')) {
                    $more.prop('hidden', false);
                    return;
                }
                $more.prop('hidden', this.scrollHeight <= this.clientHeight + 1);
            });
        }

        function setTextCell($cell, text, emptyLabel, id) {
            $cell.empty();

            if (!text) {
                $('<span class="ksad-empty"></span>').text(emptyLabel).appendTo($cell);
                return;
            }

            $('<div class="ksad-clip"></div>').attr('id', id).text(text).appendTo($cell);
            $('<span class="ksad-length"></span>').text(countChars(text) + ' 文字').appendTo($cell);
            $cell.append(' ');
            $('<button type="button" class="button-link ksad-more" aria-expanded="false" hidden>全文を表示</button>')
                .attr('aria-controls', id)
                .appendTo($cell);

            refreshClips($cell);
        }

        function setExcerptCell($row, excerpt, same) {
            var $cell = $row.find('.ksad-col-excerpt');

            $row.attr('data-has-excerpt', excerpt !== '' ? '1' : '0');
            $row.attr('data-excerpt-same', same ? '1' : '0');

            if (same) {
                $cell.empty();
                $('<span class="ksad-same"></span>').text('ディスクリプションと同じ').appendTo($cell);
                return;
            }
            setTextCell($cell, excerpt, 'なし', 'ksad-excerpt-' + $row.attr('data-post-id'));
        }

        $rows.on('click', '.ksad-more', function () {
            var $more = $(this);
            var $clip = $more.siblings('.ksad-clip');
            var open = !$clip.hasClass('is-open');

            $clip.toggleClass('is-open', open);
            $more.attr('aria-expanded', open ? 'true' : 'false').text(open ? '閉じる' : '全文を表示');
        });

        var resizeTimer = null;
        function refreshClipsLater() {
            window.clearTimeout(resizeTimer);
            resizeTimer = window.setTimeout(function () {
                refreshClips();
            }, 150);
        }

        $(window).on('resize', refreshClipsLater);

        // ウィンドウの大きさが同じでも、スクロールバーの出入りやメニューの開閉で表の幅は変わる。
        // そのときも「全文を表示」の出し分けを測り直す。
        if (window.ResizeObserver && $rows.length) {
            var lastRowsWidth = Math.round($rows[0].getBoundingClientRect().width);
            new window.ResizeObserver(function () {
                var width = Math.round($rows[0].getBoundingClientRect().width);
                if (width !== lastRowsWidth) {
                    lastRowsWidth = width;
                    refreshClipsLater();
                }
            }).observe($rows[0]);
        }

        /* ---------- 進み具合 ---------- */

        function addLog(message, type) {
            var $item = $('<li></li>').text(message);
            if (type) {
                $item.addClass('is-' + type);
            }
            $item.appendTo($log);
            $log.scrollTop($log[0].scrollHeight);
        }

        function setProgress() {
            var total = run.items.length;
            var percent = total ? Math.round((run.index / total) * 100) : 0;

            $progressText.text(run.index + ' / ' + total);
            $progressBar.css('width', percent + '%');
            $progressTrack.attr('aria-valuenow', percent);
        }

        function lockUi(locked) {
            checkboxes().prop('disabled', locked);
            $checkAll.prop('disabled', locked);
            $('[data-ksad-select]').prop('disabled', locked);
            $('#ksad-filter').find('select, button').prop('disabled', locked);

            if (locked) {
                $generate.prop('disabled', true);
                $excerpt.prop('disabled', true);
            }
        }

        function label(item) {
            return '「' + item.title + '」（ID ' + item.id + '）';
        }

        /* ---------- 処理 ---------- */

        function finish() {
            var remaining = run.items.length - run.index;
            var parts = ['成功 ' + run.ok + ' 件'];
            var head;

            if (run.failed) {
                parts.push('失敗 ' + run.failed + ' 件');
            }
            if (run.skipped) {
                parts.push('対象外 ' + run.skipped + ' 件');
            }
            if (remaining > 0) {
                parts.push('未処理 ' + remaining + ' 件');
            }

            if (run.stopReason) {
                head = '途中で止めました';
                addLog(run.stopReason, 'error');
            } else if (run.cancelled && remaining > 0) {
                head = '中止しました';
            } else {
                head = '完了しました';
            }

            $progressTitle.text(head + '（' + parts.join('・') + '）');
            $progress.toggleClass('is-warning', run.failed > 0 || remaining > 0);
            $cancel.prop('disabled', true).text('中止');
            $rows.find('.ksad-row-busy').removeClass('ksad-row-busy');

            run = null;
            lockUi(false);
            updateSelection();
        }

        function advance(delay) {
            run.items[run.index].$row.removeClass('ksad-row-busy');
            run.index++;
            setProgress();

            if (run.index >= run.items.length || run.cancelled) {
                finish();
                return;
            }
            window.setTimeout(next, delay);
        }

        function onSuccess(item, data) {
            var description;

            if (run.mode === 'generate') {
                description = String(data.description || '');
                item.$row.attr('data-has-description', description !== '' ? '1' : '0');
                setTextCell(item.$row.find('.ksad-col-description'), description, '未生成', 'ksad-description-' + item.id);
                setExcerptCell(item.$row, String(data.excerpt || ''), !!data.same);
                // 設定とは別のモデルで生成したときは、そのことも残す
                addLog(
                    label(item) + ' 生成して保存しました（' + countChars(description) + ' 文字）。' + (data.notice ? ' ' + data.notice : ''),
                    data.notice ? 'warning' : 'success'
                );
            } else {
                setExcerptCell(item.$row, String(data.excerpt || ''), true);
                addLog(label(item) + (data.unchanged ? ' すでに同じ内容が登録されています。' : ' 抜粋に登録しました。'), 'success');
            }

            run.ok++;
            run.streak = 0;
            advance(run.mode === 'generate' ? cfg.generateDelay : cfg.excerptDelay);
        }

        function onFailure(item, message, info, isRetry) {
            // 混雑・通信の失敗は、1 回だけ時間をおいてやり直す
            if (info.retry && !isRetry && !run.cancelled) {
                addLog(label(item) + ' ' + message + ' 10 秒後にもう一度試します。');
                window.setTimeout(function () {
                    if (!run) {
                        return;
                    }
                    if (run.cancelled) {
                        item.$row.removeClass('ksad-row-busy');
                        finish();
                        return;
                    }
                    request(item, true);
                }, 10000);
                return;
            }

            addLog(label(item) + ' ' + message, 'error');
            run.failed++;
            run.streak = info.retry ? run.streak + 1 : 0;

            if (info.fatal) {
                run.stopReason = 'このまま続けても同じ失敗になるため、残りの処理を止めました。';
            } else if (run.streak >= 3) {
                run.stopReason = '失敗が続いたため、残りの処理を止めました。時間をおいてやり直してください。';
            }

            if (run.stopReason) {
                item.$row.removeClass('ksad-row-busy');
                run.index++;
                setProgress();
                finish();
                return;
            }

            advance(run.mode === 'generate' ? cfg.generateDelay : cfg.excerptDelay);
        }

        function request(item, isRetry) {
            var generating = run.mode === 'generate';

            $.ajax({
                url: cfg.ajaxUrl,
                type: 'POST',
                dataType: 'json',
                timeout: generating ? cfg.generateTimeout : 30000,
                data: {
                    action: generating ? 'kashiwazaki_seo_description_bulk_generate' : 'kashiwazaki_seo_description_bulk_excerpt',
                    nonce: cfg.nonce,
                    post_id: item.id
                }
            }).done(function (response) {
                var data = (response && response.data) ? response.data : {};

                if (!run) {
                    return;
                }
                if (response && response.success) {
                    onSuccess(item, data);
                    return;
                }
                onFailure(item, data.message || '失敗しました。', { fatal: !!data.fatal, retry: !!data.retry }, isRetry);
            }).fail(function (xhr, textStatus) {
                var message;
                var fatal = false;

                if (!run) {
                    return;
                }
                if (textStatus === 'timeout') {
                    message = '時間内に応答がありませんでした。';
                } else if (xhr && xhr.status === 403) {
                    message = 'ページを開いてから時間がたったため、確認に失敗しました。ページを再読み込みしてから、やり直してください。';
                    fatal = true;
                } else {
                    message = '通信に失敗しました（' + ((xhr && xhr.status) ? 'HTTP ' + xhr.status : textStatus) + '）。';
                }
                onFailure(item, message, { fatal: fatal, retry: !fatal }, isRetry);
            });
        }

        function next() {
            if (!run) {
                return;
            }
            if (run.cancelled || run.index >= run.items.length) {
                finish();
                return;
            }

            var item = run.items[run.index];
            item.$row.addClass('ksad-row-busy');
            request(item, false);
        }

        function start(mode) {
            var items = [];
            var skipped = 0;
            var message;
            var overwrite;

            if (run) {
                return;
            }

            checkboxes().filter(':checked').each(function () {
                var $row = $(this).closest('tr');
                items.push({
                    id: $row.attr('data-post-id'),
                    title: $row.attr('data-title') || '',
                    $row: $row,
                    hasDescription: $row.attr('data-has-description') === '1',
                    hasExcerpt: $row.attr('data-has-excerpt') === '1',
                    excerptSame: $row.attr('data-excerpt-same') === '1'
                });
            });

            if (!items.length) {
                return;
            }

            if (mode === 'generate') {
                overwrite = $.grep(items, function (item) {
                    return item.hasDescription;
                }).length;

                message = items.length + ' 件のディスクリプションを生成して保存します。';
                if (overwrite) {
                    message += '\nこのうち ' + overwrite + ' 件は生成済みで、新しい文章に置き換わります。';
                }
                message += '\n\n1 件ごとに OpenAI の利用料金がかかります。始めてよろしいですか？';
            } else {
                skipped = items.length;
                items = $.grep(items, function (item) {
                    return item.hasDescription;
                });
                skipped -= items.length;

                if (!items.length) {
                    window.alert('選んだ記事には、ディスクリプションがまだありません。\n先に「ディスクリプションを生成」を行ってください。');
                    return;
                }

                overwrite = $.grep(items, function (item) {
                    return item.hasExcerpt && !item.excerptSame;
                }).length;

                message = items.length + ' 件の抜粋に、ディスクリプションを登録します。';
                if (overwrite) {
                    message += '\nこのうち ' + overwrite + ' 件は、いま入っている抜粋が上書きされます。';
                }
                if (skipped) {
                    message += '\nディスクリプションが未生成の ' + skipped + ' 件は、登録せずに飛ばします。';
                }
                message += '\n\n' + (cfg.keepModified ? '記事の更新日は変わりません。' : '記事の更新日は、登録した日時になります。');
                message += '始めてよろしいですか？';
            }

            if (!window.confirm(message)) {
                return;
            }

            run = {
                mode: mode,
                items: items,
                index: 0,
                ok: 0,
                failed: 0,
                skipped: skipped,
                cancelled: false,
                streak: 0,
                stopReason: ''
            };

            lockUi(true);
            $log.empty();
            $progress.removeClass('is-warning').prop('hidden', false);
            $progressTitle.text(mode === 'generate' ? 'ディスクリプションを生成しています…' : '抜粋に登録しています…');
            $cancel.prop('disabled', false).text('中止');
            setProgress();
            next();
        }

        $generate.on('click', function () {
            start('generate');
        });

        $excerpt.on('click', function () {
            start('excerpt');
        });

        $cancel.on('click', function () {
            if (!run || run.cancelled) {
                return;
            }
            run.cancelled = true;
            $cancel.prop('disabled', true).text('中止しています…');
            addLog('中止します。処理中の 1 件が終わると止まります。');
        });

        // 処理の途中でページを離れようとしたら、確かめる
        $(window).on('beforeunload', function () {
            if (run) {
                return '処理の途中です。このページを離れると、残りの記事は処理されません。';
            }
        });

        refreshClips();
        updateSelection();
    });
})(jQuery);
