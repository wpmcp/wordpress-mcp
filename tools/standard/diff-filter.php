<?php

/**
 * The legacy baseline of `composer standard --diff`: keeps only the findings
 * on lines a change added or modified, so legacy code is held to the
 * standard exactly where it is touched. A new (or untracked) file keeps every
 * finding.
 *
 *   phpstan ... --error-format=json | php tools/standard/diff-filter.php phpstan <base>
 *   phpcs ... --report=json         | php tools/standard/diff-filter.php phpcs <base>
 *   ... | php tools/standard/diff-filter.php phpstan <base> --repo=pro
 *
 * With --repo=<dir> (a nested repo under the plugin root, such as the pro/
 * submodule; wpmcp-pro#549), <base> is a commit of that repo, and findings in
 * files under <dir>/ are matched against that repo's diff, with the <dir>/
 * prefix stripped for git. Files outside <dir>/ are looked up in the plugin
 * repo as without the option. Git runs for the nested repo without the
 * GIT_DIR, GIT_WORK_TREE and GIT_INDEX_FILE that git exports to hooks run in
 * a worktree (the pre-push hook): with them, `git -C pro` reads the plugin
 * repo, every pro file looks new and every legacy finding is kept
 * (wpmcp-pro#552).
 * A file renamed or moved since <base> (git's rename detection, -M) keeps
 * only the findings on lines that differ from the file it was moved from.
 * Prints the kept findings as `path:line: message [code]` and exits 1 when
 * any is kept, 0 when none, 2 on bad input.
 */

declare(strict_types=1);

[$wpmcp_tool, $wpmcp_base] = [$argv[1] ?? '', $argv[2] ?? ''];
$wpmcp_repo = '';
$wpmcp_extra = array_slice($argv ?? [], 3);
foreach ($wpmcp_extra as $wpmcp_arg) {
    if (str_starts_with($wpmcp_arg, '--repo=')) {
        $wpmcp_repo = trim(substr($wpmcp_arg, strlen('--repo=')), '/');
    }
}
if (! in_array($wpmcp_tool, ['phpstan', 'phpcs'], true) || '' === $wpmcp_base || count($wpmcp_extra) > 1 || (1 === count($wpmcp_extra) && '' === $wpmcp_repo)) {
    fwrite(STDERR, "usage: php tools/standard/diff-filter.php phpstan|phpcs <base-sha> [--repo=<nested repo dir>]\n");
    exit(2);
}
$wpmcp_root = (string) realpath(dirname(__DIR__, 2));
if ('' !== $wpmcp_repo && ! is_dir($wpmcp_root . '/' . $wpmcp_repo)) {
    fwrite(STDERR, "diff-filter: --repo={$wpmcp_repo} is not a directory under {$wpmcp_root}\n");
    exit(2);
}
$wpmcp_report = json_decode((string) stream_get_contents(STDIN), true);
if (! is_array($wpmcp_report)) {
    fwrite(STDERR, "diff-filter: {$wpmcp_tool} did not print a JSON report\n");
    exit(2);
}

/** @return array<int, true>|null changed line numbers, null when the whole file is new */
function wpmcp_changed(string $base, string $relative, string $git_dir = ''): ?array
{
    // A nested repo must not inherit the plugin repo's GIT_DIR from a hook.
    $git = '' === $git_dir ? 'git' : 'env -u GIT_DIR -u GIT_WORK_TREE -u GIT_INDEX_FILE git -C ' . escapeshellarg($git_dir);
    $out = [];
    $paths = escapeshellarg($relative);
    exec($git . ' cat-file -e ' . escapeshellarg($base . ':' . $relative) . ' 2>/dev/null', $out, $code);
    if (0 !== $code) {
        $from = wpmcp_renamed_from($git, $base, $relative);
        if (null === $from) {
            return null;
        }
        $paths = escapeshellarg($from) . ' ' . $paths;
    }
    $lines = [];
    $diff = [];
    exec($git . ' diff -M -U0 --no-color ' . escapeshellarg($base) . ' -- ' . $paths, $diff);
    foreach ($diff as $row) {
        if (1 !== preg_match('/^@@ -\d+(?:,\d+)? \+(\d+)(?:,(\d+))? @@/', $row, $m)) {
            continue;
        }
        $start = (int) $m[1];
        $count = isset($m[2]) ? (int) $m[2] : 1;
        for ($i = $start; $i < $start + $count; $i++) {
            $lines[ $i ] = true;
        }
    }
    return $lines;
}

/** The path at <base> that git's rename detection pairs with $relative, or null. */
function wpmcp_renamed_from(string $git, string $base, string $relative): ?string
{
    static $renames = [];
    if (! isset($renames[ $git ])) {
        $renames[ $git ] = [];
        $rows = [];
        exec($git . ' diff -M --name-status --diff-filter=R --no-color ' . escapeshellarg($base) . ' 2>/dev/null', $rows);
        foreach ($rows as $row) {
            $parts = explode("\t", $row);
            if (3 === count($parts)) {
                $renames[ $git ][ $parts[2] ] = $parts[1];
            }
        }
    }
    return $renames[ $git ][ $relative ] ?? null;
}

/**
 * @param array<mixed> $report
 * @return list<array{string, int, string}> file, line, message
 */
function wpmcp_findings(array $report, string $code_key): array
{
    $findings = [];
    $files = is_array($report['files'] ?? null) ? $report['files'] : [];
    foreach ($files as $file => $row) {
        $messages = is_array($row) && is_array($row['messages'] ?? null) ? $row['messages'] : [];
        foreach ($messages as $message) {
            if (! is_array($message)) {
                continue;
            }
            $line = is_int($message['line'] ?? null) ? $message['line'] : 0;
            $text = is_string($message['message'] ?? null) ? $message['message'] : '';
            $code = is_string($message[ $code_key ] ?? null) ? $message[ $code_key ] : '';
            $findings[] = [(string) $file, $line, "{$text} [{$code}]"];
        }
    }
    $errors = is_array($report['errors'] ?? null) ? $report['errors'] : [];
    foreach ($errors as $error) {
        if (is_string($error)) {
            $findings[] = ['', 0, $error];
        }
    }
    return $findings;
}

$findings = wpmcp_findings($wpmcp_report, 'phpstan' === $wpmcp_tool ? 'identifier' : 'source');

$kept = [];
$cache = [];
foreach ($findings as [$file, $line, $message]) {
    if ('' === $file) {
        $kept[] = $message;
        continue;
    }
    $real = (string) realpath($file);
    $relative = str_starts_with($real, $wpmcp_root . '/') ? substr($real, strlen($wpmcp_root) + 1) : $file;
    if ('' !== $wpmcp_repo && str_starts_with($relative, $wpmcp_repo . '/')) {
        $cache[ $relative ] ??= ['lines' => wpmcp_changed($wpmcp_base, substr($relative, strlen($wpmcp_repo) + 1), $wpmcp_root . '/' . $wpmcp_repo)];
    } else {
        $cache[ $relative ] ??= ['lines' => wpmcp_changed($wpmcp_base, $relative)];
    }
    $changed = $cache[ $relative ]['lines'];
    if (null === $changed || isset($changed[ $line ])) {
        $kept[] = "{$relative}:{$line}: {$message}";
    }
}

if ([] !== $kept) {
    echo implode("\n", $kept), "\n";
    exit(1);
}
exit(0);
