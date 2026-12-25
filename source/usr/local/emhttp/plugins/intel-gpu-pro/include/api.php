<?php
/* JSON endpoint for the Settings page and the Dashboard tile. Everything that changes anything is POST only, so
 * Unraid's CSRF check in local_prepend.php always runs before this file does. */
require_once __DIR__ . '/lib.php';

function igp_version(): string {
    $v = igp_read(igp_plugin_dir() . '/VERSION');
    return preg_match('/^[0-9A-Za-z._-]{1,30}$/', $v) ? $v : 'dev';
}

function igp_gpu_summary(array $g): array {
    return ['id' => $g['id'], 'name' => $g['name'], 'pci' => $g['pci'], 'driver' => $g['driver'], 'integrated' => $g['integrated']];
}

/** @return array [http status, body] */
function igp_handle(string $action, array $req, string $method = 'POST'): array {
    $readOnly = ['state', 'telemetry', 'templates'];
    if (!in_array($action, $readOnly, true) && $method !== 'POST') return [405, ['error' => 'POST required']];
    $settings = igp_load_settings();
    $gpus = igp_discover_gpus();

    switch ($action) {
        case 'state':
            $sel = igp_pick_gpu($gpus, (string)$settings['gpu']);
            return [200, [
                'version' => igp_version(), 'settings' => $settings, 'selected' => $sel['id'] ?? null,
                'gpus' => array_map('igp_gpu_summary', $gpus),
                'igt' => ['present' => igp_igt_binary() !== null],
                'share' => igp_share_state(),
            ]];

        case 'telemetry':
            $want = isset($req['gpu']) && is_string($req['gpu']) ? $req['gpu'] : (string)$settings['gpu'];
            $g = igp_pick_gpu($gpus, $want);
            if (!$g) return [200, ['gpu' => null, 'warnings' => ['No Intel GPU was found on this server.']]];
            return [200, igp_telemetry($g)];

        case 'templates':
            return [200, ['templates' => igp_templates_scan()]];

        case 'attach':
        case 'restore':
            $file = is_string($req['file'] ?? null) ? $req['file'] : '';
            [$ok, $msg] = $action === 'attach' ? igp_template_attach($file) : igp_template_restore($file);
            return [$ok ? 200 : 422, ['ok' => $ok, 'message' => $msg, 'templates' => igp_templates_scan()]];

        case 'save':
            $in = json_decode((string)($req['settings'] ?? ''), true);
            if (!is_array($in)) return [400, ['error' => 'bad settings']];
            [$new, $errors] = igp_validate_settings($in, $settings);
            if ($errors) return [422, ['errors' => $errors, 'settings' => $settings]];
            if (!igp_save_settings($new)) return [500, ['error' => 'could not write ' . igp_config_path()]];
            return [200, ['settings' => $new, 'share' => igp_share_apply($new['share_igt'])]];
    }
    return [400, ['error' => 'unknown action']];
}

if (!defined('IGP_NO_DISPATCH')) {
    $igpAction = $_POST['action'] ?? $_GET['action'] ?? 'state';
    try {
        [$igpStatus, $igpBody] = igp_handle((string)$igpAction, $_POST + $_GET, $_SERVER['REQUEST_METHOD'] ?? 'GET');
    } catch (Throwable $e) {
        [$igpStatus, $igpBody] = [500, ['error' => 'something went wrong']];
    }
    http_response_code($igpStatus);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($igpBody, JSON_UNESCAPED_SLASHES);
}
