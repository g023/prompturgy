/* ==========================================================================
   Prompturgy — Settings
   Every knob the rest of the program reads, in one place, described in
   English rather than in field names. Changes are held locally and written
   in a single call so a half-applied configuration is never possible.

   @author  g023 (github.com/g023)
   @license MIT
   ========================================================================== */
/* global jQuery, PC */

(function ($) {
  'use strict';

  var S = {};

  var val = {};        // working copy — what is on screen
  var saved = {};      // what the server last confirmed
  var defs = {};       // factory defaults, for the "differs" marks
  var modelCache = {}; // provider -> [model names]

  /* ==================================================================== *
   * Field definitions
   *
   * A declarative table beats a page of hand-written markup: the form, the
   * dirty tracking and the reset-to-default affordance all fall out of it.
   * ==================================================================== */

  function groups() {
    return [
      {
        title: 'Provider',
        note: 'Which model answers when you press Rewrite with AI, Conjure or Rate. Ollama runs on your own hardware and costs nothing; '
            + 'DeepSeek V4 Flash is faster, stronger, and can search the live web while it writes.',
        fields: [
          { k: 'provider', t: 'select', label: 'Active provider',
            opts: [['ollama', 'Ollama (local)'], ['deepseek', 'DeepSeek V4 Flash']],
            help: 'Everything in the Forge and the Lab uses this one.' },
          { k: 'fallback_provider', t: 'select', label: 'Fallback',
            opts: [['', 'None — fail loudly'], ['ollama', 'Ollama (local)'], ['deepseek', 'DeepSeek V4 Flash']],
            help: 'Tried once if the active provider is unreachable or returns nothing usable.' }
        ]
      },
      {
        title: 'Ollama',
        note: 'The server does not have to be this machine. Point the URL anywhere you can reach — a workstation '
            + 'on the LAN, a box with a real GPU — and Prompturgy will use it.',
        fields: [
          { k: 'ollama_url', t: 'text', label: 'Server URL', wide: true,
            ph: 'http://127.0.0.1:11434',
            help: 'Host and port only. Prompturgy appends <code class="mono">/api/chat</code> and '
                + '<code class="mono">/api/tags</code> itself.' },
          { k: 'ollama_model', t: 'model', label: 'Model', provider: 'ollama',
            help: 'Pulled live from the server. A 7B model is the smallest that reliably holds a JSON schema.' },
          { k: 'ollama_keep_alive', t: 'select', label: 'Keep loaded for',
            opts: [['0', 'Unload immediately'], ['5m', '5 minutes'], ['30m', '30 minutes'], ['-1', 'Until Ollama exits']],
            help: 'Longer means no reload pause between calls, at the cost of held VRAM.' },
          { k: 'ollama_timeout', t: 'int', label: 'Timeout', unit: 'seconds', min: 10, max: 900,
            help: 'A cold model on CPU can genuinely take three minutes for its first token.' }
        ]
      },
      {
        title: 'DeepSeek',
        note: 'The API key is read server-side from <code class="mono">K.dat</code> and never reaches this page. '
            + 'Calls go to the Responses API, which is what makes the built-in web search tool available.',
        fields: [
          { k: 'deepseek_url', t: 'text', label: 'API base', wide: true, ph: 'https://api.deepseek.com' },
          { k: 'deepseek_model', t: 'model', label: 'Model', provider: 'deepseek' },
          { k: 'deepseek_web_search', t: 'bool', label: 'Use the web search tool',
            help: 'Lets the model look up what a renderer actually responds to before it writes. Slower and more '
                + 'expensive, and worth it for Conjure and Research.' },
          { k: 'deepseek_effort', t: 'select', label: 'Reasoning effort',
            opts: [['low', 'Low — fastest'], ['medium', 'Medium'], ['high', 'High — best judgement']] },
          { k: 'deepseek_timeout', t: 'int', label: 'Timeout', unit: 'seconds', min: 30, max: 900,
            help: 'Web search runs inside the same request, so give it room.' },
          { k: 'deepseek_cache_optimize', t: 'bool', label: 'Optimise for the prefix cache', wide: true,
            help: 'V4 Flash bills repeated opening tokens at a fraction of fresh ones, but only when the request '
                + 'begins with the exact same bytes as a previous one. With this on, every operation is assembled '
                + 'with its unchanging half first — the task, the rubric, the rules — and your input last, '
                + 'so consecutive calls of the same kind share as long a prefix as possible. The run log shows what '
                + 'each call actually got back from the cache.' }
        ]
      },
      {
        title: 'Reasoning',
        note: 'Models that think before they answer usually think in the open. Prompturgy keeps that thinking '
            + 'instead of throwing it away: it is shown while the call is running, filed against the prompt '
            + 'afterwards, and readable in the run log for good.',
        fields: [
          { k: 'live_reasoning', t: 'bool', label: 'Watch the model think', wide: true,
            help: 'Streams the call so a small pane can report what the model is doing, what it is looking up and '
                + 'what it is thinking, live. The answer is reassembled identically either way — this costs '
                + 'nothing but a second connection while the call runs.' },
          { k: 'show_reasoning', t: 'bool', label: 'Keep the thinking with the answer', wide: true,
            help: 'Folds the reasoning away under every finished result, ready to be opened. Off hides it in the '
                + 'Forge; it is still recorded and still readable from the run log.' }
        ]
      },
      {
        title: 'Ollama sampling',
        note: 'How adventurous the local model is allowed to be. These knobs are Ollama\u2019s alone \u2014 a small '
            + 'local model wants a different temperature from a hosted frontier one, and sharing one slider meant '
            + 'tuning either one broke the other.',
        fields: [
          { k: 'ollama_temperature', t: 'range', label: 'Temperature', min: 0, max: 2, step: .05,
            help: 'Below 0.5 the model repeats its favourite images. Above 1.2 it stops obeying the brief.' },
          { k: 'ollama_top_p', t: 'range', label: 'Top-p', min: .1, max: 1, step: .01 },
          { k: 'ollama_top_k', t: 'int', label: 'Top-k', min: 0, max: 200, help: '0 disables it.' },
          { k: 'ollama_repeat_penalty', t: 'range', label: 'Repeat penalty', min: 1, max: 1.5, step: .01,
            help: 'Prompt writing rewards a firm hand here \u2014 comma-separated tags invite loops.' },
          { k: 'ollama_num_ctx', t: 'int', label: 'Context window', unit: 'tokens', min: 512, max: 131072,
            help: 'Must fit the model. Too large silently costs a great deal of memory.' },
          { k: 'ollama_max_tokens', t: 'int', label: 'Maximum reply', unit: 'tokens', min: 128, max: 32000 },
          { k: 'ollama_seed', t: 'text', label: 'Seed', ph: 'random each call',
            help: 'Set a number to make the model reproducible \u2014 useful when comparing two prompts fairly.' }
        ]
      },
      {
        title: 'DeepSeek sampling',
        note: 'DeepSeek exposes fewer knobs than Ollama: no top-k, no repeat penalty, and the context window is '
            + 'fixed by the service. Reasoning effort, above, does more for output quality than temperature does.',
        fields: [
          { k: 'deepseek_temperature', t: 'range', label: 'Temperature', min: 0, max: 2, step: .05 },
          { k: 'deepseek_top_p', t: 'range', label: 'Top-p', min: .1, max: 1, step: .01 },
          { k: 'deepseek_max_tokens', t: 'int', label: 'Maximum reply', unit: 'tokens', min: 128, max: 32000,
            help: 'Web search runs inside the same budget, so it is raised automatically when search is on.' }
        ]
      },
      {
        title: 'System prompt',
        note: 'The standing instruction every generation is given. Leave it empty to use the one Prompturgy builds '
            + 'from the renderer profile; write your own to take the whole thing over. Individual prompts can carry '
            + 'their own, which wins over this.',
        card: 'sysprompt',
        fields: [
          { k: 'system_template', t: 'area', label: 'Template', wide: true, rows: 12,
            ph: 'Empty \u2014 using the built-in prompt.' }
        ]
      },
      {
        title: 'Behaviour',
        note: 'What Prompturgy does on your behalf without being asked twice.',
        fields: [
          { k: 'default_target', t: 'target', label: 'Default renderer',
            help: 'What a new prompt starts as, and what the Conjurer writes for.' },
          { k: 'style_persona', t: 'text', label: 'House voice', wide: true,
            ph: 'cinematic photographer',
            help: 'Prepended to the system prompt. “technical illustrator”, “1970s album cover artist”, whatever '
                + 'you want the model to sound like by default.' },
          { k: 'auto_rate', t: 'bool', label: 'Let the model rate what you have not',
            help: 'A prompt with no human score gets a machine one, so nothing sits unjudged.' },
          { k: 'auto_rate_delay', t: 'int', label: 'Wait before auto-rating', unit: 'seconds', min: 0, max: 600,
            help: '0 rates on save. A delay gives you time to score it yourself first.' },
          { k: 'auto_tag', t: 'bool', label: 'Tag new prompts automatically' },
          { k: 'auto_title', t: 'bool', label: 'Title untitled prompts automatically' },
          { k: 'self_critique', t: 'bool', label: 'Make the model grade its own output',
            help: 'A second pass where the model criticises what it just wrote. Costs one extra call and reliably '
                + 'catches its own clichés.' },
          { k: 'system_extra', t: 'area', label: 'Extra system instruction', wide: true,
            ph: 'Never include text or watermarks. Prefer natural light.',
            help: 'Appended to every system prompt. Standing rules go here.' }
        ]
      },
      {
        title: 'Interface',
        note: 'Local to this browser only in effect, but stored in the database so it follows the project.',
        fields: [
          { k: 'theme', t: 'select', label: 'Appearance',
            opts: [['auto', 'Match the system'], ['light', 'Light'], ['dark', 'Dark']] },
          { k: 'accent', t: 'accent', label: 'Accent' },
          { k: 'glass_intensity', t: 'select', label: 'Glass',
            opts: [['0', 'Off — flat surfaces'], ['1', 'Subtle'], ['2', 'Standard'], ['3', 'Heavy']],
            help: 'Backdrop blur is expensive. Turn it off if scrolling stutters.' },
          { k: 'reduce_motion', t: 'bool', label: 'Reduce motion',
            help: 'Removes transitions and the view-change animation.' },
          { k: 'page_size', t: 'int', label: 'Library page size', unit: 'prompts', min: 10, max: 200 }
        ]
      }
    ];
  }

  /** The nine presets are picked to stay legible against both themes. */
  var ACCENTS = [
    ['#4f7cf0', 'Azure'], ['#8b5cf6', 'Violet'], ['#06b6d4', 'Cyan'],
    ['#10b981', 'Jade'], ['#f59e0b', 'Amber'], ['#ef4444', 'Vermilion'],
    ['#ec4899', 'Magenta'], ['#64748b', 'Graphite'], ['#0ea5e9', 'Sky']
  ];

  /* ==================================================================== *
   * Mount
   * ==================================================================== */

  S.mount = function () {
    $('#s-save').on('click', save);
    $('#s-reset').on('click', reset);

    $('#s-body')
      .on('change input', '[data-k]', function () {
        var $f = $(this);
        var k = $f.data('k');
        var t = $f.data('t');
        var v;
        if (t === 'bool') v = $f.is(':checked');
        else if (t === 'int') v = $f.val() === '' ? 0 : parseInt($f.val(), 10);
        else if (t === 'range') v = parseFloat($f.val());
        else v = $f.val();
        set(k, v);
      })
      .on('click', '[data-accent]', function () { set('accent', $(this).data('accent')); paint(); })
      .on('click', '[data-revert]', function () {
        set($(this).data('revert'), defs[$(this).data('revert')]);
        paint();
      })
      .on('click', '#s-probe', probe)
      .on('click', '#s-refresh-models', function () {
        modelCache = {};
        paint();
      });

    load();
  };

  S.show = function () { if (!Object.keys(saved).length) load(); };

  function load() {
    return PC.api('settings.get', {}, { post: false }).then(function (r) {
      saved = r.settings;
      defs = r.defaults;
      val = $.extend({}, r.settings);
      paint();
    }, PC.oops('Could not load settings'));
  }

  /** A change to appearance is applied at once — you should see it, not imagine it. */
  function set(k, v) {
    val[k] = v;
    if (k === 'theme' || k === 'accent' || k === 'glass_intensity' || k === 'reduce_motion') {
      PC.applyLook(val);
    }
    dirty();
  }

  function dirty() {
    var n = changed().length;
    $('#s-save').prop('disabled', !n).text(n ? 'Save ' + n + ' change' + (n === 1 ? '' : 's') : 'Save settings');
    $('#s-body [data-k]').each(function () {
      var k = $(this).data('k');
      $(this).closest('.field').toggleClass('changed', String(val[k]) !== String(saved[k]));
    });
  }

  function changed() {
    return Object.keys(val).filter(function (k) { return String(val[k]) !== String(saved[k]); });
  }

  /* ==================================================================== *
   * Painting
   * ==================================================================== */

  function paint() {
    var html = groups().map(section).join('');
    $('#s-body').html(html + footer());
    dirty();
    groups().forEach(function (g) {
      g.fields.forEach(function (f) { if (f.t === 'model') fillModels(f); });
    });
    loadTarget(tKey || String(val.default_target || ''));
    if (!Object.keys(sysTokens).length) {
      PC.api('system.get', { target: String(val.default_target || '') }, { post: false }).then(function (r) {
        sysTokens = r.tokens || {};
        $('#s-sys-tokens').html(tokenHelp());
      }, function () {});
    }
  }

  function section(g) {
    return '<div class="card"><h3>' + PC.esc(g.title) + '</h3>'
      + (g.note ? '<p class="dim tiny">' + g.note + '</p>' : '')
      + '<div class="fields">' + g.fields.map(field).join('') + '</div>'
      + (g.title === 'Provider' ? probeBar() : '')
      + (g.card === 'sysprompt' ? sysBar() : '')
      + '</div>'
      + (g.card === 'sysprompt' ? targetCard() : '');
  }

  function field(f) {
    var v = val[f.k];
    var isDef = String(v) === String(defs[f.k]);
    return '<div class="field' + (f.wide ? ' wide' : '') + '">'
      + '<label>' + PC.esc(f.label)
      + (isDef ? '' : ' <button class="revert" type="button" data-revert="' + PC.esc(f.k)
          + '" title="Back to the default (' + PC.esc(String(defs[f.k]) || 'empty') + ')">↺</button>')
      + '</label>'
      + '<div class="ctl">' + control(f, v) + '</div>'
      + (f.help ? '<p class="hint">' + f.help + '</p>' : '')
      + '</div>';
  }

  function control(f, v) {
    var a = 'data-k="' + PC.esc(f.k) + '" data-t="' + f.t + '"';

    switch (f.t) {
      case 'bool':
        return '<label class="switch"><input type="checkbox" ' + a + (v ? ' checked' : '')
          + '><span class="track"></span></label>';

      case 'select':
        return '<select ' + a + '>' + f.opts.map(function (o) {
          return '<option value="' + PC.esc(o[0]) + '"'
            + (String(o[0]) === String(v) ? ' selected' : '') + '>' + PC.esc(o[1]) + '</option>';
        }).join('') + '</select>';

      case 'target':
        return '<select ' + a + '>' + PC.targetOptions(String(v)) + '</select>';

      case 'model':
        return '<select ' + a + ' id="s-model-' + f.provider + '">'
          + '<option value="' + PC.esc(String(v)) + '" selected>' + PC.esc(String(v) || '—') + '</option></select>'
          + (f.provider === 'ollama'
              ? ' <button class="btn sm ghost" type="button" id="s-refresh-models">Refresh</button>' : '');

      case 'range':
        return '<input type="range" ' + a + ' min="' + f.min + '" max="' + f.max + '" step="' + f.step
          + '" value="' + Number(v) + '"><output class="mono">' + PC.num(v, 2) + '</output>';

      case 'int':
        return '<input type="number" ' + a + ' min="' + f.min + '" max="' + f.max + '" value="'
          + (v === '' || v === null ? '' : parseInt(v, 10)) + '">'
          + (f.unit ? '<span class="unit">' + PC.esc(f.unit) + '</span>' : '');

      case 'area':
        return '<textarea ' + a + ' rows="' + (f.rows || 3) + '" placeholder="' + PC.esc(f.ph || '') + '">'
          + PC.esc(String(v || '')) + '</textarea>';

      case 'accent':
        return '<div class="swatches">' + ACCENTS.map(function (c) {
          return '<button type="button" class="sw' + (String(v).toLowerCase() === c[0] ? ' on' : '')
            + '" data-accent="' + c[0] + '" style="background:' + c[0] + '" title="' + PC.esc(c[1]) + '"></button>';
        }).join('') + '</div>';

      default:
        return '<input type="text" ' + a + ' value="' + PC.esc(String(v == null ? '' : v))
          + '" placeholder="' + PC.esc(f.ph || '') + '" spellcheck="false">';
    }
  }

  /** The range control's readout has to follow the thumb, which needs no round trip. */
  $(document).on('input', '#s-body input[type=range]', function () {
    $(this).next('output').text(PC.num(parseFloat($(this).val()), 2));
  });

  function footer() {
    var n = changed();
    if (!n.length) return '<p class="tiny dimmer" style="text-align:center">Everything here matches what is saved.</p>';
    return '<div class="well"><b>Unsaved</b> <span class="dim tiny">'
      + n.map(function (k) { return '<code class="mono">' + PC.esc(k) + '</code>'; }).join(' ')
      + '</span></div>';
  }

  /* ==================================================================== *
   * Model lists and reachability
   * ==================================================================== */

  function fillModels(f) {
    var $sel = $('#s-model-' + f.provider);
    if (!$sel.length) return;

    function draw(list) {
      var cur = String(val[f.k] || '');
      if (cur && list.indexOf(cur) < 0) list = [cur].concat(list);
      $sel.html(list.map(function (m) {
        return '<option value="' + PC.esc(m) + '"' + (m === cur ? ' selected' : '') + '>' + PC.esc(m) + '</option>';
      }).join('') || '<option value="">none reachable</option>');
    }

    if (modelCache[f.provider]) { draw(modelCache[f.provider]); return; }

    PC.api('models', { provider: f.provider }, { post: false }).then(function (r) {
      modelCache[f.provider] = r.models || [];
      draw(modelCache[f.provider]);
    }, function () {
      draw([]);
    });
  }

  /* ==================================================================== *
   * System prompt
   *
   * The template is an ordinary setting, so the textarea above already saves
   * it. What it needs on top is a way to see the built-in prompt, to start
   * from a copy of it, and to check what the tokens expand to before saving.
   * ==================================================================== */

  var sysTokens = {};   // token name -> what it expands to, straight from the server

  function sysBar() {
    return '<div class="row wrap" style="gap:8px;margin-top:11px;align-items:center">'
      + '<button class="btn sm" type="button" id="s-sys-default">Start from the built-in prompt</button>'
      + '<button class="btn sm ghost" type="button" id="s-sys-preview">Preview</button>'
      + '<span class="dim tiny" id="s-sys-out"></span></div>'
      + '<p class="hint" id="s-sys-tokens">' + tokenHelp() + '</p>'
      + '<pre class="pre" id="s-sys-render" hidden></pre>';
  }

  function tokenHelp() {
    var keys = Object.keys(sysTokens || {});
    if (!keys.length) return '';
    return 'Tokens, replaced when the prompt is built: '
      + keys.map(function (k) {
          return '<code class="mono" title="' + PC.esc(sysTokens[k]) + '">{{' + PC.esc(k) + '}}</code>';
        }).join(' ')
      + ' \u2014 <code class="mono">{{default}}</code> is the whole built-in prompt, so you can append to it '
      + 'rather than replace it.';
  }

  function sysPost(fn) {
    return PC.api('system.preview', {
      target: String(val.default_target || ''),
      template: String(val.system_template || '')
    }).then(fn, PC.oops('Could not render the system prompt'));
  }

  $(document)
    .on('click', '#s-sys-default', function () {
      PC.api('system.get', { target: String(val.default_target || '') }, { post: false }).then(function (r) {
        sysTokens = r.tokens || {};
        function apply() {
          set('system_template', r['default']);
          paint();
          $('#s-sys-out').text('Copied. Edit freely \u2014 nothing is saved until you press Save.');
        }
        // window.confirm blocks the browser extension, so never use it here.
        if (String(val.system_template || '').trim() === '') { apply(); return; }
        PC.confirm('Replace your template?',
          'The template you have written is replaced with a copy of the built-in prompt. Nothing is saved until '
          + 'you press Save, so you can still walk away from it.', 'Replace')
          .then(function (yes) { if (yes) apply(); });
      }, PC.oops('Could not load the built-in prompt'));
    })
    .on('click', '#s-sys-preview', function () {
      $('#s-sys-out').text('Rendering\u2026');
      sysPost(function (r) {
        $('#s-sys-render').text(r.effective).prop('hidden', false);
        $('#s-sys-out').text('This is what the model is handed for '
          + String(val.default_target || 'the default renderer') + '.');
      });
    });

  /* ==================================================================== *
   * Per-image-model profiles
   *
   * Each renderer ships with a profile — its style vocabulary, its token
   * budget, the rules it obeys. Edits are stored as a diff against the
   * shipped profile, so "reset" is exact and an upgrade to the shipped one
   * still reaches a renderer you have only lightly touched.
   * ==================================================================== */

  var tKey = '';
  var tData = null;

  function targetCard() {
    return '<div class="card" id="s-targets">'
      + '<h3>Image model settings</h3>'
      + '<p class="dim tiny">Every renderer Prompturgy writes for has its own profile: the vocabulary it likes, '
      + 'the length it tolerates, the rules the model is told to obey. Edit one here and every prompt written for '
      + 'that renderer follows.</p>'
      + '<div class="row" style="gap:8px;align-items:center;margin-bottom:10px">'
      + '<select id="s-t-pick">' + PC.targetOptions(tKey || String(val.default_target || '')) + '</select>'
      + '<button class="btn sm ghost" type="button" id="s-t-reset">Reset this renderer</button>'
      + '<span class="dim tiny" id="s-t-out"></span></div>'
      + '<div id="s-t-body">' + (tData ? targetFields() : '<p class="dim tiny">Loading\u2026</p>') + '</div>'
      + '</div>';
  }

  /* The four vocabulary fields are enumerations the compiler switches on, so
     they are pickers rather than free text — a typo here would quietly stop a
     renderer compiling at all. */
  var T_ENUM = {
    style: [['prose', 'Prose — flowing description'], ['tags', 'Tags — comma-separated'],
            ['hybrid', 'Hybrid — prose plus tags']],
    weights: [['none', 'None'], ['inline-negative', 'Inline negative'], ['a1111', 'A1111 (word:1.2)'],
              ['double-colon', 'Double colon (word::2)']],
    negative: [['prose', 'Written into the positive as prose'], ['inline', 'Inline'],
               ['field', 'Its own field'], ['param', 'A parameter (--no ...)']],
    artist_names: [['weak', 'Weak — mostly ignored'], ['medium', 'Medium'], ['strong', 'Strong — a real lever']]
  };

  var T_LABELS = {
    label: 'Name', vendor: 'Vendor', style: 'Prompt style', weights: 'Weight syntax',
    negative: 'Negative prompt', artist_names: 'Artist names', token_budget: 'Token budget',
    ideal_words: 'Ideal length (words)', supports_break: 'Supports BREAK',
    quality_boosters: 'Quality boosters help', blurb: 'Description',
    order: 'Clause order', rules: 'Rules given to the model'
  };

  function targetFields() {
    var ed = tData.editable;
    var p = tData.profile;
    var edited = tData.edited || [];

    return '<div class="fields">' + Object.keys(ed).map(function (k) {
      var t = ed[k];
      var v = p[k];
      var isEdited = edited.indexOf(k) >= 0;
      var ctl;

      if (t === 'bool') {
        ctl = '<label class="switch"><input type="checkbox" data-tk="' + k + '" data-tt="bool"'
          + (v ? ' checked' : '') + '><span class="track"></span></label>';
      } else if (t === 'int') {
        ctl = '<input type="number" data-tk="' + k + '" data-tt="int" min="0" max="100000" value="'
          + parseInt(v || 0, 10) + '">';
      } else if (t === 'pair') {
        ctl = '<input type="text" data-tk="' + k + '" data-tt="pair" value="'
          + PC.esc((v || []).join('\u2013')) + '" placeholder="40\u201390" spellcheck="false">';
      } else if (t === 'lines') {
        ctl = '<textarea data-tk="' + k + '" data-tt="lines" rows="' + (k === 'rules' ? 8 : 4)
          + '" spellcheck="false">' + PC.esc((v || []).join('\n')) + '</textarea>';
      } else if (T_ENUM[k]) {
        ctl = '<select data-tk="' + k + '" data-tt="string">' + T_ENUM[k].map(function (o) {
          return '<option value="' + PC.esc(o[0]) + '"' + (String(o[0]) === String(v) ? ' selected' : '')
            + '>' + PC.esc(o[1]) + '</option>';
        }).join('') + '</select>';
      } else if (k === 'blurb') {
        ctl = '<textarea data-tk="' + k + '" data-tt="string" rows="2">' + PC.esc(String(v || '')) + '</textarea>';
      } else {
        ctl = '<input type="text" data-tk="' + k + '" data-tt="string" value="' + PC.esc(String(v == null ? '' : v))
          + '" spellcheck="false">';
      }

      var wide = t === 'lines' || k === 'blurb' || k === 'style' || k === 'negative';
      return '<div class="field' + (wide ? ' wide' : '') + (isEdited ? ' changed' : '') + '">'
        + '<label>' + PC.esc(T_LABELS[k] || k)
        + (isEdited ? ' <span class="tiny dim">edited</span>' : '') + '</label>'
        + '<div class="ctl">' + ctl + '</div></div>';
    }).join('') + '</div>'
      + '<div class="row" style="gap:8px;margin-top:11px">'
      + '<button class="btn sm" type="button" id="s-t-save">Save this renderer</button>'
      + '<span class="dim tiny">Fields left identical to the shipped profile are not stored, so a reset is exact.'
      + '</span></div>';
  }

  function loadTarget(key) {
    tKey = key;
    tData = null;
    $('#s-t-body').html('<p class="dim tiny">Loading\u2026</p>');
    PC.api('targets.get', { key: key }, { post: false }).then(function (r) {
      tData = r;
      $('#s-t-body').html(targetFields());
      $('#s-t-out').text('');
    }, PC.oops('Could not load that renderer'));
  }

  function collectTarget() {
    var out = {};
    $('#s-t-body [data-tk]').each(function () {
      var $f = $(this);
      var k = $f.data('tk');
      var t = $f.data('tt');
      if (t === 'bool') out[k] = $f.is(':checked');
      else if (t === 'int') out[k] = parseInt($f.val(), 10) || 0;
      else if (t === 'pair') {
        var n = String($f.val()).split(/[^0-9]+/).filter(Boolean).map(Number);
        out[k] = [n[0] || 0, n[1] || n[0] || 0];
      } else if (t === 'lines') {
        out[k] = String($f.val()).split(/\r?\n/).map(function (x) { return x.trim(); }).filter(Boolean);
      } else out[k] = String($f.val());
    });
    return out;
  }

  $(document)
    .on('change', '#s-t-pick', function () { loadTarget(String($(this).val())); })
    .on('click', '#s-t-save', function () {
      PC.busy($('#s-t-save'), PC.api('targets.save', { key: tKey, profile: collectTarget() })
        .then(function (r) {
          tData.profile = r.profile;
          tData.edited = r.edited || [];
          $('#s-t-body').html(targetFields());
          $('#s-t-out').text(tData.edited.length
            ? tData.edited.length + ' field' + (tData.edited.length === 1 ? '' : 's') + ' differ from the shipped profile.'
            : 'Identical to the shipped profile.');
          if (PC.targets && PC.targets[tKey]) PC.targets[tKey] = r.profile;
          PC.toast('Renderer saved.', { kind: 'ok' });
        }, PC.oops('Could not save that renderer')));
    })
    .on('click', '#s-t-reset', function () {
      PC.confirm('Reset this renderer?',
        'Every edit to this renderer\u2019s profile is discarded and the shipped one comes back. '
        + 'Your prompts are untouched.', 'Reset').then(function (yes) {
        if (!yes) return;
        PC.api('targets.reset', { key: tKey }).then(function (r) {
          tData.profile = r.profile;
          tData.edited = [];
          $('#s-t-body').html(targetFields());
          $('#s-t-out').text('Back to the shipped profile.');
          if (PC.targets && PC.targets[tKey]) PC.targets[tKey] = r.profile;
        }, PC.oops('Could not reset that renderer'));
      });
    });

  function probeBar() {
    return '<div class="row" style="gap:8px;margin-top:11px;align-items:center">'
      + '<button class="btn sm" type="button" id="s-probe">Test both providers</button>'
      + '<span class="dim tiny" id="s-probe-out">Save first — the test uses the stored settings, not the ones on '
      + 'screen.</span></div>';
  }

  function probe() {
    $('#s-probe-out').text('Testing…');
    PC.api('health.all', {}, { post: false }).then(function (h) {
      var out = Object.keys(h).map(function (p) {
        var r = h[p];
        return '<span class="badge ' + (r.ok ? 'ok' : 'bad') + '" title="'
          + PC.esc(r.ok ? (r.endpoint || '') + ' · ' + (r.latency_ms || 0) + ' ms' : (r.error || 'unreachable'))
          + '">' + PC.esc(p) + ' ' + (r.ok ? (r.latency_ms || 0) + ' ms' : 'unreachable') + '</span>';
      }).join(' ');
      $('#s-probe-out').html(out);
      PC.health();
    }, function (e) {
      $('#s-probe-out').text(e.message);
    });
  }

  /* ==================================================================== *
   * Persistence
   * ==================================================================== */

  function save() {
    var patch = {};
    changed().forEach(function (k) { patch[k] = val[k]; });
    if (!Object.keys(patch).length) return;

    PC.status('Saving settings…');
    PC.api('settings.save', { settings: patch }).then(function (s) {
      saved = s;
      val = $.extend({}, s);
      PC.settings = s;
      PC.applyLook(s);
      PC.setProvider();
      PC.health();
      modelCache = {};
      paint();
      PC.status('Ready.');
      PC.toast('Settings saved.', { kind: 'ok' });
    }, PC.oops('Could not save settings'));
  }

  function reset() {
    PC.confirm('Restore every default?',
      'All settings go back to the factory values, including the Ollama address and the model choice. '
      + 'Your prompts, tags and collections are untouched.',
      'Restore defaults'
    ).then(function (yes) {
      if (!yes) return;
      PC.api('settings.reset', {}).then(function (s) {
        saved = s;
        val = $.extend({}, s);
        PC.settings = s;
        PC.applyLook(s);
        PC.setProvider();
        PC.health();
        modelCache = {};
        paint();
        PC.toast('Defaults restored.', { kind: 'ok' });
      }, PC.oops('Could not restore defaults'));
    });
  }

  PC.views.settings = S;
}(jQuery));
