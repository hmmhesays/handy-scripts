#!/usr/bin/env php
<?php
/**
 * repoclone.php - slow, resumable, checksum-verified yum repository mirror.
 *
 * Fetches one file at a time with a configurable delay, writes every file to
 * "<name>.part", verifies its checksum against the repo metadata, renames it
 * into place, then appends it to a done log. Safe to kill at any moment
 * (Ctrl-C, kill -9, reboot); rerunning the same command resumes at the first
 * file that is not complete. Any download failure stops the run.
 *
 * Usage:
 *   php repoclone.php --url=<base url> --out=<dir> [options]
 *
 * Options:
 *   --url=URL              Repo base URL (the directory that contains repodata/). Required.
 *   --out=DIR              Output directory, mirrors the upstream layout. Required.
 *   --delay=SEC            Seconds to wait between server requests. Default 30.
 *   --jitter=SEC           Extra random 0..SEC seconds added to each delay. Default 0.
 *   --seed=DIR             Existing local copy; files whose checksum matches upstream are
 *                          copied from here instead of downloaded.
 *   --connect-timeout=SEC  Give up connecting after SEC seconds. Default 30.
 *   --stall-timeout=SEC    Give up if no data arrives for SEC seconds. Default 60.
 *   --user-agent=UA        User-Agent header: a preset name or any literal string.
 *                          Presets:
 *                            yum  urlgrabber/3.10 yum/3.4.3   (CentOS/RHEL 7, the default)
 *                            dnf  libdnf (Rocky Linux 9; generic; Linux.x86_64)
 *   --shuffle              Download packages in random order. The order is generated
 *                          once and saved, so every resume follows the same order and
 *                          starts at the package that failed. Delete
 *                          <out>/.repoclone/shuffle.seed for a new order.
 *   --progress             Force the live progress bar on (it is shown automatically
 *                          when stderr is a terminal).
 *   --no-progress          Never show the progress bar.
 *   --help                 Show this help.
 *
 * Exit codes:
 *   0  clone complete
 *   1  usage or local error
 *   2  download failed (blocked, dropped, HTTP error) - wait, then rerun
 *   3  checksum or size mismatch - rerun; persistent mismatches mean the server
 *      is returning something other than the file (e.g. an error page)
 *
 * State lives in <out>/.repoclone/ :
 *   repomd.xml  upstream repomd snapshot, fetched once and reused on every resume
 *   done.log    one verified path per line
 * repodata/repomd.xml is written into <out> only when everything else is
 * complete, so a half-finished mirror never looks like a usable repo.
 * Delete <out>/.repoclone/ to start over (existing files are re-verified
 * locally, not downloaded again).
 */

declare(strict_types=1);

ini_set('memory_limit', '-1');

const EXIT_OK = 0;
const EXIT_LOCAL = 1;
const EXIT_REMOTE = 2;
const EXIT_VERIFY = 3;

final class CloneFailure extends RuntimeException {}

// ---------------------------------------------------------------- options

$opts = getopt('', [
    'url:', 'out:', 'delay:', 'jitter:', 'seed:',
    'connect-timeout:', 'stall-timeout:', 'user-agent:', 'shuffle',
    'progress', 'no-progress', 'help',
]);

const UA_PRESETS = [
    'yum' => 'urlgrabber/3.10 yum/3.4.3',
    'dnf' => 'libdnf (Rocky Linux 9; generic; Linux.x86_64)',
];

if (isset($opts['help']) || empty($opts['url']) || empty($opts['out'])) {
    usage(isset($opts['help']) ? EXIT_OK : EXIT_LOCAL);
}

$cfg = [
    'url'             => rtrim((string)$opts['url'], '/') . '/',
    'out'             => rtrim((string)$opts['out'], '/'),
    'delay'           => (float)($opts['delay'] ?? 30),
    'jitter'          => (float)($opts['jitter'] ?? 0),
    'seed'            => isset($opts['seed']) ? rtrim((string)$opts['seed'], '/') : null,
    'connect_timeout' => (int)($opts['connect-timeout'] ?? 30),
    'stall_timeout'   => (int)($opts['stall-timeout'] ?? 60),
    'user_agent'      => (string)($opts['user-agent'] ?? 'yum'),
    'shuffle'         => isset($opts['shuffle']),
    // Progress bar: on when stderr is a terminal, unless forced either way.
    'progress'        => isset($opts['no-progress']) ? false
                         : (isset($opts['progress']) || stream_isatty(STDERR)),
];
$cfg['user_agent'] = UA_PRESETS[strtolower($cfg['user_agent'])] ?? $cfg['user_agent'];
if (trim($cfg['user_agent']) === '') {
    fail('--user-agent cannot be empty');
}

if (!preg_match('#^https?://#i', $cfg['url'])) {
    fail('--url must start with http:// or https://');
}
if ($cfg['delay'] < 0 || $cfg['jitter'] < 0) {
    fail('--delay and --jitter must be zero or positive');
}
if ($cfg['seed'] !== null && !is_dir($cfg['seed'])) {
    fail("--seed directory not found: {$cfg['seed']}");
}
foreach (['curl', 'simplexml', 'zlib'] as $ext) {
    if (!extension_loaded($ext)) {
        fail("PHP extension '$ext' is required");
    }
}

$stateDir = $cfg['out'] . '/.repoclone';
if (!is_dir($stateDir) && !mkdir($stateDir, 0755, true)) {
    fail("cannot create $stateDir");
}

$cloner = new Cloner($cfg, $stateDir);

try {
    exit($cloner->run());
} catch (CloneFailure $e) {
    exit($e->getCode() ?: EXIT_REMOTE);
}

// ---------------------------------------------------------------- cloner

final class Cloner
{
    private array $cfg;
    private string $stateDir;
    private string $doneLog;
    /** @var array<string,true> */
    private array $done = [];
    private int $requests = 0;
    private int $downloaded = 0;
    private int $seeded = 0;
    private int $adopted = 0;
    private ?CurlHandle $curl = null;
    private bool $progressShown = false;

    public function __construct(array $cfg, string $stateDir)
    {
        $this->cfg = $cfg;
        $this->stateDir = $stateDir;
        $this->doneLog = $stateDir . '/done.log';
    }

    public function run(): int
    {
        $this->loadDoneLog();
        $this->log("user-agent: {$this->cfg['user_agent']}" . ($this->cfg['shuffle'] ? ', shuffled order' : ''));

        // 1. repomd.xml snapshot: fetched once, reused on every resume.
        $repomdFile = $this->stateDir . '/repomd.xml';
        if (!is_file($repomdFile)) {
            $this->log('fetching repodata/repomd.xml (snapshot)');
            $this->download('repodata/repomd.xml', $repomdFile, null, null, null);
            $this->parseXml($repomdFile, 'repomd.xml'); // reject an error page before keeping it
        }
        $metadata = $this->parseRepomd($repomdFile);

        $primary = null;
        foreach ($metadata as $m) {
            if ($m['type'] === 'primary') {
                $primary = $m;
            }
        }
        if ($primary === null) {
            fail('repomd.xml has no primary metadata');
        }

        // 2. Metadata files.
        $total = count($metadata);
        $i = 0;
        foreach ($metadata as $m) {
            $this->ensure($m, ++$i, $total, 'meta');
        }

        // 3. Package list from primary.
        $packages = $this->parsePrimary($this->cfg['out'] . '/' . $primary['href']);
        if ($this->cfg['shuffle']) {
            $packages = $this->shuffle($packages);
        }
        $total = count($packages);
        $already = 0;
        foreach ($packages as $p) {
            if ($this->isDone($p['href'])) {
                $already++;
            }
        }
        $this->log(sprintf('%d packages in primary, %d already done, %d to go',
            $total, $already, $total - $already));

        // 4. Packages, in primary order.
        $i = 0;
        foreach ($packages as $p) {
            $this->ensure($p, ++$i, $total, 'pkg');
        }

        // 5. Publish repomd.xml last so the mirror only becomes usable when complete.
        $final = $this->cfg['out'] . '/repodata/repomd.xml';
        $this->mkdirFor($final);
        if (!copy($repomdFile, $final . '.part') || !rename($final . '.part', $final)) {
            fail("cannot write $final");
        }

        $this->log(sprintf('COMPLETE: %d downloaded, %d seeded, %d already on disk this run, %d requests',
            $this->downloaded, $this->seeded, $this->adopted, $this->requests));
        $this->log("mirror ready at {$this->cfg['out']} (you can delete {$this->stateDir})");
        return EXIT_OK;
    }

    /**
     * Deterministic shuffle: the seed is created once and stored, so the order
     * is identical on every resume.
     */
    private function shuffle(array $items): array
    {
        $seedFile = $this->stateDir . '/shuffle.seed';
        $seed = is_file($seedFile) ? trim((string)file_get_contents($seedFile)) : '';
        if (!ctype_digit($seed)) {
            $seed = (string)random_int(1, 2_000_000_000);
            if (file_put_contents($seedFile . '.part', $seed . "\n") === false
                || !rename($seedFile . '.part', $seedFile)) {
                fail("cannot write $seedFile");
            }
            $this->log("new shuffle order created (seed $seed)");
        }

        mt_srand((int)$seed, MT_RAND_MT19937);
        for ($i = count($items) - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
        }
        mt_srand(); // back to a random state for --jitter
        return $items;
    }

    /** Make sure one file is present and verified; download it only if needed. */
    private function ensure(array $item, int $n, int $total, string $kind): void
    {
        $href = $item['href'];
        $dest = $this->cfg['out'] . '/' . $href;
        $tag = sprintf('[%s %d/%d]', $kind, $n, $total);

        // Logged as done and still on disk: nothing to do.
        if ($this->isDone($href)) {
            return;
        }

        // On disk but not logged (killed between rename and log, or a reset log):
        // verify locally, never re-download a good file.
        if (is_file($dest)) {
            if ($this->verify($dest, $item)) {
                $this->markDone($href);
                $this->adopted++;
                $this->log("$tag verified existing $href");
                return;
            }
            $this->log("$tag existing $href failed verification, replacing");
        }

        // Seed copy.
        if ($this->cfg['seed'] !== null) {
            $seedFile = $this->cfg['seed'] . '/' . $href;
            if (is_file($seedFile) && $this->verify($seedFile, $item)) {
                $this->mkdirFor($dest);
                $part = $dest . '.part';
                if (!copy($seedFile, $part)) {
                    fail("cannot copy $seedFile");
                }
                if (!$this->verify($part, $item)) {
                    @unlink($part);
                    fail("seed copy of $href changed while copying");
                }
                $this->commit($part, $dest, $href);
                $this->seeded++;
                $this->log("$tag seeded $href");
                return;
            }
        }

        // Download.
        $this->log("$tag downloading $href");
        $t = microtime(true);
        $this->download($href, $dest, $item['csum_type'], $item['csum'], $item['size']);
        $this->markDone($href);
        $this->downloaded++;
        $this->log(sprintf('%s done %s (%s, %.1fs)', $tag, $href,
            human((int)filesize($dest)), microtime(true) - $t));
    }

    /**
     * Fetch one file to <dest>.part, verify, rename into place.
     * Any failure removes the .part file and stops the run.
     */
    private function download(string $href, string $dest, ?string $csumType, ?string $csum, ?int $size): void
    {
        $this->throttle();

        $this->mkdirFor($dest);
        $part = $dest . '.part';
        @unlink($part); // interrupted downloads always start over

        $fh = fopen($part, 'wb');
        if ($fh === false) {
            fail("cannot open $part for writing");
        }

        $url = $this->cfg['url'] . implode('/', array_map('rawurlencode', explode('/', $href)));
        $ch = $this->curl();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_FILE, $fh);
        $this->attachProgress($ch, $size);

        $this->requests++;
        $ok = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        $errno = curl_errno($ch);
        $this->clearProgress();

        fflush($fh);
        if (function_exists('fsync')) {
            fsync($fh);
        }
        fclose($fh);

        if ($ok === false || $errno !== 0) {
            @unlink($part);
            $this->stop(EXIT_REMOTE, $href, "curl error $errno: $err" . ($code ? " (HTTP $code)" : ''));
        }
        if ($code < 200 || $code >= 300) {
            @unlink($part);
            $this->stop(EXIT_REMOTE, $href, "HTTP $code");
        }

        if ($csumType !== null) {
            $item = ['csum_type' => $csumType, 'csum' => $csum, 'size' => $size];
            $why = '';
            if (!$this->verify($part, $item, $why)) {
                @unlink($part);
                $this->stop(EXIT_VERIFY, $href, $why !== '' ? $why : 'checksum verification failed');
            }
        }

        if (!rename($part, $dest)) {
            @unlink($part);
            fail("cannot rename $part to $dest");
        }
    }

    /**
     * Live progress line on stderr, redrawn in place with \r. Uses curl's
     * transfer-info callback (CURLOPT_XFERINFOFUNCTION on PHP 8.2+,
     * CURLOPT_PROGRESSFUNCTION on 8.0/8.1). Shown only when stderr is a
     * terminal, so redirected logs never fill up with \r frames.
     */
    private function attachProgress(CurlHandle $ch, ?int $expected): void
    {
        $opt = defined('CURLOPT_XFERINFOFUNCTION') ? CURLOPT_XFERINFOFUNCTION : CURLOPT_PROGRESSFUNCTION;

        if (!$this->cfg['progress']) {
            curl_setopt($ch, CURLOPT_NOPROGRESS, true);
            return;
        }

        $start = microtime(true);
        $last = 0.0;
        $lastBytes = -1;
        curl_setopt($ch, CURLOPT_NOPROGRESS, false);
        curl_setopt($ch, $opt, function ($ch, $dlTotal, $dlNow) use ($start, $expected, &$last, &$lastBytes): int {
            $now = microtime(true);
            $finished = $dlTotal > 0 && $dlNow >= $dlTotal;
            if ($finished ? $dlNow === $lastBytes : $now - $last < 0.25) {
                return 0; // redraw at most 4x/second; draw the final frame exactly once
            }
            $last = $now;
            $lastBytes = $dlNow;

            $total = $dlTotal > 0 ? (int)$dlTotal : ($expected ?? 0);
            $elapsed = max($now - $start, 0.001);
            $rate = $dlNow / $elapsed;

            $line = '  ' . human((int)$dlNow);
            if ($total > 0) {
                $pct = min(100, $dlNow * 100 / $total);
                $width = 30;
                $fill = (int)round($pct / 100 * $width);
                $line = sprintf('  [%s%s] %5.1f%%  %s / %s', str_repeat('#', $fill),
                    str_repeat('.', $width - $fill), $pct, human((int)$dlNow), human($total));
            }
            $line .= sprintf('  %s/s', human((int)$rate));
            if ($total > 0 && $rate > 0 && $dlNow < $total) {
                $line .= '  ETA ' . duration((int)(($total - $dlNow) / $rate));
            }
            fwrite(STDERR, "\r\033[K" . $line);
            $this->progressShown = true;
            return 0; // non-zero would abort the transfer
        });
    }

    private function clearProgress(): void
    {
        if ($this->progressShown) {
            fwrite(STDERR, "\r\033[K");
            $this->progressShown = false;
        }
    }

    /** Sleep between server requests (not before the first one of a run). */
    private function throttle(): void
    {
        if ($this->requests === 0) {
            return;
        }
        $wait = $this->cfg['delay'];
        if ($this->cfg['jitter'] > 0) {
            $wait += mt_rand(0, (int)round($this->cfg['jitter'] * 1000)) / 1000;
        }
        if ($wait > 0) {
            usleep((int)round($wait * 1_000_000));
        }
    }

    private function curl(): CurlHandle
    {
        if ($this->curl === null) {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_FOLLOWLOCATION  => true,
                CURLOPT_MAXREDIRS       => 5,
                CURLOPT_CONNECTTIMEOUT  => $this->cfg['connect_timeout'],
                // A hard drop often stalls instead of erroring: abort if under
                // 1 byte/s for stall_timeout seconds.
                CURLOPT_LOW_SPEED_LIMIT => 1,
                CURLOPT_LOW_SPEED_TIME  => $this->cfg['stall_timeout'],
                CURLOPT_USERAGENT       => $this->cfg['user_agent'],
                CURLOPT_FAILONERROR     => false, // we inspect the code ourselves
                CURLOPT_HTTPHEADER      => ['Accept-Encoding: identity'],
            ]);
            $this->curl = $ch;
        }
        return $this->curl;
    }

    private function verify(string $file, array $item, string &$why = ''): bool
    {
        if ($item['size'] !== null) {
            clearstatcache(true, $file);
            $actual = filesize($file);
            if ($actual !== $item['size']) {
                $why = "size mismatch: expected {$item['size']}, got $actual";
                return false;
            }
        }
        $hash = hash_file($item['csum_type'], $file);
        if ($hash === false || !hash_equals(strtolower($item['csum']), $hash)) {
            $why = $hash === false
                ? "cannot read $file to compute {$item['csum_type']}"
                : "{$item['csum_type']} mismatch: expected {$item['csum']}, got $hash";
            return false;
        }
        return true;
    }

    private function commit(string $part, string $dest, string $href): void
    {
        if (!rename($part, $dest)) {
            @unlink($part);
            fail("cannot rename $part to $dest");
        }
        $this->markDone($href);
    }

    // ------------------------------------------------------------ done log

    private function loadDoneLog(): void
    {
        if (!is_file($this->doneLog)) {
            return;
        }
        $data = (string)file_get_contents($this->doneLog);
        $lines = explode("\n", $data);
        // A line without its trailing newline was cut off mid-write: ignore it.
        array_pop($lines);
        foreach ($lines as $line) {
            if ($line !== '') {
                $this->done[$line] = true;
            }
        }
    }

    private function isDone(string $href): bool
    {
        return isset($this->done[$href]) && is_file($this->cfg['out'] . '/' . $href);
    }

    private function markDone(string $href): void
    {
        $fh = fopen($this->doneLog, 'ab');
        if ($fh === false || fwrite($fh, $href . "\n") === false) {
            fail("cannot append to {$this->doneLog}");
        }
        fflush($fh);
        if (function_exists('fsync')) {
            fsync($fh);
        }
        fclose($fh);
        $this->done[$href] = true;
    }

    // ------------------------------------------------------------ metadata

    /** @return list<array{type:string,href:string,csum_type:string,csum:string,size:?int}> */
    private function parseRepomd(string $file): array
    {
        $xml = $this->parseXml($file, 'repomd.xml');
        $out = [];
        foreach ($xml->data as $d) {
            $out[] = [
                'type'      => (string)$d['type'],
                'href'      => $this->safeHref((string)$d->location['href']),
                'csum_type' => hashAlgo((string)$d->checksum['type']),
                'csum'      => trim((string)$d->checksum),
                'size'      => isset($d->size) ? (int)$d->size : null,
            ];
        }
        if (!$out) {
            fail('repomd.xml lists no metadata files');
        }
        return $out;
    }

    /** @return list<array{href:string,csum_type:string,csum:string,size:?int}> */
    private function parsePrimary(string $file): array
    {
        $raw = (string)file_get_contents($file);
        if (str_ends_with($file, '.gz')) {
            $xmlText = gzdecode($raw);
        } elseif (str_ends_with($file, '.bz2') && function_exists('bzdecompress')) {
            $xmlText = bzdecompress($raw);
        } elseif (preg_match('/\.(bz2|xz|zst)$/', $file, $m)) {
            $tool = ['bz2' => 'bzip2', 'xz' => 'xz', 'zst' => 'zstd'][$m[1]];
            $xmlText = shell_exec($tool . ' -dc ' . escapeshellarg($file));
        } else {
            $xmlText = $raw;
        }
        if (!is_string($xmlText) || $xmlText === '') {
            fail("cannot decompress $file");
        }

        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xmlText, SimpleXMLElement::class, LIBXML_PARSEHUGE);
        if ($xml === false) {
            fail("cannot parse $file");
        }

        $out = [];
        $seen = [];
        foreach ($xml->package as $p) {
            $href = (string)$p->location['href'];
            if (isset($p->location->attributes('xml', true)['base'])) {
                fail("package $href uses xml:base, which this tool does not support");
            }
            $href = $this->safeHref($href);
            if (isset($seen[$href])) {
                continue;
            }
            $seen[$href] = true;
            $out[] = [
                'href'      => $href,
                'csum_type' => hashAlgo((string)$p->checksum['type']),
                'csum'      => trim((string)$p->checksum),
                'size'      => isset($p->size['package']) ? (int)$p->size['package'] : null,
            ];
        }
        if (!$out) {
            fail("primary metadata lists no packages");
        }
        return $out;
    }

    private function parseXml(string $file, string $label): SimpleXMLElement
    {
        libxml_use_internal_errors(true);
        $xml = simplexml_load_file($file);
        if ($xml === false || $xml->getName() !== 'repomd') {
            @unlink($file);
            $this->stop(EXIT_REMOTE, 'repodata/repomd.xml', "$label is not valid repomd XML (error page?)");
        }
        return $xml;
    }

    /** Reject paths that could escape the output directory. */
    private function safeHref(string $href): string
    {
        $href = (string)preg_replace('#^(\./)+#', '', $href);
        $bad = $href === '' || str_contains($href, "\0") || str_contains($href, '\\')
            || str_starts_with($href, '/') || preg_match('#^[a-z][a-z0-9+.-]*:#i', $href);
        foreach (explode('/', $href) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..' || $seg === '.repoclone') {
                $bad = true;
            }
        }
        if ($bad) {
            fail("refusing unsafe path in metadata: '$href'");
        }
        return $href;
    }

    private function mkdirFor(string $file): void
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            fail("cannot create $dir");
        }
    }

    // ------------------------------------------------------------ output

    private function stop(int $code, string $href, string $why): never
    {
        $this->log("FAILED $href: $why");
        $this->log(sprintf('stopped after %d downloads this run; rerun the same command to resume at %s',
            $this->downloaded, $href));
        throw new CloneFailure($why, $code);
    }

    private function log(string $msg): void
    {
        fwrite(STDOUT, date('Y-m-d H:i:s') . ' ' . $msg . "\n");
    }
}

// ---------------------------------------------------------------- helpers

function hashAlgo(string $type): string
{
    $type = strtolower(trim($type));
    $map = ['sha' => 'sha1', 'sha1' => 'sha1', 'md5' => 'md5', 'sha224' => 'sha224',
            'sha256' => 'sha256', 'sha384' => 'sha384', 'sha512' => 'sha512'];
    if (!isset($map[$type])) {
        fail("unsupported checksum type '$type'");
    }
    return $map[$type];
}

function human(int $bytes): string
{
    $u = ['B', 'KB', 'MB', 'GB'];
    $i = 0;
    $n = (float)$bytes;
    while ($n >= 1024 && $i < 3) {
        $n /= 1024;
        $i++;
    }
    return $i ? sprintf('%.1f %s', $n, $u[$i]) : "$bytes B";
}

function duration(int $sec): string
{
    if ($sec >= 3600) {
        return sprintf('%dh%02dm', intdiv($sec, 3600), intdiv($sec % 3600, 60));
    }
    return sprintf('%d:%02d', intdiv($sec, 60), $sec % 60);
}

function fail(string $msg): never
{
    fwrite(STDERR, date('Y-m-d H:i:s') . " ERROR: $msg\n");
    exit(EXIT_LOCAL);
}

function usage(int $code): never
{
    $src = (string)file_get_contents(__FILE__);
    preg_match('#/\*\*(.*?)\*/#s', $src, $m);
    echo preg_replace('/^ \* ?/m', '', trim($m[1] ?? '')), "\n";
    exit($code);
}