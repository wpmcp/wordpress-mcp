<?php

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The user creation ledger type, without the user tools.
 *
 * The store-agent edition has no tool that creates or changes
 * users, so it never records a user creation. The type stays known so a row
 * another WPMCP build left in the shared table is listed correctly, and its
 * undo (which would delete a user) is refused.
 */
class User_Creation_Snapshot
{
    public const OBJECT_TYPE = 'user_create';

    /** Why the undo of a recorded user creation does not run here. */
    public static function refusal(array $snapshot): ?string
    {
        if (self::OBJECT_TYPE !== ($snapshot['object_type'] ?? null)) {
            return null;
        }

        return 'This plugin does not create or delete users, so the undo of a user creation is left to the WPMCP plugin that created the user.';
    }

    /** Never deletes a user here; returns the same reason as refusal(). */
    public static function undo_creation(array $snapshot): ?string
    {
        return self::refusal($snapshot);
    }
}
