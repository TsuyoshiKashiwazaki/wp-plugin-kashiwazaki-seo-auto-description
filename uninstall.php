<?php
/**
 * プラグインを削除したときの片付け。
 * 設定は消す。記事ごとに保存したディスクリプションは、設定で選んだときだけ消す。
 */

if (!defined('WP_UNINSTALL_PLUGIN')) exit;

function kashiwazaki_seo_description_uninstall_site() {
    $delete_data = get_option('kashiwazaki_seo_description_delete_data', '0') === '1';

    $options = array(
        'kashiwazaki_seo_description_api_provider',
        'kashiwazaki_seo_description_openai_api_key',
        'kashiwazaki_seo_description_api_key',
        'kashiwazaki_seo_description_model',
        'kashiwazaki_seo_description_length',
        'kashiwazaki_seo_description_enabled_post_types',
        'kashiwazaki_seo_description_excluded_models',
        'kashiwazaki_seo_description_model_errors',
        'kashiwazaki_seo_description_keep_modified',
        'kashiwazaki_seo_description_delete_data',
    );

    foreach ($options as $option) {
        delete_option($option);
    }

    delete_transient('kashiwazaki_seo_description_paused_models');

    if ($delete_data) {
        delete_post_meta_by_key('_kashiwazaki_seo_description');
    }
}

if (is_multisite()) {
    $kashiwazaki_seo_description_sites = get_sites(array('fields' => 'ids', 'number' => 0));
    foreach ($kashiwazaki_seo_description_sites as $kashiwazaki_seo_description_site_id) {
        switch_to_blog($kashiwazaki_seo_description_site_id);
        kashiwazaki_seo_description_uninstall_site();
        restore_current_blog();
    }
} else {
    kashiwazaki_seo_description_uninstall_site();
}
