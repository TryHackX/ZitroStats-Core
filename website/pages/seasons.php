<?php
declare(strict_types=1);

function page_seasons(): void
{
    page_head(t('seasons_title'),'seasons');
    echo '<h1>'.site_icon('seasons') . h(t('seasons_title')).' <span class="dim">'.h(server_name()).'</span></h1>';
    $data=server_json();
    $current=$data['season'] ?? [];
    $archive=[];
    foreach ($data['seasons'] ?? [] as $season) if (!empty($season['id'])) $archive[(int)$season['id']]=$season;
    $active=(int)($current['id'] ?? 0);
    $id=get_int('season',$active);
    if (!$active && !$archive) {
        echo '<p class="card">'.h(t('season_empty')).'</p>'; page_foot(); return;
    }
    if (!$id && $archive) $id=(int)array_key_first($archive);
    $selected=$id===$active && $active ? $current : ($archive[$id] ?? null);
    // a mixed server keeps two boards of a season: the points of the games and the climb (?kind=climb)
    $mixed=server_mode()==='mixed';
    $climb=server_mode()==='climb' || ($mixed && get_str('kind',8)==='climb');
    $kind=$mixed && $climb ? ['kind'=>'climb'] : [];
    echo '<nav class="tabs" aria-label="'.h(t('seasons_title')).'">';
    $options=$active ? [$active=>$current]+$archive : $archive;
    foreach ($options as $number=>$s) {
        echo '<a class="tab'.($id===$number?' on':'').'" href="'.h(url(['p'=>'seasons','season'=>$number]+$kind)).'">'
            .h(t('season_n',$number)).($active===$number?' &middot; '.h(t('season_active')):'').'</a>';
    }
    echo '</nav>';
    if (!$selected) {
        http_response_code(404);
        echo '<p class="card">'.h(t('not_found')).'</p>'; page_foot(); return;
    }
    $live=$id===$active;
    if ($mixed) {
        echo '<nav class="tabs" aria-label="'.h(t('season_n',$id)).'">';
        foreach (['points'=>[t('points'),[]],'climb'=>[t('climb'),['kind'=>'climb']]] as $which=>[$label,$extra]) {
            echo '<a class="tab'.(($which==='climb')===$climb?' on':'').'" href="'.h(url(['p'=>'seasons','season'=>$id]+$extra)).'">'.h($label).'</a>';
        }
        echo '</nav>';
    }
    echo '<section class="card"><h2>'.site_icon('calendar') . h(t('season_n',$id)).' <small class="dim">'.h(fmt_date($selected['start'] ?? null,false))
        .' &ndash; '.h(fmt_date($selected['end'] ?? null,false)).'</small></h2>';
    if ($climb) echo '<p>'.h(t('season_climb_rule')).(climb_ranked_marked() ? ' '.h(t('season_marked_rule')) : '').' <a href="'.h(url(['p'=>'climbers'])).'">'.h(t('season_alltime')).'</a></p>';
    $columns=['place'=>'place','player'=>'name','points'=>$climb ? 'points' : 'season_points']
        +($climb ? ['results'=>'results'] : ['kills'=>'kills','deaths'=>'deaths','wins'=>'wins']);
    $order=table_order($columns);
    $params=['p'=>'seasons','season'=>$id,'order'=>order_param($order)]+$kind;
    if ($climb || !$live) {
        $list=$climb ? ($live ? ($data['climb_season'] ?? []) : ($selected['climb'] ?? [])) : ($selected['top'] ?? []);
        [$off,$pages,$page,$per]=paging(count($list),get_int('page',1));
        $list=array_values($list);
        foreach ($list as $i=>&$entry) {
            $entry['place']=(int)($entry['place'] ?? $i+1);
            foreach ($columns as $field) {
                if ($field!=='name' && isset($entry[$field]) && is_numeric($entry[$field])) $entry[$field]+=0;
            }
        }
        unset($entry);
        $list=array_values(array_slice(ordered_records($list,$order,$columns),$off,$per));
    } else {
        $filter=" FROM zs_players WHERE server_id=? AND CAST(JSON_UNQUOTE(JSON_EXTRACT(data,'$.season')) AS SIGNED)=?
            AND CAST(JSON_UNQUOTE(JSON_EXTRACT(data,'$.season_time_sec')) AS SIGNED)>0";
        $source="SELECT profile_id id,name,CAST(JSON_UNQUOTE(JSON_EXTRACT(data,'$.season_points')) AS SIGNED) season_points,
            CAST(JSON_UNQUOTE(JSON_EXTRACT(data,'$.season_kills')) AS SIGNED) kills,CAST(JSON_UNQUOTE(JSON_EXTRACT(data,'$.season_deaths')) AS SIGNED) deaths,"
            ."CAST(JSON_UNQUOTE(JSON_EXTRACT(data,'$.season_wins')) AS SIGNED) wins".$filter;
        $requested=get_int('page',1);
        // the JSON of every player is read once per update of the game's data, as for the board of a weapon
        [$off,$pages,$page,$per,$list]=public_totals('season-board.'.hash('sha256',serialize([$id,$order,$requested])),[server_id()],
            static function () use ($id,$order,$columns,$requested,$filter,$source): array {
                [$off,$pages,$page,$per]=paging((int)val('SELECT COUNT(*)'.$filter,[server_id(),$id]),$requested);
                $args=[server_id(),$id,$off,$per];
                if (!$order) return [$off,$pages,$page,$per,rows($source.' ORDER BY season_points DESC,profile_id LIMIT ?,?',$args)];
                $ranked="SELECT scores.*,ROW_NUMBER() OVER (ORDER BY season_points DESC,id) AS place FROM ($source) scores";
                try {
                    $list=rows("SELECT * FROM ($ranked) ranked ORDER BY ".table_order_sql($order,$columns,'place').' LIMIT ?,?',$args);
                } catch (PDOException $e) {
                    // MySQL 5.7 can read the JSON mirror but has no window functions.
                    if ((int)($e->errorInfo[1] ?? 0)!==1064) throw $e;
                    $all=rows($source.' ORDER BY season_points DESC,profile_id',[server_id(),$id]);
                    foreach ($all as $i=>&$entry) $entry['place']=$i+1;
                    unset($entry);
                    $list=array_values(array_slice(ordered_records($all,$order,$columns),$off,$per));
                }
                return [$off,$pages,$page,$per,$list];
            });
    }
    if (!$list) echo '<p class="dim">'.h(t('season_empty')).'</p>';
    else {
        echo '<div class="scroll"><table class="list"><thead><tr>';
        $labels=['place'=>'#','player'=>t('player'),'points'=>t('points'),'results'=>t('season_results'),
            'kills'=>t('st_kills'),'deaths'=>t('st_deaths'),'wins'=>t('st_wins')];
        foreach ($columns as $key=>$field) echo order_header($key,$labels[$key],$order,$params,in_array($key,['player','place'],true)?'':'r');
        echo '</tr></thead><tbody>';
        foreach ($list as $i=>$r) {
            $rank=(int)($r['place'] ?? $off+$i+1);
            echo '<tr><td class="pos p'.$rank.'">'.$rank.'</td><td>'.player_link((int)$r['id'],(string)$r['name'])
                .'</td><td class="r mono">'.fmt_num($climb?$r['points']:$r['season_points'],$climb?1:0).'</td>';
            foreach ($climb ? ['results'] : ['kills','deaths','wins'] as $key) echo '<td class="r">'.fmt_num($r[$key] ?? 0).'</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>'.pager($page,$pages,$params);
    }
    echo '</section>'; page_foot();
}
