/* ==========================================================================
   Prompturgy — Database
   A read-only window onto the SQLite file that backs everything else. The
   point is trust: nothing here is hidden behind an abstraction, and when a
   prompt looks wrong in the Forge you can come and read the actual row.

   @author  g023 (github.com/g023)
   @license MIT
   ========================================================================== */
/* global jQuery, PC */

(function ($) {
  'use strict';

  var D = {};

  var meta = null;      // the db.tables payload, cached for the session
  var table = '';       // the table currently on screen
  var page = 1;
  var order = '';
  var dir = 'DESC';
  var filter = '';
  var timer = null;
  var lastRows = null;

  /** Tables the operator almost always wants first, in the order they matter. */
  var PREFERRED = ['prompts', 'tags', 'prompt_tags', 'collections', 'wildcards',
                   'negatives', 'templates', 'llm_runs', 'activity', 'settings'];

  D.mount = function () {
    $('#db-table').on('change', function () {
      table = $(this).val();
      page = 1;
      order = '';
      rows();
    });

    $('#db-filter').on('input', function () {
      filter = $(this).val();
      clearTimeout(timer);
      timer = setTimeout(function () { page = 1; rows(); }, 220);
    });

    $('#db-sql').on('click', console_);
    $('#db-vacuum').on('click', vacuum);

    $('#db-body')
      .on('click', 'th[data-col]', function () {
        var c = $(this).data('col');
        if (order === c) dir = dir === 'ASC' ? 'DESC' : 'ASC';
        else { order = c; dir = 'ASC'; }
        rows();
      })
      .on('click', 'tbody tr[data-i]', function () { inspect(Number($(this).data('i'))); })
      .on('click', '[data-page]', function () {
        page = Number($(this).data('page'));
        rows();
      });

    tables();
  };

  D.show = function () { if (meta) rows(); };

  /* ==================================================================== *
   * The table list
   * ==================================================================== */

  function tables() {
    return PC.api('db.tables', {}, { post: false }).then(function (m) {
      meta = m;

      var names = m.tables.map(function (t) { return t.name; });
      var ordered = PREFERRED.filter(function (n) { return names.indexOf(n) >= 0; })
        .concat(names.filter(function (n) { return PREFERRED.indexOf(n) < 0; }));

      $('#db-table').html(ordered.map(function (n) {
        var t = find(n);
        return '<option value="' + PC.esc(n) + '">' + PC.esc(n) + ' · ' + t.rows + '</option>';
      }).join(''));

      $('#db-meta').html(PC.esc(m.file) + ' · ' + PC.bytes(m.bytes)
        + ' · SQLite ' + PC.esc(String(m.sqlite)) + ' · schema v' + PC.esc(String(m.version)));

      table = table && names.indexOf(table) >= 0 ? table : ordered[0];
      $('#db-table').val(table);
      rows();
    }, PC.oops('Could not read the database'));
  }

  function find(name) {
    var hit = null;
    (meta ? meta.tables : []).forEach(function (t) { if (t.name === name) hit = t; });
    return hit || { name: name, rows: 0, columns: [] };
  }

  /* ==================================================================== *
   * Rows
   * ==================================================================== */

  function rows() {
    if (!table) return;
    $('#db-body').css('opacity', .55);
    return PC.api('db.rows', {
      table: table, page: page, per_page: 50, filter: filter, order: order, dir: dir
    }, { post: false }).then(function (r) {
      // The grid keeps the page it drew so `inspect` needs no second round trip.
      lastRows = r.rows;
      $('#db-body').css('opacity', 1).html(schema(find(r.table)) + grid(r) + pager(r));
    }, function (err) {
      $('#db-body').css('opacity', 1).html('<div class="empty"><div class="big">⚠</div><h3>Could not read that table</h3>'
        + '<p>' + PC.esc(err.message) + '</p></div>');
    });
  }

  /** The column definitions, so the grid below reads as more than opaque text. */
  function schema(t) {
    if (!t.columns.length) return '';
    return '<div class="row wrap" style="gap:5px;margin-bottom:11px">'
      + t.columns.map(function (c) {
          return '<span class="badge" title="' + PC.esc(c.type || 'any')
            + (c.notnull ? ' · not null' : '') + '">'
            + (c.pk ? '<b>' + PC.esc(c.name) + '</b>' : PC.esc(c.name))
            + ' <span class="dimmer">' + PC.esc(String(c.type || '').toLowerCase() || 'any') + '</span></span>';
        }).join('')
      + '</div>';
  }

  function grid(r) {
    if (!r.rows.length) {
      return '<div class="empty"><div class="big">▦</div><h3>No rows</h3>'
        + '<p>' + (filter ? 'Nothing in <b>' + PC.esc(r.table) + '</b> matches that filter.'
                          : 'The table <b>' + PC.esc(r.table) + '</b> is empty.') + '</p></div>';
    }
    var cols = r.columns;
    return '<div class="tbl-wrap"><table class="tbl"><thead><tr>'
      + cols.map(function (c) {
          var on = (order || 'id') === c;
          return '<th data-col="' + PC.esc(c) + '" style="cursor:pointer" title="Sort by ' + PC.esc(c) + '">'
            + PC.esc(c) + (on ? ' <span class="dimmer">' + (dir === 'ASC' ? '↑' : '↓') + '</span>' : '') + '</th>';
        }).join('')
      + '</tr></thead><tbody>'
      + r.rows.map(function (row, i) {
          return '<tr data-i="' + i + '" style="cursor:pointer">'
            + cols.map(function (c) { return '<td>' + cell(row[c]) + '</td>'; }).join('')
            + '</tr>';
        }).join('')
      + '</tbody></table></div>';
  }

  /** Long text is the norm in this schema, so cells are clipped and the row opens in full. */
  function cell(v) {
    if (v === null || v === undefined) return '<span class="nul">null</span>';
    var s = String(v);
    if (/^\d+$/.test(s) || /^-?\d+\.\d+$/.test(s)) return '<span class="mono tiny">' + PC.esc(s) + '</span>';
    if (s.length > 90) {
      return '<span title="' + PC.esc(s.slice(0, 400)) + '">' + PC.esc(s.slice(0, 88)) + '…</span>';
    }
    return PC.esc(s) || '<span class="nul">empty</span>';
  }

  function pager(r) {
    var shown = r.rows.length;
    var out = '<div class="pager"><span class="dim tiny">'
      + (r.total ? 'row ' + ((r.page - 1) * 50 + 1) + '–' + ((r.page - 1) * 50 + shown) + ' of ' + r.total : 'no rows')
      + (filter ? ' · filtered' : '') + '</span>';
    if (r.pages > 1) {
      out += '<div class="row" style="gap:5px">'
        + '<button class="btn sm ghost" data-page="' + Math.max(1, r.page - 1) + '"'
        + (r.page <= 1 ? ' disabled' : '') + '>Previous</button>'
        + '<span class="tiny dimmer">page ' + r.page + ' of ' + r.pages + '</span>'
        + '<button class="btn sm ghost" data-page="' + Math.min(r.pages, r.page + 1) + '"'
        + (r.page >= r.pages ? ' disabled' : '') + '>Next</button></div>';
    }
    return out + '</div>';
  }

  /* ==================================================================== *
   * A single row, in full
   * ==================================================================== */

  function inspect(i) {
    // Re-fetching one row would need a primary key we cannot assume, so the
    // grid keeps the page it drew and hands the object straight back.
    var row = lastRows && lastRows[i];
    if (!row) return;

    var $b = $('<div class="col" style="gap:9px"></div>');
    Object.keys(row).forEach(function (k) {
      var v = row[k];
      var s = v === null || v === undefined ? '' : String(v);
      var long = s.length > 90 || s.indexOf('\n') >= 0;
      $b.append('<div><div class="sect-title" style="margin:0 0 3px">' + PC.esc(k) + '</div>'
        + (s === ''
            ? '<span class="nul">' + (v === null ? 'null' : 'empty') + '</span>'
            : '<div class="well mono" style="white-space:pre-wrap;font-size:11.5px'
              + (long ? ';max-height:200px;overflow:auto' : '') + '">' + PC.esc(s) + '</div>')
        + '</div>');
    });

    var openable = table === 'prompts' && row.id;
    PC.sheet({
      title: table + ' · row ' + (row.id !== undefined ? '#' + row.id : i + 1),
      body: $b, wide: true,
      buttons: [
        { label: 'Close' },
        { label: 'Copy as JSON', action: function () { PC.copy(JSON.stringify(row, null, 2), 'Row copied as JSON.'); } },
        openable ? { label: 'Open in the Forge', kind: 'primary', action: function () { PC.go('forge', Number(row.id)); } } : null
      ].filter(Boolean)
    });
  }

  /* ==================================================================== *
   * SQL console
   * ==================================================================== */

  function console_() {
    var $b = $('<div class="col" style="gap:9px"></div>')
      .append('<p class="dim tiny">Read-only. One statement, and only <code class="mono">SELECT</code>, '
        + '<code class="mono">WITH</code>, <code class="mono">PRAGMA</code> or <code class="mono">EXPLAIN</code>. '
        + 'Results are capped at 500 rows.</p>')
      .append('<textarea id="db-sql-in" class="mono" rows="5" spellcheck="false"'
        + ' placeholder="SELECT target, COUNT(*) n FROM prompts GROUP BY target ORDER BY n DESC"></textarea>')
      .append('<div class="row wrap" style="gap:5px" id="db-sql-eg"></div>')
      .append('<div id="db-sql-out"></div>');

    var examples = [
      ['Top rated', 'SELECT id, title, llm_rating, user_rating FROM prompts ORDER BY COALESCE(user_rating, llm_rating) DESC LIMIT 20'],
      ['Tag usage', 'SELECT t.name, COUNT(*) n FROM tags t JOIN prompt_tags pt ON pt.tag_id = t.id GROUP BY t.id ORDER BY n DESC'],
      ['Model cost', 'SELECT op, COUNT(*) n, SUM(tokens_out) out_tokens FROM llm_runs GROUP BY op ORDER BY out_tokens DESC'],
      ['Orphans', 'SELECT id, title FROM prompts WHERE parent_id IS NOT NULL AND parent_id NOT IN (SELECT id FROM prompts)'],
      ['Schema', "SELECT name, sql FROM sqlite_master WHERE type = 'index'"]
    ];
    $b.find('#db-sql-eg').html(examples.map(function (e, i) {
      return '<button class="btn sm ghost" data-eg="' + i + '">' + PC.esc(e[0]) + '</button>';
    }).join(''));
    $b.on('click', '[data-eg]', function () {
      $b.find('#db-sql-in').val(examples[Number($(this).data('eg'))][1]).trigger('focus');
    });

    function run() {
      var sql = $.trim($b.find('#db-sql-in').val());
      if (!sql) return;
      $b.find('#db-sql-out').html('<p class="dim tiny">Running…</p>');
      PC.api('db.query', { sql: sql }, { post: false }).then(function (r) {
        if (!r.count) {
          $b.find('#db-sql-out').html('<p class="dim">No rows. <span class="dimmer">'
            + r.ms + ' ms</span></p>');
          return;
        }
        $b.find('#db-sql-out').html('<div class="tbl-wrap" style="max-height:340px;overflow:auto">'
          + '<table class="tbl"><thead><tr>'
          + r.columns.map(function (c) { return '<th>' + PC.esc(c) + '</th>'; }).join('')
          + '</tr></thead><tbody>'
          + r.rows.map(function (row) {
              return '<tr>' + r.columns.map(function (c) { return '<td>' + cell(row[c]) + '</td>'; }).join('') + '</tr>';
            }).join('')
          + '</tbody></table></div>'
          + '<p class="tiny dimmer" style="margin-top:7px">' + r.count + ' row' + (r.count === 1 ? '' : 's')
          + ' in ' + r.ms + ' ms' + (r.count === 500 ? ' · capped' : '') + '</p>');
      }, function (err) {
        $b.find('#db-sql-out').html('<div class="well" style="border-color:var(--bad)">'
          + '<b class="bad">Rejected</b><p class="tiny" style="margin:4px 0 0">' + PC.esc(err.message) + '</p></div>');
      });
    }

    $b.on('keydown', '#db-sql-in', function (e) {
      if ((e.metaKey || e.ctrlKey) && e.key === 'Enter') { e.preventDefault(); run(); }
    });

    PC.sheet({
      title: 'SQL console', body: $b, wide: true,
      buttons: [{ label: 'Close' }, { label: 'Run  ⌘↵', kind: 'primary', keepOpen: true, action: run }]
    });
    setTimeout(function () { $b.find('#db-sql-in').trigger('focus'); }, 60);
  }

  /* ==================================================================== *
   * Maintenance
   * ==================================================================== */

  function vacuum() {
    PC.confirm('Vacuum and reindex?',
      'This rewrites the database file to reclaim space and rebuilds the full-text index. '
      + 'Nothing is deleted. On a large library it can take a few seconds.',
      'Vacuum'
    ).then(function (yes) {
      if (!yes) return;
      PC.status('Vacuuming…');
      PC.api('db.vacuum', {}).then(function (r) {
        var saved = r.before - r.after;
        PC.toast(saved > 0
          ? 'Reclaimed ' + PC.bytes(saved) + ' — the file is now ' + PC.bytes(r.after) + '.'
          : 'Already compact at ' + PC.bytes(r.after) + '. The index was rebuilt.',
          { kind: 'ok', title: 'Done' });
        PC.status('Ready.');
        tables();
      }, PC.oops('Vacuum failed'));
    });
  }

  PC.views.data = D;
}(jQuery));
