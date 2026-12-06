<?php

declare(strict_types=1);

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * An undo refused before anything was restored because an object it would
 * restore changed since the operation (wpmcp-pro#225, Rollback_Conflicts).
 * Carries the rollback_conflict WP_Error with the conflicting objects.
 */
final class Rollback_Conflict extends Post_Write_Refused
{
}
