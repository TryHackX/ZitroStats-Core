<?php
declare(strict_types=1);

function admin_icons(): void
{
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!csrf_ok()) flash('bad',t('form_expired'));
        else {
            try {
                if (post_str('action',12)==='theme') {
                    $theme=post_str('theme',12);
                    if (!in_array($theme,SITE_THEMES,true)) throw new InvalidArgumentException(t('adm_bad_action'));
                    write_site_file('theme.txt',$theme);
                } elseif (post_str('action',12)==='reset') {
                    change_icon_pack(null);
                } else {
                    $file = $_FILES['solid'] ?? [];
                    if (($file['error'] ?? null)!==UPLOAD_ERR_OK || $file['size']>1048576 || !is_uploaded_file($file['tmp_name'])) {
                        throw new InvalidArgumentException(t('icons_invalid'));
                    }
                    change_icon_pack(file_get_contents($file['tmp_name']),post_str('label',45));
                }
                flash('ok',t(post_str('action',12)==='theme' ? 'theme_saved' : 'icons_saved'));
            } catch (InvalidArgumentException $e) { flash('bad',$e->getMessage()); }
              catch (Throwable $e) { error_log($e->getMessage()); flash('bad',t('failed')); }
        }
        redirect(url(['p'=>'admin','a'=>'icons']));
    }
    page_head(t('icons_title'),'admin'); admin_tabs('icons');
    $pack = active_icons();
    echo '<div class="settings-page icons-page"><h1>'.site_icon('icons') . h(t('icons_title')).'</h1><section class="card icon-settings">'
        .'<header class="pack-current">'.site_icon('icons').'<div><small>'.h(t('icons_active')).'</small><strong>'.h($pack['label'] ?? 'Font Awesome Free 7.3.1').'</strong></div></header>'
        .'<form id="icon-upload" method="post" enctype="multipart/form-data" class="form site-settings" data-icon-upload data-error="'.h(t('icons_invalid')).'" data-loading="'.h(t('icons_loading')).'">'.csrf_field()
        .'<label class="dropzone">'.site_icon('upload').'<span class="dropzone-text"><strong>'.h(t('icons_drop')).'</strong><small data-file-name>'.h(t('icons_zip')).'</small></span>'
        .'<input type="file" accept=".zip,application/zip" required aria-describedby="icon-help"></label>'
        .'<input hidden type="file" name="solid"><input type="hidden" name="label">'
        .'<small id="icon-help" class="dim">'.h(t('icons_help')).'</small><div class="pack-actions"><button class="primary" type="submit" disabled>'.site_icon('upload') . h(t('icons_upload')).'</button>'
        .($pack ? '<button type="submit" form="reset-pack" name="action" value="reset">'.site_icon('reset').h(t('icons_reset')).'</button>' : '').'</div><span role="status"></span>'
        .'<noscript>'.h(t('icons_js')).'</noscript></form>';
    if ($pack) echo '<form id="reset-pack" method="post">'.csrf_field().'</form>';
    echo '</section><section class="card"><h2>'.h(t('site_theme')).'</h2><form method="post" class="filters">'.csrf_field()
        .'<select name="theme" aria-label="'.h(t('site_theme')).'">';
    foreach (SITE_THEMES as $theme) echo '<option value="'.$theme.'"'.(site_theme()===$theme?' selected':'').'>'.h(t('theme_'.$theme)).'</option>';
    echo '</select><button class="primary" name="action" value="theme">'.site_icon('save').h(t('theme_save')).'</button></form></section></div><script defer src="'.h(asset('fflate-0.8.3.js')).'"></script><script defer src="'.h(asset('icon-upload.js')).'"></script>';
    page_foot();
}
