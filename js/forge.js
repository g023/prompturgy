/* ==========================================================================
   Prompturgy — Forge
   The editor. Everything the operator does to a single prompt lives here:
   writing, static analysis, compilation preview, dynamic expansion, the AI
   actions, rating and saving.

   @author  g023 (github.com/g023)
   @license MIT
   ========================================================================== */
/* global jQuery, PC */

(function ($) {
  'use strict';

  var cur = null;      // the prompt row we are editing, or null for a new one
  var sysOwn = '';     // this prompt's own system prompt ('' = inherit the setting)
  var tags = [];
  var dirty = false;
  var lastDoctor = null;
  var lastCompile = null;

  var F = {};

  /* ------------------------------------------------------------------ *
   * Mount
   * ------------------------------------------------------------------ */

  F.mount = function () {
    $('#f-target').html(PC.targetOptions(PC.settings.default_target));
    paintCategories();
    paintChips();
    blank();

    var live = PC.debounce(analyse, 320);

    $('#positive, #negative').on('input', function () { dirty = true; counts(); live(); });
    $('#f-title, #f-notes').on('input', function () { dirty = true; });
    $('#f-target').on('change', function () {
      dirty = true;
      targetChanged();
      analyse();
    });
    $('#f-category').on('change', function () { dirty = true; });

    $('#f-new').on('click', function () { newPrompt(); });
    $('#f-save').on('click', function () { save(); });
    $(document).on('pc:save', function () { if (PC.view === 'forge') save(); });
    $(document).on('pc:new', function () { newPrompt(); });

    $('#f-fav').on('click', toggleFav);
    $('#f-title-ai').on('click', aiClassify);

    $('#f-enhance').on('click', aiEnhance);
    $('#f-conjure').on('click', aiConjure);
    $('#f-dice').on('click', roll);
    $('#f-rate').on('click', aiRate);
    $('#f-system').on('click', systemSheet);
    $('#f-more').on('click', moreMenu);

    $('#f-chips-toggle').on('click', function () { $('#f-chips').toggleClass('hidden'); });
    $('#f-chips').on('click', '.chip', function () { insert($(this).data('t')); });

    $('#f-neg-preset').on('click', negPresets);
    $('#f-neg-ai').on('click', aiNegatives);

    $('#f-tag-add').on('keydown', function (e) {
      if (e.key === 'Enter' || e.key === ',') {
        e.preventDefault();
        var v = $(this).val().trim();
        if (v) { addTag(v); $(this).val(''); }
      }
    });
    $('#f-tags').on('click', '.x', function (e) {
      e.stopPropagation();
      var t = $(this).closest('.chip').data('t');
      tags = tags.filter(function (x) { return x !== t; });
      dirty = true;
      paintTags();
    });

    $('#c-copy').on('click', function () {
      if (!lastCompile) return;
      var t = lastCompile.compiled.positive
        + (lastCompile.compiled.negative ? '\n\nNegative prompt: ' + lastCompile.compiled.negative : '');
      PC.copy(t, 'Compiled prompt copied.');
      if (cur) PC.api('prompts.use', { id: cur.id });
    });

    $('#f-expand').on('click', function () { expand(5); });
    $('#f-grid').on('click', grid);
    $('#f-ai-close').on('click', function () { $('#f-ai-out').prop('hidden', true); });

    PC.stars($('#r-user'), 0, function (v) { rateUser(v); });

    $(document).on('keydown', function (e) {
      if (PC.view !== 'forge') return;
      var meta = e.metaKey || e.ctrlKey;
      if (!meta) return;
      if (e.key === 'Enter') { e.preventDefault(); aiEnhance(); }
      else if (e.shiftKey && (e.key === 'N' || e.key === 'n')) { e.preventDefault(); aiConjure(); }
      else if (e.key === 'r' || e.key === 'R') { e.preventDefault(); roll(); }
      else if (e.key === 'e' || e.key === 'E') { e.preventDefault(); expand(5); }
      else if (e.key === 'n' || e.key === 'N') { e.preventDefault(); newPrompt(); }
    });
  };

  /** Called on every entry to the view; `arg` may be a prompt id to open. */
  F.show = function (arg) {
    if (arg) load(arg);
    else if (!cur && !$('#positive').val()) analyse();
  };

  /* ------------------------------------------------------------------ *
   * Loading / saving
   * ------------------------------------------------------------------ */

  function blank() {
    cur = null;
    sysOwn = '';
    tags = [];
    dirty = false;
    $('#f-title').val('');
    $('#positive').val('');
    $('#negative').val('');
    $('#f-notes').val('');
    $('#f-target').val(PC.settings.default_target);
    $('#f-category').val('');
    $('#f-fav').text('☆');
    $('#f-meta-card').prop('hidden', true);
    $('#f-ai-out').prop('hidden', true);
    paintTags();
    paintRatings(null);
    markSystem();
    targetChanged();
    counts();
  }

  function newPrompt() {
    if (dirty && ($('#positive').val() || '').trim()) {
      PC.confirm('Discard changes?', 'The prompt you are editing has unsaved changes.', 'Discard')
        .then(function (yes) { if (yes) { blank(); analyse(); $('#f-title').trigger('focus'); } });
      return;
    }
    blank();
    analyse();
    $('#f-title').trigger('focus');
  }

  function load(id) {
    return PC.api('prompts.get', { id: id }, { post: false }).then(function (p) {
      cur = p;
      sysOwn = p.system_prompt || '';
      dirty = false;
      tags = (p.tags || []).map(function (t) { return t.name; });
      $('#f-title').val(p.title || '');
      $('#positive').val(p.positive || '');
      $('#negative').val(p.negative || '');
      $('#f-notes').val(p.notes || '');
      $('#f-target').val(p.target);
      $('#f-category').val(p.category_slug || '');
      $('#f-fav').text(p.is_favorite ? '★' : '☆').css('color', p.is_favorite ? 'hsl(42 96% 52%)' : '');
      paintTags();
      paintRatings(p);
      paintMeta(p);
      markSystem();
      targetChanged();
      counts();
      analyse();
      PC.status('Editing “' + (p.title || 'untitled') + '” — v' + p.version);
    }, PC.oops('Could not open that prompt'));
  }
  F.load = load;

  function save() {
    var pos = ($('#positive').val() || '').trim();
    if (!pos) { PC.toast('A prompt needs a positive body before it can be saved.', { kind: 'warn' }); return; }

    var payload = {
      id: cur ? cur.id : 0,
      title: $('#f-title').val(),
      positive: pos,
      negative: $('#negative').val(),
      notes: $('#f-notes').val(),
      target: $('#f-target').val(),
      category: $('#f-category').val(),
      tags: tags,
      system_prompt: sysOwn,
      origin: cur ? cur.origin : 'user'
    };

    return PC.busy($('#f-save'), PC.api('prompts.save', payload).then(function (p) {
      cur = p;
      sysOwn = p.system_prompt || '';
      dirty = false;
      tags = (p.tags || []).map(function (t) { return t.name; });
      paintTags();
      paintRatings(p);
      paintMeta(p);
      markSystem();
      PC.toast('Saved as v' + p.version + '.', { kind: 'ok' });
      refreshStats();
      libReload();
    }, PC.oops('Save failed')));
  }
  F.save = save;

  function toggleFav() {
    if (!cur) { PC.toast('Save the prompt first.', { kind: 'warn' }); return; }
    var v = !cur.is_favorite;
    PC.api('prompts.flag', { id: cur.id, field: 'is_favorite', value: v }).then(function () {
      cur.is_favorite = v ? 1 : 0;
      $('#f-fav').text(v ? '★' : '☆').css('color', v ? 'hsl(42 96% 52%)' : '');
      libReload();
    }, PC.oops('Could not set that flag'));
  }

  function refreshStats() {
    PC.api('stats', {}, { post: false }).then(function (s) { PC.setStats(s); });
  }

  /** The library only needs repainting if the operator has actually been there. */
  function libReload() {
    if (PC.views.library && PC.views.library.mounted && PC.views.library.reload) {
      PC.views.library.reload();
    }
  }

  /* ------------------------------------------------------------------ *
   * Live analysis
   * ------------------------------------------------------------------ */

  function counts() {
    var p = $('#positive').val() || '', n = $('#negative').val() || '';
    var pw = p.trim() ? p.trim().split(/\s+/).length : 0;
    var nw = n.trim() ? n.trim().split(/\s+/).length : 0;
    $('#f-pos-count').text(pw + ' words · ~' + Math.round(pw * 1.35) + ' tokens');
    $('#f-neg-count').text(nw + ' words');
  }

  function targetChanged() {
    var t = PC.targets[$('#f-target').val()];
    if (!t) return;
    $('#d-target, #c-target').text(t.label);
    var mode = t.negative;
    $('#f-neg-mode').text(mode === 'field' ? 'separate field' : mode === 'inline' ? 'folded inline' : 'not supported')
      .attr('class', 'badge ' + (mode === 'field' ? 'ok' : mode === 'inline' ? 'warn' : 'bad'));
    $('#f-neg-wrap').toggleClass('off', mode === 'none');
    $('#f-target').attr('title', t.blurb);
  }

  function analyse() {
    var pos = $('#positive').val() || '';
    var neg = $('#negative').val() || '';
    var target = $('#f-target').val();

    if (!pos.trim()) {
      $('#d-score').text('—').css('color', '');
      $('#d-arc').attr('stroke-dashoffset', 175.9);
      $('#d-verdict').text('Write something');
      $('#d-stats').text('0 words · 0 tokens · 0 clauses');
      $('#d-dims, #d-coverage').empty();
      $('#d-issues-card').prop('hidden', true);
      $('#c-out').html('<span class="dim">—</span>');
      $('#c-stats, #c-notes').empty();
      $('#f-dynamic').prop('hidden', true);
      return;
    }

    PC.api('compile', { positive: pos, negative: neg, target: target }, { post: false })
      .then(function (c) {
        lastCompile = c;
        lastDoctor = c.source_doctor;
        paintDoctor(c.source_doctor);
        paintCompiled(c);
        paintDynamic(c.dynamic, pos);
      }, function () { /* transient — the next keystroke retries */ });
  }
  F.analyse = analyse;

  function paintDoctor(d) {
    var g = PC.grade(d.score);
    var C = 2 * Math.PI * 28;
    $('#d-arc').attr('stroke-dasharray', C.toFixed(1))
               .attr('stroke-dashoffset', (C * (1 - d.score / 10)).toFixed(1));
    $('.gauge .ring, .dims').css('--grade', g.c);
    $('#d-score').text(PC.num(d.score, 1));
    $('#d-verdict').text(g.word.charAt(0).toUpperCase() + g.word.slice(1));
    $('#d-stats').text(d.stats.words + ' words · ~' + d.stats.tokens + ' tokens · ' + d.stats.clauses + ' clauses');

    var labels = {
      structure: 'Structure', target_fit: 'Target fit', hygiene: 'Hygiene',
      token_economy: 'Token economy', portability: 'Portability'
    };
    var html = '';
    $.each(d.dims, function (k, v) {
      var gg = PC.grade(v);
      html += '<div class="dim" style="--grade:' + gg.c + '"><span class="dim">' + PC.esc(labels[k] || k) + '</span>'
            + '<span class="bar"><i style="width:' + (v * 10) + '%"></i></span>'
            + '<span class="val">' + PC.num(v, 1) + '</span></div>';
    });
    $('#d-dims').html(html);

    var cov = '';
    $.each(d.coverage, function (k, hit) {
      cov += '<span class="cv' + (hit ? ' hit' : '') + '" title="' + (hit ? 'covered' : 'nothing said about this') + '">'
           + PC.esc(k) + '</span>';
    });
    $('#d-coverage').html(cov);

    var issues = d.issues || [];
    $('#d-issues-card').prop('hidden', !issues.length);
    $('#d-issue-n').text(issues.length);
    var ih = '';
    issues.forEach(function (i) {
      var glyph = i.severity === 'error' ? '✕' : i.severity === 'warn' ? '!' : 'i';
      ih += '<div class="issue ' + PC.esc(i.severity) + '"><span class="glyph">' + glyph + '</span>'
          + '<div><b>' + PC.esc(i.message) + '</b>'
          + (i.fix ? '<div class="fix">' + PC.esc(i.fix) + '</div>' : '') + '</div></div>';
    });
    $('#d-issues').html(ih);
  }

  function paintCompiled(c) {
    var html = PC.esc(c.compiled.positive);
    if (c.compiled.negative) {
      html += '\n\n<span class="neg">Negative: ' + PC.esc(c.compiled.negative) + '</span>';
    }
    $('#c-out').html(html);

    var d = c.doctor, sd = c.source_doctor;
    var delta = d.score - sd.score;
    $('#c-stats').html(
      '<span>~<b>' + c.tokens + '</b> tokens</span>'
      + '<span>doctor <b>' + PC.num(d.score, 1) + '</b>'
      + (Math.abs(delta) >= 0.05 ? ' <span class="' + (delta > 0 ? 'dim' : 'dim') + '">('
          + (delta > 0 ? '+' : '') + PC.num(delta, 1) + ' after compile)</span>' : '') + '</span>'
      + (c.dynamic ? '<span class="badge accent">dynamic</span>' : '')
    );

    var notes = c.compiled.notes || [];
    $('#c-notes').html(notes.length
      ? notes.map(function (n) { return '· ' + PC.esc(n); }).join('<br>')
      : '<span class="dimmer">Nothing had to be rewritten for this renderer.</span>');
  }

  function paintDynamic(isDyn, tpl) {
    $('#f-dynamic').prop('hidden', !isDyn);
    if (!isDyn) return;
    PC.api('expand.grid', { positive: tpl, limit: 2000 }, { post: false }).then(function (g) {
      $('#f-dyn-count').text(g.truncated ? g.total + '+ combinations' : g.total + ' combinations');
    });
  }

  /* ------------------------------------------------------------------ *
   * Ratings
   * ------------------------------------------------------------------ */

  function paintRatings(p) {
    PC.stars($('#r-user'), p ? p.user_rating : 0, rateUser);
    PC.stars($('#r-llm'), p ? p.llm_rating : 0, null);
    $('#r-user-v').text(p && p.user_rating !== null ? PC.num(p.user_rating, 1) + ' / 10' : 'unrated');
    $('#r-llm-v').text(p && p.llm_rating !== null ? PC.num(p.llm_rating, 1) + ' / 10' : 'unrated');
    var q = p ? p.quality : null;
    $('#r-q-bar').css('width', (q ? q * 10 : 0) + '%');
    $('#r-q-v').text(q === null || q === undefined ? '—' : PC.num(q, 1));

    var r = p && p.ratings && p.ratings.length ? p.ratings[0] : null;
    $('#r-rationale').html(r && r.rationale
      ? '<b>' + PC.esc(r.source) + ':</b> ' + PC.esc(r.rationale)
      : '');
  }

  function rateUser(v) {
    if (!cur) { PC.toast('Save the prompt before rating it.', { kind: 'warn' }); return; }
    PC.api('prompts.rate', { id: cur.id, overall: v, rationale: 'Rated in the Forge.' })
      .then(function (p) {
        cur = p;
        paintRatings(p);
        PC.toast('Rated ' + v + '/10.', { kind: 'ok' });
        libReload();
      }, PC.oops('Rating failed'));
  }

  /* ------------------------------------------------------------------ *
   * Tags, categories, language chips
   * ------------------------------------------------------------------ */

  function paintCategories() {
    var html = '<option value="">— category —</option>';
    (PC.facets.categories || []).forEach(function (c) {
      html += '<option value="' + PC.esc(c.slug) + '">' + PC.esc(c.name) + '</option>';
    });
    $('#f-category').html(html);
  }
  F.paintCategories = paintCategories;

  function addTag(v) {
    v = v.replace(/[,]+/g, '').trim();
    if (!v || tags.indexOf(v) >= 0) return;
    tags.push(v);
    dirty = true;
    paintTags();
  }

  function paintTags() {
    if (!tags.length) { $('#f-tags').html('<span class="dimmer tiny">none yet</span>'); return; }
    $('#f-tags').html(tags.map(function (t) {
      return '<span class="chip static" data-t="' + PC.esc(t) + '">' + PC.esc(t) + ' <span class="x">×</span></span>';
    }).join(''));
  }

  /**
   * `boot.chips` is a flat list of {v: token, b: bank} — Lexicon::chips()
   * flattens every bank so the same payload can feed autocomplete. The rail
   * wants them grouped again, so regroup here rather than shipping the
   * language bank twice.
   */
  function paintChips() {
    var groups = {}, order = [];
    $.each(PC.chips || [], function (_, c) {
      var bank = (c && c.b) || 'other';
      if (!groups[bank]) { groups[bank] = []; order.push(bank); }
      groups[bank].push((c && c.v) || '');
    });

    var html = '';
    order.forEach(function (bank) {
      html += '<span class="dimmer tiny" style="width:100%;margin-top:4px">' + PC.esc(bank) + '</span>';
      groups[bank].forEach(function (t) {
        html += '<span class="chip" data-t="' + PC.esc(t) + '">' + PC.esc(t) + '</span>';
      });
    });
    $('#f-chips').html(html || '<span class="dimmer tiny">No language bank loaded.</span>');
  }

  /** Insert text at the caret in the positive box, comma-joined sensibly. */
  function insert(text) {
    var el = $('#positive')[0];
    var v = el.value, s = el.selectionStart, e = el.selectionEnd;
    var before = v.slice(0, s), after = v.slice(e);
    var glue = before && !/[\s,.;:(\[]$/.test(before) ? ', ' : '';
    el.value = before + glue + text + after;
    el.selectionStart = el.selectionEnd = (before + glue + text).length;
    el.focus();
    dirty = true;
    counts();
    analyse();
  }

  /* ------------------------------------------------------------------ *
   * Dynamic templates
   * ------------------------------------------------------------------ */

  function expand(n) {
    var pos = $('#positive').val() || '';
    PC.api('expand', {
      positive: pos, negative: $('#negative').val(), count: n,
      target: $('#f-target').val(), id: cur ? cur.id : 0
    }, { post: true }).then(function (r) {
      var html = '';
      (r.results || []).forEach(function (x) {
        html += '<div class="well" style="margin-bottom:7px">'
          + '<div class="mono" style="white-space:pre-wrap;font-size:12px">' + PC.esc(x.text) + '</div>'
          + '<div class="row" style="margin-top:7px">'
          + '<span class="tiny dimmer mono">seed ' + PC.esc(x.seed) + '</span>'
          + '<div class="grow"></div>'
          + '<button class="btn sm ghost" data-act="copy" data-t="' + PC.esc(x.text) + '">Copy</button>'
          + '<button class="btn sm ghost" data-act="fork" data-t="' + PC.esc(x.text) + '">Save as prompt</button>'
          + '</div></div>';
        if (x.warnings && x.warnings.length) {
          html += '<div class="issue warn"><span class="glyph">!</span><div>' + PC.esc(x.warnings.join(' · ')) + '</div></div>';
        }
      });
      $('#f-dyn-out').html(html).off('click.dyn').on('click.dyn', '[data-act]', function () {
        var t = $(this).data('t');
        if ($(this).data('act') === 'copy') PC.copy(t, 'Expansion copied.');
        else forkFrom(t);
      });
    }, PC.oops('Expansion failed'));
  }

  function grid() {
    PC.api('expand.grid', { positive: $('#positive').val(), limit: 200 }, { post: false }).then(function (g) {
      var $b = $('<div></div>');
      $b.append('<p class="dim tiny">' + g.total + ' total combinations'
        + (g.truncated ? ', showing the first ' + g.items.length : '') + '.</p>');
      var $l = $('<div class="col" style="gap:4px"></div>');
      g.items.forEach(function (t) {
        $l.append($('<div class="well mono copyable" style="font-size:11.5px;padding:6px 9px"></div>')
          .text(t).on('click', function () { PC.copy(t, 'Copied.'); }));
      });
      $b.append($l);
      PC.sheet({ title: 'Combinatorial grid', body: $b, wide: true });
    }, PC.oops('Grid failed'));
  }

  /* ------------------------------------------------------------------ *
   * AI actions
   * ------------------------------------------------------------------ */

  function aiOpts(extra) {
    var o = $.extend({
      target: $('#f-target').val(),
      id: cur ? cur.id : 0,
      web_search: false
    }, extra || {});
    // A prompt carrying its own system prompt overrides both the operator's
    // template and the shipped default, for this call only.
    if (String(sysOwn).trim() !== '') o.system = sysOwn;
    return o;
  }

  /* ------------------------------------------------------------------ *
   * The system prompt
   *
   * Three layers, and the sheet says out loud which one is in force: the
   * prompt's own, the operator's template, or the one Prompturgy builds
   * from the renderer profile.
   * ------------------------------------------------------------------ */

  function systemSheet() {
    PC.status('Reading the system prompt\u2026');
    PC.api('system.get', {
      target: $('#f-target').val(),
      id: cur ? cur.id : 0,
      system_prompt: sysOwn
    }, { post: false }).then(function (r) {
      PC.status('Ready.');

      var where = r.source === 'prompt'
        ? 'This prompt carries its own system prompt, so it is what the model is given.'
        : (r.source === 'template'
            ? 'Using your system-prompt template from Settings. Write something here to override it for this prompt alone.'
            : 'Using the built-in prompt for this renderer. Write something here to override it for this prompt alone.');

      var $b = $('<div></div>');
      $b.append($('<p class="dim tiny"></p>').text(where));
      var toks = r.tokens || {};
      $b.append('<p class="hint">Tokens are expanded when the prompt is built: '
        + Object.keys(toks).map(function (k) {
            return '<code class="mono" title="' + PC.esc(toks[k]) + '">{{' + PC.esc(k) + '}}</code>';
          }).join(' ')
        + '. <code class="mono">{{default}}</code> is the whole built-in prompt \u2014 start with it and add a line '
        + 'rather than rewriting everything.</p>');

      var $ta = $('<textarea class="mono" rows="14" spellcheck="false" '
        + 'placeholder="Empty \u2014 inherit the system-wide prompt."></textarea>').val(sysOwn);
      $b.append($ta);

      var $row = $('<div class="row wrap" style="gap:8px;margin-top:9px"></div>');
      $row.append($('<button class="btn sm" type="button">Load the system default</button>')
        .on('click', function () { $ta.val(r['default']).trigger('focus'); }));
      if (String(r.template || '').trim() !== '') {
        $row.append($('<button class="btn sm" type="button">Load your template</button>')
          .on('click', function () { $ta.val(r.template).trigger('focus'); }));
      }
      $row.append($('<button class="btn sm ghost" type="button">Preview</button>')
        .on('click', function () {
          PC.api('system.preview', { target: $('#f-target').val(), template: $ta.val() }).then(function (pr) {
            $pre.text(pr.effective).prop('hidden', false);
          }, PC.oops('Could not render that'));
        }));
      $b.append($row);

      var $pre = $('<pre class="pre" hidden></pre>');
      $b.append($pre);

      PC.sheet({
        title: 'System prompt',
        wide: true,
        body: $b,
        buttons: [
          { label: 'Cancel' },
          { label: 'Use the inherited one', action: function () {
              sysOwn = '';
              dirty = true;
              markSystem();
              PC.toast('This prompt now inherits the system-wide prompt. Save to keep it.', { kind: 'ok' });
            } },
          { label: 'Use for this prompt', kind: 'primary', action: function () {
              sysOwn = ($ta.val() || '').trim();
              dirty = true;
              markSystem();
              PC.toast(sysOwn
                ? 'This prompt now carries its own system prompt. Save to keep it.'
                : 'This prompt inherits the system-wide prompt again. Save to keep it.', { kind: 'ok' });
            } }
        ]
      });
    }, PC.oops('Could not read the system prompt'));
  }

  /** The button says whether this prompt has one of its own. */
  function markSystem() {
    var own = String(sysOwn).trim() !== '';
    $('#f-system')
      .toggleClass('accented', own)
      .attr('title', own
        ? 'This prompt carries its own system prompt \u2014 click to read or change it'
        : 'See and edit the instructions the model is given');
  }

  /** Uniform "the model answered" panel. */
  function aiPanel(title, bodyHtml, res) {
    var head = PC.esc(title);
    if (res) {
      head += ' <span class="badge">' + PC.esc(res.provider || '') + ' · ' + PC.esc(res.model || '') + '</span>'
        + ' <span class="badge">' + (res.latency_ms || 0) + ' ms</span>';
      if (res.tokens_out) head += ' <span class="badge">' + res.tokens_out + ' out</span>';
      // A cache hit is money the operator did not spend, so it is worth saying.
      if (res.cache_hit) {
        head += ' <span class="badge ok" title="' + res.tokens_cached
          + ' of ' + (res.tokens_in || 0) + ' input tokens were served from DeepSeek’s prefix cache">'
          + res.cache_hit + '% cached</span>';
      }
    }
    $('#f-ai-title').html(head + '<button class="btn sm ghost" id="f-ai-close2" style="margin-left:auto">Dismiss</button>');
    // Each caller re-binds its own delegated [data-act] handler over its own
    // closure. Without clearing first they accumulate, and after three
    // rewrites one click on Apply would fire all three stale ones in turn.
    // The reasoning goes last and folded: it is provenance, not the answer.
    $('#f-ai-body').off('click', '[data-act]').html(bodyHtml + (res ? PC.reasoningHtml(res) : ''));
    $('#f-ai-out').prop('hidden', false);
    $('#f-ai-close2').on('click', function () { $('#f-ai-out').prop('hidden', true); });
    $('#f-ai-out')[0].scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }

  /** Every ai.* route returns the same envelope; this handles the sad path. */
  function aiGuard(res) {
    if (res.ok) return true;
    PC.toast(res.error || 'The model did not return usable JSON.', {
      kind: 'bad',
      title: 'No answer from ' + (res.provider || 'the model'),
      ttl: 9000
    });
    if (res.raw) {
      aiPanel('Raw model output', '<div class="mono tiny" style="white-space:pre-wrap;max-height:220px;overflow:auto">'
        + PC.esc(String(res.raw).slice(0, 4000)) + '</div>', res);
    }
    return false;
  }

  function aiEnhance() {
    var pos = ($('#positive').val() || '').trim();
    if (!pos) { PC.toast('Write something first — or press Conjure to have the model start from nothing.', { kind: 'warn' }); return; }

    // The old Magic button gave no sign it had been pressed until the answer
    // arrived, which on a cold local model is a full minute of apparent
    // nothing. Say what is happening, and say it again when it finishes.
    PC.status('Rewriting with ' + (PC.settings.provider || 'the model') + '\u2026');
    PC.toast('Rewriting\u2026 the model is reading your prompt now.', { kind: 'info', ttl: 3500 });

    PC.busy($('#f-enhance'), PC.api('ai.enhance', aiOpts({
      positive: pos, negative: $('#negative').val(),
      intensity: 2
    })).then(function (res) {
      PC.status('Ready.');
      if (!aiGuard(res)) return;
      var d = res.data;
      var before = pos;

      var html = '<div class="row wrap" style="margin-bottom:9px">'
        + '<button class="btn primary sm" data-act="apply">Apply the rewrite</button>'
        + '<button class="btn sm" data-act="fork">Save as a fork</button>'
        + '<button class="btn ghost sm" data-act="undo">Keep mine</button>'
        + '<div class="grow"></div>'
        + '<span class="badge">self-score ' + PC.num(d.self_score, 1) + '</span></div>'
        + '<div class="well mono" style="white-space:pre-wrap;font-size:12px">' + PC.esc(d.positive) + '</div>';
      if (d.negative) {
        html += '<div class="well mono" style="white-space:pre-wrap;font-size:12px;margin-top:7px;color:var(--bad)">'
          + PC.esc(d.negative) + '</div>';
      }
      if (d.changes && d.changes.length) {
        html += '<div class="sect-title" style="margin-top:11px">What changed</div><ul class="tiny dim" style="margin:0;padding-left:17px">'
          + d.changes.map(function (c) { return '<li>' + PC.esc(c) + '</li>'; }).join('') + '</ul>';
      }
      if (d.self_note) html += '<p class="tiny dim" style="margin-top:9px"><b>Model’s own caveat:</b> ' + PC.esc(d.self_note) + '</p>';

      aiPanel('Rewritten by ' + (res.provider || 'the model'), html, res);
      PC.toast('Rewrite ready \u2014 review it below, then Apply or keep yours.', { kind: 'ok', ttl: 6000 });
      $('#f-ai-body').on('click', '[data-act]', function () {
        var a = $(this).data('act');
        if (a === 'apply') {
          $('#positive').val(d.positive);
          if (d.negative) $('#negative').val(d.negative);
          if (d.title && !$('#f-title').val()) $('#f-title').val(d.title);
          dirty = true; counts(); analyse();
          $('#f-ai-out').prop('hidden', true);
          PC.toast('Rewrite applied. Nothing is saved until you press Save.', { kind: 'ok' });
        } else if (a === 'fork') {
          forkFrom(d.positive, d.negative, d.title);
        } else {
          $('#positive').val(before);
          $('#f-ai-out').prop('hidden', true);
          analyse();
        }
      });
    }, function (e) { PC.status('Ready.'); PC.oops('The rewrite failed')(e); }));
  }

  function aiConjure() {
    var $b = $('<div class="col"></div>')
      .append('<div class="field"><label>Brief (optional)</label>'
        + '<input type="text" id="cj-brief" placeholder="e.g. a fishmonger at 5am, or leave empty and let it surprise you"></div>')
      .append('<div class="field"><label>Wildness</label>'
        + '<input type="range" id="cj-wild" min="1" max="3" value="2" style="--pct:50%">'
        + '<div class="hint">1 keeps both feet on the ground · 2 is the useful middle · 3 will hand you something strange.</div></div>')
      .append('<label class="check"><input type="checkbox" id="cj-web"> Let the model search the web first (DeepSeek only)</label>');

    PC.sheet({
      title: 'Conjure a prompt',
      body: $b,
      buttons: [
        { label: 'Cancel' },
        {
          label: 'Conjure', kind: 'primary', action: function () {
            var brief = $('#cj-brief').val(), wild = Number($('#cj-wild').val()), web = $('#cj-web').is(':checked');
            PC.veil(true, 'Conjuring…');
            PC.api('ai.conjure', aiOpts({ brief: brief, wildness: wild, web_search: web, id: 0 }))
              .then(function (res) {
                PC.veil(false);
                if (!aiGuard(res)) return;
                var d = res.data;
                blank();
                $('#f-target').val(res.target || $('#f-target').val());
                $('#f-title').val(d.title || '');
                $('#positive').val(d.positive || '');
                $('#negative').val(d.negative || '');
                $('#f-notes').val(d.idea ? 'Idea: ' + d.idea : '');
                if (d.category) $('#f-category').val(d.category);
                tags = (d.tags || []).slice(0, 10);
                dirty = true;
                paintTags(); counts(); targetChanged(); analyse();
                var extra = '';
                if (res.citations && res.citations.length) {
                  extra = '<div class="sect-title" style="margin-top:10px">Sources it consulted</div>'
                    + '<ul class="tiny dim" style="margin:0;padding-left:17px">'
                    + res.citations.slice(0, 8).map(function (c) {
                        return '<li>' + (c.url ? '<a href="' + PC.esc(c.url) + '" target="_blank" rel="noopener noreferrer">'
                          + PC.esc(c.title || c.url) + '</a>' : PC.esc(c.query || '')) + '</li>';
                      }).join('') + '</ul>';
                }
                aiPanel('Conjured', '<p class="tiny dim">' + PC.esc(d.self_note || '') + '</p>'
                  + '<span class="badge">self-score ' + PC.num(d.self_score, 1) + '</span>' + extra, res);
                PC.toast('Conjured. Press Save to keep it.', { kind: 'ok' });
              }, function (e) { PC.veil(false); PC.oops('Conjure failed')(e); });
          }
        }
      ]
    });

    $('#cj-wild').on('input', function () {
      $(this).css('--pct', ((this.value - 1) / 2 * 100) + '%');
    });
  }

  function roll() {
    PC.api('ai.offline', { target: $('#f-target').val() }, { post: false }).then(function (d) {
      blank();
      $('#f-title').val(d.title || '');
      $('#positive').val(d.positive || '');
      $('#negative').val(d.negative || '');
      $('#f-notes').val('Rolled offline from the lexicon — no model involved.');
      dirty = true;
      counts(); analyse();
      var spark = Object.keys(d.spark || {}).map(function (k) {
        return '<span class="chip static">' + PC.esc(k) + ': ' + PC.esc(d.spark[k]) + '</span>';
      }).join(' ');
      aiPanel('Rolled offline', '<p class="tiny dim">Pure combinatorics from the lexicon — this works with no model running at all. '
        + 'Press Rewrite with AI to have a model tighten it.</p><div class="row wrap">' + spark + '</div>', null);
    }, PC.oops('Roll failed'));
  }

  function aiRate() {
    var pos = ($('#positive').val() || '').trim();
    if (!pos) return;
    PC.busy($('#f-rate'), PC.api('ai.rate', aiOpts({ positive: pos, negative: $('#negative').val() }))
      .then(function (res) {
        if (!aiGuard(res)) return;
        var d = res.data;
        if (res.prompt) { cur = res.prompt; paintRatings(res.prompt); }
        var html = '<div class="gauge" style="margin-bottom:11px">'
          + '<div class="meta"><b style="font-size:22px">' + PC.num(res.overall, 1) + ' / 10</b>'
          + '<span>' + PC.esc(d.rationale || '') + '</span></div></div>';
        html += '<div class="dims">';
        $.each(res.dims || {}, function (k, v) {
          var g = PC.grade(v);
          html += '<div class="dim" style="--grade:' + g.c + '"><span class="dim">' + PC.esc(k.replace(/_/g, ' ')) + '</span>'
            + '<span class="bar"><i style="width:' + (v * 10) + '%"></i></span>'
            + '<span class="val">' + PC.num(v, 1) + '</span></div>';
        });
        html += '</div>';
        if (d.self_check) html += '<p class="tiny dim" style="margin-top:11px"><b>Its check on itself:</b> ' + PC.esc(d.self_check) + '</p>';
        if (d.confidence) html += '<span class="badge" style="margin-top:8px">confidence ' + PC.num(d.confidence, 2) + '</span>';
        aiPanel('Model rating', html, res);
        libReload();
      }, PC.oops('Rating failed')));
  }

  function aiClassify() {
    var pos = ($('#positive').val() || '').trim();
    if (!pos) return;
    PC.busy($('#f-title-ai'), PC.api('ai.classify', aiOpts({
      positive: pos, negative: $('#negative').val(), apply: !!cur
    })).then(function (res) {
      if (!aiGuard(res)) return;
      var d = res.data;
      if (d.title) $('#f-title').val(d.title);
      if (d.category) $('#f-category').val(d.category);
      (d.tags || []).forEach(addTag);
      dirty = true;
      paintTags();
      if (res.prompt) cur = res.prompt;
      PC.toast('Titled, categorised and tagged.', { kind: 'ok' });
      if (d.summary) aiPanel('Classification', '<p>' + PC.esc(d.summary) + '</p>', res);
    }, PC.oops('Classification failed')));
  }

  function aiNegatives() {
    var pos = ($('#positive').val() || '').trim();
    if (!pos) return;
    PC.busy($('#f-neg-ai'), PC.api('ai.negatives', aiOpts({ positive: pos })).then(function (res) {
      if (!aiGuard(res)) return;
      var d = res.data;
      var html = '<div class="row wrap" style="margin-bottom:9px">'
        + (d.negative ? '<button class="btn primary sm" data-act="neg">Use this negative</button>' : '')
        + (d.positive_fix ? '<button class="btn sm" data-act="pos">Use the amended positive</button>' : '')
        + '</div>';
      if (d.negative) html += '<div class="well mono" style="white-space:pre-wrap;font-size:12px;color:var(--bad)">' + PC.esc(d.negative) + '</div>';
      if (d.positive_fix) html += '<div class="well mono" style="white-space:pre-wrap;font-size:12px;margin-top:7px">' + PC.esc(d.positive_fix) + '</div>';
      if (d.failure_modes && d.failure_modes.length) {
        html += '<div class="sect-title" style="margin-top:11px">What it expects to go wrong</div>'
          + '<ul class="tiny dim" style="margin:0;padding-left:17px">'
          + d.failure_modes.map(function (f) { return '<li>' + PC.esc(f) + '</li>'; }).join('') + '</ul>';
      }
      aiPanel('Suggested exclusions', html, res);
      $('#f-ai-body').on('click', '[data-act]', function () {
        if ($(this).data('act') === 'neg') $('#negative').val(d.negative);
        else $('#positive').val(d.positive_fix);
        dirty = true; counts(); analyse();
        PC.toast('Applied.', { kind: 'ok' });
      });
    }, PC.oops('Suggestion failed')));
  }

  function aiVariations() {
    var pos = ($('#positive').val() || '').trim();
    if (!pos) return;
    PC.veil(true, 'Generating variations…');
    PC.api('ai.variations', aiOpts({ positive: pos, negative: $('#negative').val(), count: 4, axis: 'mixed' }))
      .then(function (res) {
        PC.veil(false);
        if (!aiGuard(res)) return;
        var $b = $('<div class="col"></div>');
        (res.data.variations || []).forEach(function (v) {
          var $c = $('<div class="well"></div>')
            .append('<div class="spread"><b>' + PC.esc(v.label) + '</b></div>')
            .append('<div class="mono" style="white-space:pre-wrap;font-size:12px;margin:6px 0">' + PC.esc(v.positive) + '</div>');
          $('<div class="row"></div>')
            .append($('<button class="btn sm">Load into the editor</button>').on('click', function () {
              $('#positive').val(v.positive); dirty = true; counts(); analyse(); PC.closeSheet();
            }))
            .append($('<button class="btn sm ghost">Save as a fork</button>').on('click', function () {
              forkFrom(v.positive, null, v.label); PC.closeSheet();
            }))
            .appendTo($c);
          $b.append($c);
        });
        PC.sheet({ title: 'Variations', body: $b, wide: true });
      }, function (e) { PC.veil(false); PC.oops('Variations failed')(e); });
  }

  function aiCritique() {
    var pos = ($('#positive').val() || '').trim();
    if (!pos) return;
    PC.veil(true, 'Asking for a critique…');
    PC.api('ai.critique', aiOpts({ positive: pos, negative: $('#negative').val() })).then(function (res) {
      PC.veil(false);
      if (!aiGuard(res)) return;
      var d = res.data;
      var html = '<div class="well"><b>Biggest win</b><p style="margin:5px 0 0">' + PC.esc(d.biggest_win) + '</p></div>';
      (d.options || []).forEach(function (o, i) {
        html += '<div class="well" style="margin-top:8px"><div class="spread"><b>Option ' + (i + 1) + '</b>'
          + '<button class="btn sm" data-opt="' + i + '">Use it</button></div>'
          + '<div class="mono" style="white-space:pre-wrap;font-size:12px;margin-top:6px">' + PC.esc(o) + '</div></div>';
      });
      html += '<div class="well" style="margin-top:8px"><b>Do not touch</b><p style="margin:5px 0 0">' + PC.esc(d.keep) + '</p></div>';
      html += '<p class="dim" style="margin-top:11px"><i>' + PC.esc(d.verdict) + '</i></p>';
      var $b = $('<div>' + html + '</div>');
      $b.on('click', '[data-opt]', function () {
        $('#positive').val(d.options[Number($(this).data('opt'))]);
        dirty = true; counts(); analyse(); PC.closeSheet();
      });
      PC.sheet({ title: 'Critique', body: $b, wide: true });
    }, function (e) { PC.veil(false); PC.oops('Critique failed')(e); });
  }

  function aiRetarget() {
    var from = $('#f-target').val();
    var $b = $('<div class="col"></div>')
      .append('<p class="dim tiny">Translate this prompt so it survives a different renderer. The model rewrites the '
        + 'idiom; it does not just strip syntax.</p>')
      .append('<div class="field"><label>Translate to</label><select id="rt-to">' + PC.targetOptions(from === 'krea2' ? 'sdxl' : 'krea2') + '</select></div>');
    PC.sheet({
      title: 'Retarget', body: $b,
      buttons: [{ label: 'Cancel' }, {
        label: 'Translate', kind: 'primary', action: function () {
          var to = $('#rt-to').val();
          PC.veil(true, 'Translating…');
          PC.api('ai.retarget', aiOpts({
            positive: $('#positive').val(), negative: $('#negative').val(), from: from, to: to
          })).then(function (res) {
            PC.veil(false);
            if (!aiGuard(res)) return;
            var d = res.data;
            var $x = $('<div></div>')
              .append('<div class="row" style="margin-bottom:9px"><span class="badge accent">fidelity ' + PC.num(d.fidelity, 1) + '/10</span></div>')
              .append('<div class="well mono" style="white-space:pre-wrap;font-size:12px">' + PC.esc(d.positive) + '</div>')
              .append(d.negative ? '<div class="well mono" style="white-space:pre-wrap;font-size:12px;margin-top:7px;color:var(--bad)">' + PC.esc(d.negative) + '</div>' : '')
              .append(d.losses && d.losses.length
                ? '<div class="sect-title" style="margin-top:11px">What did not survive</div><ul class="tiny dim" style="margin:0;padding-left:17px">'
                  + d.losses.map(function (l) { return '<li>' + PC.esc(l) + '</li>'; }).join('') + '</ul>' : '');
            PC.sheet({
              title: 'Retargeted to ' + PC.targets[to].label, body: $x, wide: true,
              buttons: [
                { label: 'Close' },
                { label: 'Save as a new prompt', kind: 'primary', action: function () { forkFrom(d.positive, d.negative, null, to); } },
                { label: 'Load into the editor', action: function () {
                    $('#f-target').val(to); $('#positive').val(d.positive);
                    if (d.negative) $('#negative').val(d.negative);
                    dirty = true; targetChanged(); counts(); analyse();
                  } }
              ]
            });
          }, function (e) { PC.veil(false); PC.oops('Retarget failed')(e); });
        }
      }]
    });
  }

  function moreMenu() {
    var acts = [
      ['✎', 'Critique this prompt', 'A coach, not a score. Names the one thing most worth fixing.', aiCritique],
      ['⑃', 'Generate variations', 'Four standalone siblings, each twisted on a different axis.', aiVariations],
      ['⇄', 'Retarget to another renderer', 'Rewrite the idiom for a different model, not just the syntax.', aiRetarget],
      ['⊘', 'Suggest negatives', 'Ask what is likely to go wrong and exclude it.', aiNegatives],
      ['☆', 'Rate with the model', 'Six dimensions plus a self-check.', aiRate],
      ['🏷', 'Title, categorise and tag', 'Let the model do the filing.', aiClassify],
      ['◔', 'How this prompt was made', 'Every scrap of reasoning the model has left on it.', history],
      ['⑂', 'Fork this prompt', 'A copy that remembers where it came from.', function () { forkFrom(null); }],
      ['⌦', 'Delete this prompt', 'Gone from the library.', del]
    ];
    var $b = $('<div class="col" style="gap:5px"></div>');
    acts.forEach(function (a) {
      $('<button class="btn wide" style="height:auto;padding:9px 13px;justify-content:flex-start;text-align:left"></button>')
        .html('<span class="ico" style="margin-right:9px">' + a[0] + '</span><span><b>' + PC.esc(a[1])
          + '</b><br><span class="tiny dim">' + PC.esc(a[2]) + '</span></span>')
        .on('click', function () { PC.closeSheet(); setTimeout(a[3], 60); })
        .appendTo($b);
    });
    PC.sheet({ title: 'More', body: $b, buttons: [{ label: 'Close' }] });
  }

  /**
   * The reasoning, kept.
   *
   * Live thinking scrolls past once and is gone; this is the other half of the
   * bargain. Every run that touched this prompt and left a thought behind is
   * listed newest first, so the finished prompt can be read back to the
   * arguments that shaped it.
   */
  function history() {
    if (!cur || !cur.id) {
      PC.toast('Save this prompt first — reasoning is filed against a stored prompt.', { kind: 'warn' });
      return;
    }
    PC.api('runs.for', { id: cur.id, limit: 20 }, { post: false }).then(function (rows) {
      var $b = $('<div class="col" style="gap:10px"></div>');
      if (!rows.length) {
        $b.html('<div class="empty"><div class="big">◔</div><h3>Nothing recorded yet</h3>'
          + '<p>Reasoning is kept from the moment a model works on this prompt. Rewrite, rate or critique it '
          + '— whatever the model thinks on the way to its answer will be waiting here afterwards.</p></div>');
      } else {
        rows.forEach(function (r) {
          var trace = [];
          try { trace = JSON.parse(r.trace_json || '[]') || []; } catch (e) { trace = []; }
          var cached = Number(r.tokens_cached) || 0;
          $('<div class="well" style="padding:10px 12px"></div>')
            .append('<div class="row wrap" style="gap:6px;align-items:baseline">'
              + '<b class="mono">' + PC.esc(r.op) + '</b>'
              + '<span class="badge">' + PC.esc(r.provider) + ' · ' + PC.esc(r.model) + '</span>'
              + (Number(r.ok) ? '' : '<span class="badge bad">failed</span>')
              + (Number(r.web_search) ? '<span class="badge">⌖ web</span>' : '')
              + (cached ? '<span class="badge ok">' + Math.round(cached / Math.max(1, Number(r.tokens_in)) * 100)
                  + '% cached</span>' : '')
              + '<span class="grow"></span>'
              + '<span class="tiny dimmer" title="' + PC.esc(r.created_at) + '">'
              + PC.esc(PC.ago(r.created_at)) + ' · ' + (r.latency_ms || 0) + ' ms</span></div>')
            .append(PC.reasoningHtml({
              reasoning: r.reasoning || '',
              trace: trace,
              tokens_in: Number(r.tokens_in) || 0,
              tokens_out: Number(r.tokens_out) || 0,
              tokens_cached: cached,
              cache_hit: r.tokens_in ? Math.round(cached / Number(r.tokens_in) * 100) : 0
            }, { force: true }))
            .appendTo($b);
        });
      }
      PC.sheet({
        title: 'How this prompt was made',
        body: $b,
        wide: true,
        buttons: [{ label: 'Close' }]
      });
    }, PC.oops('Could not read the reasoning for this prompt'));
  }

  function del() {
    if (!cur) return;
    PC.confirm('Delete this prompt?', '“' + (cur.title || 'untitled') + '” and its version history will be removed. This cannot be undone.', 'Delete')
      .then(function (yes) {
        if (!yes) return;
        PC.api('prompts.delete', { id: cur.id }).then(function () {
          PC.toast('Deleted.', { kind: 'ok' });
          blank(); analyse(); refreshStats();
          libReload();
        }, PC.oops('Delete failed'));
      });
  }

  /** Save `text` as a child of the current prompt (or as a new one). */
  function forkFrom(text, neg, title, target) {
    var payload = {
      title: title || ($('#f-title').val() ? $('#f-title').val() + ' (fork)' : ''),
      positive: text || $('#positive').val(),
      negative: neg !== undefined && neg !== null ? neg : $('#negative').val(),
      notes: $('#f-notes').val(),
      target: target || $('#f-target').val(),
      category: $('#f-category').val(),
      tags: tags,
      origin: 'user'
    };
    if (cur) payload.parent_id = cur.id;

    PC.api('prompts.save', payload).then(function (p) {
      PC.toast('Saved as a new prompt.', { kind: 'ok' });
      refreshStats();
      libReload();
      load(p.id);
    }, PC.oops('Fork failed'));
  }

  function negPresets() {
    PC.api('negatives.list', {}, { post: false }).then(function (list) {
      var t = $('#f-target').val();
      var $b = $('<div class="col"></div>');
      list.sort(function (a, b) { return (b.target === t) - (a.target === t); });
      list.forEach(function (n) {
        var $c = $('<div class="well"></div>')
          .append('<div class="spread"><b>' + PC.esc(n.name) + '</b><span class="badge">' + PC.esc(n.target) + ' · ' + PC.esc(n.strength) + '</span></div>')
          .append('<div class="tiny dim" style="margin:4px 0">' + PC.esc(n.description) + '</div>')
          .append('<div class="mono tiny" style="white-space:pre-wrap;color:var(--bad)">' + PC.esc(n.body) + '</div>');
        $('<div class="row" style="margin-top:7px"></div>')
          .append($('<button class="btn sm">Replace</button>').on('click', function () {
            $('#negative').val(n.body); dirty = true; counts(); analyse(); PC.closeSheet();
          }))
          .append($('<button class="btn sm ghost">Append</button>').on('click', function () {
            var v = ($('#negative').val() || '').trim();
            $('#negative').val(v ? v.replace(/,\s*$/, '') + ', ' + n.body : n.body);
            dirty = true; counts(); analyse(); PC.closeSheet();
          }))
          .appendTo($c);
        $b.append($c);
      });
      PC.sheet({ title: 'Negative presets', body: $b, wide: true });
    }, PC.oops('Could not load presets'));
  }

  function paintMeta(p) {
    if (!p) { $('#f-meta-card').prop('hidden', true); return; }
    var html = '';
    function row(k, v) { if (v !== '' && v !== null && v !== undefined) html += '<dt>' + PC.esc(k) + '</dt><dd>' + v + '</dd>'; }
    row('id', p.uid ? '<span class="mono tiny">' + PC.esc(p.uid) + '</span>' : p.id);
    row('version', 'v' + p.version + (p.versions && p.versions.length > 1
      ? ' <a href="#" id="f-hist">(' + p.versions.length + ' saved)</a>' : ''));
    row('origin', PC.esc(p.origin));
    row('created', PC.esc(PC.ago(p.created_at)));
    row('updated', PC.esc(PC.ago(p.updated_at)));
    row('used', p.use_count + '×');
    row('tokens', '~' + p.token_est);
    if (p.lineage && p.lineage.length > 1) row('lineage', p.lineage.length + ' generations');
    if (p.collections && p.collections.length) {
      row('collections', p.collections.map(function (c) { return PC.esc(c.name); }).join(', '));
    }
    $('#f-meta').html(html);
    $('#f-meta-card').prop('hidden', false);
    $('#f-hist').on('click', function (e) { e.preventDefault(); history_(p); });
  }

  function history_(p) {
    var $b = $('<div class="col" style="gap:6px"></div>');
    (p.versions || []).forEach(function (v) {
      var $r = $('<div class="well spread"></div>')
        .append('<div><b>v' + v.version + '</b> <span class="tiny dim">' + PC.esc(v.title || '(untitled)')
          + ' · ' + PC.esc(PC.ago(v.created_at)) + (v.note ? ' · ' + PC.esc(v.note) : '') + '</span></div>');
      $('<button class="btn sm">Restore</button>').on('click', function () {
        PC.api('prompts.version.restore', { version_id: v.id }).then(function () {
          PC.closeSheet(); load(p.id); PC.toast('Restored v' + v.version + '.', { kind: 'ok' });
        }, PC.oops('Restore failed'));
      }).appendTo($r);
      $b.append($r);
    });
    PC.sheet({ title: 'Version history', body: $b });
  }

  PC.views.forge = F;
}(jQuery));
