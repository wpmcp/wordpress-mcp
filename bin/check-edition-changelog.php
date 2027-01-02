<?php

/**
 * Fails when the readme in a built zip names a tool or operation that zip
 * does not have (wpmcp-pro#1189).
 *
 *   php bin/check-edition-changelog.php <version> <zip>... [--root=<checkout>]
 *
 * In 2.10.0 the WooCommerce edition shipped the change list of the full
 * plugin. For each zip this reads the <version> entries under Changelog and
 * Upgrade Notice, finds the names of tools and operations in them, and looks
 * for each in the PHP of the same zip:
 *
 *  - a tool: new Ability('wpmcp/<name>', ...), not in a group the edition
 *    never registers (Plugin::FLAVOR_GROUPS);
 *  - an operation: its name as a string literal. The list of names a build
 *    refuses (src/MCP/Not_In_Build.php) does not count.
 *
 * The names to look for come from tools/registry/ability-manifest.php and,
 * for operations, from the baseline in tests/ (left out with a note when
 * tests/ is not checked out). A name with a hyphen counts wherever it stands
 * alone; a name of one word ("query") only in backticks or before "tool" or
 * "operation". A name the checkout itself builds at run time cannot be read
 * from a zip and is a WARN. In a zip that sells Pro (it has the licensing
 * SDK) a line marked "(Pro" may name what only Pro has.
 *
 * It reads names, not meaning: a feature described without its tool's name is
 * still for a person to check.
 *
 * Exit 0 when nothing failed, 1 when something did, 2 on a usage error.
 */

declare(strict_types=1);

const NOT_A_REGISTRATION = '~(^|/)src/MCP/Not_In_Build\.php$~';

$root = dirname(__DIR__);
$args = [];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--root=')) {
        $root = rtrim(substr($arg, 7), '/');
    } elseif (str_starts_with($arg, '-')) {
        fwrite(STDERR, "check-edition-changelog: unknown flag $arg\n");
        exit(2);
    } else {
        $args[] = $arg;
    }
}
$version = array_shift($args) ?? '';
if (1 !== preg_match('/^\d+\.\d+\.\d+$/', $version) || [] === $args) {
    fwrite(STDERR, "usage: php bin/check-edition-changelog.php <version X.Y.Z> <zip>... [--root=<checkout>]\n");
    exit(2);
}
if (! class_exists(ZipArchive::class)) {
    fwrite(STDERR, "check-edition-changelog: PHP has no zip extension\n");
    exit(2);
}

$tiers = tool_tiers($root . '/tools/registry/ability-manifest.php');
if ([] === $tiers) {
    fwrite(STDERR, "check-edition-changelog: no tools in $root/tools/registry/ability-manifest.php\n");
    exit(2);
}
$operations = operation_names($root . '/tests/support/golden/baseline');
if ([] === $operations) {
    echo "skip  operations: no baseline in tests/, only the names of tools are checked\n";
}
$checkout = checkout_files($root);
$failed   = false;
foreach ($args as $zip) {
    $failed = ! check_zip($zip, $version, $tiers, $operations, $checkout) || $failed;
}
exit($failed ? 1 : 0);

/**
 * Prints the result for one zip; false when it failed.
 *
 * @param array<string, string> $tiers      tool name => free or pro
 * @param array<string, true>   $operations
 * @param array<string, string> $checkout   PHP source by path
 */
function check_zip(string $zip, string $version, array $tiers, array $operations, array $checkout): bool
{
    $label  = basename($zip);
    $files  = zip_files($zip);
    $readme = $files['readme.txt'] ?? null;
    if (null === $readme) {
        echo "FAIL  $label: no zip, or no readme.txt in it\n";
        return false;
    }
    $lines = entry_lines($readme, 'Changelog', $version);
    if ([] === $lines) {
        echo "FAIL  $label: its readme has no = $version = entry under Changelog\n";
        return false;
    }
    $lines    = array_merge($lines, entry_lines($readme, 'Upgrade Notice', $version));
    $sells    = [] !== preg_grep('~^vendor/freemius/~', array_keys($files));
    $php      = php_sources($files);
    $sound    = true;
    $found    = 0;
    $reported = [];
    foreach ($lines as $line) {
        foreach (names_in($line, array_keys($tiers + $operations)) as $name) {
            if (isset($reported[ $name ])) {
                continue;
            }
            if (has_name($php, $name, $tiers, $operations)) {
                $reported[ $name ] = true;
                ++$found;
                continue;
            }
            if ($sells && str_contains($line, '(Pro') && is_pro($name, $tiers, $operations, $checkout)) {
                continue;
            }
            $reported[ $name ] = true;
            if (! has_name($checkout, $name, $tiers, $operations)) {
                echo "WARN  $label: $name is registered at run time, check by hand that this edition has it\n";
                continue;
            }
            echo "FAIL  $label: the $version notes name $name, which this zip does not register: " . mb_substr($line, 0, 100) . "\n";
            $sound = false;
        }
    }
    if ($sound) {
        echo "ok    $label: the $version notes name nothing it lacks ($found names found in it)\n";
    }

    return $sound;
}

/** @return array<string, string> tool name without wpmcp/ => tier */
function tool_tiers(string $manifest): array
{
    $tiers = [];
    $data  = is_file($manifest) ? require $manifest : [];
    foreach ($data['abilities'] ?? [] as $name => $tier) {
        $tiers[ (string) preg_replace('~^wpmcp/~', '', (string) $name) ] = (string) $tier;
    }

    return $tiers;
}

/**
 * The operations of the dispatcher tools, and the actions of tools that have
 * them, in the full plugin.
 *
 * @return array<string, true>
 */
function operation_names(string $baseline): array
{
    $names = [];
    $read  = static fn (string $file): array => is_file("$baseline/$file") ? (array) json_decode((string) file_get_contents("$baseline/$file"), true) : [];
    foreach ($read('full.dispatchers.json') as $dispatcher) {
        $names = array_merge($names, $dispatcher['read_operations'] ?? [], $dispatcher['write_operations'] ?? []);
    }
    foreach ($read('full.abilities.json') as $ability) {
        foreach ([ 'operation', 'action' ] as $key) {
            $values = $ability['input_schema']['properties'][ $key ]['enum'] ?? [];
            // One-word actions ("save", "start") are ordinary English.
            $names  = array_merge($names, array_filter($values, static fn ($value): bool => is_string($value) && str_contains($value, '-')));
        }
    }

    return array_fill_keys($names, true);
}

/** @return array<string, string> the files of the plugin folder in the zip, by path inside it */
function zip_files(string $path): array
{
    $zip = new ZipArchive();
    if (! is_file($path) || true !== $zip->open($path, ZipArchive::RDONLY)) {
        return [];
    }
    $files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $inside = explode('/', (string) $zip->getNameIndex($i), 2)[1] ?? '';
        if ('' === $inside || str_ends_with($inside, '/')) {
            continue;
        }
        $wanted           = 'readme.txt' === $inside || (str_ends_with($inside, '.php') && ! str_starts_with($inside, 'vendor/'));
        $files[ $inside ] = $wanted ? (string) $zip->getFromIndex($i) : '';
    }
    $zip->close();

    return $files;
}

/** @return array<string, string> */
function checkout_files(string $root): array
{
    $files = [];
    foreach ([ 'src', 'pro/src', 'pro/modules' ] as $dir) {
        if (! is_dir("$root/$dir")) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[ substr($file->getPathname(), strlen($root) + 1) ] = (string) file_get_contents($file->getPathname());
        }
    }

    return php_sources($files);
}

/**
 * @param array<string, string> $files
 * @return array<string, string>
 */
function php_sources(array $files): array
{
    return array_filter(
        $files,
        static fn (string $path): bool => str_ends_with($path, '.php') && 1 !== preg_match(NOT_A_REGISTRATION, $path) && ! str_starts_with($path, 'vendor/'),
        ARRAY_FILTER_USE_KEY
    );
}

/** @return list<string> the lines of one version's entry in one section */
function entry_lines(string $readme, string $section, string $version): array
{
    $lines   = [];
    $in_part = false;
    $in      = false;
    foreach (preg_split('/\R/', $readme) ?: [] as $line) {
        if (1 === preg_match('/^== (.+) ==\s*$/', $line, $match)) {
            $in_part = $match[1] === $section;
            $in      = false;
        } elseif ($in_part && 1 === preg_match('/^= (.+) =\s*$/', $line, $match)) {
            $in = $match[1] === $version;
        } elseif ($in && '' !== trim($line)) {
            $lines[] = trim($line);
        }
    }

    return $lines;
}

/**
 * @param array<string> $names
 * @return list<string> those the line names
 */
function names_in(string $line, array $names): array
{
    $found = [];
    foreach ($names as $name) {
        $name = (string) $name;
        if (! str_contains($line, $name)) {
            continue;
        }
        $quoted = '(?:wpmcp[/-])?' . preg_quote($name, '~');
        $alone  = '(?<![\w/-])' . $quoted . '(?![\w-])';
        $match  = str_contains($name, '-') ? $alone : "`$quoted`|$alone(?:'s)?(?= (?:tool|operation)\\b)";
        if (1 === preg_match("~$match~", $line)) {
            $found[] = $name;
        }
    }

    return $found;
}

/**
 * Whether the PHP registers $name, as a tool or as an operation.
 *
 * @param array<string, string> $php
 * @param array<string, string> $tiers
 * @param array<string, true>   $operations
 */
function has_name(array $php, string $name, array $tiers, array $operations): bool
{
    foreach ($php as $path => $source) {
        if (! str_contains($source, $name)) {
            continue;
        }
        if (isset($tiers[ $name ]) && registers_tool($source, $name, str_ends_with($path, 'src/Plugin.php') ? flavor($php) : null)) {
            return true;
        }
        if (isset($operations[ $name ]) && has_literal($source, $name)) {
            return true;
        }
    }

    return false;
}

/**
 * Whether only Pro has $name.
 *
 * @param array<string, string> $tiers
 * @param array<string, true>   $operations
 * @param array<string, string> $checkout
 */
function is_pro(string $name, array $tiers, array $operations, array $checkout): bool
{
    $free = array_filter($checkout, static fn (string $path): bool => ! str_starts_with($path, 'pro/'), ARRAY_FILTER_USE_KEY);

    return 'pro' === ($tiers[ $name ] ?? '') || (! has_name($free, $name, $tiers, $operations) && has_name($checkout, $name, $tiers, $operations));
}

/**
 * The edition the main plugin file says it is, or ''.
 *
 * @param array<string, string> $php
 */
function flavor(array $php): string
{
    foreach ($php as $path => $source) {
        if (! str_contains($path, '/') && 1 === preg_match("/^define\( 'WPMCP_FLAVOR', '([^']+)' \);/m", $source, $match)) {
            return $match[1];
        }
    }

    return '';
}

/** @return list<array{0: int, 1: string}> the tokens without space and comments */
function code_tokens(string $source): array
{
    $tokens = [];
    foreach (token_get_all($source) as $token) {
        if (! is_array($token)) {
            $tokens[] = [ 0, $token ];
        } elseif (! in_array($token[0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true)) {
            $tokens[] = [ $token[0], $token[1] ];
        }
    }

    return $tokens;
}

function has_literal(string $source, string $value): bool
{
    foreach (code_tokens($source) as [ $id, $text ]) {
        if (T_CONSTANT_ENCAPSED_STRING === $id && substr($text, 1, -1) === $value) {
            return true;
        }
    }

    return false;
}

/** @param ?string $flavor the edition when this is the main class, whose groups an edition may leave out */
function registers_tool(string $source, string $name, ?string $flavor): bool
{
    if (! str_contains($source, 'wpmcp/' . $name)) {
        return false;
    }
    $tokens = code_tokens($source);
    $unused = null === $flavor || '' === $flavor ? [] : unused_methods($source, $tokens, $flavor);
    $method = '';
    foreach ($tokens as $i => [ $id, $text ]) {
        if (T_FUNCTION === $id && T_STRING === ($tokens[ $i + 1 ][0] ?? 0)) {
            $method = $tokens[ $i + 1 ][1];
        }
        if (T_CONSTANT_ENCAPSED_STRING !== $id || substr($text, 1, -1) !== 'wpmcp/' . $name) {
            continue;
        }
        $before = implode(' ', array_column(array_slice($tokens, max(0, $i - 5), min(5, $i)), 1));
        if (1 === preg_match('/new \\\\?(?:\w+\\\\)*Ability \((?: name :)?$/', $before) && ! isset($unused[ $method ])) {
            return true;
        }
    }

    return false;
}

/**
 * The methods of the main class that only a group this edition leaves out
 * calls: 'group' => fn () => $this->method($registrar) in its $groups.
 *
 * @param list<array{0: int, 1: string}> $tokens
 * @return array<string, true>
 */
function unused_methods(string $source, array $tokens, string $flavor): array
{
    if (1 !== preg_match("/'" . preg_quote($flavor, '/') . "' => \[(.*?)\]/s", substr($source, (int) strpos($source, 'FLAVOR_GROUPS = [')), $match)) {
        return [];
    }
    preg_match_all("/'(\w+)'/", $match[1], $kept);
    preg_match_all("/'(\w+)'\s*=> fn \(\) => \\\$this->(\w+)\(/", $source, $groups, PREG_SET_ORDER);
    $unused = [];
    foreach ($groups as [ , $group, $method ]) {
        if (! in_array($group, $kept[1], true)) {
            $unused[ $method ] = true;
        }
    }

    // Callers of every method; what only an unused one calls is unused too.
    $callers = [];
    $in      = '';
    foreach ($tokens as $i => [ $id, $text ]) {
        if (T_FUNCTION === $id && T_STRING === ($tokens[ $i + 1 ][0] ?? 0)) {
            $in = $tokens[ $i + 1 ][1];
        } elseif (T_STRING === $id && in_array($tokens[ $i - 1 ][1] ?? '', [ '->', '::' ], true)) {
            $callers[ $text ][ $in ] = true;
        }
    }
    do {
        $before = count($unused);
        foreach ($callers as $method => $by) {
            if ([] === array_diff_key($by, $unused)) {
                $unused[ $method ] = true;
            }
        }
    } while (count($unused) > $before);

    return $unused;
}
