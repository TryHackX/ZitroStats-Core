<?php
// The demo player (?p=demo): a file of the visitor's own, for an admin also the demos of the servers.
declare(strict_types=1);

function page_demo(): void
{
    $file = get_str('file', 140);
    $player = get_int('player');
    $url = '';
    $map = '';
    if ($file !== '' && is_admin() && asset_find('demo', $file) !== null) {
        $url = url(['p' => 'api', 'f' => 'asset', 'kind' => 'demo', 'name' => $file]);
        $map = demo_map($file);
    }
    page_head(t('demos'), 'demo');
    echo '<h1>' . site_icon('demo') . h(t('demos')) . ($url !== '' ? ' <small>' . h($file) . '</small>' : '') . '</h1><section class="card">';
    echo '<p class="muted">' . h(t('demo_intro')) . '</p>';
    echo '<label class="demo-drop" data-demo-drop>'.site_icon('demo').'<strong>'.h(rot_label('Drop a demo here or choose a file','Upuść demo tutaj lub wybierz plik')).'</strong>'
        .'<small>'.h(rot_label('Soldat .sdm · Played locally in your browser','Soldat .sdm · Odtwarzanie lokalnie w przeglądarce')).'</small>'
        .'<input type="file" accept=".sdm" aria-describedby="demo-file-status" data-demo-file="#demo-view" data-too-large="'
        .h(rot_label('This file exceeds the 256 MiB playback limit.','Plik przekracza limit odtwarzacza 256 MiB.'))
        .'"></label><p class="demo-file-status" id="demo-file-status" role="status"></p>';
    echo demo_box($url, $map, $player) . music_picker() . '</section>';
    if (is_admin()) {
        $list = demo_files();
        $all = count($list);
        $columns=['date'=>'time','map'=>'map','size'=>'size','file'=>'file'];
        $order=table_order($columns);
        $params=['p'=>'demo','file'=>$file,'player'=>$player ?: null,'order'=>order_param($order)];
        $find = get_str('q', 64);
        if ($find !== '') {
            $list = array_filter($list, function ($name) use ($find) {
                return stripos((string) $name, $find) !== false;
            }, ARRAY_FILTER_USE_KEY);
        }
        [$off, $pages, $page, $per] = paging(count($list), get_int('page', 1));
        foreach ($list as $name=>[$size,$time]) $list[$name]=['size'=>$size,'time'=>$time,'map'=>demo_map((string)$name),'file'=>(string)$name];
        $list=ordered_records($list,$order,$columns);
        echo '<section class="card" id="demo-files"><h2>' . site_icon('demo') . h(t('demo_files')) . ' <span class="dim">(' . $all . ')</span></h2>'
            . list_search('demo', $find, t('find_map'), array_diff_key($params,['p'=>true]));
        if (!$list) {
            echo '<p class="muted">' . ($find !== '' ? h(t('search_none')) : public_note('demo_none', 'demo_none_admin')) . '</p>';
        } else {
            echo '<div class="scroll"><table class="list"><thead><tr>';
            foreach (['date'=>'demo_when','map'=>'demo_map','size'=>'demo_size','file'=>'demo_filename'] as $key=>$label)
                echo order_header($key,t($label),$order,$params+['q'=>$find],$key==='size'?'r':'','demo-files');
            echo '</tr></thead><tbody>';
            $visible = array_slice($list, $off, $per, true);
            $registered = registered_map_names(server_id(),array_column($visible,'map'));
            foreach ($visible as $name => ['size'=>$size,'time'=>$time,'map'=>$dm]) {
                $map = $registered[mb_strtolower($dm)] ?? null;
                $caption = $map === null ? h($dm) : map_link($map);
                echo '<tr><td class="nowrap">' . h(date('Y-m-d H:i', $time)) . '</td><td>' . ($dm !== '' ? '<span class="mapname">' . map_thumb_preview($dm) . $caption . '</span>' : '') . '</td><td class="r">'
                    . h(number_format($size / 1024, 0, ',', ' ')) . ' KB</td><td><a href="' . h(url(['file'=>$name,'page'=>$page,'q'=>$find]+$params))
                    . '">' . h((string) $name) . '</a></td></tr>';
            }
            echo '</tbody></table></div>' . pager($page, $pages, $params+['q'=>$find],'demo-files');
        }
        echo '</section>';
    }
    page_foot();
}
