<?php
require_once __DIR__ . '/db.php';

// Optional: only extract_pdf_text() (via smalot/pdfparser) needs this --
// guarded with file_exists so a fresh clone that hasn't run
// `composer install` yet still runs fine, just without PDF text
// extraction (extract_pdf_text() itself degrades to '' when the class
// isn't loaded, same as any other fetch that came up empty).
if (file_exists(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
}

/**
 * Per-IP request throttle — runs before any page does its own (potentially
 * expensive) queries, since functions.php is the first require in every
 * entry point. This protects the server itself, not just the traffic
 * numbers: a UA-spoofing scraper logged 135 requests in ~10 seconds on
 * 2026-07-31, each one a full page render (item listing, tag joins, etc.)
 * — on shared hosting that's real load, and enough of it can trip the
 * host's own resource limits and 508 the whole site for everyone, not just
 * the offender. record_page_view()'s 1/sec log-dedup only fixed the
 * *reported numbers*; this fixes the actual load.
 *
 * No APCu on this host (checked), so this is a small DB-backed fixed-
 * window counter — one cheap read+write per request, negligible next to
 * an actual page's own queries. Deliberately independent of the
 * daily-rotating analytics visitor_hash (that one's for anonymity; this
 * one just needs a stable per-IP key for the duration of one window).
 */
function enforce_request_rate_limit(int $maxRequests = 20, int $windowSeconds = 10): void {
    if (PHP_SAPI === 'cli') return; // never gate cron/CLI invocations (harvest.php, discover.php)
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if ($ip === '') return;

    $salt = defined('APP_SECRET') ? APP_SECRET : 'no-secret';
    $key = hash('sha256', $ip . $salt . 'throttle');

    try {
        $pdo = db();

        // No cron for this table, so it never gets cleaned up on its own —
        // 1-in-200 odds per request is cheap and keeps it bounded to
        // recently-active IPs without a dedicated maintenance job.
        if (random_int(1, 200) === 1) {
            $pdo->exec('DELETE FROM request_throttle WHERE window_start < DATE_SUB(NOW(), INTERVAL 1 HOUR)');
        }

        $stmt = $pdo->prepare('SELECT window_start, request_count FROM request_throttle WHERE throttle_key = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetch();

        $windowExpired = !$row || strtotime($row['window_start']) <= time() - $windowSeconds;
        if ($windowExpired) {
            $pdo->prepare(
                'INSERT INTO request_throttle (throttle_key, window_start, request_count) VALUES (?, NOW(), 1)
                 ON DUPLICATE KEY UPDATE window_start = NOW(), request_count = 1'
            )->execute([$key]);
            return;
        }

        $newCount = (int)$row['request_count'] + 1;
        $pdo->prepare('UPDATE request_throttle SET request_count = ? WHERE throttle_key = ?')->execute([$newCount, $key]);

        if ($newCount > $maxRequests) {
            http_response_code(429);
            header('Retry-After: ' . $windowSeconds);
            header('Content-Type: text/plain; charset=UTF-8');
            echo "Too many requests — please slow down.";
            exit;
        }
    } catch (Throwable $e) {
        // A throttle-table hiccup must never take the whole site down —
        // fail open rather than blocking legitimate traffic on a DB blip.
        return;
    }
}
enforce_request_rate_limit();

const HARVEST_USER_AGENT_BASE = 'ResHubBot/1.0 (+personal research catalog; respects robots.txt)';
define('HARVEST_USER_AGENT', HARVEST_USER_AGENT_BASE . (defined('CONTACT_EMAIL') && CONTACT_EMAIL !== 'you@example.com' ? '; contact: ' . CONTACT_EMAIL : ''));

/**
 * IP -> country/region/city via ip-api.com's free tier (no key, HTTP only,
 * 45 req/min). Short timeout so a slow/down geo API can't stall a page
 * load by more than a beat — on any failure this just returns null and the
 * page view is still recorded without a location. The IP passed in is
 * never persisted by the caller; only the resolved names are stored.
 * Was 2s; bumped to 3s to catch more genuinely-slow-but-successful lookups
 * (this only runs once per visitor per day, via geo_cache, so the extra
 * second of worst-case latency is rare and cheap).
 */
function geolocate_ip(string $ip): ?array {
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return null; // private/loopback/reserved — nothing to look up (local dev, etc.)
    }
    $ch = curl_init("http://ip-api.com/json/{$ip}?fields=status,country,regionName,city,lat,lon");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 3,
        // This one matters even more than the others -- it runs inline on
        // every public page view (record_page_view()), not a background
        // batch, so a hang here would stall real visitors' page loads.
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_USERAGENT => 'ResHub/1.0',
    ]);
    $body = curl_exec($ch);
    curl_close($ch);
    if (!$body) return null;
    $data = json_decode($body, true);
    if (!is_array($data) || ($data['status'] ?? '') !== 'success') return null;
    return [
        'country' => $data['country'] ?? null,
        'region' => $data['regionName'] ?? null,
        'city' => $data['city'] ?? null,
        'lat' => $data['lat'] ?? null,
        'lon' => $data['lon'] ?? null,
    ];
}

/**
 * MVP page-view logging — deliberately small (per explicit instruction:
 * build minimal, keep only if it proves useful, stall further effort
 * otherwise). Called from header.php, public pages only (admin's own
 * usage while logged in isn't visitor traffic). No raw IP stored — see
 * page_views table comment in sql/schema.sql for the hashing rationale.
 * Best-effort bot filtering by User-Agent; not airtight, not the point —
 * this is for a rough sense of traffic, not ad-tech-grade analytics.
 */
function record_page_view(): void {
    // Owner's own devices opt out via a persistent cookie (see notrack.php)
    // rather than IP allowlisting — mobile carrier IPs rotate constantly
    // and a laptop's IP changes across networks, so IP-based exclusion
    // wouldn't hold up in practice.
    if (!empty($_COOKIE['reshub_notrack'])) {
        return;
    }

    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    if ($ua === '' || preg_match('/bot|crawl|spider|slurp|facebookexternalhit|whatsapp|preview/i', $ua)) {
        return;
    }

    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $itemId = null;
    if ($path === '/item.php' && isset($_GET['id'])) {
        $itemId = (int) $_GET['id'];
    }

    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $salt = defined('APP_SECRET') ? APP_SECRET : 'no-secret';
    $visitorHash = hash('sha256', $ip . $salt . date('Y-m-d'));

    $referrerHost = null;
    if (!empty($_SERVER['HTTP_REFERER'])) {
        $refHost = parse_url($_SERVER['HTTP_REFERER'], PHP_URL_HOST);
        // Don't credit ourselves as a "referrer" for internal navigation.
        if ($refHost && $refHost !== ($_SERVER['HTTP_HOST'] ?? '')) {
            $referrerHost = mb_strimwidth($refHost, 0, 255, '');
        }
    }

    try {
        // UA-string bot filtering isn't airtight (confirmed: a scraper
        // logged 135 requests in ~10 seconds — physically impossible for a
        // human — using a UA that didn't match the bot regex above). This
        // catches that regardless of what UA is sent: no real visitor loads
        // pages faster than one per second, sustained.
        $recent = db()->prepare(
            'SELECT 1 FROM page_views WHERE visitor_hash = ? AND viewed_at >= DATE_SUB(NOW(), INTERVAL 1 SECOND) LIMIT 1'
        );
        $recent->execute([$visitorHash]);
        if ($recent->fetch()) {
            return;
        }

        db()->prepare(
            'INSERT INTO page_views (path, item_id, visitor_hash, referrer_host) VALUES (?, ?, ?, ?)'
        )->execute([mb_strimwidth($path, 0, 255, ''), $itemId, $visitorHash, $referrerHost]);

        // One geo lookup per unique visitor per day — geo_cache is keyed by
        // the same rotating hash, so repeat page views from the same
        // visitor today skip the network call entirely.
        $cached = db()->prepare('SELECT 1 FROM geo_cache WHERE visitor_hash = ?');
        $cached->execute([$visitorHash]);
        if (!$cached->fetch()) {
            $geo = geolocate_ip($ip);
            db()->prepare(
                'INSERT IGNORE INTO geo_cache (visitor_hash, country, region, city, lat, lon) VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                $visitorHash, $geo['country'] ?? null, $geo['region'] ?? null, $geo['city'] ?? null,
                $geo['lat'] ?? null, $geo['lon'] ?? null,
            ]);
        }
    } catch (Throwable $e) {
        // Never let analytics logging break an actual page load.
    }
}

/**
 * A public search returned nothing. Queue it so the next harvest run(s)
 * can try it as a one-off keyword search across the API sources — see
 * harvest_search_misses() in harvester.php. Dedup by lowercased query via
 * query_hash; repeats just bump search_count, which the harvester uses to
 * prioritize the most-requested misses first.
 */
/**
 * Language-agnostic gibberish/non-query filter for record_search_miss() --
 * confirmed on production (2026-12-20): sampling search_misses, ~60% of
 * entries were bare arXiv category-code fragments leaking in from tag-pill
 * clicks on specialized arXiv tags ("cs cr", "astro ph he", "cond mat supr
 * con", "eess sy") rather than real search intent, wasting harvester API
 * calls on lookups that could never find anything. Every check here is
 * structural (length, repetition, token shape), not a dictionary or
 * language-specific rule, except the vowel check, which only ever applies
 * to a query that's pure ASCII Latin letters -- it never penalizes
 * non-Latin scripts (Arabic, CJK, Cyrillic, Devanagari, ...) or accented
 * Latin text, so it can't be the reason a legitimate non-English query
 * gets rejected.
 */
function looks_like_gibberish_query(string $q): bool {
    $tokens = preg_split('/\s+/u', trim($q)) ?: [];
    $tokens = array_filter($tokens, fn($t) => $t !== '');
    if (!$tokens) return true;

    // Spam/keyboard-mash: any token that's the same character repeated 4+
    // times ("aaaa", "!!!!", "....").
    foreach ($tokens as $t) {
        if (preg_match('/(.)\1{3,}/u', $t)) return true;
    }

    // Known arXiv top-level archive names followed by short subfield
    // codes -- "astro ph he", "cs cr", "cond mat supr con", "q fin st".
    // This is the dominant pattern confirmed in production sampling.
    $arxivArchives = ['astro', 'cond', 'cs', 'econ', 'eess', 'gr', 'hep', 'math', 'nlin', 'nucl', 'physics', 'q', 'quant', 'stat'];
    if (count($tokens) <= 4 && in_array(mb_strtolower($tokens[0]), $arxivArchives, true)) {
        $restShort = true;
        foreach (array_slice($tokens, 1) as $t) {
            if (mb_strlen($t) > 6) { $restShort = false; break; }
        }
        if ($restShort) return true;
    }

    // Abbreviation/acronym soup, language-agnostic: every token is <=2
    // characters and there's more than one of them ("cs cr", "ab cd ef").
    if (count($tokens) > 1 && !array_filter($tokens, fn($t) => mb_strlen($t) > 2)) {
        return true;
    }

    // Mostly digits/punctuation rather than actual words.
    $joined = implode('', $tokens);
    $alpha = preg_replace('/[^\pL]/u', '', $joined);
    if (mb_strlen($joined) > 0 && mb_strlen($alpha) / mb_strlen($joined) < 0.4) {
        return true;
    }

    // English-consonant-soup check -- deliberately scoped to pure-ASCII-
    // Latin queries only (a query containing any non a-z/A-Z/space/
    // punctuation character skips this entirely), so it can never flag a
    // non-English/non-Latin-script query as gibberish for lacking an
    // English vowel.
    if (preg_match('/^[a-zA-Z\s\'-]+$/', $q)) {
        $hasVowelWord = false;
        foreach ($tokens as $t) {
            if (mb_strlen($t) >= 3 && preg_match('/[aeiouAEIOU]/', $t)) { $hasVowelWord = true; break; }
        }
        if (!$hasVowelWord) return true;
    }

    return false;
}

function record_search_miss(string $q): void {
    $q = trim(mb_strimwidth($q, 0, 255, ''));
    if ($q === '' || looks_like_gibberish_query($q)) return;
    $hash = hash('sha256', mb_strtolower($q));
    try {
        db()->prepare(
            'INSERT INTO search_misses (query, query_hash) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE search_count = search_count + 1, last_searched_at = NOW()'
        )->execute([$q, $hash]);
    } catch (Throwable $e) {
        // Never let this break the search page itself.
    }
}

/**
 * Every search-bar keyword submission, hit or miss — see search_log's
 * schema comment for how this differs from record_search_miss() above
 * (that one dedups/counts and exists to drive harvesting; this one is a
 * plain visibility log of what people actually search for).
 */
function record_search_log(string $q, int $resultCount): void {
    $q = trim(mb_strimwidth($q, 0, 255, ''));
    if ($q === '') return;
    try {
        db()->prepare('INSERT INTO search_log (query, result_count) VALUES (?, ?)')
            ->execute([$q, $resultCount]);
    } catch (Throwable $e) {
        // Never let this break the search page itself.
    }
}

/**
 * Builds MySQL BOOLEAN MODE AGAINST() candidates for a query, strictest
 * first, so index.php can try each in turn and use the first one that
 * actually finds something. A flat OR of every word let a single ordinary
 * word (e.g. "elements" in "periodic table elements") match a completely
 * unrelated document just because boolean mode's default is OR between
 * terms -- so this prefers the closest interpretation available instead
 * of jumping straight to the loosest one. But the loose OR tier is still
 * the last resort, not dropped: coming back with nothing is worse than a
 * loose-but-labeled-as-such match, since a genuine zero also queues a
 * harvest search behind the scenes -- the visitor shouldn't have to wait
 * for that when today's catalog already has *something* related.
 *
 *  1. The exact phrase (2+ words only) -- words together, in order.
 *  2. Every word required (each with a trailing wildcard, so a partial/
 *     prefix form still counts -- e.g. "chem" matches "chemistry").
 *  3. Any word at all (same wildcarding) -- the broadest tier, only used
 *     when neither stricter tier finds anything.
 *
 * Boolean-mode operator characters in the raw query (+-<>()~*"@) are
 * stripped from each word first, so user input can't form its own (or a
 * broken) boolean expression -- a query-syntax concern, not a security
 * one (every candidate is still passed as a bound parameter).
 */
function search_match_candidates(string $q): array {
    $words = array_values(array_filter(array_map(
        fn($w) => preg_replace('/[+\-<>()~*"@]+/', '', $w),
        preg_split('/\s+/', trim($q))
    ), fn($w) => $w !== ''));

    if (!$words) {
        return [];
    }

    $candidates = [];
    if (count($words) > 1) {
        $candidates[] = '"' . implode(' ', $words) . '"';
        $candidates[] = implode(' ', array_map(fn($w) => '+' . $w . '*', $words));
    }
    $candidates[] = implode(' ', array_map(fn($w) => $w . '*', $words));
    return $candidates;
}

/**
 * Last-resort search tier for when every search_match_candidates() tier
 * (exact phrase, all-words, any-word — all via MySQL FULLTEXT) comes up
 * empty. A plain substring LIKE across the same 4 columns, unlike
 * FULLTEXT, doesn't depend on word-boundary tokenization at all — matters
 * most for scripts without whitespace between words (Chinese, Japanese,
 * ...), where MySQL's default (non-ngram) FULLTEXT parser effectively
 * indexes a whole run of CJK characters as one giant token, so a wildcard
 * match only succeeds when the query happens to align with the very
 * start of that token (confirmed against a real MySQL instance: a query
 * matching a title's opening characters matched, the identical text a few
 * characters further in did not). LIKE '%...%' has no such requirement,
 * at the cost of a full-table scan — acceptable since callers only reach
 * this after every cheaper, indexed tier has already failed, not on the
 * common path where FULLTEXT already found something.
 *
 * Returns null (not tried, or found nothing) or ['clause' => ..., 'params' => [...]]
 * ready to merge into the caller's own $where/$params arrays. Runs its
 * own COUNT check internally (same shape as index.php's per-tier check)
 * so callers don't have to duplicate that query-building logic.
 */
function search_substring_fallback(string $q, array $where, array $params, string $joinClause): ?array {
    $q = trim($q);
    if ($q === '') return null;

    // Escape LIKE's own wildcard characters in the user's query so a
    // literal "%" or "_" typed by a visitor doesn't act as a wildcard --
    // this is a correctness fix (avoid over-broad matches), not a security
    // one, same as search_match_candidates()' operator-stripping already
    // isn't security-motivated (every value here is still a bound param).
    $escaped = addcslashes($q, '\\%_');
    $likeParam = '%' . $escaped . '%';

    $clause = '(i.title LIKE ? ESCAPE \'\\\\\' OR i.authors LIKE ? ESCAPE \'\\\\\' OR i.abstract LIKE ? ESCAPE \'\\\\\' OR i.notes LIKE ? ESCAPE \'\\\\\')';
    $likeParams = [$likeParam, $likeParam, $likeParam, $likeParam];

    $testWhere = array_merge($where, [$clause]);
    $testWhereClause = ' WHERE ' . implode(' AND ', $testWhere);
    $stmt = db()->prepare("SELECT COUNT(DISTINCT i.id) FROM items i{$joinClause}{$testWhereClause}");
    $stmt->execute(array_merge($params, $likeParams));
    if ((int) $stmt->fetchColumn() === 0) {
        return null;
    }

    return ['clause' => $clause, 'params' => $likeParams];
}

/**
 * Direct search links on other free/open portals, for when we genuinely
 * have nothing yet — a positive next step instead of a dead end while the
 * queued search above waits for the next harvest run.
 */
function external_search_portals(string $q): array {
    $enc = urlencode($q);
    return [
        'Google Scholar' => "https://scholar.google.com/scholar?q={$enc}",
        'Semantic Scholar' => "https://www.semanticscholar.org/search?q={$enc}&sort=relevance",
        'OpenAlex' => "https://openalex.org/works?search={$enc}",
        'arXiv' => "https://arxiv.org/search/?query={$enc}&searchtype=all",
        'PubMed' => "https://pubmed.ncbi.nlm.nih.gov/?term={$enc}",
        'CORE' => "https://core.ac.uk/search?q={$enc}",
        'BASE' => "https://www.base-search.net/Search/Results?lookfor={$enc}",
    ];
}

function get_traffic_summary(): array {
    $windows = ['today' => 'CURDATE()', 'last_7_days' => 'DATE_SUB(NOW(), INTERVAL 7 DAY)', 'last_30_days' => 'DATE_SUB(NOW(), INTERVAL 30 DAY)'];
    $summary = [];
    foreach ($windows as $key => $since) {
        $row = db()->query(
            "SELECT COUNT(*) AS views, COUNT(DISTINCT visitor_hash) AS unique_visitors
             FROM page_views WHERE viewed_at >= {$since}"
        )->fetch();
        $summary[$key] = ['views' => (int) $row['views'], 'unique_visitors' => (int) $row['unique_visitors']];
    }

    $summary['top_pages'] = db()->query(
        "SELECT path, COUNT(*) AS views FROM page_views
         WHERE viewed_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
         GROUP BY path ORDER BY views DESC LIMIT 10"
    )->fetchAll();

    $summary['top_items'] = db()->query(
        "SELECT pv.item_id, i.title, COUNT(*) AS views FROM page_views pv
         JOIN items i ON i.id = pv.item_id
         WHERE pv.viewed_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) AND pv.item_id IS NOT NULL
         GROUP BY pv.item_id ORDER BY views DESC LIMIT 10"
    )->fetchAll();

    $summary['top_referrers'] = db()->query(
        "SELECT referrer_host, COUNT(*) AS views FROM page_views
         WHERE viewed_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) AND referrer_host IS NOT NULL
         GROUP BY referrer_host ORDER BY views DESC LIMIT 10"
    )->fetchAll();

    $summary['top_locations'] = db()->query(
        "SELECT g.country, g.region, g.city, COUNT(*) AS views, COUNT(DISTINCT pv.visitor_hash) AS unique_visitors
         FROM page_views pv
         JOIN geo_cache g ON g.visitor_hash = pv.visitor_hash
         WHERE pv.viewed_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) AND g.country IS NOT NULL
         GROUP BY g.country, g.region, g.city
         ORDER BY views DESC LIMIT 20"
    )->fetchAll();

    return $summary;
}

/**
 * Visit counts grouped by rounded lat/lon (2 decimals, ~1.1km -- was 1
 * decimal/~11km, widened per feedback that too many distinct visitors were
 * merging into too few dots) so exact-duplicate coordinates (the geo API
 * only gives city-level precision to begin with, so same-city visitors
 * often share identical lat/lon already) still collapse into one dot, but
 * nearby-yet-different cities no longer do.
 *
 * $window is 'all', 'today', or a specific 'YYYY-MM-DD' date -- validated
 * against a strict format so it's safe to interpolate directly (bound
 * params can't be used for a dynamic WHERE-vs-no-WHERE shape here without
 * two near-duplicate query strings; the regex check is the guard instead).
 */
function get_traffic_map_points(string $window): array {
    if ($window === 'today') {
        $since = 'WHERE pv.viewed_at >= CURDATE()';
    } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $window) === 1) {
        $day = db()->quote($window);
        $since = "WHERE pv.viewed_at >= {$day} AND pv.viewed_at < DATE_ADD({$day}, INTERVAL 1 DAY)";
    } else {
        $since = '';
    }
    return db()->query(
        "SELECT ROUND(g.lat, 2) AS lat, ROUND(g.lon, 2) AS lon,
                MAX(g.city) AS city, MAX(g.country) AS country,
                COUNT(*) AS views, COUNT(DISTINCT pv.visitor_hash) AS unique_visitors
         FROM page_views pv
         JOIN geo_cache g ON g.visitor_hash = pv.visitor_hash
         {$since}
         " . ($since !== '' ? 'AND' : 'WHERE') . " g.lat IS NOT NULL AND g.lon IS NOT NULL
         GROUP BY ROUND(g.lat, 2), ROUND(g.lon, 2)
         ORDER BY views DESC"
    )->fetchAll();
}

/** Every distinct calendar day (UTC) that has at least one page view, newest first -- for the map's day picker. */
function get_traffic_days(): array {
    return array_column(
        db()->query('SELECT DISTINCT DATE(viewed_at) AS d FROM page_views ORDER BY d DESC')->fetchAll(),
        'd'
    );
}

/**
 * Renders traffic points as dots over assets/world-map.svg (CC BY-SA 3.0,
 * Al MacDonald / Fritz Lekschas — see the file's own <desc> for full
 * attribution). Uses a linear equirectangular fit calibrated against that
 * specific file's coordinate space (derived from known reference points,
 * e.g. UK/Australia bounding-box centers) — not a general lat/lon formula,
 * only valid for this exact SVG's viewBox.
 */
function latlon_to_map_xy(float $lat, float $lon): array {
    $x = 2.3289 * $lon + 406.446;
    $y = -3.0583 * $lat + 547.114;
    // Clamp to the map's own viewBox so a stray/erroneous coordinate can't
    // draw a dot floating off in blank space outside the artwork.
    $x = max(30.767, min(814.844, $x));
    $y = max(241.591, min(700.218, $y));
    return [$x, $y];
}

function render_world_map(array $points, string $domId): string {
    if (!$points) {
        return '<p class="muted">No geolocated visits yet.</p>';
    }
    $maxViews = max(array_column($points, 'views'));
    $dots = '';
    foreach ($points as $p) {
        if ($p['lat'] === null || $p['lon'] === null) continue;
        [$x, $y] = latlon_to_map_xy((float)$p['lat'], (float)$p['lon']);
        // Log scaling -- was sqrt, still let one location's dot visually
        // dominate the map when its view count was far above everywhere
        // else (a 10-100x gap only shrinks to ~3-10x under sqrt). Log
        // compresses that gap much further while still keeping every dot
        // strictly ordered by view count.
        $r = 2.5 + 6 * log($p['views'] + 1) / log($maxViews + 1);
        $label = trim(($p['city'] ?? '') . ', ' . ($p['country'] ?? ''), ', ');
        $tip = sprintf('%s: %d view%s', $label ?: 'Unknown', (int)$p['views'], (int)$p['views'] === 1 ? '' : 's');
        // data-tip drives a custom JS tooltip below — native SVG <title>
        // tooltips are unreliable across browsers (delayed, sometimes don't
        // fire at all through a CSS transform like the zoom control uses).
        $dots .= sprintf(
            '<circle cx="%.2f" cy="%.2f" r="%.2f" class="geo-dot" data-tip="%s"></circle>',
            $x, $y, $r, h($tip)
        );
    }
    // Zoom via CSS transform: scale on a fixed-px-width inner wrap, inside a
    // scrolling viewport — no map/JS library. Panning is drag-to-scroll
    // (Pointer Events move viewport.scrollLeft/Top directly) since relying
    // on the native scrollbars alone made the map feel stuck growing only
    // toward the top-left corner as it zoomed.
    return sprintf(
        '<div class="map-toolbar" data-map="%1$s">
            <button type="button" class="map-zoom-btn" data-zoom="-1" aria-label="Zoom out">&minus;</button>
            <span class="map-zoom-level" id="%1$s-level">100%%</span>
            <button type="button" class="map-zoom-btn" data-zoom="1" aria-label="Zoom in">+</button>
            <button type="button" class="map-zoom-reset">Reset</button>
            <span class="map-hint muted">Drag to pan</span>
        </div>
        <div class="world-map-viewport" id="%1$s-viewport">
            <div class="world-map-wrap" id="%1$s-wrap">
                <img src="/assets/world-map.svg?v=%4$d" class="world-map-bg" alt="World map" width="784" height="459" loading="lazy" draggable="false">
                <svg class="world-map-dots" id="%1$s-dots" viewBox="30.767 241.591 784.077 458.627" preserveAspectRatio="xMidYMid meet" aria-hidden="true">%2$s</svg>
            </div>
            <div class="map-tooltip" id="%1$s-tooltip"></div>
        </div>
        <p class="muted map-credit">Map: Al MacDonald / Fritz Lekschas, CC BY-SA 3.0. Dot size ~ views, city-level precision.</p>
        <script>
        (function () {
            var id = %3$s;
            var wrap = document.getElementById(id + "-wrap");
            var viewport = document.getElementById(id + "-viewport");
            var level = document.getElementById(id + "-level");
            var dotsSvg = document.getElementById(id + "-dots");
            var tooltip = document.getElementById(id + "-tooltip");
            var toolbar = document.querySelector(\'.map-toolbar[data-map="\' + id + \'"]\');
            var zoom = 1;

            function apply() {
                wrap.style.transform = "scale(" + zoom + ")";
                level.textContent = Math.round(zoom * 100) + "%%";
            }
            function center() {
                viewport.scrollLeft = (wrap.offsetWidth * zoom - viewport.clientWidth) / 2;
                viewport.scrollTop = (wrap.offsetHeight * zoom - viewport.clientHeight) / 2;
            }

            toolbar.querySelectorAll(".map-zoom-btn").forEach(function (btn) {
                btn.addEventListener("click", function () {
                    zoom = Math.max(1, Math.min(4, zoom + parseFloat(btn.dataset.zoom) * 0.5));
                    apply();
                });
            });
            toolbar.querySelector(".map-zoom-reset").addEventListener("click", function () {
                zoom = 1;
                apply();
                center();
            });

            // Custom tooltip — native SVG <title> is unreliable across
            // browsers (delayed, sometimes silently doesn\'t fire, especially
            // through the CSS transform: scale() the zoom control applies).
            // Positioned relative to the viewport (not wrap) so it doesn\'t
            // get scaled along with the map at higher zoom levels.
            function positionTip(e) {
                var rect = viewport.getBoundingClientRect();
                tooltip.style.left = (e.clientX - rect.left + viewport.scrollLeft + 14) + "px";
                tooltip.style.top = (e.clientY - rect.top + viewport.scrollTop + 10) + "px";
            }
            dotsSvg.addEventListener("pointerover", function (e) {
                if (!e.target.classList || !e.target.classList.contains("geo-dot")) return;
                tooltip.textContent = e.target.getAttribute("data-tip") || "";
                tooltip.classList.add("visible");
                positionTip(e);
            });
            dotsSvg.addEventListener("pointermove", function (e) {
                if (!e.target.classList || !e.target.classList.contains("geo-dot")) return;
                positionTip(e);
            });
            dotsSvg.addEventListener("pointerout", function (e) {
                if (!e.target.classList || !e.target.classList.contains("geo-dot")) return;
                tooltip.classList.remove("visible");
            });

            // Drag-to-pan in any direction (mouse + touch via Pointer Events).
            var dragging = false, startX = 0, startY = 0, startLeft = 0, startTop = 0;
            viewport.addEventListener("pointerdown", function (e) {
                dragging = true;
                startX = e.clientX; startY = e.clientY;
                startLeft = viewport.scrollLeft; startTop = viewport.scrollTop;
                viewport.classList.add("dragging");
                viewport.setPointerCapture(e.pointerId);
                tooltip.classList.remove("visible");
            });
            viewport.addEventListener("pointermove", function (e) {
                if (!dragging) return;
                viewport.scrollLeft = startLeft - (e.clientX - startX);
                viewport.scrollTop = startTop - (e.clientY - startY);
            });
            function endDrag() {
                dragging = false;
                viewport.classList.remove("dragging");
            }
            viewport.addEventListener("pointerup", endDrag);
            viewport.addEventListener("pointercancel", endDrag);

            apply();
            center();
        })();
        </script>',
        h($domId), $dots, json_encode($domId), filemtime(__DIR__ . '/../assets/world-map.svg')
    );
}

function slugify(string $text): string {
    $text = strtolower(trim($text));
    $text = preg_replace('/[^a-z0-9]+/', '-', $text);
    return trim($text, '-');
}

function h(?string $s): string {
    return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');
}

/**
 * Get or create tag ids for a comma-separated tag string, and return the ids.
 */
function resolve_tag_ids(string $tagsCsv): array {
    $names = array_filter(array_map('trim', explode(',', $tagsCsv)));
    $ids = [];
    $pdo = db();
    foreach ($names as $name) {
        if ($name === '') continue;
        $slug = slugify($name);
        if ($slug === '') continue;
        $stmt = $pdo->prepare('SELECT id FROM tags WHERE slug = ?');
        $stmt->execute([$slug]);
        $row = $stmt->fetch();
        if ($row) {
            $ids[] = (int)$row['id'];
        } else {
            $ins = $pdo->prepare('INSERT INTO tags (name, slug) VALUES (?, ?)');
            $ins->execute([$name, $slug]);
            $ids[] = (int)$pdo->lastInsertId();
        }
    }
    return array_unique($ids);
}

/**
 * Deletes any of the given tag ids that no longer have any item associated
 * with them -- the counterpart to every place an item-tag association gets
 * removed (an item deleted, a tag reconciled away, a typo corrected).
 * Without this, `tags` rows never get cleaned up on their own (there was
 * no code path that ever did), and orphaned 0-item tags accumulate
 * silently and show up in tags.php right alongside real ones.
 *
 * Scoped to specific candidate ids (not a blanket "check every tag in the
 * table" sweep) so this stays cheap enough to call immediately, every
 * time, right at the point of removal -- not deferred to a periodic
 * batch job that would leave orphans sitting around in the meantime.
 */
function prune_orphaned_tags(array $tagIds): int {
    $tagIds = array_values(array_unique(array_filter(array_map('intval', $tagIds))));
    if (!$tagIds) return 0;
    $placeholders = implode(',', array_fill(0, count($tagIds), '?'));
    $stmt = db()->prepare(
        "DELETE FROM tags WHERE id IN ({$placeholders})
         AND id NOT IN (SELECT DISTINCT tag_id FROM item_tags)"
    );
    $stmt->execute($tagIds);
    return $stmt->rowCount();
}

/**
 * Self-migrating -- adds item_tags.rank (1 = primary subject, 2 =
 * secondary, NULL = any other tag: arXiv categories, Crossref/OpenAlex
 * subjects, manual tags). Same pattern as every other ensure_*() column
 * migration in this file. 2026-12-19: added alongside classify_subjects()
 * returning best-match-first instead of an unordered set, so an item's
 * strongest and second-strongest keyword match can be recorded as such
 * rather than just folded into one undifferentiated tag pile.
 */
function ensure_item_tags_rank_column(): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;

    if (get_setting('item_tags_rank_migrated', '') === '1') {
        return;
    }

    $exists = (int) db()->query(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'item_tags' AND column_name = 'rank'"
    )->fetchColumn();
    if ($exists === 0) {
        db()->exec('ALTER TABLE item_tags ADD COLUMN `rank` TINYINT UNSIGNED DEFAULT NULL');
    }
    set_setting('item_tags_rank_migrated', '1');
}

/**
 * $rankByTagId (optional): tag_id => 1 (primary) or 2 (secondary) for any
 * of the ids in $tagIds; every id not present gets rank NULL. Callers that
 * don't care about primary/secondary (manual admin edits, etc.) just omit
 * it, same behavior as before this parameter existed.
 */
function set_item_tags(int $itemId, array $tagIds, array $rankByTagId = []): void {
    ensure_item_tags_rank_column();
    $pdo = db();
    $oldStmt = $pdo->prepare('SELECT tag_id FROM item_tags WHERE item_id = ?');
    $oldStmt->execute([$itemId]);
    $oldTagIds = array_column($oldStmt->fetchAll(), 'tag_id');

    $pdo->prepare('DELETE FROM item_tags WHERE item_id = ?')->execute([$itemId]);
    $stmt = $pdo->prepare('INSERT INTO item_tags (item_id, tag_id, `rank`) VALUES (?, ?, ?)');
    foreach ($tagIds as $tagId) {
        $stmt->execute([$itemId, $tagId, $rankByTagId[$tagId] ?? null]);
    }

    // Only tags this item dropped can possibly have been orphaned by this
    // call -- ones it kept or newly gained obviously still have >=1 item.
    $dropped = array_diff($oldTagIds, $tagIds);
    if ($dropped) {
        prune_orphaned_tags($dropped);
    }
}

/**
 * Deletes an item and prunes any of its tags that are now orphaned as a
 * result -- item_tags rows cascade automatically via the FK, but that
 * alone never removes the `tags` row itself. Every item-deletion call
 * site should go through this instead of a bare `DELETE FROM items`, or
 * a tag whose only item just got removed sits around as an orphan forever.
 */
function delete_item(int $itemId): void {
    $tagIds = array_column(get_item_tags($itemId), 'id');
    db()->prepare('DELETE FROM items WHERE id = ?')->execute([$itemId]);
    if ($tagIds) {
        prune_orphaned_tags($tagIds);
    }
}

/**
 * Primary (rank=1), then secondary (rank=2), then everything else
 * alphabetically -- so a caller that just wants "the subject" can take
 * $tags[0] without a separate query, while callers that want the full
 * tag list (same as before this function gained ranking) still get one,
 * just with the two ranked ones pinned to the front instead of wherever
 * they'd fall alphabetically.
 */
function get_item_tags(int $itemId): array {
    ensure_item_tags_rank_column();
    $stmt = db()->prepare(
        'SELECT t.id, t.name, t.slug, it.rank FROM tags t
         JOIN item_tags it ON it.tag_id = t.id
         WHERE it.item_id = ? ORDER BY (it.rank IS NULL), it.rank, t.name'
    );
    $stmt->execute([$itemId]);
    return $stmt->fetchAll();
}

/**
 * Every distinct source_name with a successful item in the catalog —
 * i.e. every source we've actually pulled content from, not just the 6
 * core API mechanisms that do the pulling. Matches the "Sources" count in
 * get_catalog_summary() exactly (both count DISTINCT source_name on items).
 */
/**
 * No publisher-homepage URL is ever harvested or stored — source_name is a
 * free-text string from the API (Crossref's publisher field, OpenAlex's
 * host org, etc.), not a URL. Linking to a specific harvested item's deep
 * URL was tried and rejected — those rot (a repository reorganizes, an
 * item page moves) even when the site itself is fine. Deriving just the
 * site root (scheme://host/) from a real harvested URL is far more
 * durable: homepages essentially never go dead the way a specific deep
 * link can. For DOI-resolved sources this yields https://doi.org/ (all of
 * them share that host) — less specific, but truthful and never broken,
 * rather than guessing an individual publisher's actual domain.
 */
function all_contributing_sources(): array {
    $rows = db()->query(
        "SELECT i.source_name, COUNT(*) AS item_count,
                SUBSTRING_INDEX(GROUP_CONCAT(i.url ORDER BY i.added_at DESC), ',', 1) AS sample_url
         FROM items i
         WHERE i.source_name IS NOT NULL AND i.content_type = 'research'
         GROUP BY i.source_name
         ORDER BY item_count DESC, i.source_name ASC"
    )->fetchAll();

    foreach ($rows as &$row) {
        $parts = $row['sample_url'] ? parse_url($row['sample_url']) : null;
        $row['homepage_url'] = ($parts && !empty($parts['scheme']) && !empty($parts['host']))
            ? "{$parts['scheme']}://{$parts['host']}/"
            : null;
    }
    return $rows;
}

/**
 * Sites the crawler gave up on for good (see SEED_PERMANENT_DISABLE_CYCLES
 * in harvester.php — 7 consecutive block cycles with zero successes
 * between them). Shown publicly on Credits rather than just silently
 * dropped: the crawler can't get in, but a human still can, so the link
 * stays available for direct searching.
 */
function permanently_blocked_seeds(): array {
    return db()->query(
        "SELECT url, host, block_cycles FROM seed_urls
         WHERE permanently_disabled = 1
         ORDER BY host ASC"
    )->fetchAll();
}

/** Every existing tag name, for datalist autocomplete on free-text tag inputs (add.php, edit.php). */
function all_tag_names(): array {
    return array_column(db()->query('SELECT name FROM tags ORDER BY name ASC')->fetchAll(), 'name');
}

function all_tags_with_counts(string $contentType = 'research'): array {
    $stmt = db()->prepare(
        "SELECT t.id, t.name, t.slug, COUNT(i.id) AS item_count
         FROM tags t
         LEFT JOIN item_tags it ON it.tag_id = t.id
         LEFT JOIN items i ON i.id = it.item_id AND i.content_type = ?
         GROUP BY t.id
         ORDER BY t.name"
    );
    $stmt->execute([$contentType]);
    return $stmt->fetchAll();
}

/**
 * Admin-only visibility into sweep_backlog_batch()'s cursor position --
 * added because a full-catalog backfill pass (re-running the primary/
 * secondary subject classifier over every item) can take hours, and
 * there was previously no way to tell it was still working versus stuck.
 */
function get_sweep_progress(): array {
    $cursor = (int) get_setting('sweep_cursor_v1', '0');
    $maxId = (int) db()->query('SELECT MAX(id) FROM items')->fetchColumn();
    $general = (int) db()->query(
        "SELECT COUNT(DISTINCT i.id) FROM items i
         JOIN item_tags it ON it.item_id = i.id
         JOIN tags t ON t.id = it.tag_id
         WHERE t.slug = 'general'"
    )->fetchColumn();
    return [
        'cursor' => $cursor,
        'max_id' => $maxId,
        'percent' => $maxId > 0 ? round(min($cursor, $maxId) / $maxId * 100, 1) : 0.0,
        'general_count' => $general,
    ];
}

function get_catalog_summary(): array {
    return [
        'total_items' => (int) db()->query("SELECT COUNT(*) FROM items WHERE content_type = 'research'")->fetchColumn(),
        'total_tags' => (int) db()->query('SELECT COUNT(*) FROM tags')->fetchColumn(),
        'total_sources' => (int) db()->query("SELECT COUNT(DISTINCT source_name) FROM items WHERE source_name IS NOT NULL AND content_type = 'research'")->fetchColumn(),
        'last_run' => db()->query('SELECT * FROM harvest_log ORDER BY started_at DESC LIMIT 1')->fetch() ?: null,
    ];
}

/**
 * Video harvesting (YouTube/Vimeo) is opt-in via config keys that may not
 * be set — until at least one video has actually been harvested, "By
 * Video" links to an empty page. Checked instead of just "is a key
 * configured" so the link only appears once there's real content, not the
 * moment a key is added but before the next harvest run has found anything.
 */
function has_video_content(): bool {
    return (bool) db()->query("SELECT 1 FROM items WHERE content_type = 'video' LIMIT 1")->fetchColumn();
}

// ---- Small key-value settings store (harvester state) -------------------

function get_setting(string $name, ?string $default = null): ?string {
    $stmt = db()->prepare('SELECT value FROM settings WHERE name = ?');
    $stmt->execute([$name]);
    $row = $stmt->fetch();
    return $row ? $row['value'] : $default;
}

function set_setting(string $name, string $value): void {
    db()->prepare(
        'INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)'
    )->execute([$name, $value]);
}

// ---- Item insertion (shared by manual add/edit and the harvester) -------

function url_hash(string $url): string {
    return hash('sha256', $url);
}

/**
 * Insert an item if its URL hasn't been seen before. Returns the item id,
 * or null if it was already present (dedup by url_hash) or the title is
 * junk (see is_junk_title() — checked here, centrally, so it applies
 * regardless of which source/path the item came through, not just the
 * crawler's own generic-HTML-metadata path).
 */
/**
 * Self-migrating, same pattern as ensure_subjects_table() -- adds
 * items.language (ISO 639, 2 or 3 letters depending on what the source
 * gives us -- <html lang> attributes and Crossref/OpenAlex are 2-letter,
 * PubMed's esummary is 3-letter, and there's no reason to force a
 * normalization table just to display a small badge) if it isn't there
 * yet. Guarded by a settings flag so the INFORMATION_SCHEMA check only
 * runs once, not on every insert.
 */
/**
 * items.translated_abstract_en -- a one-time-per-item cached English
 * translation of a non-English item's title+abstract, used to widen
 * classify_subjects() beyond the sparse foreign-language keyword lists in
 * includes/subjects.php. Confirmed on production (2026-12-20): non-English
 * items were landing in General at 2-5x the rate of English ones (e.g.
 * Spanish 82%, Arabic 95%, vs English ~20-38%) because most subjects only
 * have 1-3 foreign keyword variants per language against 5-12 English
 * ones -- translating first lets every item use the full English
 * vocabulary regardless of source language. Cached (not re-translated
 * every sweep pass) since the free translate endpoint used here has no
 * SLA and shouldn't be hit more than once per item.
 */
function ensure_items_translated_column(): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;

    if (get_setting('items_translated_migrated', '') === '1') {
        return;
    }

    $exists = (int) db()->query(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'items' AND column_name = 'translated_abstract_en'"
    )->fetchColumn();
    if ($exists === 0) {
        // NULL = never attempted, '' = attempted but translation failed/
        // unavailable (don't keep retrying a permanently-failing item every
        // sweep pass -- same NULL-vs-empty-string distinction as
        // items.language elsewhere in this file).
        db()->exec('ALTER TABLE items ADD COLUMN translated_abstract_en TEXT DEFAULT NULL');
    }
    set_setting('items_translated_migrated', '1');
}

/**
 * Free, keyless translation via Google's public (unofficial) translate
 * endpoint -- this is a free, self-updating catalog with no budget for a
 * paid translation API (DeepL/Cloud Translate), and this endpoint needs no
 * signup/key. Deliberately best-effort: returns null on any failure
 * (network error, non-200, empty response) rather than throwing, since a
 * failed translation should just leave classification running on the
 * original text as it already did before this existed, never block it.
 * Truncates input -- classify_subjects() only needs enough text to match
 * keywords against, not a complete/perfect translation, and the endpoint's
 * GET-based query string has practical length limits.
 */
function translate_to_english(string $text, string $lang): ?string {
    $text = trim(mb_substr($text, 0, 1800));
    if ($text === '') return null;
    $url = 'https://translate.googleapis.com/translate_a/single?client=gtx&sl='
        . urlencode($lang) . '&tl=en&dt=t&q=' . urlencode($text);
    $body = safe_http_get($url);
    if (!$body) return null;
    $decoded = json_decode($body, true);
    if (!is_array($decoded) || !isset($decoded[0]) || !is_array($decoded[0])) return null;
    $translated = '';
    foreach ($decoded[0] as $segment) {
        if (isset($segment[0]) && is_string($segment[0])) {
            $translated .= $segment[0];
        }
    }
    $translated = trim($translated);
    return $translated !== '' ? $translated : null;
}

/**
 * Returns a non-English item's cached English translation, translating and
 * caching it on first use if it hasn't been attempted yet. Returns null for
 * English/unknown-language items (nothing to translate) or on translation
 * failure -- callers should fall back to the original text in both cases,
 * same as before this existed.
 */
function get_or_build_translation(int $itemId, string $text, ?string $lang): ?string {
    if (!$lang || in_array(mb_strtolower($lang), ['en', 'eng'], true)) {
        return null;
    }
    ensure_items_translated_column();
    $stmt = db()->prepare('SELECT translated_abstract_en FROM items WHERE id = ?');
    $stmt->execute([$itemId]);
    $cached = $stmt->fetchColumn();
    if ($cached !== false && $cached !== null) {
        return $cached !== '' ? $cached : null;
    }
    $translated = translate_to_english($text, $lang);
    db()->prepare('UPDATE items SET translated_abstract_en = ? WHERE id = ?')
        ->execute([$translated ?? '', $itemId]);
    return $translated;
}

/**
 * Admin-only log of each sweep_backlog_batch() run (see
 * run_sweep_backlog_loop() in harvester.php) -- added so the backfill
 * pass's progress is visible on harvest_log.php instead of needing to be
 * checked by hand over SSH every time. Most-recent-first, same convention
 * as harvest_log itself.
 */
function ensure_sweep_log_table(): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;

    if (get_setting('sweep_log_migrated', '') === '1') {
        return;
    }

    db()->exec(
        'CREATE TABLE IF NOT EXISTS sweep_log (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            ran_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            checked INT UNSIGNED NOT NULL DEFAULT 0,
            retagged INT UNSIGNED NOT NULL DEFAULT 0,
            rescued INT UNSIGNED NOT NULL DEFAULT 0,
            upgraded INT UNSIGNED NOT NULL DEFAULT 0,
            pruned INT UNSIGNED NOT NULL DEFAULT 0,
            general_count INT UNSIGNED NOT NULL DEFAULT 0,
            cursor_position INT UNSIGNED NOT NULL DEFAULT 0,
            max_id INT UNSIGNED NOT NULL DEFAULT 0,
            KEY ran_at (ran_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
    set_setting('sweep_log_migrated', '1');
}

function log_sweep_run(array $totals): void {
    ensure_sweep_log_table();
    $progress = get_sweep_progress();
    db()->prepare(
        'INSERT INTO sweep_log (checked, retagged, rescued, upgraded, pruned, general_count, cursor_position, max_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $totals['checked'], $totals['retagged'], $totals['rescued'], $totals['upgraded'], $totals['pruned'],
        $progress['general_count'], $progress['cursor'], $progress['max_id'],
    ]);
}

function ensure_items_language_column(): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;

    if (get_setting('items_language_migrated', '') === '1') {
        return;
    }

    $exists = (int) db()->query(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'items' AND column_name = 'language'"
    )->fetchColumn();
    if ($exists === 0) {
        db()->exec('ALTER TABLE items ADD COLUMN language VARCHAR(8) DEFAULT NULL');
    }
    set_setting('items_language_migrated', '1');
}

/**
 * items.validation_group (0-5) -- same rotating-group idea as seed_urls'
 * seed_group, applied to items so the validator daemon's link-health sweep
 * covers the *entire* catalog roughly once an hour on a predictable
 * schedule, rather than relying on ORDER BY RAND() sampling to eventually
 * reach everything by chance. NULL until backfill_validation_groups_batch()
 * (includes/harvester.php) assigns one to pre-existing items.
 */
function ensure_items_validation_group_column(): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;

    if (get_setting('items_validation_group_migrated', '') === '1') {
        return;
    }

    $exists = (int) db()->query(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'items' AND column_name = 'validation_group'"
    )->fetchColumn();
    if ($exists === 0) {
        db()->exec('ALTER TABLE items ADD COLUMN validation_group TINYINT UNSIGNED DEFAULT NULL');
        db()->exec('ALTER TABLE items ADD KEY idx_validation_group (validation_group, last_checked_at)');
    }
    set_setting('items_validation_group_migrated', '1');
}

/**
 * Round-robin group assignment via a persistent cursor (settings table),
 * same reasoning as assign_next_seed_group() in includes/harvester.php --
 * id % 6 looked simpler but the same drift already confirmed for seeds
 * applies here too (and items churn far more, both via harvest inserts and
 * validator-driven deletions), so a cursor that only moves forward on
 * actual new items keeps the 6 groups genuinely balanced. Called once, at
 * insert time, from insert_item_if_new() -- covers every harvest path
 * (API sources, crawler, manual add) since they all funnel through there.
 */
function assign_next_validation_group(int $itemId): void {
    $cursor = (int) get_setting('validation_group_cursor', '0') % 6;
    db()->prepare('UPDATE items SET validation_group = ? WHERE id = ?')->execute([$cursor, $itemId]);
    set_setting('validation_group_cursor', (string) (($cursor + 1) % 6));
}

/**
 * Which of the 6 groups is "due" right now -- a pure function of wall-clock
 * time (10-minute windows), same fixed-mapping-not-config-driven approach
 * as current_seed_group(). Every group gets a window once per hour:
 * :00-:09 -> group 0, :10-:19 -> group 1, ... :50-:59 -> group 5.
 */
function current_validation_group(): int {
    return intdiv((int) date('i'), 10) % 6;
}

/**
 * $primaryFallbackSlug: the seed/search subject that led the harvester to
 * this item (every api_harvest_*() function already has this as its own
 * $subjectSlug argument), used as the item's primary subject ONLY when
 * classify_subjects() itself finds nothing in the title+abstract text.
 * Without this, an item from a highly specialized source (PubMed
 * especially -- confirmed on production, 2026-12-19: 2,519 PubMed items
 * with real, substantial abstracts that our necessarily-generic keyword
 * list still couldn't match) falls all the way to General even though we
 * already know, with certainty, which subject it's relevant to -- that's
 * the literal reason the harvest searched for it in the first place.
 * General is now reserved for the case that's actually true nothing: no
 * keyword match AND no known seed subject (e.g. a seed-less generic-crawl
 * discovery). $tagNames still carries whatever else the caller already
 * computed (source-provided categories, the same seed slug, etc.) and is
 * merged in as before; this parameter only changes what happens when
 * everything else comes up empty.
 */
function insert_item_if_new(array $fields, array $tagNames = [], ?string $primaryFallbackSlug = null): ?int {
    if (is_junk_title($fields['title'] ?? '')) {
        return null;
    }

    ensure_items_language_column();
    ensure_items_validation_group_column();

    // One captured connection for the whole operation — lastInsertId() is
    // only valid on the exact connection that did the INSERT, so this must
    // not call db() again in between (a reconnect elsewhere swapping the
    // static instance would otherwise make lastInsertId() return 0, which
    // then corrupts item_tags with a foreign-key-violating row).
    $pdo = db();

    $hash = url_hash($fields['url']);
    $exists = $pdo->prepare('SELECT id FROM items WHERE url_hash = ?');
    $exists->execute([$hash]);
    if ($exists->fetch()) {
        return null;
    }

    $stmt = $pdo->prepare(
        'INSERT INTO items (title, url, url_hash, authors, abstract, notes, source_name, published_date, image_url, citation_count, content_type, language)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        mb_strimwidth($fields['title'] ?? 'Untitled', 0, 512, ''),
        $fields['url'],
        $hash,
        $fields['authors'] ?? null,
        $fields['abstract'] ?? null,
        $fields['notes'] ?? null,
        $fields['source_name'] ?? null,
        $fields['published_date'] ?? null,
        $fields['image_url'] ?? null,
        $fields['citation_count'] ?? null,
        $fields['content_type'] ?? 'research',
        $fields['language'] ?? null,
    ]);
    $itemId = (int) $pdo->lastInsertId();
    if ($itemId <= 0) {
        throw new RuntimeException('insert_item_if_new: lastInsertId() returned 0 after a successful insert — refusing to write item_tags against an invalid id.');
    }

    // Every new item enters the validator's rotating 6-group schedule right
    // away -- see assign_next_validation_group()'s own comment for why.
    assign_next_validation_group($itemId);

    // Re-run classify_subjects() here (independent of whatever the caller
    // already computed into $tagNames) specifically to get a reliable,
    // ranked primary/secondary pair straight from this item's own stored
    // title+abstract+language -- correct regardless of how any individual
    // harvest path assembled $tagNames.
    $text = trim(($fields['title'] ?? '') . ' ' . ($fields['abstract'] ?? ''));
    $ranked = classify_subjects($text, $fields['language'] ?? null);
    // Non-English items get far fewer keyword matches (most subjects only
    // have 1-3 foreign-language keyword variants vs 5-12 English ones) --
    // only translate when the original-language attempt found nothing, so
    // an item that already matched fine doesn't pay for a translation call
    // it doesn't need.
    if (!$ranked) {
        $translated = get_or_build_translation($itemId, $text, $fields['language'] ?? null);
        if ($translated) {
            $ranked = classify_subjects($text . ' ' . $translated, $fields['language'] ?? null);
        }
    }
    $primarySlug = $ranked[0] ?? $primaryFallbackSlug;
    $secondarySlug = $ranked[1] ?? null;

    // 'general' (subjects.php) only when truly nothing applies -- no
    // keyword match, no seed subject, no source-provided category.
    // Guarantees no item is ever left with zero tags, regardless of which
    // harvest path added it.
    $finalNames = array_values(array_unique(array_merge($ranked, $tagNames)));
    if (!$finalNames) {
        $finalNames = $primaryFallbackSlug !== null ? [$primaryFallbackSlug] : ['general'];
    }
    $tagIds = resolve_tag_ids(implode(',', $finalNames));

    $rankByTagId = [];
    if ($primarySlug !== null) {
        $ids = resolve_tag_ids($primarySlug);
        if ($ids) $rankByTagId[$ids[0]] = 1;
    }
    if ($secondarySlug !== null) {
        $ids = resolve_tag_ids($secondarySlug);
        if ($ids) $rankByTagId[$ids[0]] = 2;
    }
    set_item_tags($itemId, $tagIds, $rankByTagId);

    return $itemId;
}

/**
 * "cs.LG" -> "Machine Learning (cs.LG)" — see includes/arxiv_categories.php
 * for the rationale. Unknown codes (arXiv adds new ones occasionally) fall
 * back to the raw code rather than erroring.
 */
function arxiv_category_label(string $code): string {
    static $map = null;
    if ($map === null) {
        $map = require __DIR__ . '/arxiv_categories.php';
    }
    return isset($map[$code]) ? "{$map[$code]} ({$code})" : $code;
}

/**
 * Match subject keywords against a blob of text (title + abstract) and
 * return the slugs of subjects whose keywords appear.
 */
/**
 * Creates the `subjects` table and seeds it from includes/subjects.php on
 * first use -- once per deploy, not once per request (guarded by a
 * 'subjects_migrated' setting, checked before touching the DB at all).
 *
 * Why a DB table instead of just editing the static file: this app's
 * deploy replaces every tracked file on every `git push` (see
 * .github/workflows/deploy.yml), the same reason config.php is excluded
 * from deploy rather than editable at runtime. A subject an admin adds via
 * subjects_admin.php would get silently wiped by the next deploy if it
 * only lived in a file. DB storage survives deploys the same way items/
 * tags/seeds already do.
 */
/**
 * Merges any NEW keywords added to includes/subjects.php into the live DB
 * rows, by slug -- a UNION with each row's existing keywords (no
 * duplicates), never an overwrite. subjects.php is only ever read once for
 * the initial table seed otherwise (ensure_subjects_table()); without this,
 * an existing install can never pick up an expanded keyword list without
 * a manual admin edit of all 85 rows one at a time.
 *
 * Confirmed on production (2026-08-13): classify_subjects() was working
 * completely correctly the whole time -- the original seed's keyword list
 * (315 total, ~3.7/subject, zero non-English terms at all) was just too
 * narrow to match a large fraction of real, clearly-relevant content
 * (French/Spanish/Russian/German items could never match regardless of
 * topic; many real English items didn't happen to contain one of the few
 * exact narrow phrases). Not a bug -- a taxonomy coverage gap.
 *
 * Guarded by its own settings flag + version number (not just "has this
 * ever run") so a *future* expansion of subjects.php's keyword lists can
 * trigger another resync by bumping SUBJECT_KEYWORDS_VERSION, the same
 * self-migrating shape as every other ensure_*() function in this file.
 */
const SUBJECT_KEYWORDS_VERSION = '7';

/**
 * Version 3 correction: bare generic adjectives added in version 2 (aiming
 * to broaden coverage) turned out to be exactly the same class of mistake
 * as the original "law"/"regulation" false-positive bug -- confirmed on
 * production (2026-08-17), 'historical' was mistagging unrelated articles
 * History ("historical control group" in a clinical trial, "historical
 * data" in any quantitative field). resync_subject_keywords() below only
 * ever merges keywords IN, so removing them from includes/subjects.php
 * alone doesn't retroactively strip them from rows a version-2 resync
 * already merged them into -- this explicit removal list is the other
 * half of that correction.
 *
 * Version 4 (2026-08-18): the foreign-language keywords added in version 2
 * were bare/unprefixed ('histoire', 'fisica', etc), which classify_subjects()
 * now treats as universal rather than scoped to that language -- harmless,
 * but not the actual per-language matching the taxonomy redesign calls for.
 * includes/subjects.php now carries these as 'fr:histoire', 'es:fisica' etc;
 * the bare originals are listed here so the merge-only resync can retire
 * them, leaving only the properly language-scoped versions.
 */
const KEYWORD_REMOVALS = [
    // 'history' (2026-12-20): bare noun mistagging unrelated articles the
    // same way 'historical' already was -- "interaction histories" in an
    // AI/RL paper, "version history", "medical/case history" in clinical
    // papers. Confirmed sampling the top subject tags for accuracy.
    'history' => ['historical', 'histoire', 'historia', 'geschichte', 'история', 'history'],
    'philosophy' => ['philosophical', 'philosophie', 'filosofia'],
    'biology' => ['biological', 'biologie', 'biologia'],
    'chemistry' => ['chemical', 'chimie', 'quimica', 'chemie'],
    'economics' => ['economic', 'economie', 'economia'],
    'mathematics' => ['mathematical', 'mathematiques', 'matematicas', 'mathematik'],
    'statistics' => ['statistical', 'statistique', 'estadistica'],
    'physics' => ['physique', 'fisica', 'physik', 'физика'],
    'astronomy' => ['astronomie', 'astronomia'],
    'earth-science' => ['geologie', 'geologia'],
    'artificial-intelligence' => ['intelligence artificielle', 'inteligencia artificial', 'kunstliche intelligenz'],
    'computer-science' => ['informatique'],
    'engineering' => ['ingenierie', 'ingenieria'],
    // 'treatment' (2026-08-20): mistagging clearly non-medical STEM
    // content ("wastewater treatment", "surface treatment", "heat
    // treatment") as Medicine, confirmed on production.
    'medicine' => ['medecine', 'medicina', 'medizin', 'медицина', 'здоровье', 'treatment'],
    'neuroscience' => ['neurologie'],
    'ecology' => ['ecologie', 'ecologia'],
    'climate-science' => ['changement climatique', 'cambio climatico'],
    'environmental-science' => ['environnement', 'medio ambiente', 'umwelt'],
    'psychology' => ['psychologie', 'psicologia'],
    'sociology' => ['sociologie', 'sociologique', 'sociologia', 'социология'],
    'political-science' => ['science politique', 'ciencia politica'],
    'anthropology' => ['anthropologie'],
    'law' => ['droit international', 'derecho'],
    'education' => ['educacion'],
    'linguistics' => ['linguistique'],
    // 'novel' (2026-08-20): mistagging Literature at serious scale (322
    // items on production) via the extremely common science-writing
    // adjective sense ("a novel approach"), unrelated to novel-the-book.
    'literature' => ['litterature', 'literatura', 'novel'],
    'visual-arts' => ['beaux-arts', 'bellas artes'],
    'musicology' => ['musique', 'musica'],
];

function resync_subject_keywords(): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;

    if (get_setting('subject_keywords_version', '') === SUBJECT_KEYWORDS_VERSION) {
        return;
    }

    $seed = require __DIR__ . '/subjects.php';
    $rows = db()->query('SELECT slug, keywords FROM subjects')->fetchAll();
    $existingBySlug = [];
    foreach ($rows as $row) {
        $existingBySlug[$row['slug']] = array_filter(array_map('trim', explode(',', $row['keywords'])));
    }

    $stmt = db()->prepare('UPDATE subjects SET keywords = ? WHERE slug = ?');
    foreach ($seed as $slug => $def) {
        if ($slug === 'general' || !isset($existingBySlug[$slug])) {
            continue; // 'general' stays empty on purpose; a slug not yet in the DB isn't this function's job
        }
        // Case-insensitive union -- avoids "climate change" and "Climate Change"
        // both ending up in the same row if casing ever drifted between an
        // admin edit and the seed file.
        $existing = $existingBySlug[$slug];
        $existingLower = array_map('mb_strtolower', $existing);
        $merged = $existing;
        foreach ($def['keywords'] as $kw) {
            if (!in_array(mb_strtolower($kw), $existingLower, true)) {
                $merged[] = $kw;
                $existingLower[] = mb_strtolower($kw);
            }
        }

        // Explicit removals (KEYWORD_REMOVALS) -- applied after the merge
        // above, on the same row, so a correction and a genuinely new
        // keyword can land in the same version bump.
        if (isset(KEYWORD_REMOVALS[$slug])) {
            $toRemove = array_map('mb_strtolower', KEYWORD_REMOVALS[$slug]);
            $merged = array_values(array_filter($merged, fn($kw) => !in_array(mb_strtolower($kw), $toRemove, true)));
        }

        if ($merged !== $existing) {
            $stmt->execute([implode(',', $merged), $slug]);
        }
    }

    // Items already mistagged via a since-removed keyword (e.g. 'history'
    // via 'historical') won't correct themselves until retag_backlog_batch()
    // reviews them again -- but that cursor only sweeps the catalog once
    // and then becomes a permanent no-op once it reaches the end. Resetting
    // it forces a fresh full pass so every previously-mistagged item
    // actually gets re-evaluated against the corrected keyword list,
    // instead of waiting on a sweep that already finished.
    if (KEYWORD_REMOVALS) {
        set_setting('retag_cursor_v2', '0');
    }

    set_setting('subject_keywords_version', SUBJECT_KEYWORDS_VERSION);
}

function ensure_subjects_table(): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;

    if (get_setting('subjects_migrated', '') === '1') {
        return;
    }

    db()->exec(
        'CREATE TABLE IF NOT EXISTS subjects (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            slug VARCHAR(64) NOT NULL UNIQUE,
            label VARCHAR(128) NOT NULL,
            parent VARCHAR(128) NOT NULL,
            keywords TEXT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );

    $count = (int) db()->query('SELECT COUNT(*) FROM subjects')->fetchColumn();
    if ($count === 0) {
        $seed = require __DIR__ . '/subjects.php';
        $stmt = db()->prepare('INSERT INTO subjects (slug, label, parent, keywords) VALUES (?, ?, ?, ?)');
        foreach ($seed as $slug => $def) {
            $stmt->execute([$slug, $def['label'], $def['parent'], implode(',', $def['keywords'])]);
        }
    }

    set_setting('subjects_migrated', '1');
}

/**
 * Live subject taxonomy from the DB, same shape the old static
 * includes/subjects.php array had (['slug' => ['label'=>, 'parent'=>,
 * 'keywords'=>[...]]]) so every existing caller (classify_subjects(),
 * get_grouped_subjects(), subject_label(), the seed/search/add forms)
 * works unchanged. Cached per-request via the static var -- this is
 * called from inside tight loops (classify_subjects() runs it, and that
 * runs per item during a harvest batch), a fresh DB round-trip every call
 * would be wasteful.
 */
function get_subjects(): array {
    static $subjects = null;
    if ($subjects !== null) {
        return $subjects;
    }

    ensure_subjects_table();
    resync_subject_keywords();

    $subjects = [];
    $rows = db()->query('SELECT slug, label, parent, keywords FROM subjects ORDER BY id ASC')->fetchAll();
    foreach ($rows as $row) {
        $subjects[$row['slug']] = [
            'label' => $row['label'],
            'parent' => $row['parent'],
            'keywords' => array_values(array_filter(array_map('trim', explode(',', $row['keywords'])))),
        ];
    }
    return $subjects;
}

/**
 * $debug=true traces exactly what's happening internally instead of just
 * the final result -- specifically distinguishes preg_match() genuinely
 * finding zero matches (returns 0) from preg_match() silently *erroring*
 * on this specific input (returns false -- a PCRE backtrack/recursion
 * limit, a malformed pattern, or invalid UTF-8 in $text under the /u
 * modifier all produce this) and being treated as "no match" by the
 * original `=== 1` check either way. Off by default (zero overhead,
 * zero output) -- only reclassify_general_backlog() opts a handful of
 * items per call into this while root-causing why production never
 * produces a single match despite obviously-classifiable real content.
 */
/**
 * A keyword entry is either bare ("history") -- universal, tested
 * regardless of the item's detected language -- or language-tagged
 * ("fr:histoire") -- only tested when the item's language matches (or is
 * unknown, see classify_subjects()'s own comment on that fallback).
 * Splitting this out since both classify_subjects() and any future admin-
 * facing keyword tooling need the identical parse.
 */
function parse_subject_keyword(string $entry): array {
    if (preg_match('/^([a-z]{2}):(.+)$/u', trim($entry), $m)) {
        return ['lang' => $m[1], 'term' => trim($m[2])];
    }
    return ['lang' => null, 'term' => trim($entry)];
}

/**
 * $lang: the item's own detected language (items.language, e.g. 'fr'),
 * or null/empty when unknown. A language-tagged keyword ("fr:histoire")
 * only gets tested when it matches $lang -- both more precise (a French
 * phrase can never accidentally fire on an English article) and more
 * complete (matching is scoped to the language actually being read,
 * rather than one flat pile of every language's phrasing mixed together).
 * Bare/unprefixed keywords are always tested regardless of $lang --
 * that's every keyword this taxonomy had before language-tagging existed,
 * so nothing already working regresses. When $lang is unknown, every
 * keyword is tested (both universal and every language) -- safer to
 * over-test than to silently classify nothing just because language
 * detection itself came back empty.
 */
/**
 * Returns matching subject slugs ORDERED BEST-MATCH-FIRST, not just an
 * unordered set -- "best" meaning the subject with the most distinct
 * keyword hits in $text. This is what lets a caller treat $matches[0] as
 * the item's primary subject and $matches[1] as its secondary one
 * (2026-12-19: see insert_item_if_new()/sweep_backlog_batch(), which do
 * exactly that) without changing this function's return type or any of
 * its ~14 existing call sites that only ever treated the result as a
 * flat, unordered list of slugs (array_merge, in_array, implode, a bare
 * truthy check) -- all of that code keeps working unchanged, since a
 * sorted flat array of slugs is still a flat array of slugs.
 */
function classify_subjects(string $text, ?string $lang = null, bool $debug = false): array {
    $subjects = get_subjects();
    $originalLen = mb_strlen($text);
    $text = mb_strtolower($text);
    $loweredLen = mb_strlen($text);
    $lang = $lang ? mb_strtolower(trim($lang)) : null;
    $scores = []; // slug => number of distinct keywords matched
    $keywordsTested = 0;
    $pcreErrors = 0;
    $firstPcreError = null;
    foreach ($subjects as $slug => $def) {
        foreach ($def['keywords'] as $kwEntry) {
            $parsed = parse_subject_keyword($kwEntry);
            if ($parsed['lang'] !== null && $lang !== null && $parsed['lang'] !== $lang) {
                continue; // language-tagged keyword, item is a different known language -- skip
            }
            $kw = mb_strtolower($parsed['term']);
            $keywordsTested++;
            // Word-boundary match, not a raw substring search — plain
            // mb_strpos let single-word keywords fire inside unrelated
            // words/phrases (this is how a gut-microbiota/anemia review got
            // tagged "Law": "regulation" as a bare substring keyword matched
            // "iron regulation" in the abstract).
            //
            // Spaces in a multi-word keyword match either a literal space OR
            // a hyphen -- confirmed on production (2026-08-20): a real,
            // substantial abstract about "Gravitational-Wave Signals" sat in
            // General because the 'gravitational wave' keyword only matched
            // the space-separated form, not the equally common hyphenated
            // adjectival form ("gravitational-wave signals" vs "detecting
            // gravitational waves"). Scientific/technical compound terms are
            // routinely written both ways interchangeably (climate-change
            // vs. climate change, machine-learning vs. machine learning),
            // so this is a systemic gap affecting every multi-word keyword
            // in the taxonomy, not a one-off. Single-word keywords are
            // untouched by this (no space to replace).
            $pattern = preg_replace('/ /', '[\\s-]+', preg_quote($kw, '/'));
            $result = preg_match('/\b' . $pattern . '\b/u', $text);
            if ($result === false && $firstPcreError === null) {
                // preg_last_error_msg() needs PHP 8.0+ -- fall back to the
                // numeric code (preg_last_error()) on anything older rather
                // than risk a fatal "call to undefined function" while
                // debugging why nothing else is working either.
                $errMsg = function_exists('preg_last_error_msg') ? preg_last_error_msg() : ('code ' . preg_last_error());
                $firstPcreError = ['keyword' => $kw, 'pcre_error' => $errMsg];
            }
            if ($result === false) $pcreErrors++;
            if ($result === 1) {
                // No `break` -- keep counting every distinct keyword of
                // this subject that hits, instead of stopping at the
                // first one, so subjects can actually be ranked by match
                // strength rather than just "matched at all."
                $scores[$slug] = ($scores[$slug] ?? 0) + 1;
            }
        }
    }
    // Stable sort by score descending -- ties keep subjects.php's own
    // definition order (PHP's arsort() is stable since 8.0), same
    // deterministic tie-breaking the old first-match-wins code effectively
    // had.
    arsort($scores);
    $matches = array_keys($scores);
    if ($debug && PHP_SAPI === 'cli') {
        printf(
            "%s [classify-debug] taxonomy_subjects=%d lang=%s text_len=%d->%d(lowered) keywords_tested=%d pcre_errors=%d matches=%d%s\n",
            date('Y-m-d H:i:s'), count($subjects), $lang ?? '(unknown)', $originalLen, $loweredLen, $keywordsTested, $pcreErrors, count($matches),
            $firstPcreError ? " first_pcre_error=[kw=\"{$firstPcreError['keyword']}\" msg=\"{$firstPcreError['pcre_error']}\"]" : ''
        );
    }
    return $matches;
}

function subject_label(?string $slug): string {
    if ($slug === null) return 'General';
    return get_subjects()[$slug]['label'] ?? $slug;
}

/**
 * Curated subjects (from subjects.php) grouped under their parent category,
 * each annotated with its live item count.
 *
 * Tags outside subjects.php (arXiv category codes, Crossref subject
 * strings, OpenAlex topic names, ad-hoc manual tags, ...) are NOT surfaced
 * as an ever-growing pile of individually-named pills — a page full of
 * one-off source-classification strings reads as noise, not navigation.
 * Instead:
 *  - ones that have accumulated more than OTHER_TAG_PROMOTION_THRESHOLD
 *    items are real signal, not noise — but only the top
 *    SPECIALIZED_TOPICS_SHOWN of those get their own named pill. Everything
 *    past that folds into a single "+N more" link to the full tag
 *    directory (tags.php) rather than fragmenting the subject bar further.
 *  - everything at or below the threshold is dropped from display
 *    entirely. Those items aren't lost — insert_item_if_new() always
 *    tags an item with a real curated/classified subject alongside any
 *    source-specific code, so a low-count code is redundant with a
 *    subject tag the item already carries.
 */
const OTHER_TAG_PROMOTION_THRESHOLD = 2;
const SPECIALIZED_TOPICS_SHOWN = 2;

function get_grouped_subjects(string $contentType = 'research'): array {
    $subjects = get_subjects();
    $tagCounts = all_tags_with_counts($contentType);
    $counts = [];
    foreach ($tagCounts as $t) {
        $counts[$t['slug']] = (int) $t['item_count'];
    }

    $groups = [];
    foreach ($subjects as $slug => $def) {
        $parent = $def['parent'] ?? 'Other';
        $groups[$parent][] = [
            'slug' => $slug,
            'label' => $def['label'],
            'count' => $counts[$slug] ?? 0,
        ];
    }

    $knownSlugs = array_keys($subjects);
    $specialized = [];
    foreach ($tagCounts as $t) {
        if (!in_array($t['slug'], $knownSlugs, true) && (int) $t['item_count'] > OTHER_TAG_PROMOTION_THRESHOLD) {
            $specialized[] = ['slug' => $t['slug'], 'label' => $t['name'], 'count' => (int) $t['item_count']];
        }
    }
    usort($specialized, fn($a, $b) => $b['count'] <=> $a['count']);

    $overflowCount = 0;
    if ($specialized) {
        $overflowCount = max(0, count($specialized) - SPECIALIZED_TOPICS_SHOWN);
        $groups['Specialized Topics'] = array_slice($specialized, 0, SPECIALIZED_TOPICS_SHOWN);
    }

    return ['groups' => $groups, 'overflow_count' => $overflowCount];
}

/**
 * Items added per day, broken down by source, for the activity chart on
 * harvest_log.php. Only the top 6 sources by volume get their own series —
 * everything else folds into "Other" so the chart/legend stays readable
 * (see the dataviz skill's categorical-palette cap).
 */
function get_harvest_activity_by_source(int $days = 30): array {
    $rows = db()->query(
        "SELECT DATE(added_at) AS day, COALESCE(source_name, 'Unknown') AS source, COUNT(*) AS cnt
         FROM items
         WHERE added_at >= DATE_SUB(CURDATE(), INTERVAL " . (int)$days . " DAY)
           AND content_type = 'research'
         GROUP BY day, source"
    )->fetchAll();

    $totals = [];
    foreach ($rows as $r) {
        $totals[$r['source']] = ($totals[$r['source']] ?? 0) + (int) $r['cnt'];
    }
    arsort($totals);
    $topSources = array_slice(array_keys($totals), 0, 6);

    $dayList = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $dayList[] = date('Y-m-d', strtotime("-{$i} days"));
    }

    $seriesKeys = array_merge($topSources, ['Other']);
    $matrix = [];
    foreach ($dayList as $day) {
        $matrix[$day] = array_fill_keys($seriesKeys, 0);
    }
    foreach ($rows as $r) {
        if (!isset($matrix[$r['day']])) continue; // shouldn't happen, defensive
        $key = in_array($r['source'], $topSources, true) ? $r['source'] : 'Other';
        $matrix[$r['day']][$key] += (int) $r['cnt'];
    }

    $hasOther = false;
    foreach ($matrix as $day => $sources) {
        if ($sources['Other'] > 0) { $hasOther = true; break; }
    }
    $series = $hasOther ? $seriesKeys : $topSources;

    return ['days' => $dayList, 'series' => $series, 'matrix' => $matrix];
}

// ---- Activity chart (inline SVG, no JS dependency, no external libs) ----
//
// Colors reference --series-0..5 / --series-other CSS custom properties
// (assets/style.css) — the validated categorical palette (dataviz skill,
// references/palette.md), fixed hue order, light/dark pair per slot.
// "Other" gets neutral gray, not a categorical hue, since it's a catch-all
// rather than a real entity.

function render_activity_chart(array $data): string {
    $days = $data['days'];
    $series = $data['series'];
    $matrix = $data['matrix'];

    if (!$days || !$series) {
        return '<p class="muted">No harvest activity yet.</p>';
    }

    $barW = 18;
    $gap = 4;
    $chartH = 200;
    $leftPad = 40;
    $bottomPad = 30;
    $chartW = count($days) * ($barW + $gap);
    $svgW = $chartW + $leftPad + 10;
    $svgH = $chartH + $bottomPad + 10;

    $dayTotals = array_map(fn($d) => array_sum($matrix[$d]), $days);
    $maxTotal = max(1, max($dayTotals));
    // round the axis max up to a clean step
    $step = max(1, (int) ceil($maxTotal / 4));
    $niceMax = $step * 4;

    $bars = '';
    $x = $leftPad;
    foreach ($days as $di => $day) {
        $y = $chartH;
        foreach ($series as $si => $s) {
            $count = $matrix[$day][$s];
            if ($count <= 0) continue;
            $segH = ($count / $niceMax) * $chartH;
            $y -= $segH;
            $varName = $s === 'Other' ? '--series-other' : "--series-{$si}";
            // 1px surface-gap top/bottom separates touching stacked segments
            // (see dataviz skill marks-and-anatomy.md) without a border stroke.
            $bars .= sprintf(
                '<rect class="chart-seg" x="%.1f" y="%.1f" width="%d" height="%.1f" style="fill: var(%s)"><title>%s: %d on %s</title></rect>',
                $x, $y + 0.5, $barW, max(0.5, $segH - 1), $varName, h($s), $count, h($day)
            );
        }
        // x-axis label every ~5th bar (or fewer bars) to avoid crowding
        if (count($days) <= 10 || $di % 5 === 0 || $di === count($days) - 1) {
            $bars .= sprintf(
                '<text x="%.1f" y="%d" class="chart-axis-label" text-anchor="middle">%s</text>',
                $x + $barW / 2, $chartH + 16, h(substr($day, 5))
            );
        }
        $x += $barW + $gap;
    }

    // y-axis gridlines + labels
    $gridlines = '';
    for ($i = 0; $i <= 4; $i++) {
        $val = (int) ($niceMax * $i / 4);
        $gy = $chartH - ($chartH * $i / 4);
        $gridlines .= sprintf(
            '<line x1="%d" y1="%.1f" x2="%d" y2="%.1f" class="chart-grid" />
             <text x="%d" y="%.1f" class="chart-axis-label" text-anchor="end">%d</text>',
            $leftPad, $gy, $svgW - 10, $gy, $leftPad - 6, $gy + 4, $val
        );
    }

    $svg = sprintf(
        '<svg viewBox="0 0 %d %d" class="activity-chart" role="img" aria-label="Items added per day by source">%s%s</svg>',
        $svgW, $svgH, $gridlines, $bars
    );

    $legend = '<div class="chart-legend">';
    foreach ($series as $si => $s) {
        $varName = $s === 'Other' ? '--series-other' : "--series-{$si}";
        $legend .= sprintf(
            '<span class="chart-legend-item"><span class="chart-swatch" style="background: var(%s)"></span>%s</span>',
            $varName, h($s)
        );
    }
    $legend .= '</div>';

    // Table view fallback (accessibility — same data, always available)
    $table = '<details class="chart-table-toggle"><summary>View as table</summary><table class="seed-table"><thead><tr><th>Date</th>';
    foreach ($series as $s) $table .= '<th>' . h($s) . '</th>';
    $table .= '</tr></thead><tbody>';
    foreach ($days as $day) {
        if (array_sum($matrix[$day]) === 0) continue;
        $table .= '<tr><td>' . h($day) . '</td>';
        foreach ($series as $s) $table .= '<td>' . (int) $matrix[$day][$s] . '</td>';
        $table .= '</tr>';
    }
    $table .= '</tbody></table></details>';

    return '<div class="chart-scroll">' . $svg . '</div>' . $legend . $table;
}

// ---- URL fetching -------------------------------------------------------

function is_safe_target_url(string $url): bool {
    $parts = parse_url($url);
    if (!$parts || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)) {
        return false;
    }
    $host = $parts['host'] ?? '';
    $ip = gethostbyname($host);
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

/**
 * Lightweight reachability check (HEAD, falling back to a ranged GET if the
 * server rejects HEAD) — used by the link-health pass to decide whether an
 * item's outbound link is still alive. Returns the final HTTP status code
 * after following redirects, or null if the request couldn't complete at all
 * (DNS failure, connection refused, timeout).
 *
 * The GET retry used to only fire when the connection failed outright
 * (code === 0) -- but some servers (WordPress/OpenEdition-hosted sites
 * confirmed on production, e.g. hypotheses.org) don't fail the connection,
 * they respond to HEAD with a genuine-looking error status (404 seen in
 * practice) while GET on the exact same URL returns 200 with real content.
 * check_links_batch() treats 404/410 as "definitely gone" and deletes
 * immediately, no retry grace period -- so a HEAD-intolerant server used to
 * get a live item deleted on the very first check. Now retries with GET
 * whenever HEAD comes back as any kind of error (>=400 or unreachable),
 * not just a hard connection failure, before trusting the verdict.
 */
function check_url_status(string $url): ?int {
    if (!is_safe_target_url($url)) return null;

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_NOBODY => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => 10,
        // CURLOPT_TIMEOUT alone is supposed to bound the whole request, but
        // DNS resolution can hang past it anyway depending on the system
        // resolver curl is built against -- confirmed on production,
        // several validator.php runs sat at "running…" well past their
        // 4-minute soft deadline (checked only between items, never a
        // chance to fire if a single fetch never returns). Bounding the
        // connect phase (DNS + TCP handshake) separately closes that gap.
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_USERAGENT => HARVEST_USER_AGENT,
    ]);
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($code === 0 || $code >= 400) {
        // Connection failure, or HEAD itself came back as an error --
        // either way, confirm with a real (ranged) GET before trusting it.
        curl_setopt_array($ch, [CURLOPT_NOBODY => false, CURLOPT_RANGE => '0-0']);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    }

    return $code > 0 ? $code : null;
}

function safe_http_get(string $url, array $headers = []): ?string {
    if (!is_safe_target_url($url)) {
        return null;
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        // Was 15 -- confirmed on production this is the direct cause of
        // validator_daemon.php's per-sub-task alarm firing on nearly every
        // iteration: every validator pass that reclassifies items
        // (reclassify_general_backlog(), classify_zero_tag_backlog(),
        // retag_backlog_batch()'s rescue, backfill_language_batch()) calls
        // this in a sequential loop over many items within one
        // pcntl_alarm-protected window (30s per iteration, 60s for the
        // dedicated General sweep) -- the hard alarm only fires *between*
        // items via the soft time_budget_exceeded() check, never inside a
        // single curl_exec() call, so just 2 slow-but-legitimately-
        // responding sites at the old 15s each was enough to blow the
        // entire budget mid-fetch on its own. 8s still gives a normal page
        // fetch generous headroom while letting 3-4x as many slow items
        // fit inside the same alarm window before it fires.
        CURLOPT_TIMEOUT => 8,
        // See check_url_status()'s comment -- CURLOPT_TIMEOUT alone doesn't
        // reliably bound a hanging DNS lookup on every system.
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_USERAGENT => 'ResHub/1.0 (+metadata fetcher)',
        CURLOPT_HTTPHEADER => $headers,
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($body === false || $code >= 400) {
        return null;
    }
    return $body;
}

// ---- Source detection & metadata extraction ------------------------------

function fetch_metadata_for_url(string $url): array {
    $result = [
        'title' => null, 'authors' => null, 'abstract' => null,
        'published_date' => null, 'source_name' => null, 'image_url' => null,
    ];

    if (preg_match('#arxiv\.org/(?:abs|pdf)/([\w.\-/]+?)(?:v\d+)?(?:\.pdf)?$#i', $url, $m)) {
        return fetch_arxiv($m[1]) ?: $result;
    }
    if (preg_match('#pubmed\.ncbi\.nlm\.nih\.gov/(\d+)#i', $url, $m)) {
        return fetch_pubmed($m[1]) ?: $result;
    }
    if (preg_match('#doi\.org/(10\.\S+)#i', $url, $m)) {
        return fetch_crossref($m[1]) ?: fetch_generic($url) ?: $result;
    }

    return fetch_generic($url) ?: $result;
}

function fetch_arxiv(string $arxivId): ?array {
    $body = safe_http_get('http://export.arxiv.org/api/query?id_list=' . urlencode($arxivId));
    if (!$body) return null;
    $xml = @simplexml_load_string($body);
    if (!$xml || !isset($xml->entry)) return null;
    $entry = $xml->entry;
    $authors = [];
    foreach ($entry->author as $a) {
        $authors[] = (string)$a->name;
    }
    return [
        'title' => trim((string)$entry->title),
        'authors' => implode(', ', $authors),
        'abstract' => trim((string)$entry->summary),
        'published_date' => date('Y-m-d', strtotime((string)$entry->published)),
        'source_name' => 'arXiv',
        'image_url' => null,
        'language' => 'en', // arXiv doesn't report one; near-universally English in practice
    ];
}

/**
 * Pulls AbstractText from a PubMed efetch XML response -- structured
 * abstracts (the NLM norm for clinical/trial articles) split this across
 * several <AbstractText Label="BACKGROUND">/"METHODS"/"RESULTS"/
 * "CONCLUSIONS" elements rather than one block, so every one gets joined
 * rather than just taking the first.
 */
function extract_pubmed_abstract(string $xml): ?string {
    $doc = @simplexml_load_string($xml);
    if (!$doc) return null;
    $parts = [];
    foreach ($doc->xpath('//AbstractText') ?: [] as $node) {
        $text = trim((string) $node);
        if ($text === '') continue;
        $label = trim((string) ($node['Label'] ?? ''));
        $parts[] = $label !== '' ? "{$label}: {$text}" : $text;
    }
    return $parts ? implode(' ', $parts) : null;
}

function fetch_pubmed(string $pmid): ?array {
    $key = defined('NCBI_API_KEY') && NCBI_API_KEY ? '&api_key=' . urlencode(NCBI_API_KEY) : '';
    $contact = defined('CONTACT_EMAIL') ? '&tool=researchhome&email=' . urlencode(CONTACT_EMAIL) : '';
    $body = safe_http_get("https://eutils.ncbi.nlm.nih.gov/entrez/eutils/esummary.fcgi?db=pubmed&id={$pmid}&retmode=json{$key}{$contact}");
    if (!$body) return null;
    $data = json_decode($body, true);
    $doc = $data['result'][$pmid] ?? null;
    if (!$doc) return null;
    $authors = array_map(fn($a) => $a['name'] ?? '', $doc['authors'] ?? []);

    // esummary (above) never includes abstract text at all -- confirmed on
    // production (2026-08-18) this was leaving PubMed items with nothing
    // but the bare title for classify_subjects() to match keywords
    // against, pushing a meaningful share of otherwise-classifiable
    // biomedical content into General for lack of any abstract text, not
    // because the taxonomy couldn't have matched it. efetch's XML format
    // (unlike esummary) does include the full abstract.
    $abstract = null;
    $abstractBody = safe_http_get("https://eutils.ncbi.nlm.nih.gov/entrez/eutils/efetch.fcgi?db=pubmed&id={$pmid}&rettype=abstract&retmode=xml{$key}{$contact}");
    if ($abstractBody) {
        $abstract = extract_pubmed_abstract($abstractBody);
    }

    return [
        'title' => $doc['title'] ?? null,
        'authors' => implode(', ', array_filter($authors)),
        'abstract' => $abstract,
        'published_date' => isset($doc['pubdate']) ? date('Y-m-d', strtotime($doc['pubdate'])) : null,
        'source_name' => 'PubMed',
        'image_url' => null,
        'language' => isset($doc['lang'][0]) ? strtolower($doc['lang'][0]) : null, // 3-letter (ISO 639-2/B), e.g. "eng", "ger"
    ];
}

function fetch_crossref(string $doi): ?array {
    $body = safe_http_get('https://api.crossref.org/works/' . urlencode($doi));
    if (!$body) return null;
    $data = json_decode($body, true);
    $msg = $data['message'] ?? null;
    if (!$msg) return null;
    $authors = array_map(function ($a) {
        return trim(($a['given'] ?? '') . ' ' . ($a['family'] ?? ''));
    }, $msg['author'] ?? []);
    $dateParts = $msg['published']['date-parts'][0] ?? null;
    $published = $dateParts ? implode('-', array_pad($dateParts, 3, '01')) : null;
    return [
        'title' => $msg['title'][0] ?? null,
        'authors' => implode(', ', array_filter($authors)),
        'abstract' => isset($msg['abstract']) ? strip_tags($msg['abstract']) : null,
        'published_date' => $published,
        'source_name' => $msg['publisher'] ?? 'Crossref',
        'image_url' => null,
        'language' => isset($msg['language']) ? strtolower($msg['language']) : null,
    ];
}

/**
 * Institutional repositories often serve a real <title> tag for records
 * that are embargoed, under review, or otherwise have no actual metadata
 * yet — "Title Pending" (University of Wollongong Library and others),
 * "Untitled", a bare 404/access-denied page, etc. These aren't failed
 * fetches (the HTTP request succeeds), so link-health checks wouldn't
 * catch them — this is checked at crawl time instead, before the item
 * ever gets inserted.
 */
function is_junk_title(string $title): bool {
    $normalized = trim(mb_strtolower($title));
    if (mb_strlen($normalized) < 3) return true;
    $junkPatterns = [
        'title pending', 'untitled', 'no title', 'coming soon',
        '404', 'not found', 'page not found', 'access denied', 'forbidden',
        'just a moment', 'attention required', 'are you a robot', 'error',
        // Confirmed on production (2026-08-13): a batch of real General-
        // tagged items were bot-challenge/legal-boilerplate pages that
        // slipped past the original patterns above, e.g. "Making sure
        // you're not a bot!" -- a phrasing variant of the same underlying
        // bot-challenge page the existing patterns already partly cover.
        'not a bot', 'terms & conditions', 'terms and conditions',
        'privacy policy', 'cookie policy', 'sign in to your account',
        // Confirmed on production (2026-08-17): a "correctly finds no
        // subject match" result from classify_subjects() (verified working
        // by that point) still left junk sitting in General, since none of
        // this ever was a classification problem -- these are pages with
        // no article behind them at all, so no taxonomy could ever
        // legitimately tag them. 'journal metrics' catches usage/citation
        // stat pages (e.g. "Journal Metrics | Nature"); 'funding and
        // tenders' catches an EU portal's grant-listing page; 'official
        // website' (English) and 'επίσημος ιστότοπος' (Greek, the same
        // phrase) catch government/institutional portal homepages the same
        // way looks_like_site_branding() already catches shorter ones, for
        // a title too long to hit that function's <=3-word gate.
        'journal metrics', 'funding and tenders', 'official website', 'επίσημος ιστότοπος',
        // Confirmed on production (2026-08-18): OpenEdition-hosted blogs
        // (hypotheses.org, revues.org, and others on the same platform --
        // it's the same network archivalia.hypotheses.org, the source of
        // that day's other cleanup, is part of) all share an identical set
        // of French-language footer/legal pages, repeated verbatim across
        // every blog on the platform -- cookie notice, privacy policy,
        // terms of use, credits, and the platform's own report-abuse page.
        // None of these are ever an article, on any of the hundreds of
        // blogs the platform hosts, so this is a platform-wide pattern,
        // not specific to one seed.
        'gestion des cookies', 'données personnelles', 'mentions légales',
        'conditions générales d\'utilisation', 'les services d\'openedition',
        'systèmes de signalements et de réclamations',
        // 'Faculty Digital Archive' (NYU Libraries) -- confirmed twice now
        // (2026-08-17: "Violoncello : Faculty Digital Archive"; 2026-08-18:
        // "IFA Research Resources : Faculty Digital Archive : NYU
        // Libraries") to be a resource-listing page, not an article, with
        // the archive's own name appended to whatever the listing's
        // subject happens to be -- no amount of taxonomy expansion will
        // ever turn a listing page into classifiable article content.
        'faculty digital archive',
        // theconversation.com's own donor-acknowledgment page, same
        // "site's-own-page, not an article" pattern as 'funding and
        // tenders' above -- confirmed on production (2026-08-18).
        'donors to the conversation',
        // Confirmed on production (2026-08-20), sampling the current
        // General backlog: more site's-own-page patterns, same class as
        // the ones above, each from a different platform --
        // 'your most reliable trusted news' (theconversation.com's own
        // tagline, appearing as a title on some crawled variant of its
        // homepage); 'policy for accessibility' (a university library's
        // ADA/accessibility policy page, not an article); 's'abonner aux
        // fils rss' (OpenEdition's own "subscribe to this portal's RSS
        // feeds" utility page); 'ccdc support' (a database vendor's
        // download-instructions support page, not a research article).
        'your most reliable trusted news', 'policy for accessibility',
        's\'abonner aux fils rss', 'ccdc support',
        // Confirmed on production (2026-08-27), sampling the General
        // backlog again: 'reserve workstations' catches a library
        // facility-booking utility page ("Bookings | Reserve
        // workstations, study spaces and more"); 'presse et revues'
        // (French: "press and reviews") catches a digital library's
        // section-listing page (Gallica's own), same class as
        // 'presse & mag'/'news and media' above but too long for the
        // short-title generic-hub-titles list.
        'reserve workstations', 'presse et revues',
        // Confirmed on production (2026-12-20), sampling the top subject
        // tags for accuracy: a journal's "Guide for authors" page (e.g.
        // "Annals of Spiru Haret University ... - Guide for authors") has
        // no abstract at all, which sends it through sweep_backlog_batch()'s
        // live-body-fetch fallback -- that fetch pulls in the editorial
        // boilerplate page's full nav/footer text, which then shotgun-
        // matches half a dozen unrelated subject keywords (seen tagging
        // one such page Philosophy). Same failure mode as the listing-page
        // patterns above, just not caught by them since this isn't an
        // "Archive"/"browse" URL path -- it's a real guide page, just never
        // an article. 'archives |' catches a journal-section-archive index
        // page using the same "Section | SiteName" title format as the
        // PLOS-style hub pages below (e.g. "Revista Archives | Letras
        // Libres") -- also empty-abstract, also shotgun-tagged (4 unrelated
        // subjects on zero real text).
        'guide for authors', 'archives |',
        // 'statcounter' (2026-12-20): a single StatCounter analytics widget
        // page (embedded on one journal's site) got crawled through
        // dozens of StatCounter's own localized subdomains (fr., ru.,
        // zh_CN., tr.statcounter.com, etc.), each one counted as a
        // distinct "source" -- 4,383 catalog items, all the identical
        // "Summary Stats | ... | Statcounter" widget page, zero of them an
        // article. Title-based since the widget's own <title> always
        // includes the product name regardless of which localized mirror
        // served it.
        'statcounter',
    ];
    foreach ($junkPatterns as $pattern) {
        if (str_contains($normalized, $pattern)) return true;
    }
    // Bare journal-issue-listing titles ("Vol. 45 No. 4 (2026): JOURNAL
    // NAME") -- confirmed on production (2026-12-20) tagging a real example
    // (Nigerian Journal of Technology) with 10 unrelated subjects off an
    // empty abstract, same live-body-fetch shotgun-matching failure mode as
    // the 'guide for authors'/'archives |' patterns above.
    if (preg_match('/^vol(ume)?\.?\s*\d+\s*,?\s*no\.?\s*\d+/i', $normalized)) return true;
    return false;
}

/**
 * Catches a different failure mode than is_junk_title(): not a broken/empty
 * title, but a real, well-formed one that's just the SITE's own name, not a
 * specific work -- a category/hub/index page's <title> often is exactly
 * this (confirmed on production: an old PLOS domain's journal-listing pages
 * each had a plain, short title like "PLOS One", "PLOS Genetics" -- no
 * article behind them at all, just the site's own section headers -- and
 * the crawler inserted ~40 of them as fake catalog items since a
 * short/generic title still isn't "junk" by is_junk_title()'s rules).
 *
 * Two independent signals, either one enough on its own:
 *  1. A short title (<=3 words) that's essentially the host name with the
 *     punctuation stripped out, either direction -- a real article title
 *     that happens to be that short and that close to the domain name
 *     would be a very unusual coincidence.
 *  2. A short title that's one of a small set of generic navigational
 *     words ("Home", "Welcome", "Journal Home", ...) -- these say nothing
 *     about the host at all, so signal 1 alone wouldn't catch them, but
 *     they're just as clearly not an article headline.
 * Confirmed on production: an old PLOS domain's journal-listing pages had
 * titles like "PLOS One" and "PLOS Genetics" (signal 1 -- other PLOS
 * journal names on that same plosone.org host wouldn't textually match it,
 * which is why this isn't host-matching alone) -- no article behind any of
 * them, just the site's own section headers, and ~40 got inserted as fake
 * catalog items since a short/generic title still isn't "junk" by
 * is_junk_title()'s rules.
 */
function looks_like_site_branding(string $title, string $host): bool {
    if (str_word_count($title) > 3) return false;

    $normalized = trim(mb_strtolower($title));
    // 'events' and 'news' added after confirming on production (2026-08-13)
    // that real crawled items included bare event-calendar and news-index
    // landing pages with exactly these titles and nothing else -- same
    // "site's own section header, not an article" pattern as the rest of
    // this list.
    $genericHubTitles = [
        'home', 'homepage', 'welcome', 'journal home', 'main page', 'landing page', 'index',
        'events', 'news', 'about us', 'contact us', 'credits',
        // French equivalents -- confirmed on production (2026-08-18) via
        // OpenEdition-hosted blogs, same site-footer-page pattern as the
        // English entries above, just short enough (<=3 words) to land
        // here instead of is_junk_title()'s substring list.
        'crédits', 'cgu', 'à propos', 'contactez-nous', 'nous contacter',
        // 'publications' -- confirmed on production (2026-08-20): a bare
        // "PUBLICATIONS" title whose "abstract" was just a list of the
        // page owner's own papers, i.e. a listing page, same "site's own
        // section header" pattern as 'events'/'news' above.
        'publications',
        // 'presse & mag', 'news and media' -- confirmed on production
        // (2026-08-27) sampling the General backlog: same "site's own
        // section header, not an article" pattern as 'news'/'events'
        // above, just a couple words longer.
        'presse & mag', 'news and media',
    ];
    if (in_array($normalized, $genericHubTitles, true)) return true;

    $normalizedTitle = preg_replace('/[^a-z0-9]/', '', $normalized);
    $normalizedHost = preg_replace('/[^a-z0-9]/', '', mb_strtolower(preg_replace('/^www\./', '', $host)));
    if ($normalizedTitle === '' || $normalizedHost === '') return false;
    return str_contains($normalizedHost, $normalizedTitle) || str_contains($normalizedTitle, $normalizedHost);
}

/**
 * Hosts that are never going to host a genuine research article — social-
 * media profile pages, confirmed on production to slip through both
 * is_junk_title() and looks_like_site_branding() (e.g. "PLOS One
 * (@plosone.org)" on bsky.app: the crawler followed an outbound link to
 * a publisher's social profile and cataloged it as if it were content).
 * Deliberately narrow and high-confidence only — does NOT include
 * youtube.com/vimeo.com, which are legitimate, intentional sources for
 * the separate video section (content_type='video', videos.php) and must
 * never be caught by this.
 */
const NON_ARTICLE_HOSTS = [
    'bsky.app', 'twitter.com', 'x.com', 'facebook.com', 'instagram.com',
    'linkedin.com', 'threads.net', 'tiktok.com', 'pinterest.com',
];

function is_non_article_host(string $host): bool {
    $host = strtolower(preg_replace('/^www\./', '', $host));
    return in_array($host, NON_ARTICLE_HOSTS, true);
}

/**
 * WordPress (and WordPress-derived platforms like hypotheses.org, used by
 * many academic blogs) auto-generates taxonomy/archive index URLs at
 * predictable paths -- /date/2009/12, /category/foo, /tag/foo, /author/foo,
 * /page/2 -- alongside real post URLs. These are never individual articles,
 * regardless of title or language: a title-based check can't reliably tell
 * "Bibliothekswesen" (a real German word that could theoretically be a
 * genuine post title) from the identical string as a category-index page's
 * auto-generated <title>, but the URL path itself is unambiguous either
 * way. Confirmed on production (2026-08-18): a single seed
 * (archivalia.hypotheses.org) had crawled ~120 of these instead of the
 * blog's actual posts, all correctly identifiable by path alone --
 * "Dezember 2009 – Archivalia" at /date/2009/12, "Bibliothekswesen –
 * Archivalia" at /category/bibliothekswesen, etc. Host-agnostic by design,
 * since this WordPress URL convention isn't specific to one seed and any
 * WordPress-based source could hit the same failure mode -- confirmed the
 * same day on a second, unrelated platform: spectrum.ieee.org uses the
 * identical convention for its own content-type index pages, just with
 * 'type' instead of 'category'/'tag' ('type/whitepaper', 'type/sponsored',
 * 'type/profile', 'type/interview'). Real spectrum.ieee.org articles use
 * plain slug URLs with no 'type/' segment at all (e.g.
 * /x-square-robot-embodied-ai-stack), so this doesn't risk the genuine
 * articles on that same host. Not WordPress-specific despite the function's
 * origin -- named for what it detects, not which platform inspired it.
 */
function is_listing_page_url(string $url): bool {
    $path = parse_url($url, PHP_URL_PATH) ?? '';
    return (bool) preg_match(
        // 'date/YYYY(/MM(/DD)?)?' -- widened from YYYY(/MM)? after
        // confirming on production (2026-08-24) a day-level WordPress
        // archive (/date/2026/08/09) slipped through the original
        // 2-segment-max pattern. 'browse/...' -- confirmed the same day:
        // nrc-publications.canada.ca's /eng/browse/authors/ is the
        // identical "listing page, not an article" pattern as
        // /author/foo, just a different platform's URL convention
        // (common on DSpace/EPrints-style institutional repositories).
        '#/(date/\d{4}(/\d{1,2}){0,2}|category/[^/]+|tag/[^/]+|author/[^/]+|browse/[^/]+|type/[^/]+|page/\d+|comments/feed|feed)/?$#i',
        rtrim($path, '/') . '/'
    );
}

function fetch_generic(string $url): ?array {
    $body = safe_http_get($url);
    if (!$body) return null;
    return extract_generic_metadata($body, $url);
}

/**
 * Split out from fetch_generic() so callers that already have the raw HTML
 * (e.g. the crawler, which also needs the body to look for outbound links)
 * can reuse it instead of fetching the same page twice.
 */
function extract_generic_metadata(string $body, string $url): array {
    $get_meta = function (string $name) use ($body): ?string {
        if (preg_match('#<meta[^>]+(?:property|name)=["\']' . preg_quote($name, '#') . '["\'][^>]+content=["\']([^"\']*)["\']#i', $body, $m)) {
            return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        }
        if (preg_match('#<meta[^>]+content=["\']([^"\']*)["\'][^>]+(?:property|name)=["\']' . preg_quote($name, '#') . '["\']#i', $body, $m)) {
            return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        }
        return null;
    };

    $title = $get_meta('og:title');
    if (!$title && preg_match('#<title[^>]*>(.*?)</title>#is', $body, $m)) {
        $title = html_entity_decode(trim($m[1]), ENT_QUOTES, 'UTF-8');
    }
    if ($title !== null && is_junk_title($title)) {
        $title = null; // caller treats a null title as "skip this page"
    }

    $host = parse_url($url, PHP_URL_HOST) ?: 'Web';
    $sourceName = str_contains($host, 'patents.google.com') ? 'Google Patents' : $host;

    // <html lang="..."> is standard, near-universal markup and far cheaper
    // and more reliable than statistical language detection -- falls back
    // to og:locale (e.g. "de_DE") when a page skips the lang attribute.
    $language = null;
    if (preg_match('#<html[^>]+lang=["\']([a-zA-Z]{2,3})#i', $body, $m)) {
        $language = strtolower($m[1]);
    } elseif (($locale = $get_meta('og:locale')) && preg_match('/^([a-zA-Z]{2,3})/', $locale, $m)) {
        $language = strtolower($m[1]);
    }

    return [
        'title' => $title,
        'authors' => $get_meta('author') ?? $get_meta('citation_author'),
        'abstract' => $get_meta('og:description') ?? $get_meta('description'),
        'published_date' => ($d = $get_meta('article:published_time') ?? $get_meta('citation_publication_date')) ? date('Y-m-d', strtotime($d)) : null,
        'source_name' => $sourceName,
        'image_url' => $get_meta('og:image'),
        'language' => $language,
    ];
}

/**
 * Plain-text snippet of a page's visible body, for classify_subjects() to
 * search when there's no og:description/description meta tag to work with
 * (common on generic crawled pages) -- not stored anywhere, just fed into
 * the classifier as extra text to match keywords against.
 */
function extract_body_text(string $html, int $maxChars = 4000): string {
    $html = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    return mb_substr(trim($text), 0, $maxChars);
}

/**
 * Shared by every validator pass that fetches a page body to reclassify an
 * item (retag_backlog_batch()'s rescue, classify_zero_tag_backlog(),
 * reclassify_general_backlog()) -- reuses that one fetch for both a
 * better classification input AND language detection, instead of each
 * pass calling bare extract_body_text() and discarding everything else
 * extract_generic_metadata() already parses from the same body, leaving
 * language detection to backfill_language_batch() to redundantly re-fetch
 * the identical URL later just to get it.
 *
 * 'synopsis' prefers a real meta-description/og:description (a genuine,
 * curated summary of the page, when one exists) over extract_body_text()'s
 * raw truncated dump of visible text (which frequently opens with
 * navigation/boilerplate before reaching actual article content) --
 * meaningfully better input for classify_subjects() when a page has one,
 * with the same raw-text fallback as before when it doesn't.
 */
/**
 * A meaningful share of items link directly to a PDF (arXiv, Semantic
 * Scholar's openAccessPdf, patent filings) rather than an HTML landing
 * page. Confirmed on production (2026-08-20): running the HTML meta-tag/
 * body-text extractors on raw PDF bytes (binary, often Flate-compressed)
 * doesn't fail, it just silently returns compressed binary noise as if it
 * were real text. Uses smalot/pdfparser (pure-PHP, no external binary --
 * this host has no pdftotext and no PHP PDF extension, checked) via
 * Composer; see composer.json.
 *
 * Runs the actual parse in an isolated CHILD PROCESS
 * (bin/pdf_extract_worker.php), not in-process -- two things were tried
 * and failed here first, both confirmed on production (2026-08-21 through
 * 2026-08-24, a 3-day incident found during a routine hourly check: 770
 * of 864 validator runs failed to complete):
 *   1. A bare in-process parseContent() call: some PDFs make
 *      smalot/pdfparser hit PHP's "Allowed memory size exhausted" fatal
 *      error (confirmed example: a single embedded-font allocation of
 *      320MB against this host's 512M limit, inside the library's own
 *      Font.php). That error class is NOT a catchable Throwable in PHP --
 *      try/catch around the call does nothing -- and terminates the
 *      whole process immediately.
 *   2. Wrapping the call in a pcntl_alarm() hard timeout: doesn't help
 *      either, since a memory-exhaustion fatal error isn't a hang for a
 *      signal to interrupt -- it kills the process synchronously the
 *      moment the allocation is attempted, before any alarm could fire.
 * A crash inside a THIRD-PARTY library that neither try/catch nor a
 * signal can stop only leaves one real option: don't let it run in the
 * process that matters. The worker gets its own 256M memory_limit and
 * runs under `timeout` for a wall-clock cap too -- if it OOMs or hangs,
 * only it dies, and this function just sees a failed/empty child
 * invocation, indistinguishable from any other "couldn't extract
 * anything" case.
 */
function extract_pdf_text(string $pdfBytes, int $maxChars = 20000): string {
    // Guards against pathological inputs (a multi-hundred-page PDF) eating
    // real time/memory even in the isolated worker -- most real academic
    // PDFs are a few MB; a large one is also disproportionately likely to
    // be slow/complex to parse, not just slow to download.
    if (strlen($pdfBytes) > 8 * 1024 * 1024) {
        return '';
    }
    $workerPath = __DIR__ . '/../bin/pdf_extract_worker.php';
    if (!is_file($workerPath)) {
        return ''; // shouldn't happen in a normal deploy, but degrade quietly rather than warn on every call
    }

    $tmpPath = tempnam(sys_get_temp_dir(), 'reshub_pdf_');
    if ($tmpPath === false) {
        return '';
    }
    try {
        file_put_contents($tmpPath, $pdfBytes);
        // `timeout` (GNU coreutils, confirmed present) is the wall-clock
        // backstop; the worker's own ini_set('memory_limit', ...) is the
        // memory backstop. escapeshellarg() on both paths -- $tmpPath is
        // ours, but defense in depth costs nothing here.
        $cmd = 'timeout 15 php ' . escapeshellarg($workerPath) . ' ' . escapeshellarg($tmpPath) . ' 2>/dev/null';
        $output = @shell_exec($cmd);
        return $output ? mb_substr(trim($output), 0, $maxChars) : '';
    } finally {
        @unlink($tmpPath);
    }
}

function enrich_from_fetched_body(string $body, string $url): array {
    if (str_starts_with($body, '%PDF-')) {
        return ['synopsis' => extract_pdf_text($body), 'language' => null];
    }

    $meta = extract_generic_metadata($body, $url);
    $synopsis = trim((string) ($meta['abstract'] ?? ''));
    if ($synopsis === '') {
        $synopsis = extract_body_text($body);
    }
    return ['synopsis' => $synopsis, 'language' => $meta['language'] ?? null];
}
