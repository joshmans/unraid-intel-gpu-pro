<?php
/* Markup for the Settings page; the behaviour lives in js/igp.js. */
$igpBase = '/plugins/intel-gpu-pro';
$igpDir  = dirname(__DIR__);
$igpVer  = fn(string $f) => @filemtime("$igpDir/$f") ?: 0;
$igpCsrf = $GLOBALS['var']['csrf_token'] ?? '';
?>
<link rel="stylesheet" href="<?= $igpBase ?>/css/igp.css?v=<?= $igpVer('css/igp.css') ?>">
<div id="igp-app" class="igp-root" data-api="<?= $igpBase ?>/include/api.php" data-csrf="<?= htmlspecialchars($igpCsrf) ?>">
  <noscript>Intel GPU Pro needs JavaScript.</noscript>
</div>
<script src="<?= $igpBase ?>/js/igp.js?v=<?= $igpVer('js/igp.js') ?>"></script>
