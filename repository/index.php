<?php
/**
 * index.php — repository listing for faculty.washington.edu/theston/repository
 *
 * Reads _meta/index.json, which build_metadata.php produces. If that file is
 * missing the page falls back to the plain filename listing, so an FTP upload
 * never leaves a broken page: the new PDF simply shows as a filename until the
 * next metadata build.
 *
 * This script only reads. The sitemap is served by sitemap.php.
 */

if (!defined('REPO_DIR')) define('REPO_DIR', __DIR__);
if (!defined('BASE_URL')) define('BASE_URL', 'https://faculty.washington.edu/theston/repository/');
const META_FILE = __DIR__ . '/_meta/index.json';
const OWNER     = 'Thomas F. Heston, MD, FAAFP, FACNM';
const ORCID     = 'https://orcid.org/0000-0002-5655-2512';

// UW does not offer cron, so the page describes newly uploaded PDFs itself: a
// few per request, one visitor at a time, under a wall-clock budget. Once every
// file has a sidecar this costs nothing, because nothing is stale.
const AUTO_BUILD_MAX_FILES = 2;
const AUTO_BUILD_SECONDS   = 8;

maybe_build();
$items = load_items();

/**
 * Describes at most a few stale PDFs, then returns. Never blocks: if another
 * request already holds the lock this one renders immediately and the work
 * continues on the next page view.
 */
function maybe_build(): void
{
    $lib = __DIR__ . '/build_metadata.php';
    if (!is_file($lib)) return;

    // Work is pending only when some PDF has no sidecar, or one older than the
    // PDF. Comparing against index.json would not do: the index is rewritten on
    // every build, so it would immediately look newer than everything left.
    $metaDir = __DIR__ . '/_meta';
    $pending = false;
    foreach (glob(__DIR__ . '/*') as $p) {
        if (!is_file($p)) continue;
        if (strtolower(pathinfo($p, PATHINFO_EXTENSION)) !== 'pdf') continue;
        $sidecar = $metaDir . '/' . basename($p) . '.json';
        if (!is_file($sidecar) || filemtime($sidecar) < filemtime($p)) { $pending = true; break; }
    }
    if (!$pending) return;

    if (!is_dir($metaDir) && !@mkdir($metaDir, 0755)) return;

    $lock = @fopen($metaDir . '/.build.lock', 'c');
    if ($lock === false) return;
    if (!flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); return; }

    define('METADATA_LIB_ONLY', true);
    require_once $lib;

    @set_time_limit(AUTO_BUILD_SECONDS + 30);
    @ignore_user_abort(true);
    run_build(false, AUTO_BUILD_MAX_FILES, microtime(true) + AUTO_BUILD_SECONDS, false);

    flock($lock, LOCK_UN);
    fclose($lock);
}

// ---------------------------------------------------------------- data

function load_items(): array
{
    if (is_file(META_FILE)) {
        $json = json_decode(@file_get_contents(META_FILE), true);
        if (isset($json['items']) && is_array($json['items']) && $json['items']) {
            return $json['items'];
        }
    }
    // Fallback: filenames only, same behavior as the original page.
    $items = [];
    foreach (glob(REPO_DIR . '/*') as $path) {
        if (!is_file($path)) continue;
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'pdf') continue;
        $base  = basename($path);
        $stem  = preg_replace('/\.pdf$/i', '', $base);
        $year  = 0; $title = $stem;
        if (preg_match('/^\s*((?:19|20)\d{2})\s+(.*)$/', $stem, $m)) {
            $year = (int) $m[1]; $title = trim($m[2]);
        }
        $items[] = [
            'file' => $base, 'url' => BASE_URL . rawurlencode($base),
            'title' => $title, 'authors' => [], 'journal' => '', 'year' => $year,
            'volume' => '', 'issue' => '', 'pages' => '', 'doi' => '', 'pmid' => '',
            'abstract' => '', 'bytes' => filesize($path), 'mtime' => filemtime($path),
        ];
    }
    usort($items, function ($a, $b) {
        if ($a['year'] === $b['year']) return strcasecmp($a['title'], $b['title']);
        return $b['year'] <=> $a['year'];
    });
    return $items;
}

function h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function citation(array $it): string
{
    $bits = [];
    if ($it['authors']) {
        $a = $it['authors'];
        $bits[] = count($a) > 6
            ? implode(', ', array_slice($a, 0, 6)) . ', et al.'
            : implode(', ', $a);
    }
    if ($it['journal']) {
        $j = $it['journal'];
        if ($it['volume']) $j .= ' ' . $it['volume'];
        if ($it['issue'])  $j .= '(' . $it['issue'] . ')';
        if ($it['pages'])  $j .= ':' . $it['pages'];
        $bits[] = $j;
    }
    if ($it['year']) $bits[] = $it['year'];
    return implode('. ', $bits);
}

function jsonld(array $it): string
{
    $node = [
        '@context' => 'https://schema.org',
        '@type'    => 'ScholarlyArticle',
        'name'     => $it['title'],
        'headline' => $it['title'],
        'url'      => $it['url'],
        'encodingFormat' => 'application/pdf',
        'author'   => $it['authors']
            ? array_map(fn($n) => ['@type' => 'Person', 'name' => $n], $it['authors'])
            : [['@type' => 'Person', 'name' => 'Thomas F. Heston', 'identifier' => ORCID]],
    ];
    if ($it['year'])     $node['datePublished'] = (string) $it['year'];
    if ($it['journal'])  $node['isPartOf'] = ['@type' => 'Periodical', 'name' => $it['journal']];
    if ($it['doi'])      { $node['identifier'] = 'https://doi.org/' . $it['doi']; $node['sameAs'] = 'https://doi.org/' . $it['doi']; }
    if ($it['abstract']) $node['abstract'] = $it['abstract'];
    return json_encode($node, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

$withMeta = count(array_filter($items, fn($i) => $i['doi'] !== ''));
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Repository of Academic Papers — <?= h(OWNER) ?></title>
<meta name="description" content="Full-text PDF repository of academic papers, chapters, and creative works by Thomas F. Heston, MD, University of Washington.">
<link rel="canonical" href="<?= h(BASE_URL) ?>">
<style>
  body{font:16px/1.55 Georgia,"Times New Roman",serif;color:#1a1a1a;background:#fff;margin:0;padding:2rem 1.25rem 4rem;}
  .wrap{max-width:52rem;margin:0 auto;}
  h1{font-size:1.5rem;margin:0 0 .25rem;}
  h2{font-size:1.05rem;margin:2.25rem 0 .75rem;padding-bottom:.2rem;border-bottom:1px solid #ddd;color:#444;letter-spacing:.02em;}
  .sub{color:#555;margin:0 0 1.5rem;font-size:.95rem;}
  article{margin:0 0 1.25rem;}
  .t{font-weight:bold;text-decoration:none;color:#0b3d91;}
  .t:hover{text-decoration:underline;}
  .cite{color:#444;font-size:.92rem;margin:.15rem 0 0;}
  .doi{font-size:.85rem;color:#666;}
  .doi a{color:#666;}
  details{margin:.35rem 0 0;}
  summary{cursor:pointer;font-size:.85rem;color:#666;}
  .abs{font-size:.93rem;color:#222;margin:.4rem 0 0;}
  footer{margin-top:3rem;font-size:.85rem;color:#666;border-top:1px solid #ddd;padding-top:1rem;}
</style>
</head>
<body>
<div class="wrap">

<h1><?= h(OWNER) ?></h1>
<p class="sub">
  Repository of academic papers, book chapters, and creative works.
  <a href="https://sites.uw.edu/theston/">University of Washington faculty website</a> ·
  <a href="<?= h(ORCID) ?>">ORCID 0000-0002-5655-2512</a>
</p>
<p class="sub">
  Topics:
  <a href="<?= h(BASE_URL) ?>topic-fragility.php">Statistical fragility and robustness</a> ·
  <a href="<?= h(BASE_URL) ?>topic-llm.php">Large language models and prompt engineering</a> ·
  <a href="<?= h(BASE_URL) ?>topic-blockchain.php">Blockchain in health care and society</a> ·
  <a href="<?= h(BASE_URL) ?>topic-nuclear-cardiology.php">Nuclear medicine and cardiology</a> ·
  <a href="<?= h(BASE_URL) ?>topic-ethics-education.php">Medical education, ethics and the humanities</a> ·
  <a href="<?= h(BASE_URL) ?>topic-creative.php">Creative works</a>
</p>
<p class="sub">
<hr size=1>
  Calculators and definitions:
  <a href="https://fragilitymetrics.org/global-fragility-index.php">Global Fragility Index (GFI)</a> ·
  <a href="https://fragilitymetrics.org/nnr.php">Number Needed to Reverse (NNR)</a> ·
  <a href="https://fragilitymetrics.org/statistical-fragility.php">p–fr–nb complete statistical evidence</a>
<hr size=1>
</p>
<?php
$currentYear = null;
foreach ($items as $it):
    $year = $it['year'] ?: 'Undated';
    if ($year !== $currentYear) {
        if ($currentYear !== null) echo "\n";
        echo '<h2>' . h($year) . "</h2>\n";
        $currentYear = $year;
    }
    $cite = citation($it);
?>
<article>
  <a class="t" href="<?= h(BASE_URL . 'paper.php?file=' . rawurlencode($it['file'])) ?>"><?= h($it['title']) ?></a>
  <span class="doi"> · <a href="<?= h($it['url']) ?>">PDF</a></span>
  <?php if ($cite): ?><p class="cite"><?= h($cite) ?></p><?php endif; ?>
  <?php if ($it['doi']): ?>
  <p class="doi">doi:<a href="https://doi.org/<?= h($it['doi']) ?>"><?= h($it['doi']) ?></a><?php
      if ($it['pmid']) echo ' · PMID <a href="https://pubmed.ncbi.nlm.nih.gov/' . h($it['pmid']) . '/">' . h($it['pmid']) . '</a>'; ?></p>
  <?php endif; ?>
  <?php if ($it['abstract']): ?>
  <details>
    <summary>Abstract</summary>
    <p class="abs"><?= h($it['abstract']) ?></p>
  </details>
  <?php endif; ?>
  <script type="application/ld+json"><?= jsonld($it) ?></script>
</article>
<?php endforeach; ?>

<footer>
  <?= count($items) ?> items<?= $withMeta ? ', ' . $withMeta . ' with linked DOI metadata' : '' ?>.
  <a href="<?= h(BASE_URL) ?>sitemap.php">Sitemap</a>.
</footer>

</div>
</body>
</html>
