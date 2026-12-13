<?php
/**
 * build_metadata.php — one-time / incremental metadata builder for the UW repository.
 *
 * For every PDF in this directory it:
 *   1. pulls a DOI out of the file (XMP metadata, Info dictionary, or page text),
 *   2. asks Crossref for authoritative title / authors / journal / year,
 *   3. asks PubMed for the abstract when Crossref does not carry one,
 *   4. writes _meta/<file>.json and rebuilds _meta/index.json.
 *
 * Files already described are skipped unless the PDF is newer than its sidecar,
 * so re-running after an FTP upload only processes the new files.
 *
 * Run from the shell:   php build_metadata.php
 * Or in a browser:      https://faculty.washington.edu/theston/repository/build_metadata.php?run=1
 *
 * No Composer, no PHP extensions beyond curl and zlib, which UW provides.
 */

// ---------------------------------------------------------------- configuration

if (!defined('REPO_DIR'))   define('REPO_DIR', __DIR__);
if (!defined('META_DIR'))   define('META_DIR', __DIR__ . '/_meta');
if (!defined('BASE_URL'))   define('BASE_URL', 'https://faculty.washington.edu/theston/repository/');
if (!defined('MAILTO'))     define('MAILTO', 'theston@uw.edu');   // Crossref polite pool + NCBI contact
if (!defined('TOOL_NAME'))  define('TOOL_NAME', 'heston-uw-repository');
if (!defined('OWNER_SURNAME')) define('OWNER_SURNAME', 'Heston');   // guards the title-search fallback
if (!defined('MAX_INFLATE_BYTES')) define('MAX_INFLATE_BYTES', 20 * 1024 * 1024);
if (!defined('SLEEP_MICROSECONDS')) define('SLEEP_MICROSECONDS', 400000);   // ~2.5 req/sec, inside both APIs' limits

// ---------------------------------------------------------------- entry point

// index.php includes this file as a library. The runner below is skipped then.
if (!defined('METADATA_LIB_ONLY')) {
    $isCli = (php_sapi_name() === 'cli');
    if (!$isCli && !isset($_GET['run'])) {
        header('Content-Type: text/plain; charset=utf-8');
        exit("Add ?run=1 to build metadata.\n");
    }
    if (!$isCli) { header('Content-Type: text/plain; charset=utf-8'); }
    @set_time_limit(0);

    if (!ensure_meta_dir()) exit("Cannot create " . META_DIR . "\n");

    $force = $isCli ? in_array('--force', $argv, true) : isset($_GET['force']);
    $r = run_build($force, 0, 0.0, true);
    echo "\nbuilt {$r['built']}, skipped {$r['skipped']}, failed {$r['failed']}, indexed {$r['indexed']}\n";
}

// ---------------------------------------------------------------- build

function ensure_meta_dir(): bool
{
    return is_dir(META_DIR) || @mkdir(META_DIR, 0755);
}

function list_pdfs(): array
{
    $pdfs = [];
    foreach (glob(REPO_DIR . '/*') as $path) {
        if (!is_file($path)) continue;
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'pdf') continue;
        $pdfs[] = $path;
    }
    sort($pdfs);
    return $pdfs;
}

/** PDFs with no sidecar, or a sidecar older than the PDF. */
function stale_pdfs(bool $force = false): array
{
    $stale = [];
    foreach (list_pdfs() as $path) {
        $sidecar = META_DIR . '/' . basename($path) . '.json';
        if ($force || !is_file($sidecar) || filemtime($sidecar) < filemtime($path)) $stale[] = $path;
    }
    return $stale;
}

/**
 * Describes stale PDFs and rebuilds the combined index.
 *
 * @param bool  $force    re-describe everything
 * @param int   $limit    stop after this many files (0 = no limit)
 * @param float $deadline unix timestamp to stop at (0.0 = no deadline)
 */
function run_build(bool $force = false, int $limit = 0, float $deadline = 0.0, bool $verbose = false): array
{
    $stale = stale_pdfs($force);
    $built = 0; $failed = 0;

    foreach ($stale as $path) {
        if ($limit > 0 && $built >= $limit) break;
        if ($deadline > 0.0 && microtime(true) >= $deadline) break;

        $base    = basename($path);
        $sidecar = META_DIR . '/' . $base . '.json';

        if ($verbose) echo "· {$base}\n";
        $record = describe_pdf($path);

        if (@file_put_contents($sidecar, json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) === false) {
            if ($verbose) echo "    ! could not write sidecar\n";
            $failed++;
            continue;
        }
        if ($verbose) {
            echo "    " . ($record['doi'] ? "doi {$record['doi']}" : "no doi") .
                 ($record['source'] !== 'filename' ? " · {$record['source']}" : " · filename only") . "\n";
        }
        $built++;
        usleep(SLEEP_MICROSECONDS);
    }

    $indexed = rebuild_index();
    return [
        'built'   => $built,
        'skipped' => max(0, count(list_pdfs()) - count($stale)),
        'failed'  => $failed,
        'indexed' => $indexed,
        'pending' => max(0, count($stale) - $built - $failed),
    ];
}

function rebuild_index(): int
{
    $index = [];
    foreach (list_pdfs() as $path) {
        $base    = basename($path);
        $sidecar = META_DIR . '/' . $base . '.json';
        $record  = is_file($sidecar) ? json_decode(file_get_contents($sidecar), true) : null;
        if (!is_array($record)) $record = fallback_record($path);
        $record['file']  = $base;
        $record['url']   = BASE_URL . rawurlencode($base);
        $record['bytes'] = filesize($path);
        $record['mtime'] = filemtime($path);
        $index[] = $record;
    }

    usort($index, function ($a, $b) {
        if ($a['year'] === $b['year']) return strcasecmp($a['title'], $b['title']);
        return $b['year'] <=> $a['year'];        // newest first
    });

    @file_put_contents(
        META_DIR . '/index.json',
        json_encode(['generated' => date('c'), 'items' => $index], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
    );
    return count($index);
}

// ---------------------------------------------------------------- description

function describe_pdf(string $path): array
{
    $record = fallback_record($path);
    $filenameTitle = $record['title'];
    $filenameYear  = $record['year'];

    // 0. A pinned DOI wins outright. Overrides exist so anything the automation
    //    gets wrong or cannot find is corrected once and stays corrected.
    $pinned = override_for(basename($path));

    // 0a. A pinned full record (an object in overrides.json) is used as written.
    //     This covers works with no registered DOI and works whose registry
    //     metadata is wrong; a DOI inside the record is kept but not looked up.
    if (is_array($pinned)) {
        $record = array_merge($record, $pinned);
        $record['doi']    = normalize_doi((string) ($record['doi'] ?? ''));
        $record['source'] = 'override-manual';
        return attach_abstract($record);
    }

    if ($pinned !== null) {
        $meta = lookup_doi($pinned);
        if ($meta !== null) {
            $record = array_merge($record, $meta);
            $record['doi']    = $pinned;
            $record['source'] = 'override';
            $record = attach_abstract($record);
            return $record;
        }
        $record['doi']    = $pinned;
        $record['source'] = 'override-unresolved';
        return $record;
    }

    // 1. DOIs found inside the PDF.
    foreach (extract_doi_candidates($path) as $cand) {
        $doi  = $cand['doi'];
        $meta = lookup_doi($doi);
        usleep(SLEEP_MICROSECONDS);
        if ($meta === null || $meta['title'] === '') continue;
        if (!title_matches($filenameTitle, $meta['title'])) continue;

        // A DOI printed in page text may belong to a cited work, so an untrusted
        // candidate must also carry the owner's name and a plausible year. A DOI
        // taken from the file's own metadata is exempt: a later version of the
        // same article legitimately carries a later year.
        if (!$cand['trusted']) {
            if (!has_owner($meta['authors'])) continue;
            if (!year_ok($filenameYear, $meta['year'])) continue;
        }

        $record = array_merge($record, $meta);
        $record['doi']    = $doi;
        $record['source'] = $meta['registry'];
        return attach_abstract($record);
    }

    // 2. No usable DOI in the file. Search by title, in Crossref and then in
    //    DataCite, which is where Zenodo-registered work lives.
    foreach (['crossref_search', 'datacite_search'] as $search) {
        $meta = $search($filenameTitle, $filenameYear);
        usleep(SLEEP_MICROSECONDS);
        if ($meta === null) continue;
        $record = array_merge($record, $meta);
        $record['source'] = $meta['registry'] . '-search';
        return attach_abstract($record);
    }

    return $record;   // nothing matched; the filename stands
}

/** Adds a PubMed abstract when the registry did not supply one. */
function attach_abstract(array $record): array
{
    if (!empty($record['abstract']) || empty($record['doi'])) return $record;
    $abs = pubmed_abstract($record['doi']);
    if ($abs === null) return $record;
    $record['abstract'] = $abs['abstract'];
    $record['pmid']     = $abs['pmid'];
    $record['source']  .= '+pubmed';
    return $record;
}

/** Crossref first, DataCite second: Zenodo DOIs are registered with DataCite
 *  and are invisible to Crossref, which is why the IMJ papers came back empty. */
function lookup_doi(string $doi): ?array
{
    $meta = crossref_lookup($doi);
    if ($meta !== null) return $meta;
    return datacite_lookup($doi);
}

/**
 * The filename year is the publication year in this repository, so a registry
 * record more than a year away is a different work. This is what keeps a 1985
 * essay from being described by a 2023 posting of the same text, and the 2025
 * hub paper from being described as the 2023 Robustness Index.
 */
function year_ok(int $filenameYear, int $recordYear): bool
{
    if ($filenameYear === 0 || $recordYear === 0) return true;
    return abs($filenameYear - $recordYear) <= 1;
}

/** A DOI string, a full record array, or null when the file is not pinned. */
function override_for(string $filename)
{
    static $map = null;
    if ($map === null) {
        $map  = [];
        $file = META_DIR . '/overrides.json';
        if (is_file($file)) {
            $json = json_decode(file_get_contents($file), true);
            if (is_array($json)) $map = $json;
        }
    }
    if (!isset($map[$filename])) return null;
    if (is_array($map[$filename])) return $map[$filename];
    $doi = normalize_doi((string) $map[$filename]);
    return $doi === '' ? null : $doi;
}

function fallback_record(string $path): array
{
    $base  = basename($path, '.pdf');
    $base  = preg_replace('/\.PDF$/i', '', $base);
    $year  = 0;
    $title = $base;
    if (preg_match('/^\s*((?:19|20)\d{2})\s+(.*)$/', $base, $m)) {
        $year  = (int) $m[1];
        $title = trim($m[2]);
    }
    return [
        'title'    => $title,
        'authors'  => [],
        'journal'  => '',
        'year'     => $year,
        'volume'   => '',
        'issue'    => '',
        'pages'    => '',
        'doi'      => '',
        'pmid'     => '',
        'abstract' => '',
        'type'     => '',
        'registry' => '',
        'source'   => 'filename',
    ];
}

// ---------------------------------------------------------------- DOI extraction

/**
 * Collects candidate DOIs in order of trustworthiness. The order matters: a
 * naive "first DOI in the file" grabs a DOI out of the reference list, which is
 * how a fragility paper ends up described as Walsh 2014.
 *
 *   1. the CrossMark dialog URL, whose doi= parameter is the article's own DOI,
 *   2. XMP metadata (prism:doi, pdfx:doi, dc:identifier),
 *   3. the Info dictionary,
 *   4. text of the earliest content streams, which is page one,
 *   5. text of the remaining streams.
 *
 * The caller checks candidates against Crossref and keeps the first whose title
 * matches the filename, so a stray reference DOI is discarded rather than filed.
 */
function extract_doi_candidates(string $path): array
{
    $raw = @file_get_contents($path);
    if ($raw === false) return [];

    $out = [];

    // 1. CrossMark
    if (preg_match_all('~crossmark[^\s"\'<>]*?[?&]doi=([^&\s"\'<>]+)~i', $raw, $m)) {
        foreach ($m[1] as $d) $out[] = ['doi' => normalize_doi(urldecode($d)), 'trusted' => true];
    }

    // 2. XMP
    foreach (['prism:doi', 'pdfx:doi', 'dc:identifier'] as $tag) {
        if (preg_match_all('~<' . preg_quote($tag, '~') . '[^>]*>(.*?)</' . preg_quote($tag, '~') . '>~is', $raw, $m)) {
            foreach ($m[1] as $v) {
                $v = trim(strip_tags($v));
                $v = preg_replace('~^(doi:|https?://(dx\.)?doi\.org/)~i', '', $v);
                if (stripos($v, '10.') === 0) $out[] = ['doi' => normalize_doi($v), 'trusted' => true];
            }
        }
    }

    // 3. Info dictionary
    if (preg_match_all('~/(?:doi|DOI|WPS-ARTICLEDOI)\s*\(([^)]{6,200})\)~', $raw, $m)) {
        foreach ($m[1] as $v) {
            $v = preg_replace('~^(doi:|https?://(dx\.)?doi\.org/)~i', '', trim($v));
            if (stripos($v, '10.') === 0) $out[] = ['doi' => normalize_doi($v), 'trusted' => true];
        }
    }

    // 4. Content streams, in file order, so page one is seen before the references.
    if (strlen($raw) <= MAX_INFLATE_BYTES) {
        if (preg_match_all('/stream\r\n|stream\n|stream\r/', $raw, $mm, PREG_OFFSET_CAPTURE)) {
            foreach ($mm[0] as $hit) {
                $start = $hit[1] + strlen($hit[0]);
                $stop  = strpos($raw, 'endstream', $start);
                if ($stop === false) continue;
                $chunk = rtrim(substr($raw, $start, $stop - $start), "\r\n");
                $plain = inflate_stream($chunk);
                if ($plain === null) continue;
                foreach (all_dois(pdf_stream_to_text($plain)) as $d) $out[] = ['doi' => $d, 'trusted' => false];
            }
        }
    }

    // 5. Last resort: the raw bytes. This does pick up DOIs from the reference
    //    list, which is why it ranks last and why the caller validates the title
    //    before accepting any candidate.
    foreach (all_dois($raw) as $d) $out[] = ['doi' => $d, 'trusted' => false];

    $seen = []; $uniq = [];
    foreach ($out as $c) {
        if ($c['doi'] === '' || isset($seen[$c['doi']])) continue;
        $seen[$c['doi']] = true;
        $uniq[] = $c;
    }
    return array_slice($uniq, 0, 12);
}

function all_dois(string $haystack): array
{
    if (!preg_match_all('~\b(10\.\d{4,9}/[^\s"\'<>{}\\\\]+)~i', $haystack, $m)) return [];
    $out = [];
    foreach ($m[1] as $c) {
        $d = normalize_doi($c);
        if ($d !== '') $out[] = $d;
    }
    return $out;
}

/** FlateDecode streams appear both with and without a zlib header. */
function inflate_stream(string $chunk): ?string
{
    if ($chunk === '') return null;
    if (function_exists('gzuncompress')) {
        $p = @gzuncompress($chunk);
        if ($p !== false && $p !== '') return $p;
    }
    if (function_exists('gzinflate')) {
        $p = @gzinflate($chunk);
        if ($p !== false && $p !== '') return $p;
        $p = @gzinflate(substr($chunk, 2));
        if ($p !== false && $p !== '') return $p;
    }
    return null;
}

/** Pulls printable strings out of a decompressed content stream so a DOI split
 *  by kerning operators still reads as one run of characters. Handles both
 *  literal (…) and hexadecimal <…> string objects. */
function pdf_stream_to_text(string $stream): string
{
    $out = '';

    if (preg_match_all('/\((?:\\\\.|[^\\\\()])*\)/s', $stream, $m)) {
        foreach ($m[0] as $literal) $out .= stripcslashes(substr($literal, 1, -1));
    }

    if (preg_match_all('/<([0-9A-Fa-f\s]{4,})>/', $stream, $m)) {
        foreach ($m[1] as $hex) {
            $hex = preg_replace('/\s+/', '', $hex);
            if (strlen($hex) % 2 !== 0) $hex .= '0';
            $bin = @hex2bin($hex);
            if ($bin === false) continue;
            // UTF-16BE is common; drop the null high bytes so ASCII survives.
            $out .= preg_replace('/[^\x20-\x7E]/', '', $bin);
        }
    }

    return $out !== '' ? $out : $stream;
}

/** Trims the punctuation and URL noise that regularly rides along with a DOI. */
function normalize_doi(string $doi): string
{
    $doi = trim($doi);
    $doi = preg_replace('~^(doi:|https?://(dx\.)?doi\.org/)~i', '', $doi);
    foreach (['&', '?', '#', ' ', ')', '"', '<'] as $cut) {  // &domain=pdf, ?utm=, )/IsMap, fragments
        $pos = strpos($doi, $cut);
        if ($pos !== false) $doi = substr($doi, 0, $pos);
    }
    $doi = rtrim($doi, ".,;:)]>'\"");
    $doi = preg_replace('~\.pdf$~i', '', $doi);
    if (!preg_match('~^10\.\d{4,9}/.{2,}$~', $doi)) return '';
    return $doi;
}

/**
 * How much of the filename's wording the candidate title accounts for.
 * Filenames here are shortened versions of real titles, so coverage of the
 * filename by the title is the right direction to measure.
 */
function title_matches(string $filenameTitle, string $candidateTitle): bool
{
    $stop = ['a','an','the','of','in','on','for','and','or','to','with','vs','versus','is','are','as','at','by','from','not','its','it',
             'we','you','i','my','our','this','that','be','was','were','has','have','can','do','does','using','use'];
    $tok = function ($s) use ($stop) {
        $s = strtolower(preg_replace('~[^a-z0-9 ]~i', ' ', $s));
        $w = preg_split('~\s+~', $s, -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_diff($w, $stop));
    };
    $need = $tok($filenameTitle);
    $have = $tok($candidateTitle);
    if (!$need || !$have) return false;

    $hit = count(array_intersect($need, $have));
    $coverage = $hit / count($need);

    // The longest distinctive word in the filename must appear, which is what
    // stops a reference DOI from passing on generic words alone.
    $longest = '';
    foreach ($need as $w) if (strlen($w) > strlen($longest)) $longest = $w;
    $anchorOk = (strlen($longest) < 8) || in_array($longest, $have, true);

    return $coverage >= 0.6 && $anchorOk;
}

// ---------------------------------------------------------------- Crossref

function crossref_lookup(string $doi): ?array
{
    $url  = 'https://api.crossref.org/works/' . rawurlencode($doi) . '?mailto=' . rawurlencode(MAILTO);
    $body = http_get($url);
    if ($body === null) return null;

    $json = json_decode($body, true);
    if (!isset($json['message'])) return null;
    $m = $json['message'];

    $authors = [];
    foreach (($m['author'] ?? []) as $a) {
        $name = trim(($a['given'] ?? '') . ' ' . ($a['family'] ?? ''));
        if ($name === '' && isset($a['name'])) $name = $a['name'];
        if ($name !== '') $authors[] = $name;
    }

    $year = 0;
    foreach (['published-print', 'published-online', 'issued', 'created'] as $k) {
        if (isset($m[$k]['date-parts'][0][0])) { $year = (int) $m[$k]['date-parts'][0][0]; break; }
    }

    return [
        'title'    => clean_text($m['title'][0] ?? ''),
        'authors'  => $authors,
        'journal'  => clean_text($m['container-title'][0] ?? ''),
        'year'     => $year,
        'volume'   => (string) ($m['volume'] ?? ''),
        'issue'    => (string) ($m['issue'] ?? ''),
        'pages'    => (string) ($m['page'] ?? $m['article-number'] ?? ''),
        'abstract' => isset($m['abstract']) ? clean_abstract($m['abstract']) : '',
        'type'     => (string) ($m['type'] ?? ''),
        'registry' => 'crossref',
    ];
}

/**
 * Bibliographic search, used when the PDF yields no usable DOI. Accepts a hit
 * only when the title matches the filename and one author is named Heston,
 * which keeps a same-titled paper by someone else out of the repository listing.
 */
function crossref_search(string $filenameTitle, int $filenameYear = 0): ?array
{
    if (strlen($filenameTitle) < 12) return null;

    $url  = 'https://api.crossref.org/works?rows=5&select=DOI,title,author,container-title,issued,volume,issue,page,abstract,type'
          . '&query.bibliographic=' . rawurlencode($filenameTitle)
          . '&mailto=' . rawurlencode(MAILTO);
    $body = http_get($url);
    if ($body === null) return null;

    $json = json_decode($body, true);
    foreach (($json['message']['items'] ?? []) as $m) {
        $title = clean_text($m['title'][0] ?? '');
        if ($title === '' || !title_matches($filenameTitle, $title)) continue;

        $authors = [];
        $hasOwner = false;
        foreach (($m['author'] ?? []) as $a) {
            $family = $a['family'] ?? '';
            if (strcasecmp($family, OWNER_SURNAME) === 0) $hasOwner = true;
            $name = trim(($a['given'] ?? '') . ' ' . $family);
            if ($name === '' && isset($a['name'])) $name = $a['name'];
            if ($name !== '') $authors[] = $name;
        }
        if (!$hasOwner) continue;

        $year = 0;
        foreach (['published-print', 'published-online', 'issued', 'created'] as $k) {
            if (isset($m[$k]['date-parts'][0][0])) { $year = (int) $m[$k]['date-parts'][0][0]; break; }
        }
        if (!year_ok($filenameYear, $year)) continue;

        return [
            'title'    => $title,
            'authors'  => $authors,
            'journal'  => clean_text($m['container-title'][0] ?? ''),
            'year'     => $year,
            'volume'   => (string) ($m['volume'] ?? ''),
            'issue'    => (string) ($m['issue'] ?? ''),
            'pages'    => (string) ($m['page'] ?? ''),
            'doi'      => (string) ($m['DOI'] ?? ''),
            'abstract' => isset($m['abstract']) ? clean_abstract($m['abstract']) : '',
            'type'     => (string) ($m['type'] ?? ''),
            'registry' => 'crossref',
        ];
    }
    return null;
}

// ---------------------------------------------------------------- DataCite

/**
 * Zenodo, and therefore every Internet Medical Journal paper deposited there,
 * registers its DOIs with DataCite rather than Crossref. Crossref returns 404
 * for those, which is why they came back with no metadata at all.
 */
function datacite_lookup(string $doi): ?array
{
    // DataCite wants the slash in the DOI left alone in the path.
    $body = http_get('https://api.datacite.org/dois/' . str_replace(' ', '%20', $doi));
    if ($body === null) return null;
    $json = json_decode($body, true);
    if (!isset($json['data']['attributes'])) return null;
    return datacite_record($json['data']['attributes']);
}

function datacite_search(string $filenameTitle, int $filenameYear = 0): ?array
{
    if (strlen($filenameTitle) < 12) return null;

    $url  = 'https://api.datacite.org/dois?page[size]=5&query=' . rawurlencode('titles.title:"' . $filenameTitle . '"');
    $body = http_get($url);
    if ($body === null) return null;

    $json = json_decode($body, true);
    foreach (($json['data'] ?? []) as $row) {
        $rec = datacite_record($row['attributes'] ?? []);
        if ($rec === null || $rec['title'] === '') continue;
        if (!title_matches($filenameTitle, $rec['title'])) continue;
        if (!has_owner($rec['authors'])) continue;
        if (!year_ok($filenameYear, $rec['year'])) continue;
        return $rec;
    }
    return null;
}

function datacite_record(array $a): ?array
{
    if (!$a) return null;

    $title = '';
    foreach (($a['titles'] ?? []) as $t) {
        if (!empty($t['title'])) { $title = clean_text($t['title']); break; }
    }

    $authors = [];
    foreach (($a['creators'] ?? []) as $c) {
        $name = trim(($c['givenName'] ?? '') . ' ' . ($c['familyName'] ?? ''));
        if ($name === '') $name = trim((string) ($c['name'] ?? ''));
        if ($name !== '') $authors[] = $name;
    }

    $abstract = '';
    foreach (($a['descriptions'] ?? []) as $d) {
        if (($d['descriptionType'] ?? '') === 'Abstract' && !empty($d['description'])) {
            $abstract = clean_abstract((string) $d['description']);
            break;
        }
    }

    $journal = clean_text((string) ($a['container']['title'] ?? ''));
    if ($journal === '') $journal = clean_text((string) ($a['publisher'] ?? ''));

    return [
        'title'    => $title,
        'authors'  => $authors,
        'journal'  => $journal,
        'year'     => (int) ($a['publicationYear'] ?? 0),
        'volume'   => (string) ($a['container']['volume'] ?? ''),
        'issue'    => (string) ($a['container']['issue'] ?? ''),
        'pages'    => (string) ($a['container']['firstPage'] ?? ''),
        'doi'      => (string) ($a['doi'] ?? ''),
        'abstract' => $abstract,
        'type'     => (string) ($a['types']['resourceTypeGeneral'] ?? ''),
        'registry' => 'datacite',
    ];
}

// ---------------------------------------------------------------- PubMed

function pubmed_abstract(string $doi): ?array
{
    $search = 'https://eutils.ncbi.nlm.nih.gov/entrez/eutils/esearch.fcgi'
        . '?db=pubmed&retmode=json&term=' . rawurlencode($doi) . '[DOI]'
        . '&tool=' . rawurlencode(TOOL_NAME) . '&email=' . rawurlencode(MAILTO);

    $body = http_get($search);
    if ($body === null) return null;
    $json = json_decode($body, true);
    $pmid = $json['esearchresult']['idlist'][0] ?? null;
    if (!$pmid) return null;

    usleep(SLEEP_MICROSECONDS);

    $fetch = 'https://eutils.ncbi.nlm.nih.gov/entrez/eutils/efetch.fcgi'
        . '?db=pubmed&retmode=xml&id=' . rawurlencode($pmid)
        . '&tool=' . rawurlencode(TOOL_NAME) . '&email=' . rawurlencode(MAILTO);

    $xml = http_get($fetch);
    if ($xml === null) return null;

    // A [DOI] search that finds nothing falls back to a plain term search and
    // returns an unrelated record, which is how a musical essay acquired a PMID.
    // Accept the record only when it carries the DOI that was asked for.
    if (!pubmed_record_has_doi($xml, $doi)) return null;

    if (!preg_match_all('~<AbstractText[^>]*>(.*?)</AbstractText>~s', $xml, $m)) return null;

    $parts = [];
    foreach ($m[0] as $i => $whole) {
        $label = '';
        if (preg_match('~Label="([^"]+)"~', $whole, $lm)) $label = ucfirst(strtolower($lm[1])) . ': ';
        $parts[] = $label . clean_text(strip_tags($m[1][$i]));
    }
    $abstract = trim(implode(' ', $parts));
    if ($abstract === '') return null;

    return ['abstract' => $abstract, 'pmid' => $pmid];
}

/** True when the PubMed record's own DOI is the one we searched for. */
function pubmed_record_has_doi(string $xml, string $doi): bool
{
    if (!preg_match_all('~<ArticleId[^>]*IdType="doi"[^>]*>(.*?)</ArticleId>~is', $xml, $m)) return false;
    $want = strtolower(trim($doi));
    foreach ($m[1] as $found) {
        if (strtolower(trim(strip_tags($found))) === $want) return true;
    }
    return false;
}

// ---------------------------------------------------------------- helpers

function http_get(string $url): ?string
{
    $ua = TOOL_NAME . ' (mailto:' . MAILTO . ')';

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 12,   // keeps a dead network from stalling a page load
            CURLOPT_USERAGENT      => $ua,
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ($body !== false && $code >= 200 && $code < 300) ? $body : null;
    }

    if (ini_get('allow_url_fopen')) {
        $ctx  = stream_context_create(['http' => ['timeout' => 12, 'header' => "User-Agent: {$ua}\r\n"]]);
        $body = @file_get_contents($url, false, $ctx);
        return $body === false ? null : $body;
    }
    return null;
}

function has_owner(array $authors): bool
{
    foreach ($authors as $name) {
        if (stripos($name, OWNER_SURNAME) !== false) return true;
    }
    return false;
}

function clean_text(string $s): string
{
    $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = preg_replace('/\s+/u', ' ', $s);
    return trim($s);
}

function clean_abstract(string $s): string
{
    $s = preg_replace('~</(p|sec|title)>~i', ' ', $s);
    $s = strip_tags($s);
    $s = clean_text($s);
    $s = preg_replace('/^\s*Abstract[:.]?\s*/i', '', $s);
    return $s;
}
