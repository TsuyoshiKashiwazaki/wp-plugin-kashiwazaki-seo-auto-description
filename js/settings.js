/**
 * 「設定」タブ: API キーの表示切り替え・接続テスト・モデル ID の入力欄・投稿タイプの一括選択。
 */
(function ($) {
    'use strict';

    $(function () {
        var cfg = window.kashiwazakiSeoDescriptionSettings;
        var $form = $('#ksad-settings-form');

        if (!cfg || !$form.length) {
            return;
        }

        var $key = $('#ksad-api-key');
        var $toggle = $('#ksad-toggle-key');
        var $test = $('#ksad-test-key');
        var $result = $('#ksad-test-result');
        var $model = $('#ksad-model');
        var $customRow = $('#ksad-custom-model-row');
        var $custom = $('#ksad-custom-model');
        var $types = $form.find('input[name="enabled_post_types[]"]');

        /* ---------- API キーの表示切り替え ---------- */

        $toggle.on('click', function () {
            var show = $key.attr('type') === 'password';

            $key.attr('type', show ? 'text' : 'password');
            $toggle.text(show ? '隠す' : '表示').attr('aria-pressed', show ? 'true' : 'false');
        });

        /* ---------- モデル ---------- */

        function isCustom() {
            return $model.val() === cfg.customValue;
        }

        function syncCustomModel() {
            $customRow.prop('hidden', !isCustom());
            // 隠れている欄は、入力の確認にも送信にも加えない
            $custom.prop('required', isCustom()).prop('disabled', !isCustom());
        }

        function currentModel() {
            return isCustom() ? $.trim($custom.val()) : $model.val();
        }

        $model.on('change', function () {
            syncCustomModel();
            if (isCustom()) {
                $custom.trigger('focus');
            }
        });
        syncCustomModel();

        /* ---------- 接続テスト ---------- */

        function showResult(type, message, warning) {
            $result.removeClass('is-success is-error is-busy').empty();

            if (type) {
                $result.addClass('is-' + type);
            }
            if (type === 'busy') {
                $('<span class="spinner is-active ksad-spinner"></span>').appendTo($result);
            }
            $('<span></span>').text(message).appendTo($result);

            if (warning) {
                $('<span class="ksad-warning"></span>').text(warning).appendTo($result);
            }
        }

        $test.on('click', function () {
            $test.prop('disabled', true);
            showResult('busy', 'OpenAI に接続して確かめています…');

            $.ajax({
                url: cfg.ajaxUrl,
                type: 'POST',
                dataType: 'json',
                timeout: 30000,
                data: {
                    action: 'kashiwazaki_seo_description_test_key',
                    nonce: cfg.nonce,
                    api_key: $key.val(),
                    model: currentModel()
                }
            }).done(function (response) {
                var data = (response && response.data) ? response.data : {};

                if (response && response.success) {
                    showResult('success', data.message || '接続できました。', data.warning || '');
                } else {
                    showResult('error', data.message || '接続を確かめられませんでした。');
                }
            }).fail(function (xhr, textStatus) {
                if (textStatus === 'timeout') {
                    showResult('error', '時間内に応答がありませんでした。少し待ってから、もう一度お試しください。');
                } else if (xhr && xhr.status === 403) {
                    showResult('error', 'ページを開いてから時間がたったため、確認に失敗しました。ページを再読み込みしてから、もう一度お試しください。');
                } else {
                    showResult('error', '通信に失敗しました（' + ((xhr && xhr.status) ? 'HTTP ' + xhr.status : textStatus) + '）。');
                }
            }).always(function () {
                $test.prop('disabled', false);
            });
        });

        /* ---------- 投稿タイプの一括選択 ---------- */

        $('#ksad-types-all').on('click', function () {
            $types.prop('checked', true);
        });

        $('#ksad-types-none').on('click', function () {
            $types.prop('checked', false);
        });

        $('#ksad-types-basic').on('click', function () {
            $types.each(function () {
                this.checked = $.inArray(this.value, ['post', 'page', 'attachment']) !== -1;
            });
        });
    });
})(jQuery);
