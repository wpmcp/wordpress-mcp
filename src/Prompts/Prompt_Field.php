<?php

declare(strict_types=1);

namespace WPMCP\Prompts;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * One detail a person fills in. Its token, {{name}}, stands in the prompt
 * text until the browser replaces it.
 * @api pro
 */
final class Prompt_Field
{
    /**
     * Longest value of a one-line field.
     *
     * @api pro
     */
    public const MAX_LENGTH = 300;

    /**
     * Longest value of a multi-line field.
     *
     * @api pro
     */
    public const MAX_LENGTH_MULTILINE = 4000;

    /**
     * @param string $name     Token name: lower case letters and underscores.
     * @param string $example  Shown as a hint under the label.
     * @param string $if_empty What the prompt says when an optional field is
     *                         left empty. Empty for a required field.
     * @api pro
     */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly string $example = '',
        public readonly string $if_empty = '',
        public readonly bool $multiline = false,
    ) {
    }

    /**
     * A field is optional exactly when the prompt has words for its absence.
     *
     * @api pro
     */
    public function required(): bool
    {
        return '' === $this->if_empty;
    }

    /** @api pro */
    public function token(): string
    {
        return '{{' . $this->name . '}}';
    }

    /** @api pro */
    public function max_length(): int
    {
        return $this->multiline ? self::MAX_LENGTH_MULTILINE : self::MAX_LENGTH;
    }
}
