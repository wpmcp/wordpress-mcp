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
    /**
     * @param list<array{type:string,value:string,href:?string}> $checks
     * @param string $body      The fetched document, already cut to the size cap.
     * @param string $final_url The address the document came from.
     * @return array{status:string,results:list<array<string,int|string>>}
     */
    public static function evaluate(array $checks, string $body, int $status, string $content_type, int $redirects, bool $truncated, string $final_url): array
    {
        $doubt = self::unusable($body, $status, $content_type, $redirects);
        $page  = null;
        if (null === $doubt) {
            $page = Page_Check_Document::parse($body);
            if (null === $page) {
                $doubt = 'unparseable';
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
    private static function unusable(string $body, int $status, string $content_type, int $redirects): ?string
    {
        if ($redirects > 0) {
            return 'redirected';
        }
        if (200 !== $status) {
            return 'http_status';
        }
        if (1 !== preg_match('#^\s*text/html\s*(?:;|$)#i', $content_type)) {
            return 'not_html';
        }
        if (1 === preg_match('#;\s*charset\s*=\s*["\']?([^\s;"\']+)#i', $content_type, $m) && ! in_array(strtolower($m[1]), ['utf-8', 'utf8'], true)) {
            return 'unsupported_charset';
        }
        return '' === trim($body) ? 'empty_response' : null;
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

        $count = substr_count($page->text, $check['value']);
        $good  = ('text_contains' === $check['type']) === ($count > 0);
        return self::verdict($good ? 'pass' : 'fail', $count > 0 ? 'text_found' : 'text_not_found', $count, $count > 0);
    }

    /**
     * @return array{status:string,reason:string,count:int,seen:bool}
     */
    private static function judge_link(string $text, string $href, Page_Check_Document $page, string $final_url): array
    {
        $hrefs = [];
        foreach ($page->links as $link) {
            if ($link['text'] === $text) {
                $hrefs[] = $link['href'];
            }
        }
        $count = count($hrefs);
        if (0 === $count) {
            return self::verdict('fail', 'link_not_found', 0, false);
        }
        $same = count(array_keys($hrefs, $href, true));
        if ($same === $count) {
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

    /** A root-relative href with the page's scheme, host and port in front; anything else unchanged. */
    private static function absolute(string $href, string $final_url): string
    {
        if (! str_starts_with($href, '/') || str_starts_with($href, '//') || 1 !== preg_match('#^https?://[^/?\#]+#i', $final_url, $m)) {
            return $href;
        }
        return $m[0] . $href;
    }

    /**
     * @return array{status:string,reason:string,count:int,seen:bool}
     */
    private static function verdict(string $status, string $reason, int $count, bool $seen): array
    {
        return ['status' => $status, 'reason' => $reason, 'count' => $count, 'seen' => $seen];
    }
}
