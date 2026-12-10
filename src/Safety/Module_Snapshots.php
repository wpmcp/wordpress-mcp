<?php

declare(strict_types=1);

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Snapshot types modules declare with #[Snapshot_Type] on a
 * Snapshot_Restorer (wpmcp-pro#377), wired into the undo path:
 * Snapshot::capture() asks the restorer for a type no core branch knows,
 * Rollback_Service::apply_snapshot() hands the snapshot back to it,
 * named_restore_capabilities() asks the capability the type declares, and
 * restorable_object_types() lists it, so list-operations offers its undo.
 *
 * Only the types of modules that run here count (shipped, tier permitted,
 * Requires met, as Kernel_Boot::snapshot_types() decides). A module type is
 * named "<module>/<name>" (the registry compiler insists), so it can never
 * shadow a core type, and core branches are asked first anyway.
 */
final class Module_Snapshots
{
    /** @return list<string> */
    public static function types(): array
    {
        return array_keys(self::kernel()->snapshot_types());
    }

    /**
     * Whether a type is named as a module type ("<module>/<name>"), active
     * or not: such a snapshot is never handed to a core branch, so one whose
     * module is gone is refused rather than read as a post.
     */
    public static function is_module_type(string $type): bool
    {
        return str_contains($type, '/');
    }

    /** The capability undoing a module type takes, or null for a type no module declares. */
    public static function capability(string $type): ?string
    {
        return self::kernel()->snapshot_types()[ $type ] ?? null;
    }

    /**
     * The snapshot of a module type, in the shape every capture returns.
     *
     * @return array{object_type: string, object_id: mixed, data: array<string, mixed>}
     * @throws Mutation_Failed when no active module declares the type, so nothing is written without its undo point.
     */
    public static function capture(string $type, mixed $object_id): array
    {
        $restorer = self::kernel()->snapshot_restorer($type);
        if (null === $restorer) {
            throw new Mutation_Failed(sprintf('No active module captures %s snapshots, so the write was not made.', esc_html($type)));
        }
        return [
            'object_type' => $type,
            'object_id'   => $object_id,
            'data'        => $restorer->capture([ 'object_type' => $type, 'object_id' => $object_id ]),
        ];
    }

    /**
     * Restore a module type's snapshot through its restorer.
     *
     * @param array<mixed> $snapshot
     * @throws Mutation_Failed when no active module restores the type, or its restorer refuses or fails.
     */
    public static function restore(array $snapshot): void
    {
        $type     = is_string($snapshot['object_type'] ?? null) ? $snapshot['object_type'] : '';
        $restorer = self::kernel()->snapshot_restorer($type);
        if (null === $restorer) {
            throw new Mutation_Failed(sprintf('Rollback refused: nothing on this site restores %s snapshots (the module that wrote it is not active).', esc_html($type)));
        }
        $done = $restorer->restore(array_combine(array_map('strval', array_keys($snapshot)), array_values($snapshot)));
        if ($done instanceof \WP_Error) {
            throw new Mutation_Failed('Rollback refused: ' . esc_html($done->get_error_message()));
        }
        if (true !== $done) {
            throw new Mutation_Failed(sprintf('Rollback failed: the %s restorer did not put the state back.', esc_html($type)));
        }
    }

    private static function kernel(): \WPMCP\Kernel\Kernel_Boot
    {
        return \WPMCP\Plugin::instance()->kernel();
    }
}
