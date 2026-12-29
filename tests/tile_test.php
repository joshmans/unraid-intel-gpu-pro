<?php
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/../source/usr/local/emhttp/plugins/intel-gpu-pro/include/tile.php';

$gpu = fn(string $id, bool $int, string $name) => ['id' => $id, 'name' => $name, 'integrated' => $int];
$two = [$gpu('card0', true, 'UHD <770>'), $gpu('card1', false, 'Arc A310')];
$s = igp_default_settings();

check('off by default', $s['show_all'] === false);
check('one GPU by default: the card', array_column(igp_tile_gpus($two, $s), 'id') === ['card1']);
check('...or the chosen one', array_column(igp_tile_gpus($two, ['gpu' => 'card0'] + $s), 'id') === ['card0']);
$all = ['show_all' => true] + $s;
check('all: card first, then the CPU graphics', array_column(igp_tile_gpus($two, $all), 'id') === ['card1', 'card0']);

$h = igp_tile_html($two, $s);
check('single tile keeps its ids and names no GPU', substr_count($h, 'class="igp-tile-gpu"') === 1 && str_contains($h, 'data-gpu=""') && str_contains($h, 'id="igp-t-load-ring"') && str_contains($h, 'Looking for the GPU'));
$h = igp_tile_html($two, $all);
check('two blocks, each for its own GPU', substr_count($h, 'class="igp-tile-gpu"') === 2 && str_contains($h, 'data-gpu="card1"') && str_contains($h, 'data-gpu="card0"') && str_contains($h, '2 Intel GPUs'), $h);
preg_match_all('/ id="([^"]+)"/', $h, $m);
check('ids are unique', count($m[1]) === count(array_unique($m[1])), implode(' ', $m[1]));
check('names are escaped and the CPU graphics is marked', str_contains($h, 'UHD &lt;770&gt; (integrated)') && !str_contains($h, '<770>'));
check('one GPU with the switch on looks as before', substr_count(igp_tile_html([$two[1]], $all), 'data-gpu=""') === 1);
[$c, $e] = igp_validate_settings(['show_all' => true], $s);
check('the setting is saved', !$e && $c['show_all'] === true);
check('and refuses junk', isset(igp_validate_settings(['show_all' => 'yes'], $s)[1]['show_all']));
finish('tile');
