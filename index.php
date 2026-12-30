<?php
declare(strict_types=1);
/**
 * commit-chart: one-file "when does the work happen?" chart.
 *
 * User submits a git URL -> we do a blobless clone
 *   git clone --filter=blob:none --no-checkout <url>
 * (commit metadata only, no project files), read `git log`, and render an
 * interactive HTML chart: contribution calendar + day-by-hour heatmap.
 *
 * Requirements: PHP 8.0+, the `git` binary on the server, proc_open enabled.
 * Deploy by uploading this single file to any PHP host.
 */

// ------------------------------------------------------------------ config

const CLONE_TIMEOUT = 120;      // seconds allowed for git clone
const LOG_TIMEOUT   = 30;       // seconds allowed for git log
const CACHE_TTL     = 7200;     // cache results per URL this many seconds (0 = off)
const MAX_COMMITS   = 300000;   // refuse absurdly large histories
const BLOCK_PRIVATE = true;     // SSRF guard: refuse internal/private addresses
const GRID_MAX_DAYS = 1500;     // hour-grid rows rendered (most recent N days)

// ------------------------------------------------------------------ dispatch

header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
if (function_exists('set_time_limit')) { @set_time_limit(CLONE_TIMEOUT + LOG_TIMEOUT + 30); }

$page = isset($_GET['page']) && is_string($_GET['page']) ? $_GET['page'] : '';
if ($page === 'privacy' || $page === 'terms') {
    echo legal_page($page);
    exit;
}

$url = isset($_GET['url']) && is_string($_GET['url']) ? trim($_GET['url']) : '';
if ($url === '' && isset($_SERVER['PATH_INFO']) && is_string($_SERVER['PATH_INFO'])) {
    $url = trim(ltrim($_SERVER['PATH_INFO'], '/'));          // /index.php/github.com/owner/repo
}
if ($url !== '' && !preg_match('#^(https?|git|ssh)://#i', $url) && !str_starts_with($url, 'git@')) {
    // pretty form: github.com/owner/repo (schema stripped in the link)
    $url = 'https://' . preg_replace('#^([A-Za-z0-9._-]+):#', '$1/', ltrim($url, '/'));
}

if ($url === '') {
    echo form_page(null);
    exit;
}

$verr = validate_url($url);
if ($verr !== null) {
    echo form_page($verr);
    exit;
}

try {
    $data = fetch_chart_data($url, isset($_GET['refresh']) && $_GET['refresh'] !== '0');
    echo chart_page($data, repo_label($url), $url);
} catch (RuntimeException $ex) {
    echo form_page($ex->getMessage());
}

// ------------------------------------------------------------------ helpers

function e(?string $s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/** scheme://host + the directory this script lives in. */
function base_url(): string {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? 'localhost');
    $dir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php'), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir;
}

/** Pretty path-style URL: /gitmap/github.com/owner/repo (schema stripped). */
function pretty_url(string $repo): string {
    return base_url() . '/' . preg_replace('#^(?:https?|git|ssh)://#i', '', $repo);
}

/** "1,532 commits · 191 active days · Feb 9 – Dec 23, 2026" */
function og_description(array $data): string {
    $total = 0; $active = [];
    foreach ($data['cells'] as $c) { $total += $c[2]; $active[$c[0]] = true; }
    $dates = array_values($data['dates']); $n = count($dates);
    $f = fn(string $iso) => (new DateTime($iso . ' 12:00:00', new DateTimeZone('UTC')))->format('M j');
    $y0 = substr($dates[0], 0, 4);
    $y1 = substr($dates[$n - 1], 0, 4);
    if ($y0 === $y1) {
        $range = $f($dates[0]) . ($n > 1 ? ' – ' . $f($dates[$n - 1]) : '') . ', ' . $y0;
    } else {
        $range = $f($dates[0]) . ', ' . $y0 . ' – ' . $f($dates[$n - 1]) . ', ' . $y1;
    }
    return number_format($total) . ' commits · ' . count($active) . ' active days · ' . $range;
}

/** Returns an error message, or null if the URL is acceptable. */
function validate_url(string $url): ?string {
    if ($url === '' || strlen($url) > 2000) return 'Please enter a repository URL.';
    if ($url[0] === '-')                    return 'Invalid URL.';

    $schemeOk = preg_match('#^(https?|git|ssh)://[A-Za-z0-9._~%/@:+-]+$#i', $url)
             || preg_match('#^[A-Za-z0-9._+-]+@[A-Za-z0-9._-]+:[A-Za-z0-9._/-]+$#', $url); // git@host:path
    if (!$schemeOk) {
        return 'Only https://, http://, git://, ssh:// or git@host:path URLs are supported.';
    }

    if (BLOCK_PRIVATE) {
        $host = '';
        if (preg_match('#^[A-Za-z0-9._+-]+@([A-Za-z0-9._-]+):#', $url, $m)) {
            $host = $m[1];                                   // git@host:path
        } elseif (preg_match('#^(?:https?|git|ssh)://(?:[^@/]*@)?([A-Za-z0-9._-]+)#i', $url, $m)) {
            $host = $m[1];                                   // scheme://user@host/...
        }
        if ($host !== '' && !preg_match('/^\d{1,3}(\.\d{1,3}){3}$/', $host)) {
            $ips = gethostbynamel($host);                   // best-effort SSRF guard
            if ($ips !== false) {
                foreach ($ips as $ip) {
                    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                        return 'Refusing to clone from internal/private addresses.';
                    }
                }
            }
        } elseif ($host !== '' && !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return 'Refusing to clone from internal/private addresses.';
        }
    }
    return null;
}

/** "https://github.com/owner/repo.git" -> "owner/repo" */
function repo_label(string $url): string {
    $u = preg_replace('#^(?:https?|git|ssh)://#', '', $url);
    $u = preg_replace('#^[^@/]+@#', '', $u);                // drop user@
    $u = preg_replace('#^([A-Za-z0-9._-]+):#', '$1/', $u);  // host:path -> host/path
    $u = preg_replace('#\.git$#i', '', $u);
    $parts = array_values(array_filter(explode('/', $u), fn($p) => $p !== ''));
    $n = count($parts);
    return $n >= 2 ? implode('/', array_slice($parts, -2)) : ($parts[0] ?? $url);
}

/** Run a command without a shell (array argv). Returns [exitCode, stdout, stderr]. */
function run(array $cmd, int $timeout): array {
    $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return [-1, '', 'could not start git (is proc_open disabled on this host?)'];
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = ''; $err = ''; $t0 = microtime(true); $st = [];
    while (true) {
        $c = stream_get_contents($pipes[1]); if ($c !== false && $c !== '') $out .= $c;
        $c = stream_get_contents($pipes[2]); if ($c !== false && $c !== '') $err .= $c;
        $st = proc_get_status($proc);
        if (!$st['running']) break;
        if (microtime(true) - $t0 > $timeout) {
            proc_terminate($proc, 9);
            usleep(100000);
            $c = stream_get_contents($pipes[1]); if ($c !== false && $c !== '') $out .= $c;
            $c = stream_get_contents($pipes[2]); if ($c !== false && $c !== '') $err .= $c;
            fclose($pipes[1]); fclose($pipes[2]); proc_close($proc);
            return [-1, $out, "timed out after {$timeout}s"];
        }
        usleep(20000);
    }
    $c = stream_get_contents($pipes[1]); if ($c !== false && $c !== '') $out .= $c;
    $c = stream_get_contents($pipes[2]); if ($c !== false && $c !== '') $err .= $c;
    fclose($pipes[1]); fclose($pipes[2]); proc_close($proc);
    return [(int)($st['exitcode'] ?? -1), $out, $err];
}

function git_env(): array {
    // putenv() so the child inherits them (proc_open env would replace everything)
    putenv('GIT_TERMINAL_PROMPT=0');                        // never prompt for credentials
    putenv('GIT_SSH_COMMAND=ssh -oBatchMode=yes -oStrictHostKeyChecking=accept-new');
    putenv('GIT_LFS_SKIP_SMUDGE=1');
    return [];
}

function rrmdir(string $dir): void {
    if (!is_dir($dir)) return;
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') continue;
        $path = $dir . '/' . $item;
        is_dir($path) && !is_link($path) ? rrmdir($path) : @unlink($path);
    }
    @rmdir($dir);
}

function cache_path(string $url): ?string {
    static $dir;
    if ($dir === null) {
        $dir = __DIR__ . '/.chart-cache';
        if (!is_dir($dir) && !@mkdir($dir, 0o777, true)) {
            $dir = sys_get_temp_dir() . '/commit-chart-cache';
            if (!is_dir($dir) && !@mkdir($dir, 0o777, true)) return null;
        }
    }
    return $dir . '/' . sha1($url) . '.json';
}

function tidy_err(string $err): string {
    $err = trim(preg_replace('/\s+/', ' ', strip_tags($err)) ?? '');
    if (strlen($err) <= 300) return $err;
    // UTF-8-safe truncation without mbstring: cut at 300 bytes, then drop the
    // last character entirely if it was sliced mid-sequence.
    $cut = substr($err, 0, 300);
    $i = strlen($cut) - 1;
    while ($i >= 0 && (ord($cut[$i]) & 0xC0) === 0x80) $i--;   // walk back over continuation bytes
    if ($i < 0) return '…';
    $b = ord($cut[$i]);
    $len = $b < 0x80 ? 1 : ($b >= 0xF0 ? 4 : ($b >= 0xE0 ? 3 : 2)); // expected length of this char
    if ($i + $len !== strlen($cut)) $cut = substr($cut, 0, $i);     // incomplete -> drop it
    return $cut . '…';
}

/** Clone (blobless), read the log, aggregate. Returns dates, cells, and distinct-author counts. */
function fetch_chart_data(string $url, bool $force = false): array {
    if (CACHE_TTL > 0 && !$force) {
        $cf = cache_path($url);
        if ($cf !== null && is_file($cf) && filemtime($cf) > time() - CACHE_TTL) {
            $c = json_decode((string)@file_get_contents($cf), true);
            if (is_array($c) && isset($c['dates'], $c['cells'], $c['authors'], $c['authorsAll'])) return $c;
        }
    }

    git_env();
    $tmp = sys_get_temp_dir() . '/cc-' . bin2hex(random_bytes(8));
    try {
        [$code, , $err] = run(['git', 'clone', '--filter=blob:none', '--no-checkout',
                               '--single-branch', '--quiet', '--', $url, $tmp], CLONE_TIMEOUT);
        if ($code !== 0) {
            $msg = tidy_err($err);
            if (stripos($msg, 'could not read Username') !== false
                || stripos($msg, 'not found') !== false
                || stripos($msg, 'repository') !== false) {
                throw new RuntimeException('Could not clone that repository. Is it public? ' . $msg);
            }
            throw new RuntimeException('Clone failed: ' . $msg);
        }

        [$code, $log, $err2] = run(['git', '-C', $tmp, 'log',
                                    '--pretty=format:%ad|%ae', '--date=format:%Y-%m-%d %H'], LOG_TIMEOUT);
        if ($code !== 0) {
            throw new RuntimeException(str_contains($err2, 'any commits')
                ? 'That repository has no commits.'
                : 'Could not read the commit log: ' . tidy_err($err2));
        }
    } finally {
        rrmdir($tmp);
    }

    $data = aggregate_log($log);

    if (CACHE_TTL > 0) {
        $cf = cache_path($url);
        if ($cf !== null) @file_put_contents($cf, json_encode($data), LOCK_EX);
    }
    return $data;
}

/** Parse "YYYY-MM-DD HH|email" lines into a contiguous day list, [dayIdx, hour, count] cells, and distinct author counts. */
function aggregate_log(string $log): array {
    $counts = []; $dates = []; $authorsY = []; $authorsAll = [];
    foreach (preg_split('/\R/', trim($log)) ?: [] as $line) {
        if ($line === '') continue;
        $bar = strpos($line, '|');
        $who = $bar === false ? '' : strtolower(substr($line, $bar + 1));
        $rest = $bar === false ? $line : substr($line, 0, $bar);
        $sp = strrpos($rest, ' ');
        if ($sp === false) continue;
        $d = substr($rest, 0, $sp);
        $h = (int)substr($rest, $sp + 1);
        $counts[$d . '|' . $h] = ($counts[$d . '|' . $h] ?? 0) + 1;
        $dates[$d] = true;
        if ($who !== '') {
            $authorsY[substr($d, 0, 4)][$who] = true;
            $authorsAll[$who] = true;
        }
    }
    if (!$counts) throw new RuntimeException('That repository has no commits.');

    $total = array_sum($counts);
    if ($total > MAX_COMMITS) {
        throw new RuntimeException(number_format($total) . ' commits is too many to chart (cap: '
            . number_format(MAX_COMMITS) . ').');
    }

    $dates = array_keys($dates);
    sort($dates);
    $start = strtotime($dates[0] . ' 00:00:00 UTC');
    $end   = strtotime($dates[count($dates) - 1] . ' 00:00:00 UTC');
    $all = [];
    for ($t = $start; $t <= $end; $t += 86400) $all[] = gmdate('Y-m-d', $t);

    $idx = array_flip($all);
    $cells = [];
    foreach ($counts as $k => $c) {
        [$d, $h] = explode('|', $k);
        $cells[] = [(int)$idx[$d], (int)$h, $c];
    }
    usort($cells, fn($a, $b) => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);

    $authByYear = [];
    foreach ($authorsY as $y => $set) $authByYear[(string)$y] = count($set);

    return ['dates' => $all, 'cells' => $cells,
            'authors' => $authByYear, 'authorsAll' => count($authorsAll)];
}
// ------------------------------------------------------------------ pages

function chart_page(array $data, string $label, string $url): string {
    return str_replace(
        ['__TITLE__', '__REPO__', '__GRIDMAX__', '__DATES__', '__CELLS__', '__AUTHORS__', '__OGDESC__', '__OGURL__', '__REFRESH__', '__BASE__'],
        [
            e($label),
            json_encode($label, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
            (string)GRID_MAX_DAYS,
            json_encode(array_values($data['dates'])),
            json_encode(array_values($data['cells'])),
            json_encode(['all' => (int)($data['authorsAll'] ?? 0), 'years' => (object)($data['authors'] ?? [])]),
            e(og_description($data)),
            e(pretty_url($url)),
            e(pretty_url($url) . '?refresh=1'),
            e(base_url()),
        ],
        template()
    );
}

function form_page(?string $error): string {
    return str_replace(['__ERR__', '__OGURL__', '__BASE__'],
        [$error !== null ? '<div class="err">' . e($error) . '</div>' : '', e(base_url()), e(base_url())],
        <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Fjalla+One&display=swap" rel="stylesheet">
<title>GitMap</title>
<meta property="og:type" content="website">
<meta property="og:site_name" content="GitMap">
<meta property="og:title" content="GitMap">
<meta property="og:description" content="Paste a git repository URL and get an interactive chart of when the work happens: a contribution calendar plus a day-by-hour heatmap.">
<meta property="og:url" content="__OGURL__">
<style>
  :root{--fg:#1f2328;--muted:#656d76;--border:#d1d9e0;--card:#f6f8fa;--accent:#1a7f37;}
  *{box-sizing:border-box}
  body{margin:0;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Helvetica,Arial,sans-serif;color:var(--fg);background:#fff;display:flex;justify-content:center}
  .wrap{max-width:600px;width:100%;padding:72px 24px}
  h1{font-family:'Fjalla One',-apple-system,BlinkMacSystemFont,"Segoe UI",Helvetica,Arial,sans-serif;font-weight:400;font-size:28px;margin:0 0 4px;color:var(--accent)}
  .sub{color:var(--muted);margin:0 0 28px;font-size:14px;line-height:1.55}
  form{display:flex;gap:8px}
  input[type=text]{flex:1;padding:10px 12px;border:1px solid var(--border);border-radius:8px;font-size:14px;background:var(--card);color:var(--fg)}
  input[type=text]:focus{outline:2px solid var(--accent);outline-offset:-1px;background:#fff}
  button{padding:10px 18px;border:0;border-radius:8px;background:var(--accent);color:#fff;font-size:14px;font-weight:600;cursor:pointer}
  button:hover{filter:brightness(1.12)}
  a{color:var(--accent)}
  .err{background:#ffebe9;border:1px solid rgba(255,129,130,.4);color:#cf222e;padding:10px 14px;border-radius:8px;font-size:13px;margin-bottom:18px;line-height:1.5}
  .examples{margin:18px 0 0}
  .examples .lbl{display:block;font-size:13px;color:var(--muted);font-weight:600;margin-bottom:10px}
  .ex{display:inline-block;padding:8px 14px;margin:0 6px 6px 0;border:1px solid var(--accent);border-radius:999px;background:#eaf7ee;color:var(--accent);font-size:13px;font-weight:600;text-decoration:none}
  .ex:hover{background:var(--accent);color:#fff}
  .note{color:var(--muted);font-size:12px;margin-top:20px;line-height:1.65}
  code{background:var(--card);border:1px solid var(--border);border-radius:4px;padding:1px 5px;font-size:11px}
</style>
</head>
<body>
<div class="wrap">
  <h1>GitMap</h1>
  <p class="sub">Paste a git repository URL and get an interactive chart of when the work happens: a contribution calendar plus a day-by-hour heatmap.</p>
  __ERR__
  <form method="get" action="__BASE__/" id="f">
    <input type="text" name="url" placeholder="github.com/owner/repo" required autofocus>
    <button type="submit">Chart it</button>
  </form>
  <p class="examples"><span class="lbl">Try an example:</span>
    <a class="ex" href="__BASE__/github.com/pydantic/pydantic">Pydantic</a>
    <a class="ex" href="__BASE__/github.com/day50-dev/saseo">Saseo</a>
    <a class="ex" href="__BASE__/github.com/signalapp/Signal-Android">Signal</a></p>
  <script>
  // http(s) URLs go to the pretty path (/gitmap/github.com/owner/repo) instead of
  // an encoded ?url=. Anything else (git@, ssh://, git://) uses the plain GET form.
  document.getElementById("f").addEventListener("submit", function (ev) {
    var v = this.elements.url.value.trim();
    if (!v) return;
    var m = v.match(/^https?:\/\/(.+)$/i);
    if (!m) return;
    ev.preventDefault();
    location.href = "__BASE__/" + m[1];
  });
  </script>
  <p class="note">The server does a blobless clone (<code>--filter=blob:none --no-checkout</code>), so only commit metadata is fetched, no project files. Public repos only; results are cached for 2 hours.</p>
  <p class="note"><a href="__BASE__/?page=privacy">Privacy policy</a> · <a href="__BASE__/?page=terms">Terms of use</a> · <a href="https://github.com/kristopolous/gitmap">Source</a></p>
</div>
</body>
</html>
HTML);
}

/** Privacy policy / terms of use, rendered in the same voice as the app. */
function legal_page(string $kind): string {
    $title = $kind === 'privacy' ? 'Privacy policy' : 'Terms of use';
    $body = $kind === 'privacy' ? privacy_body() : terms_body();
    return str_replace(['__TITLE__', '__BASE__', '__BODY__'],
        [e($title), e(base_url()), $body],
        <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>__TITLE__ · GitMap</title>
<style>
  :root{--fg:#1f2328;--muted:#656d76;--border:#d1d9e0;--card:#f6f8fa;--accent:#1a7f37;}
  *{box-sizing:border-box}
  body{margin:0;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Helvetica,Arial,sans-serif;color:var(--fg);background:#fff;display:flex;justify-content:center}
  .wrap{max-width:720px;width:100%;padding:48px 24px 64px;line-height:1.65;font-size:14px}
  h1{font-size:24px;margin:0 0 4px}
  .sub{color:var(--muted);margin:0 0 28px;font-size:13px}
  h2{font-size:16px;margin:28px 0 8px}
  a{color:var(--accent)}
  code{background:var(--card);border:1px solid var(--border);border-radius:4px;padding:1px 5px;font-size:12px}
  ul{padding-left:22px}
  li{margin-bottom:8px}
  .back{display:inline-block;margin-top:36px;font-size:13px}
  footer{color:var(--muted);font-size:12px;border-top:1px solid var(--border);padding-top:12px;margin-top:16px}
</style>
</head>
<body>
<div class="wrap">
  <h1>__TITLE__</h1>
  <p class="sub">GitMap · last updated December 24, 2026</p>
  __BODY__
  <a class="back" href="__BASE__/">← back to GitMap</a>
  <footer>GitMap is MIT-licensed · <a href="https://github.com/kristopolous/gitmap">source</a></footer>
</div>
</body>
</html>
HTML);
}

function privacy_body(): string {
    return <<<'HTML'
<h2>The short version</h2>
<p>GitMap charts when work happens in a public git repository. It does not
collect personal information, set cookies, or track you.</p>

<h2>What happens when you use it</h2>
<ul>
<li>You submit a repository URL. The server runs a blobless clone of that
repository into a temporary directory and reads commit dates from
<code>git log</code>.</li>
<li>Only commit metadata is read, and only aggregated into counts by day,
hour, and weekday. Author names, email addresses, commit messages, and file
contents are never read, stored, or displayed.</li>
<li>The temporary clone is deleted as soon as the chart is generated.</li>
<li>results are cached on the server for 2 hours so repeat requests
don't re-clone. The cache holds the URL you submitted and the aggregated
counts, nothing else, and entries expire on their own.</li>
<li>Like any web server, the host may record your IP address and the
requested URL in standard access logs. That data isn't used for anything
here, and requests aren't otherwise associated with individuals.</li>
</ul>

<h2>Cookies, analytics, external resources</h2>
<p>The app sets no cookies and includes no analytics or tracking scripts.
The one external resource it loads is the Fjalla One display font from
Google Fonts; that request reaches Google's servers and is governed by
their privacy policy. Everything else on the page is self-contained.</p>

<h2>Third parties</h2>
<p>The repository you chart is served by its own host (usually GitHub).
Your interaction with that host is governed by its terms and privacy
policy, not this one.</p>

<h2>Changes</h2>
<p>This policy may be updated as the app changes; the
<a href="https://github.com/kristopolous/gitmap">repository history</a> shows
every revision. Questions: open an issue there.</p>
HTML;
}

function terms_body(): string {
    return <<<'HTML'
<h2>The short version</h2>
<p>GitMap is a free, MIT-licensed tool, provided as-is. Be reasonable, chart
public repositories, and don't break it.</p>

<h2>The service</h2>
<p>GitMap generates charts of commit activity from the metadata of public
git repositories. It is offered free of charge, "as is" and "as available",
with the disclaimers below.</p>

<h2>Acceptable use</h2>
<ul>
<li><strong>Public repositories only.</strong> The service has no credentials
and will not reach private or restricted repositories; requests aimed at
internal or private network addresses are refused.</li>
<li><strong>Be reasonable.</strong> Don't hammer the service with automated
requests beyond what a person browsing would generate. Excessive use may be
rate-limited or blocked.</li>
<li><strong>Lawful use only.</strong> Don't use the service to facilitate
anything unlawful.</li>
</ul>

<h2>Content and accuracy</h2>
<ul>
<li>Charts are derived from git metadata published by repository owners.
That data belongs to them and to the authors who created it.</li>
<li>Commit dates and times come from each author's own clock and timezone.
GitMap does not correct, verify, or guarantee their accuracy.</li>
<li>No promise is made that the service is correct, complete, or available
at any given time.</li>
</ul>

<h2>Warranty and liability</h2>
<p>The software is licensed under the MIT license (see the
<a href="https://github.com/kristopolous/gitmap/blob/main/LICENSE">LICENSE</a>).
To the maximum extent permitted by applicable law, the author disclaims all
warranties, express or implied, and is not liable for any damages (direct,
indirect, incidental, or consequential) arising from use of, or inability
to use, the service.</p>

<h2>Changes and termination</h2>
<p>The service may change or stop at any time without notice. These terms may
be updated; continued use after a change constitutes acceptance. Questions:
open an issue in the repository.</p>
HTML;
}

function template(): string {
    return <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Fjalla+One&display=swap" rel="stylesheet">
<title>__TITLE__ · GitMap</title>
<meta property="og:type" content="website">
<meta property="og:site_name" content="GitMap">
<meta property="og:title" content="__TITLE__ · GitMap">
<meta property="og:description" content="__OGDESC__">
<meta property="og:url" content="__OGURL__">
<style>
  :root{--fg:#1f2328;--muted:#656d76;--border:#d1d9e0;--card:#f6f8fa;--accent:#1a7f37;}
  *{box-sizing:border-box}
  body{margin:0;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Helvetica,Arial,sans-serif;color:var(--fg);background:#fff}
  .wrap{max-width:1080px;margin:0 auto;padding:32px 24px 64px}
  h1{font-size:24px;margin:0 0 4px}
  .top{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin:0 0 28px}
  .brand{font-family:'Fjalla One',-apple-system,BlinkMacSystemFont,"Segoe UI",Helvetica,Arial,sans-serif;font-weight:400;font-size:20px;color:var(--accent);text-decoration:none}
  .share{padding:6px 13px;border:1px solid var(--border);border-radius:8px;background:var(--card);color:var(--fg);font-size:13px;font-weight:600;cursor:pointer;font-family:inherit}
  .topbtns{display:flex;gap:8px}
  a.share{text-decoration:none;display:inline-block}
  .share:hover{border-color:var(--accent);color:var(--accent)}
  .sub{color:var(--muted);margin:0 0 24px;font-size:14px}
  .stats{display:flex;gap:12px;flex-wrap:wrap;margin-bottom:40px}
  .card{background:var(--card);border:1px solid var(--border);border-radius:8px;padding:10px 16px;min-width:150px}
  .card .v{font-size:20px;font-weight:700}
  .card .k{font-size:12px;color:var(--muted);white-space:nowrap}
  .card .d{font-size:10px;color:var(--muted);margin-top:2px}
  .years{display:flex;gap:6px;flex-wrap:wrap;margin:0 0 16px}
  .years[hidden]{display:none}
  .yr{padding:4px 11px;border:1px solid var(--border);border-radius:999px;background:var(--card);
      color:var(--muted);font-size:12px;font-weight:600;font-family:inherit;cursor:pointer}
  .yr:hover{border-color:var(--accent);color:var(--accent)}
  .yr.on{background:var(--accent);border-color:var(--accent);color:#fff}
  section{margin-bottom:48px}
  h2{font-size:16px;margin:0 0 4px}
  .hint{color:var(--muted);font-size:13px;margin:0 0 14px}

  /* calendar */
  .cal{display:flex;gap:10px}
  .cal-days{display:grid;grid-template-rows:repeat(7,15px);gap:3px;margin-top:21px;font-size:10px;color:var(--muted)}
  .cal-days span{line-height:15px}
  .cal-weeks{display:flex;gap:3px;flex:1;min-width:0;overflow-x:auto;padding-bottom:6px}
  .week{display:grid;grid-template-rows:18px repeat(7,15px);gap:3px}
  .month{font-size:10px;color:var(--muted)}
  .cell{width:15px;height:15px;border-radius:3px;background:#ebedf0;cursor:pointer}
  .cell.empty{visibility:hidden}
  .cell.sel{outline:2px solid var(--fg);outline-offset:1px}
  .legend{display:flex;align-items:center;gap:4px;margin-top:10px;font-size:11px;color:var(--muted)}
  .legend .cell{cursor:default}

  /* hour grid */
  #hourGrid{overflow-x:auto;padding-bottom:4px}
  .hg-head,.hg-row{display:flex;align-items:center;gap:10px;min-width:560px}
  .hg-label{width:92px;flex:none;font-size:11px;color:var(--muted);text-align:right;padding-right:2px;
            position:sticky;left:0;background:#fff;z-index:1;
            align-self:stretch;display:flex;align-items:center;justify-content:flex-end}
  .hg-cells{flex:1;display:grid;grid-template-columns:repeat(24,1fr);gap:2px}
  .hg-head .hg-cells{margin-bottom:4px}
  .hg-head span{font-size:9px;color:var(--muted);text-align:center}
  .hg-row{margin-bottom:2px;border-radius:6px;padding:1px 0}
  .hg-row.sel{background:#eaf7ee}
  .hg-row.sel .hg-label{color:var(--accent);font-weight:600;background:#eaf7ee}
  .hcell{height:18px;border-radius:3px;background:#ebedf0;cursor:pointer}

  /* bars */
  .charts{display:flex;gap:40px;flex-wrap:wrap}
  .chart-hour{flex:2;min-width:440px}
  .chart-dow{flex:1;min-width:260px}
  .bars{display:flex;align-items:flex-end;gap:2px;height:150px;border-bottom:1px solid var(--border)}
  .bar{flex:1;border-radius:2px 2px 0 0;background:var(--accent);min-height:1px;cursor:pointer}
  .xlabels{display:flex;gap:2px;margin-top:4px}
  .xlabels span{flex:1;font-size:9px;color:var(--muted);text-align:center}
  .dowbars .bar{border-radius:4px 4px 0 0}
  .dowval{font-size:11px;font-weight:600;text-align:center;margin-bottom:2px}

  .tip{position:fixed;z-index:10;background:#1f2328;color:#fff;padding:6px 10px;border-radius:6px;
       font-size:12px;pointer-events:none;opacity:0;transition:opacity .08s;white-space:nowrap;line-height:1.5}
  footer{color:var(--muted);font-size:12px;border-top:1px solid var(--border);padding-top:12px}
  footer a{color:var(--accent)}
  @media(max-width:640px){
    .hg-label{width:74px;font-size:10px}
    .hg-head,.hg-row{min-width:520px}
    .chart-hour,.chart-dow{min-width:100%}
    .card{min-width:calc(50% - 6px)}
  }
</style>
</head>
<body>
<div class="wrap">
  <header class="top">
    <a class="brand" href="__BASE__/">GitMap</a>
    <div class="topbtns">
      <a class="share" id="refreshLink" href="__REFRESH__" title="Re-fetch from the repository, skipping the cache">Refresh</a>
      <button class="share" id="shareBtn" type="button">Share</button>
    </div>
  </header>
  <h1>__TITLE__</h1>
  <p class="sub" id="sub"></p>
  <div class="years" id="years" hidden></div>
  <div class="stats" id="stats"></div>

  <section>
    <h2>Calendar</h2>
    <p class="hint">Each square is a day, darker = more commits. Click a day to jump to its hour-by-hour row below.</p>
    <div class="cal">
      <div class="cal-days"><span>Mon</span><span></span><span>Wed</span><span></span><span>Fri</span><span></span><span>Sun</span></div>
      <div class="cal-weeks" id="calWeeks"></div>
    </div>
    <div class="legend">Less
      <span class="cell" style="background:#ebedf0"></span>
      <span class="cell" style="background:#9be9a8"></span>
      <span class="cell" style="background:#40c463"></span>
      <span class="cell" style="background:#30a14e"></span>
      <span class="cell" style="background:#216e39"></span> More
    </div>
  </section>

  <section>
    <h2>Totals</h2>
    <div class="charts">
      <div class="chart-hour"><h2 style="font-size:14px">By hour of day</h2><div class="bars" id="hourBars"></div><div class="xlabels" id="hourX"></div></div>
      <div class="chart-dow"><h2 style="font-size:14px">By weekday</h2><div class="bars dowbars" id="dowBars"></div><div class="xlabels" id="dowX"></div></div>
    </div>
  </section>

  <section>
    <h2>Hour by hour</h2>
    <p class="hint">One row per day, one column per hour (local time). The white ring marks each day's busiest hour.</p>
    <div id="hourGrid"></div>
    <p class="hint" id="hgNote" hidden style="margin-top:10px"></p>
  </section>

  <footer>Generated from <code>git log</code> · hover anything for details · <a href="__BASE__/">chart another repo</a> · <a href="__BASE__/?page=privacy">privacy</a> · <a href="__BASE__/?page=terms">terms</a> · <a href="https://github.com/kristopolous/gitmap">source</a>, MIT license</footer>
</div>
<div class="tip" id="tip"></div>

<script>
const DATES = __DATES__;   // every day in range, ISO strings
const CELLS = __CELLS__;   // [dateIndex, hour, count]
const REPO = __REPO__;
const GRID_MAX_DAYS = __GRIDMAX__;
const AUTHORS = __AUTHORS__;   // {all: N, years: {YYYY: N}} distinct author emails

// ---------- data prep ----------
const yearOf = iso => iso.slice(0, 4);
const byDate = DATES.map((iso, i) => ({ iso, i, year: yearOf(iso), total: 0, hours: new Array(24).fill(0), peak: -1 }));
for (const [di, h, c] of CELLS) { const d = byDate[di]; d.total += c; d.hours[h] += c; }
let maxCell = 1;
byDate.forEach(d => {
  let m = -1;
  d.hours.forEach((v, h) => { if (v > m) { m = v; d.peak = h; } });
  if (m > maxCell) maxCell = m;
});
byDate.forEach(d => {
  const dow = (new Date(+d.iso.slice(0,4), +d.iso.slice(5,7)-1, +d.iso.slice(8,10))).getDay(); // 0=Sun
  d.dow = (dow + 6) % 7; // 0=Mon
});
const DI_OF = new Map();
DATES.forEach((iso, i) => DI_OF.set(iso, i));
const totalAll = CELLS.reduce((s, c) => s + c[2], 0);

// ---------- helpers ----------
const $ = id => document.getElementById(id);
function el(tag, cls, parent) { const e = document.createElement(tag); if (cls) e.className = cls; if (parent) parent.appendChild(e); return e; }
const MONTHS = ["Jan","Feb","Mar","Apr","May","Jun","Jul","Aug","Sep","Oct","Nov","Dec"];
const DAYS = ["Mon","Tue","Wed","Thu","Fri","Sat","Sun"];
function parseISO(iso) { return new Date(+iso.slice(0,4), +iso.slice(5,7)-1, +iso.slice(8,10)); }
function fmtShort(d) { return MONTHS[d.getMonth()] + " " + d.getDate(); }
function fmtLong(d) { return DAYS[(d.getDay()+6)%7] + ", " + fmtShort(d) + ", " + d.getFullYear(); }

const STOPS = [[235,237,240],[155,233,168],[64,196,99],[48,161,78],[33,110,57]];
function heat(c) {
  if (!c) return "#ebedf0";
  const t = Math.pow(c / maxCell, 0.45);
  const x = t * (STOPS.length - 1);
  const i = Math.min(STOPS.length - 2, Math.floor(x));
  const f = x - i;
  const col = STOPS[i].map((v, k) => Math.round(v + (STOPS[i+1][k] - v) * f));
  return `rgb(${col[0]},${col[1]},${col[2]})`;
}

// tooltip
const tip = $("tip");
function showTip(html, x, y) {
  tip.innerHTML = html;
  tip.style.opacity = 1;
  const w = tip.offsetWidth, h = tip.offsetHeight;
  let left = x + 14, top = y - h - 10;
  if (left + w > innerWidth - 8) left = x - w - 14;
  if (top < 8) top = y + 18;
  tip.style.left = left + "px";
  tip.style.top = top + "px";
}
function hideTip() { tip.style.opacity = 0; }
function bindTip(node, htmlFn) {
  node.addEventListener("mousemove", e => showTip(htmlFn(), e.clientX, e.clientY));
  node.addEventListener("mouseleave", hideTip);
}

// ---------- year tabs ----------
const yearTotals = {};
byDate.forEach(d => { yearTotals[d.year] = (yearTotals[d.year] || 0) + d.total; });
const YEARS = Object.keys(yearTotals).sort();
let yearSel = null;
if (YEARS.length > 1 && DATES.length > GRID_MAX_DAYS) yearSel = YEARS[YEARS.length - 1];
if (YEARS.includes(location.hash.slice(1))) yearSel = location.hash.slice(1);

function selectedDays() {
  return yearSel === null ? byDate : byDate.filter(d => d.year === yearSel);
}

function renderYearBar() {
  const bar = $("years");
  if (YEARS.length < 2) { bar.hidden = true; return; }
  bar.hidden = false;
  bar.textContent = "";
  const mk = (label, val, count) => {
    const b = el("button", "yr" + (yearSel === val ? " on" : ""), bar);
    b.type = "button";
    b.textContent = `${label} · ${count.toLocaleString()}`;
    const people = val === null ? (AUTHORS.all || 0) : ((AUTHORS.years && AUTHORS.years[val]) || 0);
    b.title = `${count.toLocaleString()} commits by ${people.toLocaleString()} committer${people === 1 ? "" : "s"}`;
    b.addEventListener("click", () => {
      if (yearSel === val) return;
      yearSel = val;
      try { history.replaceState(null, "", val ? "#" + val : location.pathname); } catch (e) {}
      renderAll();
    });
  };
  mk("All", null, totalAll);
  YEARS.forEach(y => mk(y, y, yearTotals[y]));
}

// ---------- sub line ----------
function renderSub(days) {
  const first = days[0].iso, last = days[days.length - 1].iso;
  const fy = first.slice(0, 4), ly = last.slice(0, 4);
  $("sub").textContent = (fy === ly
    ? `${fmtShort(parseISO(first))} – ${fmtShort(parseISO(last))}, ${fy}`
    : `${fmtShort(parseISO(first))}, ${fy} – ${fmtShort(parseISO(last))}, ${ly}`) + " · local time";
}

// ---------- share / refresh ----------
if (location.hash) $("refreshLink").href += location.hash; // keep the selected year on refresh
$("shareBtn").addEventListener("click", async function () {
  const btn = this;
  const data = { title: REPO + " · GitMap", url: location.href };
  if (navigator.share) {
    try { await navigator.share(data); return; } catch (e) { /* dismissed; fall through to copy */ }
  }
  try {
    await navigator.clipboard.writeText(location.href);
    btn.textContent = "Link copied";
    setTimeout(() => { btn.textContent = "Share"; }, 1600);
  } catch (e) {
    window.prompt("Copy this link:", location.href);
  }
});
// ---------- stats cards ----------
function renderStats(days) {
  const box = $("stats");
  box.textContent = "";
  const total = days.reduce((s, d) => s + d.total, 0);
  const actDays = days.filter(d => d.total > 0).length;
  const hourTotals = new Array(24).fill(0);
  days.forEach(d => d.hours.forEach((v, h) => { hourTotals[h] += v; }));
  const actHours = days.reduce((s, d) => s + d.hours.filter(v => v > 0).length, 0);
  const busiest = days.reduce((a, b) => (b.total > a.total ? b : a));
  const peakIdx = hourTotals.indexOf(Math.max(...hourTotals));
  const busiestDow = DAYS[days.reduce((a, b) => (b.hours.filter(h => h > 0).length > a.hours.filter(h => h > 0).length ? b : a)).dow];
  const committers = yearSel === null ? (AUTHORS.all || 0) : ((AUTHORS.years && AUTHORS.years[yearSel]) || 0);
  const stats = [
    [total.toLocaleString(), "commits", ""],
    [committers.toLocaleString(), "committers", ""],
    [`${actDays} / ${days.length}`, "active days", ""],
    [actHours.toLocaleString(), "active hours", `${(actHours / (days.length * 24) * 100).toFixed(1)}% of all hours`],
    [actDays ? (actHours / actDays).toFixed(1) : "0.0", "hours per active day", `${busiestDow} max`],
    [fmtShort(parseISO(busiest.iso)) + " (" + DAYS[busiest.dow] + ")", "busiest day", `${busiest.total} commits`],
    [String(peakIdx).padStart(2, "0") + ":00", "peak hour", `${hourTotals[peakIdx]} commits`],
    [(total / days.length).toFixed(1), "commits per day", ""],
  ];
  for (const [v, k, det] of stats) {
    const c = el("div", "card", box);
    el("div", "v", c).textContent = v;
    el("div", "k", c).textContent = k;
    if (det) el("div", "d", c).textContent = det;
  }
}

// ---------- calendar ----------
function renderCalendar(days) {
  const box = $("calWeeks");
  box.textContent = "";
  const inSel = iso => yearSel === null || yearOf(iso) === yearSel;
  const isoStr = d => `${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,"0")}-${String(d.getDate()).padStart(2,"0")}`;
  const minD = parseISO(days[0].iso), maxD = parseISO(days[days.length - 1].iso);
  const gridStart = new Date(minD); gridStart.setDate(gridStart.getDate() - ((gridStart.getDay()+6)%7)); // Monday
  const nWeeks = Math.floor((maxD - gridStart) / 86400000 / 7) + 1;
  let prevMonth = -1;
  for (let w = 0; w < nWeeks; w++) {
    const col = el("div", "week", box);
    const wk = [];
    for (let dow = 0; dow < 7; dow++) {
      const d = new Date(gridStart); d.setDate(d.getDate() + w * 7 + dow);
      wk.push(d);
    }
    const mlabel = el("span", "month", col);
    const firstIn = wk.find(d => inSel(isoStr(d)));
    if (firstIn && firstIn.getMonth() !== prevMonth) { mlabel.textContent = MONTHS[firstIn.getMonth()]; prevMonth = firstIn.getMonth(); }
    for (const d of wk) {
      const iso = isoStr(d);
      const di = inSel(iso) && DI_OF.has(iso) ? DI_OF.get(iso) : -1;
      const cell = el("div", "cell" + (di < 0 ? " empty" : ""), col);
      if (di >= 0) {
        const rec = byDate[di];
        cell.style.background = heat(rec.total);
        bindTip(cell, () => `<b>${fmtLong(d)}</b><br>${rec.total} commit${rec.total===1?"":"s"}` +
          (rec.total ? `<br>busiest hour: ${String(rec.peak).padStart(2,"0")}:00` : ""));
        cell.addEventListener("click", () => selectDay(di, cell));
      }
    }
  }
}

// ---------- hour grid ----------
let selectedRow = null, selectedCell = null;
function selectDay(di, calCell) {
  const row = document.getElementById("hgrow-" + di);
  if (!row) return; // day is outside the rendered window (very long histories)
  document.querySelectorAll(".hg-row.sel").forEach(r => r.classList.remove("sel"));
  if (selectedCell) selectedCell.classList.remove("sel");
  if (selectedRow === di) { selectedRow = null; return; }
  selectedRow = di;
  row.classList.add("sel");
  calCell.classList.add("sel");
  selectedCell = calCell;
  row.scrollIntoView({ block: "center", behavior: "smooth" });
}

function renderGrid(days) {
  const hg = $("hourGrid");
  hg.textContent = "";
  selectedRow = null;
  selectedCell = null;
  const head = el("div", "hg-head", hg);
  el("span", "hg-label", head);
  const hcells = el("div", "hg-cells", head);
  for (let h = 0; h < 24; h++) { const s = el("span", "", hcells); s.textContent = String(h).padStart(2, "0"); }

  const note = $("hgNote");
  if (yearSel === null && days.length > GRID_MAX_DAYS) {
    days = days.slice(-GRID_MAX_DAYS);
    note.hidden = false;
    note.textContent = `Showing the most recent ${GRID_MAX_DAYS} of ${DATES.length} days. Stats above cover everything.`;
  } else {
    note.hidden = true;
  }

  days.forEach(rec => {
    const d = parseISO(rec.iso);
    const row = el("div", "hg-row", hg);
    row.id = "hgrow-" + rec.i;
    el("span", "hg-label", row).textContent = `${fmtShort(d)} · ${DAYS[rec.dow]}`;
    const cells = el("div", "hg-cells", row);
    for (let h = 0; h < 24; h++) {
      const c = rec.hours[h];
      const cell = el("div", "hcell", cells);
      cell.style.background = heat(c);
      bindTip(cell, () => `<b>${fmtLong(d)}</b><br>${String(h).padStart(2,"0")}:00–${String((h+1)%24).padStart(2,"0")}:00 · ${c} commit${c===1?"":"s"}`);
    }
  });
}

// ---------- bar charts ----------
const hourLabels = Array.from({ length: 24 }, (_, h) => String(h).padStart(2, "0"));
const dowVals = el("div", "xlabels", null);
dowVals.style.marginBottom = "-2px";
$("dowBars").before(dowVals);

function drawBars(container, xcontainer, values, labels, labelEvery, total) {
  const max = Math.max(1, ...values);
  values.forEach((v, i) => {
    const bar = el("div", "bar", container);
    bar.style.height = Math.max(1, (v / max) * 100) + "%";
    bar.style.background = heat(v);
    bindTip(bar, () => `<b>${labels[i]}</b><br>${v} commit${v===1?"":"s"} (${total ? (v / total * 100).toFixed(1) : "0.0"}%)`);
  });
  values.forEach((_, i) => {
    const s = el("span", "", xcontainer);
    s.textContent = (i % labelEvery === 0) ? labels[i] : "";
  });
}

function renderBars(days) {
  const hourTotals = new Array(24).fill(0);
  const dowTotals = new Array(7).fill(0);
  const total = days.reduce((s, d) => s + d.total, 0);
  days.forEach(d => {
    d.hours.forEach((v, h) => { hourTotals[h] += v; });
    dowTotals[d.dow] += d.total;
  });
  const hb = $("hourBars"), hx = $("hourX"), db = $("dowBars"), dx = $("dowX");
  hb.textContent = ""; hx.textContent = ""; db.textContent = ""; dx.textContent = "";
  dowVals.textContent = "";
  drawBars(hb, hx, hourTotals, hourLabels, 3, total);
  drawBars(db, dx, dowTotals, DAYS, 1, total);
  dowTotals.forEach(v => { const s = el("span", "", dowVals); s.textContent = v; s.style.fontWeight = "600"; s.style.color = "#1f2328"; });
}

// ---------- go ----------
function renderAll() {
  const days = selectedDays();
  renderYearBar();
  renderSub(days);
  renderStats(days);
  renderCalendar(days);
  renderGrid(days);
  renderBars(days);
}
renderAll();
</script>
</body>
</html>
HTML;
}
