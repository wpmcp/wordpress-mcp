<?php

declare(strict_types=1);

namespace WPMCP\Prompts;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * How much of a prompt's work can be undone, shown on its card.
 * @api pro
 */
enum Undo_Level: string
{
    /**
     * Reads only: there is nothing to undo.
     *
     * @api pro
     */
    case Read_Only = 'read-only';

    /**
     * Every change has an undo point.
     *
     * @api pro
     */
    case Full = 'full';

    /**
     * Some of it stays after an undo; the prompt says which part.
     *
     * @api pro
     */
    case Partial = 'partial';

    /**
     * The change has no undo; the prompt says so.
     *
     * @api pro
     */
    case None = 'none';

    /** @api pro */
    public function label(): string
    {
        return match ($this) {
            self::Read_Only => __('Changes nothing', 'wpmcp'),
            self::Full      => __('Can be undone', 'wpmcp'),
            self::Partial   => __('Partly undoable', 'wpmcp'),
            self::None      => __('Cannot be undone', 'wpmcp'),
        };
    }
}
