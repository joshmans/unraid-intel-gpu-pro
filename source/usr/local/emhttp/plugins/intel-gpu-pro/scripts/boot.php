<?php
/* Run when the plugin is installed, which Unraid does at every boot: loads the Intel graphics driver if nothing has,
 * and opens up /dev/dri for containers. Each step can be switched off in the settings. */
require_once __DIR__ . '/../include/lib.php';

function igp_log(string $m): void {
    echo "Intel GPU Pro: $m\n";
    @exec('logger -t intel-gpu-pro ' . escapeshellarg($m) . ' 2>/dev/null');
}

$s = igp_load_settings();
if ($s['load_driver']) {
    $plan = igp_driver_plan();
    if ($plan['action'] === 'modprobe') {
        $cmd = 'modprobe ' . implode(' ', array_map('escapeshellarg', $plan['args'])) . ' 2>&1';
        exec($cmd, $out, $rc);
        if ($rc !== 0) {
            // a driver that does not know the force_probe option for this kernel is retried plainly
            exec('modprobe i915 2>&1', $out2, $rc);
        }
        igp_log($rc === 0 ? 'loaded the Intel graphics driver (' . $plan['reason'] . ')' : 'could not load the Intel graphics driver: ' . implode(' ', $out));
        for ($i = 0; $i < 10 && !glob('/dev/dri/card*'); $i++) sleep(1);
    } else {
        echo "Intel GPU Pro: driver left alone (" . $plan['reason'] . ")\n";
    }
}
// only touches the system command when the setting is on, or to take our own link away
if (igp_share_apply($s['share_igt']) === 'shared') echo "Intel GPU Pro: intel_gpu_top is available to other plugins\n";
if ($s['fix_permissions']) {
    $changed = igp_fix_dri_permissions();
    if ($changed) igp_log('opened up ' . implode(', ', $changed) . ' for containers');
}
