<?php

declare(strict_types=1);

namespace WPMCP\Admin\History;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Where one change stands on the Agent History screen. The value is the
 * data-state attribute the filter buttons in history.js match.
 */
enum State: string
{
    /** Restore is offered: not undone yet, and the viewer may undo it. */
    case Restorable = 'restorable';

    /** Already undone (issue #593); never offered again. */
    case Undone = 'undone';

    /** Neither: a type Restore does not cover, or the viewer may not undo it. */
    case Kept = 'kept';
}
