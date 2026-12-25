<?php
/* Tiny test kit: check(), temp dirs, and a made-up /sys, /proc and Docker folder to run against. */
define('IGP_NO_DISPATCH', 1);
require_once __DIR__ . '/../source/usr/local/emhttp/plugins/intel-gpu-pro/include/api.php';

$GLOBALS['igp_fail'] = 0;
$GLOBALS['igp_pass'] = 0;

function check(string $label, bool $ok, string $detail = ''): void {
    if ($ok) { $GLOBALS['igp_pass']++; return; }
    $GLOBALS['igp_fail']++;
    echo "FAIL: $label" . ($detail !== '' ? "\n      $detail" : '') . "\n";
}
function finish(string $name): void {
    echo "$name: {$GLOBALS['igp_pass']} passed, {$GLOBALS['igp_fail']} failed\n";
    exit($GLOBALS['igp_fail'] ? 1 : 0);
}
function igp_tmpdir(): string {
    $d = sys_get_temp_dir() . '/igp-test-' . bin2hex(random_bytes(4));
    mkdir($d, 0777, true);
    return $d;
}
function igp_rmtree(string $d): void {
    if (!file_exists($d) && !is_link($d)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        ($f->isDir() && !$f->isLink()) ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($d);
}
function fixture(string $name): string { return (string)file_get_contents(__DIR__ . "/fixtures/$name"); }
function put(string $path, string $content): void { @mkdir(dirname($path), 0777, true); file_put_contents($path, $content); }

/** A server with an Arc A310 as card1 (and the BMC's card0), laid out like the real /sys. Returns the root. */
function make_server(string $root, string $pci = '0000:85:00.0'): void {
    igp_rmtree("$root/sys");
    $dev = "$root/sys/devices/pci0000:80/$pci";
    put("$dev/vendor", "0x8086\n"); put("$dev/device", "0x56a6\n");
    put("$dev/current_link_speed", "2.5 GT/s PCIe\n"); put("$dev/current_link_width", "1\n");
    put("$dev/max_link_speed", "8.0 GT/s PCIe\n"); put("$dev/max_link_width", "8\n");
    put("$dev/drm/renderD128/dev", "226:128\n"); put("$dev/drm/card1/dev", "226:1\n");
    put("$dev/hwmon/hwmon11/name", "i915\n"); put("$dev/hwmon/hwmon11/temp1_input", "33000\n");
    put("$dev/hwmon/hwmon11/fan1_input", "2787\n"); put("$dev/hwmon/hwmon11/energy1_input", "25372933182739\n");
    put("$dev/hwmon/hwmon11/power1_max", "31250000\n");
    mkdir("$root/sys/bus/pci/drivers/i915", 0777, true);
    symlink("../../../../bus/pci/drivers/i915", "$dev/driver");
    mkdir("$root/sys/class/drm/card1", 0777, true);
    symlink($dev, "$root/sys/class/drm/card1/device");
    foreach (['gt_cur_freq_mhz' => 600, 'gt_act_freq_mhz' => 0, 'gt_min_freq_mhz' => 300, 'gt_max_freq_mhz' => 2450, 'gt_RP0_freq_mhz' => 2450] as $k => $v) put("$root/sys/class/drm/card1/$k", "$v\n");
    // the BMC's own graphics, which must be ignored
    $bmc = "$root/sys/devices/pci0000:00/0000:0b:00.0";
    put("$bmc/vendor", "0x1a03\n"); put("$bmc/device", "0x2000\n");
    mkdir("$root/sys/class/drm/card0", 0777, true);
    symlink($bmc, "$root/sys/class/drm/card0/device");
}

function set_env(string $root): void {
    putenv("IGP_SYS=$root/sys"); putenv("IGP_PROC=$root/proc"); putenv("IGP_DOCKER_DIR=$root/docker");
    putenv("IGP_TEMPLATES=$root/templates"); putenv("IGP_CACHE=$root/cache"); putenv("IGP_CONFIG=$root/cfg/config.json");
    putenv("IGP_PLUGIN_DIR=$root/plugin"); putenv("IGP_SHARE=$root/usr-bin/intel_gpu_top");
    putenv("IGP_LSPCI=$root/lspci"); putenv('IGP_IGT');
    put("$root/lspci", "#!/bin/sh\necho '85:00.0 \"VGA compatible controller\" \"Intel Corporation\" \"DG2 [Arc A310]\" -r05 -p00 \"Sparkle Computer Co., Ltd.\" \"A380 ECO\"'\n");
    chmod("$root/lspci", 0755);
}

/** A stand-in for intel_gpu_top: prints a fixture and counts how many times it was started. */
function fake_igt(string $root, string $fixture): string {
    $p = "$root/fake_igt";
    put($p, "#!/bin/sh\necho x >> '$root/igt.runs'\ncat '" . __DIR__ . "/fixtures/$fixture'\n");
    chmod($p, 0755);
    return $p;
}
