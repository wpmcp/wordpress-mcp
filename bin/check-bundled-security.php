<?php

/**
 * Fails when a runtime library WPMCP ships has a newer security release.
 *
 *   php bin/check-bundled-security.php [--lock=composer.lock] [--fixtures=<dir>]
 *
 * composer audit only knows published advisories. A library can fix a
 * security problem in a release without one, as MCP Adapter 0.7.1 did, so
 * this reads the notes of every release newer than the locked one. Libraries
 * that stopped publishing GitHub releases are read from their CHANGELOG.md.
 *
 * Reads GitHub with gh. --fixtures reads <dir>/<owner>-<repo>.releases.json
 * and .changelog.md instead (tests). Exit 0 when nothing is due, 1 when an
 * update is due or a library's history cannot be read, 2 on a usage error.
 */

declare(strict_types=1);

const SECURITY_WORDS = '/\b(security|vulnerabilit(?:y|ies)|CVE-\d|GHSA-)/i';

$options  = getopt('', ['lock:', 'fixtures:']);
$lock     = (string) ($options['lock'] ?? dirname(__DIR__) . '/composer.lock');
$fixtures = isset($options['fixtures']) ? (string) $options['fixtures'] : null;
$locked   = is_file($lock) ? json_decode((string) file_get_contents($lock), true) : null;
if (! is_array($locked) || empty($locked['packages'])) {
    fwrite(STDERR, "check-bundled-security: no packages in $lock\n");
    exit(2);
}

/** The output of gh api, or the fixture; null when it cannot be read. */
function read_source(string $repo, string $kind, ?string $fixtures): ?string
{
    if (null !== $fixtures) {
        $file = $fixtures . '/' . str_replace('/', '-', $repo) . '.' . $kind;
        return is_file($file) ? (string) file_get_contents($file) : null;
    }
    $args = 'releases.json' === $kind
        ? escapeshellarg("repos/$repo/releases?per_page=100")
        : '-H ' . escapeshellarg('Accept: application/vnd.github.raw') . ' ' . escapeshellarg("repos/$repo/contents/CHANGELOG.md");
    exec("gh api $args 2>/dev/null", $lines, $code);
    return 0 === $code ? implode("\n", $lines) : null;
}

/** @return array<string, string> notes by version, from GitHub releases */
function release_notes(?string $json): array
{
    $notes = [];
    foreach ((array) json_decode((string) $json, true) as $release) {
        if (is_array($release) && isset($release['tag_name']) && empty($release['prerelease']) && empty($release['draft'])) {
            $notes[ltrim((string) $release['tag_name'], 'v')] = ($release['name'] ?? '') . "\n" . ($release['body'] ?? '');
        }
    }
    return $notes;
}

/** @return array<string, string> notes by version, from "## [1.2.3]" headings */
function changelog_notes(?string $text): array
{
    $parts = preg_split('/^##\s+\[?v?(\d+\.\d+[\w.\-]*)\]?.*$/m', (string) $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    $notes = [];
    for ($i = 1; $i + 1 < count((array) $parts); $i += 2) {
        $notes[$parts[$i]] = $parts[$i + 1];
    }
    return $notes;
}

$failed = false;
foreach ($locked['packages'] as $package) {
    $name    = (string) $package['name'];
    $version = ltrim((string) $package['version'], 'v');
    if (! preg_match('~github\.com[/:]([\w.\-]+/[\w.\-]+?)(?:\.git)?$~', (string) ($package['source']['url'] ?? ''), $match)) {
        echo "FAIL  $name $version: no GitHub source in the lock file, check its releases by hand\n";
        $failed = true;
        continue;
    }
    $notes = release_notes(read_source($match[1], 'releases.json', $fixtures));
    if (! isset($notes[$version])) {
        // The locked version is not among the releases, so they are not the full history.
        $notes = changelog_notes(read_source($match[1], 'changelog.md', $fixtures)) + $notes;
    }
    if (! isset($notes[$version])) {
        echo "FAIL  $name $version: this version is in neither the releases nor the changelog of {$match[1]}, check by hand\n";
        $failed = true;
        continue;
    }
    $due = [];
    foreach ($notes as $release => $text) {
        if (version_compare((string) $release, $version, '>') && preg_match(SECURITY_WORDS, $text)) {
            $due[] = (string) $release;
        }
    }
    usort($due, 'version_compare');
    if ([] !== $due) {
        echo "FAIL  $name $version: newer release notes mention security (" . implode(', ', $due) . "), read them and update\n";
        $failed = true;
    } else {
        echo "ok    $name $version: no newer release mentions security\n";
    }
}
exit($failed ? 1 : 0);
