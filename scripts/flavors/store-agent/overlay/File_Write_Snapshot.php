<?php

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The file write snapshot type, without the file tools.
 *
 * The store-agent edition has no tool that writes, edits or
 * deletes files, so it never takes a file write snapshot. The type stays
 * known to the safety core so a snapshot row another WPMCP build left in
 * the shared table is listed correctly, and its restore is refused with a
 * plain reason instead of touching the file system.
 */
class File_Write_Snapshot
{
    public const TYPE = 'file_write';

    /** The empty shape Safe_Mutation persists. Never written by this plugin. */
    public static function capture(string $operation_id): array
    {
        return [
            'object_type' => self::TYPE,
            'object_id'   => $operation_id,
            'data'        => ['path' => '', 'existed' => false, 'unchecked' => false],
        ];
    }

    /** Whether the most recent restore() put the file back: never, here. */
    public static function last_restored(): bool
    {
        return false;
    }

    /**
     * Refuse to restore a file write snapshot.
     *
     * @return string[] One warning that says why nothing was restored.
     */
    public static function restore(array $snapshot): array
    {
        $path = (string) (((array) ($snapshot['data'] ?? []))['path'] ?? '');

        return [ sprintf(
            'File %s was not restored: this plugin does not change files. Restore it from the WPMCP plugin that wrote it.',
            '' === $path ? '(unknown)' : $path
        ) ];
    }
}
