<?php

declare(strict_types=1);

namespace WPMCP\Prompts;

if (! defined('ABSPATH')) {
    exit;
}

/** One prompt on the screen. Without a body it is listed but locked. */
final class Prompt
{
    public function __construct(
        public readonly string $id,
        public readonly Prompt_Group $group,
        public readonly string $title,
        public readonly string $summary,
        public readonly ?Prompt_Body $body,
        public readonly bool $sample,
    ) {
    }
}
