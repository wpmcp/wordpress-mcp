<?php

declare(strict_types=1);

namespace WPMCP\Tools\Context;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Judges the `checks` of get-rendered-html against one fetched page
 * (issue #1886). Each check is pass, fail or inconclusive, with a reason code
 * and, where the whole page was read, a count.
 *
 * Doubt is never a pass. A page that is not a plain 200 HTML answer from the
 * address asked for settles nothing. A page that could only be read in part
 * settles what was seen on it (old text still there, a second H1), never what
 * was not.
 *
 * Results name checks by position and carry no page text and none of the
 * caller's input.
 */
final class Page_Checks
{
    /** Every name a browser takes for UTF-8. */
    private const UTF8 = ['utf-8', 'utf8', 'unicode-1-1-utf-8', 'unicode11utf8', 'unicode20utf8', 'x-unicode20utf8'];

    /** Verdicts that compared no text. */
    private const UNCOMPARED = ['no_h1', 'multiple_h1', 'no_title', 'multiple_titles', 'ambiguous_title', 'empty_title'];

    /**
     * @param list<array{type:string,value:string,href:?string}> $checks
     * @param string $body      The fetched document, already cut to the size cap.
     * @param bool   $moved     The address sent its visitor to another one.
     * @param string $final_url The address the document came from.
     * @return array{status:string,results:list<array<string,int|string>>}
     */
    public static function evaluate(array $checks, string $body, int $status, string $content_type, bool $moved, bool $truncated, string $final_url): array
    {
        $doubt = self::unusable($body, $status, $content_type, $moved);
        $page  = null;
        if (null === $doubt) {
            $page = Page_Check_Document::parse($body);
            if (null === $page) {
                $doubt = 'unparseable';
            } elseif ($page->moves || self::misread($page, $body, $content_type)) {
                // What was read is not what a visitor sees, so not even found text counts.
                $doubt = $page->moves ? 'redirected' : 'unsupported_charset';
                $page  = null;
            } elseif ($truncated) {
                $doubt = 'truncated';
            } elseif (! $page->complete) {
                $doubt = 'unparseable';
            } elseif ('' === $page->text) {
                $doubt = 'no_page_text';
            }
        }

        $results = [];
        foreach ($checks as $index => $check) {
            $verdict = null === $page ? null : self::judge($check, $page, $final_url);
            if (null !== $page && null !== $verdict && ! in_array($verdict['reason'], self::UNCOMPARED, true) && Page_Check_Text::undecided($check['value'], self::compared($check['type'], $page))) {
                $verdict = self::verdict('inconclusive', 'needs_intl', $verdict['count'], false);
            }
            if (null !== $doubt && (null === $verdict || ! $verdict['seen'])) {
                $verdict = ['status' => 'inconclusive', 'reason' => $doubt, 'count' => null];
            }
            /** @var array{status:string,reason:string,count:?int} $verdict */
            $result = ['index' => $index, 'type' => $check['type'], 'status' => $verdict['status'], 'reason' => $verdict['reason']];
            // A count from part of a page would be read as the page's count.
            if (null === $doubt && null !== $verdict['count']) {
                $result['count'] = $verdict['count'];
            }
            $results[] = $result;
        }

        $statuses = array_column($results, 'status');
        $overall  = 'pass';
        if (in_array('fail', $statuses, true)) {
            $overall = 'fail';
        } elseif (in_array('inconclusive', $statuses, true)) {
            $overall = 'inconclusive';
        }
        return ['status' => $overall, 'results' => $results];
    }

    /** Why this answer cannot be judged at all, or null when it can. */
    private static function unusable(string $body, int $status, string $content_type, bool $moved): ?string
    {
        if ($moved) {
            return 'redirected';
        }
        if (200 !== $status) {
            return 'http_status';
        }
        if (1 !== preg_match('#^\s*text/html\s*(?:;|$)#i', $content_type)) {
            return 'not_html';
        }
        if (! in_array(self::header_charset($content_type), ['', ...self::UTF8], true)) {
            return 'unsupported_charset';
        }
        return '' === trim($body) ? 'empty_response' : null;
    }

    /** The header's charset decides; without one a browser follows the document, or guesses. */
    private static function misread(Page_Check_Document $page, string $body, string $content_type): bool
    {
        if ('' !== self::header_charset($content_type) || str_starts_with($body, "\u{FEFF}")) {
            // A byte order mark outranks what the document says about itself.
            return false;
        }
        if (1 === preg_match('/^(?:iso-2022|csiso2022|hz-gb|replacement)/', $page->charset)) {
            // A browser decodes these differently even when every byte is ASCII, or shows nothing at all.
            return true;
        }
        if (1 !== preg_match('/[\x80-\xFF]/', $body)) {
            return false;
        }
        return ! in_array($page->charset, self::UTF8, true);
    }

    /** The text of the page a check of this type compares its value with. */
    private static function compared(string $type, Page_Check_Document $page): string
    {
        return match ($type) {
            'h1_equals'    => implode("\n", $page->h1s),
            'link_equals'  => implode("\n", array_column($page->links, 'text')),
            'title_equals' => implode("\n", $page->titles),
            default        => $page->text,
        };
    }

    private static function header_charset(string $content_type): string
    {
        return 1 === preg_match('#;\s*charset\s*=\s*["\']?([^\s;"\']+)#i', $content_type, $m) ? strtolower($m[1]) : '';
    }

    /**
     * `seen` marks a verdict that rests only on what was found, so it holds
     * even when the rest of the page could not be read.
     *
     * @param array{type:string,value:string,href:?string} $check
     * @return array{status:string,reason:string,count:int,seen:bool}
     */
    private static function judge(array $check, Page_Check_Document $page, string $final_url): array
    {
        if ('h1_equals' === $check['type']) {
            $count = count($page->h1s);
            if (1 !== $count) {
                return self::verdict('fail', 0 === $count ? 'no_h1' : 'multiple_h1', $count, $count > 1);
            }
            return $page->h1s[0] === $check['value']
                ? self::verdict('pass', 'matched', 1, false)
                : self::verdict('fail', 'h1_differs', 1, false);
        }
        if ('link_equals' === $check['type']) {
            return self::judge_link($check['value'], (string) $check['href'], $page, $final_url);
        }
        if ('title_equals' === $check['type']) {
            return self::judge_title($check['value'], $page);
        }

        $count = substr_count($page->text, $check['value']);
        if (0 === $count && (str_contains(strtr($page->text, "\n", ' '), $check['value']) || str_contains(str_replace("\n", '', $page->text), $check['value']))) {
            // Blocks can be laid out side by side, with or without a space, where the words do read as one text.
            return self::verdict('inconclusive', 'text_across_blocks', 0, false);
        }
        $good  = ('text_contains' === $check['type']) === ($count > 0);
        return self::verdict($good ? 'pass' : 'fail', $count > 0 ? 'in_body_text' : 'not_in_body_text', $count, $count > 0);
    }

    /**
     * The browser tab title: the TITLE element of the head. None of these
     * verdicts holds on a page read in part, where a second title or the
     * only one may lie in what was not read.
     *
     * @return array{status:string,reason:string,count:int,seen:bool}
     */
    private static function judge_title(string $value, Page_Check_Document $page): array
    {
        $count = count($page->titles);
        if (count(array_unique($page->titles)) > 1) {
            return self::verdict('inconclusive', 'multiple_titles', $count, false);
        }
        if (0 === $count) {
            // A browser may show a title found elsewhere; whether it does is not ours to guess.
            return $page->stray_titles > 0
                ? self::verdict('inconclusive', 'ambiguous_title', $page->stray_titles, false)
                : self::verdict('fail', 'no_title', 0, false);
        }
        // Several titles with one text (some themes print it twice) leave no doubt about what the tab shows.
        if ('' === $page->titles[0]) {
            return self::verdict('fail', 'empty_title', $count, false);
        }
        return $page->titles[0] === $value
            ? self::verdict('pass', 'matched', $count, false)
            : self::verdict('fail', 'title_differs', $count, false);
    }

    /**
     * @return array{status:string,reason:string,count:int,seen:bool}
     */
    private static function judge_link(string $text, string $href, Page_Check_Document $page, string $final_url): array
    {
        $hrefs = [];
        $cased = 0;
        $based = $page->based;
        foreach ($page->links as $link) {
            if ($link['text'] === $text) {
                $hrefs[] = $link['href'];
                // A link from a srcdoc frame with its own base element.
                $based = $based || true === ($link['based'] ?? false);
            } elseif ($link['href'] !== $href && mb_strtolower($link['text'], 'UTF-8') === mb_strtolower($text, 'UTF-8')) {
                $cased++;
            }
        }
        $count = count($hrefs);
        if (0 === $count) {
            return self::verdict('fail', 'link_not_found', 0, false);
        }
        $same = count(array_keys($hrefs, $href, true));
        if ($same === $count && $cased > 0) {
            // "BUY NOW" going elsewhere is the same button to a visitor.
            return self::verdict('inconclusive', 'ambiguous_links', $count + $cased, false);
        }
        if ($same === $count) {
            if ($based && str_starts_with($href, '/')) {
                return self::verdict('inconclusive', 'base_href', $count, false);
            }
            return self::verdict('pass', 'matched', $count, false);
        }
        if ($same > 0) {
            // Same words, different targets: which one was meant is not ours to guess.
            return self::verdict('inconclusive', 'ambiguous_links', $count, false);
        }
        $wanted = self::absolute($href, $final_url);
        foreach ($hrefs as $found) {
            if (null !== $found && self::absolute($found, $final_url) === $wanted) {
                return self::verdict('inconclusive', 'href_relative_absolute', $count, false);
            }
        }
        return self::verdict('fail', 'href_differs', $count, false);
    }

    /** A root or protocol relative href in full form; anything else unchanged. */
    private static function absolute(string $href, string $final_url): string
    {
        // Scheme and host are the same in any letter case.
        $href      = (string) preg_replace_callback('#^https?://[^/?\#]+#i', static fn(array $m): string => strtolower($m[0]), $href);
        $final_url = (string) preg_replace_callback('#^https?://[^/?\#]+#i', static fn(array $m): string => strtolower($m[0]), $final_url);
        if (! str_starts_with($href, '/') || 1 !== preg_match('#^(https?:)//[^/?\#]+#i', $final_url, $m)) {
            return $href;
        }
        return (str_starts_with($href, '//') ? $m[1] : $m[0]) . $href;
    }

    /**
     * @return array{status:string,reason:string,count:int,seen:bool}
     */
    private static function verdict(string $status, string $reason, int $count, bool $seen): array
    {
        return ['status' => $status, 'reason' => $reason, 'count' => $count, 'seen' => $seen];
    }
}
