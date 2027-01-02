<?php

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- ABSPATH guard is an intentional side effect.
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- WP-style snake_case class name is intentional (matches the rest of WPMCP\Tools\Media).
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP-style snake_case method names are intentional (matches the rest of WPMCP\Tools\Media).

namespace WPMCP\Tools\Media;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Finds a group of attachments in one stored text: their ids in the forms
 * blocks, shortcodes, JSON and serialized arrays use, and their addresses
 * plain, percent-encoded and as JSON escapes them.
 *
 * A use is sure when the text can hardly mean anything else. It is unsure
 * for a plain number or list of numbers, for the file name under another
 * address, and for a gallery of what is attached to a post.
 */
final class Media_Matcher
{
    /** Stands for the cut in a text read in pieces: neither a digit nor an end. */
    public const CUT = "\x01";

    /** What WordPress adds to the name of a file it makes from another. */
    private const MADE_BY_WORDPRESS = '/^(?:-scaled|-rotated|-pdf|-e\d+|-\d+x\d+)*\./i';

    private readonly string $ids;

    private readonly ?string $names;

    /** @var array<string, array<int, string>> File name in lower case, without backslashes => attachment id => its folder. */
    private array $files = [];

    /** @var array<int, list<int>> Post id => attachments that belong to it. */
    private readonly array $children;

    /** @var array<int, true> */
    private readonly array $wanted;

    /**
     * @param non-empty-array<int, list<string>> $stems   Media_Uses::path_stems() by attachment id.
     * @param array<int, int>                    $parents Attachment id => the post it is attached to.
     */
    public function __construct(private readonly array $stems, array $parents)
    {
        $children = [];
        foreach ($parents as $id => $parent) {
            if ($parent > 0) {
                $children[ $parent ][] = $id;
            }
        }
        $this->children = $children;
        $this->wanted   = array_fill_keys(array_keys($stems), true);
        $this->ids      = '(' . Media_Words::expression(array_map('strval', array_keys($stems)), '(?:') . ')';
        $names          = $this->names();
        $this->names    = [] === $names ? null : '~(?:/|%2F)(' . Media_Words::expression($names, '(?:') . ')(?=[.-])~i';
    }

    /**
     * An expression for the database that matches every text read() finds
     * something in, and some more. MySQL 5.7, MySQL 8 and MariaDB read it
     * the same way. There are no word boundaries around the ids: they made
     * MariaDB some twenty times slower.
     */
    public function rough(): string
    {
        $ids   = Media_Words::expression(array_map('strval', array_values(array_unique([ ...array_keys($this->stems), ...array_keys($this->children) ]))), '(');
        $names = $this->names();

        return $ids . ([] === $names ? '' : '|(/|%2F)(' . Media_Words::expression($names, '(') . ')[.-]');
    }

    /**
     * @param string $text    The stored value, or a piece of it with CUT where it was cut.
     * @param bool   $picture The value has a name that says picture, so a plain id in it is one.
     * @param bool   $numbers Plain numbers in it can be ids.
     * @return array<int, bool> Attachment id => whether the use is sure.
     * @throws \RuntimeException When the text cannot be searched.
     */
    public function read(string $text, bool $picture, bool $numbers): array
    {
        $found = [];
        if (1 === $this->match('~(?:(?<![0-9])|(?<=u0022))' . $this->ids . '(?![0-9' . self::CUT . '])~', $text)) {
            foreach ($this->sure_ids($text) as $id) {
                $found[ $id ] = true;
            }
            foreach ($numbers && $picture ? $this->plain_ids($text) : [] as $id) {
                $found[ $id ] = true;
            }
            foreach ($numbers ? $this->possible_ids($text) : [] as $id) {
                $found[ $id ] ??= false;
            }
        }
        foreach ($this->addresses($text) as $id => $sure) {
            $found[ $id ] = $sure || ($found[ $id ] ?? false);
        }
        foreach ($this->galleries($text) as $id) {
            $found[ $id ] ??= false;
        }

        return $found;
    }

    /** @return list<int> */
    private function sure_ids(string $text): array
    {
        $n   = $this->ids;
        $end = '(?![0-9' . self::CUT . '])';
        $out = $this->all("~(?|wp-image-{$n}{$end}|id\\\\*\"\\s*:\\s*(?:\\\\*\"){$n}(?=\\\\*\")|id\\\\*\"\\s*:\\s*{$n}(?=\\s*[,}\\]])|(?:id|\"custom_logo|\"header_video)\";(?:i:|s:\\d+:\"){$n}(?=[\";]))~i", $text);
        // ids="4,5" and "ids":[4,5], then the same as a serialized list.
        $lists = $this->all('~ids\\\\*"?\s*[:=]\s*(?:\[|\\\\*")([0-9][0-9,"\\\\\s]*+)~i', $text, false);
        foreach ($this->all('~ids";a:\d+:\{((?:i:\d++;(?:i:\d++;|s:\d++:"\d*+";))++)~i', $text, false) as $list) {
            $lists[] = (string) preg_replace([ '~i:\d+;(i:\d+;|s:\d+:"\d*";)~', '~s:\d+:~' ], [ '$1', '' ], $list);
        }

        return [ ...$out, ...$this->in_lists($lists) ];
    }

    /**
     * An id as the whole value, or as an entry of a list.
     *
     * @return list<int>
     */
    private function plain_ids(string $text): array
    {
        $n = $this->ids;

        return $this->all("~(?|(?:^|(?<=[,\"\\[]))\\s*{$n}(?=\\s*(?:[,\"\\]]|$))|(?<=;i:){$n}(?=;))~D", $text);
    }

    /** @return list<int> */
    private function possible_ids(string $text): array
    {
        $n   = $this->ids;
        $end = '(?![0-9' . self::CUT . '])';
        $out = $this->all("~(?|(?:^|(?<=[,\"'=\\[|])|(?<=u0022)|(?<=&quot;))\\s*{$n}(?=\\s*(?:[,\"'&\\\\\\]|]|$))|:\\s*{$n}(?=\\s*[,}\\]])|(?<=i:){$n}(?=;)|(?:attachment_id=|attachment_|wp-att-){$n}{$end})~iD", $text);
        // "3 46 4", "3|46" and "3:full,46:large": nothing but numbers, with a size for each at most.
        $lists = $this->all('~(?:^|["\'\[]|u0022|&quot;)\s*((?:\d++(?::[a-z_-]++)?[\s,|;]*+){2,}+)(?=["\'\]&\\\\]|$)~iD', $text, false);

        return [ ...$out, ...$this->in_lists($lists) ];
    }

    /** @return array<int, bool> */
    private function addresses(string $text): array
    {
        if (null === $this->names) {
            return [];
        }
        $out = [];
        $at  = 0;
        while (1 === $this->match($this->names, $text, $hit, $at)) {
            [ $name, $start ] = $hit[1];
            $at               = $start;
            $name_end         = $start + strlen($name);
            $key              = self::key($name);
            $after            = substr($text, $name_end, 200);
            // "/photo-1." is that file, and as good as surely not photo.jpg; "/photo-300x200." is photo.jpg as well.
            for ($length = strlen($key); $length > 0; $length--) {
                $part = substr($key, 0, $length);
                $rest = substr($key, $length) . $after;
                if (! isset($this->files[ $part ]) || ! in_array($rest[0] ?? '', [ '.', '-' ], true)) {
                    continue;
                }
                $made = 1 === preg_match(self::MADE_BY_WORDPRESS, $rest);
                foreach ($this->files[ $part ] as $id => $folder) {
                    $home = self::is_in($folder, substr($text, max(0, $start - 6 * strlen($folder) - 40), min($start, 6 * strlen($folder) + 40)));
                    if ($made || $home) {
                        $out[ $id ] = ($made && $home) || ($out[ $id ] ?? false);
                    }
                }
            }
        }

        return $out;
    }

    /** Does the text before the file name end with the folder of the file? */
    private static function is_in(string $folder, string $before): bool
    {
        if ('' === $folder) {
            return true;
        }
        $plain = str_replace('\\', '', rawurldecode((string) preg_replace('~%2F$~i', '/', $before)));

        return str_ends_with(strtolower($plain), strtolower('/' . $folder)) || str_ends_with(self::key($before), self::key('/' . trim((string) wp_json_encode($folder, JSON_UNESCAPED_SLASHES), '"')));
    }

    /**
     * [gallery id="12"] shows what is attached to post 12.
     *
     * @return list<int>
     */
    private function galleries(string $text): array
    {
        if ([] === $this->children || (false === stripos($text, '[gallery') && false === stripos($text, '[playlist'))) {
            return [];
        }
        $out = [];
        foreach ($this->all('~\[(?:gallery|playlist)\s[^\]]{0,500}?\bid=\\\\*["\']?(\d+)~i', $text, false) as $post) {
            array_push($out, ...($this->children[ (int) $post ] ?? []));
        }

        return $out;
    }

    /**
     * @param list<string> $lists
     * @return list<int>
     */
    private function in_lists(array $lists): array
    {
        $out = [];
        foreach ($lists as $list) {
            foreach ($this->all('~(?<![0-9])' . $this->ids . '(?![0-9])~', $list) as $id) {
                $out[ $id ] = $id;
            }
        }

        return array_values($out);
    }

    /**
     * What the one group of an expression caught, each once.
     *
     * @return ($ids is true ? list<int> : list<string>)
     */
    private function all(string $expression, string $text, bool $ids = true): array
    {
        if (false === preg_match_all($expression, $text, $hits)) {
            // The just-in-time compiler has less room for a long match than the interpreter.
            if (false === preg_match_all('~(*NO_JIT)' . substr($expression, 1), $text, $hits)) {
                throw new \RuntimeException('A stored value could not be searched.');
            }
        }
        $out = [];
        foreach (array_unique($hits[1] ?? []) as $caught) {
            if (! $ids) {
                $out[] = $caught;
            } elseif (isset($this->wanted[ (int) $caught ])) {
                $out[] = (int) $caught;
            }
        }

        return $out;
    }

    /**
     * @param array<array-key, mixed>|null $hit
     * @param-out array<array{string, int}> $hit
     */
    private function match(string $expression, string $text, ?array &$hit = null, int $at = 0): int
    {
        $found = preg_match($expression, $text, $hit, PREG_OFFSET_CAPTURE, $at);
        if (false === $found) {
            $found = preg_match('~(*NO_JIT)' . substr($expression, 1), $text, $hit, PREG_OFFSET_CAPTURE, $at);
        }
        if (false === $found) {
            throw new \RuntimeException('A stored value could not be searched.');
        }

        return $found;
    }

    /**
     * The file names in every spelling; fills $files on the way.
     *
     * @return list<string>
     */
    private function names(): array
    {
        $names = [];
        foreach ($this->stems as $id => $stems) {
            foreach ($stems as $stem) {
                $name   = wp_basename($stem);
                $folder = substr($stem, 0, strlen($stem) - strlen($name));
                foreach (self::spellings($name) as $form) {
                    $names[ 'c' . $form ]             = $form;
                    $this->files[ self::key($form) ][ $id ] = $folder;
                }
            }
        }

        return array_values($names);
    }

    private static function key(string $name): string
    {
        return str_replace('\\', '', strtolower($name));
    }

    /**
     * A name as it is, percent-encoded, as HTML and as JSON write it, and
     * each of these with its accents as one sign and as two.
     *
     * @return list<string>
     */
    private static function spellings(string $name): array
    {
        $forms = [ $name ];
        if (1 === preg_match('/[\x80-\xFF]/', $name) && class_exists(\Normalizer::class)) {
            $forms = [ $name, ...array_filter([ \Normalizer::normalize($name, \Normalizer::FORM_C), \Normalizer::normalize($name, \Normalizer::FORM_D) ], 'is_string') ];
        }
        $all = [];
        foreach ($forms as $form) {
            array_push($all, $form, rawurlencode($form), htmlspecialchars($form, ENT_QUOTES), trim((string) wp_json_encode($form, JSON_UNESCAPED_SLASHES), '"'));
        }

        return array_values(array_filter(array_unique($all), static fn (string $form): bool => '' !== $form));
    }
}
