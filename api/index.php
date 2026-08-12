<?php
/**
 * Prompturgy — JSON API.
 *
 * Routing is by query string (`?r=prompts.search`) because the deployment
 * target has no mod_rewrite, and every mutation is POST because the vhost
 * only permits GET, POST and OPTIONS.
 *
 * @author  g023 (github.com/g023)
 * @license MIT
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/bootstrap.php';

Http::startSession();

if (Http::method() === 'OPTIONS') {
    header('Allow: GET, POST, OPTIONS');
    http_response_code(204);
    exit;
}

$route = (string) ($_GET['r'] ?? '');

try {
    dispatch($route);
} catch (Throwable $e) {
    Http::fail($e->getMessage(), 500, [
        'where' => basename($e->getFile()) . ':' . $e->getLine(),
        'route' => $route,
    ]);
}

Http::fail('Unknown route: ' . $route, 404);

// ---------------------------------------------------------------------------

function dispatch(string $route): void
{
    switch ($route) {

        // -------------------------------------------------------------------
        // Boot / meta
        // -------------------------------------------------------------------
        case 'boot':
            Http::ok([
                'app' => [
                    'name'    => PC_APP_NAME,
                    'tagline' => PC_APP_TAGLINE,
                    'version' => PC_VERSION,
                    'author'  => 'g023',
                    'url'     => 'https://github.com/g023',
                    'license' => 'MIT',
                    'base'    => Http::basePath(),
                ],
                'csrf'      => Http::csrfToken(),
                'settings'  => Settings::all(),
                'targets'   => Targets::all(),
                'providers' => LLM::providerNames(),
                'facets'    => Repo::facets(),
                'stats'     => Repo::stats(),
                'chips'     => Lexicon::chips(),
                'dims'      => Conjurer::ratingDims(),
                'key_present' => Settings::deepseekKey() !== '',
                'fts'       => DB::hasFts5(),
                'php'       => PHP_VERSION,
            ]);
            // no break — Http::ok exits

        case 'health':
            $name = Http::str('provider', Settings::str('provider'));
            Http::ok(LLM::provider($name)->available() + ['provider' => $name]);

        case 'health.all':
            $out = [];
            foreach (LLM::providerNames() as $n) {
                $out[$n] = LLM::provider($n)->available();
            }
            Http::ok($out);

        // -------------------------------------------------------------------
        // Prompts
        // -------------------------------------------------------------------
        case 'prompts.search':
            Http::ok(Repo::search([
                'q'           => Http::str('q'),
                'target'      => Http::str('target'),
                'kind'        => Http::str('kind'),
                'category'    => Http::str('category'),
                'origin'      => Http::str('origin'),
                'collection'  => Http::str('collection'),
                'tags'        => Http::arr('tags'),
                'tag_mode'    => Http::str('tag_mode', 'any'),
                'favorite'    => Http::bool('favorite'),
                'archived'    => Http::raw('archived') === null ? '' : Http::bool('archived'),
                'unrated'     => Http::bool('unrated'),
                'dynamic'     => Http::bool('dynamic'),
                'has_negative' => Http::bool('has_negative'),
                'min_quality' => Http::raw('min_quality') === null ? '' : Http::num('min_quality'),
                'sort'        => Http::str('sort', 'updated'),
                'page'        => Http::int('page', 1),
                'per_page'    => Http::int('per_page', Settings::int('page_size')),
            ]));

        case 'prompts.get':
            $p = Http::int('id') > 0 ? Repo::find(Http::int('id')) : Repo::findByUid(Http::str('uid'));
            $p === null ? Http::fail('Prompt not found.', 404) : Http::ok($p);

        case 'prompts.save':
            Http::requirePost();
            $id = Http::int('id');
            $payload = [
                'title'    => Http::str('title'),
                'positive' => (string) Http::raw('positive', ''),
                'negative' => (string) Http::raw('negative', ''),
                'notes'    => (string) Http::raw('notes', ''),
                'system_prompt' => (string) Http::raw('system_prompt', ''),
                'kind'     => Http::str('kind', 'prompt'),
                'target'   => Http::str('target', Settings::str('default_target')),
                'category' => Http::str('category'),
                'origin'   => Http::str('origin', 'user'),
                'tags'     => Http::arr('tags'),
                'params'   => Http::obj('params'),
                'version_note' => Http::str('version_note'),
            ];
            if (Http::raw('user_rating') !== null) {
                $payload['user_rating'] = Http::raw('user_rating');
            }
            if (Http::raw('slots') !== null) {
                $payload['slots'] = Http::arr('slots');
            }
            if ($id > 0) {
                $row = Repo::update($id, $payload);
                $row === null ? Http::fail('Prompt not found.', 404) : Http::ok($row);
            }
            if (trim($payload['positive']) === '') {
                Http::fail('A prompt needs a positive body.');
            }
            if (Http::int('parent_id') > 0) {
                $payload['parent_id'] = Http::int('parent_id');
            }
            Http::ok(Repo::create($payload));

        case 'prompts.delete':
            Http::requirePost();
            $ids = Http::arr('ids') ?: [Http::int('id')];
            $n = 0;
            foreach ($ids as $i) {
                $n += Repo::delete((int) $i) ? 1 : 0;
            }
            Http::ok(['deleted' => $n]);

        case 'prompts.fork':
            Http::requirePost();
            $f = Repo::fork(Http::int('id'), array_filter([
                'title'    => Http::str('title'),
                'positive' => Http::str('positive'),
                'negative' => Http::raw('negative') === null ? null : Http::str('negative'),
                'target'   => Http::str('target'),
            ], static fn($v): bool => $v !== null && $v !== ''));
            $f === null ? Http::fail('Prompt not found.', 404) : Http::ok($f);

        case 'prompts.flag':
            Http::requirePost();
            $ids = Http::arr('ids') ?: [Http::int('id')];
            $field = Http::str('field', 'is_favorite');
            if (!in_array($field, ['is_favorite', 'is_archived'], true)) {
                Http::fail('Unknown flag.');
            }
            $val = Http::bool('value') ? 1 : 0;
            foreach ($ids as $i) {
                DB::run("UPDATE prompts SET {$field} = ?, updated_at = datetime('now') WHERE id = ?", [$val, (int) $i]);
            }
            Http::ok(['updated' => count($ids), 'field' => $field, 'value' => $val]);

        case 'prompts.rate':
            Http::requirePost();
            $id = Http::int('id');
            if (Repo::find($id) === null) {
                Http::fail('Prompt not found.', 404);
            }
            Repo::addRating(
                $id,
                'user',
                Http::num('overall'),
                (array) Http::obj('dims'),
                Http::str('rationale')
            );
            Http::ok(Repo::find($id));

        case 'prompts.use':
            Http::requirePost();
            DB::run("UPDATE prompts SET use_count = use_count + 1 WHERE id = ?", [Http::int('id')]);
            Repo::activity('use', Http::int('id'), 'Copied to clipboard');
            Http::ok(['ok' => true]);

        case 'prompts.similar':
            Http::ok(Repo::similar(Http::int('id'), Http::num('threshold', 0.5)));

        case 'prompts.family':
            Http::ok(Repo::family(Http::int('root')));

        case 'prompts.duplicates':
            Http::ok(Repo::duplicates());

        case 'prompts.version.restore':
            Http::requirePost();
            $v = DB::one('SELECT * FROM prompt_versions WHERE id = ?', [Http::int('version_id')]);
            if ($v === null) {
                Http::fail('Version not found.', 404);
            }
            Http::ok(Repo::update((int) $v['prompt_id'], [
                'title'    => (string) $v['title'],
                'positive' => (string) $v['positive'],
                'negative' => (string) $v['negative'],
                'version_note' => 'restored v' . $v['version'],
            ]));

        // -------------------------------------------------------------------
        // Static analysis, compilation, expansion
        // -------------------------------------------------------------------
        case 'doctor':
            Http::ok(Doctor::analyse(
                (string) Http::raw('positive', ''),
                (string) Http::raw('negative', ''),
                Http::str('target', Settings::str('default_target'))
            ));

        case 'compile':
            $target = Http::str('target', Settings::str('default_target'));
            $pos = (string) Http::raw('positive', '');
            $neg = (string) Http::raw('negative', '');
            $c = Targets::compile($pos, $neg, $target, Http::obj('params'));
            Http::ok([
                'compiled' => $c,
                'doctor'   => Doctor::analyse($c['positive'], $c['negative'], $target),
                'source_doctor' => Doctor::analyse($pos, $neg, $target),
                'tokens'   => Util::estimateTokens($c['positive']),
                'dynamic'  => PromptEngine::isDynamic($pos),
            ]);

        case 'expand':
            $engine = new PromptEngine();
            $tpl = (string) Http::raw('positive', '');
            $count = (int) Util::clamp((float) Http::int('count', 1), 1, 25);
            $seed = Http::str('seed');
            $slots = [];
            foreach (Http::obj('slots') as $k => $v) {
                $slots[(string) $k] = is_scalar($v) ? (string) $v : '';
            }
            $out = [];
            for ($i = 0; $i < $count; $i++) {
                $s = $seed !== '' ? ($count > 1 ? $seed . '-' . $i : $seed) : bin2hex(random_bytes(4));
                $out[] = $engine->expand($tpl, $s, $slots);
            }
            $neg = (string) Http::raw('negative', '');
            $negOut = PromptEngine::isDynamic($neg) ? $engine->expand($neg, $seed ?: null, $slots)['text'] : $neg;

            if (Http::isPost() && Http::checkCsrf() && Http::int('id') > 0) {
                foreach ($out as $o) {
                    DB::insert('expansions', [
                        'prompt_id' => Http::int('id'),
                        'seed'      => (string) $o['seed'],
                        'template'  => mb_substr($tpl, 0, 4000),
                        'expanded'  => $o['text'],
                        'negative'  => $negOut,
                        'target'    => Http::str('target', Settings::str('default_target')),
                        'deps_json' => Util::json($o['deps']),
                    ]);
                }
            }
            Http::ok([
                'results'  => $out,
                'negative' => $negOut,
                'slots'    => PromptEngine::slotNames($tpl),
                'wildcards' => PromptEngine::wildcardRefs($tpl),
            ]);

        case 'expand.grid':
            $engine = new PromptEngine();
            Http::ok($engine->combinatorial(
                (string) Http::raw('positive', ''),
                (int) Util::clamp((float) Http::int('limit', 200), 1, 2000)
            ));

        case 'expansions.list':
            Http::ok(DB::all(
                'SELECT * FROM expansions WHERE prompt_id = ? ORDER BY id DESC LIMIT 100',
                [Http::int('id')]
            ));

        // -------------------------------------------------------------------
        // AI operations
        // -------------------------------------------------------------------
        case 'ai.enhance':
            Http::requirePost();
            Http::ok(Conjurer::enhance(
                (string) Http::raw('positive', ''),
                (string) Http::raw('negative', ''),
                aiOpts(['intensity' => Http::int('intensity', 2), 'direction' => Http::str('direction')])
            ));

        case 'ai.conjure':
            Http::requirePost();
            Http::ok(Conjurer::conjure(aiOpts([
                'brief'    => Http::str('brief'),
                'category' => Http::str('category'),
                'wildness' => Http::int('wildness', 2),
                'seed'     => Http::str('seed') ?: null,
            ])));

        case 'ai.rate':
            Http::requirePost();
            $id = Http::int('id');
            $res = Conjurer::rate(
                (string) Http::raw('positive', ''),
                (string) Http::raw('negative', ''),
                aiOpts([])
            );
            if ($res['ok'] && $id > 0) {
                Repo::addRating(
                    $id,
                    'llm',
                    (float) $res['overall'],
                    (array) $res['dims'],
                    (string) ($res['data']['rationale'] ?? ''),
                    (float) ($res['data']['confidence'] ?? 0),
                    (string) $res['provider'],
                    (string) $res['model'],
                    (string) ($res['data']['self_check'] ?? '')
                );
                $res['prompt'] = Repo::find($id);
            }
            Http::ok($res);

        case 'ai.rate.batch':
            Http::requirePost();
            $limit = (int) Util::clamp((float) Http::int('limit', 5), 1, 40);
            $ids = array_values(array_filter(array_map('intval', Http::arr('ids'))));
            if ($ids !== []) {
                // An explicit selection is rated whether or not it already has
                // a score — the operator asked for these ones specifically.
                $ids = array_slice($ids, 0, $limit);
                $in = implode(',', array_fill(0, count($ids), '?'));
                $rows = DB::all(
                    "SELECT id, positive, negative, target FROM prompts WHERE id IN ({$in})",
                    $ids
                );
            } else {
                $rows = DB::all(
                    'SELECT id, positive, negative, target FROM prompts
                     WHERE llm_rating IS NULL AND user_rating IS NULL AND is_archived = 0
                     ORDER BY updated_at DESC LIMIT ?',
                    [$limit]
                );
            }
            $done = [];
            foreach ($rows as $r) {
                $res = Conjurer::rate((string) $r['positive'], (string) $r['negative'], ['target' => (string) $r['target'], 'prompt_id' => (int) $r['id']]);
                if ($res['ok']) {
                    Repo::addRating(
                        (int) $r['id'],
                        'llm',
                        (float) $res['overall'],
                        (array) $res['dims'],
                        (string) ($res['data']['rationale'] ?? ''),
                        (float) ($res['data']['confidence'] ?? 0),
                        (string) $res['provider'],
                        (string) $res['model'],
                        (string) ($res['data']['self_check'] ?? '')
                    );
                    $done[] = ['id' => (int) $r['id'], 'overall' => $res['overall']];
                } else {
                    $done[] = ['id' => (int) $r['id'], 'error' => $res['error']];
                }
            }
            $okCount = count(array_filter($done, static fn(array $d): bool => isset($d['overall'])));
            Http::ok(['rated' => $done, 'ok' => $okCount, 'attempted' => count($done), 'failed' => count($done) - $okCount, 'remaining' => (int) DB::val(
                'SELECT COUNT(*) FROM prompts WHERE llm_rating IS NULL AND user_rating IS NULL AND is_archived = 0',
                [],
                0
            )]);

        case 'ai.classify':
            Http::requirePost();
            $res = Conjurer::classify((string) Http::raw('positive', ''), (string) Http::raw('negative', ''), aiOpts([]));
            $id = Http::int('id');
            if ($res['ok'] && $id > 0 && Http::bool('apply', true)) {
                $d = $res['data'];
                Repo::update($id, array_filter([
                    'title'    => Http::bool('apply_title', true) ? (string) ($d['title'] ?? '') : '',
                    'category' => (string) ($d['category'] ?? ''),
                ], static fn($v): bool => $v !== ''));
                if (!empty($d['tags'])) {
                    Repo::setTags($id, (array) $d['tags'], 'llm');
                }
                $res['prompt'] = Repo::find($id);
            }
            Http::ok($res);

        case 'ai.variations':
            Http::requirePost();
            Http::ok(Conjurer::variations(
                (string) Http::raw('positive', ''),
                (string) Http::raw('negative', ''),
                aiOpts(['count' => Http::int('count', 4), 'axis' => Http::str('axis', 'mixed')])
            ));

        case 'ai.blend':
            Http::requirePost();
            Http::ok(Conjurer::blend(
                (string) Http::raw('a', ''),
                (string) Http::raw('b', ''),
                aiOpts(['bias' => Http::int('bias', 50)])
            ));

        case 'ai.retarget':
            Http::requirePost();
            Http::ok(Conjurer::retarget(
                (string) Http::raw('positive', ''),
                (string) Http::raw('negative', ''),
                Http::str('from', Settings::str('default_target')),
                Http::str('to', Settings::str('default_target')),
                aiOpts([])
            ));

        case 'ai.negatives':
            Http::requirePost();
            Http::ok(Conjurer::negatives((string) Http::raw('positive', ''), aiOpts([])));

        case 'ai.critique':
            Http::requirePost();
            Http::ok(Conjurer::critique(
                (string) Http::raw('positive', ''),
                (string) Http::raw('negative', ''),
                aiOpts([])
            ));

        // -------------------------------------------------------------------
        // Insights — scouting reports and the conversations on them
        // -------------------------------------------------------------------
        case 'ai.scout':
            Http::requirePost();
            $o = aiOpts([]);
            $target = (string) $o['target'];
            $res = Conjurer::scout($target, Http::str('question'), $o);
            if ($res['ok']) {
                // Filing it is the point: a report that is only printed once
                // has to be paid for again the next time anyone wants it.
                $report = Scout::save($target, Http::str('question'), $res);
                $res['report'] = $report;
                $res['report_id'] = $report['id'];
                $res['saved_to'] = $report['saved_to'];
            }
            Http::ok($res);

        case 'ai.scout.ask':
            Http::requirePost();
            $o = aiOpts(['web' => Http::raw('web') === null ? true : Http::bool('web')]);
            Http::ok(Scout::ask(Http::int('id'), (string) Http::raw('question', ''), $o));

        case 'insights.list':
            Http::ok(Scout::listReports([
                'target' => Http::str('target'),
                'q'      => Http::str('q'),
            ]));

        case 'insights.get':
            $r = Scout::get(Http::int('id'));
            $r === null ? Http::fail('No such report.', 404) : Http::ok($r);

        case 'insights.overview':
            Http::ok(Scout::overview());

        case 'insights.pin':
            Http::requirePost();
            Scout::pin(Http::int('id'), Http::bool('on', true));
            Http::ok(Scout::get(Http::int('id')));

        case 'insights.delete':
            Http::requirePost();
            Scout::delete(Http::int('id'));
            Http::ok(['deleted' => Http::int('id')]);

        case 'insights.markdown':
            $r = Scout::get(Http::int('id'));
            $r === null ? Http::fail('No such report.', 404) : Http::ok(['markdown' => Scout::markdown($r)]);

        case 'ai.spark':
            Http::ok(Conjurer::sparkDeck(Http::str('seed') ?: null));

        case 'ai.offline':
            Http::ok(Conjurer::offlineConjure(
                Http::str('target', Settings::str('default_target')),
                Http::str('seed') ?: null
            ));

        // -------------------------------------------------------------------
        // Taxonomy
        // -------------------------------------------------------------------
        case 'categories.list':
            Http::ok(DB::all('SELECT * FROM categories ORDER BY sort, name'));

        case 'categories.save':
            Http::requirePost();
            $slug = Util::slug(Http::str('slug') ?: Http::str('name'));
            if ($slug === '') {
                Http::fail('A category needs a name.');
            }
            DB::run(
                'INSERT INTO categories(slug,name,description,color,icon,sort) VALUES(?,?,?,?,?,?)
                 ON CONFLICT(slug) DO UPDATE SET name=excluded.name, description=excluded.description,
                   color=excluded.color, icon=excluded.icon, sort=excluded.sort',
                [$slug, Http::str('name', $slug), Http::str('description'), Http::str('color', '#7aa2f7'), Http::str('icon'), Http::int('sort', 100)]
            );
            Http::ok(DB::one('SELECT * FROM categories WHERE slug = ?', [$slug]));

        case 'categories.delete':
            Http::requirePost();
            DB::run('DELETE FROM categories WHERE id = ?', [Http::int('id')]);
            Http::ok(['deleted' => true]);

        case 'tags.list':
            Http::ok(DB::all('SELECT * FROM tags ORDER BY usage_count DESC, name LIMIT 500'));

        case 'tags.rename':
            Http::requirePost();
            $new = trim(mb_strtolower(Http::str('name')));
            if ($new === '') {
                Http::fail('A tag needs a name.');
            }
            DB::run('UPDATE tags SET name = ?, slug = ? WHERE id = ?', [$new, Util::slug($new), Http::int('id')]);
            Http::ok(['ok' => true]);

        case 'tags.delete':
            Http::requirePost();
            DB::run('DELETE FROM tags WHERE id = ?', [Http::int('id')]);
            Repo::refreshTagCounts();
            Http::ok(['deleted' => true]);

        // -------------------------------------------------------------------
        // Collections
        // -------------------------------------------------------------------
        case 'collections.list':
            Http::ok(DB::all(
                "SELECT c.*,
                        (SELECT COUNT(*) FROM collection_items ci WHERE ci.collection_id = c.id) n,
                        (SELECT ROUND(AVG(p.quality), 2) FROM collection_items ci
                           JOIN prompts p ON p.id = ci.prompt_id
                          WHERE ci.collection_id = c.id AND p.quality IS NOT NULL) avg_quality,
                        (SELECT MAX(ci.added_at) FROM collection_items ci WHERE ci.collection_id = c.id) last_added,
                        (SELECT GROUP_CONCAT(t, CHAR(10)) FROM (
                            SELECT COALESCE(NULLIF(p.title,''), SUBSTR(p.positive,1,60)) t
                              FROM collection_items ci JOIN prompts p ON p.id = ci.prompt_id
                             WHERE ci.collection_id = c.id
                             ORDER BY ci.added_at DESC LIMIT 3)) preview
                 FROM collections c ORDER BY c.name"
            ));

        case 'collections.save':
            Http::requirePost();
            $slug = Util::slug(Http::str('slug') ?: Http::str('name'));
            if ($slug === '') {
                Http::fail('A collection needs a name.');
            }
            DB::run(
                'INSERT INTO collections(slug,name,description,color) VALUES(?,?,?,?)
                 ON CONFLICT(slug) DO UPDATE SET name=excluded.name, description=excluded.description, color=excluded.color',
                [$slug, Http::str('name', $slug), Http::str('description'), Http::str('color', '#8b7cf6')]
            );
            Http::ok(DB::one('SELECT * FROM collections WHERE slug = ?', [$slug]));

        case 'collections.delete':
            Http::requirePost();
            DB::run('DELETE FROM collections WHERE id = ?', [Http::int('id')]);
            Http::ok(['deleted' => true]);

        case 'collections.assign':
            Http::requirePost();
            $cid = Http::int('collection_id');
            $ids = Http::arr('ids') ?: [Http::int('id')];
            $add = Http::bool('add', true);
            foreach ($ids as $pid) {
                if ($add) {
                    DB::run(
                        'INSERT INTO collection_items(collection_id, prompt_id) VALUES(?,?)
                         ON CONFLICT(collection_id, prompt_id) DO NOTHING',
                        [$cid, (int) $pid]
                    );
                } else {
                    DB::run('DELETE FROM collection_items WHERE collection_id = ? AND prompt_id = ?', [$cid, (int) $pid]);
                }
            }
            Http::ok(['ok' => true]);

        // -------------------------------------------------------------------
        // Wildcards & negative presets
        // -------------------------------------------------------------------
        case 'wildcards.list':
            Http::ok(DB::all('SELECT id,name,description,category,item_count,revision,updated_at FROM wildcards ORDER BY category, name'));

        case 'wildcards.get':
            $w = Http::int('id') > 0
                ? DB::one('SELECT * FROM wildcards WHERE id = ?', [Http::int('id')])
                : DB::one('SELECT * FROM wildcards WHERE name = ?', [Http::str('name')]);
            $w === null ? Http::fail('Wildcard not found.', 404) : Http::ok($w);

        case 'wildcards.save':
            Http::requirePost();
            $name = Util::slug(Http::str('name'));
            if ($name === '') {
                Http::fail('A wildcard needs a name.');
            }
            $body = (string) Http::raw('body', '');
            DB::run(
                "INSERT INTO wildcards(name,description,category,body,item_count) VALUES(?,?,?,?,?)
                 ON CONFLICT(name) DO UPDATE SET description=excluded.description, category=excluded.category,
                   body=excluded.body, item_count=excluded.item_count,
                   revision=wildcards.revision+1, updated_at=datetime('now')",
                [
                    $name, Http::str('description'), Http::str('category', 'general'), $body,
                    count(array_filter(array_map('trim', preg_split('/\R/u', $body) ?: []), static fn(string $s): bool => $s !== '' && !str_starts_with($s, '#'))),
                ]
            );
            PromptEngine::flushWildcardCache();
            Http::ok(DB::one('SELECT * FROM wildcards WHERE name = ?', [$name]));

        case 'wildcards.delete':
            Http::requirePost();
            DB::run('DELETE FROM wildcards WHERE id = ?', [Http::int('id')]);
            PromptEngine::flushWildcardCache();
            Http::ok(['deleted' => true]);

        case 'negatives.list':
            Http::ok(DB::all('SELECT * FROM negatives ORDER BY target, name'));

        case 'negatives.save':
            Http::requirePost();
            $slug = Util::slug(Http::str('slug') ?: Http::str('name'));
            if ($slug === '') {
                Http::fail('A negative preset needs a name.');
            }
            DB::run(
                'INSERT INTO negatives(slug,name,body,target,description,strength) VALUES(?,?,?,?,?,?)
                 ON CONFLICT(slug) DO UPDATE SET name=excluded.name, body=excluded.body, target=excluded.target,
                   description=excluded.description, strength=excluded.strength',
                [
                    $slug, Http::str('name', $slug), (string) Http::raw('body', ''),
                    Http::str('target', 'generic'), Http::str('description'), Http::str('strength', 'balanced'),
                ]
            );
            Http::ok(DB::one('SELECT * FROM negatives WHERE slug = ?', [$slug]));

        case 'negatives.delete':
            Http::requirePost();
            DB::run('DELETE FROM negatives WHERE id = ?', [Http::int('id')]);
            Http::ok(['deleted' => true]);

        // -------------------------------------------------------------------
        // Saved searches
        // -------------------------------------------------------------------
        case 'searches.list':
            Http::ok(array_map(static function (array $r): array {
                $r['query'] = json_decode((string) $r['query_json'], true) ?: [];
                unset($r['query_json']);
                return $r;
            }, DB::all('SELECT * FROM saved_searches ORDER BY name')));

        case 'searches.save':
            Http::requirePost();
            if (Http::str('name') === '') {
                Http::fail('A saved search needs a name.');
            }
            Http::ok(['id' => DB::insert('saved_searches', [
                'name' => Http::str('name'),
                'query_json' => Util::json(Http::obj('query')),
            ])]);

        case 'searches.delete':
            Http::requirePost();
            DB::run('DELETE FROM saved_searches WHERE id = ?', [Http::int('id')]);
            Http::ok(['deleted' => true]);

        // -------------------------------------------------------------------
        // Settings
        // -------------------------------------------------------------------
        case 'settings.get':
            Http::ok(['settings' => Settings::all(), 'defaults' => Settings::defaults()]);

        case 'settings.save':
            Http::requirePost();
            $in = Http::obj('settings');
            if (!$in) {
                Http::fail('No settings supplied.');
            }
            Settings::setMany($in);
            Http::ok(Settings::all());

        case 'settings.reset':
            Http::requirePost();
            Settings::reset();
            Http::ok(Settings::all());

        case 'models':
            Http::ok(['models' => LLM::provider(Http::str('provider', Settings::str('provider')))->models()]);

        // -------------------------------------------------------------------
        // Analytics, activity, run log
        // -------------------------------------------------------------------
        case 'stats':
            Http::ok(Repo::stats());

        case 'activity':
            Http::ok(DB::all('SELECT * FROM activity ORDER BY id DESC LIMIT ?', [(int) Util::clamp((float) Http::int('limit', 60), 1, 300)]));

        case 'runs.list':
            Http::ok(DB::all(
                "SELECT id, op, provider, model, prompt_id, ok, error, latency_ms, tokens_in, tokens_out,
                        tokens_cached, web_search, created_at, LENGTH(reasoning) AS reasoning_len
                 FROM llm_runs ORDER BY id DESC LIMIT ?",
                [(int) Util::clamp((float) Http::int('limit', 50), 1, 300)]
            ));

        case 'runs.get':
            $r = DB::one('SELECT * FROM llm_runs WHERE id = ?', [Http::int('id')]);
            $r === null ? Http::fail('Run not found.', 404) : Http::ok($r);

        // Everything the model has ever thought about one prompt, newest first.
        // This is what makes reasoning part of the stored record rather than a
        // thing that scrolls past once and is gone.
        case 'runs.for':
            Http::ok(DB::all(
                "SELECT id, op, provider, model, ok, error, latency_ms, tokens_in, tokens_out,
                        tokens_cached, web_search, reasoning, trace_json, created_at
                 FROM llm_runs
                 WHERE prompt_id = ? AND (reasoning <> '' OR trace_json NOT IN ('[]',''))
                 ORDER BY id DESC LIMIT ?",
                [Http::int('id'), (int) Util::clamp((float) Http::int('limit', 12), 1, 50)]
            ));

        // The live board: what the model is doing right now, for a trace nonce
        // the browser minted itself. Cheap, GET, and never touches the session
        // — a poll must not queue behind the call it is watching.
        case 'live':
            Http::releaseSession();
            $t = Live::read(Http::str('trace'));
            Http::ok($t ?? ['trace' => Http::str('trace'), 'pending' => true, 'done' => false, 'phase' => 'waiting']);

        // -------------------------------------------------------------------
        // Database browser
        // -------------------------------------------------------------------
        case 'db.tables':
            $tables = [];
            foreach (DB::all("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name") as $t) {
                $name = (string) $t['name'];
                $tables[] = [
                    'name'    => $name,
                    'rows'    => (int) DB::val('SELECT COUNT(*) FROM "' . $name . '"', [], 0),
                    'columns' => array_map(
                        static fn(array $c): array => ['name' => $c['name'], 'type' => $c['type'], 'pk' => (int) $c['pk'], 'notnull' => (int) $c['notnull']],
                        DB::all('PRAGMA table_info("' . $name . '")')
                    ),
                ];
            }
            Http::ok([
                'tables'  => $tables,
                'file'    => basename(PC_DB_FILE),
                'bytes'   => is_file(PC_DB_FILE) ? (int) filesize(PC_DB_FILE) : 0,
                'sqlite'  => DB::val('SELECT sqlite_version()'),
                'version' => Schema::VERSION,
            ]);

        case 'db.rows':
            $name = dbTableName(Http::str('table'));
            $cols = array_column(DB::all('PRAGMA table_info("' . $name . '")'), 'name');
            $per = (int) Util::clamp((float) Http::int('per_page', 50), 5, 500);
            $page = max(1, Http::int('page', 1));
            $order = Http::str('order');
            $dir = strtoupper(Http::str('dir', 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
            if ($order === '' || !in_array($order, $cols, true)) {
                $order = in_array('id', $cols, true) ? 'id' : $cols[0];
            }
            $where = '';
            $args = [];
            $filter = Http::str('filter');
            if ($filter !== '') {
                $parts = [];
                foreach ($cols as $c) {
                    $parts[] = 'CAST("' . $c . '" AS TEXT) LIKE :f';
                }
                $where = ' WHERE (' . implode(' OR ', $parts) . ')';
                $args[':f'] = '%' . $filter . '%';
            }
            $total = (int) DB::val('SELECT COUNT(*) FROM "' . $name . '"' . $where, $args, 0);
            Http::ok([
                'table'   => $name,
                'columns' => $cols,
                'rows'    => DB::all(
                    'SELECT * FROM "' . $name . '"' . $where . ' ORDER BY "' . $order . '" ' . $dir
                    . ' LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per),
                    $args
                ),
                'total'   => $total,
                'page'    => $page,
                'pages'   => (int) ceil($total / $per),
            ]);

        case 'db.query':
            // Read-only console: one statement, SELECT/PRAGMA/EXPLAIN only.
            $sql = trim((string) Http::raw('sql', ''));
            $sql = rtrim($sql, "; \t\n\r");
            if ($sql === '') {
                Http::fail('No SQL supplied.');
            }
            if (str_contains($sql, ';')) {
                Http::fail('Only one statement at a time.');
            }
            if (!preg_match('/^\s*(SELECT|WITH|PRAGMA|EXPLAIN)\b/i', $sql)) {
                Http::fail('Only SELECT, WITH, PRAGMA and EXPLAIN are allowed here.');
            }
            if (preg_match('/\b(INSERT|UPDATE|DELETE|DROP|ALTER|CREATE|ATTACH|DETACH|REPLACE|VACUUM)\b/i', $sql)) {
                Http::fail('That statement would modify the database.');
            }
            $t0 = microtime(true);
            $rows = DB::all($sql . ' LIMIT 500');
            Http::ok([
                'rows'    => $rows,
                'columns' => $rows ? array_keys($rows[0]) : [],
                'count'   => count($rows),
                'ms'      => round((microtime(true) - $t0) * 1000, 1),
            ]);

        case 'db.vacuum':
            Http::requirePost();
            $before = is_file(PC_DB_FILE) ? (int) filesize(PC_DB_FILE) : 0;
            DB::pdo()->exec('VACUUM');
            DB::pdo()->exec("INSERT INTO prompts_fts(prompts_fts) VALUES('rebuild')");
            clearstatcache(true, PC_DB_FILE);
            Http::ok(['before' => $before, 'after' => is_file(PC_DB_FILE) ? (int) filesize(PC_DB_FILE) : 0]);

        // -------------------------------------------------------------------
        // Import / export
        // -------------------------------------------------------------------
        case 'export':
            $ids = array_map('intval', Http::arr('ids'));
            $pkg = Repo::export($ids);
            if (Http::bool('download')) {
                Http::download($pkg, 'prompturgy-' . date('Ymd-His') . '.prompt.json');
            }
            Http::ok($pkg);

        case 'export.text':
            $rows = DB::all(
                'SELECT title, positive, negative, target FROM prompts WHERE is_archived = 0 ORDER BY id'
            );
            $out = [];
            foreach ($rows as $r) {
                $out[] = trim(($r['title'] !== '' ? "# {$r['title']} [{$r['target']}]\n" : '')
                    . $r['positive']
                    . ($r['negative'] !== '' ? "\nNegative prompt: {$r['negative']}" : ''));
            }
            Http::ok(['text' => implode("\n\n", $out), 'count' => count($rows)]);

        case 'import':
            Http::requirePost();
            $pkg = Http::obj('package');
            if (!$pkg && Http::str('json') !== '') {
                $pkg = json_decode(Http::str('json'), true) ?: [];
            }
            if (!$pkg) {
                Http::fail('No package supplied.');
            }
            Http::ok(Repo::import($pkg, Http::bool('skip_duplicates', true)));

        case 'lexicon':
            Http::ok([
                'banks'  => Lexicon::banks(),
                'chips'  => Lexicon::chips(),
                'staples' => Lexicon::negativeStaples(),
            ]);

        case 'targets':
            Http::ok(Targets::all());

        // -------------------------------------------------------------------
        // The system prompt
        // -------------------------------------------------------------------

        // Everything the system-prompt editor needs in one round trip: what is
        // shipped, what the operator has saved, what the prompt itself carries,
        // and what the model will actually be handed once they are resolved.
        case 'system.get':
            $target = Http::str('target', Settings::str('default_target'));
            $role   = Http::str('role', 'author') === 'critic' ? 'critic' : 'author';
            $own    = (string) Http::raw('system_prompt', '');
            if ($own === '' && Http::int('id') > 0) {
                $p = Repo::find(Http::int('id'));
                $own = (string) ($p['system_prompt'] ?? '');
            }
            Http::ok([
                'target'     => $target,
                'role'       => $role,
                'default'    => Conjurer::defaultSystem($target, $role),
                'template'   => Settings::str('system_template'),
                'own'        => $own,
                'effective'  => Conjurer::systemFor($target, $role, $own !== '' ? $own : null),
                'source'     => $own !== ''
                    ? 'prompt'
                    : (trim(Settings::str('system_template')) !== '' ? 'template' : 'default'),
                'tokens'     => Conjurer::systemTokens(),
            ]);

        // Live preview while typing, before anything is saved anywhere.
        case 'system.preview':
            Http::requirePost();
            $target = Http::str('target', Settings::str('default_target'));
            $role   = Http::str('role', 'author') === 'critic' ? 'critic' : 'author';
            $tpl    = trim((string) Http::raw('template', ''));
            Http::ok([
                'effective' => $tpl === ''
                    ? Conjurer::defaultSystem($target, $role)
                    : Conjurer::expandSystem($tpl, $target, $role),
            ]);

        // -------------------------------------------------------------------
        // Per-image-model profiles
        // -------------------------------------------------------------------
        case 'targets.get':
            $key = Http::str('key');
            if (!Targets::exists($key)) {
                Http::fail('Unknown target: ' . $key, 404);
            }
            Http::ok([
                'key'      => $key,
                'profile'  => Targets::get($key),
                'shipped'  => Targets::base()[$key],
                'editable' => Targets::EDITABLE,
                'edited'   => array_keys(Targets::overrides()[$key] ?? []),
            ]);

        case 'targets.save':
            Http::requirePost();
            $key = Http::str('key');
            if (!Targets::exists($key)) {
                Http::fail('Unknown target: ' . $key, 404);
            }
            $fields = Http::obj('profile');
            if (!$fields) {
                Http::fail('No profile supplied.');
            }
            Targets::saveOverrides($key, $fields);
            Http::ok(['key' => $key, 'profile' => Targets::get($key), 'edited' => array_keys(Targets::overrides()[$key] ?? [])]);

        case 'targets.reset':
            Http::requirePost();
            $key = Http::str('key');
            if (!Targets::exists($key)) {
                Http::fail('Unknown target: ' . $key, 404);
            }
            Targets::resetOverrides($key);
            Http::ok(['key' => $key, 'profile' => Targets::get($key), 'edited' => []]);
    }
}

/**
 * Merge the shared AI options every ai.* route accepts.
 *
 * @param array<string,mixed> $extra
 * @return array<string,mixed>
 */
function aiOpts(array $extra): array
{
    $o = [
        'target'     => Http::str('target', Settings::str('default_target')),
        'web_search' => Http::bool('web_search'),
    ];
    // A system prompt travelling with the request beats both the operator's
    // template and the shipped default — this is how a prompt's own system
    // prompt reaches the model.
    $sys = trim((string) Http::raw('system', ''));
    if ($sys !== '') {
        $o['system'] = $sys;
    }
    if (Http::str('provider') !== '') {
        $o['provider'] = Http::str('provider');
    }
    if (Http::int('id') > 0) {
        $o['prompt_id'] = Http::int('id');
    }
    // The browser generates a trace nonce before it asks, and polls ?r=live
    // with it while this request is still open. Without one nothing is
    // written and the call behaves exactly as it always did.
    $trace = Live::safe((string) Http::str('trace'));
    if ($trace !== '') {
        $o['trace'] = $trace;
    }

    // Every ai.* route builds its options through here, immediately before the
    // model call and after the CSRF check — the one right moment to stop
    // holding the session lock, or the live polls would queue behind us.
    Http::releaseSession();

    return array_merge($o, $extra);
}

/** Whitelist a table name against the live schema — never interpolate raw input. */
function dbTableName(string $name): string
{
    $ok = DB::val("SELECT name FROM sqlite_master WHERE type IN ('table','view') AND name = ?", [$name]);
    if ($ok === null) {
        Http::fail('Unknown table: ' . $name, 404);
    }
    return (string) $ok;
}
