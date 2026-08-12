# g023's Prompturgy

**The workshop for image prompts.**

A self-hosted workshop for writing, refining, rating and organising prompts for
modern AI image generators — Krea 2, Z-Image Turbo, FLUX.1, SDXL / SD 1.5,
Midjourney v7 and Nano Banana / Gemini Image. Powered by your own Ollama server,
or by DeepSeek V4 Flash when you want a frontier model with live web search.

No build step. No package manager. No cloud service. No accounts. Drop the folder
on any box with PHP 8.1+ and `pdo_sqlite`, run the seeder, and open it.

- **Repository:** <https://github.com/g023/prompturgy>
- **Author:** g023 — <https://github.com/g023>
- **License:** MIT (see `LICENSE`)

---

## ⚠️ Read this before you install it

Prompturgy is a **single-operator tool for a protected folder.** It is not a
multi-user web application and it must not be treated as one.

* **There are no user accounts, no login, and no authorisation checks.**
  Anyone who can reach the URL has the full application: they can read, edit and
  delete every prompt, read the run log, change every setting, point the app at
  any Ollama server, run read-only SQL against the database and spend your
  DeepSeek API credit.
* **Do not put this folder on the public internet.** Run it on `localhost`, on a
  LAN box you control, or behind HTTP auth / a VPN / an SSO proxy. If you expose
  it, put authentication *in front of it* at the web-server level.
* **It stores an API key on disk.** If you use DeepSeek, your key sits in
  `K.dat` in the project root. The bundled `.htaccess` denies that file over
  HTTP, but that protection only exists if your server actually honours
  `.htaccess` (Apache with `AllowOverride` enabled). On nginx, Caddy, IIS,
  `php -S` or any other server, **the deny rules do nothing** and you must
  reproduce them in your own server config. See *Deployment* below.
* **The CSRF token is per-session and does not rotate.** That is adequate for a
  trusted single operator and inadequate for a hostile network.
* **The Database view includes a read-only SQL console.** Read-only means it will
  not write, not that it is safe for an untrusted visitor to hold.

### Disclaimer

This software is provided **as is, without warranty of any kind**, express or
implied, including but not limited to the warranties of merchantability, fitness
for a particular purpose and non-infringement. In no event shall the author be
liable for any claim, damages or other liability arising from, out of or in
connection with the software or its use. See `LICENSE` for the full MIT text.

You are responsible for how you deploy and use it — including securing the
folder, protecting your API keys, the cost of any API calls the application
makes on your behalf, and complying with the terms of any model provider or
image generator you use it with. Prompturgy is not affiliated with, endorsed by
or connected to any model provider, image generator or other third party. Any
product or company name that appears in this repository is used only to identify
which prompt grammar or API endpoint the tool is speaking to, and remains the
property of its respective owner. Prompt guidance here reflects the behaviour of
those models at the time of writing and will drift as they change.

---

## Screenshots

### Forge — the editor

Positive and negative bodies, live token budget, target selector, tags and
notes. On the right: the Prompt Doctor grading the prompt *against its target*,
the findings it produced, the compiled output for that renderer, ratings and
provenance.

![The Forge editor, with the Prompt Doctor panel scoring a Krea 2 prompt](screenshots/forge.png)

### Library — search, facet, fork

Full-text search across titles, bodies and notes, with facets for renderer,
category, collection and tag, and cards showing quality scores at a glance.

![The Library view, faceted by renderer and category, showing prompt cards](screenshots/library.png)

### Insights — scout a renderer, then keep what came back

Send the model to the open web to research how a renderer actually wants to be
prompted. The report is filed in the database, rendered to markdown, made
searchable, and stays answerable — ask a follow-up and the model gets the
report, the whole thread and the web again.

![An Insights report on Krea 2 with do/avoid findings, an example prompt and sources](screenshots/insights.png)

### Analytics — the shape of your library

Quality distribution, averages by renderer and category, origin breakdown,
activity over time, and what the best prompts in the corpus are.

![The Analytics view with quality distribution and per-renderer breakdowns](screenshots/analytics.png)

### Settings — every knob, explained

Provider choice and fallback, Ollama server and model, DeepSeek model and web
search, reasoning display, and full sampling control for each provider
separately.

![The Settings view showing provider, Ollama, DeepSeek and sampling sections](screenshots/settings.png)

---

## What makes it different

Most prompt libraries store a prompt as a string. Prompturgy stores the *intent*
and derives the string, because image models do not merely have different tastes
— they have **incompatible grammars**.

`masterpiece, best quality, 8k` is load-bearing on SD 1.5 and a dead token that
degrades output on Krea 2. Krea 2 has no negative-prompt field at all; SDXL is
unusable without one. Krea 2 wants a flowing paragraph ordered subject →
appearance → props → composition → environment → lighting → medium; Midjourney
wants a short phrase plus `--` flags.

So every renderer is described by a capability table in `lib/Targets.php`, and
the editor, the linter, the compiler, the retargeter and the LLM system prompts
all read from it. Change the target and the app changes shape.

| Target | Prompt form | Negative prompt | Quality boosters | Weighting |
| --- | --- | --- | --- | --- |
| **Krea 2** | flowing paragraph, subject first, medium/camera last | no field — folded inline as `(concept:-1.0)` | harmful | inline signed weights |
| **Z-Image Turbo** | natural language, terse | supported, short is better | harmful | none |
| **FLUX.1** | natural language, long tolerated | none (guidance-distilled) | harmful | none |
| **SDXL / SD 1.5** | comma-separated tags | essential, long lists work | helps on SD 1.5 | `(token:1.2)` |
| **Midjourney v7** | short phrase + `--` flags | `--no token` | harmful | `::weight` |
| **Nano Banana / Gemini Image** | conversational instruction | none | harmful | none |
| **Generic / Portable** | neutral middle dialect | supported | avoided | `(token:1.2)` |

Targets are editable in the app (and resettable to the shipped defaults), so you
can tune a capability table as a renderer changes without touching code.

Full reasoning: `insights/prompting/one-prompt-many-targets.md`.

---

## Features

**Forge** — the editor. Positive and negative bodies, target selector, live
token/word budget, tag and category assignment, a language bank of 240
click-to-insert tokens across 14 banks (camera, lens, lighting, composition,
mood, palette, medium, style, subject, setting, detail, material, era, weather),
and **Rewrite with AI**, which hands the whole prompt to your model for a
target-aware rewrite.

**Conjure** — generate a prompt from nothing. Seeded, so a seed reproduces a
result.

**Prompt Doctor** — a linter that grades a prompt against its target across
token economy, portability, structure, hygiene and target fit. Booster tokens
are an error on Krea 2 and fine on SD 1.5. It flags unbound attributes,
negation inside a positive prompt, negatives on targets that ignore them,
over-long tag piles and missing compositional axes.

**Compile** — the canonical prompt rendered into the grammar the selected target
actually speaks, with a note on what the compiler had to do (folding exclusions
into inline weights, converting tags to prose, emitting `--` flags).

**Library** — search everything with SQLite FTS5. Sort by recency, quality,
rating, doctor score or length; facet by renderer, category, collection and tag;
fork any prompt, and every fork keeps a lineage pointer back to its parent.
Versions are retained and restorable. Export and import as JSON or plain text.

**Lab** — operations that need more than one prompt: blend two prompts,
generate N variations, retarget across renderers, critique, hunt near-duplicates
and sweep a template across a grid.

**Insights** — send the model to the open web to scout a renderer, then *keep*
what came back. Every report is filed in the database and rendered to
`insights/targets/<slug>-<id>.md`, searchable across findings and conversation,
and still answering: ask a follow-up and the model gets the report, the whole
thread and the web again. (Web search requires the DeepSeek provider.)

**Wildcards & templates** — a full dynamic-prompts grammar: `{a|b|c}` choices,
`__wildcard__` list references, `${var}` variables and `{{slot}}` template slots,
with combinatorial grid expansion and a seeded xorshift32 RNG, so a seed always
reproduces the same draw.

**Negatives** — reusable exclusion presets, filed by renderer and strength
(light / balanced / aggressive) and by subject (portrait, product, architecture,
landscape, illustration), built on the principle that short beats long: a long
negative eats conditioning budget for very little return.

**Collections** — group prompts however you like.

**Rating** — rate anything yourself on seven axes (adherence, aesthetic,
specificity, coherence, style fidelity, novelty, negative robustness), *or* let
the model rate it. Anything you leave unrated the model will score, and it rates
its own output too.

**Reasoning, kept** — for models that think before answering, the thinking is
streamed live while the call runs, filed against the prompt afterwards, and
readable from the run log rather than thrown away.

**Analytics** — the whole corpus at a glance: quality distribution, ratings by
renderer and category, tag frequency, origin breakdown, activity timeline and
model-run latency.

**Model runs** — every call to every model, with latency, token counts and the
raw request/response payload. Nothing the model does is hidden from you.

**Database** — browse every table in the SQLite database through the interface.
Sortable, filterable, paginated, with row inspection, a read-only SQL console
and vacuum/reindex.

**Settings** — provider choice and fallback, Ollama server URL, live-listed
model selection, keep-alive, timeouts, DeepSeek model/effort/web-search/prefix-
cache, separate sampling controls per provider (temperature, top-p, top-k,
repeat penalty, context window, max tokens, seed), auto-rate / auto-tag /
auto-title / self-critique behaviour, system-prompt overrides, accent colour,
glass intensity, theme and reduced motion.

---

## Requirements

- **PHP 8.1+** with `pdo_sqlite`, `curl`, `json` and `mbstring`
- A web server that can run PHP — Apache with `.htaccess` support is the
  intended target; anything else works with the deny rules ported by hand
- An [Ollama](https://ollama.com) server, local or on your LAN
- *(optional)* A DeepSeek API key, for DeepSeek V4 Flash and web search

No Composer, no npm, no build. jQuery 3.7.1 is vendored under `js/jquery/`.

---

## Install

```bash
# 1. Put the folder where your web server can see it, then create and seed
#    the database:
php tools/seed.php

# 2. The web server must be able to WRITE the data directory, not just the
#    database file — SQLite creates -wal and -shm files next to the db.
#    If PHP-CLI and the web server run as different users, the blunt fix is:
chmod 777 data
chmod 666 data/prompturgy.sqlite
```

Then open the folder in a browser.

The seeder installs 45 hand-authored prompts spread across every renderer and
category, 17 categories, 3 templates, 8 wildcard lists, 10 negative-prompt
presets and a tag vocabulary. Each seed is written in its target's native
grammar, and they deliberately vary in quality — so the doctor, the ratings and
the analytics view all have something real to work with from the first run.

Other seeder modes:

```bash
php tools/seed.php --reset    # delete the database first, then load
php tools/seed.php --stats    # just report what is in there
```

> **Tighter permissions:** `777`/`666` is the quick fix, not the good one. If you
> can, give the directory and database to the web-server user or a shared group
> instead — e.g. `chgrp -R www-data data && chmod 2770 data && chmod 660
> data/prompturgy.sqlite`, adjusting the group for your platform.

### Pointing at an Ollama server

Settings → Provider → **Ollama**. Any `http://host:port`; the default is
`http://127.0.0.1:11434`. The model list is pulled live from that server. Use
**Test both providers** to confirm reachability before you rely on it.

The Ollama server does not have to be the machine running PHP — point it at a
workstation on the LAN with a real GPU and Prompturgy will use it.

### DeepSeek V4 Flash (optional)

Create a file named `K.dat` in the project root containing **only** your API key:

```bash
printf '%s' 'sk-your-key-here' > K.dat
chmod 640 K.dat        # and make sure the web-server user can read it
```

Then switch the provider in Settings. Prompturgy uses the **Responses API**
(`POST /v1/responses`) with the built-in `web_search` tool, which is what lets
the Insights tab scout a renderer against live sources and keep answering
questions about what it found.

`K.dat` is read server-side only. It is never sent to the browser, never written
to the database, and the bundled root `.htaccess` denies it over HTTP — verify
with `curl -I http://your-host/path/K.dat`, which must return **403**. If it
returns anything else, your server is not applying the rules and your key is
being served to the world; stop and fix that first.

`K.dat` is listed in `.gitignore`. Never commit it.

---

## Model guidance

Constrained decoding (Ollama's `format` field carrying a JSON schema) makes even
2B-class models reliable at *judging* — classification and rating both work
fine. It does nothing for *composing*: ask a 2B model for a 200-token creative
rewrite and it stalls.

| Task | ~2B model | ~3B model |
| --- | --- | --- |
| classify | ✅ | ✅ |
| rate | ✅ | ✅ |
| enhance / rewrite | ❌ pads to the token cap | ✅ |

**Recommendation:** 3B+ for enhance/conjure/blend; anything works for
classify/rate. A 7B model is the smallest that reliably holds a JSON schema
across every operation. If a model returns JSON that ignores the schema, the app
tells you so explicitly rather than silently returning your input unchanged.

> ⚠️ **Do not send `think: false` alongside `format` to Ollama.** In current
> builds it silently disables grammar enforcement and the model answers in free
> prose — no error, no warning. Prompturgy drops the flag whenever a schema is
> set. Full write-up in `insights/integration/ollama-format-vs-think.md`.

---

## Deployment notes

Prompturgy is built for a **protected folder** — a userdir, an intranet path, a
box behind auth. Re-read the warning at the top of this file before deploying.

The `.htaccess` files are written for the userdir reality:

- **No `Options` directives anywhere.** Userdir vhosts typically grant
  `AllowOverride FileInfo AuthConfig Limit Indexes` and *not* `Options`, and a
  single `Options` line under that config is a hard 500 for every request in the
  tree. Directory listing is prevented by `DirectoryIndex` plus the fact that the
  servable directories hold an `index.php`, and the rest are denied outright.
- **No mod_rewrite dependency.** Routing is query-string based
  (`api/index.php?r=prompts.save`), so it works anywhere.
- **`GET`/`POST` only.** No `PUT`, no `DELETE`.

Denied over HTTP by the shipped rules: `K.dat`, `*.sqlite*`, `*.db`, `*.log`,
`*.bak`, `*.sql`, `*.md`, `*.txt`, plus the whole of `data/`, `lib/`, `tools/`,
`seeds/` and `insights/`.

**Not on Apache?** Only `index.php` and `api/index.php` need to be reachable,
plus the static `css/`, `js/` and `screenshots/` directories. Block everything
else — and above all `K.dat` and `data/` — in your server config. An nginx
sketch:

```nginx
location ~ ^/(data|lib|tools|seeds|insights)/          { deny all; }
location ~ /K\.dat$                                    { deny all; }
location ~ \.(sqlite|sqlite-wal|sqlite-shm|db|sql|log|bak|md)$ { deny all; }
```

Adding a password is a two-line change on Apache:

```apache
AuthType Basic
AuthName "Prompturgy"
AuthUserFile /path/outside/the/webroot/.htpasswd
Require valid-user
```

Put that in a vhost/`Directory` block (or in the root `.htaccess` if
`AllowOverride AuthConfig` is granted) and generate the file with `htpasswd -c`.

---

## Layout

```
index.php              shell — chrome, boot payload, asset tags
api/index.php          all 84 routes, one envelope
lib/
  Schema.php           SQLite schema + FTS5 external-content index
  Repo.php             every query in the program
  Conjurer.php         LLM operations and schema-shaped output
  Scout.php            scouting reports and the conversations on them
  PromptEngine.php     wildcard/template grammar, seeded expansion
  Targets.php          renderer capability table — the heart of it
  Doctor.php           target-aware prompt linter
  Lexicon.php          language banks
  Live.php             live reasoning stream
  Providers/           Ollama.php, DeepSeek.php
  Settings.php DB.php Http.php LLM.php Util.php
js/
  app.js               core: routing, api, sheets, toasts, look
  forge.js library.js lab.js materials.js insight.js scout.js data.js settings.js
  jquery/jquery.min.js vendored 3.7.1
css/prompturgy.css     the whole design system
seeds/                 hand-authored corpus
tools/seed.php         installer
data/                  SQLite lives here (writable, HTTP-denied)
insights/              how to prompt each target, and how to pick a model
                       insights/targets/ is where scouting reports are written
screenshots/           the images used by this README
```

**Front-end contract** — a view is two functions:

```js
PC.views.myview = {
  mount: function () { /* build DOM, bind delegated handlers — runs once */ },
  show:  function (arg) { /* refresh data — runs every visit */ }
};
PC.go('myview');
```

**API contract** — every route returns one of:

```json
{ "ok": true,  "data": … }
{ "ok": false, "error": "a human sentence", "data": … }
```

`PC.api(route, params)` returns a jQuery promise of `data` and rejects on
`ok:false`, so no view ever writes `if (r.ok)`. POST is auto-detected from the
route name; the CSRF token rides in `X-CSRF-Token`.

---

## Privacy and what leaves your machine

- Prompts, ratings, settings and run logs live only in `data/prompturgy.sqlite`
  on your own disk. Nothing is uploaded anywhere by the application itself.
- Whatever you send to a model goes to the provider you selected: your own
  Ollama server (stays on your hardware or LAN) or DeepSeek's API (leaves your
  machine, and is billed to your key). Web search sends queries out as well.
- The **Model runs** view shows exactly what was sent and what came back for
  every call, so nothing is hidden.

---

## Reading further

- `insights/prompting/one-prompt-many-targets.md` — the renderer grammar problem,
  and how to write for each target
- `insights/integration/ollama-format-vs-think.md` — structured output, choosing
  a model size, and the provider flag that silently breaks it

---

## Contributing

Issues and pull requests are welcome at
<https://github.com/g023/prompturgy>. Two things to keep in mind:

- There is no build step and no dependency manager, and it should stay that way.
  Plain PHP, plain JS, vendored jQuery.
- If you add or change a renderer, change `lib/Targets.php` — not the editor,
  the doctor or the prompts. Everything downstream reads from that table.

Never include `K.dat`, anything from `data/`, or a screenshot showing an API key
in a pull request.

---

MIT © g023 · <https://github.com/g023/prompturgy>
