<?php

declare(strict_types=1);

namespace WPMCP\Tools\Migration;

use WPMCP\MCP\Confirmation_Required;
use WPMCP\Safety\Kses_Safety;
use WPMCP\Safety\Mutation_Failed;
use WPMCP\Safety\Recovery_Conflict;
use WPMCP\Safety\Safe_Mutation;
use WPMCP\Safety\Snapshot_Store;
use WPMCP\Tools\Elementor\Elementor_Page_Data;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The Elementor pass of find-replace-content, builders:["elementor"]
 * (wpmcp-pro#982, #984).
 *
 * preview() reports every match by page, element and setting, and a hash per
 * page. apply() takes those hashes back and changes only the pages whose
 * stored layout and replacement are still what the preview saw, so an edit
 * made in between is never overwritten. Each page is one undo point and the
 * whole pass one session; at most MAX_PAGES change per call.
 *
 * Pages are read one at a time and never kept, so a large site costs the
 * memory of its largest page.
 */
final class Elementor_Find_Replace
{
    /** Pages one call may change. */
    public const MAX_PAGES = 20;

    /** Skipped places listed in one answer; the rest are only counted. */
    private const MAX_SKIPPED = 200;

    private readonly Elementor_Text_Replacer $replacer;

    /**
     * @param \Closure(string, bool=): array{string, int, string, int} $replace As Elementor_Text_Replacer takes it.
     * @param array<string, mixed>                          $replacement What makes two calls the same replacement.
     */
    public function __construct(\Closure $replace, private readonly array $replacement, private readonly Kses_Safety $kses)
    {
        $this->replacer = new Elementor_Text_Replacer($replace);
    }

    /** @return array<string, mixed> */
    public function preview(Elementor_Page_Scope $scope, int $max_matches, float $seconds): array
    {
        $deadline = microtime(true) + $seconds;
        $matches  = [];
        $hashes   = [];
        $skipped  = [];
        $unlisted = 0;
        $total    = 0;
        $scanned  = 0;
        $reason   = null;

        foreach (array_diff($scope->ids(), $scope->done($this->args_hash())) as $post_id) {
            if (0 < $scanned && microtime(true) >= $deadline) {
                $reason = 'time';
                break;
            }
            ++$scanned;
            $corrupt = Elementor_Page_Data::corruption($post_id);
            if (null !== $corrupt) {
                $skipped[] = [ 'post_id' => $post_id, 'reason' => $corrupt->get_error_message() ];
                continue;
            }
            $hash   = $this->hash($post_id);
            $result = $this->replacer->run(Elementor_Page_Data::get($post_id));
            wp_cache_delete($post_id, 'post_meta');

            $unlisted += $result['skipped_total'];
            foreach ($result['skipped'] as $place) {
                if (count($skipped) < self::MAX_SKIPPED) {
                    $skipped[] = [ 'post_id' => $post_id ] + $place;
                    --$unlisted;
                }
            }
            if ([] === $result['matches']) {
                continue;
            }
            $count              = array_sum(array_column($result['matches'], 'count'));
            $total             += $count;
            $hashes[ $post_id ] = $hash;
            $matches[]          = [
                'post_id'   => $post_id,
                'post_type' => (string) get_post_type($post_id),
                'title'     => get_post_field('post_title', $post_id, 'raw'),
                'count'     => $count,
                'settings'  => $result['matches'],
            ];
            if ($total > $max_matches) {
                $reason = 'max_matches';
                break;
            }
        }

        return [
            'posts_scanned'    => $scanned,
            'posts_matched'    => count($matches),
            'total_matches'    => $total,
            'truncated'        => null !== $reason,
            'truncated_reason' => $reason,
            'matches'          => $matches,
            'skipped'          => $skipped,
            'skipped_unlisted' => $unlisted,
            'hashes'           => (object) $hashes,
            'note'             => sprintf('Nothing was changed. To apply, repeat the call with dry_run:false and these hashes; a page edited since is skipped, and %d pages change per call. Only the visible text of Elementor pages is covered: links, images and tags inside rich text change only when the search is itself an address or names a tag.', self::MAX_PAGES),
        ];
    }

    /**
     * @param array<int, string> $hashes Page id => hash, from preview().
     * @return array<string, mixed>
     */
    public function apply(Elementor_Page_Scope $scope, array $hashes, bool $confirm, float $seconds): array
    {
        $given = array_keys($hashes);
        $done  = array_intersect($given, $scope->done($this->args_hash()));
        $todo  = array_values(array_diff($scope->ids($given), $done));
        $count = min(count($todo), self::MAX_PAGES);
        if ($count > Find_Replace_Content::CONFIRM_THRESHOLD && ! $confirm) {
            throw new Confirmation_Required(sprintf(
                'This call would change up to %d Elementor pages; changing more than %d requires confirm:true. Review the dry run first.',
                absint($count),
                absint(Find_Replace_Content::CONFIRM_THRESHOLD)
            ));
        }

        $session  = $scope->session ?? wp_generate_uuid4();
        $deadline = microtime(true) + $seconds;
        $out      = [ 'applied' => [], 'failed' => [], 'skipped' => [], 'remaining' => [] ];
        foreach ($done as $post_id) {
            $out['skipped'][] = [ 'post_id' => $post_id, 'reason' => 'Already changed by this replacement in this session.' ];
        }
        foreach (array_diff($given, $todo, $done) as $post_id) {
            $out['skipped'][] = [ 'post_id' => $post_id, 'reason' => 'Not an Elementor page in the scope of this call.' ];
        }

        // Held so no write of the pass prunes an earlier one.
        Snapshot_Store::hold_pruning(function () use ($todo, $hashes, $session, $deadline, &$out): void {
            foreach ($todo as $i => $post_id) {
                $tried = count($out['applied']) + count($out['failed']);
                if ($tried >= self::MAX_PAGES || (0 < $tried && microtime(true) >= $deadline)) {
                    $out['remaining'] = array_slice($todo, $i);
                    break;
                }
                [$list, $entry]  = $this->apply_page($post_id, $hashes[ $post_id ], $session);
                $out[ $list ][] = [ 'post_id' => $post_id ] + $entry;
            }
        });

        $note = 'wpmcp/rollback-session with this session_id restores every changed page'
            . (null === $scope->session ? '.' : ', with the other writes recorded under it.');
        if ([] !== $out['remaining']) {
            $note = sprintf('%d pages are left. Repeat the call with session_id %s and the same hashes to continue; ', count($out['remaining']), $session) . $note;
        }

        return $out + [
            'session_id'  => $session,
            'complete'    => [] === $out['remaining'],
            'recoverable' => true,
            'note'        => $note,
        ];
    }

    /**
     * Change one page under its own snapshot.
     *
     * @return array{'applied'|'failed'|'skipped', array<string, mixed>} The list it belongs in, and its entry.
     */
    private function apply_page(int $post_id, string $hash, string $session): array
    {
        $stale = $this->stale($post_id, $hash);
        if (null !== $stale) {
            return [ 'skipped', [ 'reason' => $stale->get_error_message() ] ];
        }
        $corrupt = Elementor_Page_Data::corruption($post_id);
        if (null !== $corrupt) {
            return [ 'failed', [ 'reason' => $corrupt->get_error_message() ] ];
        }
        $before = Elementor_Page_Data::get($post_id);
        $result = $this->replacer->run($before);
        if ([] === $result['matches']) {
            return [ 'skipped', [ 'reason' => 'Nothing matches in the visible text of this page.' ] ];
        }
        if (! current_user_can('edit_post', $post_id)) {
            return [ 'failed', [ 'reason' => 'You are not allowed to edit this page.' ] ];
        }
        $planned = wp_json_encode($result['elements']);
        if (false === $planned) {
            return [ 'failed', [ 'reason' => 'The changed layout cannot be stored as JSON.' ] ];
        }
        $refusal = $this->kses->values_refusal($before, $result['elements'], 'Elementor page');
        if (null !== $refusal) {
            return [ 'failed', [ 'reason' => $refusal->get_error_message() ] ];
        }

        $operation_id = wp_generate_uuid4();
        try {
            Safe_Mutation::run(
                [
                    'object_type'  => 'post',
                    'object_id'    => $post_id,
                    'session_id'   => $session,
                    'tool_name'    => 'find-replace-content',
                    'args'         => $this->replacement,
                    'operation_id' => $operation_id,
                    // Asked again under the page's write lock, before the snapshot.
                    'precondition' => fn (): ?\WP_Error => $this->stale($post_id, $hash),
                ],
                static function () use ($post_id, $result): bool {
                    Elementor_Page_Data::save($post_id, $result['elements']);
                    return true;
                },
                static function () use ($post_id, $planned): bool {
                    wp_cache_delete($post_id, 'post_meta');
                    return wp_json_encode(Elementor_Page_Data::get($post_id)) === $planned;
                }
            );
        } catch (Recovery_Conflict $e) {
            // Someone else wrote the page after this write: the undo point stays.
            return [ 'failed', [ 'reason' => $e->getMessage(), 'operation_id' => $operation_id ] ];
        } catch (Mutation_Failed $e) {
            // A write that failed after the layout was saved keeps its undo point.
            if (null !== $this->stale($post_id, $hash) && null !== Snapshot_Store::id_for_operation($operation_id)) {
                return [ 'failed', [ 'reason' => $e->getMessage() . ' The page is changed; undo it with this operation_id.', 'operation_id' => $operation_id ] ];
            }
            // Nothing stands of the write, so its undo point goes too.
            Snapshot_Store::delete_operation($operation_id);
            return [ 'failed', [ 'reason' => $e->getMessage() ] ];
        }

        return [ 'applied', [ 'operation_id' => $operation_id, 'count' => array_sum(array_column($result['matches'], 'count')) ] ];
    }

    /** The refusal for a page that is no longer what the dry run saw, or null. */
    private function stale(int $post_id, string $hash): ?\WP_Error
    {
        return hash_equals($this->hash($post_id), $hash)
            ? null
            : new \WP_Error('stale_page', 'The page or the replacement changed since the dry run, so the page was left alone. Run the dry run again.', [ 'status' => 409 ]);
    }

    /**
     * The stored layout and the replacement as one hash, read fresh.
     */
    private function hash(int $post_id): string
    {
        wp_cache_delete($post_id, 'post_meta');
        $raw = get_post_meta($post_id, '_elementor_data', true);

        return substr(hash('sha256', $this->args_hash() . (is_string($raw) ? $raw : (string) wp_json_encode($raw))), 0, 32);
    }

    /** As Safe_Mutation records it with each undo point. */
    private function args_hash(): string
    {
        return hash('sha256', (string) wp_json_encode($this->replacement));
    }
}
