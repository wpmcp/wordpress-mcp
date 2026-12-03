<?php

/**
 * Helper of bin/ci-local.sh: turns the CI plan into parallel-gate jobs, and
 * reads a finished run back into the CI verdict. Not meant to be run by hand.
 *
 *   php bin/ci-local.php jobs <tree> <matrix.json> <live legs> <out.json>
 *       <matrix.json> holds the unit-matrix row list .github/ci/unit-matrix.php
 *       printed; <live legs> is a space separated list of leg kinds. Reads
 *       the environment: CI_LOCAL_PHP83, CI_LOCAL_PHP81 (the binaries for
 *       CI's PHP versions), CI_LOCAL_COVERAGE (1: the coverage rows collect
 *       coverage), CI_LOCAL_DEFAULT_WP, CI_LOCAL_TIMINGS (CI timings.json or
 *       empty), CI_LOCAL_PRO (1: add the Pro suite jobs), CI_LOCAL_QUICK (1:
 *       quick mode, see bin/ci-local.sh), CI_LOCAL_CACHE.
 *
 *   php bin/ci-local.php report <tree> <log dir> <static.tsv> <coverage floor|-> <wall seconds> <head line>
 *       Prints the summary and exits 1 when anything CI would fail failed.
 */

declare(strict_types=1);

$cmd = $argv[1] ?? '';

function fmt(float $s): string
{
    return $s >= 60 ? sprintf('%dm%02ds', (int) ($s / 60), (int) fmod($s, 60)) : sprintf('%.1fs', $s);
}

/** The test files a PHPUnit configuration lists. */
function config_files(string $config): array
{
    preg_match_all('#<file>([^<]+)</file>#', (string) file_get_contents($config), $m);
    return array_map(static fn ($f) => preg_replace('#^(\.\./)+#', '', $f), $m[1]);
}

/** A copy of phpunit.xml.dist that lists <files>, as .github/ci/shard.php writes them. */
function write_shard(string $tree, string $path, array $files, string $name): void
{
    $rel   = '..';
    $suite = "<testsuites>\n    <testsuite name=\"{$name}\">\n";
    foreach ($files as $f) {
        $suite .= "      <file>{$rel}/{$f}</file>\n";
    }
    $suite .= "    </testsuite>\n  </testsuites>";
    $xml = (string) preg_replace('#<testsuites>.*?</testsuites>#s', $suite, (string) file_get_contents($tree . '/phpunit.xml.dist'));
    $xml = str_replace('bootstrap="tests/', "bootstrap=\"{$rel}/tests/", $xml);
    $xml = (string) preg_replace('#<directory suffix="\.php">src</directory>#', "<directory suffix=\".php\">{$rel}/src</directory>", $xml);
    file_put_contents($path, $xml);
}

/**
 * Quick mode: the same configuration with PHPUnit's result cache kept across
 * runs (one file per shard name), the tests that failed last time first, and
 * a stop at the first failure.
 */
function quick_config(string $config, string $cache_dir): string
{
    @mkdir($cache_dir, 0777, true);
    $out = preg_replace('/\.xml$/', '-quick.xml', $config);
    $xml = (string) file_get_contents($config);
    $attr = sprintf(' cacheResult="true" cacheResultFile="%s/%s.cache" executionOrder="defects" stopOnDefect="true"', $cache_dir, basename($config, '.xml'));
    $xml = (string) preg_replace('/<phpunit\b/', '<phpunit' . $attr, $xml, 1);
    file_put_contents($out, $xml);
    return $out;
}

if ($cmd === 'jobs') {
    [, , $tree, $matrix_file, $live, $out] = $argv + array_fill(0, 7, '');
    $rows    = json_decode((string) file_get_contents($matrix_file), true) ?: [];
    $php     = ['8.3' => getenv('CI_LOCAL_PHP83') ?: 'php', '8.1' => getenv('CI_LOCAL_PHP81') ?: 'php'];
    $cov     = getenv('CI_LOCAL_COVERAGE') === '1';
    $wp      = (string) getenv('CI_LOCAL_DEFAULT_WP');
    $quick   = getenv('CI_LOCAL_QUICK') === '1';
    $cache   = (string) getenv('CI_LOCAL_CACHE');
    $timings = [];
    $tf = (string) getenv('CI_LOCAL_TIMINGS');
    if ($tf !== '' && is_readable($tf)) {
        $timings = json_decode((string) file_get_contents($tf), true) ?: [];
    }
    $median = 1.0;
    if ($timings) {
        $v = array_values(array_filter($timings, 'is_numeric'));
        sort($v);
        $median = (float) $v[intdiv(count($v), 2)];
    }
    $est = static function (array $files) use ($timings, $median): float {
        $s = 6.0;
        foreach ($files as $f) {
            $s += (float) ($timings[$f] ?? $median);
        }
        return $s;
    };
    $jobs = [];
    $legs = [];
    foreach ($rows as $r) {
        $config = "{$tree}/shards/shard-{$r['of']}-{$r['shard']}.xml";
        if (! is_file($config)) {
            fwrite(STDERR, "ci-local: the plan names {$config}, which shard.php did not write\n");
            exit(1);
        }
        $files    = config_files($config);
        $coverage = $cov && ! empty($r['coverage']);
        $kind     = $r['leg'] === 'multisite' ? 'multisite' : 'phpunit';
        $label    = 'Unit ' . $r['label'];
        $legs[$label] = true;
        // GitHub's setup-php ini-values for the job: pcov limited to src/ and
        // 2G with coverage, 1G without.
        $ini = $coverage ? "pcov.enabled=1 pcov.directory={$tree}/src memory_limit=2G" : 'memory_limit=1G';
        $jobs[] = [
            'id' => sprintf('%s-php%s-%dof%d', $r['leg'], $r['php'], $r['shard'], $r['of']),
            'leg' => $label,
            'spec' => sprintf('%s %s %s', $kind, $r['wp'], $coverage ? 'floor' : 'none'),
            'config' => $quick ? quick_config($config, $cache . '/ci-local/result-cache') : $config,
            'php' => $php[$r['php']] ?? $php['8.3'],
            'ini' => $ini,
            'coverage' => $coverage,
            'baseline' => $r['leg'],
            'est' => $est($files) * ($coverage ? 2.0 : 1.0) * ($r['php'] === '8.1' ? 1.2 : 1.0),
            'label' => sprintf('%s (%d/%d)', $label, $r['shard'], $r['of']),
            'ci_leg' => $r['leg'],
        ];
    }
    // --with-pro: the private Pro suite, which CI never sees, on the legs the
    // local gate runs it on. Split like shard.php does (longest first, each
    // file to the lightest shard), from the local gate's timings.
    if (getenv('CI_LOCAL_PRO') === '1' && is_dir($tree . '/pro/tests')) {
        $pro = [];
        $it  = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tree . '/pro/tests', FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), 'Test.php')) {
                $pro[] = substr($f->getPathname(), strlen($tree) + 1);
            }
        }
        sort($pro);
        $local = json_decode((string) @file_get_contents($cache . '/timings/phpunit-default.json'), true) ?: [];
        $w = [];
        foreach ($pro as $f) {
            $w[$f] = (float) ($local[$f] ?? 1.0);
        }
        $envs = [['Pro WP ' . $wp, 'phpunit-default', 'phpunit', $wp, 3]];
        $has  = static fn ($leg) => (bool) array_filter($rows, static fn ($r) => $r['leg'] === $leg);
        if ($has('phpunit-floor')) {
            $floor_wp = current(array_filter($rows, static fn ($r) => $r['leg'] === 'phpunit-floor'))['wp'];
            $envs[] = ['Pro WP ' . $floor_wp, 'phpunit-floor', 'phpunit', $floor_wp, 2];
        }
        if ($has('multisite')) {
            $envs[] = ['Pro WP ' . $wp . ' multisite', 'multisite', 'multisite', $wp, 2];
        }
        foreach ($envs as [$label, $leg, $kind, $ver, $n]) {
            $order = $pro;
            usort($order, static fn ($a, $b) => $w[$b] <=> $w[$a] ?: strcmp($a, $b));
            $load = array_fill(1, $n, 0.0);
            $mem  = array_fill(1, $n, []);
            foreach ($order as $f) {
                $i = array_keys($load, min($load), true)[0];
                $mem[$i][] = $f;
                $load[$i] += $w[$f];
            }
            $legs[$label] = true;
            foreach ($mem as $i => $files) {
                sort($files);
                $config = "{$tree}/shards/pro-{$leg}-{$n}-{$i}.xml";
                write_shard($tree, $config, $files, "pro-{$leg}-{$n}-{$i}");
                $jobs[] = [
                    'id' => sprintf('pro-%s-%dof%d', $leg, $i, $n),
                    'leg' => $label,
                    'spec' => "{$kind} {$ver} none",
                    'config' => $quick ? quick_config($config, $cache . '/ci-local/result-cache') : $config,
                    'php' => $php['8.3'],
                    'ini' => 'memory_limit=1G',
                    'coverage' => false,
                    'baseline' => $leg,
                    'est' => $load[$i] + 6,
                    'label' => sprintf('%s (%d/%d)', $label, $i, $n),
                    'ci_leg' => $leg,
                ];
            }
        }
    }
    $job_times = json_decode((string) @file_get_contents($cache . '/timings/jobs.json'), true) ?: [];
    foreach (array_filter(preg_split('/\s+/', trim($live)) ?: []) as $kind) {
        $label = 'Live ' . $kind;
        $legs[$label] = true;
        $jobs[] = [
            'id' => $kind,
            'leg' => $label,
            'spec' => "{$kind} {$wp}",
            'config' => null,
            'php' => $php['8.3'],
            'ini' => 'memory_limit=1G',
            'coverage' => false,
            'baseline' => $kind,
            // Building its install, when not cached, costs more than its tests.
            'est' => (float) ($job_times[$kind] ?? 20) + 30,
            'label' => $label,
            'ci_leg' => 'live',
        ];
    }
    file_put_contents($out, json_encode(['legs' => array_keys($legs), 'jobs' => $jobs], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    printf("%d jobs: %d unit shards, %d live legs\n", count($jobs), count(array_filter($jobs, static fn ($j) => $j['config'] !== null)), count(array_filter($jobs, static fn ($j) => $j['config'] === null)));
    exit(0);
}

if ($cmd === 'report') {
    [, , $tree, $log_dir, $static_tsv, $floor, $wall, $head] = $argv + array_fill(0, 9, '');
    $lines  = [];
    $failed = 0;
    $row = static function (bool $ok, string $what, float $secs, string $note = '') use (&$lines, &$failed): void {
        $failed += $ok ? 0 : 1;
        $lines[] = sprintf('  %-4s  %-42s %8s%s', $ok ? 'pass' : 'FAIL', $what, $secs > 0 ? fmt($secs) : '', $note !== '' ? '  ' . $note : '');
    };
    foreach (is_file($static_tsv) ? file($static_tsv, FILE_IGNORE_NEW_LINES) : [] as $l) {
        [$name, $rc, $secs, $log] = explode("\t", $l) + ['', '1', '0', ''];
        $note = '';
        if ($rc === 'skip') {
            $lines[] = sprintf('  %-4s  %-42s %8s  %s', 'skip', 'static ' . $name, '', $log);
            continue;
        }
        if ($rc !== '0') {
            $tail = array_slice(array_filter(array_map('trim', (array) @file($log))), -3);
            $note = 'log ' . $log . ($tail ? "\n          " . implode("\n          ", $tail) : '');
        }
        $row($rc === '0', 'static ' . $name, (float) $secs, $note);
    }
    $manifest = is_file($log_dir . '/jobs.json') ? json_decode((string) file_get_contents($log_dir . '/jobs.json'), true) : null;
    if (is_array($manifest)) {
        foreach ($manifest['jobs'] as $id => $job) {
            $res   = $manifest['results'][$id] ?? ['rc' => -1, 'start' => 0, 'end' => 0];
            $secs  = (float) $res['end'] - (float) $res['start'];
            $junit = glob($log_dir . '/junit/' . $id . '/run-*.xml') ?: [];
            $label = $job['label'] ?? $job['leg'];
            if (! empty($job['config'])) {
                // The CI step itself: only a failure that is not in the leg's
                // baseline fails the shard, and so does a crash.
                $args = array_merge([PHP_BINARY, $tree . '/.github/ci/baseline-gate.php', (string) ($job['baseline'] ?? ''), (string) $res['rc']], $junit ?: [$log_dir . '/junit/' . $id . '/missing.xml']);
                exec(implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out, $rc);
                $news = [];
                foreach ($out as $o) {
                    if (preg_match('/^::error::(.*)$/', $o, $m)) {
                        $news[] = $m[1];
                    }
                }
                $known = preg_match('/(\d+) of them baselined/', implode("\n", $out), $m) ? (int) $m[1] : 0;
                $note  = $known > 0 ? "{$known} baselined" : '';
                if ($rc !== 0) {
                    $note .= ($note ? '; ' : '') . 'log ' . $log_dir . '/' . $id . '.log' . ($news ? "\n          " . implode("\n          ", $news) : '');
                }
                $row($rc === 0, $label, $secs, $note);
                $out = [];
            } else {
                // A live leg in CI is one bin/test-local.sh run: it fails on
                // any failing test.
                $failing = [];
                foreach ($junit as $f) {
                    $xml = @simplexml_load_file($f);
                    foreach ($xml ? ($xml->xpath('//testcase[failure or error[not(contains(@type, "Risky"))]]') ?: []) : [] as $c) {
                        $failing[] = $c['class'] . '::' . preg_replace('/ with data set .*$/s', '', (string) $c['name']);
                    }
                }
                $ok = (int) $res['rc'] === 0;
                $row($ok, $label, $secs, $ok ? '' : 'log ' . $log_dir . '/' . $id . '.log' . ($failing ? "\n          " . implode("\n          ", array_unique($failing)) : ''));
            }
        }
    } elseif (is_dir($log_dir)) {
        $row(false, 'tests', 0, 'no jobs.json in ' . $log_dir . ' (the run did not finish)');
    }
    if ($floor !== '-' && is_file($log_dir . '/clover-merged.xml')) {
        exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, $tree . '/bin/check-coverage.php', $log_dir . '/clover-merged.xml', $floor])) . ' 2>&1', $out, $rc);
        $row($rc === 0, 'Coverage floor ' . $floor . '%', 0, trim((string) end($out)));
    }
    echo "\n[ci-local] Summary: {$head}\n" . implode("\n", $lines) . "\n";
    printf("  wall clock %s; logs %s\n", fmt((float) $wall), $log_dir);
    if ($failed > 0) {
        echo "[ci-local] {$failed} check(s) failed: CI would be red.\n";
        exit(1);
    }
    echo "[ci-local] All green: CI should pass.\n";
    exit(0);
}

fwrite(STDERR, "usage: php bin/ci-local.php jobs|report ... (called by bin/ci-local.sh)\n");
exit(2);
