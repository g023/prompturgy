<?php
/**
 * Prompturgy — repository layer for prompts, tags, versions and collections.
 *
 * @author  g023 (github.com/g023)
 * @license MIT
 */

declare(strict_types=1);

final class Repo
{
    // -----------------------------------------------------------------------
    // Prompts
    // -----------------------------------------------------------------------

    public static function contentHash(string $positive, string $negative, string $target): string
    {
        $norm = static fn(string $s): string => preg_replace('/\s+/u', ' ', mb_strtolower(trim($s))) ?? '';
        return substr(hash('sha256', $norm($positive) . "\x00" . $norm($negative) . "\x00" . $target), 0, 32);
    }

    /**
     * Create a prompt. Returns the row.
     *
     * @param array<string,mixed> $d
     * @return array<string,mixed>
     */
    public static function create(array $d): array
    {
        $positive = trim((string) ($d['positive'] ?? ''));
        $negative = trim((string) ($d['negative'] ?? ''));
        $target   = Targets::exists((string) ($d['target'] ?? '')) ? (string) $d['target'] : Settings::str('default_target');
        $kind     = (string) ($d['kind'] ?? 'prompt');
        if (!in_array($kind, ['prompt', 'template', 'snippet', 'style'], true)) {
            $kind = 'prompt';
        }

        $doctor = Doctor::analyse($positive, $negative, $target);

        $row = [
            'uid'          => Util::uid(),
            'title'        => mb_substr(trim((string) ($d['title'] ?? '')), 0, 200),
            'positive'     => $positive,
            'negative'     => $negative,
            'notes'        => (string) ($d['notes'] ?? ''),
            'system_prompt' => (string) ($d['system_prompt'] ?? ''),
            'kind'         => $kind,
            'target'       => $target,
            'category_id'  => self::categoryId($d['category'] ?? null),
            'origin'       => (string) ($d['origin'] ?? 'user'),
            'parent_id'    => isset($d['parent_id']) && $d['parent_id'] ? (int) $d['parent_id'] : null,
            'version'      => 1,
            'is_favorite'  => !empty($d['is_favorite']) ? 1 : 0,
            'is_archived'  => !empty($d['is_archived']) ? 1 : 0,
            'is_template'  => ($kind === 'template' || PromptEngine::isDynamic($positive)) ? 1 : 0,
            'user_rating'  => isset($d['user_rating']) && $d['user_rating'] !== '' ? (float) $d['user_rating'] : null,
            'doctor_score' => $doctor['score'],
            'token_est'    => Util::estimateTokens($positive),
            'content_hash' => self::contentHash($positive, $negative, $target),
            'params_json'  => Util::json(is_array($d['params'] ?? null) ? $d['params'] : []),
            'meta_json'    => Util::json(is_array($d['meta'] ?? null) ? $d['meta'] : []),
        ];

        return DB::tx(static function () use ($row, $d): array {
            $id = DB::insert('prompts', $row);

            $rootId = $row['parent_id']
                ? (int) (DB::val('SELECT COALESCE(root_id, id) FROM prompts WHERE id=?', [$row['parent_id']]) ?? $id)
                : $id;
            DB::run('UPDATE prompts SET root_id=? WHERE id=?', [$rootId, $id]);

            DB::insert('prompt_versions', [
                'prompt_id' => $id,
                'version'   => 1,
                'title'     => $row['title'],
                'positive'  => $row['positive'],
                'negative'  => $row['negative'],
                'note'      => 'created',
                'author'    => (string) ($d['origin'] ?? 'user'),
            ]);

            if (!empty($d['tags']) && is_array($d['tags'])) {
                self::setTags($id, $d['tags'], (string) ($d['tag_source'] ?? 'user'));
            }
            if (!empty($d['slots']) && is_array($d['slots'])) {
                self::setSlots($id, $d['slots']);
            }

            self::recalcQuality($id);
            self::activity('create', $id, $row['title'] !== '' ? $row['title'] : mb_substr($row['positive'], 0, 60));

            return self::find($id) ?? [];
        });
    }

    /**
     * Update a prompt, snapshotting the previous body into prompt_versions.
     *
     * @param array<string,mixed> $d
     * @return array<string,mixed>|null
     */
    public static function update(int $id, array $d): ?array
    {
        $cur = self::find($id);
        if ($cur === null) {
            return null;
        }

        $fields = [];
        $bodyChanged = false;

        foreach (['title', 'positive', 'negative', 'notes', 'system_prompt'] as $k) {
            if (array_key_exists($k, $d)) {
                $v = (string) $d[$k];
                if ($k === 'title') {
                    $v = mb_substr(trim($v), 0, 200);
                }
                $fields[$k] = $v;
                if (in_array($k, ['positive', 'negative', 'title'], true) && $v !== (string) $cur[$k]) {
                    $bodyChanged = true;
                }
            }
        }
        if (array_key_exists('target', $d) && Targets::exists((string) $d['target'])) {
            $fields['target'] = (string) $d['target'];
        }
        if (array_key_exists('kind', $d) && in_array($d['kind'], ['prompt', 'template', 'snippet', 'style'], true)) {
            $fields['kind'] = (string) $d['kind'];
        }
        if (array_key_exists('category', $d)) {
            $fields['category_id'] = self::categoryId($d['category']);
        }
        foreach (['is_favorite', 'is_archived'] as $k) {
            if (array_key_exists($k, $d)) {
                $fields[$k] = !empty($d[$k]) ? 1 : 0;
            }
        }
        if (array_key_exists('user_rating', $d)) {
            $fields['user_rating'] = ($d['user_rating'] === '' || $d['user_rating'] === null)
                ? null : Util::clamp((float) $d['user_rating'], 0, 10);
        }
        if (array_key_exists('params', $d) && is_array($d['params'])) {
            $fields['params_json'] = Util::json($d['params']);
        }
        if (array_key_exists('meta', $d) && is_array($d['meta'])) {
            $fields['meta_json'] = Util::json($d['meta']);
        }

        $positive = $fields['positive'] ?? (string) $cur['positive'];
        $negative = $fields['negative'] ?? (string) $cur['negative'];
        $target   = $fields['target'] ?? (string) $cur['target'];

        if ($bodyChanged || isset($fields['target'])) {
            $doctor = Doctor::analyse($positive, $negative, $target);
            $fields['doctor_score'] = $doctor['score'];
            $fields['token_est']    = Util::estimateTokens($positive);
            $fields['content_hash'] = self::contentHash($positive, $negative, $target);
            $fields['is_template']  = (($fields['kind'] ?? $cur['kind']) === 'template' || PromptEngine::isDynamic($positive)) ? 1 : 0;
        }

        DB::tx(static function () use ($id, $cur, $fields, $bodyChanged, $d): void {
            if ($bodyChanged) {
                DB::insert('prompt_versions', [
                    'prompt_id' => $id,
                    'version'   => (int) $cur['version'],
                    'title'     => (string) $cur['title'],
                    'positive'  => (string) $cur['positive'],
                    'negative'  => (string) $cur['negative'],
                    'note'      => (string) ($d['version_note'] ?? 'edited'),
                    'author'    => (string) ($d['author'] ?? 'user'),
                ]);
                $fields['version'] = (int) $cur['version'] + 1;
            }
            $fields['updated_at'] = Util::now();
            DB::update('prompts', $fields, 'id = :id', [':id' => $id]);

            if (array_key_exists('tags', $d) && is_array($d['tags'])) {
                self::setTags($id, $d['tags'], (string) ($d['tag_source'] ?? 'user'));
            }
            if (array_key_exists('slots', $d) && is_array($d['slots'])) {
                self::setSlots($id, $d['slots']);
            }
        });

        self::recalcQuality($id);
        self::activity('update', $id, (string) ($fields['title'] ?? $cur['title']));
        return self::find($id);
    }

    /** Fork: a new prompt whose parent is $id, preserving lineage. */
    public static function fork(int $id, array $overrides = []): ?array
    {
        $src = self::find($id);
        if ($src === null) {
            return null;
        }
        $data = array_merge([
            'title'     => ($src['title'] !== '' ? $src['title'] . ' (fork)' : ''),
            'positive'  => $src['positive'],
            'negative'  => $src['negative'],
            'notes'     => $src['notes'],
            'system_prompt' => (string) ($src['system_prompt'] ?? ''),
            'kind'      => $src['kind'],
            'target'    => $src['target'],
            'category'  => $src['category_slug'] ?? null,
            'parent_id' => $id,
            'origin'    => 'fork',
            'tags'      => array_column($src['tags'] ?? [], 'name'),
        ], $overrides);

        return self::create($data);
    }

    public static function delete(int $id): bool
    {
        $n = DB::run('DELETE FROM prompts WHERE id = ?', [$id])->rowCount();
        if ($n > 0) {
            self::activity('delete', null, 'Deleted prompt #' . $id);
        }
        return $n > 0;
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        $r = DB::one(
            'SELECT p.*, c.slug AS category_slug, c.name AS category_name, c.color AS category_color
             FROM prompts p LEFT JOIN categories c ON c.id = p.category_id
             WHERE p.id = ?',
            [$id]
        );
        return $r === null ? null : self::hydrate($r, true);
    }

    /** @return array<string,mixed>|null */
    public static function findByUid(string $uid): ?array
    {
        $id = DB::val('SELECT id FROM prompts WHERE uid = ?', [$uid]);
        return $id === null ? null : self::find((int) $id);
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    private static function hydrate(array $r, bool $deep = false): array
    {
        $r['id'] = (int) $r['id'];
        foreach (['is_favorite', 'is_archived', 'is_template', 'version', 'rating_count', 'use_count', 'token_est'] as $k) {
            $r[$k] = (int) ($r[$k] ?? 0);
        }
        foreach (['user_rating', 'llm_rating', 'doctor_score', 'quality'] as $k) {
            $r[$k] = $r[$k] === null ? null : (float) $r[$k];
        }
        $r['params'] = json_decode((string) ($r['params_json'] ?? '{}'), true) ?: [];
        $r['meta']   = json_decode((string) ($r['meta_json'] ?? '{}'), true) ?: [];
        unset($r['params_json'], $r['meta_json']);

        $r['tags'] = DB::all(
            'SELECT t.id, t.name, t.slug, t.kind, pt.source, pt.confidence
             FROM prompt_tags pt JOIN tags t ON t.id = pt.tag_id
             WHERE pt.prompt_id = ? ORDER BY t.name',
            [$r['id']]
        );

        if ($deep) {
            $r['slots'] = DB::all('SELECT * FROM template_slots WHERE prompt_id = ? ORDER BY sort, id', [$r['id']]);
            foreach ($r['slots'] as $i => $s) {
                $r['slots'][$i]['options'] = json_decode((string) $s['options_json'], true) ?: [];
            }
            $r['ratings'] = array_map(static function (array $x): array {
                $x['dims'] = json_decode((string) $x['dims_json'], true) ?: [];
                unset($x['dims_json']);
                return $x;
            }, DB::all('SELECT * FROM ratings WHERE prompt_id = ? ORDER BY created_at DESC LIMIT 12', [$r['id']]));
            $r['versions'] = DB::all(
                'SELECT id, version, title, note, author, created_at FROM prompt_versions
                 WHERE prompt_id = ? ORDER BY version DESC LIMIT 30',
                [$r['id']]
            );
            $r['collections'] = DB::all(
                'SELECT c.id, c.name, c.slug, c.color FROM collection_items ci
                 JOIN collections c ON c.id = ci.collection_id WHERE ci.prompt_id = ?',
                [$r['id']]
            );
            $r['lineage'] = self::lineage($r['id']);
            $r['doctor'] = Doctor::analyse((string) $r['positive'], (string) $r['negative'], (string) $r['target']);
        }
        return $r;
    }

    // -----------------------------------------------------------------------
    // Search
    // -----------------------------------------------------------------------

    /**
     * @param array<string,mixed> $q
     * @return array{items:array<int,array<string,mixed>>,total:int,page:int,pages:int,facets:array<string,mixed>}
     */
    public static function search(array $q): array
    {
        $where = [];
        $args = [];

        $text = trim((string) ($q['q'] ?? ''));
        $useFts = false;
        if ($text !== '' && DB::hasFts5()) {
            $ftsQuery = self::ftsQuery($text);
            if ($ftsQuery !== '') {
                $ids = [];
                try {
                    foreach (DB::all('SELECT rowid FROM prompts_fts WHERE prompts_fts MATCH ? LIMIT 5000', [$ftsQuery]) as $r) {
                        $ids[] = (int) $r['rowid'];
                    }
                    $useFts = true;
                } catch (Throwable) {
                    $useFts = false;
                }
                if ($useFts) {
                    if (!$ids) {
                        return ['items' => [], 'total' => 0, 'page' => 1, 'pages' => 0, 'facets' => self::facets()];
                    }
                    $where[] = 'p.id IN (' . implode(',', array_map('intval', $ids)) . ')';
                }
            }
        }
        if ($text !== '' && !$useFts) {
            $where[] = '(p.title LIKE :like OR p.positive LIKE :like OR p.negative LIKE :like OR p.notes LIKE :like)';
            $args[':like'] = '%' . $text . '%';
        }

        if (!empty($q['target'])) {
            $where[] = 'p.target = :target';
            $args[':target'] = (string) $q['target'];
        }
        if (!empty($q['kind'])) {
            $where[] = 'p.kind = :kind';
            $args[':kind'] = (string) $q['kind'];
        }
        if (!empty($q['category'])) {
            $where[] = 'c.slug = :cat';
            $args[':cat'] = (string) $q['category'];
        }
        if (!empty($q['origin'])) {
            $where[] = 'p.origin = :origin';
            $args[':origin'] = (string) $q['origin'];
        }
        if (!empty($q['collection'])) {
            $where[] = 'p.id IN (SELECT ci.prompt_id FROM collection_items ci JOIN collections cc ON cc.id=ci.collection_id WHERE cc.slug = :coll)';
            $args[':coll'] = (string) $q['collection'];
        }
        if (!empty($q['tags']) && is_array($q['tags'])) {
            $slugs = array_values(array_filter(array_map([Util::class, 'slug'], $q['tags'])));
            if ($slugs) {
                $ph = [];
                foreach ($slugs as $i => $s) {
                    $ph[] = ':tg' . $i;
                    $args[':tg' . $i] = $s;
                }
                $mode = ($q['tag_mode'] ?? 'any') === 'all' ? count($slugs) : 1;
                $where[] = 'p.id IN (SELECT pt.prompt_id FROM prompt_tags pt JOIN tags t ON t.id=pt.tag_id
                            WHERE t.slug IN (' . implode(',', $ph) . ')
                            GROUP BY pt.prompt_id HAVING COUNT(DISTINCT t.slug) >= ' . (int) $mode . ')';
            }
        }
        if (!empty($q['favorite'])) {
            $where[] = 'p.is_favorite = 1';
        }
        if (isset($q['archived']) && $q['archived'] !== '') {
            $where[] = 'p.is_archived = ' . (!empty($q['archived']) ? 1 : 0);
        } else {
            $where[] = 'p.is_archived = 0';
        }
        if (!empty($q['unrated'])) {
            $where[] = 'p.user_rating IS NULL AND p.llm_rating IS NULL';
        }
        if (isset($q['min_quality']) && $q['min_quality'] !== '') {
            $where[] = 'COALESCE(p.quality, 0) >= :minq';
            $args[':minq'] = (float) $q['min_quality'];
        }
        if (!empty($q['has_negative'])) {
            $where[] = "TRIM(p.negative) <> ''";
        }
        if (!empty($q['dynamic'])) {
            $where[] = 'p.is_template = 1';
        }

        $sql = 'FROM prompts p LEFT JOIN categories c ON c.id = p.category_id';
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        $total = (int) DB::val('SELECT COUNT(*) ' . $sql, $args, 0);

        $sortMap = [
            'updated' => 'p.updated_at DESC',
            'created' => 'p.created_at DESC',
            'quality' => 'COALESCE(p.quality, p.doctor_score, 0) DESC, p.updated_at DESC',
            'rating'  => 'COALESCE(p.user_rating, p.llm_rating, 0) DESC, p.updated_at DESC',
            'doctor'  => 'COALESCE(p.doctor_score,0) DESC',
            'title'   => "CASE WHEN p.title = '' THEN 1 ELSE 0 END, p.title COLLATE NOCASE ASC",
            'tokens'  => 'p.token_est DESC',
            'random'  => 'RANDOM()',
        ];
        $order = $sortMap[(string) ($q['sort'] ?? 'updated')] ?? $sortMap['updated'];

        $per = (int) Util::clamp((float) ($q['per_page'] ?? Settings::int('page_size')), 5, 200);
        $page = max(1, (int) ($q['page'] ?? 1));
        $pages = (int) ceil($total / $per);
        $offset = ($page - 1) * $per;

        $rows = DB::all(
            'SELECT p.*, c.slug AS category_slug, c.name AS category_name, c.color AS category_color '
            . $sql . ' ORDER BY ' . $order . ' LIMIT ' . $per . ' OFFSET ' . $offset,
            $args
        );

        $items = array_map(static fn(array $r): array => self::hydrate($r), $rows);

        return [
            'items'  => $items,
            'total'  => $total,
            'page'   => $page,
            'pages'  => $pages,
            'facets' => self::facets(),
        ];
    }

    /** Turn a user query into a safe FTS5 MATCH expression. */
    private static function ftsQuery(string $s): string
    {
        // Respect explicit phrase quoting; otherwise AND the terms with prefix match.
        if (preg_match('/^".+"$/', trim($s))) {
            return trim($s);
        }
        $terms = preg_split('/\s+/u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];
        foreach ($terms as $t) {
            $t = preg_replace('/[^\p{L}\p{N}_]/u', '', $t) ?? '';
            if (mb_strlen($t) >= 2) {
                $out[] = '"' . $t . '"*';
            }
        }
        return implode(' AND ', $out);
    }

    /** @return array<string,mixed> */
    public static function facets(): array
    {
        return [
            'categories' => DB::all(
                'SELECT c.slug, c.name, c.color, COUNT(p.id) AS n
                 FROM categories c LEFT JOIN prompts p ON p.category_id = c.id AND p.is_archived = 0
                 GROUP BY c.id ORDER BY c.sort, c.name'
            ),
            'targets' => DB::all(
                'SELECT target AS slug, COUNT(*) AS n FROM prompts WHERE is_archived = 0 GROUP BY target ORDER BY n DESC'
            ),
            'tags' => DB::all(
                'SELECT t.slug, t.name, t.kind, COUNT(pt.prompt_id) AS n
                 FROM tags t JOIN prompt_tags pt ON pt.tag_id = t.id
                 GROUP BY t.id ORDER BY n DESC, t.name LIMIT 120'
            ),
            'collections' => DB::all(
                'SELECT c.slug, c.name, c.color, COUNT(ci.prompt_id) AS n
                 FROM collections c LEFT JOIN collection_items ci ON ci.collection_id = c.id
                 GROUP BY c.id ORDER BY c.name'
            ),
        ];
    }

    // -----------------------------------------------------------------------
    // Tags & categories
    // -----------------------------------------------------------------------

    public static function categoryId(mixed $slugOrName): ?int
    {
        if ($slugOrName === null || $slugOrName === '' || $slugOrName === 0) {
            return null;
        }
        if (is_numeric($slugOrName)) {
            $id = (int) $slugOrName;
            return DB::val('SELECT id FROM categories WHERE id = ?', [$id]) ? $id : null;
        }
        $slug = Util::slug((string) $slugOrName);
        $id = DB::val('SELECT id FROM categories WHERE slug = ?', [$slug]);
        if ($id !== null) {
            return (int) $id;
        }
        return DB::insert('categories', [
            'slug' => $slug,
            'name' => ucwords(str_replace('-', ' ', $slug)),
            'sort' => 500,
        ]);
    }

    public static function tagId(string $name, string $kind = 'topic'): int
    {
        $name = trim(mb_strtolower($name));
        $slug = Util::slug($name);
        $id = DB::val('SELECT id FROM tags WHERE slug = ?', [$slug]);
        if ($id !== null) {
            return (int) $id;
        }
        return DB::insert('tags', ['slug' => $slug, 'name' => $name, 'kind' => $kind]);
    }

    /** @param array<int,string|array<string,mixed>> $tags */
    public static function setTags(int $promptId, array $tags, string $source = 'user'): void
    {
        DB::run('DELETE FROM prompt_tags WHERE prompt_id = ? AND source = ?', [$promptId, $source]);
        $seen = [];
        foreach ($tags as $t) {
            $name = is_array($t) ? (string) ($t['name'] ?? '') : (string) $t;
            $conf = is_array($t) ? (float) ($t['confidence'] ?? 1.0) : 1.0;
            $name = trim($name);
            if ($name === '' || mb_strlen($name) > 48) {
                continue;
            }
            $id = self::tagId($name);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            DB::run(
                'INSERT INTO prompt_tags(prompt_id, tag_id, source, confidence) VALUES(?,?,?,?)
                 ON CONFLICT(prompt_id, tag_id) DO UPDATE SET source=excluded.source, confidence=excluded.confidence',
                [$promptId, $id, $source, $conf]
            );
        }
        self::refreshTagCounts();
    }

    public static function refreshTagCounts(): void
    {
        DB::run('UPDATE tags SET usage_count = (SELECT COUNT(*) FROM prompt_tags WHERE tag_id = tags.id)');
    }

    /** @param array<int,array<string,mixed>> $slots */
    public static function setSlots(int $promptId, array $slots): void
    {
        DB::run('DELETE FROM template_slots WHERE prompt_id = ?', [$promptId]);
        $i = 0;
        foreach ($slots as $s) {
            $name = trim((string) ($s['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            DB::insert('template_slots', [
                'prompt_id'     => $promptId,
                'name'          => $name,
                'label'         => (string) ($s['label'] ?? ucwords(str_replace('_', ' ', $name))),
                'description'   => (string) ($s['description'] ?? ''),
                'default_value' => (string) ($s['default_value'] ?? ''),
                'options_json'  => Util::json(is_array($s['options'] ?? null) ? $s['options'] : []),
                'sort'          => $i++,
            ]);
        }
    }

    // -----------------------------------------------------------------------
    // Ratings
    // -----------------------------------------------------------------------

    /**
     * @param array<string,float> $dims
     */
    public static function addRating(
        int $promptId,
        string $source,
        float $overall,
        array $dims = [],
        string $rationale = '',
        float $confidence = 1.0,
        string $provider = '',
        string $model = '',
        string $selfCheck = ''
    ): int {
        $id = DB::insert('ratings', [
            'prompt_id'  => $promptId,
            'source'     => $source,
            'provider'   => $provider,
            'model'      => $model,
            'overall'    => Util::clamp($overall, 0, 10),
            'dims_json'  => Util::json($dims),
            'rationale'  => $rationale,
            'confidence' => Util::clamp($confidence, 0, 1),
            'self_check' => $selfCheck,
        ]);

        if ($source === 'user') {
            DB::run('UPDATE prompts SET user_rating = ? WHERE id = ?', [Util::clamp($overall, 0, 10), $promptId]);
        } elseif ($source === 'llm') {
            DB::run('UPDATE prompts SET llm_rating = ? WHERE id = ?', [Util::clamp($overall, 0, 10), $promptId]);
        }
        DB::run('UPDATE prompts SET rating_count = (SELECT COUNT(*) FROM ratings WHERE prompt_id = ?) WHERE id = ?', [$promptId, $promptId]);
        self::recalcQuality($promptId);
        return $id;
    }

    /**
     * Blend user rating, LLM rating and the Doctor into one quality number.
     * A human rating always dominates — the model is a stand-in, not a judge.
     */
    public static function recalcQuality(int $promptId): float
    {
        $r = DB::one('SELECT user_rating, llm_rating, doctor_score FROM prompts WHERE id = ?', [$promptId]);
        if ($r === null) {
            return 0.0;
        }
        $u = $r['user_rating'] !== null ? (float) $r['user_rating'] : null;
        $l = $r['llm_rating'] !== null ? (float) $r['llm_rating'] : null;
        $d = $r['doctor_score'] !== null ? (float) $r['doctor_score'] : null;

        if ($u !== null) {
            $q = $l !== null ? $u * 0.75 + $l * 0.15 + ($d ?? $l) * 0.10
                             : ($d !== null ? $u * 0.85 + $d * 0.15 : $u);
        } elseif ($l !== null) {
            $q = $d !== null ? $l * 0.7 + $d * 0.3 : $l;
        } else {
            $q = $d ?? 0.0;
        }

        $q = round(Util::clamp($q, 0, 10), 2);
        DB::run('UPDATE prompts SET quality = ? WHERE id = ?', [$q, $promptId]);
        return $q;
    }

    // -----------------------------------------------------------------------
    // Lineage
    // -----------------------------------------------------------------------

    /** @return array{ancestors:array<int,array<string,mixed>>,children:array<int,array<string,mixed>>,root:int} */
    public static function lineage(int $id): array
    {
        $ancestors = [];
        $cur = $id;
        $guard = 0;
        while ($guard++ < 25) {
            $r = DB::one('SELECT parent_id FROM prompts WHERE id = ?', [$cur]);
            $pid = $r['parent_id'] ?? null;
            if ($pid === null) {
                break;
            }
            $a = DB::one('SELECT id, uid, title, version, quality, target FROM prompts WHERE id = ?', [(int) $pid]);
            if ($a === null) {
                break;
            }
            array_unshift($ancestors, $a);
            $cur = (int) $pid;
        }
        $children = DB::all(
            'SELECT id, uid, title, version, quality, target, origin FROM prompts WHERE parent_id = ? ORDER BY created_at',
            [$id]
        );
        $root = (int) (DB::val('SELECT COALESCE(root_id, id) FROM prompts WHERE id = ?', [$id]) ?? $id);
        return ['ancestors' => $ancestors, 'children' => $children, 'root' => $root];
    }

    /** Whole family tree for the lineage view. @return array<int,array<string,mixed>> */
    public static function family(int $rootId): array
    {
        return DB::all(
            'SELECT id, uid, title, parent_id, version, quality, target, origin, created_at,
                    substr(positive, 1, 120) AS excerpt
             FROM prompts WHERE COALESCE(root_id, id) = ? ORDER BY created_at',
            [$rootId]
        );
    }

    // -----------------------------------------------------------------------
    // Duplicates
    // -----------------------------------------------------------------------

    /** @return array<int,array<string,mixed>> */
    public static function duplicates(): array
    {
        return DB::all(
            "SELECT content_hash, COUNT(*) AS n, GROUP_CONCAT(id) AS ids,
                    MIN(COALESCE(NULLIF(title,''), substr(positive,1,60))) AS sample
             FROM prompts WHERE content_hash <> '' GROUP BY content_hash HAVING n > 1 ORDER BY n DESC LIMIT 100"
        );
    }

    /** Near-duplicate detection using token-set Jaccard similarity. */
    public static function similar(int $id, float $threshold = 0.55, int $limit = 8): array
    {
        $src = self::find($id);
        if ($src === null) {
            return [];
        }
        $a = self::tokenSet((string) $src['positive']);
        if (!$a) {
            return [];
        }
        $out = [];
        foreach (DB::all('SELECT id, uid, title, positive, quality, target FROM prompts WHERE id <> ? AND is_archived = 0 LIMIT 4000', [$id]) as $r) {
            $b = self::tokenSet((string) $r['positive']);
            if (!$b) {
                continue;
            }
            $inter = count(array_intersect_key($a, $b));
            if ($inter === 0) {
                continue;
            }
            $union = count($a + $b);
            $j = $union > 0 ? $inter / $union : 0.0;
            if ($j >= $threshold) {
                $r['similarity'] = round($j, 3);
                $out[] = $r;
            }
        }
        usort($out, static fn(array $x, array $y): int => $y['similarity'] <=> $x['similarity']);
        return array_slice($out, 0, $limit);
    }

    /** @return array<string,bool> */
    private static function tokenSet(string $s): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($s), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $stop = ['a' => 1, 'an' => 1, 'the' => 1, 'of' => 1, 'in' => 1, 'on' => 1, 'with' => 1, 'and' => 1, 'to' => 1, 'at' => 1, 'is' => 1];
        $out = [];
        foreach ($words as $w) {
            if (mb_strlen($w) > 2 && !isset($stop[$w])) {
                $out[$w] = true;
            }
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Stats & activity
    // -----------------------------------------------------------------------

    /** @return array<string,mixed> */
    public static function stats(): array
    {
        $s = [];
        $s['prompts']    = (int) DB::val('SELECT COUNT(*) FROM prompts', [], 0);
        $s['active']     = (int) DB::val('SELECT COUNT(*) FROM prompts WHERE is_archived = 0', [], 0);
        $s['templates']  = (int) DB::val('SELECT COUNT(*) FROM prompts WHERE is_template = 1', [], 0);
        $s['favorites']  = (int) DB::val('SELECT COUNT(*) FROM prompts WHERE is_favorite = 1', [], 0);
        $s['rated_user'] = (int) DB::val('SELECT COUNT(*) FROM prompts WHERE user_rating IS NOT NULL', [], 0);
        $s['rated_llm']  = (int) DB::val('SELECT COUNT(*) FROM prompts WHERE llm_rating IS NOT NULL', [], 0);
        $s['unrated']    = (int) DB::val('SELECT COUNT(*) FROM prompts WHERE user_rating IS NULL AND llm_rating IS NULL AND is_archived = 0', [], 0);
        $s['tags']       = (int) DB::val('SELECT COUNT(*) FROM tags', [], 0);
        $s['wildcards']  = (int) DB::val('SELECT COUNT(*) FROM wildcards', [], 0);
        $s['collections'] = (int) DB::val('SELECT COUNT(*) FROM collections', [], 0);
        $s['negatives']  = (int) DB::val('SELECT COUNT(*) FROM negatives', [], 0);
        $s['runs']       = (int) DB::val('SELECT COUNT(*) FROM llm_runs', [], 0);
        $s['insights']   = (int) DB::val('SELECT COUNT(*) FROM scout_reports', [], 0);
        $s['avg_quality'] = round((float) DB::val('SELECT AVG(quality) FROM prompts WHERE quality IS NOT NULL', [], 0), 2);
        $s['avg_doctor'] = round((float) DB::val('SELECT AVG(doctor_score) FROM prompts WHERE doctor_score IS NOT NULL', [], 0), 2);
        $s['avg_tokens'] = round((float) DB::val('SELECT AVG(token_est) FROM prompts', [], 0), 1);
        $s['db_bytes']   = is_file(PC_DB_FILE) ? (int) filesize(PC_DB_FILE) : 0;

        $s['by_target']  = DB::all('SELECT target, COUNT(*) n, ROUND(AVG(COALESCE(quality,0)),2) q FROM prompts GROUP BY target ORDER BY n DESC');
        $s['by_category'] = DB::all(
            'SELECT COALESCE(c.name, \'Uncategorised\') AS name, COALESCE(c.color, \'#8891a8\') AS color, COUNT(p.id) n
             FROM prompts p LEFT JOIN categories c ON c.id = p.category_id GROUP BY c.id ORDER BY n DESC'
        );
        $s['by_origin']  = DB::all('SELECT origin, COUNT(*) n FROM prompts GROUP BY origin ORDER BY n DESC');
        $s['quality_hist'] = DB::all(
            'SELECT CAST(COALESCE(quality,0) AS INTEGER) AS bucket, COUNT(*) n FROM prompts GROUP BY bucket ORDER BY bucket'
        );
        $s['recent_runs'] = DB::all(
            'SELECT op, provider, model, ok, latency_ms, tokens_in, tokens_out, created_at
             FROM llm_runs ORDER BY id DESC LIMIT 12'
        );
        $s['run_summary'] = DB::all(
            'SELECT op, COUNT(*) n, SUM(ok) ok, ROUND(AVG(latency_ms)) avg_ms, SUM(tokens_out) out_tokens
             FROM llm_runs GROUP BY op ORDER BY n DESC'
        );
        $s['timeline'] = DB::all(
            "SELECT date(created_at) d, COUNT(*) n FROM prompts
             WHERE created_at >= date('now','-30 day') GROUP BY d ORDER BY d"
        );
        $s['top'] = DB::all(
            'SELECT id, uid, title, quality, target, substr(positive,1,90) excerpt FROM prompts
             WHERE is_archived = 0 ORDER BY COALESCE(quality,0) DESC, updated_at DESC LIMIT 8'
        );
        return $s;
    }

    public static function activity(string $kind, ?int $promptId, string $summary, array $data = []): void
    {
        try {
            DB::insert('activity', [
                'kind' => $kind,
                'prompt_id' => $promptId,
                'summary' => mb_substr($summary, 0, 240),
                'data_json' => Util::json($data),
            ]);
        } catch (Throwable) {
            // activity logging must never break a write
        }
    }

    // -----------------------------------------------------------------------
    // Export / import — a portable ".prompt package"
    // -----------------------------------------------------------------------

    /** @param array<int,int> $ids @return array<string,mixed> */
    public static function export(array $ids = []): array
    {
        $where = '';
        $args = [];
        if ($ids) {
            $where = ' WHERE p.id IN (' . implode(',', array_map('intval', $ids)) . ')';
        }
        $rows = DB::all('SELECT p.*, c.slug category_slug FROM prompts p LEFT JOIN categories c ON c.id=p.category_id' . $where, $args);

        $items = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $items[] = [
                'uid'      => $r['uid'],
                'title'    => $r['title'],
                'positive' => $r['positive'],
                'negative' => $r['negative'],
                'notes'    => $r['notes'],
                'system_prompt' => (string) ($r['system_prompt'] ?? ''),
                'kind'     => $r['kind'],
                'target'   => $r['target'],
                'category' => $r['category_slug'],
                'origin'   => $r['origin'],
                'version'  => (int) $r['version'],
                'quality'  => $r['quality'],
                'user_rating' => $r['user_rating'],
                'llm_rating'  => $r['llm_rating'],
                'params'   => json_decode((string) $r['params_json'], true) ?: [],
                'tags'     => array_column(DB::all(
                    'SELECT t.name FROM prompt_tags pt JOIN tags t ON t.id=pt.tag_id WHERE pt.prompt_id=?',
                    [$id]
                ), 'name'),
                'slots'    => DB::all('SELECT name,label,description,default_value,options_json FROM template_slots WHERE prompt_id=? ORDER BY sort', [$id]),
                'created_at' => $r['created_at'],
            ];
        }

        // Ship the wildcard dependencies so the package is self-contained.
        $wild = [];
        foreach (DB::all('SELECT name, description, category, body, revision FROM wildcards') as $w) {
            $wild[] = $w;
        }

        return [
            'format'     => 'prompturgy.package',
            'spec'       => 1,
            'app'        => PC_APP_NAME,
            'version'    => PC_VERSION,
            'exported_at' => Util::now(),
            'counts'     => ['prompts' => count($items), 'wildcards' => count($wild)],
            'prompts'    => $items,
            'wildcards'  => $wild,
            'negatives'  => DB::all('SELECT slug,name,body,target,description,strength FROM negatives'),
            'categories' => DB::all('SELECT slug,name,description,color,sort FROM categories'),
            'license'    => 'MIT',
        ];
    }

    /**
     * @param array<string,mixed> $pkg
     * @return array{imported:int,skipped:int,wildcards:int,errors:array<int,string>}
     */
    public static function import(array $pkg, bool $skipDuplicates = true): array
    {
        $imported = 0;
        $skipped = 0;
        $wc = 0;
        $errors = [];

        DB::tx(static function () use ($pkg, $skipDuplicates, &$imported, &$skipped, &$wc, &$errors): void {
            foreach ($pkg['categories'] ?? [] as $c) {
                if (empty($c['slug'])) {
                    continue;
                }
                DB::run(
                    'INSERT INTO categories(slug,name,description,color,sort) VALUES(?,?,?,?,?)
                     ON CONFLICT(slug) DO NOTHING',
                    [
                        (string) $c['slug'], (string) ($c['name'] ?? $c['slug']),
                        (string) ($c['description'] ?? ''), (string) ($c['color'] ?? '#7aa2f7'),
                        (int) ($c['sort'] ?? 100),
                    ]
                );
            }

            foreach ($pkg['wildcards'] ?? [] as $w) {
                if (empty($w['name'])) {
                    continue;
                }
                $body = (string) ($w['body'] ?? '');
                DB::run(
                    "INSERT INTO wildcards(name,description,category,body,item_count,revision)
                     VALUES(?,?,?,?,?,1)
                     ON CONFLICT(name) DO UPDATE SET body=excluded.body,
                       item_count=excluded.item_count, revision=wildcards.revision+1,
                       updated_at=datetime('now')",
                    [
                        (string) $w['name'], (string) ($w['description'] ?? ''),
                        (string) ($w['category'] ?? 'general'), $body,
                        count(array_filter(preg_split('/\R/u', $body) ?: [])),
                    ]
                );
                $wc++;
            }
            PromptEngine::flushWildcardCache();

            foreach ($pkg['negatives'] ?? [] as $n) {
                if (empty($n['slug'])) {
                    continue;
                }
                DB::run(
                    'INSERT INTO negatives(slug,name,body,target,description,strength) VALUES(?,?,?,?,?,?)
                     ON CONFLICT(slug) DO UPDATE SET body=excluded.body',
                    [
                        (string) $n['slug'], (string) ($n['name'] ?? $n['slug']), (string) ($n['body'] ?? ''),
                        (string) ($n['target'] ?? 'generic'), (string) ($n['description'] ?? ''),
                        (string) ($n['strength'] ?? 'balanced'),
                    ]
                );
            }

            foreach ($pkg['prompts'] ?? [] as $p) {
                try {
                    $pos = (string) ($p['positive'] ?? '');
                    if (trim($pos) === '') {
                        $skipped++;
                        continue;
                    }
                    $hash = self::contentHash($pos, (string) ($p['negative'] ?? ''), (string) ($p['target'] ?? 'generic'));
                    if ($skipDuplicates && DB::val('SELECT id FROM prompts WHERE content_hash = ?', [$hash]) !== null) {
                        $skipped++;
                        continue;
                    }
                    self::create([
                        'title'    => (string) ($p['title'] ?? ''),
                        'positive' => $pos,
                        'negative' => (string) ($p['negative'] ?? ''),
                        'notes'    => (string) ($p['notes'] ?? ''),
                        'system_prompt' => (string) ($p['system_prompt'] ?? ''),
                        'kind'     => (string) ($p['kind'] ?? 'prompt'),
                        'target'   => (string) ($p['target'] ?? 'generic'),
                        'category' => $p['category'] ?? null,
                        'origin'   => (string) ($p['origin'] ?? 'import'),
                        'tags'     => is_array($p['tags'] ?? null) ? $p['tags'] : [],
                        'user_rating' => $p['user_rating'] ?? null,
                        'params'   => is_array($p['params'] ?? null) ? $p['params'] : [],
                        'slots'    => array_map(static function (array $s): array {
                            $s['options'] = json_decode((string) ($s['options_json'] ?? '[]'), true) ?: [];
                            return $s;
                        }, is_array($p['slots'] ?? null) ? $p['slots'] : []),
                    ]);
                    $imported++;
                } catch (Throwable $e) {
                    $errors[] = mb_substr($e->getMessage(), 0, 160);
                    $skipped++;
                }
            }
        });

        return ['imported' => $imported, 'skipped' => $skipped, 'wildcards' => $wc, 'errors' => array_slice($errors, 0, 10)];
    }
}
