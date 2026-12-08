<?php
declare(strict_types=1);

// Ordinary pages read votes for their visible rows in one indexed query. Sorting
// by rating needs the same sums for the whole result, before applying the LIMIT.
function map_rating_totals_sql(array $servers, array $targets = []): string
{
    $ids = $servers ? implode(',',array_map('intval',$servers)) : 'NULL';
    $filter = $targets ? ' AND target IN ('.implode(',',array_fill(0,count($targets),'?')).')' : '';
    return "SELECT server_id AS rating_sid,target AS rating_target,COUNT(*) AS vote_count,SUM(score) AS score_sum
        FROM zs_web_ratings WHERE kind='map' AND server_id IN ($ids)$filter GROUP BY server_id,target";
}

function map_rating_sort_join(string $alias, string $column, array $servers): string
{
    return ' LEFT JOIN ('.map_rating_totals_sql($servers).") votes
        ON rating_sid=$alias.server_id AND rating_target=BINARY LOWER($alias.$column)";
}

function map_list_scores(array $maps, string $nameColumn, array $servers): array
{
    $targets = array_values(array_unique(array_map(static fn($name)=>mb_strtolower($name,'UTF-8'),array_column($maps,$nameColumn))));
    if (!$targets || !$servers) return [];
    $scores=[];
    foreach (rows(map_rating_totals_sql($servers,$targets),$targets) as $r) {
        $scores[$r['rating_target']][(int)$r['rating_sid']]=[(int)$r['score_sum'],(int)$r['vote_count']];
    }
    return $scores;
}

function map_list_stars(array $scores, string $map, array $servers, array $mine = []): string
{
    $name=mb_strtolower($map,'UTF-8');
    $sum=0;
    $count=0;
    foreach ($servers as $sid) {
        [$points,$votes]=$scores[$name][$sid] ?? [0,0];
        $sum+=$points;
        $count+=$votes;
    }
    // a row of one server rates there; a network-wide average can span several independent map pages
    if (count($servers)===1) return rating_list_widget('map',$map,(int)$servers[0],$count,$count ? $sum/$count : null,$mine[$name] ?? null,
        ['p'=>'map','map'=>$map],$map);
    return rating_table_stars($count,$count ? $sum/$count : null,'',$mine[$name] ?? null);
}
