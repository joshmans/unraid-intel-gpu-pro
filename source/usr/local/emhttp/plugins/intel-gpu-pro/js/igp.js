/* Intel GPU Pro: the Settings page (#igp-app) and the Dashboard tile (#igp-tile). Anything that came from the server
 * is put on the page as text, never as markup. */
(function () {
  'use strict';

  function el(tag, cls, text) {
    var e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text !== undefined && text !== null) e.textContent = text;
    return e;
  }
  function clear(n) { while (n.firstChild) n.removeChild(n.firstChild); }
  function fmtBytes(n) {
    if (!n) return '0 MB';
    var mb = n / 1048576;
    return mb >= 1024 ? (mb / 1024).toFixed(1) + ' GB' : Math.round(mb) + ' MB';
  }
  function fmtMhz(n) { return n === null || n === undefined ? '--' : (n >= 1000 ? (n / 1000).toFixed(2) + ' GHz' : Math.round(n) + ' MHz'); }
  function pct(n) { return n === null || n === undefined ? '--' : Math.round(n) + '%'; }
  function clamp(n) { return Math.max(0, Math.min(100, n || 0)); }

  var ARC = 150.8; // three quarters of a circle of radius 32
  function setRing(id, value, text, level) {
    var ring = document.getElementById('igp-' + id + '-ring'), val = document.getElementById('igp-' + id + '-val');
    if (ring) {
      ring.style.strokeDashoffset = String(ARC * (1 - clamp(value) / 100));
      ring.setAttribute('class', 'igp-ring-fg' + (level ? ' igp-' + level : ''));
    }
    if (val) val.textContent = text;
  }
  function tempLevel(c) { return c === null || c === undefined ? '' : (c >= 85 ? 'hot' : c >= 75 ? 'warm' : ''); }
  function videoBusy(d) {
    var m = null;
    (d.engines || []).forEach(function (e) { if (/^video$/i.test(e.name)) m = Math.max(m === null ? 0 : m, e.busy); });
    return m;
  }

  function api() { var t = document.getElementById('igp-app') || document.getElementById('igp-tile'); return t.getAttribute('data-api'); }
  function csrf() { var t = document.getElementById('igp-app'); return t ? t.getAttribute('data-csrf') : ''; }
  function getJson(params) {
    return fetch(api() + '?' + new URLSearchParams(params), { cache: 'no-store', credentials: 'same-origin' }).then(function (r) { return r.json(); });
  }
  function postJson(action, data) {
    var body = new URLSearchParams(Object.assign({ action: action, csrf_token: csrf() }, data || {}));
    return fetch(api(), { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) {
      return r.json().then(function (j) { return { ok: r.ok, body: j }; });
    });
  }

  /* polls while the page is on screen, and not while the tab is hidden */
  function poll(seconds, fn) {
    var timer = null, busy = false;
    function tick() {
      if (document.hidden || busy) return;
      busy = true;
      fn().then(function () { busy = false; }, function () { busy = false; });
    }
    function start() { if (!timer) { tick(); timer = setInterval(tick, seconds * 1000); } }
    function stop() { if (timer) { clearInterval(timer); timer = null; } }
    document.addEventListener('visibilitychange', function () { document.hidden ? stop() : start(); });
    start();
  }

  /* ------------------------------------------------------------ the tile */
  function initTile() {
    var blocks = Array.prototype.slice.call(document.querySelectorAll('#igp-tile .igp-tile-gpu'));
    getJson({ action: 'state' }).then(function (s) {
      blocks.forEach(function (b) { tileBlock(b, blocks.length === 1, (s.settings && s.settings.poll_seconds) || 3); });
    });
  }
  function tileBlock(block, only, seconds) {
    var k = block.getAttribute('data-key'), want = block.getAttribute('data-gpu');
    var line = document.getElementById('igp-' + k + '-line'), users = document.getElementById('igp-' + k + '-users');
    var title = only ? document.getElementById('igp-t-name') : null;
    poll(seconds, function () {
      return getJson(want ? { action: 'telemetry', gpu: want } : { action: 'telemetry' }).then(function (d) {
        if (!d.gpu) { (title || line).textContent = 'No Intel GPU found'; return; }
        if (title) title.textContent = d.gpu.name;
        setRing(k + '-load', d.load || 0, pct(d.load));
        var v = videoBusy(d);
        setRing(k + '-video', v || 0, pct(v));
        setRing(k + '-temp', d.temp_c || 0, d.temp_c === null ? '--' : Math.round(d.temp_c) + '\u00b0', tempLevel(d.temp_c));
        setRing(k + '-power', d.power_w !== null && d.power_limit_w ? d.power_w / d.power_limit_w * 100 : (d.power_w || 0),
                d.power_w === null ? '--' : Math.round(d.power_w) + 'W');
        var bits = [fmtMhz(d.freq.actual)];
        if (d.fan_rpm) bits.push('fan ' + d.fan_rpm + ' rpm');
        line.textContent = bits.join(' \u00b7 ');
        clear(users);
        (d.groups || []).slice(0, 3).forEach(function (g) {
          var row = el('div', 'igp-user');
          row.appendChild(el('span', 'igp-user-name', g.name));
          row.appendChild(el('span', 'igp-user-val', pct(g.busy)));
          users.appendChild(row);
        });
        if (!(d.groups || []).length) users.appendChild(el('div', 'igp-user igp-dim', 'Nothing is using the GPU'));
      });
    });
  }

  /* ------------------------------------------------------------ the page */
  function ringBox(id, label) {
    var box = el('div', 'igp-ring-item');
    var wrap = el('div', 'igp-ring-box');
    wrap.innerHTML = '<svg viewBox="0 0 80 80"><circle class="igp-ring-bg" cx="40" cy="40" r="32"></circle>' +
      '<circle id="igp-' + id + '-ring" class="igp-ring-fg" cx="40" cy="40" r="32"></circle></svg>';
    var val = el('div', 'igp-ring-val', '--');
    val.id = 'igp-' + id + '-val';
    wrap.appendChild(val);
    box.appendChild(wrap);
    box.appendChild(el('div', 'igp-ring-lbl', label));
    return box;
  }
  function section(title) {
    var s = el('div', 'igp-card');
    s.appendChild(el('div', 'igp-card-title', title));
    return s;
  }
  function pill(text, cls) { return el('span', 'igp-pill' + (cls ? ' igp-' + cls : ''), text); }

  /* The live, engines and "using it" cards for one GPU. With `many`, each GPU gets its own, under its name. */
  function gpuPanel(key, many, head) {
    var history = [];
    var ui = { sub: head.sub, pills: head.pills };
    var root = el('div', 'igp-panel');
    var id = function (n) { return key + n; };
    if (many) {
      var h = el('div', 'igp-head'), col = el('div');
      ui.sub = el('div', 'igp-card-title', 'Looking for the GPU...'); col.appendChild(ui.sub);
      ui.pills = el('div', 'igp-pills'); h.appendChild(col); h.appendChild(ui.pills); root.appendChild(h);
    }
    ui.warn = el('div', 'igp-warn'); ui.warn.style.display = 'none'; root.appendChild(ui.warn);

    var rings = section('Live');
    var rrow = el('div', 'igp-rings');
    [['load', 'GPU load'], ['video', 'Video'], ['freq', 'Clock'], ['temp', 'Temp'], ['power', 'Power']].forEach(function (r) { rrow.appendChild(ringBox(id(r[0]), r[1])); });
    rings.appendChild(rrow);
    ui.facts = el('div', 'igp-facts'); rings.appendChild(ui.facts);
    ui.spark = el('div', 'igp-spark'); rings.appendChild(ui.spark);
    root.appendChild(rings);

    var eng = section('Engines');
    ui.engines = el('div', 'igp-engines'); eng.appendChild(ui.engines);
    root.appendChild(eng);

    var use = section('Using the GPU right now');
    ui.groups = el('div', 'igp-groups'); use.appendChild(ui.groups);
    root.appendChild(use);

    function renderTelemetry(d) {
      if (!d.gpu) { ui.sub.textContent = 'No Intel GPU was found on this server.'; showWarn(d.warnings); return; }
      ui.sub.textContent = d.gpu.name + ' \u00b7 ' + d.gpu.pci;
      clear(ui.pills);
      ui.pills.appendChild(pill('Driver: ' + d.gpu.driver, 'ok'));
      ui.pills.appendChild(pill(d.gpu.integrated ? 'Integrated' : 'Discrete'));
      if (d.link && d.link.speed) ui.pills.appendChild(pill('PCIe ' + d.link.speed.replace(/ GT\/s.*/, '') + ' GT/s x' + (d.link.width || '?')));
      showWarn(d.warnings);

      setRing(key + 'load', d.load || 0, pct(d.load));
      var v = videoBusy(d); setRing(key + 'video', v || 0, pct(v));
      setRing(key + 'freq', d.freq.max ? (d.freq.actual || 0) / d.freq.max * 100 : 0, d.freq.actual === null ? '--' : Math.round(d.freq.actual));
      setRing(key + 'temp', d.temp_c || 0, d.temp_c === null ? '--' : Math.round(d.temp_c) + '\u00b0', tempLevel(d.temp_c));
      setRing(key + 'power', d.power_w !== null && d.power_limit_w ? d.power_w / d.power_limit_w * 100 : (d.power_w || 0), d.power_w === null ? '--' : Math.round(d.power_w) + 'W');

      clear(ui.facts);
      var facts = [['Clock', fmtMhz(d.freq.actual) + ' of ' + fmtMhz(d.freq.max)], ['Asked for', fmtMhz(d.freq.requested)],
                   ['Idle (RC6)', pct(d.rc6)], ['Fan', d.fan_rpm ? d.fan_rpm + ' rpm' : '--'],
                   ['Power', d.power_w === null ? '--' : d.power_w + ' W' + (d.power_limit_w ? ' of ' + d.power_limit_w + ' W' : '')]];
      facts.forEach(function (f) { var c = el('div', 'igp-fact'); c.appendChild(el('span', 'igp-fact-k', f[0])); c.appendChild(el('span', 'igp-fact-v', f[1])); ui.facts.appendChild(c); });

      history.push(d.load || 0); if (history.length > 60) history.shift();
      drawSpark();

      clear(ui.engines);
      (d.engines || []).forEach(function (e) {
        var row = el('div', 'igp-bar-row');
        row.appendChild(el('span', 'igp-bar-name', e.name));
        var bar = el('div', 'igp-bar'), fill = el('div', 'igp-bar-fill'); fill.style.width = clamp(e.busy) + '%'; bar.appendChild(fill);
        row.appendChild(bar); row.appendChild(el('span', 'igp-bar-val', pct(e.busy)));
        ui.engines.appendChild(row);
      });
      if (!(d.engines || []).length) ui.engines.appendChild(el('div', 'igp-dim', 'Engine load is not available.'));

      clear(ui.groups);
      var groups = d.groups || [];
      if (!groups.length) ui.groups.appendChild(el('div', 'igp-dim', 'Nothing is using the GPU.'));
      else {
        var tbl = el('table', 'igp-table'), hd = el('tr');
        ['What', 'Load', 'Engines', 'GPU memory', 'Processes'].forEach(function (h) { hd.appendChild(el('th', null, h)); });
        tbl.appendChild(hd);
        groups.forEach(function (g) {
          var tr = el('tr'), n = el('td'); n.appendChild(el('span', 'igp-strong', g.name)); n.appendChild(pill(g.kind === 'container' ? 'container' : 'server'));
          tr.appendChild(n); tr.appendChild(el('td', null, pct(g.busy)));
          tr.appendChild(el('td', null, Object.keys(g.engines).filter(function (k) { return g.engines[k] > 0; }).map(function (k) { return k + ' ' + pct(g.engines[k]); }).join(', ') || 'idle'));
          tr.appendChild(el('td', null, fmtBytes(g.mem_local + g.mem_system)));
          tr.appendChild(el('td', null, g.processes.map(function (p) { return p.name; }).filter(function (x, i, a) { return a.indexOf(x) === i; }).join(', ')));
          tbl.appendChild(tr);
        });
        ui.groups.appendChild(tbl);
      }
    }
    function showWarn(w) {
      ui.warn.style.display = w && w.length ? '' : 'none';
      ui.warn.textContent = (w || []).join(' ');
    }
    function drawSpark() {
      clear(ui.spark);
      if (history.length < 2) return;
      var w = 600, h = 50, step = w / 59, pts = history.map(function (v, i) { return ((60 - history.length + i) * step).toFixed(1) + ',' + (h - clamp(v) / 100 * (h - 4) - 2).toFixed(1); }).join(' ');
      ui.spark.innerHTML = '<svg viewBox="0 0 ' + w + ' ' + h + '" preserveAspectRatio="none"><polyline points="' + pts + '"></polyline></svg>';
    }

    return { root: root, render: renderTelemetry };
  }

  function initApp() {
    var app = document.getElementById('igp-app');
    var ui = {};

    var head = el('div', 'igp-head');
    var title = el('div', 'igp-title', 'Intel GPU Pro');
    ui.sub = el('div', 'igp-sub', 'Looking for the GPU...');
    var tcol = el('div'); tcol.appendChild(title); tcol.appendChild(ui.sub);
    head.appendChild(tcol);
    ui.pills = el('div', 'igp-pills');
    head.appendChild(ui.pills);
    app.appendChild(head);

    ui.panels = el('div'); app.appendChild(ui.panels);

    var help = section('Docker apps');
    help.appendChild(el('div', 'igp-note', 'Adds the GPU to a container\u2019s template (a backup is kept). After adding it, open the container in the Docker tab, choose Edit and press Apply so Unraid recreates it.'));
    ui.templates = el('div', 'igp-templates'); help.appendChild(ui.templates);
    ui.msg = el('div', 'igp-msg'); help.appendChild(ui.msg);
    app.appendChild(help);

    var set = section('Settings');
    ui.settings = el('div', 'igp-settings'); set.appendChild(ui.settings);
    app.appendChild(set);

    function renderTemplates(list) {
      clear(ui.templates);
      if (!list.length) { ui.templates.appendChild(el('div', 'igp-dim', 'No Docker templates were found. Containers made with Compose are not listed here.')); return; }
      var shown = list.filter(function (t) { return t.app || t.template_has_gpu || t.running_has_gpu; });
      var others = list.length - shown.length;
      shown.forEach(function (t) {
        var row = el('div', 'igp-trow'), main = el('div', 'igp-tmain');
        var nm = el('div'); nm.appendChild(el('span', 'igp-strong', t.name)); if (t.app) nm.appendChild(pill(t.app));
        if (t.running) nm.appendChild(pill('running', 'ok'));
        if (t.running_has_gpu) nm.appendChild(pill('has the GPU', 'ok'));
        else if (t.template_has_gpu) nm.appendChild(pill(t.needs_apply ? 'added, needs Apply' : 'added', 'warn'));
        main.appendChild(nm);
        if (t.tip) main.appendChild(el('div', 'igp-tip', t.tip));
        row.appendChild(main);
        var btn = null;
        if (!t.template_has_gpu && !t.running_has_gpu) { btn = el('button', 'igp-btn', 'Add Intel GPU'); btn.onclick = function () { act('attach', t.file, btn); }; }
        else if (t.has_backup) { btn = el('button', 'igp-btn igp-btn-quiet', 'Undo'); btn.onclick = function () { act('restore', t.file, btn); }; }
        if (btn) row.appendChild(btn);
        ui.templates.appendChild(row);
      });
      if (others) ui.templates.appendChild(el('div', 'igp-dim', others === 1 ? '1 other container is not a known GPU app and is not listed.' : others + ' other containers are not known GPU apps and are not listed.'));
    }
    function act(action, file, btn) {
      btn.disabled = true;
      postJson(action, { file: file }).then(function (r) {
        ui.msg.textContent = r.body.message || r.body.error || '';
        ui.msg.className = 'igp-msg ' + (r.ok ? 'igp-msg-ok' : 'igp-msg-bad');
        if (r.body.templates) renderTemplates(r.body.templates); else btn.disabled = false;
      }, function () { btn.disabled = false; ui.msg.textContent = 'Could not reach the server.'; ui.msg.className = 'igp-msg igp-msg-bad'; });
    }

    function renderSettings(state) {
      clear(ui.settings);
      var s = state.settings;
      function row(label, control) { var r = el('div', 'igp-set-row'); r.appendChild(el('label', null, label)); r.appendChild(control); ui.settings.appendChild(r); }
      var poll = el('select');
      [2, 3, 5, 10, 30].forEach(function (n) { var o = el('option', null, 'every ' + n + ' seconds'); o.value = String(n); if (n === s.poll_seconds) o.selected = true; poll.appendChild(o); });
      row('Update the page', poll);
      var gpu = el('select'); var any = el('option', null, 'Automatic'); any.value = ''; gpu.appendChild(any);
      state.gpus.forEach(function (g) { var o = el('option', null, g.name + ' (' + g.id + ')'); o.value = g.id; if (g.id === s.gpu) o.selected = true; gpu.appendChild(o); });
      row('GPU to show', gpu);
      var tile = el('input'); tile.type = 'checkbox'; tile.checked = !!s.tile;
      row('Show the Dashboard tile', tile);
      var both = el('input'); both.type = 'checkbox'; both.checked = !!s.show_all;
      if (state.gpus.length > 1) row('Show every Intel GPU', both);
      var drv = el('input'); drv.type = 'checkbox'; drv.checked = !!s.load_driver;
      row('Load the Intel driver at boot', drv);
      var perm = el('input'); perm.type = 'checkbox'; perm.checked = !!s.fix_permissions;
      row('Let containers use /dev/dri', perm);
      var share = el('input'); share.type = 'checkbox'; share.checked = !!s.share_igt;
      row('Let other plugins use intel_gpu_top', share);
      var shareNote = el('div', 'igp-dim');
      function describeShare(st) {
        shareNote.textContent = 'For GPU Statistics and others that run intel_gpu_top by name. Adds /usr/bin/intel_gpu_top, only when nothing else provides it. ' +
          (st === 'shared' ? 'Now: shared from this plugin.' : st === 'other' ? 'Now: another copy is installed and is being left alone.' : 'Now: not available to other plugins.');
      }
      describeShare(state.share); ui.settings.appendChild(shareNote);
      ui.settings.appendChild(el('div', 'igp-dim', 'The two boot options run when the server starts: the driver is loaded only if nothing has loaded it, and the GPU\u2019s device files are made usable by containers that do not run as root. Turn them off if another plugin already does this.'));
      var save = el('button', 'igp-btn', 'Save'), note = el('span', 'igp-dim');
      save.onclick = function () {
        save.disabled = true;
        postJson('save', { settings: JSON.stringify({ poll_seconds: parseInt(poll.value, 10), gpu: gpu.value, tile: tile.checked, show_all: both.checked, load_driver: drv.checked, fix_permissions: perm.checked, share_igt: share.checked }) }).then(function (r) {
          save.disabled = false;
          if (r.ok) describeShare(r.body.share);
          if (r.ok && both.checked !== !!s.show_all) { location.reload(); return; }   // the page is built differently
          note.textContent = r.ok ? ' Saved. The Dashboard tile and the boot options change the next time they load or the server starts.' : ' Could not save.';
        }, function () { save.disabled = false; note.textContent = ' Could not reach the server.'; });
      };
      var last = el('div', 'igp-set-row'); last.appendChild(save); last.appendChild(note); ui.settings.appendChild(last);
      ui.settings.appendChild(el('div', 'igp-dim', 'Version ' + state.version + (state.igt.present ? '' : ' \u00b7 intel_gpu_top was not found')));
    }

    getJson({ action: 'state' }).then(function (state) {
      renderSettings(state);
      getJson({ action: 'templates' }).then(function (t) { renderTemplates(t.templates || []); });
      var many = !!state.settings.show_all && state.gpus.length > 1;
      var list = many ? state.gpus.slice().sort(function (a, b) { return (a.integrated ? 1 : 0) - (b.integrated ? 1 : 0); }) : [null];
      if (many) ui.sub.textContent = list.length + ' Intel GPUs';
      list.forEach(function (g, i) {
        var panel = gpuPanel(many ? 'p' + i + '-' : '', many, ui);
        ui.panels.appendChild(panel.root);
        poll(state.settings.poll_seconds || 3, function () { return getJson(g ? { action: 'telemetry', gpu: g.id } : { action: 'telemetry' }).then(panel.render); });
      });
    });
  }

  function boot() {
    if (document.getElementById('igp-app')) initApp();
    if (document.getElementById('igp-tile')) initTile();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
