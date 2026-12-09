<?php
// 7.5.4: the weather of a map (rain, sandstorm, snow) in the viewer of runs and demos, on the map page and on the live
// map (assets/replay.js).
declare(strict_types=1);

function lang_words_754w(): array
{
    $en = [
        // the viewer's switch of the weather, its title names the kind (layout.php replay_labels)
        'rp_weather' => 'Weather', 'rp_weather_rain' => 'rain', 'rp_weather_sandstorm' => 'sandstorm', 'rp_weather_snow' => 'snow',
    ];
    $pl = [
        'rp_weather' => 'Pogoda', 'rp_weather_rain' => 'deszcz', 'rp_weather_sandstorm' => 'burza piaskowa', 'rp_weather_snow' => 'śnieg',
    ];
    return ['en' => $en, 'pl' => $pl];
}
