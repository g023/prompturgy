<?php
/**
 * Prompturgy — the application shell.
 *
 * Everything below the title bar is rendered by js/*.js against api/index.php.
 * This file exists to emit a correct <head>, the static furniture, and the
 * one server-side value the client cannot bootstrap itself: the base path.
 *
 * @author  g023 (github.com/g023)
 * @license MIT
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/bootstrap.php';

$base = Http::basePath();
$boot = [
    'base'    => $base,
    'name'    => PC_APP_NAME,
    'version' => PC_VERSION,
    'theme'   => Settings::str('theme'),
    'accent'  => Settings::str('accent'),
    'glass'   => Settings::int('glass_intensity'),
];
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?= $e($boot['theme'] === 'dark' ? 'dark' : 'light') ?>" data-glass="<?= (int) $boot['glass'] ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="color-scheme" content="light dark">
<meta name="robots" content="noindex, nofollow">
<meta name="description" content="<?= $e(PC_APP_TAGLINE) ?> — a workshop for building, rating and organising image-generation prompts.">
<title><?= $e(PC_APP_NAME) ?> — <?= $e(PC_APP_TAGLINE) ?></title>
<link rel="stylesheet" href="css/prompturgy.css?v=<?= $e(PC_VERSION) ?>">
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'><defs><linearGradient id='g' x1='0' y1='0' x2='1' y2='1'><stop offset='0' stop-color='%238b5cf6'/><stop offset='.5' stop-color='%233b82f6'/><stop offset='1' stop-color='%2306b6d4'/></linearGradient></defs><rect width='64' height='64' rx='15' fill='url(%23g)'/><path d='M32 13l4.6 11.2L48 28.8l-11.4 4.6L32 44.6l-4.6-11.2L16 28.8l11.4-4.6z' fill='%23fff' opacity='.95'/><circle cx='46' cy='47' r='4' fill='%23fff' opacity='.75'/></svg>">
</head>
<body>

<div id="shell">
  <div id="progress"></div>

  <!-- ================= title bar ================= -->
  <header id="titlebar">
    <div class="lights">
      <button class="light red" type="button" data-light="close" title="Close all panels" aria-label="Close panels"></button>
      <button class="light yellow" type="button" data-light="rail" title="Toggle the sidebar" aria-label="Toggle sidebar"></button>
      <button class="light green" type="button" data-light="zoom" title="Focus the editor" aria-label="Focus the editor"></button>
    </div>

    <div class="wordmark">
      <b><?= $e(PC_APP_NAME) ?></b>
      <span><?= $e(PC_APP_TAGLINE) ?></span>
    </div>

    <div id="omni" role="button" tabindex="0" aria-label="Open the command palette">
      <span class="glyph">⌘</span>
      <span class="ph">Search prompts, run commands…</span>
      <kbd>⌘K</kbd>
    </div>

    <!-- Appearance is a first-class control, not a traffic light. Three states,
         because "follow the system" is a real answer and a two-way toggle
         silently threw it away. -->
    <div class="seg theme-switch" id="theme-switch" role="group" aria-label="Appearance">
      <button type="button" data-theme-set="light" title="Light" aria-label="Light">☀</button>
      <button type="button" data-theme-set="auto" title="Match the system" aria-label="Match the system">◑</button>
      <button type="button" data-theme-set="dark" title="Dark" aria-label="Dark">☽</button>
    </div>
  </header>

  <!-- ================= source list ================= -->
  <nav id="rail" aria-label="Sections">
    <div class="rail-group">Workshop</div>
    <button class="nav" data-view="forge"><span class="ico">✦</span> Forge <kbd>1</kbd></button>
    <button class="nav" data-view="library"><span class="ico">▤</span> Library <span class="badge" data-stat="active">0</span></button>
    <button class="nav" data-view="lab"><span class="ico">⚗</span> Lab</button>

    <div class="rail-group">Materials</div>
    <button class="nav" data-view="wildcards"><span class="ico">⁂</span> Wildcards <span class="badge" data-stat="wildcards">0</span></button>
    <button class="nav" data-view="negatives"><span class="ico">⊘</span> Negatives <span class="badge" data-stat="negatives">0</span></button>
    <button class="nav" data-view="collections"><span class="ico">◫</span> Collections <span class="badge" data-stat="collections">0</span></button>

    <div class="rail-group">Instruments</div>
    <button class="nav" data-view="scout"><span class="ico">⌖</span> Insights <span class="badge" data-stat="insights">0</span></button>
    <button class="nav" data-view="insight"><span class="ico">◔</span> Analytics</button>
    <button class="nav" data-view="runs"><span class="ico">⟲</span> Model runs <span class="badge" data-stat="runs">0</span></button>
    <button class="nav" data-view="data"><span class="ico">▦</span> Database</button>
    <button class="nav" data-view="settings"><span class="ico">⚙</span> Settings</button>

    <div class="rail-foot">
      <div><?= $e(PC_APP_NAME) ?> v<?= $e(PC_VERSION) ?></div>
      <div>by <a href="https://github.com/g023" target="_blank" rel="noopener noreferrer">g023</a> · MIT</div>
    </div>
  </nav>

  <!-- ================= main ================= -->
  <main id="main">

    <!-- ---------- FORGE ---------- -->
    <section class="view" id="view-forge" data-view="forge">
      <div class="toolbar">
        <h2>Forge</h2>
        <select id="f-target" style="width:auto" title="Which renderer this prompt is written for"></select>
        <select id="f-category" style="width:auto" title="Category"></select>
        <div class="sep"></div>
        <button class="btn magic" id="f-enhance" title="Rewrite this prompt with the model, then show you what changed (⌘↵)"><span class="ico">✦</span> Rewrite with AI</button>
        <button class="btn" id="f-conjure" title="Invent a brand new prompt (⌘⇧N)"><span class="ico">🜛</span> Conjure</button>
        <button class="btn" id="f-dice" title="Offline random prompt — no model needed (⌘R)"><span class="ico">⚄</span> Roll</button>
        <div class="sep"></div>
        <button class="btn" id="f-rate" title="Have the model rate this prompt">☆ Rate</button>
        <button class="btn" id="f-system" title="See and edit the instructions the model is given">≡ System prompt</button>
        <button class="btn" id="f-more" title="More AI actions">⋯</button>
        <div class="grow"></div>
        <button class="btn ghost" id="f-new" title="Start a new prompt (⌘N)">New</button>
        <button class="btn primary" id="f-save" title="Save (⌘S)">Save</button>
      </div>

      <div class="split">
        <div class="forge-left">
          <div class="editor-head">
            <input type="text" class="title grow" id="f-title" placeholder="Untitled prompt" autocomplete="off" spellcheck="false">
            <button class="btn icon ghost" id="f-fav" title="Favourite">☆</button>
            <button class="btn icon ghost" id="f-title-ai" title="Let the model title, categorise and tag this">🏷</button>
          </div>

          <div>
            <div class="pane-label">
              <span>Positive prompt</span>
              <button class="btn sm ghost" id="f-chips-toggle" title="Insert descriptive language">＋ Language</button>
              <span class="count" id="f-pos-count">0 words · ~0 tokens</span>
            </div>
            <textarea id="positive" class="code" spellcheck="true"
              placeholder="Describe the image you want. One clause each for subject, light, camera, composition and mood beats a hundred quality boosters.&#10;&#10;Dynamic syntax works here too: {a|b|c}, __lighting__, 2$$__palette__, {2$$ and |red|blue|gold}"></textarea>
            <div id="f-chips" class="row wrap hidden" style="margin-top:8px"></div>
          </div>

          <div class="negative-wrap" id="f-neg-wrap">
            <div class="pane-label">
              <span>Negative prompt</span>
              <span class="badge" id="f-neg-mode">field</span>
              <button class="btn sm ghost" id="f-neg-preset">Presets</button>
              <button class="btn sm ghost" id="f-neg-ai" title="Ask the model what to exclude">✦ Suggest</button>
              <span class="count" id="f-neg-count">0 words</span>
            </div>
            <textarea id="negative" class="code" spellcheck="false" placeholder="What must not appear. Short lists beat long ones."></textarea>
          </div>

          <div>
            <div class="pane-label"><span>Notes</span></div>
            <textarea id="f-notes" rows="2" placeholder="Why this prompt exists, what it is for, what you learned from it."></textarea>
          </div>

          <div class="row wrap">
            <span class="dim tiny">Tags</span>
            <div id="f-tags" class="row wrap grow"></div>
            <input type="text" id="f-tag-add" placeholder="add tag…" style="width:120px" autocomplete="off">
          </div>

          <div class="card" id="f-dynamic" hidden>
            <header>⁂ Dynamic template <span class="badge accent" id="f-dyn-count">—</span>
              <button class="btn sm" id="f-expand">Expand ×5</button>
              <button class="btn sm ghost" id="f-grid">Grid</button>
            </header>
            <div class="body col" id="f-dyn-out"></div>
          </div>

          <div class="card" id="f-ai-out" hidden>
            <header id="f-ai-title">Model output
              <button class="btn sm ghost" id="f-ai-close">Dismiss</button>
            </header>
            <div class="body" id="f-ai-body"></div>
          </div>
        </div>

        <aside class="forge-right">
          <div class="card">
            <header>Prompt Doctor <span class="badge" id="d-target">—</span></header>
            <div class="body">
              <div class="gauge">
                <div class="ring">
                  <svg width="66" height="66" viewBox="0 0 66 66">
                    <circle class="bg" cx="33" cy="33" r="28"></circle>
                    <circle class="fg" id="d-arc" cx="33" cy="33" r="28"
                            stroke-dasharray="175.9" stroke-dashoffset="175.9"></circle>
                  </svg>
                  <div class="num" id="d-score">—</div>
                </div>
                <div class="meta">
                  <b id="d-verdict">Write something</b>
                  <span id="d-stats">0 words · 0 tokens · 0 clauses</span>
                </div>
              </div>
              <div class="dims" id="d-dims"></div>
              <div class="coverage" id="d-coverage" style="margin-top:11px"></div>
            </div>
          </div>

          <div class="card" id="d-issues-card" hidden>
            <header>Findings <span class="badge" id="d-issue-n">0</span></header>
            <div class="body" id="d-issues"></div>
          </div>

          <div class="card">
            <header>Compiled for <span class="badge accent" id="c-target">—</span>
              <button class="btn sm" id="c-copy">Copy</button>
            </header>
            <div class="body">
              <div class="compiled" id="c-out"><span class="dim">—</span></div>
              <hr class="divider" style="margin:11px 0">
              <div class="stat-strip" id="c-stats"></div>
              <div id="c-notes" class="tiny dim" style="margin-top:8px"></div>
            </div>
          </div>

          <div class="card">
            <header>Rating</header>
            <div class="body col">
              <div class="row">
                <span class="dim tiny" style="width:52px">Yours</span>
                <div class="stars" id="r-user"></div>
                <span class="dim tiny" id="r-user-v">unrated</span>
              </div>
              <div class="row">
                <span class="dim tiny" style="width:52px">Model</span>
                <div class="stars sm" id="r-llm"></div>
                <span class="dim tiny" id="r-llm-v">unrated</span>
              </div>
              <div class="row">
                <span class="dim tiny" style="width:52px">Quality</span>
                <div class="grow"><div class="bars"><div class="b" style="grid-template-columns:1fr 44px">
                  <div class="track"><i id="r-q-bar" style="width:0"></i></div>
                  <span class="n" id="r-q-v">—</span>
                </div></div></div>
              </div>
              <div id="r-rationale" class="tiny dim"></div>
            </div>
          </div>

          <div class="card" id="f-meta-card" hidden>
            <header>Provenance</header>
            <div class="body"><dl class="kv" id="f-meta"></dl></div>
          </div>
        </aside>
      </div>
    </section>

    <!-- ---------- LIBRARY ---------- -->
    <section class="view" id="view-library" data-view="library">
      <div class="toolbar">
        <h2>Library</h2>
        <input type="search" id="l-q" placeholder="Search titles, bodies, notes…" style="width:min(300px,32vw)">
        <select id="l-sort" style="width:auto">
          <option value="updated">Recently updated</option>
          <option value="created">Newest</option>
          <option value="quality">Best quality</option>
          <option value="rating">Highest rated</option>
          <option value="doctor">Best doctor score</option>
          <option value="tokens">Longest</option>
          <option value="title">Title A–Z</option>
          <option value="random">Surprise me</option>
        </select>
        <div class="seg" id="l-mode">
          <button data-mode="grid" class="on">Cards</button>
          <button data-mode="list">List</button>
        </div>
        <div class="sep"></div>
        <button class="btn sm ghost" id="l-unrated" title="Only prompts nobody has rated">Unrated</button>
        <button class="btn sm ghost" id="l-fav" title="Only favourites">★</button>
        <button class="btn sm ghost" id="l-dyn" title="Only dynamic templates">⁂</button>
        <button class="btn sm ghost" id="l-clear">Clear</button>
        <div class="grow"></div>
        <span class="dim tiny" id="l-count"></span>
        <button class="btn sm" id="l-rate-all" title="Have the model rate everything unrated">✦ Rate unrated</button>
        <button class="btn sm" id="l-export">Export</button>
        <button class="btn sm" id="l-import">Import</button>
      </div>

      <div class="bulkbar" id="l-bulk" hidden>
        <b id="l-bulk-n">0 selected</b>
        <button class="btn sm" onclick="PC.views.library.bulk('rate')">Rate with the model</button>
        <button class="btn sm" onclick="PC.views.library.bulk('collect')">Add to collection</button>
        <button class="btn sm" onclick="PC.views.library.bulk('fav')">Favourite</button>
        <button class="btn sm" onclick="PC.views.library.bulk('export')">Export</button>
        <button class="btn sm" onclick="PC.views.library.bulk('archive')">Archive</button>
        <button class="btn sm danger" onclick="PC.views.library.bulk('delete')">Delete</button>
        <div class="grow"></div>
        <button class="btn sm ghost" onclick="PC.views.library.bulk('clear')">Deselect</button>
      </div>

      <div class="lib-body">
        <aside class="lib-facets" id="l-facets"></aside>
        <div class="scroll">
          <div class="grid" id="l-list"><div class="empty"><div class="glyph">▤</div><h3>Loading…</h3></div></div>
          <div class="pager" id="l-pager"></div>
        </div>
      </div>
    </section>

    <!-- ---------- LAB ---------- -->
    <section class="view" id="view-lab" data-view="lab">
      <div class="toolbar">
        <h2>Lab</h2>
        <span class="dim tiny">Experiments that need two prompts, many prompts, or the open web.</span>
      </div>
      <div class="scroll pad col" id="lab-body" style="gap:14px"></div>
    </section>

    <!-- ---------- WILDCARDS ---------- -->
    <section class="view" id="view-wildcards" data-view="wildcards">
      <div class="toolbar">
        <h2>Wildcards</h2>
        <span class="dim tiny">Named lists you can call from any prompt with <code class="mono">__name__</code>.</span>
        <div class="grow"></div>
        <button class="btn primary sm" id="w-new">＋ New wildcard</button>
      </div>
      <div class="scroll pad" id="w-body"></div>
    </section>

    <!-- ---------- NEGATIVES ---------- -->
    <section class="view" id="view-negatives" data-view="negatives">
      <div class="toolbar">
        <h2>Negative presets</h2>
        <span class="dim tiny">Reusable exclusion lists. Short beats long — every negative token is conditioning you spent elsewhere.</span>
        <div class="grow"></div>
        <button class="btn primary sm" id="n-new">＋ New preset</button>
      </div>
      <div class="scroll pad" id="n-body"></div>
    </section>

    <!-- ---------- COLLECTIONS ---------- -->
    <section class="view" id="view-collections" data-view="collections">
      <div class="toolbar">
        <h2>Collections</h2>
        <div class="grow"></div>
        <button class="btn primary sm" id="co-new">＋ New collection</button>
      </div>
      <div class="scroll pad" id="co-body"></div>
    </section>

    <!-- ---------- INSIGHTS ---------- -->
    <section class="view" id="view-scout" data-view="scout">
      <div class="toolbar">
        <h2>Insights</h2>
        <span class="dim tiny">What the open web knows about each renderer — kept, searchable, and still answering.</span>
        <select id="in-target" style="width:auto"></select>
        <input type="search" id="in-q" placeholder="Search reports and conversations…" style="width:min(280px,28vw)">
        <div class="grow"></div>
        <span class="dim tiny" id="in-meta"></span>
        <button class="btn sm ghost" id="in-refresh">Refresh</button>
        <button class="btn primary sm" id="in-new">⌖ Scout a renderer</button>
      </div>
      <div class="insight-body">
        <aside class="lib-facets" id="in-list"></aside>
        <div class="scroll pad col" id="in-detail" style="gap:14px"></div>
      </div>
    </section>

    <!-- ---------- ANALYTICS ---------- -->
    <section class="view" id="view-insight" data-view="insight">
      <div class="toolbar">
        <h2>Analytics</h2>
        <div class="grow"></div>
        <button class="btn sm ghost" id="i-refresh">Refresh</button>
      </div>
      <div class="scroll pad col" id="i-body" style="gap:14px"></div>
    </section>

    <!-- ---------- RUNS ---------- -->
    <section class="view" id="view-runs" data-view="runs">
      <div class="toolbar">
        <h2>Model runs</h2>
        <span class="dim tiny">Every call to every model, with latency, tokens and the raw payload.</span>
        <div class="grow"></div>
        <button class="btn sm ghost" id="ru-refresh">Refresh</button>
      </div>
      <div class="scroll pad" id="ru-body"></div>
    </section>

    <!-- ---------- DATABASE ---------- -->
    <section class="view" id="view-data" data-view="data">
      <div class="toolbar">
        <h2>Database</h2>
        <select id="db-table" style="width:auto"></select>
        <input type="search" id="db-filter" placeholder="Filter rows…" style="width:200px">
        <div class="sep"></div>
        <button class="btn sm" id="db-sql">SQL console</button>
        <button class="btn sm ghost" id="db-vacuum">Vacuum &amp; reindex</button>
        <div class="grow"></div>
        <span class="dim tiny" id="db-meta"></span>
      </div>
      <div class="scroll pad" id="db-body"></div>
    </section>

    <!-- ---------- SETTINGS ---------- -->
    <section class="view" id="view-settings" data-view="settings">
      <div class="toolbar">
        <h2>Settings</h2>
        <div class="grow"></div>
        <button class="btn ghost sm" id="s-reset">Restore defaults</button>
        <button class="btn primary sm" id="s-save">Save settings</button>
      </div>
      <div class="scroll pad col" id="s-body" style="gap:14px"></div>
    </section>

    <div class="veil" id="veil"><div><div class="spinner" style="margin:0 auto"></div><div class="label" id="veil-label">Working…</div></div></div>
  </main>

  <!-- ================= status bar ================= -->
  <footer id="statusbar">
    <span class="dot" id="st-dot"></span>
    <span id="st-provider">—</span>
    <span class="sep"></span>
    <span id="st-msg" class="grow"></span>
    <span id="st-db"></span>
  </footer>
</div>

<!-- ================= overlays ================= -->
<div id="scrim"></div>

<div id="palette" role="dialog" aria-label="Command palette">
  <input type="text" id="pal-q" placeholder="Type a command or search your library…" autocomplete="off" spellcheck="false">
  <div class="results" id="pal-res"></div>
</div>

<div class="sheet" id="sheet" role="dialog" aria-modal="true">
  <header><h3 id="sheet-title">—</h3><div class="grow"></div><button class="btn icon ghost" id="sheet-x" aria-label="Close">✕</button></header>
  <div class="body" id="sheet-body"></div>
  <footer id="sheet-foot"></footer>
</div>

<div id="toasts" aria-live="polite"></div>

<script>window.PC_BOOT = <?= json_encode($boot, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) ?>;</script>
<script src="js/jquery/jquery.min.js"></script>
<script src="js/app.js?v=<?= $e(PC_VERSION) ?>"></script>
<script src="js/forge.js?v=<?= $e(PC_VERSION) ?>"></script>
<script src="js/library.js?v=<?= $e(PC_VERSION) ?>"></script>
<script src="js/lab.js?v=<?= $e(PC_VERSION) ?>"></script>
<script src="js/materials.js?v=<?= $e(PC_VERSION) ?>"></script>
<script src="js/insight.js?v=<?= $e(PC_VERSION) ?>"></script>
<script src="js/scout.js?v=<?= $e(PC_VERSION) ?>"></script>
<script src="js/data.js?v=<?= $e(PC_VERSION) ?>"></script>
<script src="js/settings.js?v=<?= $e(PC_VERSION) ?>"></script>
<script>jQuery(function () { PC.start(); });</script>
</body>
</html>
