#!/usr/bin/env php
<?php

/**
 * Tags every free symbol Pro relies on with an `@api pro` docblock line
 * (wpmcp-pro#637, part of #7): each class, interface, method and constant
 * listed in tools/pro-api/pro-api.json (bin/pro-api-manifest.php). Such a
 * symbol changes only behind a deprecation wrapper kept for at least one
 * release (CONTRIBUTING.md). Docblocks only; idempotent, so a second run
 * changes nothing.
 *
 *   php bin/pro-api-tag.php           # tag the symbols in src/
 *   php bin/pro-api-tag.php --check   # exit 1 and list what is untagged
 *
 * Exit 2 when the manifest or the WordPress stubs (bash bin/standard.sh
 * --install) are missing.
 */

declare(strict_types=1);

require_once __DIR__ . '/pro-api-reflect.php';

const WPMCP_API_TAG = '@api pro';

$wpmcp_root     = dirname(__DIR__);
$wpmcp_manifest = $wpmcp_root . '/tools/pro-api/pro-api.json';
$wpmcp_stubs    = $wpmcp_root . '/tools/standard/vendor/php-stubs/wordpress-stubs/wordpress-stubs.php';
$wpmcp_check    = in_array('--check', $argv, true);
if (! is_file($wpmcp_manifest) || ! is_file($wpmcp_stubs)) {
    fwrite(STDERR, "pro-api-tag: needs tools/pro-api/pro-api.json and the WordPress stubs (bash bin/standard.sh --install)\n");
    exit(2);
}
$wpmcp_listed = json_decode((string) file_get_contents($wpmcp_manifest), true);
if (! is_array($wpmcp_listed) || ! is_array($wpmcp_listed['classes'] ?? null)) {
    fwrite(STDERR, "pro-api-tag: tools/pro-api/pro-api.json is not a manifest\n");
    exit(2);
}

wpmcp_pro_api_load($wpmcp_root, $wpmcp_stubs);

/**
 * Where to tag: file => list of [kind, name, first line, last line], the
 * lines bounding the declaration's enclosing class (constants) or itself.
 *
 * @var array<string, list<array{0: string, 1: string, 2: int, 3: int}>> $wpmcp_targets
 */
$wpmcp_targets = [];
$wpmcp_src     = realpath($wpmcp_root . '/src') . '/';
$wpmcp_add     = static function (string $file, string $kind, string $name, int $from, int $to) use (&$wpmcp_targets, $wpmcp_src): void {
    $real = realpath($file);
    if (false !== $real && str_starts_with($real, $wpmcp_src)) {
        $wpmcp_targets[ $real ][] = [ $kind, $name, $from, $to ];
    }
};

foreach ($wpmcp_listed['classes'] as $wpmcp_class => $wpmcp_entry) {
    if (! class_exists($wpmcp_class) && ! interface_exists($wpmcp_class) && ! trait_exists($wpmcp_class)) {
        fwrite(STDERR, "pro-api-tag: {$wpmcp_class} does not load; skipped\n");
        continue;
    }
    $wpmcp_ref = new ReflectionClass($wpmcp_class);
    $wpmcp_add((string) $wpmcp_ref->getFileName(), 'class', $wpmcp_ref->getShortName(), (int) $wpmcp_ref->getStartLine(), (int) $wpmcp_ref->getStartLine());
    foreach (array_keys((array) ($wpmcp_entry['methods'] ?? [])) as $wpmcp_method) {
        if (! $wpmcp_ref->hasMethod((string) $wpmcp_method)) {
            continue;
        }
        $wpmcp_m = $wpmcp_ref->getMethod((string) $wpmcp_method);
        $wpmcp_add((string) $wpmcp_m->getFileName(), 'function', $wpmcp_m->getName(), (int) $wpmcp_m->getStartLine(), (int) $wpmcp_m->getEndLine());
    }
    foreach ((array) ($wpmcp_entry['constants'] ?? []) as $wpmcp_const) {
        if (! $wpmcp_ref->hasConstant((string) $wpmcp_const)) {
            continue;
        }
        $wpmcp_owner = ( new ReflectionClassConstant($wpmcp_class, (string) $wpmcp_const) )->getDeclaringClass();
        $wpmcp_add((string) $wpmcp_owner->getFileName(), 'const', (string) $wpmcp_const, (int) $wpmcp_owner->getStartLine(), (int) $wpmcp_owner->getEndLine());
    }
}

/**
 * The index of the first token of the declaration whose name token is at
 * $at: back over modifiers, a type (typed constants) and attributes.
 *
 * @param list<PhpToken> $tokens
 */
function wpmcp_statement_start(array $tokens, int $at): int
{
    $skip  = [ T_WHITESPACE, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_FINAL, T_ABSTRACT, T_READONLY ];
    $start = $at;
    for ($i = $at - 1; $i >= 0; $i--) {
        $t = $tokens[ $i ];
        if ($t->is(']')) {
            // An attribute: back to its #[ opener.
            $depth = 0;
            for (; $i >= 0; $i--) {
                if ($tokens[ $i ]->is(']')) {
                    ++$depth;
                } elseif ($tokens[ $i ]->is('[') || $tokens[ $i ]->is(T_ATTRIBUTE)) {
                    --$depth;
                    if (0 === $depth && $tokens[ $i ]->is(T_ATTRIBUTE)) {
                        break;
                    }
                }
            }
            $start = $i;
            continue;
        }
        if ($t->is($skip)) {
            if (! $t->is(T_WHITESPACE)) {
                $start = $i;
            }
            continue;
        }
        break;
    }
    return $start;
}

/** The docblock $doc with the tag added before its close, kept at $indent. */
function wpmcp_tag_doc(string $doc, string $indent): string
{
    if (! str_contains($doc, "\n")) {
        $text = trim(substr($doc, 3, -2));
        return "/**\n" . ( '' === $text ? '' : $indent . ' * ' . $text . "\n" . $indent . " *\n" ) . $indent . ' * ' . WPMCP_API_TAG . "\n" . $indent . ' */';
    }
    if (1 === preg_match('/\n[ \t]*\*\/$/', $doc)) {
        return (string) preg_replace('/\n[ \t]*\*\/$/', "\n" . $indent . ' * ' . WPMCP_API_TAG . "\n" . $indent . ' */', $doc, 1);
    }
    return rtrim(substr($doc, 0, -2)) . "\n" . $indent . ' * ' . WPMCP_API_TAG . "\n" . $indent . ' */';
}

$wpmcp_untagged = [];
$wpmcp_changed  = 0;
foreach ($wpmcp_targets as $wpmcp_file => $wpmcp_list) {
    $wpmcp_code   = (string) file_get_contents($wpmcp_file);
    $wpmcp_tokens = PhpToken::tokenize($wpmcp_code);
    $wpmcp_edits  = []; // token index of the statement start => true
    foreach ($wpmcp_list as [ $kind, $name, $from, $to ]) {
        $keyword = [ 'class' => [ T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM ], 'function' => [ T_FUNCTION ], 'const' => [ T_CONST, T_CASE ] ][ $kind ];
        $found   = null;
        foreach ($wpmcp_tokens as $i => $t) {
            if (! $t->is($keyword) || $t->line < $from || $t->line > $to) {
                continue;
            }
            // The declared name: a class's first identifier; a method's or
            // constant's last one before ( or =, past a constant's type.
            for ($j = $i + 1; $j < count($wpmcp_tokens) && ! $wpmcp_tokens[ $j ]->is([ '=', '(', '{', ';' ]); $j++) {
                // A method may be named after a keyword (list): any identifier.
                if ($wpmcp_tokens[ $j ]->is(T_STRING) || ('class' !== $kind && 1 === preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $wpmcp_tokens[ $j ]->text))) {
                    $candidate = $wpmcp_tokens[ $j ]->text;
                    if ('class' === $kind) {
                        break;
                    }
                }
            }
            if (isset($candidate) && 0 === strcasecmp($candidate, $name)) {
                $found = $i;
                unset($candidate);
                break;
            }
            unset($candidate);
        }
        if (null === $found) {
            fwrite(STDERR, "pro-api-tag: {$kind} {$name} not found in {$wpmcp_file}\n");
            continue;
        }
        $wpmcp_edits[ wpmcp_statement_start($wpmcp_tokens, $found) ] = $kind . ' ' . $name;
    }

    // Apply bottom to top so earlier indexes stay valid.
    krsort($wpmcp_edits);
    foreach ($wpmcp_edits as $start => $label) {
        $prev = $start - 1;
        while ($prev >= 0 && $wpmcp_tokens[ $prev ]->is(T_WHITESPACE)) {
            --$prev;
        }
        $line_ws = $start > 0 && $wpmcp_tokens[ $start - 1 ]->is(T_WHITESPACE) ? $wpmcp_tokens[ $start - 1 ]->text : "\n";
        $indent  = (string) substr($line_ws, (int) strrpos($line_ws, "\n") + 1);
        if ($prev >= 0 && $wpmcp_tokens[ $prev ]->is(T_DOC_COMMENT)) {
            if (str_contains($wpmcp_tokens[ $prev ]->text, WPMCP_API_TAG)) {
                continue;
            }
            $wpmcp_untagged[] = substr($wpmcp_file, strlen($wpmcp_src)) . ': ' . $label;
            $wpmcp_tokens[ $prev ]->text = wpmcp_tag_doc($wpmcp_tokens[ $prev ]->text, $indent);
        } else {
            $wpmcp_untagged[] = substr($wpmcp_file, strlen($wpmcp_src)) . ': ' . $label;
            $wpmcp_tokens[ $start ]->text = '/** ' . WPMCP_API_TAG . " */\n" . $indent . $wpmcp_tokens[ $start ]->text;
        }
    }

    $wpmcp_new = implode('', array_map(static fn (PhpToken $t): string => $t->text, $wpmcp_tokens));
    if ($wpmcp_check || $wpmcp_new === $wpmcp_code) {
        continue;
    }

    file_put_contents($wpmcp_file, $wpmcp_new);
    ++$wpmcp_changed;
}

if ($wpmcp_check) {
    foreach ($wpmcp_untagged as $wpmcp_line) {
        echo $wpmcp_line, "\n";
    }
    exit([] === $wpmcp_untagged ? 0 : 1);
}
echo 'pro-api-tag: tagged ', count($wpmcp_untagged), ' symbol(s) in ', $wpmcp_changed, " file(s)\n";
