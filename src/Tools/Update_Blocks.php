<?php

namespace WPMCP\Tools;

use WPMCP\Safety\Content_Freshness;
use WPMCP\Safety\Kses_Safety;
use WPMCP\Safety\Safe_Mutation;
use WPMCP\Safety\Save_Filters;

if (! defined('ABSPATH')) {
    exit;
}

class Update_Blocks
{
    public function __construct(private readonly Kses_Safety $kses = new Kses_Safety())
    {
    }

    public function handle(array $args): array
    {
        $id     = (int) ($args['id'] ?? 0);
        $blocks = (string) ($args['blocks'] ?? '');
        $post   = 0 !== $id ? get_post($id) : null;
        if (! $post instanceof \WP_Post) {
            throw new \InvalidArgumentException('Page not found');
        }
        Content_Freshness::assert_unchanged($post, $args);
        // What kses will remove for this user is reported (#1243).
        $sanitized = $this->kses->sanitization($id, $blocks);
        $out = Safe_Mutation::run(
            [
                'object_type' => 'post',
                'object_id'   => $id,
                'session_id'  => (string) ($args['session_id'] ?? 'default'),
                'tool_name'   => 'update-blocks',
                'args'        => $args,
            ],
            function () use ($id, $blocks) {
                Save_Filters::update_post(['ID' => $id, 'post_content' => wp_slash($blocks)]);
                return true;
            },
            function () use ($id, $blocks) {
                // Strengthened verify (issue #56): inspect what was actually
                // STORED, not the input string, so a save filter mangling the
                // write (or a silently failed write) triggers a rollback.
                clean_post_cache($id);
                $stored = (string) get_post($id)->post_content;
                if ('' === trim($stored) && '' !== trim($blocks)) {
                    return false;
                }
                $parsed = parse_blocks($stored);
                foreach ($parsed as $b) {
                    if (null === $b['blockName'] && '' !== trim($b['innerHTML']) && ! str_contains($stored, '<!-- wp:')) {
                        return false;
                    }
                }
                return true;
            }
        );
        return ['operation_id' => $out['operation_id'], 'id' => $id, 'content_hash' => Content_Freshness::hash(get_post($id))] + $sanitized;
    }
}
