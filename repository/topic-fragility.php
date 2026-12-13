<?php
/**
 * topic-fragility.php — topic page for faculty.washington.edu/theston/repository
 *
 * Lists every repository paper whose title or journal or abstract matches
 * the pattern below. New PDFs appear here automatically once catalogued.
 * To place a paper the pattern misses, add its filename to 'include';
 * to drop a paper the pattern catches by mistake, add it to 'exclude'.
 */

$TOPIC = [
    'file'       => 'topic-fragility.php',
    'title'      => 'Statistical fragility and robustness',
    'intro'      => 'Papers on statistical fragility (how stable a trial\'s significance classification is to small changes in the data) and robustness (how far a result sits from therapeutic neutrality), including the p–fr–nb framework, the Global Fragility Index, the Fragility Distance, and related metrics.',
    'pattern'    => '\\bfragil|\\brobust|neutrality boundary|risk quotient|relative risk index|meaningful change|statistical significance|\\bp-value',
    'title_only' => false,
    'include'    => [],
    'exclude'    => [],
];

$SUBPAGES = [
    'gfi-fd' => ['title' => 'Global Fragility Index and Fragility Distance', 'intro' => 'Papers defining and applying the Global Fragility Index (GFI), the Fragility Distance (FD), and their relation to the Fragility Index.', 'pattern' => 'global fragility|fragility distance|nonattainab|bidirectional', 'include' => []],
    'continuous' => ['title' => 'Continuous and survival outcomes', 'intro' => 'Papers on fragility and robustness metrics for continuous and time-to-event outcomes, including the Continuous Fragility Quotient and the Meaningful Change Index.', 'pattern' => 'continuous|survival|meaningful change', 'include' => []],
    'meta-analysis' => ['title' => 'Meta-analysis', 'intro' => 'Papers on fragility and robustness assessment in meta-analyses, including Cochrane reviews.', 'pattern' => 'meta-analy|cochrane', 'include' => []],
];
if (!defined('REPO_DIR')) define('REPO_DIR', __DIR__);
if (!defined('BASE_URL')) define('BASE_URL', 'https://faculty.washington.edu/theston/repository/');
if (!defined('META_FILE')) define('META_FILE', __DIR__ . '/_meta/index.json');
if (!defined('OWNER')) define('OWNER', 'Thomas F. Heston, MD, FAAFP, FACNM');
if (!defined('ORCID')) define('ORCID', 'https://orcid.org/0000-0002-5655-2512');

// All six topic pages, for the navigation line.
$ALL_TOPICS = [
    'topic-fragility.php'          => 'Statistical fragility and robustness',
    'topic-llm.php'                => 'Large language models and prompt engineering',
    'topic-blockchain.php'         => 'Blockchain in health care and society',
    'topic-nuclear-cardiology.php' => 'Nuclear medicine and cardiology',
    'topic-ethics-education.php'   => 'Medical education, ethics and the humanities',
    'topic-creative.php'           => 'Creative works',
];

// New PDFs are described the same way index.php does it, so a topic page
// visited first still picks them up.
function topic_maybe_build(): void
{
    $lib = __DIR__ . '/build_metadata.php';
    if (!is_file($lib) || defined('METADATA_LIB_ONLY')) return;
    $metaDir = __DIR__ . '/_meta';
    $pending = false;
    foreach (glob(__DIR__ . '/*') as $p) {
        if (!is_file($p) || strtolower(pathinfo($p, PATHINFO_EXTENSION)) !== 'pdf') continue;
        $s = $metaDir . '/' . basename($p) . '.json';
        if (!is_file($s) || filemtime($s) < filemtime($p)) { $pending = true; break; }
    }
    if (!$pending || (!is_dir($metaDir) && !@mkdir($metaDir, 0755))) return;
    $lock = @fopen($metaDir . '/.build.lock', 'c');
    if ($lock === false) return;
    if (!flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); return; }
    define('METADATA_LIB_ONLY', true);
    require_once $lib;
    @set_time_limit(38);
    @ignore_user_abort(true);
    run_build(false, 2, microtime(true) + 8, false);
    flock($lock, LOCK_UN);
    fclose($lock);
}

function topic_items(): array
{
    if (!is_file(META_FILE)) return [];
    $json = json_decode(@file_get_contents(META_FILE), true);
    return (isset($json['items']) && is_array($json['items'])) ? $json['items'] : [];
}

function topic_matches(array $it, string $pattern, array $include, array $exclude, bool $titleOnly): bool
{
    if (in_array($it['file'], $exclude, true)) return false;
    if (in_array($it['file'], $include, true)) return true;
    $text = $it['title'] . ' ' . $it['journal'];
    if (!$titleOnly) $text .= ' ' . $it['abstract'];
    return (bool) preg_match('~' . $pattern . '~iu', $text);
}

function th($s): string { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function topic_citation(array $it): string
{
    $bits = [];
    if ($it['authors']) {
        $a = $it['authors'];
        $bits[] = count($a) > 6 ? implode(', ', array_slice($a, 0, 6)) . ', et al.' : implode(', ', $a);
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

topic_maybe_build();

// Resolve an optional sub-page (?sub=...).
$sub = isset($_GET['sub']) && isset($SUBPAGES[$_GET['sub']]) ? $_GET['sub'] : '';
$pageTitle = $sub ? $SUBPAGES[$sub]['title'] : $TOPIC['title'];
$pageIntro = $sub ? $SUBPAGES[$sub]['intro'] : $TOPIC['intro'];
$pageUrl   = BASE_URL . $TOPIC['file'] . ($sub ? '?sub=' . rawurlencode($sub) : '');

$items = array_values(array_filter(topic_items(), function ($it) use ($TOPIC, $SUBPAGES, $sub) {
    if (!topic_matches($it, $TOPIC['pattern'], $TOPIC['include'], $TOPIC['exclude'], $TOPIC['title_only'])) return false;
    if ($sub) return topic_matches($it, $SUBPAGES[$sub]['pattern'], $SUBPAGES[$sub]['include'], [], false);
    return true;
}));

$ld = [
    '@context' => 'https://schema.org',
    '@type' => 'CollectionPage',
    'name' => $pageTitle . ' — ' . OWNER,
    'url' => $pageUrl,
    'description' => $pageIntro,
    'author' => ['@type' => 'Person', 'name' => 'Thomas F. Heston', 'identifier' => ORCID],
    'isPartOf' => ['@type' => 'WebSite', 'name' => 'Repository of Academic Papers — ' . OWNER, 'url' => BASE_URL],
    'mainEntity' => ['@type' => 'ItemList', 'numberOfItems' => count($items), 'itemListElement' => []],
];
foreach ($items as $n => $it) {
    $art = ['@type' => 'ScholarlyArticle', 'name' => $it['title'],
            'url' => BASE_URL . 'paper.php?file=' . rawurlencode($it['file'])];
    if ($it['year']) $art['datePublished'] = (string) $it['year'];
    if ($it['doi'])  $art['sameAs'] = 'https://doi.org/' . $it['doi'];
    $ld['mainEntity']['itemListElement'][] = ['@type' => 'ListItem', 'position' => $n + 1, 'item' => $art];
}
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= th($pageTitle) ?> — Research by <?= th(OWNER) ?></title>
<meta name="description" content="<?= th($pageIntro) ?>">
<link rel="canonical" href="<?= th($pageUrl) ?>">
<style>
  body{font:16px/1.55 Georgia,"Times New Roman",serif;color:#1a1a1a;background:#fff;margin:0;padding:2rem 1.25rem 4rem;}
  .wrap{max-width:52rem;margin:0 auto;}
  h1{font-size:1.5rem;margin:0 0 .25rem;}
  h2{font-size:1.05rem;margin:2.25rem 0 .75rem;padding-bottom:.2rem;border-bottom:1px solid #ddd;color:#444;letter-spacing:.02em;}
  .sub{color:#555;margin:0 0 1rem;font-size:.95rem;}
  .intro{margin:0 0 1rem;}
  nav{font-size:.9rem;margin:0 0 1.5rem;line-height:1.9;}
  nav a{margin-right:.9rem;}
  article{margin:0 0 1.25rem;}
  .t{font-weight:bold;text-decoration:none;color:#0b3d91;overflow-wrap:anywhere;}
  .t:hover{text-decoration:underline;}
  .cite{color:#444;font-size:.92rem;margin:.15rem 0 0;}
  .doi{font-size:.85rem;color:#666;}
  .doi a{color:#666;}
  footer{margin-top:3rem;font-size:.85rem;color:#666;border-top:1px solid #ddd;padding-top:1rem;}
</style>
<script type="application/ld+json"><?= json_encode($ld, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>
</head>
<body>
<div class="wrap">

<p class="sub"><a href="<?= th(BASE_URL) ?>">Repository of academic papers</a> · <?= th(OWNER) ?> · <a href="<?= th(ORCID) ?>">ORCID</a></p>
<h1><?= th($pageTitle) ?></h1>
<p class="intro"><?= th($pageIntro) ?></p>
<p class="sub">
<hr size=1>
  Calculators and definitions:
  <a href="https://fragilitymetrics.org/global-fragility-index.php">Global Fragility Index (GFI)</a> ·
  <a href="https://fragilitymetrics.org/nnr.php">Number Needed to Reverse (NNR)</a> ·
  <a href="https://fragilitymetrics.org/statistical-fragility.php">p–fr–nb complete statistical evidence</a>
<hr size=1>
</p>
<nav aria-label="Topics">
<?php foreach ($ALL_TOPICS as $f => $label): ?>
  <?php if ($f === $TOPIC['file'] && !$sub): ?><strong><?= th($label) ?></strong><?php else: ?><a href="<?= th(BASE_URL . $f) ?>"><?= th($label) ?></a><?php endif; ?>
<?php endforeach; ?>
<?php if ($SUBPAGES): ?><br>
  <?php foreach ($SUBPAGES as $k => $sp): ?>
  <?php if ($k === $sub): ?><strong><?= th($sp['title']) ?></strong><?php else: ?><a href="<?= th(BASE_URL . $TOPIC['file'] . '?sub=' . rawurlencode($k)) ?>"><?= th($sp['title']) ?></a><?php endif; ?>
  <?php endforeach; ?>
<?php endif; ?>
</nav>

<?php
$currentYear = null;
foreach ($items as $it):
    $year = $it['year'] ?: 'Undated';
    if ($year !== $currentYear) { echo '<h2>' . th($year) . "</h2>\n"; $currentYear = $year; }
    $cite = topic_citation($it);
?>
<article>
  <a class="t" href="<?= th(BASE_URL . 'paper.php?file=' . rawurlencode($it['file'])) ?>"><?= th($it['title']) ?></a>
  <span class="doi"> · <a href="<?= th($it['url']) ?>">PDF</a></span>
  <?php if ($cite): ?><p class="cite"><?= th($cite) ?></p><?php endif; ?>
  <?php if ($it['doi']): ?><p class="doi">doi:<a href="https://doi.org/<?= th($it['doi']) ?>"><?= th($it['doi']) ?></a></p><?php endif; ?>
</article>
<?php endforeach; ?>
<?php if (!$items): ?><p>No papers are listed under this topic yet.</p><?php endif; ?>

<footer>
  <?= count($items) ?> items. <a href="<?= th(BASE_URL) ?>">Full repository</a>.
</footer>

</div>
</body>
</html>
