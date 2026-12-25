<?php

if (!defined('ABSPATH')) exit;

/**
 * 管理画面（左メニュー 1 項目・タブ切り替え）と、設定の保存。
 */
class KashiwazakiSEODescription_Admin {

    const PAGE_SLUG        = 'kashiwazaki-seo-description';
    const LEGACY_BULK_SLUG = 'kashiwazaki-seo-bulk-description';
    const SAVE_ACTION      = 'kashiwazaki_seo_description_save_settings';
    const RESUME_ACTION    = 'kashiwazaki_seo_description_resume_models';

    private $models;
    private $api;
    private $bulk;
    private $hook_suffix = '';

    public function __construct($models, $api, $bulk) {
        $this->models = $models;
        $this->api    = $api;
        $this->bulk   = $bulk;

        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_post_' . self::SAVE_ACTION, array($this, 'save_settings'));
        add_action('admin_post_' . self::RESUME_ACTION, array($this, 'resume_models'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_scripts'));
        add_filter('removable_query_args', array($this, 'removable_query_args'));
    }

    /**
     * 保存後の案内に使う引数を、表示したあとアドレスバーから外す（再読み込みで同じ案内を出さない）。
     */
    public function removable_query_args($args) {
        $args[] = 'ksad-notice';
        return $args;
    }

    /**
     * 管理画面の URL。値は、あらかじめ確かめた英数字だけを渡すこと。
     */
    public static function page_url($tab = 'settings', $args = array()) {
        $query = array('page' => self::PAGE_SLUG);
        if ($tab !== 'settings') {
            $query['tab'] = $tab;
        }
        return add_query_arg(array_merge($query, $args), admin_url('admin.php'));
    }

    /**
     * 項目の横に付ける「？」の説明。
     */
    public static function tip($id, $text) {
        return '<span class="ksad-tip">' .
               '<button type="button" class="ksad-tip-button" aria-describedby="' . esc_attr($id) . '" aria-label="説明を表示">?</button>' .
               '<span role="tooltip" id="' . esc_attr($id) . '" class="ksad-tip-text">' . esc_html($text) . '</span>' .
               '</span>';
    }

    private function get_tabs() {
        return array(
            'settings' => '設定',
            'bulk'     => '一括ディスクリプション生成＆登録',
        );
    }

    private function get_current_tab() {
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'settings';
        return array_key_exists($tab, $this->get_tabs()) ? $tab : 'settings';
    }

    public function add_admin_menu() {
        // 以前の「一括生成」の住所で開かれたら、いまのタブへ案内する
        if (isset($_GET['page']) && self::LEGACY_BULK_SLUG === $_GET['page']) {
            $args = array();
            foreach (array('bulk_type', 'description_filter', 'excerpt_filter', 'per_page', 'orderby', 'order', 'paged') as $key) {
                if (isset($_GET[$key]) && is_string($_GET[$key])) {
                    $args[$key] = rawurlencode(sanitize_text_field(wp_unslash($_GET[$key])));
                }
            }
            wp_safe_redirect(self::page_url('bulk', $args));
            exit;
        }

        $this->hook_suffix = add_menu_page(
            'Kashiwazaki SEO Auto Description',
            'Kashiwazaki SEO Auto Description',
            'manage_options',
            self::PAGE_SLUG,
            array($this, 'render_page'),
            'dashicons-admin-generic',
            81
        );
    }

    public function enqueue_scripts($hook) {
        if ($this->hook_suffix === '' || $hook !== $this->hook_suffix) {
            return;
        }

        $css = KASHIWAZAKI_SEO_DESCRIPTION_PLUGIN_DIR . 'css/admin.css';
        wp_enqueue_style(
            'kashiwazaki-seo-description-admin',
            KASHIWAZAKI_SEO_DESCRIPTION_PLUGIN_URL . 'css/admin.css',
            array(),
            file_exists($css) ? filemtime($css) : KASHIWAZAKI_SEO_DESCRIPTION_VERSION
        );

        $tips = KASHIWAZAKI_SEO_DESCRIPTION_PLUGIN_DIR . 'js/tips.js';
        wp_enqueue_script(
            'kashiwazaki-seo-description-tips',
            KASHIWAZAKI_SEO_DESCRIPTION_PLUGIN_URL . 'js/tips.js',
            array(),
            file_exists($tips) ? filemtime($tips) : KASHIWAZAKI_SEO_DESCRIPTION_VERSION,
            true
        );

        if ($this->get_current_tab() === 'bulk') {
            $this->bulk->enqueue_scripts();
            return;
        }

        $js = KASHIWAZAKI_SEO_DESCRIPTION_PLUGIN_DIR . 'js/settings.js';
        wp_enqueue_script(
            'kashiwazaki-seo-description-settings',
            KASHIWAZAKI_SEO_DESCRIPTION_PLUGIN_URL . 'js/settings.js',
            array('jquery'),
            file_exists($js) ? filemtime($js) : KASHIWAZAKI_SEO_DESCRIPTION_VERSION,
            true
        );
        wp_localize_script('kashiwazaki-seo-description-settings', 'kashiwazakiSeoDescriptionSettings', array(
            'ajaxUrl'     => admin_url('admin-ajax.php'),
            'nonce'       => wp_create_nonce(KashiwazakiSEODescription_API::SETTINGS_NONCE),
            'customValue' => KashiwazakiSEODescription_Models::CUSTOM_VALUE,
        ));
    }

    /* ------------------------------------------------------------------
     * 設定の保存
     * ------------------------------------------------------------------ */

    public function save_settings() {
        if (!current_user_can('manage_options')) {
            wp_die('この操作をする権限がありません。', '', array('response' => 403));
        }
        check_admin_referer(self::SAVE_ACTION);

        $notice = 'saved';

        $api_key = isset($_POST['openai_api_key']) ? trim(sanitize_text_field(wp_unslash($_POST['openai_api_key']))) : '';
        update_option('kashiwazaki_seo_description_api_provider', 'openai');
        update_option('kashiwazaki_seo_description_openai_api_key', $api_key);

        $choice = isset($_POST['model']) ? sanitize_text_field(wp_unslash($_POST['model'])) : '';
        $custom = ($choice === KashiwazakiSEODescription_Models::CUSTOM_VALUE);
        if ($custom) {
            $choice = isset($_POST['custom_model']) ? sanitize_text_field(wp_unslash($_POST['custom_model'])) : '';
        }
        $model = $this->models->sanitize_model_id($choice);
        if ($model === '' || $this->models->is_retired($model)) {
            $model = $this->models->get_default_model();
            if ($custom) {
                $notice = 'model-reset';
            }
        }
        update_option('kashiwazaki_seo_description_model', $model);

        $length = isset($_POST['description_length']) ? absint($_POST['description_length']) : 150;
        if (!in_array($length, $this->api->get_length_options(), true)) {
            $length = 150;
        }
        update_option('kashiwazaki_seo_description_length', $length);

        $posted = array();
        if (isset($_POST['enabled_post_types']) && is_array($_POST['enabled_post_types'])) {
            $posted = array_map('sanitize_key', wp_unslash($_POST['enabled_post_types']));
        }
        $selectable = array_keys($this->api->get_selectable_post_types());
        update_option('kashiwazaki_seo_description_enabled_post_types', array_values(array_intersect($selectable, $posted)));

        update_option('kashiwazaki_seo_description_keep_modified', empty($_POST['keep_modified']) ? '0' : '1');
        update_option('kashiwazaki_seo_description_delete_data', empty($_POST['delete_data']) ? '0' : '1');

        // API キーやモデルを変えたあとは、見合わせていたモデルももう一度試す
        $this->models->resume_all_models();

        wp_safe_redirect(self::page_url('settings', array('ksad-notice' => $notice)));
        exit;
    }

    /**
     * 「今すぐ戻す」: 使用を見合わせているモデルを、次の生成からもう一度試す。
     */
    public function resume_models() {
        if (!current_user_can('manage_options')) {
            wp_die('この操作をする権限がありません。', '', array('response' => 403));
        }
        check_admin_referer(self::RESUME_ACTION);

        $this->models->resume_all_models();

        $tab = (isset($_POST['tab']) && 'bulk' === $_POST['tab']) ? 'bulk' : 'settings';
        wp_safe_redirect(self::page_url($tab, array('ksad-notice' => 'resumed')));
        exit;
    }

    /* ------------------------------------------------------------------
     * 画面
     * ------------------------------------------------------------------ */

    public function render_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $current = $this->get_current_tab();
        ?>
        <div class="wrap ksad-wrap">
            <h1>Kashiwazaki SEO Auto Description</h1>
            <hr class="wp-header-end">

            <nav class="nav-tab-wrapper" aria-label="Kashiwazaki SEO Auto Description の画面">
                <?php foreach ($this->get_tabs() as $tab => $label): ?>
                    <a href="<?php echo esc_url(self::page_url($tab)); ?>"
                       class="nav-tab<?php echo $tab === $current ? ' nav-tab-active' : ''; ?>"
                       <?php echo $tab === $current ? 'aria-current="page"' : ''; ?>><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </nav>

            <?php
            $this->render_paused_models($current);

            if ($current === 'bulk') {
                $this->bulk->render();
            } else {
                $this->render_settings();
            }
            ?>
        </div>
        <?php
    }

    /**
     * 使用を見合わせているモデルがあるときの案内と、「今すぐ戻す」。
     */
    private function render_paused_models($tab) {
        $notice = isset($_GET['ksad-notice']) ? sanitize_key(wp_unslash($_GET['ksad-notice'])) : '';
        if ($notice === 'resumed') {
            echo '<div class="notice notice-success is-dismissible"><p>見合わせをやめました。次の生成から、設定のモデルをもう一度試します。</p></div>';
        }

        $paused = $this->models->get_paused_models();
        if (!$paused) {
            return;
        }

        $now   = time();
        $items = array();
        foreach ($paused as $model_id => $until) {
            $items[] = sprintf('%1$s（あと約 %2$d 分）', $model_id, max(1, (int) ceil(($until - $now) / 60)));
        }
        ?>
        <div class="notice notice-warning inline ksad-paused">
            <p>
                OpenAI から「使えない」と返されたため、次のモデルの使用を見合わせています:
                <strong><?php echo esc_html(implode('、', $items)); ?></strong>。
                その間は、一覧のほかのモデルで生成します。時間がたつと、自動でもう一度試します。
            </p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::RESUME_ACTION); ?>">
                <input type="hidden" name="tab" value="<?php echo esc_attr($tab); ?>">
                <?php wp_nonce_field(self::RESUME_ACTION); ?>
                <button type="submit" class="button">今すぐ戻す</button>
            </form>
        </div>
        <?php
    }

    private function render_notices($saved_model) {
        $notice = isset($_GET['ksad-notice']) ? sanitize_key(wp_unslash($_GET['ksad-notice'])) : '';

        if ($notice === 'saved' || $notice === 'model-reset') {
            echo '<div class="notice notice-success is-dismissible"><p>設定を保存しました。</p></div>';
        }
        if ($notice === 'model-reset') {
            echo '<div class="notice notice-warning is-dismissible"><p>入力したモデル ID は使えないため、AI モデルを「' .
                 esc_html($this->models->get_model_label($this->models->get_default_model())) .
                 '」にしました。</p></div>';
        }

        if ($saved_model !== '' && $this->models->is_retired($saved_model)) {
            echo '<div class="notice notice-info"><p>以前選んでいたモデル（' . esc_html($saved_model) .
                 '）は OpenAI での提供が終わるため、いまは「' .
                 esc_html($this->models->get_model_label($this->models->get_default_model())) .
                 '」で生成します。「設定を保存」を押すと、この案内は消えます。</p></div>';
        }
    }

    private function render_settings() {
        $saved_model    = trim((string) get_option('kashiwazaki_seo_description_model', ''));
        $current_model  = $this->models->resolve_model($saved_model);
        $is_custom      = !$this->models->is_listed($current_model);
        $api_key        = $this->api->get_api_key();
        $length         = $this->api->get_length();
        $post_types     = $this->api->get_selectable_post_types();
        $enabled_types  = $this->api->get_enabled_post_types();
        $keep_modified  = get_option('kashiwazaki_seo_description_keep_modified', '1') === '1';
        $delete_data    = get_option('kashiwazaki_seo_description_delete_data', '0') === '1';
        $custom_value   = KashiwazakiSEODescription_Models::CUSTOM_VALUE;

        $this->render_notices($saved_model);
        ?>
        <p class="ksad-lead ksad-lead-settings">記事の本文をもとに、AI がディスクリプション（ページの説明文）を作って、記事ごとに保存します。保存した文章は、「一括ディスクリプション生成＆登録」タブで抜粋に登録するか、編集画面でコピーして使います（このプラグイン自体は、ページに説明文を出力しません）。</p>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="ksad-settings" id="ksad-settings-form">
            <input type="hidden" name="action" value="<?php echo esc_attr(self::SAVE_ACTION); ?>">
            <?php wp_nonce_field(self::SAVE_ACTION); ?>

            <div class="ksad-panel">
                <h2>OpenAI との接続</h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row">
                            <label for="ksad-api-key">OpenAI API キー</label>
                            <?php echo self::tip('ksad-tip-api-key', 'OpenAI の管理画面で発行した API キーを入力します。文章を生成するたびに、OpenAI の利用料金がかかります。'); ?>
                        </th>
                        <td>
                            <div class="ksad-inline">
                                <input type="password" id="ksad-api-key" name="openai_api_key" value="<?php echo esc_attr($api_key); ?>" class="regular-text" autocomplete="new-password" spellcheck="false">
                                <button type="button" class="button" id="ksad-toggle-key" aria-pressed="false">表示</button>
                                <button type="button" class="button" id="ksad-test-key">接続テスト</button>
                            </div>
                            <p class="ksad-test-result" id="ksad-test-result" role="status" aria-live="polite"></p>
                            <p class="description">API キーは <a href="https://platform.openai.com/api-keys" target="_blank" rel="noopener noreferrer">OpenAI の管理画面</a>で発行できます。</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">
                            <label for="ksad-model">AI モデル</label>
                            <?php echo self::tip('ksad-tip-model', '文章を作る AI の種類です。迷ったら、いちばん上のモデルのままで使えます。一覧にないモデルを使うときは「その他」を選び、モデル ID を入力します。選んだモデルが OpenAI で使えないときは、一覧のほかのモデルで自動で生成を続けます。'); ?>
                        </th>
                        <td>
                            <select id="ksad-model" name="model">
                                <?php foreach ($this->models->get_models() as $model_id => $model): ?>
                                    <option value="<?php echo esc_attr($model_id); ?>" <?php selected(!$is_custom && $current_model === $model_id); ?>><?php echo esc_html($model['label']); ?></option>
                                <?php endforeach; ?>
                                <option value="<?php echo esc_attr($custom_value); ?>" <?php selected($is_custom); ?>>その他（モデル ID を入力）</option>
                            </select>
                            <div class="ksad-custom-model" id="ksad-custom-model-row" <?php echo $is_custom ? '' : 'hidden'; ?>>
                                <label for="ksad-custom-model">モデル ID</label>
                                <input type="text" id="ksad-custom-model" name="custom_model" value="<?php echo esc_attr($is_custom ? $current_model : ''); ?>" class="regular-text" placeholder="例: gpt-6.3-astra" spellcheck="false" pattern="\s*[A-Za-z0-9][A-Za-z0-9._:\/\-]{0,99}\s*" title="<?php echo esc_attr(KashiwazakiSEODescription_Models::ID_HINT); ?>" aria-describedby="ksad-custom-model-hint">
                                <p class="description" id="ksad-custom-model-hint"><?php echo esc_html(KashiwazakiSEODescription_Models::ID_HINT); ?></p>
                            </div>
                        </td>
                    </tr>
                </table>
            </div>

            <div class="ksad-panel">
                <h2>生成するディスクリプション</h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row">
                            <label for="ksad-length">文字数</label>
                            <?php echo self::tip('ksad-tip-length', '生成する文章の長さです。AI は、この文字数を超えない範囲で、近い長さの文章を作ります。本文が短い記事では、これより短くなります。'); ?>
                        </th>
                        <td>
                            <select id="ksad-length" name="description_length">
                                <?php foreach ($this->api->get_length_options() as $option): ?>
                                    <option value="<?php echo esc_attr($option); ?>" <?php selected($length, $option); ?>><?php echo esc_html($option); ?> 文字</option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">
                            <span id="ksad-types-label">編集画面に表示する投稿タイプ</span>
                            <?php echo self::tip('ksad-tip-types', 'チェックした投稿タイプの編集画面に、ディスクリプションを生成するパネルを表示します。一括生成は、ここでの選択にかかわらず、公開済みの記事すべてが対象です。'); ?>
                        </th>
                        <td>
                            <fieldset class="ksad-types" aria-labelledby="ksad-types-label">
                                <p class="ksad-types-tools">
                                    <button type="button" class="button button-small" id="ksad-types-all">すべて選択</button>
                                    <button type="button" class="button button-small" id="ksad-types-none">すべて解除</button>
                                    <button type="button" class="button button-small" id="ksad-types-basic">基本のみ</button>
                                </p>
                                <div class="ksad-types-grid">
                                    <?php foreach ($post_types as $post_type => $label): ?>
                                        <label title="<?php echo esc_attr($post_type); ?>">
                                            <input type="checkbox" name="enabled_post_types[]" value="<?php echo esc_attr($post_type); ?>" <?php checked(in_array($post_type, $enabled_types, true)); ?>>
                                            <?php echo esc_html($label); ?>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </fieldset>
                        </td>
                    </tr>
                </table>
            </div>

            <div class="ksad-panel">
                <h2>抜粋への登録とデータの扱い</h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row">
                            <span id="ksad-keep-label">記事の更新日</span>
                            <?php echo self::tip('ksad-tip-keep', '一括画面の「抜粋に登録」で抜粋を書き換えたときの、記事の更新日の扱いです。チェックを外すと、更新日は登録した日時になります。'); ?>
                        </th>
                        <td>
                            <label>
                                <input type="checkbox" name="keep_modified" value="1" <?php checked($keep_modified); ?> aria-describedby="ksad-tip-keep">
                                抜粋に登録しても、記事の更新日を変えない
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">
                            <span id="ksad-delete-label">プラグイン削除時のデータ</span>
                            <?php echo self::tip('ksad-tip-delete', 'プラグインを削除すると、この画面の設定は消えます。記事ごとに保存したディスクリプションは、チェックを入れたときだけ一緒に消えます。'); ?>
                        </th>
                        <td>
                            <label>
                                <input type="checkbox" name="delete_data" value="1" <?php checked($delete_data); ?> aria-describedby="ksad-tip-delete">
                                記事ごとに保存したディスクリプションも削除する
                            </label>
                        </td>
                    </tr>
                </table>
            </div>

            <?php submit_button('設定を保存'); ?>
        </form>
        <?php
    }
}
