<?php

declare(strict_types=1);

namespace WPMCP\Modules\Crocoblock\Ops;

use WPMCP\Api\V1\Attribute\Operations;
use WPMCP\Api\V1\Contract\Operation_Provider;
use WPMCP\Modules\Crocoblock\Value\Value_Target;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Typed JetEngine field values on the theme pair (wpmcp-pro#329, phase
 * 1b): posts, terms, users and options pages, where jetengine-get-fields
 * and jetengine-update-fields (still there) cover posts only, as raw meta.
 *
 * Reads (free): jetengine-list-options-pages, jetengine-get-values. The
 * write (pro): jetengine-update-values checks every value against its
 * field's type first (a number within its range, true or false, a date,
 * option keys the field offers, posts and attachments that exist, repeater
 * rows of known columns) and stores it in the form JetEngine's own editor
 * stores, after the same sanitizer. It is snapshotted first (the post, term
 * or user, or the options page's option rows), read back after and rolled
 * back if JetEngine did not keep it, and undone by rollback-operation.
 *
 * It shares the JetEngine field value opt-in with jetengine-update-fields
 * (wpmcp_enable_jetengine_write, declared by JetEngine_Pack), so one switch
 * covers JetEngine values however they are written. Posts, terms and users
 * are checked by the object guard (edit_post, edit_term, edit_user; reading
 * another user's values needs edit_user too); options pages by the page's
 * own capability.
 */
#[Operations(
    dispatcher: 'theme',
    host: 'JetEngine',
    summary: 'JetEngine field values on posts, terms, users and options pages',
)]
final class JetEngine_Values_Ops implements Operation_Provider
{
    public const ENABLE_FILTER = 'wpmcp_enable_jetengine_write';

    public function __construct(private readonly Value_Service $values)
    {
    }

    /** @return array<string, array<string, mixed>> op name => definition. */
    public static function operations(): array
    {
        $where   = [
            'object_type' => [ 'type' => 'string', 'enum' => Value_Target::TYPES ],
            'post_id'     => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'For object_type post' ],
            'term_id'     => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'For object_type term' ],
            'user_id'     => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'For object_type user' ],
            'page'        => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 191, 'description' => 'For object_type options_page: the page slug (jetengine-list-options-pages)' ],
        ];
        $objects = [
            'post_id' => 'post',
            'term_id' => 'term',
            'user_id' => [ 'type' => 'user', 'access' => 'write' ],
        ];

        return [
            'jetengine-list-options-pages' => [
                'mode'         => 'read',
                'capability'   => 'edit_posts',
                'description'  => 'List the JetEngine options pages you can edit: slug, title, storage (one option or one per field) and field count',
                'input_schema' => [ 'type' => 'object', 'properties' => [] ],
                'requires'     => 'requires',
                'handler'      => 'pages',
            ],
            'jetengine-get-values' => [
                'mode'         => 'read',
                'capability'   => 'edit_posts',
                'objects'      => $objects,
                'description'  => 'Read JetEngine field values, typed (numbers, true/false, dates, lists of option keys, post and attachment ids, repeater rows), for a post, term, user or options page. All of its fields (up to 50) or the given keys; describe:true adds each field\'s type, accepted input and options',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => $where + [
                        'keys'     => [ 'type' => 'array', 'items' => [ 'type' => 'string', 'minLength' => 1 ], 'maxItems' => Value_Service::MAX_FIELDS ],
                        'describe' => [ 'type' => 'boolean' ],
                    ],
                    'required'   => [ 'object_type' ],
                ],
                'requires'     => 'requires',
                'validate'     => 'read_refusal',
                'handler'      => 'read',
            ],
            'jetengine-update-values' => [
                'mode'               => 'write',
                'tier'               => 'pro',
                'capability'         => 'edit_posts',
                'objects'            => $objects,
                'description'        => 'Set JetEngine field values on a post, term, user or options page (fields: name => value, up to 50). Each value is checked against its field first: text, a number within its range, true/false for a switcher, a date or time, option keys the field offers (a list for checkboxes and multi-selects), existing post ids, attachment ids for media and gallery, and a list of rows for a repeater (whole list replaced). null clears a field. Stored as JetEngine\'s editor stores it, after its sanitizer. Snapshotted; undo: rollback-operation. Disabled by default (wpmcp_enable_jetengine_write filter)',
                'enabled_by_default' => (bool) apply_filters('wpmcp_enable_jetengine_write', false),
                'opt_in_filter'      => self::ENABLE_FILTER,
                'input_schema'       => [
                    'type'       => 'object',
                    'properties' => $where + [ 'fields' => [ 'type' => 'object', 'minProperties' => 1, 'maxProperties' => Value_Service::MAX_FIELDS ] ],
                    'required'   => [ 'object_type', 'fields' ],
                ],
                'requires'           => 'requires',
                'validate'           => 'write_refusal',
                'snapshot'           => 'target',
                'handler'            => 'write',
                'verify'             => 'holds',
            ],
        ];
    }

    /** @return true|array{code: string, message: string, data: array<string, mixed>} */
    public function requires(): bool|array
    {
        return $this->values->present() ? true : [
            'code'    => 'jetengine_inactive',
            'message' => 'JetEngine is not active on this site.',
            'data'    => [ 'plugin' => 'jet-engine/jet-engine.php' ],
        ];
    }

    /** @return array{pages: list<array{slug: string, title: string, storage: string, fields: int}>} */
    public function pages(): array
    {
        return [ 'pages' => $this->values->pages() ];
    }

    /**
     * @param array<mixed> $args
     * @return array{code: string, message: string, data: array<string, mixed>}|null
     */
    public function read_refusal(array $args): ?array
    {
        return $this->values->read_refusal($args);
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    public function read(array $args): array
    {
        return $this->values->read($args);
    }

    /**
     * @param array<mixed> $args
     * @return array{code: string, message: string, data: array<string, mixed>}|null
     */
    public function write_refusal(array $args): ?array
    {
        return $this->values->write_refusal($args);
    }

    /**
     * @param array<mixed> $args
     * @return array{object_type: string, object_id: int|string}
     */
    public function target(array $args): array
    {
        return $this->values->snapshot_target($args);
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    public function write(array $args): array
    {
        return $this->values->write($args);
    }

    /** @param array<mixed> $args */
    public function holds(array $args): bool
    {
        return $this->values->holds($args);
    }
}
