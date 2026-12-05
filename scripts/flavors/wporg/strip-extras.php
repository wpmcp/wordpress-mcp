<?php
/**
 * Optional flavor manifest keys for scripts/flavors/wporg/strip.php, kept in
 * their own file so the strip itself only gains the calls (strip.php is a
 * seamed central file, docs/CODING-STANDARD.md rule 12). A manifest that
 * leaves a key out gets the default and nothing changes for it; only the
 * store-agent edition (scripts/flavors/store-agent/manifest.php) sets them.
 *
 *   replaced_files         staged relative path => source path relative to
 *                          the manifest's directory. The target must exist,
 *                          so a replacement never adds a file the source tree
 *                          does not ship. Copied before the edits.
 *   removed_file_methods   staged relative path => list of method names,
 *                          deleted with strip.php's remove_method() (the
 *                          brace matching that removed_methods uses on
 *                          Plugin.php).
 *   prune_orphan_handlers  true to delete, after the named registrations are
 *                          gone, each single-line `$var = new X(...);` in
 *                          Plugin.php whose variable nothing else in the same
 *                          function uses.
 */

declare(strict_types=1);

/**
 * Default and shape-check the optional keys. Exits 2 on a malformed key, as
 * strip.php does for its own keys.
 *
 * @param array<string, mixed> $manifest
 * @return array<string, mixed>
 */
function strip_extras_normalize(array $manifest, string $manifest_path): array
{
    $maps = ['replaced_files' => 'map a staged path to a source path', 'removed_file_methods' => 'map a staged path to a list of method names'];
    foreach ($maps as $key => $shape) {
        if (! array_key_exists($key, $manifest)) {
            $manifest[ $key ] = [];
        } elseif (! is_array($manifest[ $key ])) {
            fwrite(STDERR, sprintf("%s: '%s' must %s\n", $manifest_path, $key, $shape));
            exit(2);
        }
    }
    if (! array_key_exists('prune_orphan_handlers', $manifest)) {
        $manifest['prune_orphan_handlers'] = false;
    } elseif (! is_bool($manifest['prune_orphan_handlers'])) {
        fwrite(STDERR, sprintf("%s: 'prune_orphan_handlers' must be a boolean\n", $manifest_path));
        exit(2);
    }

    return $manifest;
}

/**
 * Copy the replaced files over the stage.
 *
 * @param array<string, mixed> $manifest
 * @param list<string>         $failures
 */
function strip_extras_replace_files(array $manifest, string $manifest_path, string $stage, array &$failures): int
{
    $applied = 0;
    foreach ($manifest['replaced_files'] as $relative => $source) {
        $from = dirname($manifest_path) . '/' . $source;
        $to   = $stage . '/' . $relative;
        if (! is_string($relative) || ! is_string($source) || ! is_file($from)) {
            $failures[] = sprintf('replaced file %s: source %s not found', $relative, $source);
            continue;
        }
        if (! is_file($to)) {
            $failures[] = sprintf('replaced file %s: not in the staged tree', $relative);
            continue;
        }
        if (! copy($from, $to)) {
            $failures[] = sprintf('replaced file %s: could not be copied', $relative);
            continue;
        }
        $applied++;
    }

    return $applied;
}

/**
 * Delete the listed methods from files other than Plugin.php.
 *
 * @param array<string, mixed> $manifest
 * @param list<string>         $failures
 */
function strip_extras_remove_file_methods(array $manifest, string $stage, array &$failures): int
{
    $applied = 0;
    foreach ($manifest['removed_file_methods'] as $relative => $methods) {
        foreach ((array) $methods as $method) {
            $result = remove_method($stage . '/' . $relative, (string) $method);
            if (true !== $result) {
                $failures[] = sprintf('%s: %s', $relative, $result);
                continue;
            }
            $applied++;
        }
    }

    return $applied;
}

/**
 * Delete each single-line `$var = new Some_Class(...);` statement in $path
 * whose variable is not used anywhere else in the same function body. Run
 * after named registrations are removed, it takes out the handler objects
 * those registrations were the only users of, so the handler classes stop
 * being referenced and the class gates can prove they are gone.
 *
 * Function bodies are found by brace matching over the token stream; a
 * variable counts as used when the same T_VARIABLE token appears again
 * anywhere in that body, closures included, so the pass errs on keeping.
 *
 * @return int statements removed
 */
function prune_orphan_handlers(string $path): int
{
    $contents = (string) file_get_contents($path);
    $tokens   = token_get_all($contents);
    $count    = count($tokens);
    $bodies   = [];
    for ($i = 0; $i < $count; $i++) {
        if (! is_array($tokens[ $i ]) || T_FUNCTION !== $tokens[ $i ][0]) {
            continue;
        }
        $j = $i + 1;
        while ($j < $count && '{' !== $tokens[ $j ] && ';' !== $tokens[ $j ]) {
            $j++;
        }
        if ($j >= $count || ';' === $tokens[ $j ]) {
            continue;
        }
        $depth = 0;
        for ($k = $j; $k < $count; $k++) {
            $text = is_array($tokens[ $k ]) ? $tokens[ $k ][1] : $tokens[ $k ];
            if ('{' === $text || (is_array($tokens[ $k ]) && in_array($tokens[ $k ][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif ('}' === $text) {
                $depth--;
                if (0 === $depth) {
                    break;
                }
            }
        }
        $bodies[] = [$j, $k];
        $i = $k;
    }

    $lines  = explode("\n", $contents);
    $remove = [];
    foreach ($bodies as [$from, $to]) {
        $uses = [];
        for ($t = $from; $t <= $to; $t++) {
            if (is_array($tokens[ $t ]) && T_VARIABLE === $tokens[ $t ][0]) {
                $uses[ $tokens[ $t ][1] ][] = $t;
            }
        }
        foreach ($uses as $variable => $positions) {
            if (1 !== count($positions) || '$this' === $variable) {
                continue;
            }
            $line_number = $tokens[ $positions[0] ][2];
            $line        = $lines[ $line_number - 1 ] ?? '';
            if (1 === preg_match('/^\s*' . preg_quote($variable, '/') . '\s*=\s*new\s+\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*\([^;]*\);\s*$/', $line)) {
                $remove[ $line_number - 1 ] = true;
            }
        }
    }
    if ([] === $remove) {
        return 0;
    }
    foreach (array_keys($remove) as $index) {
        unset($lines[ $index ]);
    }
    file_put_contents($path, implode("\n", $lines));

    return count($remove);
}
