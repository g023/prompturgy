/* ==========================================================================
   Prompturgy — Materials
   The three libraries that feed prompts rather than being prompts:
   wildcards, negative presets and collections.

   @author  g023 (github.com/g023)
   @license MIT
   ========================================================================== */
/* global jQuery, PC */

(function ($) {
  'use strict';

  /* ==================================================================== *
   * Wildcards
   * ==================================================================== */

  var W = {};

  W.mount = function () {
    $('#w-new').on('click', function () { edit(null); });
    $('#w-body')
      .on('click', '[data-edit]', function () { edit(Number($(this).data('edit'))); })
      .on('click', '[data-copy]', function () {
        PC.copy('__' + $(this).data('copy') + '__', 'Reference copied — paste it into any prompt.');
      })
      .on('click', '[data-del]', function () { del(Number($(this).data('del')), $(this).data('name')); });
    load();
  };
  W.show = function () { load(); };
  W.reload = load;

  function load() {
    return PC.api('wildcards.list', {}, { post: false }).then(function (rows) {
      if (!rows.length) {
        $('#w-body').html('<div class="empty"><div class="big">⁂</div><h3>No wildcards yet</h3>'
          + '<p>A wildcard is a named list. Write <code class="mono">__lighting__</code> in a prompt and every roll '
          + 'picks a different line from it. Nest them, glob them, weight them.</p></div>');
        return;
      }
      var groups = {};
      rows.forEach(function (r) { (groups[r.category || 'general'] = groups[r.category || 'general'] || []).push(r); });

      var html = '';
      Object.keys(groups).sort().forEach(function (cat) {
        html += '<div class="sect-title">' + PC.esc(cat) + '</div><div class="grid">';
        groups[cat].forEach(function (w) {
          html += '<div class="card"><div class="spread">'
            + '<b class="mono">__' + PC.esc(w.name) + '__</b>'
            + '<span class="badge">' + w.item_count + ' items</span></div>'
            + '<p class="dim tiny" style="margin:6px 0 9px">' + PC.esc(w.description || 'No description.') + '</p>'
            + '<div class="row">'
            + '<button class="btn sm" data-edit="' + w.id + '">Edit</button>'
            + '<button class="btn sm ghost" data-copy="' + PC.esc(w.name) + '">Copy reference</button>'
            + '<div class="grow"></div>'
            + '<span class="tiny dimmer">rev ' + w.revision + '</span>'
            + '<button class="btn sm ghost icon" data-del="' + w.id + '" data-name="' + PC.esc(w.name) + '" title="Delete">⌦</button>'
            + '</div></div>';
        });
        html += '</div>';
      });
      $('#w-body').html(html);
    }, PC.oops('Could not load wildcards'));
  }

  function edit(id) {
    var pre = id ? PC.api('wildcards.get', { id: id }, { post: false })
                 : $.Deferred().resolve({ name: '', description: '', category: 'general', body: '' }).promise();
    pre.then(function (w) {
      var $name = $('<input type="text" placeholder="lighting">').val(w.name).prop('disabled', !!id);
      var $desc = $('<input type="text" placeholder="What this list is for">').val(w.description);
      var $cat = $('<input type="text" placeholder="general">').val(w.category || 'general');
      var $body = $('<textarea rows="16" class="mono" spellcheck="false"></textarea>').val(w.body);
      var $count = $('<span class="tiny dimmer"></span>');

      function recount() {
        var n = ($body.val() || '').split(/\n/).filter(function (l) {
          return l.trim() !== '' && l.trim().charAt(0) !== '#';
        }).length;
        $count.text(n + ' usable ' + (n === 1 ? 'line' : 'lines'));
      }
      $body.on('input', recount);

      var $b = $('<div class="col"></div>')
        .append($('<div class="form-grid"></div>')
          .append($('<div class="field"><label>Name</label></div>').append($name)
            .append('<div class="hint">Referenced as <code class="mono">__name__</code>. Lower case, no spaces.</div>'))
          .append($('<div class="field"><label>Category</label></div>').append($cat)))
        .append($('<div class="field"><label>Description</label></div>').append($desc))
        .append($('<div class="field"><label>Lines</label></div>').append($body)
          .append($('<div class="hint"></div>').append($count)
            .append(' — one option per line. Lines starting with <code class="mono">#</code> are comments. '
              + 'A line may itself contain <code class="mono">{a|b}</code> variants or other <code class="mono">__wildcards__</code>.')));
      recount();

      PC.sheet({
        title: id ? 'Edit __' + w.name + '__' : 'New wildcard', body: $b, wide: true,
        buttons: [{ label: 'Cancel' }, {
          label: 'Save', kind: 'primary', action: function () {
            PC.api('wildcards.save', {
              name: $name.val() || w.name, description: $desc.val(),
              category: $cat.val(), body: $body.val()
            }).then(function () {
              PC.toast('Saved.', { kind: 'ok' });
              load();
              PC.api('stats', {}, { post: false }).then(PC.setStats);
            }, PC.oops('Save failed'));
          }
        }]
      });
    }, PC.oops('Could not open that wildcard'));
  }

  function del(id, name) {
    PC.confirm('Delete __' + name + '__?', 'Prompts that reference it will fall back to the literal text.', 'Delete')
      .then(function (yes) {
        if (!yes) return;
        PC.api('wildcards.delete', { id: id }).then(function () {
          PC.toast('Deleted.', { kind: 'ok' });
          load();
          PC.api('stats', {}, { post: false }).then(PC.setStats);
        }, PC.oops('Delete failed'));
      });
  }

  PC.views.wildcards = W;

  /* ==================================================================== *
   * Negative presets
   * ==================================================================== */

  var N = {};

  N.mount = function () {
    $('#n-new').on('click', function () { nEdit(null); });
    $('#n-body')
      .on('click', '[data-edit]', function () { nEdit($(this).data('edit')); })
      .on('click', '[data-copy]', function () { PC.copy($(this).data('copy'), 'Negative copied.'); })
      .on('click', '[data-del]', function () { nDel(Number($(this).data('del')), $(this).data('name')); });
    nLoad();
  };
  N.show = function () { nLoad(); };
  N.reload = nLoad;

  var negCache = [];

  function nLoad() {
    return PC.api('negatives.list', {}, { post: false }).then(function (rows) {
      negCache = rows;
      if (!rows.length) {
        $('#n-body').html('<div class="empty"><div class="big">⊘</div><h3>No presets</h3>'
          + '<p>A negative preset is a reusable exclusion list. Keep them short — on most renderers a bloated '
          + 'negative eats conditioning capacity without buying much.</p></div>');
        return;
      }
      var byTarget = {};
      rows.forEach(function (r) { (byTarget[r.target] = byTarget[r.target] || []).push(r); });

      var html = '';
      Object.keys(byTarget).sort().forEach(function (t) {
        var lbl = PC.targets[t] ? PC.targets[t].label : t;
        html += '<div class="sect-title">' + PC.esc(lbl) + '</div><div class="grid">';
        byTarget[t].forEach(function (n) {
          var words = String(n.body).split(/\s+/).filter(Boolean).length;
          html += '<div class="card"><div class="spread"><b>' + PC.esc(n.name) + '</b>'
            + '<span class="badge ' + (n.strength === 'aggressive' ? 'warn' : n.strength === 'light' ? 'ok' : '') + '">'
            + PC.esc(n.strength) + '</span></div>'
            + '<p class="dim tiny" style="margin:5px 0">' + PC.esc(n.description || '') + '</p>'
            + '<div class="well mono tiny" style="white-space:pre-wrap;color:var(--bad);max-height:96px;overflow:auto">'
            + PC.esc(n.body) + '</div>'
            + '<div class="row" style="margin-top:8px">'
            + '<button class="btn sm" data-edit="' + PC.esc(n.slug) + '">Edit</button>'
            + '<button class="btn sm ghost" data-copy="' + PC.esc(n.body) + '">Copy</button>'
            + '<div class="grow"></div><span class="tiny dimmer">~' + words + ' words</span>'
            + '<button class="btn sm ghost icon" data-del="' + n.id + '" data-name="' + PC.esc(n.name) + '" title="Delete">⌦</button>'
            + '</div></div>';
        });
        html += '</div>';
      });
      $('#n-body').html(html);
    }, PC.oops('Could not load presets'));
  }

  function nEdit(slug) {
    var n = negCache.filter(function (x) { return x.slug === slug; })[0]
      || { name: '', slug: '', body: '', target: PC.settings.default_target, description: '', strength: 'balanced' };

    var $name = $('<input type="text">').val(n.name);
    var $desc = $('<input type="text" placeholder="When to reach for it">').val(n.description);
    var $target = $('<select></select>').html('<option value="generic">Any renderer</option>' + PC.targetOptions(n.target));
    var $strength = $('<select></select>').html(
      ['light', 'balanced', 'aggressive'].map(function (s) {
        return '<option value="' + s + '"' + (n.strength === s ? ' selected' : '') + '>' + s + '</option>';
      }).join(''));
    var $body = $('<textarea rows="8" class="mono" spellcheck="false"></textarea>').val(n.body);

    var $b = $('<div class="col"></div>')
      .append($('<div class="form-grid"></div>')
        .append($('<div class="field"><label>Name</label></div>').append($name))
        .append($('<div class="field"><label>Renderer</label></div>').append($target)))
      .append($('<div class="form-grid"></div>')
        .append($('<div class="field"><label>Strength</label></div>').append($strength))
        .append($('<div class="field"><label>Description</label></div>').append($desc)))
      .append($('<div class="field"><label>Body</label></div>').append($body)
        .append('<div class="hint">Comma-separated. Exclude what the renderer actually gets wrong — not a wall of '
          + 'inherited boilerplate.</div>'));

    PC.sheet({
      title: slug ? 'Edit “' + n.name + '”' : 'New negative preset', body: $b, wide: true,
      buttons: [{ label: 'Cancel' }, {
        label: 'Save', kind: 'primary', action: function () {
          PC.api('negatives.save', {
            slug: n.slug, name: $name.val(), body: $body.val(),
            target: $target.val(), description: $desc.val(), strength: $strength.val()
          }).then(function () {
            PC.toast('Saved.', { kind: 'ok' });
            nLoad();
            PC.api('stats', {}, { post: false }).then(PC.setStats);
          }, PC.oops('Save failed'));
        }
      }]
    });
  }

  function nDel(id, name) {
    PC.confirm('Delete “' + name + '”?', 'Prompts already using its text keep it; only the preset goes away.', 'Delete')
      .then(function (yes) {
        if (!yes) return;
        PC.api('negatives.delete', { id: id }).then(function () {
          PC.toast('Deleted.', { kind: 'ok' });
          nLoad();
          PC.api('stats', {}, { post: false }).then(PC.setStats);
        }, PC.oops('Delete failed'));
      });
  }

  PC.views.negatives = N;

  /* ==================================================================== *
   * Collections
   * ==================================================================== */

  var C = {};
  var colCache = [];

  C.mount = function () {
    $('#co-new').on('click', function () { cEdit(null); });
    $('#co-body')
      .on('click', '[data-open]', function () { PC.go('library', { collection: $(this).data('open') }); })
      .on('click', '[data-edit]', function () { cEdit($(this).data('edit')); })
      .on('click', '[data-del]', function () { cDel(Number($(this).data('del')), $(this).data('name')); });
    cLoad();
  };
  C.show = function () { cLoad(); };
  C.reload = cLoad;

  function cLoad() {
    return PC.api('collections.list', {}, { post: false }).then(function (rows) {
      colCache = rows;
      if (!rows.length) {
        $('#co-body').html('<div class="empty"><div class="big">▤</div><h3>No collections</h3>'
          + '<p>A collection is a hand-curated shelf — a shoot, a client, a look you keep returning to. '
          + 'Tags describe a prompt; a collection is a decision about it.</p></div>');
        return;
      }
      $('#co-body').html('<div class="grid cols">' + rows.map(cCard).join('') + '</div>');
    }, PC.oops('Could not load collections'));
  }

  /**
   * A collection card that answers the questions you actually have about a
   * shelf: how much is on it, how good it is, when you last added to it, and
   * what is on top. The thin name-and-count card said none of that.
   */
  function cCard(c) {
    var n = Number(c.n || 0);
    var col = c.color || '#8b7cf6';
    var preview = String(c.preview || '').split('\n').filter(Boolean);

    var body = n === 0
      ? '<p class="dim tiny cempty">Nothing on this shelf yet \u2014 add prompts to it from the library.</p>'
      : '<ul class="cpeek">' + preview.map(function (t) {
          return '<li>' + PC.esc(t) + '</li>';
        }).join('') + (n > preview.length
            ? '<li class="more">and ' + (n - preview.length) + ' more</li>' : '') + '</ul>';

    return '<div class="card ccard" style="--col:' + PC.esc(col) + '">'
      + '<div class="spread ctop">'
      + '<b class="cname"><span class="cdot"></span>' + PC.esc(c.name) + '</b>'
      + (c.avg_quality == null ? '' : PC.pip(Number(c.avg_quality), 'Average quality on this shelf'))
      + '</div>'
      + '<p class="dim tiny cdesc">' + PC.esc(c.description || 'No description.') + '</p>'
      + body
      + '<div class="row cfoot">'
      + '<span class="badge">' + n + ' prompt' + (n === 1 ? '' : 's') + '</span>'
      + (c.last_added ? '<span class="dim tiny">added ' + PC.esc(PC.ago(c.last_added)) + '</span>' : '')
      + '</div>'
      + '<div class="row cacts">'
      + '<button class="btn sm" data-open="' + PC.esc(c.slug) + '">Open in the library</button>'
      + '<button class="btn sm ghost" data-edit="' + PC.esc(c.slug) + '">Edit</button>'
      + '<div class="grow"></div>'
      + '<button class="btn sm ghost icon" data-del="' + c.id + '" data-name="' + PC.esc(c.name)
      + '" title="Delete this shelf">\u2715</button>'
      + '</div></div>';
  }

  function cEdit(slug) {
    var c = colCache.filter(function (x) { return x.slug === slug; })[0]
      || { name: '', slug: '', description: '', color: '#8b7cf6' };
    var $name = $('<input type="text">').val(c.name);
    var $desc = $('<input type="text">').val(c.description);
    var $color = $('<input type="color">').val(c.color || '#8b7cf6');
    var $b = $('<div class="col"></div>')
      .append($('<div class="field"><label>Name</label></div>').append($name))
      .append($('<div class="field"><label>Description</label></div>').append($desc))
      .append($('<div class="field"><label>Colour</label></div>').append($color));

    PC.sheet({
      title: slug ? 'Edit collection' : 'New collection', body: $b,
      buttons: [{ label: 'Cancel' }, {
        label: 'Save', kind: 'primary', action: function () {
          PC.api('collections.save', {
            slug: c.slug, name: $name.val(), description: $desc.val(), color: $color.val()
          }).then(function () {
            PC.toast('Saved.', { kind: 'ok' });
            cLoad();
            PC.api('stats', {}, { post: false }).then(PC.setStats);
          }, PC.oops('Save failed'));
        }
      }]
    });
  }

  function cDel(id, name) {
    PC.confirm('Delete “' + name + '”?', 'The prompts inside it are not deleted — only the shelf.', 'Delete')
      .then(function (yes) {
        if (!yes) return;
        PC.api('collections.delete', { id: id }).then(function () {
          PC.toast('Deleted.', { kind: 'ok' });
          cLoad();
          PC.api('stats', {}, { post: false }).then(PC.setStats);
        }, PC.oops('Delete failed'));
      });
  }

  PC.views.collections = C;
}(jQuery));
