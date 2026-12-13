<?php
/** Read-only catalog: only PDFs that still exist are published. */
if (!defined('REPO_DIR')) define('REPO_DIR', __DIR__);
if (!defined('BASE_URL')) define('BASE_URL', 'https://faculty.washington.edu/theston/repository/');
const OWNER = 'Thomas F. Heston, MD, FAAFP, FACNM';
const ORCID = 'https://orcid.org/0000-0002-5655-2512';
const PROFILE_URL = 'https://sites.uw.edu/theston/';
function h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function structured_json(array $value): string {
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
}
function paper_url(array $item): string { return BASE_URL . 'paper.php?file=' . rawurlencode($item['file']); }
function load_items(): array {
    $indexPath = REPO_DIR . '/_meta/index.json';
    $index = is_file($indexPath) ? json_decode(file_get_contents($indexPath), true) : [];
    $records = [];
    foreach (($index['items'] ?? []) as $record) {
        if (is_array($record) && isset($record['file'])) $records[$record['file']] = $record;
    }
    $items = [];
    foreach (glob(REPO_DIR . '/*') as $path) {
        if (!is_file($path) || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'pdf') continue;
        $file = basename($path);
        $title = preg_replace('/\.pdf$/i', '', $file);
        $year = 0;
        if (preg_match('/^\s*((?:19|20)\d{2})\s+(.*)$/u', $title, $match)) {
            $year = (int) $match[1]; $title = trim($match[2]);
        }
        $defaults = ['title' => $title, 'authors' => [], 'year' => $year, 'journal' => '',
            'volume' => '', 'issue' => '', 'pages' => '', 'doi' => '', 'pmid' => '',
            'abstract' => '', 'type' => '', 'source' => 'filename'];
        $record = $records[$file] ?? [];
        $sidecar = REPO_DIR . '/_meta/' . $file . '.json';
        if (is_file($sidecar) && (!$record || filemtime($sidecar) > filemtime($indexPath))) {
            $decoded = json_decode(file_get_contents($sidecar), true);
            if (is_array($decoded)) $record = $decoded;
        }
        $item = array_merge($defaults, $record);
        $item['file'] = $file;
        $item['url'] = BASE_URL . rawurlencode($file);
        $item['bytes'] = filesize($path);
        $item['mtime'] = filemtime($path);
        $item['record_mtime'] = max($item['mtime'], is_file($sidecar) ? filemtime($sidecar) : (is_file($indexPath) ? filemtime($indexPath) : 0));
        $item['authors'] = is_array($item['authors']) ? $item['authors'] : [];
        $items[] = $item;
    }
    usort($items, fn($a, $b) => ($b['year'] <=> $a['year']) ?: strcasecmp($a['title'], $b['title']));
    return $items;
}
function citation(array $item): string {
    $parts = [];
    if ($item['authors']) $parts[] = implode(', ', $item['authors']);
    if ($item['journal']) {
        $journal = $item['journal'];
        if ($item['volume']) $journal .= ' ' . $item['volume'];
        if ($item['issue']) $journal .= '(' . $item['issue'] . ')';
        if ($item['pages']) $journal .= ':' . $item['pages'];
        $parts[] = $journal;
    }
    if ($item['year']) $parts[] = $item['year'];
    return implode('. ', $parts);
}
function work_schema(array $item): array {
    $types = ['journal-article' => 'ScholarlyArticle', 'JournalArticle' => 'ScholarlyArticle',
        'posted-content' => 'ScholarlyArticle', 'Preprint' => 'ScholarlyArticle',
        'book-chapter' => 'Chapter', 'BookChapter' => 'Chapter', 'Book' => 'Book', 'book' => 'Book'];
    $node = ['@type' => $types[$item['type']] ?? 'CreativeWork',
        '@id' => paper_url($item) . '#work', 'name' => $item['title'],
        'url' => paper_url($item), 'mainEntityOfPage' => paper_url($item),
        'encoding' => ['@type' => 'MediaObject', 'contentUrl' => $item['url'], 'encodingFormat' => 'application/pdf']];
    if ($item['authors']) $node['author'] = array_map(fn($name) => ['@type' => 'Person', 'name' => $name], $item['authors']);
    if ($item['year']) $node['datePublished'] = (string) $item['year'];
    if ($item['doi']) { $node['identifier'] = 'https://doi.org/' . $item['doi']; $node['sameAs'] = 'https://doi.org/' . $item['doi']; }
    if ($item['abstract']) $node['abstract'] = $item['abstract'];
    if ($item['journal']) $node['isPartOf'] = ['@type' => 'CreativeWork', 'name' => $item['journal']];
    return $node;
}
