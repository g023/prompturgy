/* ==========================================================================
   Prompturgy — Insights
   Scouting reports, and the conversations that continue them.

   A scouting run costs a slow web search against a paid provider, so the
   report is kept, not printed once: the list on the left is everything the
   app has ever learned about a renderer, and the panel on the right is one
   report open for reading — and for asking. The thread underneath a report is
   the point of the tab. The report answers the question you knew to ask; the
   thread is for the one you only thought of afterwards.

   @author  g023 (github.com/g023)
   @license MIT
   ========================================================================== */
/* global jQuery, PC */

(function ($) {
  'use strict';

  var S = {};

  var reports = [];      // the current (filtered) list
  var current = null;    // the open report, with its messages
  var over = null;       // coverage overview
  var filter = { target: '', q: '' };
  var pending = null;    // the in-flight load, so mount and show do not race

  /* ------------------------------------------------------------------ *
   * Mount
   * ------------------------------------------------------------------ */

  S.mount = function () {
    $('#in-target')
      .html('<option value="">All renderers</option>' + PC.targetOptions(''))
      .val(filter.target)
      .on('change', function () {
        filter.target = $(this).val();
        load();
      });

    $('#in-q').on('input', PC.debounce(function () {
      filter.q = $(this).val();
      load();
    }, 260));

    $('#in-new').on('click', function () { S.scout(filter.target || undefined); });
    $('#in-refresh').on('click', function () { load(current && current.id); });

    $('#in-list')
      .on('click', '[data-report]', function () { open(Number($(this).data('report'))); })
      .on('click', '[data-scout]', function (e) {
        e.stopPropagation();
        S.scout(String($(this).data('scout')));
      });

    bindDetail();
    load();
  };

  /**
   * Arriving from elsewhere: a number opens that report, a target string
   * filters to it, nothing at all just shows what is there.
   */
  S.show = function (arg) {
    if (typeof arg === 'number' && arg > 0) { load(arg); return; }
    if (typeof arg === 'string' && arg !== '') {
      filter.target = arg;
      $('#in-target').val(arg);
      load();
      return;
    }
    if (pending) return;                       // mount is already fetching
    if (!reports.length || !current) load(current && current.id);
    else paintList();
  };

  /* ------------------------------------------------------------------ *
   * Loading
   * ------------------------------------------------------------------ */

  function load(selectId) {
    pending = $.when(
      PC.api('insights.list', { target: filter.target, q: filter.q }, { post: false }),
      PC.api('insights.overview', {}, { post: false })
    ).then(function (rows, ov) {
      reports = rows || [];
      over = ov || null;
      paintMeta();
      paintList();

      var want = selectId || (current && current.id);
      var still = reports.filter(function (r) { return r.id === want; }).length;
      if (want && (still || selectId)) open(want);
      else if (reports.length) open(reports[0].id);
      else { current = null; paintDetail(); }
    }, PC.oops('Could not load the insights')).always(function () { pending = null; });
    return pending;
  }

  function paintMeta() {
    if (!over) return;
    $('#in-meta').text(over.reports
      ? over.reports + (over.reports === 1 ? ' report' : ' reports') + ' · '
        + over.covered + ' of ' + (over.targets || []).length + ' renderers'
        + (over.follow_ups ? ' · ' + over.follow_ups + ' follow-ups' : '')
      : '');
  }

  /* ------------------------------------------------------------------ *
   * The list, and what is missing from it
   * ------------------------------------------------------------------ */

  function paintList() {
    var html = '';

    if (!reports.length) {
      html += '<p class="dimmer tiny" style="padding:6px 2px">'
        + (filter.q || filter.target ? 'Nothing matches that filter.' : 'No reports yet.') + '</p>';
    } else {
      html += '<div class="facet"><h4>Reports</h4><div class="col" style="gap:4px">'
        + reports.map(function (r) {
            return '<div class="in-row' + (current && current.id === r.id ? ' on' : '') + '" data-report="' + r.id + '">'
              + '<div class="spread"><b>' + PC.esc(r.label) + '</b>'
              + '<span class="tiny dimmer">' + PC.esc(PC.ago(r.updated_at)) + '</span></div>'
              + '<div class="tiny dim ell">' + PC.esc(r.question || r.summary || 'General scouting') + '</div>'
              + '<div class="row tiny dimmer" style="gap:6px;margin-top:3px">'
              + (r.is_pinned ? '<span title="Pinned">📌</span>' : '')
              + (r.follow_ups ? '<span class="badge accent">' + r.follow_ups + ' asked</span>' : '')
              + '<span>' + (r.findings || []).length + ' findings</span>'
              + '</div></div>';
          }).join('')
        + '</div></div>';
    }

    // The gap is worth showing: a renderer you write prompts for and have never
    // scouted is exactly the one worth spending a search on.
    var gaps = ((over && over.targets) || []).filter(function (t) { return !t.reports; });
    if (gaps.length) {
      html += '<div class="facet"><h4>Never scouted</h4><div class="col" style="gap:3px">'
        + gaps.map(function (t) {
            return '<div class="opt" data-scout="' + PC.esc(t.target) + '" title="Scout ' + PC.esc(t.label) + '">'
              + '<span class="grow ell">' + PC.esc(t.label) + '</span>'
              + (t.prompts ? '<span class="n">' + t.prompts + ' prompts</span>' : '')
              + '</div>';
          }).join('')
        + '</div></div>';
    }

    $('#in-list').html(html);
  }

  /* ------------------------------------------------------------------ *
   * One report
   * ------------------------------------------------------------------ */

  function open(id) {
    return PC.api('insights.get', { id: id }, { post: false }).then(function (r) {
      current = r;
      paintList();
      paintDetail();
      $('#in-detail').scrollTop(0);
    }, PC.oops('Could not open that report'));
  }

  function list(title, xs, cls) {
    if (!xs || !xs.length) return '';
    return '<div class="sect-title">' + PC.esc(title) + '</div>'
      + '<ul class="in-list ' + (cls || '') + '">'
      + xs.map(function (x) { return '<li>' + PC.esc(x) + '</li>'; }).join('')
      + '</ul>';
  }

  function sources(cites) {
    if (!cites || !cites.length) return '';
    return '<div class="sect-title">Sources</div><ul class="in-list tiny">'
      + cites.map(function (c) {
          if (typeof c === 'string') return '<li>' + PC.esc(c) + '</li>';
          return '<li>' + (c.url
            ? '<a href="' + PC.esc(c.url) + '" target="_blank" rel="noopener noreferrer">'
              + PC.esc(c.title || c.url) + '</a>'
            : PC.esc(c.query || '')) + '</li>';
        }).join('') + '</ul>';
  }

  /** An example prompt is the one thing here you can act on directly. */
  function example(text, tag) {
    if (!text) return '';
    return '<div class="sect-title">Example prompt</div>'
      + '<div class="well mono in-example" style="white-space:pre-wrap;font-size:12px">' + PC.esc(text) + '</div>'
      + '<div class="row" style="margin-top:7px">'
      + '<button class="btn sm ghost" data-copy="' + tag + '">Copy</button>'
      + '<button class="btn sm ghost" data-forge="' + tag + '">Open in the Forge</button>'
      + '<button class="btn sm primary" data-save="' + tag + '">Save as a prompt</button>'
      + '</div>';
  }

  function paintDetail() {
    var $d = $('#in-detail');

    if (!current) {
      $d.html('<div class="empty"><div class="big">⌖</div><h3>'
        + (reports.length ? 'Pick a report' : 'Nothing scouted yet') + '</h3>'
        + '<p>Scouting sends DeepSeek to the open web to find what practitioners have actually learned '
        + 'about a renderer — model cards, prompt guides, failure modes — and files the report here so it '
        + 'can be read, searched and argued with later.</p>'
        + '<p class="tiny">It needs DeepSeek; Ollama has no web access.</p>'
        + '<button class="btn primary" data-first>⌖ Scout a renderer</button></div>');
      $d.find('[data-first]').on('click', function () { S.scout(filter.target || undefined); });
      return;
    }

    var r = current;
    var html = '<div class="in-head">'
      + '<div class="spread"><h3>' + PC.esc(r.title || r.label) + '</h3>'
      + '<div class="row">'
      + '<button class="btn sm ghost" data-pin title="Keep this at the top of the list">'
        + (r.is_pinned ? '📌 Pinned' : 'Pin') + '</button>'
      + '<button class="btn sm ghost" data-md title="Copy the whole report as markdown">Copy as markdown</button>'
      + (r.run_id ? '<button class="btn sm ghost" data-run="' + r.run_id + '">The run</button>' : '')
      + '<button class="btn sm danger" data-del>Delete</button>'
      + '</div></div>'
      + '<div class="row wrap tiny dimmer" style="gap:7px;margin-top:4px">'
      + '<span class="badge accent">' + PC.esc(r.label) + '</span>'
      + (r.provider ? '<span class="badge">' + PC.esc(r.provider) + (r.model ? ' · ' + PC.esc(r.model) : '') + '</span>' : '')
      + '<span>scouted ' + PC.esc(PC.ago(r.created_at)) + '</span>'
      + (r.saved_to ? '<span>· filed at <code class="mono">' + PC.esc(r.saved_to) + '</code></span>' : '')
      + '</div>'
      + (r.question ? '<p class="dim tiny" style="margin-top:7px">Asked: ' + PC.esc(r.question) + '</p>' : '')
      + '</div>';

    html += '<div class="card"><p style="margin:0">' + PC.esc(r.summary || 'No summary came back.') + '</p></div>';

    html += '<div class="card">' + list('Findings', r.findings) + '</div>';

    if ((r.do || []).length || (r.avoid || []).length) {
      html += '<div class="form-grid">'
        + '<div class="card">' + list('Do', r.do, 'good') + '</div>'
        + '<div class="card">' + list('Avoid', r.avoid, 'bad') + '</div>'
        + '</div>';
    }

    if (r.example) html += '<div class="card">' + example(r.example, 'report') + '</div>';
    if ((r.citations || []).length) html += '<div class="card">' + sources(r.citations) + '</div>';

    html += thread(r);

    $('#in-detail').html(html);
  }

  /* ------------------------------------------------------------------ *
   * The conversation
   * ------------------------------------------------------------------ */

  /** Answers come back as prose with "- " lists; render that much, nothing more. */
  function prose(text) {
    var blocks = String(text || '').split(/\n{2,}/);
    return blocks.map(function (b) {
      var lines = b.split('\n');
      var bullets = lines.filter(function (l) { return /^\s*[-*•]\s+/.test(l); });
      if (bullets.length && bullets.length === lines.filter(function (l) { return l.trim(); }).length) {
        return '<ul class="in-list">' + bullets.map(function (l) {
          return '<li>' + inline(l.replace(/^\s*[-*•]\s+/, '')) + '</li>';
        }).join('') + '</ul>';
      }
      return '<p>' + inline(b).replace(/\n/g, '<br>') + '</p>';
    }).join('');
  }

  function inline(s) {
    return PC.esc(s)
      .replace(/`([^`]+)`/g, '<code class="mono">$1</code>')
      .replace(/\*\*([^*]+)\*\*/g, '<b>$1</b>');
  }

  function thread(r) {
    var msgs = r.messages || [];
    var html = '<div class="card" id="in-thread"><h3>Conversation'
      + (msgs.length ? ' <span class="badge">' + msgs.filter(function (m) { return m.role === 'user'; }).length + '</span>' : '')
      + '</h3>';

    if (!msgs.length) {
      html += '<p class="dim tiny">The report answered the question you knew to ask. Ask it the rest — it '
        + 'keeps the report, this whole thread, and the web in front of it.</p>';
    }

    html += '<div class="in-thread">' + msgs.map(function (m, i) {
      if (m.role === 'user') {
        return '<div class="in-msg you"><div class="who">You · ' + PC.esc(PC.ago(m.created_at)) + '</div>'
          + '<div class="body">' + PC.esc(m.content) + '</div></div>';
      }
      return '<div class="in-msg them"><div class="who">Analyst'
        + (m.provider ? ' · ' + PC.esc(m.provider) : '')
        + (m.latency_ms ? ' · ' + m.latency_ms + ' ms' : '') + '</div>'
        + '<div class="body">' + prose(m.content) + '</div>'
        + ((m.takeaways || []).length ? list('Worth remembering', m.takeaways) : '')
        + (m.example ? example(m.example, 'msg' + i) : '')
        + sources(m.citations)
        + '</div>';
    }).join('') + '</div>';

    html += '<div class="in-ask">'
      + '<textarea id="in-q-text" rows="2" placeholder="Ask a follow-up — “which of those matter for photoreal portraits?”, '
      + '“show me that as a prompt”, “is finding 3 still true?”"></textarea>'
      + '<div class="row" style="margin-top:7px">'
      + '<label class="row tiny dim" style="gap:5px;cursor:pointer">'
      + '<input type="checkbox" id="in-web" checked> let it search the web again</label>'
      + '<div class="grow"></div>'
      + '<span class="tiny dimmer">⌘↵</span>'
      + '<button class="btn primary sm" id="in-ask">Ask</button>'
      + '</div></div></div>';

    return html;
  }

  /** Delegated once at mount — the panel is re-rendered constantly. */
  function bindDetail() {
    var $d = $('#in-detail');

    $d.on('click', '#in-ask', function () { ask(); });

    $d.on('keydown', '#in-q-text', function (e) {
      if ((e.metaKey || e.ctrlKey) && e.key === 'Enter') { e.preventDefault(); ask(); }
    });

    $d.on('click', '[data-pin]', function () {
      PC.api('insights.pin', { id: current.id, on: !current.is_pinned }).then(function (r) {
        current = $.extend(current, { is_pinned: r.is_pinned });
        load(current.id);
      }, PC.oops('Could not pin that'));
    });

    $d.on('click', '[data-md]', function () {
      PC.api('insights.markdown', { id: current.id }, { post: false }).then(function (r) {
        PC.copy(r.markdown, 'The report is on the clipboard as markdown.');
      }, PC.oops('Could not render that report'));
    });

    $d.on('click', '[data-run]', function () { PC.go('runs'); });

    $d.on('click', '[data-del]', function () {
      var r = current;
      PC.confirm('Delete this report?',
        'The report, its conversation and the markdown file under insights/ all go. '
        + 'Scouting it again means paying for another web search.', 'Delete')
        .then(function (yes) {
          if (!yes) return;
          PC.api('insights.delete', { id: r.id }).then(function () {
            current = null;
            PC.toast('Report deleted.', { kind: 'ok' });
            load();
          }, PC.oops('Could not delete that report'));
        });
    });

    // The example-prompt actions, wherever in the panel they appear.
    $d.on('click', '[data-copy]', function () {
      PC.copy(textFor($(this)), 'Prompt copied.');
    });

    $d.on('click', '[data-forge]', function () {
      var text = textFor($(this));
      PC.go('forge');
      setTimeout(function () {
        $('#f-target').val(current.target).trigger('change');
        $('#positive').val(text).trigger('input');
        $('#f-notes').val('From the scouting report “' + (current.title || current.label) + '”.');
      }, 60);
    });

    $d.on('click', '[data-save]', function () {
      var text = textFor($(this));
      PC.api('prompts.save', {
        title: current.label + ' — scouted example',
        positive: text,
        target: current.target,
        origin: 'llm',
        notes: 'From the scouting report “' + (current.title || current.label) + '” ('
          + (current.saved_to || 'insights') + ').'
      }).then(function (p) {
        PC.toast('Saved to the library.', { kind: 'ok' });
        PC.go('forge', p.id);
      }, PC.oops('Save failed'));
    });
  }

  /** The example text sits in the block the button belongs to. */
  function textFor($btn) {
    return $btn.closest('.card, .in-msg').find('.in-example').last().text();
  }

  function ask() {
    var $t = $('#in-q-text');
    var q = String($t.val() || '').trim();
    if (!q) { PC.toast('Ask something first.', { kind: 'warn' }); return; }
    if (!current) return;

    var id = current.id;
    $t.prop('disabled', true);
    PC.busy($('#in-ask'), PC.api('ai.scout.ask', {
      id: id, question: q, web: $('#in-web').is(':checked')
    }).then(function (res) {
      $t.prop('disabled', false);
      if (!res.ok || !res.message) {
        PC.toast(res.error || 'Nothing usable came back — the question stays in the box.',
          { kind: 'bad', ttl: 9000 });
        return;
      }
      $t.val('');
      current = res.report || current;
      paintDetail();
      paintList();
      var el = $('#in-detail .in-msg').last()[0];
      if (el) el.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    }, function (e) {
      $t.prop('disabled', false);
      PC.oops('The follow-up failed')(e);
    }));
  }

  /* ------------------------------------------------------------------ *
   * Scouting — the operation this tab was built around
   * ------------------------------------------------------------------ */

  S.scout = function (target) {
    var $t = $('<select></select>').html(PC.targetOptions(target || PC.settings.default_target));
    var $q = $('<input type="text" placeholder="e.g. how does it handle text in images?">');

    var $body = $('<div class="col"></div>')
      .append('<p class="dim tiny">This uses the DeepSeek Responses API with its built-in web search tool. It reads '
        + 'model cards, practitioner posts and docs, writes a report you can keep asking questions of, and files a '
        + 'copy under <code class="mono">insights/targets/</code>.</p>')
      .append($('<div class="field"><label>Renderer</label></div>').append($t))
      .append($('<div class="field"><label>Specific question (optional)</label></div>').append($q))
      .append('<p class="tiny dimmer">Leave the question empty for a general sweep: what works, what to avoid, and '
        + 'an example prompt. Needs DeepSeek — Ollama has no web access.</p>');

    PC.sheet({
      title: 'Scout a renderer', body: $body,
      buttons: [{ label: 'Cancel' }, {
        label: 'Search the web', kind: 'primary', action: function () {
          PC.veil(true, 'Searching the web — this takes a while…');
          PC.api('ai.scout', { target: $t.val(), question: $q.val() }).then(function (res) {
            PC.veil(false);
            if (!res.ok) {
              PC.toast(res.error || 'The search came back empty.', { kind: 'bad', ttl: 9000 });
              return;
            }
            PC.toast('Report filed.', { kind: 'ok' });
            PC.go('scout');
            load(res.report_id);
          }, function (e) { PC.veil(false); PC.oops('Scouting failed')(e); });
        }
      }]
    });
  };

  PC.views.scout = S;
}(jQuery));
