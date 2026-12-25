<?php

if (!defined('ABSPATH')) exit;

/**
 * 「一括ディスクリプション生成＆登録」タブ。
 */
class KashiwazakiSEODescription_Bulk {

    const NONCE = 'kashiwazaki_seo_bulk_nonce';

    private $models;
    private $api;
    private $kept_dates = null;

    public function __construct($models, $api) {
        $this->models = $models;
        $this->api    = $api;

        add_action('wp_ajax_kashiwazaki_seo_description_bulk_generate', array($this, 'bulk_generate_ajax'));
        add_action('wp_ajax_kashiwazaki_seo_description_bulk_excerpt', array($this, 'bulk_excerpt_ajax'));
    }

    private function keeps_modified_date() {
        return get_option('kashiwazaki_seo_description_keep_modified', '1') === '1';
    }

    public function enqueue_scripts() {
        $js = KASHIWAZAKI_SEO_DESCRIPTION_PLUGIN_DIR . 'js/bulk.js';

        wp_enqueue_script(
            'kashiwazaki-seo-bulk-description',
            KASHIWAZAKI_SEO_DESCRIPTION_PLUGIN_URL . 'js/bulk.js',
            array('jquery'),
            file_exists($js) ? filemtime($js) : KASHIWAZAKI_SEO_DESCRIPTION_VERSION,
            true
        );

        wp_localize_script('kashiwazaki-seo-bulk-description', 'kashiwazakiSeoDescriptionBulk', array(
            'ajaxUrl'         => admin_url('admin-ajax.php'),
            'nonce'           => wp_create_nonce(self::NONCE),
            'hasApiKey'       => $this->api->get_api_key() !== '',
            'keepModified'    => $this->keeps_modified_date(),
            'generateTimeout' => (KashiwazakiSEODescription_API::REQUEST_TIMEOUT + 25) * 1000,
            'generateDelay'   => 1000,
            'excerptDelay'    => 100,
        ));
    }

    /* ------------------------------------------------------------------
     * 一覧の条件
     * ------------------------------------------------------------------ */

    /**
     * 一括の対象にできる投稿タイプ（公開済みの記事がある型。メディアは除く）。
     */
    private function get_bulk_post_types() {
        $types = array();
        foreach (get_post_types(array('public' => true), 'objects') as $type) {
            if ($type->name !== 'attachment') {
                $types[$type->name] = $type->labels->name;
            }
        }
        return $types;
    }

    private function read_choice($key, $allowed, $default) {
        $value = isset($_GET[$key]) && is_string($_GET[$key]) ? sanitize_text_field(wp_unslash($_GET[$key])) : $default;
        return in_array($value, $allowed, true) ? $value : $default;
    }

    private function get_state($types) {
        $type = isset($_GET['bulk_type']) && is_string($_GET['bulk_type']) ? sanitize_key(wp_unslash($_GET['bulk_type'])) : 'all';
        if ($type !== 'all' && !isset($types[$type])) {
            $type = 'all';
        }

        $orderby = $this->read_choice(
            'orderby',
            array('date', 'title', 'ID', 'desc_status', 'excerpt_status', 'description', 'excerpt'),
            'date'
        );
        // 以前の並べ替えの指定は、いまの「あり・なし」の並べ替えに読み替える
        if ($orderby === 'description') {
            $orderby = 'desc_status';
        } elseif ($orderby === 'excerpt') {
            $orderby = 'excerpt_status';
        }

        $per_page_option = $this->read_choice('per_page', array('20', '50', '100', 'all'), '20');

        return array(
            'type'               => $type,
            'orderby'            => $orderby,
            'order'              => strtoupper($this->read_choice('order', array('ASC', 'DESC', 'asc', 'desc'), 'DESC')),
            'description_filter' => $this->read_choice('description_filter', array('', 'has', 'none'), ''),
            'excerpt_filter'     => $this->read_choice('excerpt_filter', array('', 'has', 'none'), ''),
            'per_page_option'    => $per_page_option,
            'per_page'           => $per_page_option === 'all' ? -1 : (int) $per_page_option,
            'paged'              => isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1,
        );
    }

    private function build_url($state, $overrides = array()) {
        $args = array();
        if ($state['type'] !== 'all') {
            $args['bulk_type'] = $state['type'];
        }
        if ($state['description_filter'] !== '') {
            $args['description_filter'] = $state['description_filter'];
        }
        if ($state['excerpt_filter'] !== '') {
            $args['excerpt_filter'] = $state['excerpt_filter'];
        }
        if ($state['per_page_option'] !== '20') {
            $args['per_page'] = $state['per_page_option'];
        }
        if ($state['orderby'] !== 'date' || $state['order'] !== 'DESC') {
            $args['orderby'] = $state['orderby'];
            $args['order']   = $state['order'];
        }

        return KashiwazakiSEODescription_Admin::page_url('bulk', array_merge($args, $overrides));
    }

    /**
     * 文章が入っているかを調べる SQL。一覧の表示と同じく、空白や改行だけのものは「なし」とみなす。
     */
    private function has_text_sql($column) {
        foreach (array("\r", "\n", "\t") as $blank) {
            $column = "REPLACE({$column}, '{$blank}', '')";
        }
        return "(TRIM({$column}) <> '')";
    }

    /**
     * ディスクリプション・抜粋の「あり・なし」での絞り込みと並べ替えを、SQL に足す。
     */
    public function filter_bulk_clauses($clauses, $query) {
        global $wpdb;

        $bulk = $query->get('ksad_bulk');
        if (!is_array($bulk)) {
            return $clauses;
        }

        $alias = 'ksad_description';

        $clauses['join'] .= $wpdb->prepare(
            " LEFT JOIN {$wpdb->postmeta} AS {$alias} ON ({$alias}.post_id = {$wpdb->posts}.ID AND {$alias}.meta_key = %s)",
            KashiwazakiSEODescription_API::META_KEY
        );

        $has_description = "({$alias}.meta_value IS NOT NULL AND " . $this->has_text_sql("{$alias}.meta_value") . ')';
        $has_excerpt     = $this->has_text_sql("{$wpdb->posts}.post_excerpt");

        if ($bulk['description_filter'] === 'has') {
            $clauses['where'] .= " AND {$has_description}";
        } elseif ($bulk['description_filter'] === 'none') {
            $clauses['where'] .= " AND NOT {$has_description}";
        }

        if ($bulk['excerpt_filter'] === 'has') {
            $clauses['where'] .= " AND {$has_excerpt}";
        } elseif ($bulk['excerpt_filter'] === 'none') {
            $clauses['where'] .= " AND NOT {$has_excerpt}";
        }

        $direction = $bulk['order'] === 'ASC' ? 'ASC' : 'DESC';
        if ($bulk['orderby'] === 'desc_status') {
            $clauses['orderby'] = "MAX({$has_description}) {$direction}, {$wpdb->posts}.post_date DESC, {$wpdb->posts}.ID DESC";
        } elseif ($bulk['orderby'] === 'excerpt_status') {
            $clauses['orderby'] = "{$has_excerpt} {$direction}, {$wpdb->posts}.post_date DESC, {$wpdb->posts}.ID DESC";
        }

        $clauses['groupby'] = "{$wpdb->posts}.ID";

        return $clauses;
    }

    private function run_query($state, $types) {
        // 同じ日時・同じ題の記事が並んでも、開くたびに順番が入れ替わらないように、最後は ID で順番を決める
        $primary = in_array($state['orderby'], array('date', 'title', 'ID'), true) ? $state['orderby'] : 'date';
        $orderby = array($primary => $state['order']);
        if ($primary !== 'ID') {
            $orderby['ID'] = 'DESC';
        }

        $args = array(
            'post_type'           => $state['type'] === 'all' ? array_keys($types) : $state['type'],
            'post_status'         => 'publish',
            'posts_per_page'      => $state['per_page'],
            'paged'               => $state['paged'],
            'orderby'             => $orderby,
            'ignore_sticky_posts' => true,
            'ksad_bulk'           => $state,
        );

        add_filter('posts_clauses', array($this, 'filter_bulk_clauses'), 10, 2);
        $query = new WP_Query($args);
        remove_filter('posts_clauses', array($this, 'filter_bulk_clauses'), 10);

        return $query;
    }

    /* ------------------------------------------------------------------
     * 画面
     * ------------------------------------------------------------------ */

    private function sort_header($state, $key, $label, $default_order, $class = '') {
        $is_sorted  = ($state['orderby'] === $key);
        $next_order = $is_sorted ? ($state['order'] === 'ASC' ? 'DESC' : 'ASC') : $default_order;
        $url        = $this->build_url($state, array('orderby' => $key, 'order' => $next_order));

        if ($is_sorted) {
            $classes = 'sorted ' . strtolower($state['order']);
            $aria    = ' aria-sort="' . ($state['order'] === 'ASC' ? 'ascending' : 'descending') . '"';
        } else {
            $classes = 'sortable ' . strtolower($next_order === 'ASC' ? 'DESC' : 'ASC');
            $aria    = '';
        }
        ?>
        <th scope="col" class="manage-column <?php echo esc_attr(trim($class . ' ' . $classes)); ?>"<?php echo $aria; ?>>
            <a href="<?php echo esc_url($url); ?>">
                <span><?php echo esc_html($label); ?></span>
                <span class="sorting-indicators">
                    <span class="sorting-indicator asc" aria-hidden="true"></span>
                    <span class="sorting-indicator desc" aria-hidden="true"></span>
                </span>
            </a>
        </th>
        <?php
    }

    /**
     * 長い文章のセル。3 行までを見せ、「全文を表示」で開く。
     */
    private function text_cell($text, $empty_label, $id) {
        if ($text === '') {
            echo '<span class="ksad-empty">' . esc_html($empty_label) . '</span>';
            return;
        }

        // esc_html() は、文章に書かれた「&lt;」などをそのまま通す（「<」と表示される）ので、ここでは使わない
        echo '<div class="ksad-clip" id="' . esc_attr($id) . '">' . esc_textarea($text) . '</div>';
        echo '<span class="ksad-length">' . esc_html(mb_strlen($text)) . ' 文字</span>';
        // 3 行に収まらないときだけ、画面側でこのボタンを出す
        echo ' <button type="button" class="button-link ksad-more" aria-expanded="false" aria-controls="' . esc_attr($id) . '" hidden>全文を表示</button>';
    }

    public function render() {
        $types       = $this->get_bulk_post_types();
        $state       = $this->get_state($types);
        $has_api_key = $this->api->get_api_key() !== '';
        $show_type   = ($state['type'] === 'all');
        $columns     = $show_type ? 8 : 7;

        $counts = array();
        foreach ($types as $slug => $label) {
            $count         = wp_count_posts($slug);
            $counts[$slug] = isset($count->publish) ? (int) $count->publish : 0;
        }

        $query       = $types ? $this->run_query($state, $types) : null;
        if ($query && !$query->posts && $state['paged'] > 1) {
            // 生成や絞り込みで件数が減り、開いていたページがなくなったときは、最初のページを出す
            $state['paged'] = 1;
            $query          = $this->run_query($state, $types);
        }
        $posts       = $query ? $query->posts : array();
        $total       = $query ? (int) $query->found_posts : 0;
        $total_pages = ($query && $state['per_page'] !== -1) ? max(1, (int) $query->max_num_pages) : 1;
        $paged       = min($state['paged'], $total_pages);
        ?>
        <p class="ksad-lead">公開済みの記事を選んで、ディスクリプションをまとめて生成・保存します。保存したディスクリプションは、抜粋にまとめて登録できます。抜粋をページの説明文として出力するテーマや SEO プラグインでは、登録した文章がそのままページの説明文になります。</p>

        <?php if (!$has_api_key): ?>
            <div class="notice notice-warning inline">
                <p>OpenAI の API キーが未設定のため、生成はできません。<a href="<?php echo esc_url(KashiwazakiSEODescription_Admin::page_url('settings')); ?>">「設定」タブ</a>で登録してください。</p>
            </div>
        <?php endif; ?>

        <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="ksad-filter" id="ksad-filter">
            <input type="hidden" name="page" value="<?php echo esc_attr(KashiwazakiSEODescription_Admin::PAGE_SLUG); ?>">
            <input type="hidden" name="tab" value="bulk">

            <span class="ksad-field">
                <label for="ksad-filter-type">投稿タイプ</label>
                <select name="bulk_type" id="ksad-filter-type">
                    <option value="all" <?php selected($state['type'], 'all'); ?>>すべて（<?php echo esc_html(array_sum($counts)); ?>）</option>
                    <?php foreach ($types as $slug => $label): ?>
                        <option value="<?php echo esc_attr($slug); ?>" <?php selected($state['type'], $slug); ?>><?php echo esc_html($label); ?>（<?php echo esc_html($counts[$slug]); ?>）</option>
                    <?php endforeach; ?>
                </select>
            </span>

            <span class="ksad-field">
                <label for="ksad-filter-description">ディスクリプション</label>
                <select name="description_filter" id="ksad-filter-description">
                    <option value="" <?php selected($state['description_filter'], ''); ?>>すべて</option>
                    <option value="has" <?php selected($state['description_filter'], 'has'); ?>>生成済み</option>
                    <option value="none" <?php selected($state['description_filter'], 'none'); ?>>未生成</option>
                </select>
            </span>

            <span class="ksad-field">
                <label for="ksad-filter-excerpt">抜粋</label>
                <select name="excerpt_filter" id="ksad-filter-excerpt">
                    <option value="" <?php selected($state['excerpt_filter'], ''); ?>>すべて</option>
                    <option value="has" <?php selected($state['excerpt_filter'], 'has'); ?>>あり</option>
                    <option value="none" <?php selected($state['excerpt_filter'], 'none'); ?>>なし</option>
                </select>
            </span>

            <span class="ksad-field">
                <label for="ksad-filter-per-page">表示件数</label>
                <select name="per_page" id="ksad-filter-per-page">
                    <option value="20" <?php selected($state['per_page_option'], '20'); ?>>20 件</option>
                    <option value="50" <?php selected($state['per_page_option'], '50'); ?>>50 件</option>
                    <option value="100" <?php selected($state['per_page_option'], '100'); ?>>100 件</option>
                    <option value="all" <?php selected($state['per_page_option'], 'all'); ?>>すべて</option>
                </select>
            </span>

            <?php if ($state['orderby'] !== 'date' || $state['order'] !== 'DESC'): ?>
                <input type="hidden" name="orderby" value="<?php echo esc_attr($state['orderby']); ?>">
                <input type="hidden" name="order" value="<?php echo esc_attr($state['order']); ?>">
            <?php endif; ?>

            <span class="ksad-field">
                <button type="submit" class="button">絞り込み</button>
                <?php echo KashiwazakiSEODescription_Admin::tip('ksad-tip-filter', '一覧に出るのは、公開済みの記事です。ディスクリプションや抜粋の「あり・なし」で絞り込めます。列の見出しを押すと、並べ替えができます。'); ?>
            </span>
        </form>

        <div class="ksad-bulk-actions">
            <span class="ksad-action">
                <button type="button" id="ksad-bulk-generate" class="button button-primary" disabled>ディスクリプションを生成</button>
                <?php echo KashiwazakiSEODescription_Admin::tip('ksad-tip-generate', 'チェックした記事の本文をもとに、AI がディスクリプションを作って保存します。生成済みの記事は、新しい文章に置き換わります。1 件ごとに OpenAI の利用料金がかかります。'); ?>
            </span>
            <span class="ksad-action">
                <button type="button" id="ksad-bulk-excerpt" class="button" disabled>ディスクリプションを抜粋に登録</button>
                <?php
                echo KashiwazakiSEODescription_Admin::tip(
                    'ksad-tip-excerpt',
                    'チェックした記事の抜粋に、保存済みのディスクリプションを書き込みます。すでに入っている抜粋は上書きされます。' .
                    ($this->keeps_modified_date() ? '記事の更新日は変わりません。' : '記事の更新日は、登録した日時になります。')
                );
                ?>
            </span>
            <span class="ksad-select-tools">
                <button type="button" class="button" data-ksad-select="all">すべて選択</button>
                <button type="button" class="button" data-ksad-select="none">選択を解除</button>
                <button type="button" class="button" data-ksad-select="missing">未生成を選択</button>
                <button type="button" class="button" data-ksad-select="generated">生成済みを選択</button>
                <?php echo KashiwazakiSEODescription_Admin::tip('ksad-tip-select', 'いま表示しているページの記事を、まとめて選びます。「未生成を選択」は、ディスクリプションがまだない記事だけを選びます。'); ?>
            </span>
            <span class="ksad-selected-count" id="ksad-selected-count" role="status" aria-live="polite">0 件を選択中</span>
            <span class="ksad-total">全 <?php echo esc_html(number_format_i18n($total)); ?> 件</span>
        </div>

        <div class="ksad-progress" id="ksad-progress" hidden>
            <div class="ksad-progress-head">
                <strong id="ksad-progress-title">処理中…</strong>
                <span id="ksad-progress-text">0 / 0</span>
                <button type="button" class="button" id="ksad-bulk-cancel">中止</button>
            </div>
            <div class="ksad-progress-track" id="ksad-progress-track" role="progressbar" aria-label="処理の進み具合" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                <div class="ksad-progress-bar" id="ksad-progress-bar"></div>
            </div>
            <ul class="ksad-progress-log" id="ksad-progress-log"></ul>
        </div>

        <div class="ksad-table-wrap">
        <table class="wp-list-table widefat fixed striped ksad-table">
            <thead>
                <tr>
                    <td class="manage-column column-cb check-column">
                        <label class="screen-reader-text" for="ksad-cb-all">表示中の記事をすべて選択</label>
                        <input type="checkbox" id="ksad-cb-all">
                    </td>
                    <?php $this->sort_header($state, 'ID', 'ID', 'ASC', 'ksad-col-id'); ?>
                    <?php $this->sort_header($state, 'title', 'タイトル', 'ASC', 'ksad-col-title'); ?>
                    <?php if ($show_type): ?>
                        <th scope="col" class="manage-column ksad-col-type">投稿タイプ</th>
                    <?php endif; ?>
                    <?php $this->sort_header($state, 'date', '公開日', 'DESC', 'ksad-col-date'); ?>
                    <?php $this->sort_header($state, 'desc_status', 'ディスクリプション', 'DESC', 'ksad-col-description'); ?>
                    <?php $this->sort_header($state, 'excerpt_status', '抜粋', 'DESC', 'ksad-col-excerpt'); ?>
                    <th scope="col" class="manage-column ksad-col-view">表示</th>
                </tr>
            </thead>
            <tbody id="ksad-rows">
                <?php if ($posts): ?>
                    <?php foreach ($posts as $post):
                        $post_id     = (int) $post->ID;
                        $title       = get_the_title($post);
                        $title       = $title !== '' ? $title : '（タイトルなし）';
                        $description = $this->api->get_description($post_id);
                        $excerpt     = $this->read_excerpt($post);
                        $same        = $this->is_same_excerpt($post, $description);
                        $edit_link   = get_edit_post_link($post_id, 'raw');
                        $view_link   = get_permalink($post_id);
                        ?>
                        <tr data-post-id="<?php echo esc_attr($post_id); ?>"
                            data-title="<?php echo esc_attr($title); ?>"
                            data-has-description="<?php echo $description !== '' ? '1' : '0'; ?>"
                            data-has-excerpt="<?php echo trim((string) $post->post_excerpt) !== '' ? '1' : '0'; ?>"
                            data-excerpt-same="<?php echo $same ? '1' : '0'; ?>">
                            <th scope="row" class="check-column">
                                <label class="screen-reader-text" for="ksad-cb-<?php echo esc_attr($post_id); ?>">「<?php echo esc_html($title); ?>」を選択</label>
                                <input type="checkbox" class="ksad-cb" id="ksad-cb-<?php echo esc_attr($post_id); ?>" value="<?php echo esc_attr($post_id); ?>">
                            </th>
                            <td class="ksad-col-id"><?php echo esc_html($post_id); ?></td>
                            <td class="ksad-col-title">
                                <?php if ($edit_link): ?>
                                    <a href="<?php echo esc_url($edit_link); ?>" target="_blank" rel="noopener"><?php echo esc_html($title); ?></a>
                                <?php else: ?>
                                    <?php echo esc_html($title); ?>
                                <?php endif; ?>
                            </td>
                            <?php if ($show_type): ?>
                                <td class="ksad-col-type"><?php echo esc_html(isset($types[$post->post_type]) ? $types[$post->post_type] : $post->post_type); ?></td>
                            <?php endif; ?>
                            <td class="ksad-col-date"><?php echo esc_html(get_the_date('Y/m/d', $post)); ?></td>
                            <td class="ksad-col-description"><?php $this->text_cell($description, '未生成', 'ksad-description-' . $post_id); ?></td>
                            <td class="ksad-col-excerpt">
                                <?php
                                if ($same) {
                                    echo '<span class="ksad-same">ディスクリプションと同じ</span>';
                                } else {
                                    $this->text_cell($excerpt, 'なし', 'ksad-excerpt-' . $post_id);
                                }
                                ?>
                            </td>
                            <td class="ksad-col-view">
                                <?php if ($view_link): ?>
                                    <a href="<?php echo esc_url($view_link); ?>" target="_blank" rel="noopener" aria-label="「<?php echo esc_attr($title); ?>」のページを表示"><span class="dashicons dashicons-external" aria-hidden="true"></span></a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr class="no-items">
                        <td colspan="<?php echo esc_attr($columns); ?>">条件に合う記事がありません。</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
        </div>

        <?php if ($total_pages > 1): ?>
            <div class="tablenav bottom">
                <div class="tablenav-pages">
                    <span class="displaying-num"><?php echo esc_html(number_format_i18n($total)); ?> 件</span>
                    <span class="pagination-links">
                        <?php if ($paged > 1): ?>
                            <a class="first-page button" href="<?php echo esc_url($this->build_url($state, array('paged' => 1))); ?>"><span class="screen-reader-text">最初のページ</span><span aria-hidden="true">«</span></a>
                            <a class="prev-page button" href="<?php echo esc_url($this->build_url($state, array('paged' => $paged - 1))); ?>"><span class="screen-reader-text">前のページ</span><span aria-hidden="true">‹</span></a>
                        <?php else: ?>
                            <span class="tablenav-pages-navspan button disabled" aria-hidden="true">«</span>
                            <span class="tablenav-pages-navspan button disabled" aria-hidden="true">‹</span>
                        <?php endif; ?>
                        <span class="paging-input">
                            <span class="tablenav-paging-text"><?php echo esc_html($paged); ?> / <span class="total-pages"><?php echo esc_html($total_pages); ?></span></span>
                        </span>
                        <?php if ($paged < $total_pages): ?>
                            <a class="next-page button" href="<?php echo esc_url($this->build_url($state, array('paged' => $paged + 1))); ?>"><span class="screen-reader-text">次のページ</span><span aria-hidden="true">›</span></a>
                            <a class="last-page button" href="<?php echo esc_url($this->build_url($state, array('paged' => $total_pages))); ?>"><span class="screen-reader-text">最後のページ</span><span aria-hidden="true">»</span></a>
                        <?php else: ?>
                            <span class="tablenav-pages-navspan button disabled" aria-hidden="true">›</span>
                            <span class="tablenav-pages-navspan button disabled" aria-hidden="true">»</span>
                        <?php endif; ?>
                    </span>
                </div>
            </div>
        <?php endif; ?>
        <?php
    }

    /* ------------------------------------------------------------------
     * Ajax
     * ------------------------------------------------------------------ */

    /**
     * 送信元・権限・対象の記事を確かめる。だめなら、ここでエラーを返して終わる。
     */
    private function get_requested_post() {
        check_ajax_referer(self::NONCE, 'nonce');

        if (!current_user_can('manage_options')) {
            $this->api->send_error(new WP_Error('forbidden', 'この操作をする権限がありません。', array('fatal' => true)));
        }

        $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
        $post    = $post_id ? get_post($post_id) : null;

        if (!$post) {
            $this->api->send_error(new WP_Error('not_found', '記事が見つかりません。'));
        }

        if (!current_user_can('edit_post', $post_id)) {
            $this->api->send_error(new WP_Error('forbidden', 'この記事を編集する権限がありません。'));
        }

        return $post;
    }

    public function bulk_generate_ajax() {
        $post   = $this->get_requested_post();
        $result = $this->api->generate_for_post($post);

        if (is_wp_error($result)) {
            $this->api->send_error($result);
        }

        $description = $this->api->save_generated($post->ID, $result['description']);

        wp_send_json_success(array(
            'description' => $description,
            'excerpt'     => $this->read_excerpt($post),
            'same'        => $this->is_same_excerpt($post, $description),
            'model'       => $result['model'],
            'notice'      => $result['notice'],
        ));
    }

    /**
     * ディスクリプションを、抜粋に入れる形にする。
     *
     * 抜粋は HTML としてページに出る。タグや文字参照として読まれる記号を置き換えて、
     * ページでも書いたとおりの文字で表示されるようにする。
     */
    private function to_excerpt($description) {
        global $wpdb;

        $excerpt = preg_replace(
            array('/&(?=#?[0-9A-Za-z]+;)/', '/<(?!\s)([^<>]*)>/', '/<(?!\s)/'),
            array('&amp;', '&lt;$1&gt;', '&lt;'),
            $description
        );

        return $this->api->encode_for_column($excerpt, $wpdb->posts, 'post_excerpt');
    }

    /**
     * 抜粋を、画面で読む形にする（to_excerpt の逆。「&lt;」を「<」に戻す）。
     */
    private function read_excerpt($post) {
        $excerpt = html_entity_decode((string) $post->post_excerpt, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(str_replace(array("\r\n", "\r"), "\n", $excerpt));
    }

    /**
     * 抜粋の内容が、ディスクリプションと同じかどうか。
     */
    private function is_same_excerpt($post, $description) {
        // 本物のタグが入っている抜粋は、文字の並びが同じでも、ページでの見え方が違う
        return $description !== ''
            && $this->read_excerpt($post) === $description
            && !preg_match('/<[A-Za-z\/!?]/', (string) $post->post_excerpt);
    }

    public function keep_modified_date($data, $postarr) {
        if (is_array($this->kept_dates) && isset($postarr['ID']) && (int) $postarr['ID'] === $this->kept_dates['ID']) {
            $data['post_modified']     = $this->kept_dates['post_modified'];
            $data['post_modified_gmt'] = $this->kept_dates['post_modified_gmt'];
        }
        return $data;
    }

    public function bulk_excerpt_ajax() {
        $post        = $this->get_requested_post();
        $description = $this->api->get_description($post->ID);

        if ($description === '') {
            $this->api->send_error(new WP_Error('no_description', 'ディスクリプションが未生成のため、登録できません。'));
        }

        if ($this->is_same_excerpt($post, $description)) {
            wp_send_json_success(array(
                'excerpt'   => $description,
                'unchanged' => true,
            ));
        }

        $keep = $this->keeps_modified_date();
        if ($keep) {
            $this->kept_dates = array(
                'ID'                => (int) $post->ID,
                'post_modified'     => $post->post_modified,
                'post_modified_gmt' => $post->post_modified_gmt,
            );
            add_filter('wp_insert_post_data', array($this, 'keep_modified_date'), 99, 2);
        }

        $result = wp_update_post(wp_slash(array(
            'ID'           => $post->ID,
            'post_excerpt' => $this->to_excerpt($description),
        )), true);

        if ($keep) {
            remove_filter('wp_insert_post_data', array($this, 'keep_modified_date'), 99);
            $this->kept_dates = null;
        }

        if (is_wp_error($result) || !$result) {
            $detail = is_wp_error($result) ? '（' . $this->api->plain_text($result->get_error_message()) . '）' : '';
            $this->api->send_error(new WP_Error('update_failed', '抜粋を更新できませんでした' . $detail . '。'));
        }

        wp_send_json_success(array(
            'excerpt'   => $description,
            'unchanged' => false,
        ));
    }
}
