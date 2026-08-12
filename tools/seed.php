<?php
/**
 * Prompturgy — database initialiser and seeder.
 *
 *   php tools/seed.php            # create the DB and load the seed library
 *   php tools/seed.php --reset    # delete the DB first, then load
 *   php tools/seed.php --stats    # just report what is in there
 *
 * The seed library under ./seeds is hand-authored, not machine-generated: it is
 * the reference set the Doctor and the rating rubric were tuned against.
 *
 * @author  g023 (github.com/g023)
 * @license MIT
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script is CLI-only.\n");
}

$args = array_slice($argv, 1);
$reset = in_array('--reset', $args, true);
$statsOnly = in_array('--stats', $args, true);

if ($reset) {
    foreach (glob(dirname(__DIR__) . '/data/prompturgy.sqlite*') ?: [] as $f) {
        @unlink($f);
        echo "removed " . basename($f) . "\n";
    }
}

require_once dirname(__DIR__) . '/lib/bootstrap.php';

if ($statsOnly) {
    foreach (Repo::stats() as $k => $v) {
        if (!is_array($v)) {
            printf("%-14s %s\n", $k, (string) $v);
        }
    }
    exit(0);
}

$seeds = PC_SEEDS;
$t0 = microtime(true);

// ---------------------------------------------------------------------------
// Categories
// ---------------------------------------------------------------------------
$cats = loadJson($seeds . '/categories.json');
foreach ($cats as $c) {
    DB::run(
        'INSERT INTO categories(slug,name,description,color,icon,sort) VALUES(?,?,?,?,?,?)
         ON CONFLICT(slug) DO UPDATE SET name=excluded.name, description=excluded.description,
           color=excluded.color, icon=excluded.icon, sort=excluded.sort',
        [
            (string) $c['slug'], (string) $c['name'], (string) ($c['description'] ?? ''),
            (string) ($c['color'] ?? '#7aa2f7'), (string) ($c['icon'] ?? ''), (int) ($c['sort'] ?? 100),
        ]
    );
}
echo count($cats) . " categories\n";

// ---------------------------------------------------------------------------
// Wildcards — one file per wildcard, filename is the __name__
// ---------------------------------------------------------------------------
$n = 0;
foreach (glob($seeds . '/wildcards/*.txt') ?: [] as $file) {
    $name = Util::slug(pathinfo($file, PATHINFO_FILENAME));
    $body = (string) file_get_contents($file);
    $lines = array_filter(
        array_map('trim', preg_split('/\R/u', $body) ?: []),
        static fn(string $s): bool => $s !== '' && !str_starts_with($s, '#')
    );
    $desc = '';
    foreach (preg_split('/\R/u', $body) ?: [] as $l) {
        if (str_starts_with(trim($l), '#')) {
            $desc = trim(ltrim(trim($l), '# '));
            break;
        }
    }
    DB::run(
        "INSERT INTO wildcards(name,description,category,body,item_count) VALUES(?,?,?,?,?)
         ON CONFLICT(name) DO UPDATE SET description=excluded.description, body=excluded.body,
           item_count=excluded.item_count, revision=wildcards.revision+1, updated_at=datetime('now')",
        [$name, $desc, 'seed', $body, count($lines)]
    );
    $n++;
}
PromptEngine::flushWildcardCache();
echo "{$n} wildcards\n";

// ---------------------------------------------------------------------------
// Negative presets
// ---------------------------------------------------------------------------
$negs = loadJson($seeds . '/negatives.json');
foreach ($negs as $g) {
    DB::run(
        'INSERT INTO negatives(slug,name,body,target,description,strength) VALUES(?,?,?,?,?,?)
         ON CONFLICT(slug) DO UPDATE SET name=excluded.name, body=excluded.body, target=excluded.target,
           description=excluded.description, strength=excluded.strength',
        [
            (string) $g['slug'], (string) $g['name'], (string) $g['body'], (string) ($g['target'] ?? 'generic'),
            (string) ($g['description'] ?? ''), (string) ($g['strength'] ?? 'balanced'),
        ]
    );
}
echo count($negs) . " negative presets\n";

// ---------------------------------------------------------------------------
// Prompts
// ---------------------------------------------------------------------------
$prompts = loadJson($seeds . '/prompts.json');
$added = 0;
$skipped = 0;
foreach ($prompts as $p) {
    $hash = Repo::contentHash(
        (string) $p['positive'],
        (string) ($p['negative'] ?? ''),
        (string) ($p['target'] ?? 'generic')
    );
    if (DB::val('SELECT id FROM prompts WHERE content_hash = ?', [$hash]) !== null) {
        $skipped++;
        continue;
    }
    $row = Repo::create([
        'title'       => (string) ($p['title'] ?? ''),
        'positive'    => (string) $p['positive'],
        'negative'    => (string) ($p['negative'] ?? ''),
        'notes'       => (string) ($p['notes'] ?? ''),
        'kind'        => (string) ($p['kind'] ?? 'prompt'),
        'target'      => (string) ($p['target'] ?? 'generic'),
        'category'    => $p['category'] ?? null,
        'origin'      => 'seed',
        'tags'        => (array) ($p['tags'] ?? []),
        'tag_source'  => 'seed',
        'user_rating' => $p['user_rating'] ?? null,
        'slots'       => (array) ($p['slots'] ?? []),
    ]);
    if (($p['user_rating'] ?? null) !== null) {
        Repo::addRating(
            (int) $row['id'],
            'user',
            (float) $p['user_rating'],
            [],
            'Seed library reference rating — hand-assigned by the author.'
        );
    }
    $added++;
}
echo "{$added} prompts added, {$skipped} already present\n";

// ---------------------------------------------------------------------------
// A starter collection so the Collections view is not empty
// ---------------------------------------------------------------------------
DB::run(
    "INSERT INTO collections(slug,name,description,color) VALUES('reference-set','Reference Set',
     'The hand-authored seed library. Use it to calibrate your own ratings.','#7aa2f7')
     ON CONFLICT(slug) DO NOTHING"
);
$cid = (int) DB::val("SELECT id FROM collections WHERE slug='reference-set'");
foreach (DB::all("SELECT id FROM prompts WHERE origin='seed'") as $r) {
    DB::run(
        'INSERT INTO collection_items(collection_id, prompt_id) VALUES(?,?)
         ON CONFLICT(collection_id, prompt_id) DO NOTHING',
        [$cid, (int) $r['id']]
    );
}

Repo::refreshTagCounts();

$s = Repo::stats();
printf(
    "\ndone in %.2fs — %d prompts, %d templates, %d tags, %d wildcards, avg quality %.2f\n",
    microtime(true) - $t0,
    $s['prompts'],
    $s['templates'],
    $s['tags'],
    $s['wildcards'],
    $s['avg_quality']
);
echo "database: " . PC_DB_FILE . " (" . number_format($s['db_bytes'] / 1024, 1) . " KB)\n";

/** @return array<int,array<string,mixed>> */
function loadJson(string $path): array
{
    if (!is_file($path)) {
        fwrite(STDERR, "missing seed file: {$path}\n");
        return [];
    }
    $j = json_decode((string) file_get_contents($path), true);
    if (!is_array($j)) {
        fwrite(STDERR, "bad JSON in {$path}: " . json_last_error_msg() . "\n");
        return [];
    }
    return $j;
}
