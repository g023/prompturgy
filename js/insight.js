/* ==========================================================================
   Prompturgy — Insight
   Analytics over the library, and the model-run log.

   @author  g023 (github.com/g023)
   @license MIT
   ========================================================================== */
/* global jQuery, PC */

(function ($) {
  'use strict';

  /* ==================================================================== *
   * Analytics
   * ==================================================================== */

  var I = {};

  I.mount = function () {
    $('#i-refresh').on('click', function () { draw(true); });
    $('#i-body')
      .on('click', '[data-open]', function () { PC.go('forge', Number($(this).data('open'))); })
      .on('click', '[data-lib]', function () {
        var d = $(this).data('lib');
        PC.go('library', typeof d === 'object' ? d : { target: d });
      });
    draw();
  };
  I.show = function () { draw(); };

  function draw(force) {
    if (force) $('#i-body').css('opacity', .5);
    return PC.api('stats', {}, { post: false }).then(function (s) {
      PC.setStats(s);
      $('#i-body').css('opacity', 1).html(kpis(s) + shape(s) + histogram(s) + timeline(s) + best(s) + runs(s));
    }, PC.oops('Could not load analytics'));
  }

  function kpis(s) {
    var cells = [
      ['Prompts', s.active, s.prompts !== s.active ? (s.prompts - s.active) + ' archived' : 'all active'],
      ['Average quality', PC.num(s.avg_quality, 2), 'across everything scored'],
      ['Average doctor', PC.num(s.avg_doctor, 2), 'static analysis only'],
      ['Unrated', s.unrated, s.unrated ? 'nobody has judged these' : 'everything has a score'],
      ['Rated by you', s.rated_user, 'human judgement'],
      ['Rated by a model', s.rated_llm, 'machine judgement'],
      ['Average length', PC.num(s.avg_tokens, 0) + ' tk', 'per prompt'],
      ['Model calls', s.runs, 'logged in full'],
      ['Database', PC.bytes(s.db_bytes), 'on disk']
    ];
    return '<div class="kpis">' + cells.map(function (c) {
      return '<div class="kpi"><div class="v">' + PC.esc(String(c[1])) + '</div>'
        + '<div class="k">' + PC.esc(c[0]) + '</div>'
        + '<div class="sub">' + PC.esc(c[2]) + '</div></div>';
    }).join('') + '</div>';
  }

  /** Two bar charts side by side: where the library sits by renderer and by origin. */
  function shape(s) {
    function bars(rows, label, value, extra, click) {
      var max = Math.max.apply(null, rows.map(function (r) { return Number(r[value]); }).concat([1]));
      return '<div class="bars">' + rows.map(function (r) {
        return '<div class="b"' + (click ? ' data-lib="' + PC.esc(click(r)) + '" style="cursor:pointer"' : '') + '>'
          + '<span class="lbl">' + PC.esc(label(r)) + '</span>'
          + '<span class="track"><i style="width:' + (Number(r[value]) / max * 100) + '%"></i></span>'
          + '<span class="n">' + r[value] + (extra ? ' <span class="dimmer">' + extra(r) + '</span>' : '') + '</span>'
          + '</div>';
      }).join('') + '</div>';
    }

    return '<div class="form-grid">'
      + '<div class="card"><h3>By renderer</h3>'
      + '<p class="dim tiny">Average quality beside the count — a renderer with few but strong prompts is a different '
      + 'situation from one with many weak ones.</p>'
      + bars(s.by_target, function (r) { return PC.targets[r.target] ? PC.targets[r.target].label : r.target; },
          'n', function (r) { return 'q ' + PC.num(r.q, 1); }, function (r) { return r.target; })
      + '</div>'
      + '<div class="card"><h3>By origin</h3>'
      + '<p class="dim tiny">Who wrote what. A library that is all <code class="mono">llm</code> tends to converge on '
      + 'the model\'s favourite three images.</p>'
      + bars(s.by_origin, function (r) { return r.origin === 'llm' ? 'model-written' : r.origin; }, 'n', null, null)
      + '</div></div>'
      + '<div class="card"><h3>By category</h3>'
      + bars(s.by_category, function (r) { return r.name; }, 'n', null, null)
      + '</div>';
  }

  function histogram(s) {
    var buckets = [];
    for (var i = 0; i <= 10; i++) buckets[i] = 0;
    (s.quality_hist || []).forEach(function (r) { buckets[Math.min(10, Math.max(0, r.bucket))] += r.n; });
    var max = Math.max.apply(null, buckets.concat([1]));

    return '<div class="card"><h3>Quality distribution</h3>'
      + '<p class="dim tiny">A healthy library is skewed right with a thin left tail. A fat bar at 0 means prompts '
      + 'nobody and nothing has scored yet.</p>'
      + '<div class="hist">' + buckets.map(function (n, i) {
          var g = PC.grade(i);
          return '<div class="hb" title="' + n + ' at ' + i + '">'
            + '<i style="height:' + Math.max(2, n / max * 100) + '%;background:' + g.c + '"></i>'
            + '<span>' + i + '</span></div>';
        }).join('') + '</div></div>';
  }

  function timeline(s) {
    var t = s.timeline || [];
    if (!t.length) return '';
    var max = Math.max.apply(null, t.map(function (r) { return r.n; }).concat([1]));
    return '<div class="card"><h3>Last 30 days</h3>'
      + '<div class="spark">' + t.map(function (r, i) {
          return '<i style="height:' + Math.max(3, r.n / max * 100) + '%" '
            + 'title="' + PC.esc(r.d) + ': ' + r.n + '"></i>';
        }).join('') + '</div>'
      + '<div class="spread tiny dimmer"><span>' + PC.esc(t[0].d) + '</span><span>' + PC.esc(t[t.length - 1].d) + '</span></div>'
      + '</div>';
  }

  function best(s) {
    if (!s.top || !s.top.length) return '';
    return '<div class="card"><h3>Best in the library</h3>'
      + '<div class="col" style="gap:4px">' + s.top.map(function (p) {
          return '<div class="well spread" data-open="' + p.id + '" style="cursor:pointer">'
            + '<div><b>' + PC.esc(p.title || 'Untitled') + '</b>'
            + '<div class="tiny dimmer">' + PC.esc(p.excerpt) + '…</div></div>'
            + '<div class="row">' + PC.pip(p.quality, 'quality')
            + '<span class="badge">' + PC.esc(PC.targets[p.target] ? PC.targets[p.target].label : p.target) + '</span></div>'
            + '</div>';
        }).join('') + '</div></div>';
  }

  function runs(s) {
    if (!s.run_summary || !s.run_summary.length) {
      return '<div class="card"><h3>Model activity</h3><p class="dim">No model has been called yet. '
        + 'The Forge’s Rewrite with AI button is the fastest way to change that.</p></div>';
    }
    return '<div class="card"><h3>Model activity by operation</h3>'
      + '<div class="tbl-wrap"><table class="tbl"><thead><tr>'
      + '<th>Operation</th><th>Calls</th><th>Usable</th><th>Mean latency</th><th>Output tokens</th></tr></thead><tbody>'
      + s.run_summary.map(function (r) {
          var rate = r.n ? Math.round(r.ok / r.n * 100) : 0;
          return '<tr><td class="mono">' + PC.esc(r.op) + '</td><td>' + r.n + '</td>'
            + '<td><span class="badge ' + (rate >= 90 ? 'ok' : rate >= 60 ? 'warn' : 'bad') + '">' + rate + '%</span></td>'
            + '<td>' + PC.num(r.avg_ms, 0) + ' ms</td><td>' + (r.out_tokens || 0) + '</td></tr>';
        }).join('')
      + '</tbody></table></div>'
      + '<p class="tiny dimmer" style="margin-top:8px">“Usable” means the model returned JSON that matched the schema. '
      + 'A low rate on one operation usually means the model is too small for that schema — try a bigger one, or DeepSeek.</p>'
      + '</div>';
  }

  PC.views.insight = I;

  /* ==================================================================== *
   * Model runs
   * ==================================================================== */

  var R = {};

  R.mount = function () {
    $('#ru-refresh').on('click', function () { rLoad(); });
    $('#ru-body').on('click', 'tr[data-id]', function () { detail(Number($(this).data('id'))); });
    rLoad();
  };
  R.show = function () { rLoad(); };

  function rLoad() {
    return PC.api('runs.list', { limit: 200 }, { post: false }).then(function (rows) {
      if (!rows.length) {
        $('#ru-body').html('<div class="empty"><div class="big">◉</div><h3>Nothing logged yet</h3>'
          + '<p>Every call to Ollama or DeepSeek is recorded here in full — the request, the raw reply, the latency '
          + 'and the token counts. It is the first place to look when a model misbehaves.</p></div>');
        return;
      }
      $('#ru-body').html('<div class="tbl-wrap"><table class="tbl"><thead><tr>'
        + '<th>When</th><th>Operation</th><th>Provider</th><th>Model</th><th>Result</th>'
        + '<th>Latency</th><th>In</th><th title="Input tokens served from the provider’s prefix cache">Cached</th>'
        + '<th>Out</th><th>Web</th><th title="This run kept the model’s reasoning">Think</th></tr></thead><tbody>'
        + rows.map(function (r) {
            var cached = Number(r.tokens_cached) || 0;
            var pct = r.tokens_in ? Math.round(cached / r.tokens_in * 100) : 0;
            return '<tr data-id="' + r.id + '" style="cursor:pointer">'
              + '<td class="tiny dimmer">' + PC.esc(PC.ago(r.created_at)) + '</td>'
              + '<td class="mono">' + PC.esc(r.op) + '</td>'
              + '<td>' + PC.esc(r.provider) + '</td>'
              + '<td class="tiny">' + PC.esc(r.model) + '</td>'
              + '<td>' + (Number(r.ok)
                  ? '<span class="badge ok">ok</span>'
                  : '<span class="badge bad" title="' + PC.esc(r.error || '') + '">failed</span>') + '</td>'
              + '<td>' + r.latency_ms + ' ms</td>'
              + '<td class="dimmer">' + (r.tokens_in || 0) + '</td>'
              + '<td>' + (cached
                  ? '<span class="badge ok" title="' + cached + ' tokens">' + pct + '%</span>'
                  : '<span class="dimmer">—</span>') + '</td>'
              + '<td>' + (r.tokens_out || 0) + '</td>'
              + '<td>' + (Number(r.web_search) ? '⌖' : '') + '</td>'
              + '<td class="dimmer tiny">' + (Number(r.reasoning_len)
                  ? '◔ ' + Math.round(Number(r.reasoning_len) / 4) + ' tk' : '') + '</td>'
              + '</tr>';
          }).join('')
        + '</tbody></table></div>');
    }, PC.oops('Could not load the run log'));
  }

  /**
   * A stored run carries its reasoning as two columns; the shared renderer
   * wants the shape an ai.* reply has. Translate, and force it open — the run
   * log is precisely where someone has come to read this.
   */
  function traceHtml(r) {
    var trace = [];
    try { trace = JSON.parse(r.trace_json || '[]') || []; } catch (e) { trace = []; }
    var html = PC.reasoningHtml({
      reasoning: r.reasoning || '',
      trace: trace,
      tokens_in: Number(r.tokens_in) || 0,
      tokens_out: Number(r.tokens_out) || 0,
      tokens_cached: Number(r.tokens_cached) || 0,
      cache_hit: r.tokens_in ? Math.round(Number(r.tokens_cached) / Number(r.tokens_in) * 100) : 0
    }, { force: true });
    return html ? $(html).prop('open', true) : '';
  }

  function detail(id) {
    PC.api('runs.get', { id: id }, { post: false }).then(function (r) {
      function block(title, text) {
        if (!text) return '';
        return '<div class="sect-title">' + title + '</div>'
          + '<div class="well mono" style="white-space:pre-wrap;font-size:11.5px;max-height:260px;overflow:auto">'
          + PC.esc(text) + '</div>';
      }
      var $b = $('<div></div>')
        .append('<div class="kv">'
          + '<dt>operation</dt><dd class="mono">' + PC.esc(r.op) + '</dd>'
          + '<dt>provider</dt><dd>' + PC.esc(r.provider) + ' · ' + PC.esc(r.model) + '</dd>'
          + '<dt>result</dt><dd>' + (Number(r.ok) ? 'usable JSON' : 'failed — ' + PC.esc(r.error || 'unknown')) + '</dd>'
          + '<dt>latency</dt><dd>' + r.latency_ms + ' ms</dd>'
          + '<dt>tokens</dt><dd>' + (r.tokens_in || 0) + ' in · ' + (r.tokens_out || 0) + ' out'
          + (Number(r.tokens_cached)
              ? ' · <span class="badge ok">' + r.tokens_cached + ' cached ('
                + Math.round(Number(r.tokens_cached) / Math.max(1, Number(r.tokens_in)) * 100) + '%)</span>'
              : '') + '</dd>'
          + '<dt>web search</dt><dd>' + (Number(r.web_search) ? 'yes' : 'no') + '</dd>'
          + '<dt>when</dt><dd>' + PC.esc(r.created_at) + '</dd>'
          + '</div>')
        .append(traceHtml(r))
        .append(block('Request', r.request_text))
        .append(block('Raw reply', r.response_text))
        .append(block('Options', r.options_json && r.options_json !== '{}' ? r.options_json : ''));

      PC.sheet({
        title: 'Run #' + r.id, body: $b, wide: true,
        buttons: [
          { label: 'Close' },
          { label: 'Copy the request', action: function () { PC.copy(r.request_text || '', 'Request copied.'); } },
          r.prompt_id ? { label: 'Open the prompt', kind: 'primary', action: function () { PC.go('forge', r.prompt_id); } } : null
        ].filter(Boolean)
      });
    }, PC.oops('Could not load that run'));
  }

  PC.views.runs = R;
}(jQuery));
