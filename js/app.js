/* ==========================================================================
   Prompturgy — core
   API client, shared state, routing, overlays, toasts, command palette.
   Every view module registers itself on PC.views[name] with {mount, show}.

   @author  g023 (github.com/g023)
   @license MIT
   ========================================================================== */
/* global jQuery, window, document */

window.PC = (function ($) {
  'use strict';

  var PC = {
    boot: null,          // /?r=boot payload
    views: {},           // name -> { mount(), show(), refresh() }
    view: null,          // current view name
    csrf: '',
    settings: {},
    targets: {},
    facets: {},
    stats: {},
    chips: [],
    dims: [],
    ready: false
  };

  var API = 'api/index.php';
  var inflight = 0;

  /* ------------------------------------------------------------------ *
   * Small helpers
   * ------------------------------------------------------------------ */

  function esc(s) {
    return String(s === null || s === undefined ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }
  PC.esc = esc;

  /** Number formatting that never prints "8.00" when "8" will do. */
  PC.num = function (n, dp) {
    if (n === null || n === undefined || isNaN(n)) return '—';
    var v = Number(n);
    if (dp === undefined) dp = 2;
    return String(parseFloat(v.toFixed(dp)));
  };

  PC.bytes = function (b) {
    if (!b) return '0 B';
    var u = ['B', 'KB', 'MB', 'GB'], i = 0;
    while (b >= 1024 && i < u.length - 1) { b /= 1024; i++; }
    return (i === 0 ? b : b.toFixed(1)) + ' ' + u[i];
  };

  /** "3 minutes ago" from a SQLite UTC datetime string. */
  PC.ago = function (s) {
    if (!s) return '';
    var t = Date.parse(String(s).replace(' ', 'T') + 'Z');
    if (isNaN(t)) return s;
    var d = (Date.now() - t) / 1000;
    if (d < 45) return 'just now';
    if (d < 5400) return Math.round(d / 60) + 'm ago';
    if (d < 129600) return Math.round(d / 3600) + 'h ago';
    if (d < 2592000) return Math.round(d / 86400) + 'd ago';
    return new Date(t).toLocaleDateString();
  };

  PC.debounce = function (fn, ms) {
    var t;
    return function () {
      var self = this, args = arguments;
      clearTimeout(t);
      t = setTimeout(function () { fn.apply(self, args); }, ms || 220);
    };
  };

  /** Colour a 0-10 score the same way everywhere. */
  PC.grade = function (v) {
    if (v === null || v === undefined) return { c: 'var(--ink-4)', bg: 'hsl(216 16% 60% / .16)', line: 'var(--line)', word: 'unrated' };
    if (v >= 9) return { c: 'var(--ok)', bg: 'hsl(146 62% 42% / .16)', line: 'hsl(146 62% 42% / .34)', word: 'excellent' };
    if (v >= 7.5) return { c: 'hsl(160 58% 40%)', bg: 'hsl(160 58% 40% / .14)', line: 'hsl(160 58% 40% / .3)', word: 'strong' };
    if (v >= 6) return { c: 'var(--warn)', bg: 'hsl(35 92% 50% / .15)', line: 'hsl(35 92% 50% / .32)', word: 'workable' };
    if (v >= 4) return { c: 'hsl(20 84% 52%)', bg: 'hsl(20 84% 52% / .14)', line: 'hsl(20 84% 52% / .3)', word: 'weak' };
    return { c: 'var(--bad)', bg: 'hsl(4 74% 55% / .15)', line: 'hsl(4 74% 55% / .32)', word: 'poor' };
  };

  PC.copy = function (text, label) {
    var done = function () { PC.toast(label || 'Copied to the clipboard.', { kind: 'ok' }); };
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(done, function () { fallback(); });
    } else { fallback(); }
    function fallback() {
      var $t = $('<textarea>').val(text).css({ position: 'fixed', opacity: 0 }).appendTo('body');
      $t[0].select();
      try { document.execCommand('copy'); done(); } catch (e) { PC.toast('Could not copy.', { kind: 'bad' }); }
      $t.remove();
    }
  };

  /* ------------------------------------------------------------------ *
   * API
   * ------------------------------------------------------------------ */

  function progress(on) {
    inflight += on ? 1 : -1;
    if (inflight < 0) inflight = 0;
    var $p = $('#progress');
    if (inflight > 0) {
      $p.addClass('on').css('width', '70%');
      $('#st-dot').addClass('busy');
    } else {
      $p.css('width', '100%');
      $('#st-dot').removeClass('busy');
      setTimeout(function () { if (inflight === 0) $p.removeClass('on').css('width', 0); }, 200);
    }
  }

  /**
   * Every call returns a promise of the `data` field. Failures reject with an
   * Error carrying .status and .payload so callers can be specific.
   */
  PC.api = function (route, params, opts) {
    opts = opts || {};
    var post = opts.post === true || opts.post === undefined && !!params && opts.get !== true;
    // Reads are GET, writes are POST. Routes that mutate are named explicitly.
    if (opts.post === undefined) post = /\.(save|delete|rate|flag|fork|assign|restore|reset|vacuum|batch)$|^(ai\.|import$|prompts\.use$)/.test(route);

    // A model call gets a trace nonce and a watcher, so the wait shows its
    // working. ai.spark and ai.offline never reach a model, so they get neither.
    var live = null;
    if (/^ai\./.test(route) && route !== 'ai.spark' && route !== 'ai.offline'
        && PC.settings.live_reasoning !== false && !opts.silent) {
      params = $.extend({}, params || {}, { trace: traceId() });
      live = PC.liveWatch(params.trace, route);
    }

    var url = API + '?r=' + encodeURIComponent(route);
    var cfg = { url: url, dataType: 'json', cache: false };

    if (post) {
      cfg.type = 'POST';
      cfg.contentType = 'application/json; charset=utf-8';
      cfg.data = JSON.stringify($.extend({ csrf: PC.csrf }, params || {}));
      cfg.headers = { 'X-CSRF-Token': PC.csrf };
    } else {
      cfg.type = 'GET';
      cfg.data = flatten(params || {});
    }

    progress(true);
    return $.ajax(cfg).then(function (res) {
      progress(false);
      if (live) live.stop(!!(res && res.ok), res && res.ok ? '' : (res && res.error) || '');
      if (res && res.ok) return res.data;
      var err = new Error((res && res.error) || 'The server refused that request.');
      err.payload = res;
      return $.Deferred().reject(err).promise();
    }, function (xhr) {
      progress(false);
      var msg, payload = null;
      try { payload = JSON.parse(xhr.responseText); } catch (e) { /* not JSON */ }
      if (payload && payload.error) msg = payload.error;
      else if (xhr.status === 0) msg = 'No response from the server. Is Apache still running?';
      else msg = 'HTTP ' + xhr.status + ' — ' + (xhr.statusText || 'request failed');
      if (live) live.stop(false, msg);
      var err = new Error(msg);
      err.status = xhr.status;
      err.payload = payload;
      return $.Deferred().reject(err).promise();
    });
  };

  /** jQuery serialises arrays as a[]=1; the API reads plain repeated keys fine,
   *  but objects need JSON. Flatten one level for GET. */
  function flatten(o) {
    var out = {};
    $.each(o, function (k, v) {
      if (v === null || v === undefined || v === '') return;
      if ($.isPlainObject(v)) out[k] = JSON.stringify(v);
      else out[k] = v;
    });
    return out;
  }

  /** Wrap a promise so a button shows a spinner and cannot be double-fired. */
  PC.busy = function ($btn, promise) {
    var $b = $($btn), old = $b.html();
    $b.addClass('is-busy').prop('disabled', true);
    if (!$b.find('.ico').length) $b.prepend('<span class="ico">◌</span> ');
    return promise.always(function () {
      $b.removeClass('is-busy').prop('disabled', false).html(old);
    });
  };

  PC.veil = function (on, label) {
    $('#veil').toggleClass('on', !!on);
    if (label) $('#veil-label').text(label);
  };

  /** Uniform failure handling: toast the message, log the detail. */
  PC.oops = function (title) {
    return function (err) {
      var msg = (err && err.message) || String(err);
      PC.toast(msg, { kind: 'bad', title: title || 'That did not work' });
      if (err && err.payload && err.payload.data && window.console) {
        console.warn('[Prompturgy]', title, err.payload.data);
      }
    };
  };

  /* ------------------------------------------------------------------ *
   * Live reasoning
   *
   * A model call is one long blocking request, so nothing can come back down
   * it until it is finished. Instead the browser mints a trace nonce, sends it
   * with the request, and polls a second cheap endpoint that reads what the
   * server has written about the call so far. The wait stops being a spinner
   * and becomes the model thinking out loud.
   *
   * The poller stops when the *request* settles, not when the trace says it is
   * done — a call that fails over to the second provider opens a fresh trace
   * under the same nonce, and the dock should follow it there.
   * ------------------------------------------------------------------ */

  var LIVE_POLL_MS = 550;

  /** Human words for the phases the server reports. */
  var PHASES = {
    waiting:   'Waiting for the model',
    sending:   'Sending the request',
    thinking:  'Thinking',
    searching: 'Searching the web',
    writing:   'Writing the answer',
    done:      'Finished',
    failed:    'Failed'
  };

  var OPS = {
    'ai.enhance': 'Rewriting', 'ai.conjure': 'Conjuring', 'ai.rate': 'Grading',
    'ai.rate.batch': 'Grading a batch', 'ai.classify': 'Classifying',
    'ai.variations': 'Making variations', 'ai.blend': 'Blending',
    'ai.retarget': 'Retargeting', 'ai.negatives': 'Writing negatives',
    'ai.critique': 'Critiquing', 'ai.scout': 'Researching',
    'ai.scout.ask': 'Reading up on it'
  };

  function traceId() {
    return 'tr' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
  }

  function $dock() {
    var $d = $('#live-dock');
    if ($d.length) return $d;
    $d = $(
      '<aside id="live-dock" class="live-dock" hidden aria-live="polite">'
      + '<header><span class="live-dot"></span><b id="live-op">Working</b>'
      + '<span class="badge" id="live-model"></span><span class="grow"></span>'
      + '<span class="tiny dimmer" id="live-time"></span>'
      + '<button class="btn sm ghost" id="live-fold" title="Collapse">–</button></header>'
      + '<div class="live-inner">'
      + '<div class="live-phase"><span class="live-spin"></span><span id="live-phase">Waiting for the model</span></div>'
      + '<ol class="live-steps" id="live-steps"></ol>'
      + '<div class="live-think" id="live-think"></div>'
      + '<p class="tiny dimmer" id="live-hint">The model has not said anything yet.</p>'
      + '</div></aside>'
    ).appendTo('body');
    $d.on('click', '#live-fold', function () {
      $d.toggleClass('folded');
      $(this).text($d.hasClass('folded') ? '+' : '–');
      dockRoom();
    });
    return $d;
  }

  /**
   * The dock and the toast stack both want the bottom-right corner, and the
   * dock is the one that cannot move — it is tall, it grows as the model
   * thinks, and the reader is watching it. So the toasts are told how much
   * room it is taking and stack above it instead of on top of it.
   */
  function dockRoom() {
    var el = $('#live-dock')[0];
    var h = (el && !el.hidden) ? el.offsetHeight + 10 : 0;
    document.documentElement.style.setProperty('--live-dock-h', h + 'px');
  }

  /**
   * Watch one call. Returns a handle whose stop() the API layer calls when the
   * request settles, whatever the outcome.
   */
  PC.liveWatch = function (trace, route) {
    var $d = $dock().removeClass('folded ok bad').prop('hidden', false);
    var t0 = Date.now(), timer = null, stopped = false, lastSeq = -1, sawAnything = false;

    $('#live-op').text(OPS[route] || 'Working');
    $('#live-model').text('');
    $('#live-phase').text(PHASES.sending);
    $('#live-steps').empty();
    $('#live-think').empty();
    $('#live-hint').prop('hidden', false).text('The model has not said anything yet.');
    $('#live-fold').text('–');
    dockRoom();

    var tick = setInterval(function () {
      $('#live-time').text(((Date.now() - t0) / 1000).toFixed(1) + 's');
    }, 100);

    function poll() {
      if (stopped) return;
      $.ajax({ url: API + '?r=live', data: { trace: trace }, dataType: 'json', cache: false })
        .always(function (res) {
          if (stopped) return;
          if (res && res.ok && res.data) render(res.data);
          timer = setTimeout(poll, LIVE_POLL_MS);
        });
    }

    function render(s) {
      if (s.pending) return;                 // trace file not written yet
      if (s.seq === lastSeq) return;         // nothing new since last poll
      lastSeq = s.seq;

      if (s.model) $('#live-model').text((s.provider || '') + ' · ' + s.model);
      $('#live-phase').text(PHASES[s.phase] || s.phase || '');

      if (s.steps && s.steps.length) {
        $('#live-steps').html(s.steps.map(function (st) {
          var icon = st.kind === 'query' ? '⌕' : st.kind === 'page' ? '⌖' : st.kind === 'error' ? '!' : '·';
          var text = st.url
            ? '<a href="' + esc(st.url) + '" target="_blank" rel="noopener">' + esc(st.text) + '</a>'
            : esc(st.text);
          return '<li class="' + esc(st.kind) + '"><span class="ico">' + icon + '</span>' + text
            + '<span class="at">' + PC.num(st.at, 1) + 's</span></li>';
        }).join(''));
      }

      var think = String(s.reasoning || '');
      if (think) {
        sawAnything = true;
        $('#live-hint').prop('hidden', true);
        var el = $('#live-think')[0];
        // Only stick to the bottom if the reader has not scrolled up to read.
        var pinned = !el || (el.scrollHeight - el.scrollTop - el.clientHeight) < 24;
        $('#live-think').text(think);
        if (pinned && el) el.scrollTop = el.scrollHeight;
      } else if (s.answer) {
        sawAnything = true;
        $('#live-hint').prop('hidden', false)
          .text('This model does not expose its reasoning — writing the answer now.');
      }
      dockRoom();                            // steps and prose both change its height
    }

    // A moment's head start: the trace file cannot exist before the request has
    // reached PHP, and an instant first poll only ever answers "pending".
    timer = setTimeout(poll, 250);

    return {
      trace: trace,
      stop: function (ok, note) {
        if (stopped) return;
        stopped = true;
        clearTimeout(timer);
        clearInterval(tick);
        $d.addClass(ok ? 'ok' : 'bad');
        $('#live-phase').text(ok ? PHASES.done : PHASES.failed);
        if (note) $('#live-hint').prop('hidden', false).text(note);
        // One last look: a non-streaming provider writes everything at the end,
        // and it would be a shame to close the door on it.
        $.ajax({ url: API + '?r=live', data: { trace: trace }, dataType: 'json', cache: false })
          .always(function (res) {
            if (res && res.ok && res.data && !res.data.pending) {
              stopped = false; render(res.data); stopped = true;
            }
            // Hold a moment on anything worth reading; vanish if there was not.
            setTimeout(function () {
              $d.prop('hidden', true);
              dockRoom();
            }, sawAnything || $('#live-steps').children().length ? 1600 : 250);
          });
      }
    };
  };

  /**
   * The keepable version: reasoning attached to a finished answer, folded away
   * until asked for. Used by the Forge's result panel and the run log, so a
   * trace reads the same wherever you meet it.
   */
  PC.reasoningHtml = function (res, opts) {
    opts = opts || {};
    if (PC.settings && PC.settings.show_reasoning === false && !opts.force) return '';

    var think = String((res && res.reasoning) || '');
    var trace = (res && res.trace) || [];
    var steps = trace.filter(function (t) { return t.kind !== 'reasoning' && t.kind !== 'commentary'; });
    if (!think && !steps.length) return '';

    var meta = [];
    if (res.tokens_in) meta.push(res.tokens_in + ' in');
    if (res.tokens_out) meta.push(res.tokens_out + ' out');
    if (res.tokens_cached) meta.push(res.cache_hit + '% cached');
    if (think) meta.push(Math.round(think.length / 4) + ' tk of thinking');

    var html = '<details class="reasoning"><summary>'
      + '<span class="r-ico">◔</span> How the model got there'
      + (meta.length ? ' <span class="tiny dimmer">' + esc(meta.join(' · ')) + '</span>' : '')
      + '</summary><div class="r-body">';

    if (steps.length) {
      html += '<ol class="live-steps">' + steps.map(function (st) {
        var icon = st.kind === 'query' ? '⌕' : st.kind === 'page' ? '⌖' : '·';
        var text = st.url
          ? '<a href="' + esc(st.url) + '" target="_blank" rel="noopener">' + esc(st.text) + '</a>'
          : esc(st.text);
        return '<li class="' + esc(st.kind) + '"><span class="ico">' + icon + '</span>' + text + '</li>';
      }).join('') + '</ol>';
    }
    if (think) html += '<div class="live-think static">' + esc(think) + '</div>';
    return html + '</div></details>';
  };

  /* ------------------------------------------------------------------ *
   * Toasts
   * ------------------------------------------------------------------ */

  PC.toast = function (msg, opts) {
    opts = opts || {};
    var $t = $('<div class="toast"></div>').addClass(opts.kind || '')
      .html((opts.title ? '<div><b>' + esc(opts.title) + '</b><div class="msg">' + esc(msg) + '</div></div>'
                        : '<div class="msg">' + esc(msg) + '</div>'));
    $('#toasts').append($t);
    var ttl = opts.ttl || (opts.kind === 'bad' ? 7000 : 3600);
    setTimeout(function () {
      $t.addClass('out');
      setTimeout(function () { $t.remove(); }, 200);
    }, ttl);
    return $t;
  };

  PC.status = function (msg) { $('#st-msg').text(msg || ''); };

  /* ------------------------------------------------------------------ *
   * Sheet (modal)
   * ------------------------------------------------------------------ */

  /**
   * PC.sheet({title, body, buttons:[{label, kind, action(close)}], wide})
   * `body` may be an HTML string or a jQuery object.
   */
  PC.sheet = function (o) {
    var $s = $('#sheet');
    $('#sheet-title').text(o.title || '');
    $('#sheet-body').empty().append(o.body || '');
    var $f = $('#sheet-foot').empty();

    (o.buttons || [{ label: 'Close' }]).forEach(function (b) {
      $('<button class="btn"></button>')
        .addClass(b.kind || '')
        .text(b.label)
        .on('click', function () {
          if (!b.action) return PC.closeSheet();
          var r = b.action(PC.closeSheet, $('#sheet-body'));
          if (r !== false && !b.keepOpen) PC.closeSheet();
        })
        .appendTo($f);
    });

    $s.toggleClass('wide', !!o.wide).addClass('on');
    $('#scrim').addClass('on');
    setTimeout(function () { $s.find('input,textarea,select').not('[readonly]').first().trigger('focus'); }, 60);
    PC._sheetOpen = true;
    return $('#sheet-body');
  };

  PC.closeSheet = function () {
    $('#sheet').removeClass('on');
    if (!$('#palette').hasClass('on')) $('#scrim').removeClass('on');
    PC._sheetOpen = false;
  };

  /** Confirm dialog that never uses window.confirm (it blocks the extension). */
  PC.confirm = function (title, message, okLabel) {
    var d = $.Deferred();
    PC.sheet({
      title: title,
      body: $('<p></p>').text(message),
      buttons: [
        { label: 'Cancel', action: function () { d.resolve(false); } },
        { label: okLabel || 'Continue', kind: 'primary danger', action: function () { d.resolve(true); } }
      ]
    });
    return d.promise();
  };

  /* ------------------------------------------------------------------ *
   * Routing
   * ------------------------------------------------------------------ */

  PC.go = function (name, arg) {
    if (!PC.views[name]) name = 'forge';
    var v = PC.views[name];
    if (!v.mounted) { v.mount && v.mount(); v.mounted = true; }
    $('.view').removeClass('on');
    $('#view-' + name).addClass('on');
    $('.nav').removeClass('on').filter('[data-view="' + name + '"]').addClass('on');
    PC.view = name;
    if (location.hash !== '#' + name) history.replaceState(null, '', '#' + name);
    v.show && v.show(arg);
    $('#shell').removeClass('rail-open');
  };

  /* ------------------------------------------------------------------ *
   * Command palette
   * ------------------------------------------------------------------ */

  var palCmds = [], palCur = 0, palRows = [];

  PC.command = function (id, label, icon, run, hint) {
    palCmds.push({ id: id, label: label, icon: icon || '›', run: run, hint: hint || '', group: 'Commands' });
  };

  function openPalette() {
    $('#palette').addClass('on');
    $('#scrim').addClass('on');
    $('#pal-q').val('').trigger('focus');
    palRender('');
  }
  function closePalette() {
    $('#palette').removeClass('on');
    if (!PC._sheetOpen) $('#scrim').removeClass('on');
  }
  PC.palette = openPalette;

  function palRender(q) {
    q = (q || '').trim().toLowerCase();
    var rows = [];

    palCmds.forEach(function (c) {
      if (!q || c.label.toLowerCase().indexOf(q) >= 0 || c.id.indexOf(q) >= 0) rows.push(c);
    });

    palRows = rows.slice(0, 40);
    palCur = 0;
    paint();

    // Library search runs a beat later so typing stays instant.
    if (q.length >= 2) {
      PC.api('prompts.search', { q: q, per_page: 8 }, { post: false }).then(function (r) {
        if ($('#pal-q').val().trim().toLowerCase() !== q) return;
        (r.items || []).forEach(function (p) {
          palRows.push({
            id: 'open:' + p.id, label: p.title || '(untitled)', icon: '✦', group: 'Prompts',
            hint: p.target, run: function () { PC.go('forge', p.id); }
          });
        });
        paint();
      });
    }

    function paint() {
      var html = '', group = null;
      palRows.forEach(function (r, i) {
        if (r.group !== group) { group = r.group; html += '<div class="grp">' + esc(group) + '</div>'; }
        html += '<div class="res' + (i === palCur ? ' cur' : '') + '" data-i="' + i + '">'
              + '<span class="ico">' + esc(r.icon) + '</span>'
              + '<span>' + esc(r.label) + '</span>'
              + (r.hint ? '<span class="sub">' + esc(r.hint) + '</span>' : '')
              + '</div>';
      });
      $('#pal-res').html(html || '<div class="grp">Nothing matches</div>');
    }
  }

  function palMove(d) {
    if (!palRows.length) return;
    palCur = (palCur + d + palRows.length) % palRows.length;
    $('#pal-res .res').removeClass('cur').filter('[data-i="' + palCur + '"]').addClass('cur')
      .each(function () { this.scrollIntoView({ block: 'nearest' }); });
  }

  function palRun() {
    var r = palRows[palCur];
    closePalette();
    if (r && r.run) setTimeout(r.run, 40);
  }

  /* ------------------------------------------------------------------ *
   * Theme / chrome
   * ------------------------------------------------------------------ */

  PC.applyLook = function (s) {
    var root = document.documentElement;
    var theme = s.theme || 'light';
    if (theme === 'auto') {
      theme = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    }
    root.setAttribute('data-theme', theme);
    root.setAttribute('data-glass', String(s.glass_intensity === undefined ? 2 : s.glass_intensity));
    // The switch reflects the *setting* (which may be 'auto'), not the resolved
    // theme — otherwise 'auto' would look identical to whichever one it picked.
    $('#theme-switch button').removeClass('on')
      .filter('[data-theme-set="' + (s.theme || 'auto') + '"]').addClass('on');
    if (s.reduce_motion === undefined) root.removeAttribute('data-motion');
    else if (s.reduce_motion) root.setAttribute('data-motion', 'reduced');
    else root.removeAttribute('data-motion');
    if (s.accent) {
      var m = /^#?([0-9a-f]{6})$/i.exec(String(s.accent));
      if (m) {
        var hsl = hexToHsl(m[1]);
        root.style.setProperty('--accent-h', hsl[0]);
        root.style.setProperty('--accent-s', hsl[1] + '%');
        root.style.setProperty('--accent-l', hsl[2] + '%');
      }
    }
  };

  function hexToHsl(hex) {
    var r = parseInt(hex.substr(0, 2), 16) / 255,
        g = parseInt(hex.substr(2, 2), 16) / 255,
        b = parseInt(hex.substr(4, 2), 16) / 255;
    var mx = Math.max(r, g, b), mn = Math.min(r, g, b), h = 0, s = 0, l = (mx + mn) / 2;
    if (mx !== mn) {
      var d = mx - mn;
      s = l > 0.5 ? d / (2 - mx - mn) : d / (mx + mn);
      if (mx === r) h = (g - b) / d + (g < b ? 6 : 0);
      else if (mx === g) h = (b - r) / d + 2;
      else h = (r - g) / d + 4;
      h /= 6;
    }
    return [Math.round(h * 360), Math.round(s * 100), Math.round(l * 100)];
  }
  PC.hexToHsl = hexToHsl;

  PC.setStats = function (s) {
    PC.stats = s || PC.stats;
    $('[data-stat]').each(function () {
      var k = $(this).data('stat');
      var v = PC.stats[k];
      $(this).text(v === undefined ? 0 : v).toggle(v !== undefined);
    });
    $('#st-db').text(PC.bytes(PC.stats.db_bytes || 0) + ' · ' + (PC.stats.prompts || 0) + ' prompts');
  };

  PC.setProvider = function () {
    var s = PC.settings;
    var name = s.provider === 'deepseek'
      ? 'DeepSeek · ' + (s.deepseek_model || '—')
      : 'Ollama · ' + (s.ollama_model || '—');
    $('#st-provider').text(name);
  };

  /** Ping the active provider and colour the status dot. */
  PC.health = function () {
    return PC.api('health', {}, { post: false }).then(function (h) {
      $('#st-dot').removeClass('live down').addClass(h.ok ? 'live' : 'down');
      $('#st-provider').attr('title', h.ok
        ? h.provider + ' is reachable at ' + (h.endpoint || 'its endpoint') + ' (' + (h.latency_ms || 0) + ' ms)'
        : (h.error || 'Not reachable'));
      return h;
    }, function () {
      $('#st-dot').removeClass('live').addClass('down');
    });
  };

  /* ------------------------------------------------------------------ *
   * Shared widgets
   * ------------------------------------------------------------------ */

  /** Star control. onPick(value 0-10) — 5 stars, half-star granularity by click side. */
  PC.stars = function ($el, value, onPick) {
    var v = value === null || value === undefined ? 0 : Number(value);
    var html = '';
    for (var i = 1; i <= 5; i++) {
      var full = v >= i * 2 - 0.5;
      html += '<button type="button" data-v="' + (i * 2) + '" class="' + (full ? 'on' : '') + '" '
            + 'title="' + (i * 2) + ' / 10">' + (full ? '★' : '☆') + '</button>';
    }
    $el.html(html);
    if (onPick) {
      $el.off('click.stars').on('click.stars', 'button', function () {
        onPick(Number($(this).data('v')));
      });
    }
    return $el;
  };

  /** Render a 0-10 pip. */
  PC.pip = function (v, label) {
    var g = PC.grade(v);
    return '<span class="quality-pip" style="--grade:' + g.c + ';--grade-bg:' + g.bg + ';--grade-line:' + g.line + '" '
         + 'title="' + esc(label || '') + '">' + (v === null || v === undefined ? '—' : PC.num(v, 1)) + '</span>';
  };

  /** A <select> of targets. */
  PC.targetOptions = function (selected) {
    var html = '';
    $.each(PC.targets, function (slug, t) {
      html += '<option value="' + esc(slug) + '"' + (slug === selected ? ' selected' : '') + '>' + esc(t.label) + '</option>';
    });
    return html;
  };

  /* ------------------------------------------------------------------ *
   * Boot
   * ------------------------------------------------------------------ */

  PC.start = function () {
    PC.applyLook(window.PC_BOOT || {});
    bindChrome();

    PC.api('boot', {}, { post: false }).then(function (b) {
      PC.boot = b;
      PC.csrf = b.csrf;
      PC.settings = b.settings;
      PC.targets = b.targets;
      PC.facets = b.facets;
      PC.chips = b.chips;
      PC.dims = b.dims;
      PC.setStats(b.stats);
      PC.applyLook(b.settings);
      PC.setProvider();
      PC.ready = true;

      if (!b.fts) {
        PC.toast('SQLite was built without FTS5, so search falls back to LIKE. Everything still works, just slower.',
          { kind: 'warn', title: 'No full-text index', ttl: 9000 });
      }

      registerCommands();
      PC.go((location.hash || '#forge').slice(1));
      PC.health();
      setInterval(PC.health, 60000);
      PC.status('Ready.');
    }, function (err) {
      $('#main').html('<div class="empty"><div class="big">⚠</div><h3>Prompturgy could not start</h3>'
        + '<p>' + esc(err.message) + '</p>'
        + '<p class="tiny">If this is a fresh install, run <code class="mono">php tools/seed.php</code> once from the '
        + 'project directory to create the database.</p></div>');
      $('#st-dot').addClass('down');
    });
  };

  function bindChrome() {
    $('.nav').on('click', function () { PC.go($(this).data('view')); });

    $('.light').on('click', function () {
      var w = $(this).data('light');
      if (w === 'rail') $('#shell').toggleClass('rail-open');
      else if (w === 'zoom') $('#shell').toggleClass('zen');
      else { PC.closeSheet(); closePalette(); }
    });

    PC.setTheme = function (mode) {
      if (['auto', 'light', 'dark'].indexOf(mode) < 0) mode = 'auto';
      PC.settings.theme = mode;
      PC.applyLook(PC.settings);
      if (PC.ready) PC.api('settings.save', { settings: { theme: mode } });
    };

    $('#theme-switch').on('click', 'button', function () {
      PC.setTheme($(this).data('theme-set'));
    });

    $('#omni').on('click keydown', function (e) {
      if (e.type === 'click' || e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openPalette(); }
    });

    $('#scrim').on('click', function () { PC.closeSheet(); closePalette(); });
    $('#sheet-x').on('click', PC.closeSheet);

    $('#pal-q').on('input', function () { palRender($(this).val()); })
      .on('keydown', function (e) {
        if (e.key === 'ArrowDown') { e.preventDefault(); palMove(1); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); palMove(-1); }
        else if (e.key === 'Enter') { e.preventDefault(); palRun(); }
        else if (e.key === 'Escape') { closePalette(); }
      });
    $('#pal-res').on('click', '.res', function () { palCur = Number($(this).data('i')); palRun(); });

    $(document).on('keydown', function (e) {
      var meta = e.metaKey || e.ctrlKey;
      var inField = /^(INPUT|TEXTAREA|SELECT)$/.test((e.target.tagName || '').toUpperCase());

      if (meta && (e.key === 'k' || e.key === 'K')) { e.preventDefault(); openPalette(); return; }
      if (e.key === 'Escape') { PC.closeSheet(); closePalette(); return; }
      if (meta && (e.key === 's' || e.key === 'S')) { e.preventDefault(); $(document).trigger('pc:save'); return; }

      if (!inField && !meta) {
        var order = ['forge', 'library', 'lab', 'wildcards', 'negatives', 'collections', 'scout', 'insight', 'runs'];
        var n = parseInt(e.key, 10);
        if (n >= 1 && n <= order.length) { PC.go(order[n - 1]); }
        else if (e.key === '/') { e.preventDefault(); PC.go('library'); setTimeout(function () { $('#l-q').trigger('focus'); }, 120); }
        else if (e.key === '?') { PC.help(); }
      }
    });

    if (window.matchMedia) {
      window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', function () {
        if (PC.settings.theme === 'auto') PC.applyLook(PC.settings);
      });
    }
  }

  function registerCommands() {
    var views = [
      ['forge', 'Go to Forge', '✦'], ['library', 'Go to Library', '▤'], ['lab', 'Go to Lab', '⚗'],
      ['wildcards', 'Go to Wildcards', '⁂'], ['negatives', 'Go to Negatives', '⊘'],
      ['collections', 'Go to Collections', '◫'], ['scout', 'Go to Insights', '⌖'],
      ['insight', 'Go to Analytics', '◔'],
      ['runs', 'Go to Model runs', '⟲'], ['data', 'Go to Database', '▦'], ['settings', 'Go to Settings', '⚙']
    ];
    views.forEach(function (v) {
      PC.command('go:' + v[0], v[1], v[2], function () { PC.go(v[0]); });
    });

    PC.command('new', 'New prompt', '＋', function () { PC.go('forge'); $(document).trigger('pc:new'); }, '⌘N');
    PC.command('conjure', 'Conjure a prompt with the model', '🜛', function () { PC.go('forge'); $('#f-conjure').trigger('click'); });
    PC.command('roll', 'Roll an offline random prompt', '⚄', function () { PC.go('forge'); $('#f-dice').trigger('click'); });
    PC.command('enhance', 'Enhance the current prompt', '✦', function () { PC.go('forge'); $('#f-enhance').trigger('click'); });
    PC.command('scout', 'Scout a renderer on the open web', '⌖', function () { PC.go('scout'); PC.views.scout.scout(); });
    PC.command('theme', 'Toggle light / dark', '◐', function () { $('.light.green').trigger('click'); });
    PC.command('help', 'Keyboard shortcuts', '⌨', function () { PC.help(); }, '?');
    PC.command('health', 'Check every provider', '⚕', function () {
      PC.api('health.all', {}, { post: false }).then(function (all) {
        var $b = $('<div class="col"></div>');
        $.each(all, function (name, h) {
          var names = (h.models || []).map(function (m) { return m.name; });
          $b.append('<div class="well"><div class="spread"><b>' + esc(name) + '</b>'
            + '<span class="badge ' + (h.ok ? 'ok' : 'bad') + '">' + (h.ok ? (h.latency_ms || 0) + ' ms' : 'down') + '</span></div>'
            + '<div class="tiny dim">' + esc(h.endpoint || '') + (h.error ? ' — ' + esc(h.error) : '') + '</div>'
            + (names.length ? '<div class="tiny dim">' + names.length + ' models: ' + esc(names.slice(0, 6).join(', ')) + '</div>' : '')
            + '</div>');
        });
        PC.sheet({ title: 'Provider health', body: $b });
      }, PC.oops('Health check'));
    });
  }

  PC.help = function () {
    var rows = [
      ['⌘K', 'Command palette — commands and library search'],
      ['1 … 9', 'Jump between sections'],
      ['/', 'Focus the library search box'],
      ['⌘S', 'Save the prompt you are editing'],
      ['⌘↵', 'Rewrite the current prompt with AI'],
      ['⌘⇧N', 'Conjure a brand new prompt'],
      ['⌘R', 'Roll an offline random prompt'],
      ['⌘E', 'Expand a dynamic template'],
      ['Esc', 'Close whatever is open'],
      ['?', 'This list']
    ];
    var html = '<dl class="kv">';
    rows.forEach(function (r) { html += '<dt><kbd>' + esc(r[0]) + '</kbd></dt><dd>' + esc(r[1]) + '</dd>'; });
    html += '</dl>';
    PC.sheet({ title: 'Keyboard', body: html });
  };

  return PC;
}(jQuery));
