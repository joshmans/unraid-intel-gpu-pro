<?php
require_once __DIR__ . '/lib.php';

$root = igp_tmpdir();
set_env($root);

/* ---- intel_gpu_top's output (real captures from an Arc A310) */
$busy = igp_parse_igt(fixture('igt-busy.json'));
$idle = igp_parse_igt(fixture('igt-idle.json'));
check('busy output parses', $busy !== null);
check('the last sample is the one used', $busy && abs($busy['period_ms'] - 2087.7) < 1, 'got ' . json_encode($busy['period_ms'] ?? null));
check('five engines are listed', $busy && count($busy['engines']) === 5, json_encode(array_column($busy['engines'] ?? [], 'name')));
check('the Video engine shows load', $busy && array_values(array_filter($busy['engines'], fn($e) => $e['name'] === 'Video'))[0]['busy'] > 1);
check('one client with its pid, name and engines', $busy && count($busy['clients']) === 1 && $busy['clients'][0]['name'] === 'ffmpeg'
    && $busy['clients'][0]['pid'] > 0 && isset($busy['clients'][0]['engines']['Video']));
check('the client has GPU memory', $busy && $busy['clients'][0]['mem_local'] > 0 && $busy['clients'][0]['mem_system'] > 0);
check('idle output parses even without commas between samples', $idle !== null && count($idle['clients']) === 0);
check('idle shows the GPU in its sleep state', $idle && $idle['rc6'] > 90);
check('nothing is made up when the tool printed nothing', igp_parse_igt('') === null && igp_parse_igt('[') === null && igp_parse_igt('not json {') === null);
$cut = substr(fixture('igt-busy.json'), 0, (int)(strlen(fixture('igt-busy.json')) * 0.75));
$p = igp_parse_igt($cut);
check('a stream stopped early still gives the finished sample', $p !== null && abs($p['period_ms'] - 1143.4) < 1, json_encode($p['period_ms'] ?? null));
check('braces inside a string do not confuse the reader', count(igp_json_objects('{"a":"}{", "engines":{}}{"b":1}')) === 2);

/* ---- settings */
[$s, $e] = igp_validate_settings(['poll_seconds' => 5, 'gpu' => 'card1', 'tile' => false], igp_default_settings());
check('good settings are accepted', !$e && $s['poll_seconds'] === 5 && $s['gpu'] === 'card1' && $s['tile'] === false);
[$s, $e] = igp_validate_settings(['poll_seconds' => 1, 'gpu' => '../etc', 'tile' => 'yes'], igp_default_settings());
check('bad settings are refused one by one', count($e) === 3 && $s === igp_default_settings(), json_encode($e));
check('settings round trip', igp_save_settings(['poll_seconds' => 10, 'gpu' => '', 'tile' => true]) && igp_load_settings()['poll_seconds'] === 10);
file_put_contents(igp_config_path(), '{broken');
check('a damaged settings file falls back to the defaults', igp_load_settings() === igp_default_settings());

/* ---- finding the GPU */
make_server($root);
$gpus = igp_discover_gpus();
check('only the Intel GPU is found', count($gpus) === 1 && $gpus[0]['id'] === 'card1', json_encode(array_column($gpus, 'id')));
check('it is named by its product name from lspci', ($gpus[0]['name'] ?? '') === 'Arc A310', $gpus[0]['name'] ?? '');
check('driver, pci address and render node are read', $gpus[0]['driver'] === 'i915' && $gpus[0]['pci'] === '0000:85:00.0' && $gpus[0]['render'] === 'renderD128');
check('a card is not called integrated', $gpus[0]['integrated'] === false);
check('the picker finds it', igp_pick_gpu($gpus)['id'] === 'card1' && igp_pick_gpu($gpus, 'card9')['id'] === 'card1');
$m = igp_sysfs_metrics($gpus[0]);
check('clocks are read', $m['freq']['requested'] === 600 && $m['freq']['max'] === 2450 && $m['freq']['min'] === 300, json_encode($m['freq']));
check('temperature, fan and power limit are read', $m['temp_c'] === 33.0 && $m['fan_rpm'] === 2787 && $m['power_limit_w'] === 31.3 && $m['energy_uj'] === 25372933182739);
check('the PCIe link is read', $m['link']['speed'] === '2.5 GT/s PCIe' && $m['link']['width'] === 1 && $m['link']['max_width'] === 8);
putenv("IGP_LSPCI=/nonexistent");
check('a missing lspci gives a plain name', strpos(igp_discover_gpus()[0]['name'], 'Intel GPU (0x56a6)') === 0, igp_discover_gpus()[0]['name']);
putenv("IGP_LSPCI=$root/lspci");
foreach ([['Alder Lake-S GT1 [UHD Graphics 770]', 'UHD Graphics 770'], ['Meteor Lake-P [Intel Arc Graphics]', 'Intel Arc Graphics'], ['Some Future Chip', 'Intel Some Future Chip']] as [$raw, $want]) {
    put("$root/lspci2", "#!/bin/sh\necho '00:02.0 \"VGA compatible controller\" \"Intel Corporation\" \"$raw\" -r04 -p00'\n"); chmod("$root/lspci2", 0755);
    putenv("IGP_LSPCI=$root/lspci2");
    check("lspci name \"$raw\" is shown as \"$want\"", igp_gpu_name('0000:00:02.0', '0x4680') === $want, igp_gpu_name('0000:00:02.0', '0x4680'));
}
putenv("IGP_LSPCI=$root/lspci");

// a CPU's own graphics, and a server with no Intel GPU at all
make_server($root, '0000:00:02.0');
$two = igp_discover_gpus();
check('the CPU graphics is recognised as integrated', count($two) === 1 && $two[0]['integrated'] === true, json_encode(array_column($two, 'pci')));
make_server($root);
igp_rmtree("$root/sys/class/drm/card1"); mkdir("$root/sys/class/drm/card1");
check('a card with no readable device is skipped', igp_discover_gpus() === []);
[$st, $b] = igp_handle('telemetry', [], 'GET');
check('no GPU gives a plain message, not an error', $st === 200 && $b['gpu'] === null && count($b['warnings']) === 1);
make_server($root);

/* ---- which container is using it */
$ns = fn(int $pid, string $n) => (function() use ($root, $pid, $n) { @mkdir("$root/proc/$pid/ns", 0777, true); symlink("pid:[$n]", "$root/proc/$pid/ns/pid"); })();
$ns(1, '4026531836');                       // the host
$ns(5001, '4026547169'); $ns(5002, '4026547169');   // plex's first process, and a process inside plex
$ns(6001, '4026548000');                    // jellyfin
$ns(7001, '4026531836');                    // a program on the server itself
$ns(8001, '4026531836');                    // a container sharing the host's namespace
$mk = function (string $id, string $name, int $pid, bool $running, array $devices) use ($root) {
    put("$root/docker/$id/config.v2.json", json_encode(['Name' => "/$name", 'State' => ['Running' => $running, 'Pid' => $pid]]));
    put("$root/docker/$id/hostconfig.json", json_encode(['Devices' => $devices]));
};
$dri = [['PathOnHost' => '/dev/dri', 'PathInContainer' => '/dev/dri', 'CgroupPermissions' => 'rwm']];
$mk(str_repeat('a', 64), 'plex', 5001, true, $dri);
$mk(str_repeat('b', 64), 'jellyfin', 6001, true, $dri);
$mk(str_repeat('c', 64), 'hostnet', 8001, true, []);
$mk(str_repeat('d', 64), 'stopped', 0, false, []);
$map = igp_container_namespaces();
check('running containers are found by namespace', ($map['pid:[4026547169]']['name'] ?? '') === 'plex' && ($map['pid:[4026548000]']['name'] ?? '') === 'jellyfin', json_encode($map));
check('a container sharing the host namespace is left out', !in_array('hostnet', array_column($map, 'name'), true) && count($map) === 2);
check('a process inside a container maps to it', igp_container_of_pid(5002, $map)['name'] === 'plex');
check('a process on the server maps to nothing', igp_container_of_pid(7001, $map) === null && igp_container_of_pid(999999, $map) === null && igp_container_of_pid(0, $map) === null);
$cl = [
    ['id' => '1', 'name' => 'ffmpeg', 'pid' => 5002, 'mem_local' => 100, 'mem_system' => 10, 'engines' => ['Video' => 30.0, 'Render/3D' => 0.0]],
    ['id' => '2', 'name' => 'ffmpeg', 'pid' => 5002, 'mem_local' => 50, 'mem_system' => 5, 'engines' => ['Video' => 80.0]],
    ['id' => '3', 'name' => 'ffmpeg', 'pid' => 6001, 'mem_local' => 10, 'mem_system' => 1, 'engines' => ['Video' => 5.0]],
    ['id' => '4', 'name' => 'Xorg', 'pid' => 7001, 'mem_local' => 1, 'mem_system' => 1, 'engines' => ['Render/3D' => 50.0]],
];
$grp = igp_group_clients($cl, $map);
check('clients are grouped by container and by server program', count($grp) === 3, json_encode(array_column($grp, 'name')));
check('the group that uses the most comes first', $grp[0]['name'] === 'plex' && $grp[0]['kind'] === 'container');
check('a group adds up its processes and caps an engine at 100%', $grp[0]['mem_local'] === 150 && $grp[0]['engines']['Video'] === 100.0 && count($grp[0]['processes']) === 2);
check('a program on the server is shown as the server', in_array(['Xorg', 'host'], array_map(fn($g) => [$g['name'], $g['kind']], $grp), true));

/* ---- a whole reading, with the tool stood in for */
putenv('IGP_IGT=' . fake_igt($root, 'igt-busy.json'));
igp_rmtree("$root/cache");
$g = igp_discover_gpus()[0];
$t1 = igp_telemetry($g, 0.0);
check('a reading has the GPU, clocks, engines and who is using it', $t1['gpu']['name'] === 'Arc A310' && count($t1['engines']) === 5 && $t1['load'] > 1 && count($t1['groups']) === 1);
check('power is unknown on the first reading', $t1['power_w'] === null);
check('temperature and fan come from the kernel', $t1['temp_c'] === 33.0 && $t1['fan_rpm'] === 2787);
$t2 = igp_telemetry($g, 60.0);
check('a second look within the time limit reuses the first', file_exists("$root/igt.runs") && substr_count(file_get_contents("$root/igt.runs"), "x") === 1 && $t2['ts'] === $t1['ts']);
// energy counter moves by 12 J in the time between two readings -> a power figure
$state = json_decode(file_get_contents("$root/cache/card1.json"), true);
$state['energy_at'] -= 3.0; $state['at'] -= 100; $state['energy_uj'] -= 12000000;
file_put_contents("$root/cache/card1.json", json_encode($state));
$t3 = igp_telemetry($g, 1.5);
check('power comes from the energy counter', $t3['power_w'] !== null && $t3['power_w'] > 3.5 && $t3['power_w'] < 4.5, json_encode($t3['power_w']));
putenv('IGP_IGT=' . $root . '/missing');
igp_rmtree("$root/cache");
$t4 = igp_telemetry($g, 0.0);
check('without intel_gpu_top the page still gets the kernel figures and a warning', $t4['temp_c'] === 33.0 && $t4['engines'] === [] && count($t4['warnings']) === 1);

/* ---- Docker templates */
$tpl = function (string $file, string $name, string $repo, string $extra = '', string $device = '') use ($root) {
    $xml = "<?xml version=\"1.0\"?>\n<Container version=\"2\">\n  <Name>$name</Name>\n  <Repository>$repo</Repository>\n  <ExtraParams>$extra</ExtraParams>\n"
         . "  <Config Name=\"Port\" Target=\"8096\" Default=\"8096\" Mode=\"tcp\" Description=\"\" Type=\"Port\" Display=\"always\" Required=\"false\" Mask=\"false\">8096</Config>\n$device</Container>\n";
    put("$root/templates/$file", $xml);
};
$tpl('my-jellyfin.xml', 'jellyfin', 'jellyfin/jellyfin', '--device=/dev/dri');
$tpl('my-plex.xml', 'plex', 'lscr.io/linuxserver/plex', '', "  <Config Name=\"Intel GPU\" Target=\"/dev/dri\" Default=\"\" Mode=\"\" Description=\"\" Type=\"Device\" Display=\"always\" Required=\"false\" Mask=\"false\">/dev/dri</Config>\n");
$tpl('my-tdarr.xml', 'tdarr', 'ghcr.io/haveagitgat/tdarr');
$tpl('my-nginx.xml', 'nginx', 'nginx');
$tpl('my-audplexus.xml', 'Audplexus', 'ghcr.io/someone/audplexus');
$tpl('my-pg.xml', 'PostgreSQL_Immich', 'tensorchord/pgvecto-rs');
$tpl('my-kiosk.xml', 'ImmichKiosk', 'ghcr.io/damongolding/immich-kiosk');
$tpl('my-immich.xml', 'immich', 'ghcr.io/immich-app/immich-server:release');
$tpl('my-jf2.xml', 'jf-test', 'lscr.io/linuxserver/jellyfin:latest');
put("$root/templates/my-broken.xml", '<Container><Name>x');
put("$root/templates/my-other.xml", "<?xml version=\"1.0\"?><Root/>");
$list = igp_templates_scan();
$by = array_column($list, null, 'name');
check('templates are listed and the broken ones skipped', count($list) === 9 && isset($by['tdarr']) && !isset($by['x']), json_encode(array_column($list, 'name')));
check('a GPU in ExtraParams counts', $by['jellyfin']['template_has_gpu'] === true && $by['jellyfin']['running_has_gpu'] === true);
check('a Device entry counts', $by['plex']['template_has_gpu'] === true);
check('a container without it is offered it', $by['tdarr']['template_has_gpu'] === false && $by['tdarr']['app'] === 'Tdarr' && $by['tdarr']['tip'] !== null);
check('a name that merely contains an app name is not that app', $by['Audplexus']['app'] === null && $by['PostgreSQL_Immich']['app'] === null && $by['ImmichKiosk']['app'] === null);
check('apps are recognised by their image whatever the container is called', $by['immich']['app'] === 'Immich' && $by['jf-test']['app'] === 'Jellyfin');
check('an app that cannot use a GPU has no help text', $by['nginx']['app'] === null && $by['nginx']['tip'] === null);
$flags = array_map(fn($x) => $x['app'] !== null, $list);
check('known apps are listed first', $flags[0] === true && $flags === array_merge(array_filter($flags), array_filter($flags, fn($f) => !$f)), json_encode(array_column($list, 'name')));

[$ok, $msg] = igp_template_attach('my-tdarr.xml');
check('adding the GPU works', $ok === true, $msg);
$after = file_get_contents("$root/templates/my-tdarr.xml");
check('the template gained a Device entry and is still valid XML', strpos($after, 'Target="/dev/dri"') !== false && simplexml_load_string($after) !== false && strpos($after, 'Type="Device"') !== false);
check('the port setting it already had is untouched', strpos($after, 'Target="8096"') !== false);
check('a backup of the original was made', is_file("$root/templates/my-tdarr.xml.intel-gpu-pro.bak") && strpos(file_get_contents("$root/templates/my-tdarr.xml.intel-gpu-pro.bak"), '/dev/dri') === false);
check('adding it twice is refused', igp_template_attach('my-tdarr.xml')[0] === false);
$by = array_column(igp_templates_scan(), null, 'name');
check('a changed template whose container was not recreated is flagged', $by['tdarr']['template_has_gpu'] === true && $by['tdarr']['has_backup'] === true);
mkdir("$root/docker/" . str_repeat('e', 64), 0777, true);
$mk(str_repeat('e', 64), 'tdarr', 0, true, []);
$by = array_column(igp_templates_scan(), null, 'name');
check('...as needing Apply', $by['tdarr']['needs_apply'] === true, json_encode($by['tdarr']));
[$ok] = igp_template_restore('my-tdarr.xml');
check('undo puts the original back and removes the backup', $ok && strpos(file_get_contents("$root/templates/my-tdarr.xml"), '/dev/dri') === false && !is_file("$root/templates/my-tdarr.xml.intel-gpu-pro.bak"));
check('undo with no backup is refused', igp_template_restore('my-tdarr.xml')[0] === false);
foreach (['../my-plex.xml', '/etc/passwd', 'my-plex.txt', 'my plex/../../x.xml', '.xml', "my-plex.xml\0", str_repeat('a', 200) . '.xml', 'nope.xml', 'my-other.xml'] as $bad) {
    check('a bad template name is refused: ' . json_encode($bad), igp_template_attach($bad)[0] === false && igp_template_restore($bad)[0] === false);
}
check('nothing outside the templates folder was touched', !file_exists("$root/my-plex.xml.intel-gpu-pro.bak"));


/* ---- getting the GPU ready at boot */
$pci = function (string $addr, string $vendor, string $class, string $device, bool $bound) use ($root) {
    $d = "$root/sys/bus/pci/devices/$addr";
    put("$d/vendor", "$vendor\n"); put("$d/class", "$class\n"); put("$d/device", "$device\n");
    if (is_link("$d/driver")) unlink("$d/driver");
    if ($bound) { @mkdir("$root/sys/bus/pci/drivers/i915", 0777, true); symlink("$root/sys/bus/pci/drivers/i915", "$d/driver"); }
};
putenv("IGP_CMDLINE=$root/cmdline"); putenv("IGP_GVTG=$root/gvtg");
put("$root/cmdline", "BOOT_IMAGE=/bzimage initrd=/bzroot\n");
check('no Intel GPU, nothing to do', igp_driver_plan()['action'] === 'none');
$pci('0000:85:00.0', '0x8086', '0x030000', '0x56a6', false);
$pci('0000:0b:00.0', '0x1a03', '0x030000', '0x2000', false);
$plan = igp_driver_plan();
check('an Intel GPU with no driver gets the driver, told which GPU it is', $plan['action'] === 'modprobe' && $plan['args'] === ['i915', 'force_probe=56a6'], json_encode($plan));
$pci('0000:00:02.0', '0x8086', '0x038000', '0x4680', false);
check('a display controller of the other kind counts too', igp_driver_plan()['args'] === ['i915', 'force_probe=4680,56a6']);
$pci('0000:85:00.0', '0x8086', '0x030000', '0x56a6', true); $pci('0000:00:02.0', '0x8086', '0x038000', '0x4680', true);
check('a loaded driver is left alone', igp_driver_plan()['action'] === 'none');
$pci('0000:85:00.0', '0x8086', '0x030000', '0x56a6', false);
put("$root/cmdline", "BOOT_IMAGE=/bzimage xe.force_probe=56a6 pci=nomsi\n");
check('boot options that hand the GPU to the Xe driver are respected', igp_driver_plan()['action'] === 'none' && strpos(igp_driver_plan()['reason'], 'Xe') !== false);
put("$root/cmdline", "x\n"); mkdir("$root/gvtg");
check('the GVT-g plugin is respected', igp_driver_plan()['action'] === 'none');
rmdir("$root/gvtg");
$pci('0000:00:1f.3', '0x8086', '0x040300', '0x7a50', false);   // an audio device made by Intel is not a GPU
$pci('0000:85:00.0', '0x8086', '0x030000', '0x56a6', true); $pci('0000:00:02.0', '0x8086', '0x038000', '0x4680', true);
check('other Intel devices are ignored', igp_driver_plan()['action'] === 'none');

mkdir("$root/dri"); foreach (['card1' => 0660, 'renderD128' => 0660, 'by-path' => 0777] as $n => $m) { if ($n === 'by-path') { mkdir("$root/dri/$n"); continue; } touch("$root/dri/$n"); chmod("$root/dri/$n", $m); }
$ch = igp_fix_dri_permissions("$root/dri");
check('device files are opened up for containers', $ch === ['card1', 'renderD128'] && (fileperms("$root/dri/card1") & 0777) === 0666, json_encode($ch));
check('already open files are not touched again', igp_fix_dri_permissions("$root/dri") === []);
check('driver and permission switches are validated', igp_validate_settings(['load_driver' => 'x', 'fix_permissions' => false], igp_default_settings())[1] === ['load_driver' => 'Must be on or off.']);

/* ---- the API */
check('reading actions work with GET', igp_handle('state', [], 'GET')[0] === 200 && igp_handle('templates', [], 'GET')[0] === 200);
check('changing actions refuse GET', igp_handle('attach', ['file' => 'my-tdarr.xml'], 'GET')[0] === 405 && igp_handle('save', [], 'GET')[0] === 405 && igp_handle('restore', [], 'GET')[0] === 405);
check('an unknown action is refused', igp_handle('rm', [], 'POST')[0] === 400);
[$st, $b] = igp_handle('save', ['settings' => '{"poll_seconds":9}'], 'POST');
check('saving a bad value says which one', $st === 422 && isset($b['errors']['poll_seconds']));
[$st, $b] = igp_handle('save', ['settings' => 'nope'], 'POST');
check('saving junk is a bad request', $st === 400);
[$st, $b] = igp_handle('save', ['settings' => '{"poll_seconds":5}'], 'POST');
check('saving a good value works and is kept', $st === 200 && igp_load_settings()['poll_seconds'] === 5);
[$st, $b] = igp_handle('attach', ['file' => '../../etc/passwd'], 'POST');
check('attach with a bad name is refused through the API too', $st === 422 && $b['ok'] === false);
[$st, $b] = igp_handle('state', [], 'GET');
check('the state lists the GPU and the selected one', $b['selected'] === 'card1' && count($b['gpus']) === 1);
check('the answers contain no file system paths', strpos(json_encode(igp_handle('telemetry', ['gpu' => 'card1'], 'GET')[1]), $root) === false && strpos(json_encode($b), $root) === false);

/* ---- sharing intel_gpu_top with other plugins */
$link = "$root/usr-bin/intel_gpu_top"; @mkdir(dirname($link), 0777, true);
check('sharing is off until it is switched on', igp_default_settings()['share_igt'] === false && igp_share_state() === 'none');
check('with no bundled copy no link is made', igp_share_apply(true) === 'none' && !is_link($link));
put(igp_bundled_igt(), "#!/bin/sh\n");
check('switching it on links our copy', igp_share_apply(true) === 'shared' && readlink($link) === igp_bundled_igt());
check('...and doing it again changes nothing', igp_share_apply(true) === 'shared');
check('switching it off removes the link', igp_share_apply(false) === 'none' && !is_link($link));
put($link, "another plugin's copy\n");
check("another plugin's copy is never replaced", igp_share_apply(true) === 'other' && file_get_contents($link) === "another plugin's copy\n");
check('...or removed', igp_share_apply(false) === 'other' && is_file($link));
unlink($link); symlink("$root/elsewhere", $link);
check("someone else's link is left alone, even a broken one", igp_share_apply(true) === 'other' && igp_share_apply(false) === 'other' && readlink($link) === "$root/elsewhere");
unlink($link);
[$st, $b] = igp_handle('save', ['settings' => '{"share_igt":true}'], 'POST');
check('saving the setting applies it at once', $st === 200 && $b['share'] === 'shared' && is_link($link));
[$st, $b] = igp_handle('save', ['settings' => '{"share_igt":false}'], 'POST');
check('...both ways', $b['share'] === 'none' && !is_link($link));

igp_rmtree($root);
finish('igp');
