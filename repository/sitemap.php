<?php
/**
 * sitemap.php — valid XML sitemap for the repository.
 *
 * Replaces site.php. Two things were wrong with the previous version and both
 * are the kind of error a crawler answers by ignoring the file:
 *   1. it wrote <url loc="..." lastmod="..."/> as attributes; the protocol
 *      requires child elements, and the namespace must be sitemaps.org 0.9,
 *      not the retired google.com/schemas/sitemap/0.84.
 *   2. it stamped every entry with today's date, so the whole repository
 *      claimed to change daily. This version reports each file's real mtime.
 */

const REPO_DIR = __DIR__;
const BASE_URL = 'https://faculty.washington.edu/theston/repository/';

header('Content-Type: application/xml; charset=utf-8');

$urls = [[
    'loc'        => BASE_URL,
    'lastmod'    => date('Y-m-d', @filemtime(REPO_DIR) ?: time()),
    'changefreq' => 'weekly',
    'priority'   => '1.0',
]];

$topicsMod = date('Y-m-d', @filemtime(REPO_DIR . '/_meta/index.json') ?: time());
foreach (['topic-fragility.php', 'topic-fragility.php?sub=gfi-fd', 'topic-fragility.php?sub=continuous',
          'topic-fragility.php?sub=meta-analysis', 'topic-llm.php', 'topic-blockchain.php',
          'topic-nuclear-cardiology.php', 'topic-ethics-education.php', 'topic-creative.php'] as $t) {
    $urls[] = [
        'loc'        => BASE_URL . $t,
        'lastmod'    => $topicsMod,
        'changefreq' => 'monthly',
        'priority'   => '0.9',
    ];
}

foreach (glob(REPO_DIR . '/*') as $path) {
    if (!is_file($path)) continue;
    if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'pdf') continue;
    $urls[] = [
        'loc'        => BASE_URL . 'paper.php?file=' . rawurlencode(basename($path)),
        'lastmod'    => date('Y-m-d', filemtime($path)),
        'changefreq' => 'yearly',
        'priority'   => '0.9',
    ];
    $urls[] = [
        'loc'        => BASE_URL . rawurlencode(basename($path)),
        'lastmod'    => date('Y-m-d', filemtime($path)),
        'changefreq' => 'yearly',
        'priority'   => '0.8',
    ];
}

$dom = new DOMDocument('1.0', 'UTF-8');
$dom->formatOutput = true;

$urlset = $dom->createElement('urlset');
$urlset->setAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
$dom->appendChild($urlset);

foreach ($urls as $u) {
    $el = $dom->createElement('url');
    foreach ($u as $name => $value) {
        $el->appendChild($dom->createElement($name, htmlspecialchars($value, ENT_XML1, 'UTF-8')));
    }
    $urlset->appendChild($el);
}

echo $dom->saveXML();
