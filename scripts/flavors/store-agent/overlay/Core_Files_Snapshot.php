<?php

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The core files snapshot type, without the core file tools.
 *
 * The store-agent edition never changes WordPress core files, so it
 * never takes this snapshot. The type stays known so a row another WPMCP
 * build left in the shared table is listed correctly, and its restore is
 * refused instead of touching core files.
 */
class Core_Files_Snapshot
{
    public const TYPE = 'core_files';

    /** The empty shape Safe_Mutation persists. Never written by this plugin. */
    public static function capture(string $operation_id): array
    {
        return [
            'object_type' => self::TYPE,
            'object_id'   => $operation_id,
            'data'        => [ 'files' => [] ],
        ];
    }

    /**
     * Refuse to restore core files.
     *
     * @return string[] One warning that says why nothing was restored.
     */
    public static function restore(array $snapshot): array
    {
        unset($snapshot);

        return [ 'WordPress core files were not restored: this plugin does not change core files. Restore them from the WPMCP plugin that changed them.' ];
    }
}
