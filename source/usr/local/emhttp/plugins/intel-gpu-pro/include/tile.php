<?php
/* The Dashboard tile's markup. The numbers are filled in by js/igp.js. */
require_once __DIR__ . '/lib.php';

/** The GPUs the tile shows: every one (cards before the CPU's own graphics) when asked to, else the chosen one. */
function igp_tile_gpus(array $gpus, array $settings): array {
    if (!empty($settings['tile_all']) && count($gpus) > 1) {
        usort($gpus, fn($a, $b) => (int)$a['integrated'] <=> (int)$b['integrated']);
        return $gpus;
    }
    $one = igp_pick_gpu($gpus, (string)$settings['gpu']);
    return $one ? [$one] : [];
}

function igp_tile_html(array $gpus, array $settings, string $base = '/plugins/intel-gpu-pro', string $dir = ''): string {
    $dir = $dir !== '' ? $dir : dirname(__DIR__);
    $v = fn(string $f) => @filemtime("$dir/$f") ?: 0;
    $h = fn(string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $show = igp_tile_gpus($gpus, $settings);
    $many = count($show) > 1;
    $blocks = '';
    foreach ($show as $i => $g) {
        $k = $many ? "t$i" : 't';
        $ring = fn(string $id, string $label): string =>
              '<div class="igp-ring-item"><div class="igp-ring-box"><svg viewBox="0 0 80 80"><circle class="igp-ring-bg" cx="40" cy="40" r="32"></circle>'
            . "<circle id=\"igp-$k-$id-ring\" class=\"igp-ring-fg\" cx=\"40\" cy=\"40\" r=\"32\"></circle></svg>"
            . "<div id=\"igp-$k-$id-val\" class=\"igp-ring-val\">--</div></div><div class=\"igp-ring-lbl\">$label</div></div>";
        // with one GPU the request names none, so it follows the setting
        $blocks .= '<div class="igp-tile-gpu" data-key="' . $k . '" data-gpu="' . ($many ? $h($g['id']) : '') . '">'
                 . ($many ? '<div class="igp-tile-name">' . $h($g['name']) . ($g['integrated'] ? ' (integrated)' : '') . '</div>' : '')
                 . '<div class="igp-rings">' . $ring('load', 'GPU') . $ring('video', 'Video') . $ring('temp', 'Temp') . $ring('power', 'Power') . '</div>'
                 . "<div id=\"igp-$k-line\" class=\"igp-tile-line\"></div><div id=\"igp-$k-users\" class=\"igp-tile-users\"></div></div>";
    }
    $title = $many ? count($show) . ' Intel GPUs' : 'Looking for the GPU...';
    return '<tbody id="igp-tile" title="Intel GPU Pro" data-api="' . $base . '/include/api.php">'
         . '<tr><td><i class="fa fa-microchip f32"></i><div class="section">Intel GPU Pro<br><span id="igp-t-name">' . $title . '</span><br><br></div>'
         . '<a href="/Settings/IntelGpuPro" title="Open Intel GPU Pro"><i class="fa fa-fw fa-cog control"></i></a></td></tr>'
         . '<tr><td><link rel="stylesheet" href="' . $base . '/css/igp.css?v=' . $v('css/igp.css') . '">'
         . '<div class="igp-tile-wrap">' . $blocks . '</div>'
         . '<script src="' . $base . '/js/igp.js?v=' . $v('js/igp.js') . '"></script></td></tr></tbody>';
}
