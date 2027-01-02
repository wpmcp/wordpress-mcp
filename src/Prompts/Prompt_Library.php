<?php

declare(strict_types=1);

namespace WPMCP\Prompts;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Every prompt: the list (titles and summaries, in every copy), the bodies
 * of the free samples, and the bodies an add-on brings through
 * BODIES_FILTER. A listed prompt nobody brings a body for is locked, so a
 * copy without the add-on never holds its text.
 * @api pro
 */
final class Prompt_Library
{
    /** array<string, Prompt_Body>, prompt id => body. */
    public const BODIES_FILTER = 'wpmcp_prompt_bodies';

    /** @return list<Prompt> In screen order; within a group, samples first. */
    public static function all(): array
    {
        $samples = Sample_Prompts::bodies();
        $added   = self::added_bodies();
        $free    = [];
        $rest    = [];
        foreach (Prompt_List::entries() as $id => [$group, $title, $summary]) {
            $sample = isset($samples[ $id ]);
            $prompt = new Prompt($id, $group, $title, $summary, $samples[ $id ] ?? $added[ $id ] ?? null, $sample);
            if ($sample) {
                $free[] = $prompt;
                continue;
            }
            $rest[] = $prompt;
        }

        return [...$free, ...$rest];
    }

    /** @return array<string, Prompt_Body> */
    private static function added_bodies(): array
    {
        $bodies = apply_filters('wpmcp_prompt_bodies', []);
        $out    = [];
        foreach (is_array($bodies) ? $bodies : [] as $id => $body) {
            if (is_string($id) && $body instanceof Prompt_Body) {
                $out[ $id ] = $body;
            }
        }

        return $out;
    }
}
