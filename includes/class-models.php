<?php

if (!defined('ABSPATH')) exit;

/**
 * 利用できる AI モデルの一覧と、モデルごとのリクエストの組み立て方を持つ。
 */
class KashiwazakiSEODescription_Models {

    const DEFAULT_MODEL    = 'gpt-6-luna';
    const CUSTOM_VALUE     = '__custom__';
    const PAUSED_TRANSIENT = 'kashiwazaki_seo_description_paused_models';
    const PAUSE_SECONDS    = 3600;
    const ID_HINT          = '半角の英数字と、記号 . _ : / - が使えます（100 文字まで）。';

    /**
     * 設定画面の選択肢に出すモデル。
     * effort は Chat Completions の reasoning_effort に渡す値。
     *
     * @return array
     */
    public function get_models() {
        return array(
            'gpt-6-luna' => array(
                'label'  => 'GPT-6 Luna（低コスト・おすすめ）',
                'effort' => 'none',
            ),
            'gpt-6.1-terra' => array(
                'label'  => 'GPT-6.1 Terra（より自然な文章）',
                'effort' => 'none',
            ),
            'gpt-6.2-sol' => array(
                'label'  => 'GPT-6.2 Sol（高性能）',
                'effort' => 'low',
            ),
        );
    }

    public function get_default_model() {
        return self::DEFAULT_MODEL;
    }

    /**
     * OpenAI が提供を終了した（または終了を予告した）モデルか。
     * これらは保存されていても、既定のモデルに読み替える。
     */
    public function is_retired($model_id) {
        $model_id = strtolower(trim((string) $model_id));
        $retired  = array(
            'gpt-4.1-nano',
            'gpt-4.1-nano-2025-04-14',
            'gpt-4.1-mini',
            'gpt-4.1-mini-2025-04-14',
            'gpt-4.1',
            'gpt-4.1-2025-04-14',
        );
        return in_array($model_id, $retired, true);
    }

    /**
     * モデル ID として使える文字だけかを確かめて返す。使えない形なら空文字。
     */
    public function sanitize_model_id($raw) {
        $model_id = trim((string) $raw);
        if ($model_id === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,99}$/', $model_id)) {
            return '';
        }
        return $model_id;
    }

    /**
     * 保存されている値から、実際に使うモデル ID を決める。
     * 未設定・提供終了のモデル・使えない形の値は、既定のモデルにする。
     */
    public function resolve_model($saved = null) {
        if ($saved === null) {
            $saved = get_option('kashiwazaki_seo_description_model', '');
        }
        $model_id = $this->sanitize_model_id($saved);
        if ($model_id === '' || $this->is_retired($model_id)) {
            return self::DEFAULT_MODEL;
        }
        return $model_id;
    }

    /**
     * 一覧にあるモデルか（「その他」で入力したモデルは false）。
     */
    public function is_listed($model_id) {
        $models = $this->get_models();
        return isset($models[$model_id]);
    }

    /**
     * モデルに渡す reasoning_effort。一覧にないモデルには付けない（空文字）。
     */
    public function get_reasoning_effort($model_id) {
        $models = $this->get_models();
        return isset($models[$model_id]) ? $models[$model_id]['effort'] : '';
    }

    public function get_model_label($model_id) {
        $models = $this->get_models();
        return isset($models[$model_id]) ? $models[$model_id]['label'] : $model_id;
    }

    /* ------------------------------------------------------------------
     * 使えないモデルの見合わせ
     * ------------------------------------------------------------------ */

    /**
     * OpenAI から「このモデルは使えない」と返されて、いま使用を見合わせているモデル。
     *
     * @return array モデル ID => 見合わせを終える時刻（UNIX 時間）
     */
    public function get_paused_models() {
        $saved = get_transient(self::PAUSED_TRANSIENT);
        if (!is_array($saved)) {
            return array();
        }

        $now    = time();
        $paused = array();
        foreach ($saved as $model_id => $until) {
            if (is_string($model_id) && $this->sanitize_model_id($model_id) !== '' && (int) $until > $now) {
                $paused[$model_id] = (int) $until;
            }
        }
        return $paused;
    }

    /**
     * モデルの使用を 1 時間見合わせる。時間がたてば、自動でもう一度試す。
     */
    public function pause_model($model_id) {
        $model_id = $this->sanitize_model_id($model_id);
        if ($model_id === '') {
            return;
        }

        $paused            = $this->get_paused_models();
        $paused[$model_id] = time() + self::PAUSE_SECONDS;
        set_transient(self::PAUSED_TRANSIENT, $paused, self::PAUSE_SECONDS);
    }

    /**
     * 使えることが分かったモデルを、見合わせから外す。
     */
    public function resume_model($model_id) {
        $paused = $this->get_paused_models();
        if (!isset($paused[$model_id])) {
            return;
        }

        unset($paused[$model_id]);
        if (!$paused) {
            delete_transient(self::PAUSED_TRANSIENT);
            return;
        }
        set_transient(self::PAUSED_TRANSIENT, $paused, max(1, max($paused) - time()));
    }

    /**
     * 見合わせをやめて、次の生成から設定のモデルをもう一度試す。
     */
    public function resume_all_models() {
        delete_transient(self::PAUSED_TRANSIENT);
    }

    /**
     * 生成で試すモデルの順番。設定のモデルが先頭で、あとは一覧の上から。
     * 見合わせ中のモデルは外す（すべて見合わせ中のときは、外さずに全部を試す）。
     *
     * @return string[]
     */
    public function get_candidates($preferred = null) {
        if ($preferred === null) {
            $preferred = $this->resolve_model();
        }

        $order  = array_values(array_unique(array_merge(array($preferred), array_keys($this->get_models()))));
        $active = array_values(array_diff($order, array_keys($this->get_paused_models())));

        return $active ? $active : $order;
    }
}
