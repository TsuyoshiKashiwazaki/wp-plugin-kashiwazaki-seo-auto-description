<?php

if (!defined('ABSPATH')) exit;

/**
 * OpenAI への問い合わせと、編集画面からの生成を受け持つ。
 */
class KashiwazakiSEODescription_API {

    const META_KEY        = '_kashiwazaki_seo_description';
    const AJAX_NONCE      = 'kashiwazaki_seo_description_nonce';
    const SETTINGS_NONCE  = 'kashiwazaki_seo_description_settings_ajax';
    const CHAT_URL        = 'https://api.openai.com/v1/chat/completions';
    const MODELS_URL      = 'https://api.openai.com/v1/models';
    const REQUEST_TIMEOUT = 45;
    const TOTAL_BUDGET    = 55;
    const MIN_ATTEMPT     = 10;
    const SOURCE_LIMIT    = 3000;
    const TARGET_MIN      = 0.7;
    const TARGET_MAX      = 0.9;

    private $models;

    public function __construct($models) {
        $this->models = $models;
        add_action('wp_ajax_kashiwazaki_seo_description_generate', array($this, 'generate_ajax'));
        add_action('wp_ajax_kashiwazaki_seo_description_test_key', array($this, 'test_key_ajax'));
    }

    /* ------------------------------------------------------------------
     * 設定の読み取り
     * ------------------------------------------------------------------ */

    public function get_api_key() {
        return trim((string) get_option('kashiwazaki_seo_description_openai_api_key', ''));
    }

    public function get_length_options() {
        return array(80, 100, 150, 200, 300, 500);
    }

    public function get_length() {
        $length = (int) get_option('kashiwazaki_seo_description_length', 150);
        return in_array($length, $this->get_length_options(), true) ? $length : 150;
    }

    /**
     * 設定画面で選べる投稿タイプ（サイトの表側にページがあるもの）。
     *
     * @return array 投稿タイプ名 => 表示名
     */
    public function get_selectable_post_types() {
        $types = array();
        foreach (get_post_types(array('show_ui' => true), 'objects') as $type) {
            if ($type->public || $type->publicly_queryable) {
                $types[$type->name] = $type->labels->name;
            }
        }
        return $types;
    }

    /**
     * 編集画面に生成パネルを出す投稿タイプ。
     * 一度も保存していないときは、投稿と固定ページ。
     */
    public function get_enabled_post_types() {
        $saved = get_option('kashiwazaki_seo_description_enabled_post_types', array('post', 'page'));
        if (!is_array($saved)) {
            $saved = array();
        }
        return array_values(array_intersect(array_keys($this->get_selectable_post_types()), $saved));
    }

    public function get_description($post_id) {
        return trim($this->decode_from_column((string) get_post_meta($post_id, self::META_KEY, true)));
    }

    /**
     * ディスクリプションを保存する。
     *
     * 保存したあとに読み直して、保存できたことを確かめる。
     *
     * @return string|WP_Error 保存した文章（空にしたときは空文字）。保存できなかったときは WP_Error。
     */
    public function save_description($post_id, $description) {
        global $wpdb;

        $stored = $this->encode_for_column($this->sanitize_description($description), $wpdb->postmeta, 'meta_value');
        if ($stored === '') {
            delete_post_meta($post_id, self::META_KEY);
            return '';
        }

        update_post_meta($post_id, self::META_KEY, wp_slash($stored));

        if ((string) get_post_meta($post_id, self::META_KEY, true) !== $stored) {
            return new WP_Error('save_failed', 'ディスクリプションを保存できませんでした。時間をおいてやり直してください。');
        }

        return $this->get_description($post_id);
    }

    /**
     * 保存する文章を整える。
     *
     * ディスクリプションは HTML ではなく、ふつうの文章として扱う。「<title>」や「%」のような書き方も
     * 書いたとおりに残し、画面やページに出すときにエスケープする。
     */
    public function sanitize_description($text) {
        $text = str_replace(array("\r\n", "\r"), "\n", wp_check_invalid_utf8((string) $text));

        // 改行とタブのほかの、目に見えない制御文字を取り除く
        $text = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $text);

        // 前後の空白を取り除く（全角の空白も）
        $trimmed = preg_replace('/^\s+|\s+$/u', '', $text);

        return $trimmed !== null ? $trimmed : trim($text);
    }

    /**
     * データベースに保存できる形にする。
     *
     * 古い文字コード（utf8mb3）の表には、絵文字や「𠮷」などの 4 バイトの文字を保存できず、1 文字でも
     * 混ざっていると文章全体の保存に失敗する。その文字だけを「&#x1f600;」の形に替えておく
     * （WordPress が本文の絵文字を保存するときと同じ形。読み出すときに元の文字へ戻す）。
     */
    public function encode_for_column($text, $table, $column) {
        global $wpdb;

        // 4 バイトの文字も保存できる表（utf8mb4）なら、そのまま保存できる
        if ($wpdb->get_col_charset($table, $column) === 'utf8mb4') {
            return $text;
        }

        $encoded = preg_replace_callback('/[\x{10000}-\x{10FFFF}]/u', function ($match) {
            return '&#x' . dechex(mb_ord($match[0], 'UTF-8')) . ';';
        }, $text);
        if ($encoded === null) {
            $encoded = $text;
        }

        // それでも保存できない文字があれば、その文字だけを取り除く
        $stripped = $wpdb->strip_invalid_text_for_column($table, $column, $encoded);

        return is_string($stripped) ? trim($stripped) : $encoded;
    }

    /**
     * encode_for_column() で替えた文字を、元の文字に戻す。
     */
    private function decode_from_column($text) {
        $decoded = preg_replace_callback('/&#x([1-9a-f][0-9a-f]{4,5});/', function ($match) {
            $char = mb_chr(hexdec($match[1]), 'UTF-8');
            return $char !== false ? $char : $match[0];
        }, $text);

        return $decoded !== null ? $decoded : $text;
    }

    /**
     * 生成した文章を保存して、実際に保存された文章を返す（Ajax 用。失敗したら、その場で失敗を返す）。
     */
    public function save_generated($post_id, $description) {
        global $wpdb;

        // 保存できる文字が残らないときは、前のディスクリプションを消さずに、失敗として返す
        $stored = $this->encode_for_column($this->sanitize_description($description), $wpdb->postmeta, 'meta_value');
        if ($stored === '') {
            $this->send_error(new WP_Error('empty_response', 'AI から空の応答が返りました。もう一度お試しください。'));
        }

        $saved = $this->save_description($post_id, $description);
        if (is_wp_error($saved)) {
            $this->send_error($saved);
        }

        return $saved;
    }

    /* ------------------------------------------------------------------
     * 生成
     * ------------------------------------------------------------------ */

    /**
     * 1 つの投稿のディスクリプションを作る（保存はしない）。
     *
     * @param WP_Post $post
     * @param array   $overrides 編集中のタイトル・本文・抜粋（title / content / excerpt）
     * @return array|WP_Error description・model・notice・usage・finish_reason
     */
    public function generate_for_post($post, $overrides = array()) {
        $api_key = $this->get_api_key();
        if ($api_key === '') {
            return new WP_Error(
                'no_api_key',
                'OpenAI の API キーが設定されていません。設定画面で登録してください。',
                array('fatal' => true)
            );
        }

        $source = $this->build_source($post, $overrides);
        if (is_wp_error($source)) {
            return $source;
        }

        $length     = $this->get_length();
        $prompt     = $this->build_prompt($source, $length);
        $preferred  = $this->models->resolve_model();
        $candidates = $this->models->get_candidates($preferred);
        $deadline   = microtime(true) + self::TOTAL_BUDGET;
        $tried      = array();
        $result     = null;
        $model      = $preferred;

        // 設定のモデルが使えないときは、一覧のほかのモデルで続ける
        foreach ($candidates as $candidate) {
            if ($tried && ($deadline - microtime(true)) < self::MIN_ATTEMPT) {
                break;
            }

            $model   = $candidate;
            $tried[] = $candidate;
            $result  = $this->request_text($api_key, $candidate, $prompt, $length, $deadline);

            if (!is_wp_error($result)) {
                break;
            }

            // モデルを替えれば通る見込みがある失敗のときだけ、次のモデルを試す
            $code = $result->get_error_code();
            if ($code === 'model_not_found') {
                $this->models->pause_model($candidate);
                continue;
            }
            if ($code === 'server_error') {
                continue;
            }
            break;
        }

        if (is_wp_error($result)) {
            if (count($tried) > 1 && $result->get_error_code() === 'model_not_found') {
                return new WP_Error(
                    'model_not_found',
                    sprintf(
                        'どのモデルも使えませんでした（試したモデル: %s）。OpenAI の管理画面で、この API キーで使えるモデルを確かめてください。使えるモデルが一覧にないときは、設定画面で「その他」を選び、モデル ID を入力します。',
                        implode('、', $tried)
                    ),
                    array('fatal' => true)
                );
            }
            return $result;
        }

        // 見合わせ中だったモデルで生成できたら、見合わせから外す
        $this->models->resume_model($model);

        $text = $this->tidy_description($result['description']);
        if ($text === '') {
            return new WP_Error('empty_response', 'AI から空の応答が返りました。もう一度お試しください。');
        }

        $fitted = $this->fit_to_length($text, $length, $result['finish_reason'] === 'length');
        if ($fitted === '') {
            $shortened       = $this->shorten_description($api_key, $model, $text, $length, $deadline);
            $fitted          = $shortened['description'];
            $result['usage'] = $this->add_usage($result['usage'], $shortened['usage']);
        }
        $result['description'] = $fitted;

        $result['model']  = $model;
        $result['notice'] = ($model !== $preferred)
            ? sprintf('設定のモデル「%1$s」が使えないため、「%2$s」で生成しました。', $preferred, $model)
            : '';

        return $result;
    }

    /**
     * AI に渡すページ情報を組み立てる。
     *
     * @return string|WP_Error
     */
    public function build_source($post, $overrides = array()) {
        $title = isset($overrides['title']) ? $overrides['title'] : $post->post_title;
        $lines = array('タイトル: ' . $this->plain_text($title));

        if ($post->post_type === 'attachment') {
            $lines[] = '投稿タイプ: メディアファイル';

            $file = get_attached_file($post->ID);
            if ($file) {
                $lines[] = 'ファイル名: ' . wp_basename($file);
            }

            $mime_type = get_post_mime_type($post->ID);
            if ($mime_type) {
                $lines[] = 'ファイルの種類: ' . $mime_type;
            }

            $alt_text = $this->plain_text(get_post_meta($post->ID, '_wp_attachment_image_alt', true));
            if ($alt_text !== '') {
                $lines[] = '代替テキスト: ' . $alt_text;
            }

            $caption = $this->plain_text($post->post_excerpt);
            if ($caption !== '') {
                $lines[] = 'キャプション: ' . $caption;
            }

            $description = $this->plain_text($post->post_content);
            if ($description !== '') {
                $lines[] = '説明: ' . mb_substr($description, 0, self::SOURCE_LIMIT);
            }

            return implode("\n", $lines);
        }

        $content = isset($overrides['content']) ? $overrides['content'] : $post->post_content;
        $body    = $this->plain_text($this->unwrap_shortcodes((string) $content));

        if ($body === '') {
            // 本文が空でも、抜粋があればそれをもとにする
            $excerpt = isset($overrides['excerpt']) ? $overrides['excerpt'] : $post->post_excerpt;
            $body    = $this->plain_text($excerpt);
        }

        if ($body === '') {
            return new WP_Error('no_content', '本文がありません。本文を入力してから生成してください。');
        }

        $type_object = get_post_type_object($post->post_type);
        $lines[]     = '投稿タイプ: ' . ($type_object ? $type_object->labels->singular_name : $post->post_type);
        $lines[]     = '本文: ' . mb_substr($body, 0, self::SOURCE_LIMIT);

        return implode("\n", $lines);
    }

    /**
     * HTML のタグ・コメントを取り除き、空白をまとめた文字列にする。
     */
    public function plain_text($text) {
        $text = wp_check_invalid_utf8((string) $text, true);
        $text = wp_strip_all_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $collapsed = preg_replace('/\s+/u', ' ', $text);
        if ($collapsed === null) {
            $collapsed = preg_replace('/\s+/', ' ', $text);
        }

        return trim((string) $collapsed);
    }

    /**
     * ショートコードの [タグ] だけを外し、はさまれた中身の文章は残す。
     */
    private function unwrap_shortcodes($content) {
        global $shortcode_tags;

        if (strpos($content, '[') === false || empty($shortcode_tags) || !is_array($shortcode_tags)) {
            return $content;
        }

        $pattern = '/' . get_shortcode_regex() . '/s';

        for ($i = 0; $i < 5; $i++) {
            $replaced = preg_replace_callback($pattern, array($this, 'unwrap_shortcode_match'), $content);
            if ($replaced === null || $replaced === $content) {
                break;
            }
            $content = $replaced;
        }

        return $content;
    }

    public function unwrap_shortcode_match($match) {
        // [[tag]] のように二重かっこで書かれたものは、表示用の文字なので [tag] という文字として残す。
        // かっこは文字参照にしておく（そのまま返すと、次の周でショートコードとして外されてしまう）。
        // 文字参照は、あとで plain_text() が元の文字に戻す。
        $before = isset($match[1]) ? $match[1] : '';
        $after  = isset($match[6]) ? $match[6] : '';
        if ($before === '[' && $after === ']') {
            return '&#91;' . substr($match[0], 2, -2) . '&#93;';
        }
        return $before . ' ' . (isset($match[5]) ? $match[5] : '') . ' ' . $after;
    }

    /**
     * AI への指示文。
     *
     * 「〜文字以内」とだけ書くと、上限を大きくしても短い文章しか返らないので、下限も渡す。
     * AI は文字数を正確に数えられず、少し超えることがあるので、設定の文字数より少し短い範囲をねらわせる。
     */
    private function build_prompt($source, $length) {
        $minimum = (int) round($length * self::TARGET_MIN);
        $maximum = (int) round($length * self::TARGET_MAX);

        return "以下のページ情報から、SEOに最適化されたメタディスクリプション（description）を作成してください。\n\n" .
               "条件：\n" .
               "- 長さは{$minimum}文字以上、{$maximum}文字以内にする（英数字・記号・空白も、1つを1文字と数える）\n" .
               "- ページ情報が少なくて{$minimum}文字に届かないときだけ、それより短くてよい\n" .
               "- ページ情報に書かれていない事実を足さない\n" .
               "- SEO効果の高い自然な日本語にする\n" .
               "- 検索ユーザーにとって魅力的で分かりやすい内容にする\n" .
               "- タイトルや本文の重要な要素を含め、キーワードを自然に組み込む\n" .
               "- メディアファイルの場合は、ファイルの内容や用途を反映する\n" .
               "- カスタム投稿タイプの場合は、その特性を考慮する\n" .
               "- 文末は完結した文章で終える\n" .
               "- 出力はdescriptionの文章だけにする（前置き・説明・かぎかっこ・改行は付けない）\n\n" .
               "ページ情報：\n" . $source;
    }

    /**
     * 長くなりすぎた文章を、短くまとめ直してもらうための指示文。
     */
    private function build_shorten_prompt($text, $length) {
        $maximum = (int) round($length * self::TARGET_MAX);

        return "次の文章を、意味を変えずに{$maximum}文字以内に短くまとめ直してください（英数字・記号・空白も、1つを1文字と数える）。\n\n" .
               "条件：\n" .
               "- 元の文章に書かれていない事実を足さない\n" .
               "- 文末は完結した文章で終える\n" .
               "- 出力はまとめ直した文章だけにする（前置き・説明・かぎかっこ・改行は付けない）\n\n" .
               "元の文章（" . mb_strlen($text) . "文字）：\n" . $text;
    }

    /**
     * 出力に使えるトークン数の上限。
     * 日本語は 1 文字が複数トークンになることがあるので、文字数より多めに取る。
     * 推論をするモデルは、推論にもこの枠を使うので、その分を足す。
     */
    private function get_token_limit($length, $effort) {
        $limit = max(300, (int) $length * 3);
        if ($effort !== 'none') {
            $limit += 2000;
        }
        return $limit;
    }

    /**
     * @param float $deadline この時刻（UNIX 時間）までに終える
     * @return array|WP_Error description・finish_reason・usage
     */
    private function request_text($api_key, $model, $prompt, $length, $deadline) {
        $effort = $this->models->get_reasoning_effort($model);

        $body = array(
            'model'                 => $model,
            'messages'              => array(
                array(
                    'role'    => 'user',
                    'content' => $prompt,
                ),
            ),
            'max_completion_tokens' => $this->get_token_limit($length, $effort),
        );
        if ($effort !== '') {
            $body['reasoning_effort'] = $effort;
        }
        if ($effort === 'none') {
            $body['temperature'] = 0.7;
        }

        $status = 0;
        $data   = null;

        // モデルが受け付けない任意の項目を指摘されたら、その項目を外してやり直す（最大 2 回）
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $timeout = (int) floor(min(self::REQUEST_TIMEOUT, $deadline - microtime(true)));
            if ($timeout < 5) {
                return new WP_Error(
                    'timeout',
                    'OpenAI からの応答が時間内に返りませんでした。時間をおいてやり直してください。',
                    array('retry' => true)
                );
            }

            $response = wp_remote_post(self::CHAT_URL, array(
                'headers' => array(
                    'Authorization' => 'Bearer ' . $api_key,
                    'Content-Type'  => 'application/json',
                ),
                'body'    => wp_json_encode($body),
                'timeout' => $timeout,
            ));

            if (is_wp_error($response)) {
                return $this->network_error($response);
            }

            $status = (int) wp_remote_retrieve_response_code($response);
            $data   = json_decode(wp_remote_retrieve_body($response), true);

            if ($status === 400 && is_array($data) && $this->drop_rejected_parameter($body, $data)) {
                continue;
            }
            break;
        }

        if ($status !== 200) {
            return $this->api_error($status, $data, $model);
        }

        if (!is_array($data) || !isset($data['choices'][0]['message']) || !is_array($data['choices'][0]['message'])) {
            return new WP_Error(
                'invalid_response',
                'OpenAI からの応答を読み取れませんでした。時間をおいてやり直してください。',
                array('retry' => true)
            );
        }

        $message = $data['choices'][0]['message'];
        $content = (isset($message['content']) && is_string($message['content'])) ? trim($message['content']) : '';
        $finish  = isset($data['choices'][0]['finish_reason']) ? (string) $data['choices'][0]['finish_reason'] : '';

        if ($content === '') {
            if (!empty($message['refusal'])) {
                return new WP_Error('refused', 'AI がこの内容での生成を断りました。本文の内容を確かめてください。');
            }
            if ($finish === 'length') {
                return new WP_Error('truncated', '文章が出来上がる前に、出力の上限に達しました。もう一度お試しください。');
            }
            return new WP_Error('empty_response', 'AI から空の応答が返りました。もう一度お試しください。');
        }

        $usage = array();
        if (isset($data['usage']) && is_array($data['usage'])) {
            foreach (array('prompt_tokens', 'completion_tokens', 'total_tokens') as $key) {
                if (isset($data['usage'][$key])) {
                    $usage[$key] = (int) $data['usage'][$key];
                }
            }
        }

        return array(
            'description'   => $content,
            'finish_reason' => $finish,
            'usage'         => $usage,
        );
    }

    /**
     * 「この項目は使えない」と返されたとき、その項目をリクエストから外す。
     *
     * @return bool 外してやり直せるなら true
     */
    private function drop_rejected_parameter(array &$body, array $data) {
        $error   = (isset($data['error']) && is_array($data['error'])) ? $data['error'] : array();
        $code    = isset($error['code']) ? (string) $error['code'] : '';
        $param   = isset($error['param']) ? (string) $error['param'] : '';
        $message = isset($error['message']) ? (string) $error['message'] : '';

        $target = '';
        foreach (array('reasoning_effort', 'temperature', 'max_completion_tokens') as $name) {
            if ($param === $name || ($param === '' && strpos($message, "'" . $name . "'") !== false)) {
                $target = $name;
                break;
            }
        }

        switch ($target) {
            case 'reasoning_effort':
                if (!isset($body['reasoning_effort'])) {
                    return false;
                }
                // 推論の量を指定できないモデルは推論にも出力枠を使うので、枠を広げておく
                if ($body['reasoning_effort'] === 'none' && isset($body['max_completion_tokens'])) {
                    $body['max_completion_tokens'] += 2000;
                }
                unset($body['reasoning_effort'], $body['temperature']);
                return true;

            case 'temperature':
                if (!isset($body['temperature'])) {
                    return false;
                }
                unset($body['temperature']);
                return true;

            case 'max_completion_tokens':
                if (!isset($body['max_completion_tokens'])) {
                    return false;
                }
                $limit = $body['max_completion_tokens'];
                unset($body['max_completion_tokens']);
                if ($code === 'unsupported_parameter') {
                    $body['max_tokens'] = $limit;
                }
                return true;
        }

        return false;
    }

    /**
     * OpenAI から返ったエラーを、利用者に見せる文にする。
     * API キーを含む情報は、ここから先へ渡さない。
     */
    private function api_error($status, $data, $model) {
        $error  = (is_array($data) && isset($data['error']) && is_array($data['error'])) ? $data['error'] : array();
        $code   = isset($error['code']) ? (string) $error['code'] : '';
        $type   = isset($error['type']) ? (string) $error['type'] : '';
        $detail = isset($error['message']) ? $this->plain_text($error['message']) : '';
        $detail = preg_replace('/sk-[A-Za-z0-9_\-*]+/', 'sk-…', mb_substr($detail, 0, 300));
        $suffix = $detail !== '' ? '（OpenAI からの返答: ' . $detail . '）' : '';

        $quota_codes = array(
            'insufficient_quota',
            'credit_balance_exhausted',
            'billing_hard_limit_reached',
            'organization_spend_limit_exceeded',
            'project_spend_limit_exceeded',
            'api_key_spend_limit_exceeded',
            'organization_usage_limit_exceeded',
        );

        if ($status === 401) {
            return new WP_Error(
                'invalid_api_key',
                'OpenAI の API キーが正しくありません。設定画面で API キーを確かめてください。' . $suffix,
                array('fatal' => true)
            );
        }

        if ($status === 404 || $code === 'model_not_found') {
            return new WP_Error(
                'model_not_found',
                sprintf('モデル「%s」は使えません。提供が終了したか、この API キーでは利用できないモデルです。設定画面で別のモデルを選んでください。', $model) . $suffix,
                array('fatal' => true)
            );
        }

        if ($status === 403) {
            return new WP_Error(
                'forbidden',
                'この API キーでは OpenAI の API を利用できません（国・地域や権限の制限）。' . $suffix,
                array('fatal' => true)
            );
        }

        if ($status === 429) {
            if (in_array($code, $quota_codes, true) || $type === 'insufficient_quota') {
                return new WP_Error(
                    'quota_exceeded',
                    'OpenAI の利用残高がないか、利用上限に達しています。OpenAI の管理画面で、請求と上限の設定を確かめてください。' . $suffix,
                    array('fatal' => true)
                );
            }
            return new WP_Error(
                'rate_limited',
                'OpenAI への問い合わせが混み合っています。少し待ってからやり直してください。' . $suffix,
                array('retry' => true)
            );
        }

        if ($status >= 500) {
            return new WP_Error(
                'server_error',
                sprintf('OpenAI 側で一時的な障害が起きています（HTTP %d）。時間をおいてやり直してください。', $status) . $suffix,
                array('retry' => true)
            );
        }

        return new WP_Error(
            'api_error',
            sprintf('OpenAI がリクエストを受け付けませんでした（HTTP %d）。', $status) . $suffix
        );
    }

    private function network_error($wp_error) {
        $detail = $this->plain_text($wp_error->get_error_message());

        if (stripos($detail, 'timed out') !== false || stripos($detail, 'error 28') !== false) {
            return new WP_Error(
                'timeout',
                'OpenAI からの応答が時間内に返りませんでした。時間をおいてやり直してください。',
                array('retry' => true)
            );
        }

        return new WP_Error(
            'network_error',
            'OpenAI に接続できませんでした（' . mb_substr($detail, 0, 200) . '）。',
            array('retry' => true)
        );
    }

    /**
     * AI の出力を、保存できる 1 行の文章に整える。
     */
    private function tidy_description($text) {
        $text = $this->sanitize_description(wp_check_invalid_utf8((string) $text, true));

        // 全体を囲むタグ（<p>…</p> など）が付いていたら外す。文章の中に出てくるタグの名前は残す
        do {
            $wrapped = $text;
            $text    = trim((string) preg_replace('/^<([a-z][a-z0-9]*)\b[^<>]*>((?:(?!<\/\1>).)+)<\/\1>$/is', '$2', $text));
        } while ($text !== $wrapped);

        // 改行は、日本語どうしの間なら詰め、それ以外は空白 1 つにする
        $text   = preg_replace('/[ \t]*[\r\n]+[ \t]*/', "\x1F", $text);
        $joined = preg_replace('/(?<=[^\x00-\x7F])\x1F(?=[^\x00-\x7F])/u', '', $text);
        if ($joined !== null) {
            $text = $joined;
        }
        $text = trim(str_replace("\x1F", ' ', $text));

        // 先頭に付いた見出し（「description:」など）を外す
        $unlabeled = preg_replace('/^(?:メタ)?(?:ディスクリプション|description)\s*[:：]\s*/iu', '', $text);
        if ($unlabeled !== null) {
            $text = $unlabeled;
        }

        // 全体を囲むかっこ・引用符を外す
        $pairs = array('「' => '」', '『' => '』', '“' => '”', '"' => '"', "'" => "'");
        foreach ($pairs as $open => $close) {
            if (mb_strlen($text) >= 2 && mb_substr($text, 0, 1) === $open && mb_substr($text, -1) === $close) {
                $inner = mb_substr($text, 1, -1);
                if (mb_strpos($inner, $open) === false && mb_strpos($inner, $close) === false) {
                    $text = trim($inner);
                }
                break;
            }
        }

        return trim($text);
    }

    /**
     * 設定の文字数に収める。長すぎるとき・途中で切れたときは、最後の文の終わりまでにする。
     *
     * @return string 長すぎて、ちょうどよい文の終わりもないときは、空文字
     */
    private function fit_to_length($text, $length, $truncated = false) {
        $too_long = mb_strlen($text) > $length;
        if (!$too_long && !$truncated) {
            return $text;
        }

        $range = mb_substr($text, 0, $length);
        $end   = -1;
        foreach (array('。', '！', '？', '!', '?') as $mark) {
            $position = mb_strrpos($range, $mark);
            if ($position !== false && $position > $end) {
                $end = $position;
            }
        }

        // 短くなりすぎる所（設定の文字数の半分より前）では切らない
        if ($end >= ($too_long ? (int) floor($length / 2) : 0)) {
            return mb_substr($range, 0, $end + 1);
        }

        return $too_long ? '' : $this->cut_with_ellipsis($text, $length);
    }

    /**
     * 長すぎる文章を、AI に 1 回だけ短くまとめ直してもらう。
     * まとめ直せなかったときは、設定の文字数に収まる所で切り、続きがあることを「…」で示す。
     *
     * @return array description・usage
     */
    private function shorten_description($api_key, $model, $text, $length, $deadline) {
        $usage = array();

        if (($deadline - microtime(true)) >= self::MIN_ATTEMPT) {
            $result = $this->request_text($api_key, $model, $this->build_shorten_prompt($text, $length), $length, $deadline);
            if (!is_wp_error($result)) {
                $usage   = $result['usage'];
                $shorter = $this->tidy_description($result['description']);
                $fitted  = $shorter !== '' ? $this->fit_to_length($shorter, $length, $result['finish_reason'] === 'length') : '';
                if ($fitted !== '') {
                    return array('description' => $fitted, 'usage' => $usage);
                }
            }
        }

        return array('description' => $this->cut_with_ellipsis($text, $length), 'usage' => $usage);
    }

    private function cut_with_ellipsis($text, $length) {
        $cut  = mb_substr($text, 0, $length - 1);
        $trim = preg_replace('/[\s、，,・]+$/u', '', $cut);

        return ($trim !== null ? $trim : $cut) . '…';
    }

    /**
     * 2 回問い合わせたときの、トークン数の合計。
     */
    private function add_usage($usage, $more) {
        foreach ($more as $key => $count) {
            $usage[$key] = (isset($usage[$key]) ? $usage[$key] : 0) + $count;
        }
        return $usage;
    }

    /* ------------------------------------------------------------------
     * API キーの確認
     * ------------------------------------------------------------------ */

    /**
     * API キーで OpenAI に接続できるか、選んだモデルが使えるかを確かめる。
     *
     * @return array success・message・warning
     */
    public function test_api_key($api_key, $model = '') {
        $response = wp_remote_get(self::MODELS_URL, array(
            'headers' => array('Authorization' => 'Bearer ' . $api_key),
            'timeout' => 15,
        ));

        if (is_wp_error($response)) {
            return array(
                'success' => false,
                'message' => $this->network_error($response)->get_error_message(),
                'warning' => '',
            );
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $data   = json_decode(wp_remote_retrieve_body($response), true);

        if ($status !== 200) {
            return array(
                'success' => false,
                'message' => $this->api_error($status, $data, $model)->get_error_message(),
                'warning' => '',
            );
        }

        $message = 'OpenAI に接続できました。API キーは有効です。';
        $warning = '';

        if ($model !== '' && is_array($data) && isset($data['data']) && is_array($data['data'])) {
            $found    = false;
            $shutdown = '';
            foreach ($data['data'] as $item) {
                if (is_array($item) && isset($item['id']) && $item['id'] === $model) {
                    $found    = true;
                    $shutdown = !empty($item['shutdown_date']) ? (string) $item['shutdown_date'] : '';
                    break;
                }
            }

            if (!$found) {
                $warning = sprintf('モデル「%s」は、この API キーで使えるモデルの一覧にありません。別のモデルを選んでください。', $model);
            } elseif ($shutdown !== '') {
                $warning = sprintf('モデル「%1$s」は %2$s に提供が終了します。別のモデルへの切り替えをおすすめします。', $model, $this->plain_text($shutdown));
            } else {
                $message .= sprintf('モデル「%s」も利用できます。', $model);
            }
        }

        return array(
            'success' => true,
            'message' => $message,
            'warning' => $warning,
        );
    }

    /* ------------------------------------------------------------------
     * Ajax
     * ------------------------------------------------------------------ */

    public function send_error($error) {
        $data = $error->get_error_data();
        wp_send_json_error(array(
            'message' => $error->get_error_message(),
            'code'    => $error->get_error_code(),
            'fatal'   => is_array($data) && !empty($data['fatal']),
            'retry'   => is_array($data) && !empty($data['retry']),
        ));
    }

    /**
     * 編集画面の「ディスクリプションを生成」。生成したら、その場で保存する。
     */
    public function generate_ajax() {
        check_ajax_referer(self::AJAX_NONCE, 'nonce');

        $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
        $post    = $post_id ? get_post($post_id) : null;

        if (!$post) {
            $this->send_error(new WP_Error('not_found', '投稿が見つかりません。'));
        }

        if (!current_user_can('edit_post', $post_id)) {
            $this->send_error(new WP_Error('forbidden', 'この投稿を編集する権限がありません。'));
        }

        // 編集中（まだ保存していない）のタイトルと本文が送られてきたら、そちらをもとにする
        $overrides = array();
        foreach (array('title', 'content', 'excerpt') as $field) {
            if (isset($_POST[$field]) && is_string($_POST[$field])) {
                $overrides[$field] = wp_unslash($_POST[$field]);
            }
        }

        $result = $this->generate_for_post($post, $overrides);
        if (is_wp_error($result)) {
            $this->send_error($result);
        }

        $description = $this->save_generated($post_id, $result['description']);

        wp_send_json_success(array(
            'description' => $description,
            'length'      => mb_strlen($description),
            'model'       => $result['model'],
            'notice'      => $result['notice'],
            'usage'       => $result['usage'],
        ));
    }

    /**
     * 設定画面の「接続テスト」。
     */
    public function test_key_ajax() {
        check_ajax_referer(self::SETTINGS_NONCE, 'nonce');

        if (!current_user_can('manage_options')) {
            $this->send_error(new WP_Error('forbidden', 'この操作をする権限がありません。'));
        }

        $api_key = isset($_POST['api_key']) ? trim(sanitize_text_field(wp_unslash($_POST['api_key']))) : '';
        if ($api_key === '') {
            $this->send_error(new WP_Error('no_api_key', 'API キーを入力してください。'));
        }

        $typed = (isset($_POST['model']) && is_string($_POST['model'])) ? trim(wp_unslash($_POST['model'])) : '';
        $model = $this->models->sanitize_model_id($typed);

        $result = $this->test_api_key($api_key, $model);
        if ($typed !== '' && $model === '') {
            $result['warning'] = 'モデル ID に使えない文字が入っているため、モデルは確かめていません。' . KashiwazakiSEODescription_Models::ID_HINT;
        }
        if (!$result['success']) {
            wp_send_json_error(array('message' => $result['message']));
        }

        wp_send_json_success(array(
            'message' => $result['message'],
            'warning' => $result['warning'],
        ));
    }
}
