<?php

namespace WPMCP\MCP;

use WPMCP\Plugin;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Tool output schemas (issue #387).
 *
 * Every wpmcp tool answers with structuredContent, so every wpmcp tool
 * declares an outputSchema, and the spec makes that a promise: a server
 * MUST answer with structured results that conform to it. Two kinds:
 *
 *  - The object contract, {"type":"object"}, for the long tail. It is the
 *    one shape every result is guaranteed to have on the wire, because
 *    Structured_Result wraps lists and scalars there. It is cheap (about 32
 *    bytes a tool) and never wrong.
 *  - A detailed contract for the tools whose results are fixed records a
 *    client can act on without parsing text: the backup and CLI job tools,
 *    which are also the tools that run as Tasks, and the most used read
 *    tools (read_tools(), wordpress-mcp#1136).
 *
 * The schemas are applied at the wire, on the tools/list the client sees,
 * and deliberately NOT handed to wp_register_ability() as output_schema:
 * core validates an ability's return value against that schema, and the
 * object contract describes the wire shape, not the value a list-returning
 * ability hands back before Structured_Result wraps it. Keeping them here
 * leaves every ability contract, and every internal caller, unchanged.
 *
 * outputSchema is for the client to validate results with; it is not part
 * of what a model reads to choose a tool, which is what the tools/list
 * byte budget guards. It is capped by its own budget in
 * OutputSchemaConformanceTest instead.
 */
final class Output_Schemas
{
    /** The object contract every wire result satisfies. */
    public const OBJECT = [ 'type' => 'object' ];

    private const JOB_STATUS = [
        'type' => 'string',
        'enum' => [ 'queued', 'running', 'completed', 'failed', 'canceled' ],
    ];

    public function register(): void
    {
        add_filter('mcp_adapter_tools_list', [ $this, 'filter_tools_list' ], 20, 3);
    }

    /**
     * The outputSchema for one ability.
     *
     * @return array<string,mixed>
     */
    public static function for_ability(string $ability_name): array
    {
        return self::catalog()[ $ability_name ] ?? self::OBJECT;
    }

    /**
     * Callback for the adapter's mcp_adapter_tools_list filter: adds the
     * outputSchema to every wpmcp tool that has none, and the annotations
     * and requirement note of Tool_Annotations::apply(). Other servers' tools
     * and entries that cannot be read pass through untouched, as in
     * Tool_Exposure, and a DTO that cannot be rebuilt is kept as it was.
     *
     * Adapter 0.6.x passes DTOs with toArray()/fromArray().
     * Adapter 0.7.0 and later passes immutable schema records and, as a
     * third argument, the schema that builds them (issue #501).
     *
     * @param mixed $tools  Tool DTOs, schema records or arrays.
     * @param mixed $server The adapter server (unused).
     * @param mixed $schema The adapter's selected schema (0.7.0 and later).
     * @return mixed
     */
    public function filter_tools_list($tools, $server = null, $schema = null)
    {
        if (! is_array($tools)) {
            return $tools;
        }

        $ours = [];
        foreach (Plugin::instance()->registrar()->all() as $ability) {
            $ours[ Tool_Exposure::tool_name($ability->name) ] = $ability;
        }

        $catalog = self::catalog();
        foreach ($tools as $i => $tool) {
            $tools[ $i ] = self::with_schema($tool, $ours, $catalog, $schema);
        }

        return $tools;
    }

    /**
     * One entry of the list, in whichever form the adapter passes it.
     *
     * @param array<string,Ability>             $ours    Tool name => ability.
     * @param array<string,array<string,mixed>> $catalog catalog(), read once for the whole list.
     * @param mixed                             $schema  The adapter's selected schema, if passed.
     * @return mixed
     */
    private static function with_schema(mixed $tool, array $ours, array $catalog, mixed $schema = null): mixed
    {
        if (is_array($tool)) {
            $name = isset($tool['name']) && is_string($tool['name']) ? $tool['name'] : null;
            return null !== $name && isset($ours[ $name ]) ? self::decorate($tool, $ours[ $name ], $catalog) : $tool;
        }

        if (is_object($tool) && ! method_exists($tool, 'toArray') && $tool instanceof \JsonSerializable) {
            return self::record_with_schema($tool, $ours, $catalog, $schema);
        }

        if (! is_object($tool) || ! method_exists($tool, 'getName') || ! method_exists($tool, 'toArray') || ! method_exists($tool, 'fromArray')) {
            return $tool;
        }

        try {
            $name = $tool->getName();
            if (! is_string($name) || ! isset($ours[ $name ])) {
                return $tool;
            }

            // Round-tripped through JSON: toArray() serializes an empty
            // properties map as stdClass, which fromArray() does not take
            // back, while the array form it was built from is accepted.
            $values = $tool->toArray();
            $data   = json_decode((string) wp_json_encode($values), true);
            if (! is_array($values) || ! is_array($data)) {
                return $tool;
            }
            if (isset($values['_meta'])) {
                // As it is: an empty object inside it must stay one.
                $data['_meta'] = $values['_meta'];
            }
            $decorated = self::decorate($data, $ours[ $name ], $catalog);
            if ($decorated === $data) {
                return $tool;
            }

            return $tool::fromArray($decorated);
        } catch (\Throwable $e) {
            // A foreign or changed DTO must never be able to break tools/list.
            return $tool;
        }
    }

    /**
     * A schema record (adapter 0.7.0 and later) with the outputSchema added,
     * rebuilt through the schema the filter passed so it is validated and
     * projected like every other record. Anything that cannot be read or
     * rebuilt is kept as it was.
     *
     * The record's own values are handed back to the schema as they are:
     * only what is added here is converted. Sending each whole record
     * through JSON text and back changed nothing and took time (issue #1957).
     *
     * @param array<string,Ability>             $ours    Tool name => ability.
     * @param array<string,array<string,mixed>> $catalog catalog(), read once for the whole list.
     * @param mixed                             $schema  The adapter's selected schema.
     * @return mixed
     */
    private static function record_with_schema(\JsonSerializable $tool, array $ours, array $catalog, mixed $schema): mixed
    {
        if (! method_exists($tool, 'getName') || ! is_object($schema) || ! method_exists($schema, 'fromJson')) {
            return $tool;
        }

        try {
            $name = $tool->getName();
            if (! is_string($name) || ! isset($ours[ $name ])) {
                return $tool;
            }

            // A copy with the schemas as objects, so an empty properties map
            // stays {}. Cloned, so a record that hands out its own values
            // is not written to either.
            $data = $tool->jsonSerialize();
            if (! $data instanceof \stdClass) {
                return $tool;
            }
            $data = clone $data;

            // Only the fields Tool_Annotations reads go through the array
            // form. It asks of annotations only whether there are any.
            $flat = [];
            foreach ([ 'description', 'annotations' ] as $key) {
                if (isset($data->$key)) {
                    $flat[ $key ] = $data->$key;
                }
            }
            if (isset($data->_meta)) {
                // Its own members only, so an empty object inside it stays one.
                $meta          = $data->_meta instanceof \JsonSerializable ? $data->_meta->jsonSerialize() : $data->_meta;
                $flat['_meta'] = (array) $meta;
            }
            $decorated = Tool_Annotations::apply($flat, $ours[ $name ]);
            $changed   = $decorated !== $flat;
            foreach ($decorated as $key => $value) {
                // What was not changed stays as the record has it: as an
                // array, an empty _meta would be a list (wpmcp-pro#1191).
                if (! array_key_exists($key, $flat) || $flat[ $key ] !== $value) {
                    $data->$key = is_array($value) ? self::json_value($value) : $value;
                }
            }
            if (! isset($data->outputSchema)) {
                $data->outputSchema = self::json_value($catalog[ $ours[ $name ]->name ] ?? self::OBJECT);
                $changed            = true;
            }
            if (! $changed) {
                return $tool;
            }

            return method_exists($schema, 'fromValue')
                ? $schema->fromValue(get_class($tool), $data)
                : $schema->fromJson(get_class($tool), (string) wp_json_encode($data));
        } catch (\Throwable $e) {
            // A foreign or changed record must never be able to break tools/list.
            return $tool;
        }
    }

    /**
     * An array as the decoded JSON value a schema record is built from, with
     * its maps as objects.
     *
     * @param array<array-key,mixed> $value
     */
    private static function json_value(array $value): mixed
    {
        return json_decode((string) wp_json_encode($value));
    }

    /**
     * One array tool entry with its outputSchema (unless it has one) and
     * the Tool_Annotations additions. An empty _meta is left out: as a PHP
     * array it would reach the client as the list [], where MCP has an object
     * (wpmcp-pro#1191), and adapter 0.6.x takes it in no other form.
     *
     * @param array<array-key,mixed>            $tool
     * @param array<string,array<string,mixed>> $catalog catalog(), read once for the whole list.
     * @return array<array-key,mixed>
     */
    private static function decorate(array $tool, Ability $ability, array $catalog): array
    {
        if (! isset($tool['outputSchema'])) {
            $tool['outputSchema'] = $catalog[ $ability->name ] ?? self::OBJECT;
        }

        $tool = Tool_Annotations::apply($tool, $ability);
        if ([] === ($tool['_meta'] ?? null)) {
            unset($tool['_meta']);
        }

        return $tool;
    }

    /**
     * Every detailed contract, by ability name; a tool that is not in it has
     * the OBJECT contract. Each call builds all of them, so code that walks
     * the whole tool list reads this once instead of calling for_ability()
     * for each tool (issue #1957).
     *
     * @return array<string,array<string,mixed>>
     */
    public static function catalog(): array
    {
        $handle = [
            'type'       => 'object',
            'properties' => [
                'job_id' => [ 'type' => 'integer' ],
                'status' => self::JOB_STATUS,
            ],
            'required'   => [ 'job_id', 'status' ],
        ];

        $backup_job = [
            'type'       => 'object',
            'properties' => [
                'id'         => [ 'type' => 'integer' ],
                'type'       => [ 'type' => 'string' ],
                'scope'      => [ 'type' => 'string' ],
                'status'     => self::JOB_STATUS,
                'created_at' => [ 'type' => 'integer' ],
                'updated_at' => [ 'type' => 'integer' ],
            ],
            'required'   => [ 'id', 'status', 'created_at', 'updated_at' ],
        ];

        $cli_job = [
            'type'       => 'object',
            'properties' => [
                'id'         => [ 'type' => 'integer' ],
                'command'    => [ 'type' => 'string' ],
                'timeout'    => [ 'type' => 'integer' ],
                'status'     => self::JOB_STATUS,
                'created_at' => [ 'type' => 'integer' ],
                'updated_at' => [ 'type' => 'integer' ],
            ],
            'required'   => [ 'id', 'status', 'created_at', 'updated_at' ],
        ];

        // trigger-backup with every answers with the schedule instead of a
        // job handle (issue #455), so neither half is required there.
        $triggered                          = $handle;
        $triggered['properties']['schedule'] = [ 'type' => 'object' ];
        unset($triggered['required']);

        $backup_jobs                            = self::listing($backup_job);
        $backup_jobs['properties']['schedules'] = [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ];
        // Multisite only (issue #541).
        $backup_jobs['properties']['disabled_schedules'] = [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ];

        $dispatched                          = $handle;
        $dispatched['properties']['command'] = [ 'type' => 'string' ];
        $dispatched['properties']['timeout'] = [ 'type' => 'integer' ];

        return self::read_tools() + [
            'wpmcp/trigger-backup'    => $triggered,
            'wpmcp/cancel-backup-job' => $handle,
            'wpmcp/get-backup-status' => $backup_job,
            'wpmcp/list-backup-jobs'  => $backup_jobs,
            'wpmcp/dispatch-cli-job'  => $dispatched,
            'wpmcp/cancel-cli-job'    => $handle,
            'wpmcp/get-cli-job'       => $cli_job,
            'wpmcp/list-cli-jobs'     => self::listing($cli_job),
        ];
    }

    /**
     * Detailed contracts for the most used read tools (wordpress-mcp#1136,
     * ranked in #1714), batches 1 to 4 (#1715 to #1718). Kept compact: the
     * fields a client acts on, with only the fields every result has marked
     * required, so the schema never promises more than the tool returns.
     *
     * @return array<string,array<string,mixed>>
     */
    private static function read_tools(): array
    {
        $s    = [ 'type' => 'string' ];
        $i    = [ 'type' => 'integer' ];
        $b    = [ 'type' => 'boolean' ];
        $verdict = [ 'type' => 'string', 'enum' => [ 'pass', 'fail', 'inconclusive' ] ];
        $o    = [ 'type' => 'object' ];
        $list = static fn (array $item): array => [ 'type' => 'array', 'items' => $item ];

        $post = self::record([ 'post_id' => $i, 'post_type' => $s, 'title' => $s, 'status' => $s, 'permalink' => $s ], [ 'post_id', 'title', 'status' ]);
        $skill_fields = [ 'slug' => $s, 'name' => $s, 'description' => $s, 'tier' => $s, 'tags' => $list($s), 'available' => $b ];
        $skill        = self::record($skill_fields, [ 'slug', 'name' ]);
        $hit  = self::record([ 'object_type' => $s, 'object_id' => $i, 'title' => $s, 'score' => [ 'type' => 'number' ], 'snippet' => $s ], [ 'object_type', 'object_id' ]);

        return [
            'wpmcp/list-posts'         => self::record([ 'posts' => $list($post), 'total' => $i, 'pages' => $i, 'page' => $i ], [ 'posts', 'total', 'pages', 'page' ]),
            // ChatGPT's search and fetch (wpmcp-pro#240), as OpenAI's MCP docs give them.
            'wpmcp/search'             => self::record([ 'results' => $list(self::record([ 'id' => $s, 'title' => $s, 'url' => $s ], [ 'id', 'title', 'url' ])) ], [ 'results' ]),
            'wpmcp/fetch'              => self::record([ 'id' => $s, 'title' => $s, 'text' => $s, 'url' => $s, 'metadata' => $o ], [ 'id', 'title', 'text', 'url' ]),
            'wpmcp/search-content'     => self::record([ 'query' => $s, 'results' => $list($hit), 'count' => $i, 'total' => $i, 'truncated' => $b ], [ 'query', 'results', 'count', 'total' ]),
            'wpmcp/query'              => self::record([ 'rows' => $list($o), 'row_count' => $i, 'truncated' => $b ], [ 'rows', 'row_count', 'truncated' ]),
            'wpmcp/list-plugins'       => self::record([ 'plugins' => $list(self::record([ 'file' => $s, 'name' => $s, 'version' => $s, 'active' => $b, 'update_available' => $b ], [ 'file', 'name', 'active' ])) ], [ 'plugins' ]),
            'wpmcp/get-site-context'   => self::record([ 'site' => $o, 'wordpress_version' => $s, 'php_version' => $s, 'theme' => $o, 'plugins' => $o, 'post_types' => $list($o), 'is_multisite' => $b, 'wpmcp' => $o ], [ 'site', 'wordpress_version', 'theme', 'plugins', 'wpmcp' ]),
            'wpmcp/get-elementor-data' => self::record([ 'post_id' => $i, 'elements' => $list($o), 'total_elements' => $i, 'returned_elements' => $i, 'truncated' => $b, 'data_hash' => $s ], [ 'post_id', 'elements', 'data_hash' ]),
            'wpmcp/list-operations'    => self::record([ 'operations' => $list($o), 'total_count' => $i ], [ 'operations', 'total_count' ]),
            'wpmcp/scan-security'      => self::record([ 'summary' => self::record([ 'score' => $i, 'grade' => $s, 'counts' => $o ], [ 'score', 'grade' ]), 'sections' => $o, 'scan_meta' => $o ], [ 'summary', 'sections', 'scan_meta' ]),
            'wpmcp/get-rendered-html'  => self::record([ 'final_url' => $s, 'status_code' => $i, 'mode' => [ 'type' => 'string', 'enum' => [ 'html', 'stripped', 'text' ] ], 'total_bytes' => $i, 'chunk_count' => $i, 'offset' => $i, 'content_hash' => $s, 'content' => $s, 'checks' => self::record([ 'status' => $verdict, 'results' => $list(self::record([ 'index' => $i, 'type' => $s, 'status' => $verdict, 'reason' => $s, 'count' => $i ], [ 'index', 'type', 'status', 'reason' ])) ], [ 'status', 'results' ]) ], [ 'final_url', 'status_code' ]),
            'wpmcp/get-seo-meta'       => self::record([ 'post_id' => $i, 'title' => $s, 'description' => $s, 'focus_keyword' => $s, 'canonical' => $s, 'noindex' => $b ], [ 'post_id' ]),
            // Batch 2 (#1716).
            'wpmcp/get-connection-info'   => self::record([ 'endpoint' => $s, 'application_passwords_available' => $b, 'auth' => $o, 'clients' => $o ], [ 'endpoint', 'auth', 'clients' ]),
            'wpmcp/list-tool-catalog'     => self::record([ 'domains' => $o, 'summary' => $o, 'total' => $i ], [ 'domains', 'total' ]),
            'wpmcp/list-skills'           => self::record([ 'skills' => $list($skill), 'count' => $i ], [ 'skills', 'count' ]),
            'wpmcp/get-skill'             => self::record($skill_fields + [ 'body' => $s ], [ 'slug', 'name', 'body' ]),
            'wpmcp/parse-blocks'          => self::record([ 'blocks' => $list(self::record([ 'innerHTML' => $s, 'innerBlocks' => $list($o) ], [ 'innerHTML' ])), 'content_hash' => $s ], [ 'blocks', 'content_hash' ]),
            'wpmcp/analyze-performance'   => self::record([ 'target' => $o, 'summary' => self::record([ 'score' => $i, 'grade' => $s, 'counts' => $o ], [ 'score', 'grade' ]), 'sections' => $o ], [ 'target', 'summary', 'sections' ]),
            'wpmcp/memory-recall'         => self::record([ 'guidance' => $list($o), 'sessions' => $list($o), 'enforced' => $list($o), 'pending_count' => $i ], [ 'guidance', 'sessions', 'enforced', 'pending_count' ]),
            'wpmcp/detect-builder'        => self::record([ 'post_id' => $i, 'builder' => $s ], [ 'post_id', 'builder' ]),
            'wpmcp/list-languages'        => self::record([ 'languages' => $list($o) ], [ 'languages' ]),
            'wpmcp/get-post-translations' => self::record([ 'post_id' => $i, 'translations' => $o ], [ 'post_id', 'translations' ]),
            // Batch 3 (#1717).
            'wpmcp/get-preview-link' => self::record([ 'post_id' => $i, 'status' => $s, 'preview_url' => $s ], [ 'post_id', 'status', 'preview_url' ]),
            'wpmcp/get-user'         => self::record([ 'id' => $i, 'username' => $s, 'display_name' => $s, 'email' => $s, 'roles' => $list($s), 'is_admin' => $b ], [ 'id', 'username', 'roles' ]),
            'wpmcp/get-cache-status' => self::record([ 'object_cache' => $o, 'opcache' => $o, 'page_cache' => $o ], [ 'object_cache', 'opcache', 'page_cache' ]),
            'wpmcp/get-product'      => self::record([ 'id' => $i, 'name' => $s, 'sku' => $s, 'type' => $s, 'status' => $s, 'price' => $s, 'permalink' => $s ], [ 'id', 'name', 'type', 'status' ]),
            'wpmcp/list-patterns'    => self::record([ 'patterns' => $list(self::record([ 'name' => $s, 'title' => $s, 'categories' => $list($s) ], [ 'name' ])) ], [ 'patterns' ]),
            'wpmcp/get-post'         => self::record([ 'post_id' => $i, 'post_type' => $s, 'title' => $s, 'status' => $s, 'content' => $s, 'content_hash' => $s, 'permalink' => $s ], [ 'post_id', 'post_type', 'title', 'status', 'content' ]),
            'wpmcp/list-tables'      => self::record([ 'tables' => $list(self::record([ 'table' => $s, 'rows' => $i, 'size_bytes' => $i ], [ 'table' ])) ], [ 'tables' ]),
            'wpmcp/describe-table'   => self::record([ 'table' => $s, 'columns' => $list($o) ], [ 'table', 'columns' ]),
            'wpmcp/get-option'       => self::record([ 'name' => $s ], [ 'name', 'value' ]),
            'wpmcp/get-debug-log'    => self::record([ 'path' => $s, 'exists' => $b, 'content' => $s ], []),
            // Batch 4 (#1718).
            'wpmcp/get-site-health'           => self::record([ 'cached' => $b, 'summary' => self::record([ 'good' => $i, 'recommended' => $i, 'critical' => $i ], [ 'good', 'recommended', 'critical' ]), 'results' => $list($o) ], []),
            'wpmcp/get-governance-settings'   => self::record([ 'site_wide' => $s, 'auto_enable_new_tools' => $b ], [ 'ability', 'domain', 'operation', 'site_wide', 'auto_enable_new_tools' ]),
            'wpmcp/list-governance-audit-log' => self::record([ 'entries' => $list($o) ], [ 'entries' ]),
            'wpmcp/get-page'                  => self::record([ 'id' => $i, 'title' => $s, 'content' => $s, 'content_hash' => $s, 'is_elementor' => $b ], [ 'id', 'title', 'content', 'is_elementor' ]),
            'wpmcp/list-revisions'            => self::record([ 'revisions' => $list(self::record([ 'revision_id' => $i, 'author_id' => $i, 'date' => $s, 'excerpt' => $s ], [ 'revision_id', 'date' ])) ], [ 'revisions' ]),
            'wpmcp/list-users'                => self::record([ 'users' => $list(self::record([ 'id' => $i, 'username' => $s, 'roles' => $list($s) ], [ 'id', 'username', 'roles' ])), 'total' => $i, 'page' => $i ], [ 'users', 'total', 'page' ]),
            'wpmcp/list-products'             => self::record([ 'products' => $list(self::record([ 'id' => $i, 'name' => $s, 'sku' => $s, 'type' => $s, 'status' => $s, 'price' => $s ], [ 'id', 'name', 'type', 'status' ])), 'total' => $i, 'page' => $i ], [ 'products', 'total', 'page' ]),
            'wpmcp/list-orders'               => self::record([ 'orders' => $list(self::record([ 'id' => $i, 'number' => $s, 'status' => $s, 'currency' => $s ], [ 'id', 'status' ])), 'total' => $i, 'page' => $i ], [ 'orders', 'total', 'page' ]),
            'wpmcp/get-widget-schema'         => self::record([ 'widget_name' => $s, 'curated' => $b ], [ 'widget_name', 'curated' ]),
            'wpmcp/find-element'              => self::record([ 'post_id' => $i, 'matches' => $list(self::record([ 'element_id' => $s, 'el_type' => $s ], [ 'element_id', 'el_type' ])), 'match_count' => $i, 'data_hash' => $s ], [ 'post_id', 'matches', 'match_count', 'data_hash' ]),
        ];
    }

    /**
     * @param array<string,array<string,mixed>> $properties
     * @param list<string>                      $required
     * @return array<string,mixed>
     */
    private static function record(array $properties, array $required): array
    {
        return [ 'type' => 'object', 'properties' => $properties, 'required' => $required ];
    }

    /**
     * A list tool's shape: {jobs: [record, ...]}, newest first.
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    private static function listing(array $item): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'jobs' => [ 'type' => 'array', 'items' => $item ],
            ],
            'required'   => [ 'jobs' ],
        ];
    }
}
