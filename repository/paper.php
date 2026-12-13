<?php
require_once __DIR__ . '/catalog.php';
header('Content-Type: text/html; charset=utf-8');
$file = $_GET['file'] ?? '';
$item = null;
if (is_string($file)) {
    foreach (load_items() as $candidate) {
        if ($candidate['file'] === $file) { $item = $candidate; break; }
    }
}
if (!$item) {
    http_response_code(404);
    header('X-Robots-Tag: noindex');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Publication not found</title></head><body><h1>Publication not found</h1><p><a href="' . h(BASE_URL) . '">Browse the research repository</a>.</p></body></html>';
    exit;
}
$url = paper_url($item);
$description = $item['abstract'] ?: $item['title'] . '. ' . citation($item) . '. Full-text PDF in the Thomas F. Heston research repository.';
$description = preg_replace('/\s+/u', ' ', $description);
$characters = preg_split('//u', $description, -1, PREG_SPLIT_NO_EMPTY);
if (count($characters) > 180) $description = implode('', array_slice($characters, 0, 177)) . '…';
$schema = ['@context' => 'https://schema.org', '@graph' => [work_schema($item),
    ['@type' => 'WebPage', '@id' => $url, 'url' => $url, 'name' => $item['title'],
        'isPartOf' => ['@id' => BASE_URL . '#collection'], 'mainEntity' => ['@id' => $url . '#work']],
    ['@type' => 'BreadcrumbList', 'itemListElement' => [
        ['@type' => 'ListItem', 'position' => 1, 'name' => 'Research repository', 'item' => BASE_URL],
        ['@type' => 'ListItem', 'position' => 2, 'name' => $item['title'], 'item' => $url]]]
]];
$scholarly = in_array($item['type'], ['journal-article', 'JournalArticle', 'posted-content', 'Preprint', 'book-chapter', 'BookChapter'], true);
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($item['title']) ?> | Heston Research Repository</title>
<meta name="description" content="<?= h($description) ?>">
<meta name="robots" content="index, follow, max-image-preview:large">
<link rel="canonical" href="<?= h($url) ?>">
<link rel="stylesheet" href="style.css">
<meta property="og:type" content="<?= $scholarly ? 'article' : 'website' ?>">
<meta property="og:title" content="<?= h($item['title']) ?>">
<meta property="og:description" content="<?= h($description) ?>">
<meta property="og:url" content="<?= h($url) ?>">
<meta name="twitter:card" content="summary">
<?php if ($scholarly && $item['authors'] && $item['year']): ?>
<meta name="citation_title" content="<?= h($item['title']) ?>">
<?php foreach ($item['authors'] as $author): ?><meta name="citation_author" content="<?= h($author) ?>">
<?php endforeach; ?>
<meta name="citation_publication_date" content="<?= h($item['year']) ?>">
<meta name="citation_pdf_url" content="<?= h($item['url']) ?>">
<?php foreach (['doi' => 'doi', 'journal' => 'journal_title', 'volume' => 'volume', 'issue' => 'issue', 'pmid' => 'pmid'] as $key => $tag): if ($item[$key]): ?>
<meta name="citation_<?= h($tag) ?>" content="<?= h($item[$key]) ?>">
<?php endif; endforeach; ?>
<?php if ($item['pages']): $pages = preg_split('/[-–]/u', $item['pages'], 2); ?>
<meta name="citation_firstpage" content="<?= h($pages[0]) ?>">
<?php if (isset($pages[1])): ?><meta name="citation_lastpage" content="<?= h($pages[1]) ?>"><?php endif; ?>
<?php endif; endif; ?>
<script type="application/ld+json"><?= structured_json($schema) ?></script>
</head>
<body>
<div class="wrap">
<nav aria-label="Breadcrumb"><a href="<?= h(BASE_URL) ?>">Research repository</a> / Publication</nav>
<main><article>
<h1><?= h($item['title']) ?></h1>
<?php if ($item['authors']): ?><p><?= h(implode('; ', $item['authors'])) ?></p><?php endif; ?>
<?php if (citation($item)): ?><p class="cite"><?= h(citation($item)) ?></p><?php endif; ?>
<p class="links"><?php if ($item['doi']): ?><a href="https://doi.org/<?= h($item['doi']) ?>">DOI: <?= h($item['doi']) ?></a><?php endif; ?>
<?php if ($item['pmid']): ?> · <a href="https://pubmed.ncbi.nlm.nih.gov/<?= h($item['pmid']) ?>/">PubMed: <?= h($item['pmid']) ?></a><?php endif; ?></p>
<?php if ($item['abstract']): ?>
<h2>Abstract</h2><p class="abstract"><?= h($item['abstract']) ?></p>
<?php else: ?><p>An abstract is not available for this record. Read the full text below.</p><?php endif; ?>
<p><a class="download" href="<?= h($item['url']) ?>">Read the full-text PDF</a> (<?= h(number_format($item['bytes'] / 1048576, 2)) ?> MB)</p>
<?php if ($item['source'] === 'filename'): ?><p class="record-note">This record is based on the uploaded filename; consult the PDF for the complete title, authors, and publication details.</p><?php endif; ?>
</article></main>
<footer><a href="<?= h(BASE_URL) ?>">All publications</a> · <a href="<?= h(PROFILE_URL) ?>">Thomas F. Heston faculty website</a> · <a href="<?= h(ORCID) ?>">ORCID</a></footer>
</div>
</body>
</html>
