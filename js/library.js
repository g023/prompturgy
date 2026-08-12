/* ==========================================================================
   Prompturgy — Library
   Search, facets, cards, bulk actions, export and import.

   @author  g023 (github.com/g023)
   @license MIT
   ========================================================================== */
/* global jQuery, PC */

(function ($) {
  'use strict';

  var L = {};
  var q = {
    q: '', target: '', category: '', collection: '', origin: '',
    tags: [], tag_mode: 'any', favorite: false, unrated: false,
    dynamic: false, has_negative: false, sort: 'updated', page: 1
  };
  var mode = 'grid';
  var sel = {};          // id -> true

  /* ------------------------------------------------------------------ *
   * Mount
   * ------------------------------------------------------------------ */

  L.mount = function () {
    var live = PC.debounce(function () { q.page = 1; run(); }, 260);

    $('#l-q').on('input', function () { q.q = $(this).val(); live(); });
    $('#l-sort').on('change', function () { q.sort = $(this).val(); q.page = 1; run(); });

    $('#l-mode').on('click', 'button', function () {
      mode = $(this).data('mode');
      $('#l-mode button').removeClass('on');
      $(this).addClass('on');
      $('#l-list').toggleClass('list', mode === 'list');
    });

    $('#l-unrated').on('click', function () { toggle($(this), 'unrated'); });
    $('#l-fav').on('click', function () { toggle($(this), 'favorite'); });
    $('#l-dyn').on('click', function () { toggle($(this), 'dynamic'); });
    $('#l-clear').on('click', clear);

    $('#l-rate-all').on('click', rateUnrated);
    $('#l-export').on('click', exportSheet);
    $('#l-import').on('click', importSheet);

    $('#l-facets').on('click', '.opt', function () {
      var kind = $(this).closest('.facet').data('kind');
      var val = String($(this).data('v'));
      if (kind === 'tags') {
        var i = q.tags.indexOf(val);
        if (i >= 0) q.tags.splice(i, 1); else q.tags.push(val);
      } else {
        q[kind] = q[kind] === val ? '' : val;
      }
      q.page = 1;
      run();
    });

    $('#l-list')
      .on('click', '.pcard', function (e) {
        if ($(e.target).closest('[data-act], .pick').length) return;
        PC.go('forge', Number($(this).data('id')));
      })
      .on('click', '.pick', function (e) {
        e.stopPropagation();
        var id = Number($(this).closest('.pcard').data('id'));
        if (sel[id]) delete sel[id]; else sel[id] = true;
        $(this).closest('.pcard').toggleClass('sel', !!sel[id]);
        paintSelection();
      })
      .on('click', '[data-act]', function (e) {
        e.stopPropagation();
        var $c = $(this).closest('.pcard');
        rowAction($(this).data('act'), Number($c.data('id')), $c);
      });

    $('#l-pager').on('click', 'button[data-p]', function () {
      q.page = Number($(this).data('p'));
      run();
      $('#view-library .scroll').scrollTop(0);
    });

    run();
  };

  L.show = function (arg) {
    if (arg && typeof arg === 'object') {
      clear(true);
      if (arg.tag) q.tags = [arg.tag];
      if (arg.collection) q.collection = arg.collection;
      if (arg.category) q.category = arg.category;
      if (arg.target) q.target = arg.target;
      if (arg.unrated) q.unrated = true;
      if (arg.favorite) q.favorite = true;
      run();
    } else if (typeof arg === 'string' && arg) {
      $('#l-q').val(arg);
      q.q = arg;
      q.page = 1;
      run();
    }
    $('#l-q').trigger('focus');
  };

  L.reload = function () { run(); };

  function toggle($b, key) {
    q[key] = !q[key];
    $b.toggleClass('on', q[key]);
    q.page = 1;
    run();
  }

  function clear(quiet) {
    q = $.extend(q, {
      q: '', target: '', category: '', collection: '', origin: '',
      tags: [], favorite: false, unrated: false, dynamic: false, has_negative: false, page: 1
    });
    $('#l-q').val('');
    $('#l-unrated, #l-fav, #l-dyn').removeClass('on');
    sel = {};
    if (quiet !== true) run();
  }
  L.clear = clear;

  /* ------------------------------------------------------------------ *
   * Search
   * ------------------------------------------------------------------ */

  function run() {
    $('#l-list').addClass('loading');
    return PC.api('prompts.search', q, { post: false }).then(function (r) {
      $('#l-list').removeClass('loading');
      PC.facets = r.facets;
      paintFacets(r.facets);
      paintList(r.items);
      paintPager(r);
      $('#l-count').text(r.total === 0 ? 'nothing matched'
        : r.total + (r.total === 1 ? ' prompt' : ' prompts')
          + (r.pages > 1 ? ' · page ' + r.page + ' of ' + r.pages : ''));
    }, function (e) {
      $('#l-list').removeClass('loading');
      PC.oops('Search failed')(e);
    });
  }

  function paintList(items) {
    if (!items.length) {
      $('#l-list').html(
        '<div class="empty"><div class="big">◍</div>'
        + '<h3>Nothing here</h3>'
        + '<p>' + (activeFilters() ? 'No prompt matches those filters.' : 'The library is empty. Conjure something, or run <code class="mono">php tools/seed.php</code> to load the starter set.')
        + '</p>'
        + '<button class="btn primary" onclick="PC.go(\'forge\')">Open the Forge</button></div>'
      );
      return;
    }

    var html = items.map(card).join('');
    $('#l-list').html(html).toggleClass('list', mode === 'list');
    paintSelection();
  }

  function card(p) {
    var t = PC.targets[p.target];
    var body = (p.positive || '').replace(/\s+/g, ' ').trim();

    var flags = '';
    if (p.is_template) flags += '<span class="badge">template</span>';
    if (/\{|__|\$\{/.test(p.positive || '')) flags += '<span class="badge accent">dynamic</span>';
    if (p.negative) flags += '<span class="badge">neg</span>';
    if (p.origin === 'llm') flags += '<span class="badge">ai</span>';

    return '<article class="pcard' + (sel[p.id] ? ' sel' : '') + '" data-id="' + p.id + '" tabindex="0">'
      + '<span class="pick" title="Select"></span>'
      + '<div class="top">'
      + '<h3>' + PC.esc(p.title || 'Untitled') + '</h3>'
      + PC.pip(p.quality, 'quality')
      + '</div>'
      + '<p class="snip">' + PC.esc(body) + '</p>'
      + '<div class="foot">'
      + '<span class="badge" title="' + PC.esc(t ? t.blurb : '') + '">' + PC.esc(t ? t.label : p.target) + '</span>'
      + (p.category_name ? '<span class="badge">' + PC.esc(p.category_name) + '</span>' : '')
      + flags
      + (p.tags || []).slice(0, 3).map(function (x) {
          return '<span class="chip static">' + PC.esc(x.name) + '</span>';
        }).join('')
      + '<span class="grow"></span>'
      + '<span class="tiny dimmer when-idle">' + PC.esc(PC.ago(p.updated_at)) + '</span>'
      + '<span class="acts">'
      + '<button class="btn sm ghost" data-act="copy" title="Copy the compiled prompt">Copy</button>'
      + '<button class="btn sm ghost" data-act="open" title="Open in the Forge">Edit</button>'
      + '<button class="btn sm ghost" data-act="fork" title="Duplicate it">Fork</button>'
      + '<button class="btn sm ghost" data-act="rate" title="Have the model rate it">Rate</button>'
      + '<button class="btn sm ghost icon" data-act="del" title="Delete">⌦</button>'
      + '</span>'
      + '</div>'
      + '<span class="fav" data-act="fav" title="Favourite">' + (p.is_favorite ? '★' : '☆') + '</span>'
      + '</article>';
  }

  function activeFilters() {
    return !!(q.q || q.target || q.category || q.collection || q.origin
      || q.tags.length || q.favorite || q.unrated || q.dynamic || q.has_negative);
  }

  function paintFacets(f) {
    var html = '';

    function block(title, kind, rows, key, label) {
      if (!rows || !rows.length) return;
      html += '<div class="facet" data-kind="' + kind + '"><h4>' + PC.esc(title) + '</h4><div class="opts">';
      rows.forEach(function (r) {
        var v = String(r[key]);
        var on = kind === 'tags' ? q.tags.indexOf(v) >= 0 : q[kind] === v;
        html += '<div class="opt' + (on ? ' on' : '') + '" data-v="' + PC.esc(v) + '">'
          + '<span>' + PC.esc(label(r)) + '</span><b class="n">' + r.n + '</b></div>';
      });
      html += '</div></div>';
    }

    block('Renderer', 'target', f.targets, 'slug', function (r) {
      var t = PC.targets[r.slug];
      return t ? t.label : r.slug;
    });
    block('Category', 'category', (f.categories || []).filter(function (c) { return c.n > 0; }), 'slug', function (r) { return r.name; });
    block('Collection', 'collection', (f.collections || []).filter(function (c) { return c.n > 0; }), 'slug', function (r) { return r.name; });
    block('Tags', 'tags', (f.tags || []).slice(0, 40), 'slug', function (r) { return r.name; });

    html += '<div class="facet" data-kind="origin"><h4>Origin</h4><div class="opts">'
      + ['user', 'llm', 'seed', 'import'].map(function (o) {
          return '<div class="opt' + (q.origin === o ? ' on' : '') + '" data-v="' + o + '"><span>'
            + (o === 'llm' ? 'model-written' : o) + '</span></div>';
        }).join('') + '</div></div>';

    $('#l-facets').html(html);
  }

  function paintPager(r) {
    if (r.pages <= 1) { $('#l-pager').empty(); return; }
    var out = '<button class="btn sm ghost" data-p="' + Math.max(1, r.page - 1) + '"' + (r.page === 1 ? ' disabled' : '') + '>‹</button>';
    var from = Math.max(1, r.page - 3), to = Math.min(r.pages, from + 6);
    for (var i = from; i <= to; i++) {
      out += '<button class="btn sm' + (i === r.page ? ' primary' : ' ghost') + '" data-p="' + i + '">' + i + '</button>';
    }
    out += '<button class="btn sm ghost" data-p="' + Math.min(r.pages, r.page + 1) + '"' + (r.page === r.pages ? ' disabled' : '') + '>›</button>';
    $('#l-pager').html(out);
  }

  /* ------------------------------------------------------------------ *
   * Selection & bulk actions
   * ------------------------------------------------------------------ */

  function ids() { return Object.keys(sel).map(Number); }

  function paintSelection() {
    var n = ids().length;
    $('#l-bulk').prop('hidden', n === 0);
    $('#l-bulk-n').text(n + ' selected');
  }

  L.bulk = function (act) {
    var list = ids();
    if (!list.length) return;

    if (act === 'clear') { sel = {}; run(); return; }

    if (act === 'fav' || act === 'archive') {
      PC.api('prompts.flag', {
        ids: list, field: act === 'fav' ? 'is_favorite' : 'is_archived', value: true
      }).then(function () { sel = {}; run(); PC.toast('Updated ' + list.length + '.', { kind: 'ok' }); }, PC.oops('Failed'));
      return;
    }

    if (act === 'delete') {
      PC.confirm('Delete ' + list.length + ' prompts?', 'This removes them and their version history. It cannot be undone.', 'Delete')
        .then(function (yes) {
          if (!yes) return;
          PC.veil(true, 'Deleting…');
          var chain = list.reduce(function (pr, id) {
            return pr.then(function () { return PC.api('prompts.delete', { id: id }); });
          }, $.Deferred().resolve().promise());
          chain.always(function () {
            PC.veil(false); sel = {}; run();
            PC.api('stats', {}, { post: false }).then(PC.setStats);
            PC.toast('Deleted ' + list.length + '.', { kind: 'ok' });
          });
        });
      return;
    }

    if (act === 'export') { doExport(list); return; }

    if (act === 'rate') { rateBatch(list); return; }

    if (act === 'collect') { collectSheet(list); return; }
  };

  /* ------------------------------------------------------------------ *
   * Row actions
   * ------------------------------------------------------------------ */

  function rowAction(act, id, $c) {
    if (act === 'open') { PC.go('forge', id); return; }

    if (act === 'copy') {
      PC.api('prompts.get', { id: id }, { post: false }).then(function (p) {
        return PC.api('compile', { positive: p.positive, negative: p.negative, target: p.target }, { post: false })
          .then(function (c) {
            PC.copy(c.compiled.positive + (c.compiled.negative ? '\n\nNegative prompt: ' + c.compiled.negative : ''),
              'Compiled prompt copied.');
            PC.api('prompts.use', { id: id });
          });
      }, PC.oops('Copy failed'));
      return;
    }

    if (act === 'fork') {
      PC.api('prompts.fork', { id: id }).then(function (p) {
        PC.toast('Forked.', { kind: 'ok' });
        PC.go('forge', p.id);
      }, PC.oops('Fork failed'));
      return;
    }

    if (act === 'rate') {
      PC.api('prompts.get', { id: id }, { post: false }).then(function (p) {
        PC.veil(true, 'Asking the model…');
        return PC.api('ai.rate', { id: id, positive: p.positive, negative: p.negative, target: p.target })
          .then(function (res) {
            PC.veil(false);
            if (!res.ok) { PC.toast(res.error || 'No usable answer.', { kind: 'bad' }); return; }
            PC.toast('Rated ' + PC.num(res.overall, 1) + '/10 — ' + (res.data.rationale || ''), { kind: 'ok', ttl: 8000 });
            run();
          });
      }).fail(function (e) { PC.veil(false); PC.oops('Rating failed')(e); });
      return;
    }

    if (act === 'fav') {
      var on = $c.find('[data-act=fav]').text() !== '★';
      PC.api('prompts.flag', { id: id, field: 'is_favorite', value: on }).then(function () {
        $c.find('[data-act=fav]').text(on ? '★' : '☆');
      }, PC.oops('Failed'));
      return;
    }

    if (act === 'del') {
      PC.confirm('Delete this prompt?', 'It and its version history will be removed. This cannot be undone.', 'Delete')
        .then(function (yes) {
          if (!yes) return;
          PC.api('prompts.delete', { id: id }).then(function () {
            $c.addClass('gone');
            setTimeout(run, 200);
            PC.api('stats', {}, { post: false }).then(PC.setStats);
          }, PC.oops('Delete failed'));
        });
    }
  }

  /* ------------------------------------------------------------------ *
   * Batch rating
   * ------------------------------------------------------------------ */

  function rateUnrated() {
    PC.confirm(
      'Rate every unrated prompt?',
      'The selected model will read each unrated prompt and score it on six dimensions. This can take a while and, on DeepSeek, costs tokens.',
      'Start'
    ).then(function (yes) { if (yes) rateBatch(null); });
  }

  function rateBatch(list) {
    PC.veil(true, 'Rating…');
    PC.api('ai.rate.batch', { ids: list || [], limit: list ? list.length : 20 })
      .then(function (r) {
        PC.veil(false);
        PC.toast('Rated ' + r.ok + ' of ' + r.attempted + '.'
          + (r.failed ? ' ' + r.failed + ' did not come back as usable JSON.' : '')
          + (r.remaining ? ' ' + r.remaining + ' still unrated.' : ''),
          { kind: r.failed ? 'warn' : 'ok', ttl: 9000 });
        sel = {};
        run();
        PC.api('stats', {}, { post: false }).then(PC.setStats);
      }, function (e) { PC.veil(false); PC.oops('Batch rating failed')(e); });
  }

  /* ------------------------------------------------------------------ *
   * Export / import
   * ------------------------------------------------------------------ */

  function exportSheet() {
    var chosen = ids();
    var $b = $('<div class="col"></div>')
      .append('<p class="dim">' + (chosen.length
        ? chosen.length + ' selected prompts will be exported.'
        : 'The whole library will be exported.') + '</p>')
      .append('<p class="tiny dimmer">The package is plain JSON: prompts, tags, categories, collections, wildcards and '
        + 'negative presets. Importing it elsewhere keeps everything but the version history.</p>');
    PC.sheet({
      title: 'Export', body: $b,
      buttons: [
        { label: 'Cancel' },
        { label: 'Copy as JSON', action: function () { doExport(chosen, true); } },
        { label: 'Plain text', action: function () {
            PC.api('export.text', {}, { post: false }).then(function (r) {
              PC.copy(r.text, r.count + ' prompts copied as text.');
            }, PC.oops('Export failed'));
          } },
        { label: 'Download', kind: 'primary', action: function () { doExport(chosen); } }
      ]
    });
  }

  function doExport(list, asClipboard) {
    if (asClipboard) {
      PC.api('export', { ids: list || [] }, { post: false }).then(function (pkg) {
        PC.copy(JSON.stringify(pkg, null, 2), 'Package copied to the clipboard.');
      }, PC.oops('Export failed'));
      return;
    }
    var url = 'api/index.php?r=export&download=1'
      + ((list && list.length) ? '&ids=' + encodeURIComponent(JSON.stringify(list)) : '');
    window.location.href = url;
    PC.toast('Download started.', { kind: 'ok' });
  }

  function importSheet() {
    var $file = $('<input type="file" accept=".json,.prompt.json,application/json">');
    var $ta = $('<textarea rows="9" class="mono" placeholder="…or paste a package here"></textarea>');
    var $b = $('<div class="col"></div>')
      .append($('<div class="field"><label>Package file</label></div>').append($file))
      .append($('<div class="field"><label>Paste</label></div>').append($ta))
      .append('<label class="check"><input type="checkbox" id="im-skip" checked> Skip prompts that already exist</label>');

    $file.on('change', function () {
      var f = this.files && this.files[0];
      if (!f) return;
      var fr = new FileReader();
      fr.onload = function () { $ta.val(String(fr.result)); };
      fr.readAsText(f);
    });

    PC.sheet({
      title: 'Import', body: $b,
      buttons: [{ label: 'Cancel' }, {
        label: 'Import', kind: 'primary', action: function () {
          var raw = $ta.val();
          if (!raw.trim()) { PC.toast('Nothing to import.', { kind: 'warn' }); return; }
          var pkg;
          try { pkg = JSON.parse(raw); }
          catch (e) { PC.toast('That is not valid JSON.', { kind: 'bad' }); return; }
          PC.veil(true, 'Importing…');
          PC.api('import', { package: pkg, skip_duplicates: $('#im-skip').is(':checked') })
            .then(function (r) {
              PC.veil(false);
              PC.toast('Imported ' + r.prompts + ' prompts'
                + (r.skipped ? ', skipped ' + r.skipped + ' duplicates' : '') + '.', { kind: 'ok' });
              run();
              PC.api('stats', {}, { post: false }).then(PC.setStats);
            }, function (e) { PC.veil(false); PC.oops('Import failed')(e); });
        }
      }]
    });
  }

  /* ------------------------------------------------------------------ *
   * Collections
   * ------------------------------------------------------------------ */

  function collectSheet(list) {
    PC.api('collections.list', {}, { post: false }).then(function (cs) {
      var $sel = $('<select></select>').append('<option value="">— new collection —</option>');
      cs.forEach(function (c) {
        $sel.append('<option value="' + PC.esc(c.slug) + '">' + PC.esc(c.name) + ' (' + c.n + ')</option>');
      });
      var $name = $('<input type="text" placeholder="Name for the new collection">');
      var $b = $('<div class="col"></div>')
        .append($('<div class="field"><label>Collection</label></div>').append($sel))
        .append($('<div class="field"><label>Or create</label></div>').append($name));
      PC.sheet({
        title: 'Add ' + list.length + ' to a collection', body: $b,
        buttons: [{ label: 'Cancel' }, {
          label: 'Add', kind: 'primary', action: function () {
            var slug = $sel.val(), name = $name.val().trim();
            var chosen = cs.filter(function (c) { return c.slug === slug; })[0];
            var pre = chosen ? $.Deferred().resolve(chosen).promise()
              : PC.api('collections.save', { name: name || 'Untitled collection' });
            pre.then(function (c) {
              return PC.api('collections.assign', { collection_id: c.id, ids: list, add: true });
            }).then(function () {
              PC.toast('Added.', { kind: 'ok' });
              sel = {}; run();
            }, PC.oops('Could not add to the collection'));
          }
        }]
      });
    }, PC.oops('Could not load collections'));
  }

  PC.views.library = L;
}(jQuery));
