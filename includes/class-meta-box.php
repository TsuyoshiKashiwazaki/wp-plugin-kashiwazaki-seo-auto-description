<?php

if (!defined('ABSPATH')) exit;

/**
 * 編集画面のパネル（生成・手直し・コピー）。
 */
class KashiwazakiSEODescription_MetaBox {

    const SAVE_NONCE_ACTION = 'kashiwazaki_seo_description_save';
    const SAVE_NONCE_FIELD  = 'kashiwazaki_seo_description_save_nonce';

    private $api;

    public function __construct($api) {
        $this->api = $api;
        add_action('add_meta_boxes', array($this, 'add_meta_box'));
        add_action('save_post', array($this, 'save_meta_box_data'));
        // メディアの保存では save_post が動かないので、こちらでも受ける
        add_action('edit_attachment', array($this, 'save_meta_box_data'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));
    }

    public function add_meta_box() {
        foreach ($this->api->get_enabled_post_types() as $post_type) {
            add_meta_box(
                'kashiwazaki_seo_description',
                'Kashiwazaki SEO Auto Description',
                array($this, 'meta_box_html'),
                $post_type,
                'side',
                'high'
            );
        }
    }

    public function meta_box_html($post) {
        wp_nonce_field(self::SAVE_NONCE_ACTION, self::SAVE_NONCE_FIELD);

        $description  = $this->api->get_description($post->ID);
        $length       = $this->api->get_length();
        $has_api_key  = $this->api->get_api_key() !== '';
        $can_manage   = current_user_can('manage_options');
        $settings_url = admin_url('admin.php?page=kashiwazaki-seo-description');
        $is_media     = $post->post_type === 'attachment';
        $placeholder  = $is_media
            ? '「ディスクリプションを生成」を押すと、タイトルや代替テキストをもとに AI が文章を作ります。'
            : '「ディスクリプションを生成」を押すと、本文をもとに AI が文章を作ります。';
        $hint         = $is_media
            ? '文章はこのメディアに保存されます。「コピー」して、説明やキャプションの欄などに貼り付けて使えます。'
            : '文章はこの記事に保存されます。ページの説明文として使うには、「コピー」して抜粋の欄などに貼り付けます。';
        ?>
        <div class="ksad-box" id="ksad-box" data-post-id="<?php echo esc_attr($post->ID); ?>">
            <?php if (!$has_api_key): ?>
                <p class="ksad-notice">
                    OpenAI の API キーが未設定のため、生成できません。
                    <?php if ($can_manage): ?>
                        <a href="<?php echo esc_url($settings_url); ?>">設定画面を開く</a>
                    <?php else: ?>
                        サイトの管理者に設定を依頼してください。
                    <?php endif; ?>
                </p>
            <?php endif; ?>

            <label class="ksad-label" for="ksad-text">ディスクリプション</label>
            <textarea id="ksad-text" class="ksad-text" name="kashiwazaki_seo_description" rows="6" placeholder="<?php echo esc_attr($placeholder); ?>"><?php echo esc_textarea($description); ?></textarea>

            <p class="ksad-count">
                <span id="ksad-count"><?php echo esc_html(mb_strlen($description)); ?></span> 文字
                <span class="ksad-count-target">（生成の上限 <?php echo esc_html($length); ?> 文字<?php if ($can_manage): ?>・<a href="<?php echo esc_url($settings_url); ?>">変更</a><?php endif; ?>）</span>
            </p>

            <p class="ksad-actions">
                <button type="button" id="ksad-generate" class="button button-primary" <?php disabled(!$has_api_key); ?>>ディスクリプションを生成</button>
                <button type="button" id="ksad-copy" class="button" <?php disabled($description === ''); ?>>コピー</button>
            </p>

            <p class="ksad-hint"><?php echo esc_html($hint); ?></p>

            <p class="ksad-status" id="ksad-status" role="status" aria-live="polite"></p>

            <details class="ksad-log">
                <summary>動作ログ</summary>
                <div class="ksad-log-body" id="ksad-log-body"></div>
                <button type="button" class="button-link" id="ksad-log-copy">ログをコピー</button>
            </details>
        </div>
        <?php
    }

    public function save_meta_box_data($post_id) {
        if (!isset($_POST[self::SAVE_NONCE_FIELD]) ||
            !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::SAVE_NONCE_FIELD])), self::SAVE_NONCE_ACTION)) {
            return;
        }

        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }

        // 画面で開いている投稿だけを保存する（同じ保存の中で作られる別の投稿には書かない）
        if (isset($_POST['post_ID']) && absint($_POST['post_ID']) !== (int) $post_id) {
            return;
        }

        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        if (isset($_POST['kashiwazaki_seo_description'])) {
            $this->api->save_description($post_id, wp_unslash($_POST['kashiwazaki_seo_description']));
        }
    }

    public function enqueue_admin_scripts($hook) {
        if (!in_array($hook, array('post.php', 'post-new.php'), true)) {
            return;
        }

        $screen = get_current_screen();
        if (!$screen || !in_array($screen->post_type, $this->api->get_enabled_post_types(), true)) {
            return;
        }

        $css = KASHIWAZAKI_SEO_DESCRIPTION_PLUGIN_DIR . 'css/admin.css';
        $js  = KASHIWAZAKI_SEO_DESCRIPTION_PLUGIN_DIR . 'js/admin.js';

        wp_enqueue_style(
            'kashiwazaki-seo-description-admin',
            KASHIWAZAKI_SEO_DESCRIPTION_PLUGIN_URL . 'css/admin.css',
            array(),
            file_exists($css) ? filemtime($css) : KASHIWAZAKI_SEO_DESCRIPTION_VERSION
        );

        wp_enqueue_script(
            'kashiwazaki-seo-description',
            KASHIWAZAKI_SEO_DESCRIPTION_PLUGIN_URL . 'js/admin.js',
            array('jquery'),
            file_exists($js) ? filemtime($js) : KASHIWAZAKI_SEO_DESCRIPTION_VERSION,
            true
        );

        wp_localize_script('kashiwazaki-seo-description', 'kashiwazakiSeoDescription', array(
            'ajaxUrl'     => admin_url('admin-ajax.php'),
            'nonce'       => wp_create_nonce(KashiwazakiSEODescription_API::AJAX_NONCE),
            'timeout'     => (KashiwazakiSEODescription_API::REQUEST_TIMEOUT + 25) * 1000,
            'settingsUrl' => current_user_can('manage_options') ? admin_url('admin.php?page=kashiwazaki-seo-description') : '',
        ));
    }
}
