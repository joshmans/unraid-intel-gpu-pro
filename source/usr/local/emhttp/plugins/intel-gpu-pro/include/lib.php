<?php
/* Intel GPU Pro: finding Intel GPUs, reading them, and working out which container is using one.
 *
 * Every place on disk it reads can be pointed somewhere else with an environment variable, which is how the
 * tests run against a made-up /sys, /proc and Docker folder. On a server none of them are set.
 */
declare(strict_types=1);

function igp_env(string $name, string $default): string {
    $v = getenv($name);
    return ($v !== false && $v !== '') ? $v : $default;
}
function igp_sys(): string       { return rtrim(igp_env('IGP_SYS', '/sys'), '/'); }
function igp_proc(): string      { return rtrim(igp_env('IGP_PROC', '/proc'), '/'); }
function igp_docker_dir(): string { return rtrim(igp_env('IGP_DOCKER_DIR', '/var/lib/docker/containers'), '/'); }
function igp_templates_dir(): string { return rtrim(igp_env('IGP_TEMPLATES', '/boot/config/plugins/dockerMan/templates-user'), '/'); }
function igp_cache_dir(): string { return rtrim(igp_env('IGP_CACHE', '/var/run/intel-gpu-pro'), '/'); }
function igp_config_path(): string { return igp_env('IGP_CONFIG', '/boot/config/plugins/intel-gpu-pro/config.json'); }
function igp_plugin_dir(): string { return igp_env('IGP_PLUGIN_DIR', dirname(__DIR__)); }

function igp_read(string $path): string {
    $s = @file_get_contents($path);
    return $s === false ? '' : trim($s);
}
function igp_int(string $path): ?int {
    $s = igp_read($path);
    return preg_match('/^-?\d+$/', $s) ? (int)$s : null;
}
/** Text that came from the system, made safe to show: printable characters only, and not too long. */
function igp_clean(string $s, int $max = 120): string {
    $s = preg_replace('/[^\x20-\x7e\x{00a0}-\x{10ffff}]/u', '', $s) ?? '';
    return preg_match('/^.{0,' . $max . '}/us', trim($s), $m) ? $m[0] : '';
}

/* ------------------------------------------------------------------ settings */

function igp_default_settings(): array {
    return ['poll_seconds' => 3, 'gpu' => '', 'tile' => true, 'tile_all' => false, 'load_driver' => true, 'fix_permissions' => true, 'share_igt' => false];
}

function igp_load_settings(): array {
    $d = igp_default_settings();
    $j = json_decode(igp_read(igp_config_path()), true);
    if (!is_array($j)) return $d;
    [$s] = igp_validate_settings($j, $d);
    return $s;
}

/** @return array [settings, errors] - unknown or invalid values keep their current value and are reported. */
function igp_validate_settings(array $in, array $cur): array {
    $out = $cur + igp_default_settings();
    $err = [];
    if (array_key_exists('poll_seconds', $in)) {
        if (in_array((int)$in['poll_seconds'], [2, 3, 5, 10, 30], true)) $out['poll_seconds'] = (int)$in['poll_seconds'];
        else $err['poll_seconds'] = 'Choose 2, 3, 5, 10 or 30 seconds.';
    }
    if (array_key_exists('gpu', $in)) {
        if (is_string($in['gpu']) && preg_match('/^(card\d+)?$/', $in['gpu'])) $out['gpu'] = $in['gpu'];
        else $err['gpu'] = 'Not a GPU.';
    }
    foreach (['tile', 'tile_all', 'load_driver', 'fix_permissions', 'share_igt'] as $k) {
        if (!array_key_exists($k, $in)) continue;
        if (is_bool($in[$k])) $out[$k] = $in[$k];
        else $err[$k] = 'Must be on or off.';
    }
    return [$out, $err];
}

function igp_save_settings(array $s): bool {
    $path = igp_config_path();
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return false;
    $tmp = $path . '.tmp' . getmypid();
    if (@file_put_contents($tmp, json_encode($s, JSON_PRETTY_PRINT) . "\n") === false) return false;
    return @rename($tmp, $path);
}

/* ------------------------------------------------------------------ sharing intel_gpu_top */

/** Where other plugins (GPU Statistics among them) find the tool: it has to be on the system's path by name. */
function igp_share_path(): string { return igp_env('IGP_SHARE', '/usr/bin/intel_gpu_top'); }
function igp_bundled_igt(): string { return igp_plugin_dir() . '/bin/intel_gpu_top'; }

/** 'shared': the system command is a link to our copy. 'other': something else provides it. 'none': nothing does. */
function igp_share_state(): string {
    clearstatcache();
    $p = igp_share_path();
    if (is_link($p) && readlink($p) === igp_bundled_igt()) return 'shared';
    return (is_link($p) || file_exists($p)) ? 'other' : 'none';
}

/** Makes or removes the link. Only ever adds where nothing is, and only ever removes our own link.
 *  Returns the state afterwards. */
function igp_share_apply(bool $on): string {
    $state = igp_share_state();
    if ($on && $state === 'none' && is_file(igp_bundled_igt())) @symlink(igp_bundled_igt(), igp_share_path());
    if (!$on && $state === 'shared') @unlink(igp_share_path());
    return igp_share_state();
}

/* ------------------------------------------------------------------ the GPUs */

/** The name people know the GPU by. lspci says "DG2 [Arc A310]" or "Alder Lake-S GT1 [UHD Graphics 770]": the part in
 *  brackets is the product name, so that is what is shown. Without brackets the whole name is used, with "Intel" in
 *  front. When lspci says nothing, a plain name built from the PCI id. */
function igp_gpu_name(string $pci, string $deviceId): string {
    $line = '';
    $bin = igp_env('IGP_LSPCI', 'lspci');
    if (preg_match('/^[0-9a-f:.]+$/i', $pci)) {
        $out = @shell_exec(escapeshellarg($bin) . ' -mm -s ' . escapeshellarg($pci) . ' 2>/dev/null');
        $line = is_string($out) ? trim($out) : '';
    }
    $f = $line !== '' ? str_getcsv($line, ' ', '"', '') : [];
    $dev = isset($f[3]) ? igp_clean((string)$f[3], 80) : '';
    if ($dev !== '' && preg_match('/\[([^\]]{2,60})\]/', $dev, $m)) return trim($m[1]);
    if ($dev !== '') return 'Intel ' . $dev;
    return 'Intel GPU (' . igp_clean($deviceId, 10) . ')';
}

/** Every Intel GPU the kernel has a driver for. */
function igp_discover_gpus(): array {
    $gpus = [];
    $cards = glob(igp_sys() . '/class/drm/card[0-9]*') ?: [];
    natsort($cards);
    foreach ($cards as $c) {
        $id = basename($c);
        if (!preg_match('/^card\d+$/', $id)) continue;
        $dev = "$c/device";
        if (igp_read("$dev/vendor") !== '0x8086') continue;
        $driver = basename((string)@readlink("$dev/driver"));
        if (!in_array($driver, ['i915', 'xe'], true)) continue;
        $pci = basename((string)@realpath($dev));
        $render = '';
        foreach (glob("$dev/drm/renderD*") ?: [] as $r) { $render = basename($r); break; }
        $hwmon = '';
        foreach (glob("$dev/hwmon/hwmon*") ?: [] as $h) {
            if (in_array(igp_read("$h/name"), ['i915', 'xe'], true)) { $hwmon = $h; break; }
        }
        $gpus[] = [
            'id' => $id, 'pci' => $pci, 'driver' => $driver, 'render' => $render,
            'name' => igp_gpu_name($pci, igp_read("$dev/device")),
            // the graphics in a CPU always sits at 00:02.0; anything else is a card
            'integrated' => (bool)preg_match('/^[0-9a-f]{4}:00:02\.0$/i', $pci),
            'card_path' => $c, 'dev_path' => $dev, 'hwmon_path' => $hwmon,
        ];
    }
    return $gpus;
}

/** The GPU the settings ask for, else the first card (a discrete one before the CPU's own graphics). */
function igp_pick_gpu(array $gpus, string $want = ''): ?array {
    foreach ($gpus as $g) if ($want !== '' && $g['id'] === $want) return $g;
    foreach ($gpus as $g) if (!$g['integrated']) return $g;
    return $gpus[0] ?? null;
}

/** Things the kernel shows as plain files: clocks, temperature, fan, the energy counter, the PCIe link. */
function igp_sysfs_metrics(array $g): array {
    $c = $g['card_path'];
    $dev = $g['dev_path'];
    $freq = ['requested' => null, 'actual' => null, 'min' => null, 'max' => null, 'rp0' => null];
    if ($g['driver'] === 'xe') {
        $d = "$dev/tile0/gt0/freq0";
        $freq = ['requested' => igp_int("$d/cur_freq"), 'actual' => igp_int("$d/act_freq"), 'min' => igp_int("$d/min_freq"),
                 'max' => igp_int("$d/max_freq"), 'rp0' => igp_int("$d/rp0_freq")];
    } else {
        $freq = ['requested' => igp_int("$c/gt_cur_freq_mhz"), 'actual' => igp_int("$c/gt_act_freq_mhz"), 'min' => igp_int("$c/gt_min_freq_mhz"),
                 'max' => igp_int("$c/gt_max_freq_mhz"), 'rp0' => igp_int("$c/gt_RP0_freq_mhz")];
    }
    $h = $g['hwmon_path'];
    $t = $h !== '' ? igp_int("$h/temp1_input") : null;
    $limit = $h !== '' ? igp_int("$h/power1_max") : null;
    return [
        'freq' => $freq,
        'temp_c' => $t !== null && $t > 0 ? round($t / 1000, 1) : null,
        'fan_rpm' => $h !== '' ? igp_int("$h/fan1_input") : null,
        'energy_uj' => $h !== '' ? igp_int("$h/energy1_input") : null,
        'power_limit_w' => $limit !== null && $limit > 0 ? round($limit / 1000000, 1) : null,
        'link' => [
            'speed' => igp_clean(igp_read("$dev/current_link_speed"), 20) ?: null,
            'width' => igp_int("$dev/current_link_width"),
            'max_speed' => igp_clean(igp_read("$dev/max_link_speed"), 20) ?: null,
            'max_width' => igp_int("$dev/max_link_width"),
        ],
    ];
}

/* ------------------------------------------------------------------ intel_gpu_top */

/** The bundled intel_gpu_top, or one an older plugin installed. */
function igp_igt_binary(): ?string {
    $b = igp_env('IGP_IGT', '');
    if ($b !== '') return is_executable($b) ? $b : null;
    foreach ([igp_plugin_dir() . '/bin/intel_gpu_top', '/usr/bin/intel_gpu_top'] as $p) {
        if (is_executable($p)) return $p;
    }
    return null;
}

/** The objects in intel_gpu_top's JSON stream. The stream is one array that only closes when the tool exits, so a
 *  tool that was stopped early leaves it unfinished; this reads the finished objects either way. */
function igp_json_objects(string $s): array {
    $objs = [];
    $depth = 0; $start = -1; $inStr = false; $esc = false;
    $n = strlen($s);
    for ($i = 0; $i < $n; $i++) {
        $ch = $s[$i];
        if ($inStr) {
            if ($esc) $esc = false;
            elseif ($ch === '\\') $esc = true;
            elseif ($ch === '"') $inStr = false;
            continue;
        }
        if ($ch === '"') { $inStr = true; continue; }
        if ($ch === '{') { if ($depth === 0) $start = $i; $depth++; }
        elseif ($ch === '}' && $depth > 0) {
            $depth--;
            if ($depth === 0 && $start >= 0) {
                $o = json_decode(substr($s, $start, $i - $start + 1), true);
                if (is_array($o)) $objs[] = $o;
                $start = -1;
            }
        }
    }
    return $objs;
}

function igp_num($v): ?float { return is_numeric($v) ? (float)$v : null; }

/** The last finished sample of intel_gpu_top's output, in the shape the page uses. */
function igp_parse_igt(string $out): ?array {
    $objs = igp_json_objects($out);
    if (!$objs) return null;
    $o = end($objs);
    if (!isset($o['engines']) || !is_array($o['engines'])) return null;
    $engines = [];
    foreach ($o['engines'] as $name => $e) {
        if (!is_array($e)) continue;
        $engines[] = ['name' => igp_clean((string)$name, 40), 'busy' => round(igp_num($e['busy'] ?? null) ?? 0.0, 1),
                      'sema' => round(igp_num($e['sema'] ?? null) ?? 0.0, 1), 'wait' => round(igp_num($e['wait'] ?? null) ?? 0.0, 1)];
    }
    $clients = [];
    foreach (($o['clients'] ?? []) as $cid => $c) {
        if (!is_array($c)) continue;
        $classes = [];
        foreach (($c['engine-classes'] ?? []) as $cn => $ce) $classes[igp_clean((string)$cn, 40)] = round(igp_num($ce['busy'] ?? null) ?? 0.0, 1);
        $clients[] = [
            'id' => igp_clean((string)$cid, 20),
            'name' => igp_clean((string)($c['name'] ?? ''), 60),
            'pid' => (int)($c['pid'] ?? 0),
            'mem_local' => (int)($c['memory']['local']['total'] ?? 0),
            'mem_system' => (int)($c['memory']['system']['total'] ?? 0),
            'engines' => $classes,
        ];
    }
    $power = null;
    if (isset($o['power']) && is_array($o['power'])) {
        $power = ['gpu' => igp_num($o['power']['GPU'] ?? null), 'package' => igp_num($o['power']['Package'] ?? null)];
    }
    return [
        'period_ms' => igp_num($o['period']['duration'] ?? null),
        'requested_mhz' => igp_num($o['frequency']['requested'] ?? null),
        'actual_mhz' => igp_num($o['frequency']['actual'] ?? null),
        'rc6' => igp_num($o['rc6']['value'] ?? null),
        'power' => $power,
        'engines' => $engines,
        'clients' => $clients,
    ];
}

/** Runs intel_gpu_top for two one-second samples and returns what it printed. It is given a few seconds and then
 *  stopped; it is never started without a time limit. */
function igp_run_igt(string $bin, string $card, int $limit = 7): string {
    if (!preg_match('/^card\d+$/', $card)) return '';
    $cmd = [$bin, '-J', '-s', '1000', '-n', '2', '-d', 'drm:/dev/dri/' . $card];
    $p = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($p)) return '';
    stream_set_blocking($pipes[1], false);
    $out = '';
    $end = microtime(true) + $limit;
    while (microtime(true) < $end) {
        $r = [$pipes[1]]; $w = null; $e = null;
        if (@stream_select($r, $w, $e, 0, 200000) > 0) {
            $chunk = fread($pipes[1], 65536);
            if ($chunk === false || ($chunk === '' && feof($pipes[1]))) break;
            $out .= $chunk;
            if (strlen($out) > 4000000) break;
        } elseif (feof($pipes[1])) break;
    }
    $st = proc_get_status($p);
    if ($st['running']) { proc_terminate($p, 15); usleep(100000); $st = proc_get_status($p); if ($st['running']) proc_terminate($p, 9); }
    fclose($pipes[1]);
    proc_close($p);
    return $out;
}

/* ------------------------------------------------------------------ which container is it */

/** pid namespace -> container, for every running container. A process in a container shares the namespace of the
 *  container's first process, and nothing in /proc/<pid>/cgroup names the container on this system. Containers that
 *  share the host's namespace cannot be told apart from the host, so they are left out. */
function igp_container_namespaces(): array {
    $cache = igp_cache_dir() . '/containers.json';
    if (is_file($cache) && time() - (int)@filemtime($cache) < 10) {
        $j = json_decode(igp_read($cache), true);
        if (is_array($j)) return $j;
    }
    $host = (string)@readlink(igp_proc() . '/1/ns/pid');
    $map = [];
    foreach (glob(igp_docker_dir() . '/*/config.v2.json') ?: [] as $f) {
        $c = json_decode(igp_read($f), true);
        if (!is_array($c) || empty($c['State']['Running'])) continue;
        $pid = (int)($c['State']['Pid'] ?? 0);
        if ($pid <= 0) continue;
        $ns = (string)@readlink(igp_proc() . "/$pid/ns/pid");
        if ($ns === '' || $ns === $host) continue;
        $map[$ns] = ['name' => igp_clean(ltrim((string)($c['Name'] ?? ''), '/'), 80), 'id' => substr(basename(dirname($f)), 0, 12)];
    }
    if (!is_dir(igp_cache_dir())) @mkdir(igp_cache_dir(), 0755, true);
    @file_put_contents($cache, json_encode($map));
    return $map;
}

function igp_container_of_pid(int $pid, array $nsMap): ?array {
    if ($pid <= 0) return null;
    $ns = (string)@readlink(igp_proc() . "/$pid/ns/pid");
    return $ns !== '' ? ($nsMap[$ns] ?? null) : null;
}

/** Clients grouped by what owns them: a container, or the server itself. */
function igp_group_clients(array $clients, array $nsMap): array {
    $groups = [];
    foreach ($clients as $c) {
        $ct = igp_container_of_pid($c['pid'], $nsMap);
        $key = $ct ? 'c:' . $ct['name'] : 'h:' . $c['name'];
        if (!isset($groups[$key])) {
            $groups[$key] = ['name' => $ct ? $ct['name'] : $c['name'], 'kind' => $ct ? 'container' : 'host', 'processes' => [],
                             'mem_local' => 0, 'mem_system' => 0, 'engines' => [], 'busy' => 0.0];
        }
        $g = &$groups[$key];
        $g['processes'][] = ['name' => $c['name'], 'pid' => $c['pid']];
        $g['mem_local'] += $c['mem_local'];
        $g['mem_system'] += $c['mem_system'];
        foreach ($c['engines'] as $en => $b) $g['engines'][$en] = round(min(100.0, ($g['engines'][$en] ?? 0.0) + $b), 1);
        unset($g);
    }
    foreach ($groups as &$g) $g['busy'] = $g['engines'] ? max($g['engines']) : 0.0;
    unset($g);
    $out = array_values($groups);
    usort($out, fn($a, $b) => [$b['busy'], $b['mem_local'] + $b['mem_system']] <=> [$a['busy'], $a['mem_local'] + $a['mem_system']]);
    return $out;
}

/* ------------------------------------------------------------------ the readings */

/** One reading of one GPU. Several people looking at once share it: it is kept for a moment and the lock makes the
 *  second caller wait for the first instead of starting another intel_gpu_top. */
function igp_telemetry(array $g, float $maxAge = 1.5): array {
    $dir = igp_cache_dir();
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $lock = @fopen("$dir/{$g['id']}.lock", 'c');
    if ($lock) flock($lock, LOCK_EX);
    $stateFile = "$dir/{$g['id']}.json";
    $prev = json_decode(igp_read($stateFile), true);
    if (is_array($prev) && isset($prev['payload']) && microtime(true) - (float)($prev['at'] ?? 0) < $maxAge) {
        if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
        return $prev['payload'];
    }

    $bin = igp_igt_binary();
    $sample = $bin ? igp_parse_igt(igp_run_igt($bin, $g['id'])) : null;
    $sys = igp_sysfs_metrics($g);

    // watts from the energy counter between this reading and the last one
    $watts = null;
    $now = microtime(true);
    if (($sample['power']['gpu'] ?? null) !== null) $watts = round((float)$sample['power']['gpu'], 1);
    elseif ($sys['energy_uj'] !== null && is_array($prev) && isset($prev['energy_uj'], $prev['energy_at'])) {
        $dt = $now - (float)$prev['energy_at'];
        $dj = $sys['energy_uj'] - (int)$prev['energy_uj'];
        if ($dt > 0.2 && $dj >= 0) $watts = round(($dj / 1000000) / $dt, 1);
    }

    $engines = $sample['engines'] ?? [];
    $busy = $engines ? max(array_column($engines, 'busy')) : null;
    $warn = [];
    if (!$bin) $warn[] = 'intel_gpu_top is missing, so engine load and the process list are not available.';
    elseif (!$sample) $warn[] = 'intel_gpu_top did not answer. Engine load and the process list are not available right now.';

    $payload = [
        'ts' => time(),
        'gpu' => ['id' => $g['id'], 'name' => $g['name'], 'pci' => $g['pci'], 'driver' => $g['driver'], 'integrated' => $g['integrated']],
        'freq' => ['requested' => $sample['requested_mhz'] ?? $sys['freq']['requested'], 'actual' => $sample['actual_mhz'] ?? $sys['freq']['actual'],
                   'min' => $sys['freq']['min'], 'max' => $sys['freq']['max'], 'rp0' => $sys['freq']['rp0']],
        'rc6' => $sample['rc6'] ?? null,
        'engines' => $engines,
        'load' => $busy,
        'temp_c' => $sys['temp_c'],
        'fan_rpm' => $sys['fan_rpm'],
        'power_w' => $watts,
        'power_limit_w' => $sys['power_limit_w'],
        'link' => $sys['link'],
        'groups' => $sample ? igp_group_clients($sample['clients'], igp_container_namespaces()) : [],
        'warnings' => $warn,
    ];
    @file_put_contents($stateFile, json_encode(['at' => $now, 'payload' => $payload, 'energy_uj' => $sys['energy_uj'], 'energy_at' => $now]));
    if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    return $payload;
}

/* ------------------------------------------------------------------ Docker templates */

/** Apps that can use an Intel GPU, with what to tell the user about each. An app is recognised by its image (the
 *  repository) or by an exact container name, never by a word inside a name: a container called Audplexus or
 *  PostgreSQL_Immich is not Plex or Immich. First match wins. */
function igp_app_profiles(): array {
    return [
        ['id' => 'plex', 'label' => 'Plex', 'name' => '/^plex(media)?(server)?$/i', 'repo' => '#(^|/)(plexinc/pms-docker|linuxserver/plex|plex)(:|$)#i',
         'tip' => 'Needs Plex Pass. In Plex: Settings, Transcoder, turn on "Use hardware acceleration when available" and pick the Intel GPU.'],
        ['id' => 'jellyfin', 'label' => 'Jellyfin', 'name' => '/^jellyfin$/i', 'repo' => '#(^|/)(jellyfin/jellyfin|linuxserver/jellyfin)(:|$)#i',
         'tip' => 'In Jellyfin: Dashboard, Playback, Transcoding, choose Intel QuickSync (QSV) or VAAPI, with the device /dev/dri/renderD128.'],
        ['id' => 'emby', 'label' => 'Emby', 'name' => '/^emby(server)?$/i', 'repo' => '#(^|/)(emby/embyserver|linuxserver/emby)(:|$)#i',
         'tip' => 'Needs Emby Premiere. In Emby: Settings, Transcoding, pick Intel QuickSync or VAAPI.'],
        ['id' => 'tdarr', 'label' => 'Tdarr', 'name' => '/^tdarr(_node)?$/i', 'repo' => '#(^|/)haveagitgat/tdarr(_node)?(:|$)#i',
         'tip' => 'Use a node (or the internal node) and choose the QSV or VAAPI encoders in your flow.'],
        ['id' => 'unmanic', 'label' => 'Unmanic', 'name' => '/^unmanic$/i', 'repo' => '#(^|/)josh5/unmanic(:|$)#i',
         'tip' => 'Choose the VAAPI or QSV encoder in the video encoder plugin.'],
        ['id' => 'fileflows', 'label' => 'FileFlows', 'name' => '/^fileflows$/i', 'repo' => '#(^|/)revenz/fileflows(:|$)#i',
         'tip' => 'Choose a hardware encoder in the video flow elements.'],
        ['id' => 'handbrake', 'label' => 'HandBrake', 'name' => '/^handbrake$/i', 'repo' => '#(^|/)jlesage/handbrake(:|$)#i',
         'tip' => 'Choose a QuickSync (QSV) encoder in the video tab.'],
        ['id' => 'frigate', 'label' => 'Frigate', 'name' => '/^frigate$/i', 'repo' => '#(^|/)blakeblackshear/frigate(:|$)#i',
         'tip' => 'Set hwaccel_args to preset-vaapi (or preset-intel-qsv) in the Frigate config.'],
        ['id' => 'immich', 'label' => 'Immich', 'name' => '/^immich([_-]server)?$/i', 'repo' => '#(^|/)immich-app/immich-server(:|$)#i',
         'tip' => 'In Immich: Administration, Video Transcoding, set Hardware acceleration to Quick Sync.'],
        ['id' => 'scrypted', 'label' => 'Scrypted', 'name' => '/^scrypted$/i', 'repo' => '#(^|/)koush/scrypted(:|$)#i',
         'tip' => 'Enable hardware decoding in the camera or plugin settings.'],
        ['id' => 'photoprism', 'label' => 'PhotoPrism', 'name' => '/^photoprism$/i', 'repo' => '#(^|/)photoprism/photoprism(:|$)#i',
         'tip' => 'Set PHOTOPRISM_FFMPEG_ENCODER to intel.'],
        ['id' => 'ollama', 'label' => 'Ollama', 'name' => '/^ollama$/i', 'repo' => '#(^|/)ollama/ollama(:|$)#i',
         'tip' => 'Needs an Intel-enabled image (for example one built on IPEX-LLM); the stock image does not use Intel GPUs.'],
    ];
}

function igp_profile_for(string $name, string $repo): ?array {
    foreach (igp_app_profiles() as $p) if (preg_match($p['name'], $name) || preg_match($p['repo'], $repo)) return $p;
    return null;
}

/** Docker's own record of each container: its name, whether it runs, and the devices it was given. */
function igp_container_devices(): array {
    $out = [];
    foreach (glob(igp_docker_dir() . '/*/config.v2.json') ?: [] as $f) {
        $c = json_decode(igp_read($f), true);
        if (!is_array($c)) continue;
        $name = igp_clean(ltrim((string)($c['Name'] ?? ''), '/'), 80);
        if ($name === '') continue;
        $h = json_decode(igp_read(dirname($f) . '/hostconfig.json'), true);
        $has = false;
        foreach (($h['Devices'] ?? []) as $d) {
            if (is_array($d) && strpos((string)($d['PathOnHost'] ?? ''), '/dev/dri') === 0) $has = true;
        }
        $out[$name] = ['running' => !empty($c['State']['Running']), 'has_gpu' => $has];
    }
    return $out;
}

/** The template's own record of whether it hands /dev/dri to the container. */
function igp_template_has_gpu(SimpleXMLElement $x): bool {
    foreach ($x->Config ?? [] as $c) {
        $type = (string)$c['Type'];
        $vals = [(string)$c['Target'], trim((string)$c)];
        if ($type === 'Device') foreach ($vals as $v) if (strpos($v, '/dev/dri') === 0) return true;
    }
    return strpos((string)$x->ExtraParams, '/dev/dri') !== false;
}

/** The user's Docker templates, each with what Intel GPU help it can be given. */
function igp_templates_scan(): array {
    $dir = igp_templates_dir();
    $live = igp_container_devices();
    $out = [];
    libxml_use_internal_errors(true);
    foreach (glob("$dir/*.xml") ?: [] as $f) {
        $x = simplexml_load_file($f, 'SimpleXMLElement', LIBXML_NONET);
        if ($x === false || $x->getName() !== 'Container') continue;
        $name = igp_clean((string)$x->Name, 80);
        if ($name === '') continue;
        $repo = igp_clean((string)$x->Repository, 120);
        $profile = igp_profile_for($name, $repo);
        $att = igp_template_has_gpu($x);
        $run = $live[$name] ?? null;
        $out[] = [
            'file' => basename($f), 'name' => $name, 'repository' => $repo,
            'app' => $profile ? $profile['label'] : null, 'tip' => $profile ? $profile['tip'] : null,
            'template_has_gpu' => $att,
            'running' => $run['running'] ?? false,
            'running_has_gpu' => $run['has_gpu'] ?? false,
            'needs_apply' => $att && $run !== null && !$run['has_gpu'],
            'has_backup' => is_file("$f.intel-gpu-pro.bak"),
        ];
    }
    libxml_clear_errors();
    usort($out, fn($a, $b) => [$a['app'] === null, strtolower($a['name'])] <=> [$b['app'] === null, strtolower($b['name'])]);
    return $out;
}

/** A template file by name, only from the templates folder. */
function igp_template_path(string $file): ?string {
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._ -]{0,120}\.xml$/', $file) || strpos($file, '..') !== false) return null;
    $p = igp_templates_dir() . '/' . $file;
    return is_file($p) ? $p : null;
}

/** @return array [ok, message] */
function igp_template_attach(string $file): array {
    $p = igp_template_path($file);
    if ($p === null) return [false, 'No such template.'];
    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = true;
    $dom->formatOutput = false;
    if (!$dom->load($p, LIBXML_NONET) || !$dom->documentElement || $dom->documentElement->nodeName !== 'Container') return [false, 'That file is not a Docker template.'];
    $sx = simplexml_import_dom($dom);
    if (igp_template_has_gpu($sx)) return [false, 'This container already has the GPU device.'];
    if (!is_file("$p.intel-gpu-pro.bak") && !@copy($p, "$p.intel-gpu-pro.bak")) return [false, 'Could not make a backup, so nothing was changed.'];

    $cfg = $dom->createElement('Config', '/dev/dri');
    foreach (['Name' => 'Intel GPU', 'Target' => '/dev/dri', 'Default' => '', 'Mode' => '',
              'Description' => 'Intel GPU for hardware transcoding (added by Intel GPU Pro)', 'Type' => 'Device',
              'Display' => 'always', 'Required' => 'false', 'Mask' => 'false'] as $k => $v) $cfg->setAttribute($k, $v);
    $root = $dom->documentElement;
    $last = null;
    foreach ($root->childNodes as $n) if ($n instanceof DOMElement && $n->nodeName === 'Config') $last = $n;
    $indent = $dom->createTextNode("\n  ");
    if ($last && $last->nextSibling) { $root->insertBefore($indent, $last->nextSibling); $root->insertBefore($cfg, $indent->nextSibling); }
    else { $root->appendChild($indent); $root->appendChild($cfg); $root->appendChild($dom->createTextNode("\n")); }

    $xml = $dom->saveXML();
    if ($xml === false || @simplexml_load_string($xml) === false) return [false, 'The edited template did not check out, so nothing was changed.'];
    $tmp = $p . '.tmp' . getmypid();
    if (@file_put_contents($tmp, $xml) === false || !@rename($tmp, $p)) { @unlink($tmp); return [false, 'Could not write the template.']; }
    return [true, 'Added /dev/dri to the template. Open the container in the Docker tab, choose Edit and press Apply so Unraid recreates it with the GPU.'];
}

/** @return array [ok, message] */
function igp_template_restore(string $file): array {
    $p = igp_template_path($file);
    if ($p === null) return [false, 'No such template.'];
    $bak = "$p.intel-gpu-pro.bak";
    if (!is_file($bak)) return [false, 'There is no backup to restore.'];
    if (!@copy($bak, $p)) return [false, 'Could not restore the backup.'];
    @unlink($bak);
    return [true, 'Restored the template as it was before. Press Apply on the container to recreate it without the GPU.'];
}

/* ------------------------------------------------------------------ getting the GPU ready at boot */

/** Whether the Intel graphics driver has to be loaded by hand, and how. Unraid does not always load it, and newer
 *  GPUs need to be named to the driver (force_probe) before it will take them.
 *  @return array ['action' => 'none'|'modprobe', 'args' => string[], 'reason' => string] */
function igp_driver_plan(): array {
    if (preg_match('/(^|\s)xe\.force_probe=/', igp_read(igp_env('IGP_CMDLINE', '/proc/cmdline')))) {
        return ['action' => 'none', 'args' => [], 'reason' => 'the boot options hand Intel GPUs to the Xe driver'];
    }
    if (is_dir(igp_env('IGP_GVTG', '/boot/config/plugins/intel-gvt-g'))) {
        return ['action' => 'none', 'args' => [], 'reason' => 'the Intel GVT-g plugin loads the driver'];
    }
    $unbound = [];
    $bound = false;
    foreach (glob(igp_sys() . '/bus/pci/devices/*') ?: [] as $d) {
        if (igp_read("$d/vendor") !== '0x8086') continue;
        $class = igp_read("$d/class");                 // 0x03xxxx is a display controller
        if (strpos($class, '0x03') !== 0) continue;
        if (is_link("$d/driver")) { $bound = true; continue; }
        if (preg_match('/^0x([0-9a-f]{4})$/', igp_read("$d/device"), $m)) $unbound[] = $m[1];
    }
    if ($bound && !$unbound) return ['action' => 'none', 'args' => [], 'reason' => 'the driver is already loaded'];
    if (!$unbound) return ['action' => 'none', 'args' => [], 'reason' => 'no Intel GPU was found'];
    $unbound = array_values(array_unique($unbound));
    return ['action' => 'modprobe', 'args' => ['i915', 'force_probe=' . implode(',', $unbound)], 'reason' => 'an Intel GPU has no driver'];
}

/** Lets containers that do not run as root use the GPU: the device files are made readable and writable for everyone.
 *  @return string[] the files that were changed */
function igp_fix_dri_permissions(string $dir = '/dev/dri'): array {
    $changed = [];
    foreach (array_merge(glob("$dir/card[0-9]*") ?: [], glob("$dir/renderD[0-9]*") ?: []) as $f) {
        if (is_link($f) || !file_exists($f)) continue;
        $mode = fileperms($f) & 0777;
        if (($mode & 0666) !== 0666 && @chmod($f, $mode | 0666)) $changed[] = basename($f);
    }
    return $changed;
}
