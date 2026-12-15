<?php

declare(strict_types=1);

namespace WPMCP\Admin\History;

use WPMCP\MCP\Plan_Context;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * One row of List_Operations::handle()'s operations, read once into typed
 * fields so the History screen never reaches into a loose array.
 */
final class Operation
{
    public function __construct(
        public readonly string $operation_id,
        public readonly string $session_id,
        public readonly string $tool_name,
        public readonly string $object_type,
        public readonly int $object_id,
        public readonly string $object_ref,
        /** Stored UTC time, "Y-m-d H:i:s", or "" when the row has none. */
        public readonly string $created_at,
        public readonly int $user_id,
        public readonly bool $rollback_available,
        /** Stored UTC time the change was undone, or null while it has not been. */
        public readonly ?string $rolled_back_at,
    ) {
    }

    /**
     * Mixed because List_Operations::handle() returns an untyped array; a
     * value that is not a row reads as null.
     */
    public static function from_row(mixed $row): ?self
    {
        if (! is_array($row)) {
            return null;
        }
        $rolled_back_at = self::text($row['rolled_back_at'] ?? null);

        return new self(
            self::text($row['operation_id'] ?? null),
            self::text($row['session_id'] ?? null),
            self::text($row['tool_name'] ?? null),
            self::text($row['object_type'] ?? null),
            self::number($row['object_id'] ?? null),
            self::text($row['object_ref'] ?? null),
            self::text($row['created_at'] ?? null),
            self::number($row['user_id'] ?? null),
            true === ($row['rollback_available'] ?? false),
            '' === $rolled_back_at ? null : $rolled_back_at,
        );
    }

    public function state(): State
    {
        if ($this->rollback_available) {
            return State::Restorable;
        }

        return null === $this->rolled_back_at ? State::Kept : State::Undone;
    }

    /** When the change was made, as a Unix time, or null when unreadable. */
    public function timestamp(): ?int
    {
        if ('' === $this->created_at) {
            return null;
        }
        $ts = strtotime($this->created_at . ' UTC');

        return false === $ts ? null : $ts;
    }

    /** Whether $other changed the same item (type, id and ref). */
    public function same_item(self $other): bool
    {
        return $this->object_type === $other->object_type
            && $this->object_id === $other->object_id
            && $this->object_ref === $other->object_ref;
    }

    /** The run-plan run this change was part of (its session), or '' (wordpress-mcp#1134). */
    public function plan_run(): string
    {
        return Plan_Context::is_run($this->session_id) ? $this->session_id : '';
    }

    /**
     * Edits sharing this key, close together, fold into one entry. Every
     * change of one plan run shares one key, whatever it changed.
     */
    public function group_key(): string
    {
        if ('' !== $this->plan_run()) {
            return $this->session_id;
        }

        return implode('|', [ $this->session_id, $this->tool_name, $this->object_type, (string) $this->object_id ]);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
    }

    private static function number(mixed $value): int
    {
        return is_int($value) || (is_string($value) && is_numeric($value)) ? (int) $value : 0;
    }
}
