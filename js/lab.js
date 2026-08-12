/* ==========================================================================
   Prompturgy — Lab
   The experiments that need more than one prompt: blending, family trees and
   near-duplicate hunting. Web scouting has its own tab — see Insights.

   @author  g023 (github.com/g023)
   @license MIT
   ========================================================================== */
/* global jQuery, PC */

(function ($) {
  'use strict';

  var Lab = {};

  var BENCH = [
    {
      id: 'blend',
      icon: '⧉',
      title: 'Blend two prompts',
      blurb: 'Give it two prompts and a bias. It resolves the conflicts rather than concatenating — one image, not two ideas stapled together.',
      run: blend
    },
    {
      id: 'dupes',
      icon: '⊜',
      title: 'Find duplicates',
      blurb: 'Exact content hashes first, then near-duplicates by token overlap. A library full of the same prompt six times is worse than a small one.',
      run: dupes
    },
    {
      id: 'family',
      icon: '⑂',
      title: 'Lineage tree',
      blurb: 'Every fork remembers its parent. Follow a prompt back to whatever it grew out of.',
      run: family
    },
    {
      id: 'spark',
      icon: '✷',
      title: 'Spark deck',
      blurb: 'Deal a hand from the lexicon — subject, light, lens, mood. No model involved. The fastest cure for a blank page.',
      run: spark
    },
    {
      id: 'sweep',
      icon: '⌗',
      title: 'Template sweep',
      blurb: 'Take a dynamic template, expand it many times, compile every result and rank them by doctor score. Find the seeds worth keeping.',
      run: sweep
    }
  ];

  Lab.mount = function () {
    var $b = $('#lab-body').empty();
    BENCH.forEach(function (x) {
      $('<div class="card bench"></div>')
        .append('<div class="row"><span class="ico big">' + x.icon + '</span>'
          + '<div><h3>' + PC.esc(x.title) + '</h3>'
          + '<p class="dim">' + PC.esc(x.blurb) + '</p>'
          + (x.blurb2 ? '<p class="tiny dimmer">' + PC.esc(x.blurb2) + '</p>' : '')
          + '</div><div class="grow"></div>'
          + '<button class="btn" data-run="' + x.id + '">Open</button></div>')
        .append('<div class="bench-out" id="lab-' + x.id + '"></div>')
        .appendTo($b);
    });
    $b.on('click', '[data-run]', function () {
      var id = $(this).data('run');
      BENCH.filter(function (x) { return x.id === id; })[0].run($('#lab-' + id));
    });
  };

  Lab.show = function (arg) {
    if (arg && BENCH.filter(function (x) { return x.id === arg; }).length) {
      BENCH.filter(function (x) { return x.id === arg; })[0].run($('#lab-' + arg));
    }
  };

  /* ------------------------------------------------------------------ *
   * A reusable prompt picker — most benches need one or two prompts.
   * ------------------------------------------------------------------ */

  function picker(label, onPick) {
    var $in = $('<input type="search" placeholder="Search the library…">');
    var $out = $('<div class="col" style="gap:3px;max-height:280px;overflow:auto"></div>');
    var $wrap = $('<div class="field"></div>')
      .append('<label>' + PC.esc(label) + '</label>').append($in).append($out);

    var search = PC.debounce(function () {
      PC.api('prompts.search', { q: $in.val(), per_page: 20, sort: 'quality' }, { post: false })
        .then(function (r) {
          $out.empty();
          if (!r.items.length) { $out.append('<span class="dimmer tiny">Nothing matched.</span>'); return; }
          r.items.forEach(function (p) {
            $('<div class="opt"></div>')
              .append('<span>' + PC.esc(p.title || 'Untitled') + '</span>')
              .append(PC.pip(p.quality, 'quality'))
              .on('click', function () {
                $out.find('.opt').removeClass('on');
                $(this).addClass('on');
                onPick(p);
              })
              .appendTo($out);
          });
        });
    }, 240);

    $in.on('input', search);
    search();
    return $wrap;
  }

  /* ------------------------------------------------------------------ *
   * Blend
   * ------------------------------------------------------------------ */

  function blend($out) {
    var a = null, b = null;
    var $bias = $('<input type="range" min="0" max="100" value="50" style="--pct:50%">');
    $bias.on('input', function () { $(this).css('--pct', this.value + '%'); });

    var $body = $('<div class="col"></div>')
      .append('<p class="dim tiny">The model is told to resolve conflicts, not to concatenate. If one prompt says dusk and the '
        + 'other says noon, it picks one and says why.</p>')
      .append(picker('First prompt', function (p) { a = p; }))
      .append(picker('Second prompt', function (p) { b = p; }))
      .append($('<div class="field"><label>Bias — left favours the first, right the second</label></div>').append($bias));

    PC.sheet({
      title: 'Blend two prompts', body: $body, wide: true,
      buttons: [{ label: 'Cancel' }, {
        label: 'Blend', kind: 'primary', action: function () {
          if (!a || !b) { PC.toast('Pick two prompts first.', { kind: 'warn' }); return; }
          PC.veil(true, 'Blending…');
          PC.api('ai.blend', {
            a: a.positive, b: b.positive, bias: Number($bias.val()), target: a.target
          }).then(function (res) {
            PC.veil(false);
            if (!res.ok) { PC.toast(res.error || 'No usable answer.', { kind: 'bad' }); return; }
            var d = res.data;
            $out.html('<div class="well"><div class="spread"><b>' + PC.esc(d.title || 'Blended') + '</b>'
              + '<span class="badge">' + PC.esc(res.provider) + ' · ' + res.latency_ms + ' ms</span></div>'
              + '<div class="mono" style="white-space:pre-wrap;font-size:12px;margin:7px 0">' + PC.esc(d.positive) + '</div>'
              + (d.negative ? '<div class="mono" style="white-space:pre-wrap;font-size:12px;color:var(--bad)">' + PC.esc(d.negative) + '</div>' : '')
              + '<p class="tiny dim" style="margin-top:7px">' + PC.esc(d.rationale || '') + '</p>'
              + '<div class="row" style="margin-top:9px">'
              + '<button class="btn sm primary" data-keep>Save it</button>'
              + '<button class="btn sm ghost" data-edit>Open in the Forge</button></div></div>');
            $out.find('[data-keep]').on('click', function () {
              PC.api('prompts.save', {
                title: d.title, positive: d.positive, negative: d.negative,
                target: a.target, origin: 'llm', parent_id: a.id,
                notes: 'Blended from “' + (a.title || a.id) + '” and “' + (b.title || b.id) + '”. ' + (d.rationale || '')
              }).then(function (p) {
                PC.toast('Saved.', { kind: 'ok' });
                PC.go('forge', p.id);
              }, PC.oops('Save failed'));
            });
            $out.find('[data-edit]').on('click', function () {
              PC.go('forge');
              setTimeout(function () {
                $('#f-title').val(d.title);
                $('#positive').val(d.positive).trigger('input');
                $('#negative').val(d.negative || '').trigger('input');
              }, 60);
            });
          }, function (e) { PC.veil(false); PC.oops('Blend failed')(e); });
        }
      }]
    });
  }

  /* ------------------------------------------------------------------ *
   * Duplicates
   * ------------------------------------------------------------------ */

  function dupes($out) {
    $out.html('<p class="dim tiny">Hashing…</p>');
    PC.api('prompts.duplicates', {}, { post: false }).then(function (rows) {
      if (!rows.length) {
        $out.html('<div class="well"><b>No exact duplicates.</b> '
          + '<span class="dim">Every prompt in the library has a distinct body.</span> '
          + '<button class="btn sm ghost" data-near>Look for near-duplicates too</button></div>');
      } else {
        $out.html('<div class="col" style="gap:6px">' + rows.map(function (r) {
          var ids = String(r.ids).split(',');
          return '<div class="well spread"><div><b>' + PC.esc(r.sample) + '</b>'
            + '<span class="tiny dim"> — ' + r.n + ' identical copies</span></div>'
            + '<div class="row">' + ids.map(function (i) {
                return '<button class="btn sm ghost" data-open="' + i + '">#' + i + '</button>';
              }).join('')
            + '<button class="btn sm danger" data-prune="' + PC.esc(ids.slice(1).join(',')) + '">Keep the first</button></div></div>';
        }).join('') + '</div><div class="row" style="margin-top:9px"><button class="btn sm ghost" data-near>Look for near-duplicates too</button></div>');
      }

      $out.off('click.d').on('click.d', '[data-open]', function () {
        PC.go('forge', Number($(this).data('open')));
      }).on('click.d', '[data-prune]', function () {
        var kill = String($(this).data('prune')).split(',').filter(Boolean).map(Number);
        PC.confirm('Delete ' + kill.length + ' copies?', 'The first copy is kept; the rest are removed.', 'Delete')
          .then(function (yes) {
            if (!yes) return;
            var chain = kill.reduce(function (pr, id) {
              return pr.then(function () { return PC.api('prompts.delete', { id: id }); });
            }, $.Deferred().resolve().promise());
            chain.always(function () { dupes($out); PC.api('stats', {}, { post: false }).then(PC.setStats); });
          });
      }).on('click.d', '[data-near]', function () { near($out); });
    }, PC.oops('Could not scan for duplicates'));
  }

  function near($out) {
    var $body = $('<div class="col"></div>')
      .append('<p class="dim tiny">Pick a prompt; the library is scanned for anything sharing most of its vocabulary.</p>')
      .append(picker('Compare against', function (p) {
        PC.api('prompts.similar', { id: p.id, threshold: 0.4 }, { post: false }).then(function (rows) {
          PC.closeSheet();
          $out.html(rows.length
            ? '<div class="col" style="gap:6px">' + rows.map(function (r) {
                return '<div class="well spread"><div><b>' + PC.esc(r.title || 'Untitled') + '</b>'
                  + '<div class="tiny dim">' + PC.esc(String(r.positive).slice(0, 120)) + '…</div></div>'
                  + '<div class="row"><span class="badge accent">' + Math.round(r.similarity * 100) + '% alike</span>'
                  + '<button class="btn sm ghost" data-open="' + r.id + '">Open</button></div></div>';
              }).join('') + '</div>'
            : '<div class="well dim">Nothing else in the library resembles “' + PC.esc(p.title || 'that prompt') + '”.</div>');
          $out.off('click.n').on('click.n', '[data-open]', function () { PC.go('forge', Number($(this).data('open'))); });
        }, PC.oops('Comparison failed'));
      }));
    PC.sheet({ title: 'Near-duplicates', body: $body, buttons: [{ label: 'Close' }] });
  }

  /* ------------------------------------------------------------------ *
   * Family tree
   * ------------------------------------------------------------------ */

  function family($out) {
    var $body = $('<div class="col"></div>')
      .append(picker('Root prompt', function (p) {
        PC.api('prompts.family', { root: p.root_id || p.id }, { post: false }).then(function (rows) {
          PC.closeSheet();
          if (rows.length < 2) { $out.html('<div class="well dim">That prompt has no descendants yet — forks will show up here.</div>'); return; }

          // The query returns a flat list; depth comes from walking parent_id.
          var byId = {};
          rows.forEach(function (r) { byId[r.id] = r; });
          function depthOf(r) {
            var d = 0, cur = r;
            while (cur && cur.parent_id && byId[cur.parent_id] && d < 20) { d++; cur = byId[cur.parent_id]; }
            return d;
          }

          $out.html('<div class="col" style="gap:3px">' + rows.map(function (r) {
            var depth = depthOf(r);
            return '<div class="well spread" style="margin-left:' + (depth * 22) + 'px">'
              + '<div><span class="dimmer mono tiny">' + (depth ? '└─ ' : '') + '</span><b>'
              + PC.esc(r.title || 'Untitled') + '</b> <span class="tiny dim">v' + r.version + ' · ' + PC.esc(r.origin) + '</span>'
              + '<div class="tiny dimmer">' + PC.esc(r.excerpt || '') + '…</div></div>'
              + '<div class="row">' + PC.pip(r.quality, 'quality')
              + '<button class="btn sm ghost" data-open="' + r.id + '">Open</button></div></div>';
          }).join('') + '</div>');
          $out.off('click.f').on('click.f', '[data-open]', function () { PC.go('forge', Number($(this).data('open'))); });
        }, PC.oops('Could not walk the family'));
      }));
    PC.sheet({ title: 'Lineage', body: $body, buttons: [{ label: 'Close' }] });
  }

  /* ------------------------------------------------------------------ *
   * Spark deck
   * ------------------------------------------------------------------ */

  function spark($out) {
    PC.api('ai.spark', {}, { post: false }).then(function (s) {
      var cards = Object.keys(s).map(function (k) {
        return '<div class="well" style="min-width:150px;flex:1"><div class="tiny dimmer">' + PC.esc(k.replace(/_/g, ' ')) + '</div>'
          + '<div style="font-size:13.5px;margin-top:3px">' + PC.esc(s[k]) + '</div></div>';
      }).join('');
      $out.html('<div class="row wrap" style="gap:7px">' + cards + '</div>'
        + '<div class="row" style="margin-top:9px">'
        + '<button class="btn sm" data-again>Deal again</button>'
        + '<button class="btn sm primary" data-use>Take it to the Forge</button></div>');
      $out.off('click.s').on('click.s', '[data-again]', function () { spark($out); })
        .on('click.s', '[data-use]', function () {
          PC.go('forge');
          setTimeout(function () {
            $('#positive').val(Object.keys(s).map(function (k) { return s[k]; }).join(', ')).trigger('input');
            $('#f-notes').val('Dealt from the spark deck.');
          }, 60);
        });
    }, PC.oops('Could not deal'));
  }

  /* ------------------------------------------------------------------ *
   * Template sweep
   * ------------------------------------------------------------------ */

  function sweep($out) {
    var chosen = null;
    var $n = $('<input type="number" min="2" max="25" value="10">');
    var $body = $('<div class="col"></div>')
      .append('<p class="dim tiny">Only dynamic templates can be swept — a prompt with <code class="mono">{a|b}</code> '
        + 'variants, <code class="mono">__wildcards__</code> or <code class="mono">${vars}</code>.</p>')
      .append(picker('Template', function (p) { chosen = p; }))
      .append($('<div class="field"><label>How many rolls</label></div>').append($n));

    PC.sheet({
      title: 'Template sweep', body: $body,
      buttons: [{ label: 'Cancel' }, {
        label: 'Sweep', kind: 'primary', action: function () {
          if (!chosen) { PC.toast('Pick a template first.', { kind: 'warn' }); return; }
          PC.veil(true, 'Rolling…');
          PC.api('expand', {
            positive: chosen.positive, negative: chosen.negative,
            count: Number($n.val()), target: chosen.target, id: chosen.id
          }, { post: true }).then(function (r) {
            // Score every roll so the operator can keep the good seeds.
            var jobs = r.results.map(function (x) {
              return PC.api('doctor', { positive: x.text, negative: r.negative, target: chosen.target }, { post: false })
                .then(function (d) { return { seed: x.seed, text: x.text, score: d.score }; });
            });
            return $.when.apply($, jobs).then(function () {
              return Array.prototype.slice.call(arguments);
            });
          }).then(function (scored) {
            PC.veil(false);
            scored.sort(function (a, b) { return b.score - a.score; });
            $out.html('<div class="col" style="gap:6px">' + scored.map(function (x) {
              var g = PC.grade(x.score);
              return '<div class="well"><div class="spread">'
                + '<span class="badge" style="color:' + g.c + ';border-color:' + g.line + ';background:' + g.bg + '">'
                + PC.num(x.score, 1) + '</span>'
                + '<span class="tiny dimmer mono">seed ' + PC.esc(x.seed) + '</span></div>'
                + '<div class="mono" style="white-space:pre-wrap;font-size:12px;margin-top:6px">' + PC.esc(x.text) + '</div>'
                + '<div class="row" style="margin-top:6px">'
                + '<button class="btn sm ghost" data-copy="' + PC.esc(x.text) + '">Copy</button>'
                + '<button class="btn sm ghost" data-save="' + PC.esc(x.text) + '">Save as a prompt</button>'
                + '</div></div>';
            }).join('') + '</div>');
            $out.off('click.w').on('click.w', '[data-copy]', function () {
              PC.copy($(this).data('copy'), 'Copied.');
            }).on('click.w', '[data-save]', function () {
              PC.api('prompts.save', {
                title: (chosen.title || 'Roll') + ' — roll',
                positive: $(this).data('save'), negative: chosen.negative,
                target: chosen.target, parent_id: chosen.id, origin: 'user'
              }).then(function (p) { PC.toast('Saved.', { kind: 'ok' }); PC.go('forge', p.id); }, PC.oops('Save failed'));
            });
          }, function (e) { PC.veil(false); PC.oops('Sweep failed')(e); });
        }
      }]
    });
  }

  PC.views.lab = Lab;
}(jQuery));
