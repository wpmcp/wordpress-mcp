<?php

namespace WPMCP\Tools\Compose;

use WPMCP\Governance\Governance;
use WPMCP\MCP\Pro_Refusal;
use WPMCP\Plugin;
use WPMCP\Pro\Gate;
use WPMCP\Safety\Kses_Safety;
use WPMCP\Safety\Page_Build_Undo;
use WPMCP\Safety\Post_Write_Refused;
use WPMCP\Safety\Snapshot_Store;
use WPMCP\Tools\Content\Content_Guard;
use WPMCP\Tools\Content\Post_Status_Guard;
use WPMCP\Tools\Elementor\Atomic_Prop_Schema;
use WPMCP\Tools\Elementor\Elementor_Host;
use WPMCP\Tools\Elementor\Elementor_Page_Data;
use WPMCP\Tools\Elementor\Widget_Catalog;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * One-call declarative page composition (issue #57).
 *
 * The agent submits a single spec (title, sections/blocks tree, media
 * references, menu placement - shape documented on Page_Spec) and gets back
 * a complete page in ONE operation. The pipeline is ordered so nothing is
 * half-created:
 *
 *  1. Page_Spec::validate() - strict structural validation, node-path
 *     addressed, bounded payload. Pure; a malformed spec has NO side effects.
 *  2. preflight() - referential validation against live state (patterns
 *     registered, attachments exist, menu exists, Elementor widgets known),
 *     still before any write.
 *  3. compose - deterministic markup / element tree from the spec (pure;
 *     nothing from the spec is evaluated or executed).
 *  4. The write phase, wrapped as one atomic unit: create the page, attach
 *     media, place the menu item. ANY failure triggers compensation - every
 *     object created so far is deleted - and the error is rethrown, so a
 *     mid-build failure leaves no orphan page/media/menu rows and no
 *     history entry.
 *  5. On success, exactly ONE 'page_build' snapshot row is written under a
 *     single operation_id. Rollback_Service::apply_page_build_snapshot()
 *     reverses the entire composition: the page and its menu placement
 *     vanish with one rollback-operation call. A page someone published
 *     or edited since is a conflict (wpmcp-pro#326, Page_Build_Undo): only
 *     an approved forced undo deletes it.
 *
 * Creation normally has no prior state to snapshot (see Create_Post); the
 * 'page_build' snapshot instead records WHAT WAS CREATED, so the undo is a
 * deletion rather than a restore. The snapshot is written AFTER the
 * mutation (unlike Safe_Mutation's capture-first order) because the created
 * ids cannot exist before the mutation runs; atomicity is provided by the
 * compensation path above, which guarantees the snapshot only ever
 * describes a fully-built page.
 *
 * The Gutenberg dialect is free; the builder (Elementor) dialect is gated
 * PRO via Pro\Gate before any write.
 * @api pro
 */
class Build_Page
{
    /**
     * @param list<int> $created_media Attachments server-side code imported for this page, so the
     *                                 undo of the build deletes them too (wpmcp-pro#902). Never
     *                                 read from a tool call: an undo deletes what is listed here.
     * @api pro
     */
    public function __construct(
        private readonly Kses_Safety $kses = new Kses_Safety(),
        private readonly array $created_media = []
    ) {
    }

    /**
     * Element count above which a one-shot page build is worth a warning (issue #137).
     *
     * @api pro
     */
    public const LARGE_PAGE_ELEMENTS = 150;

    /**
     * The menu tool whose permission a spec.menu placement takes
     * (wpmcp-pro#328): build-page itself is registered on edit_posts, so the
     * placement asks the Registrar whether this caller could run this tool.
     * @api pro
     */
    public const MENU_ABILITY = 'wpmcp/add-menu-item';


    /**
     * Filter that reports problems with a widget node's settings.
     *
     * @api pro
     */
    public const WIDGET_SETTINGS_FILTER = 'wpmcp_build_page_widget_settings_problems';

    /** @api pro */
    public function handle(array $args): array
    {
        $answer = Build_Page_Ability::answer($args);
        if (null !== $answer) {
            return $answer;
        }
        $spec = Page_Spec::validate($args['spec'] ?? null);

        if ('elementor' === $spec['dialect'] && (bool) ($args['dry_run'] ?? false) && ! Gate::can_use('build-page-builder')) {
            return $this->builder_preview($spec);
        }

        if ('elementor' === $spec['dialect']) {
            if (! Gate::can_use('build-page-builder')) {
                throw new \RuntimeException('The builder (Elementor) dialect of build-page needs an active WPMCP Pro license on this site. The Gutenberg dialect is free and always available: pass dialect "gutenberg" to build the page with blocks instead.');
            }
            if (! class_exists('\\Elementor\\Plugin')) {
                throw new \RuntimeException('The builder dialect requires Elementor to be active on this site.');
            }
        }

        if (! empty($args['dry_run'])) {
            return $this->dry_run($spec);
        }

        // A menu placement the caller may not make refuses the whole build
        // before any write (wpmcp-pro#328), like every other preflight
        // refusal: no page, no snapshot, the menu untouched.
        $menu_refusal = $this->menu_refusal($spec);
        if (null !== $menu_refusal) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused carries a WP_Error, returned to the caller, never echoed.
            throw new Post_Write_Refused($menu_refusal);
        }
        $access = $this->dialect_refusal($spec) ?? $this->media_refusal($spec);
        if (null !== $access) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused carries a WP_Error, returned to the caller, never echoed.
            throw new Post_Write_Refused($access);
        }

        $this->preflight($spec);

        if ('elementor' === $spec['dialect']) {
            $composed = self::compose_dialect('elementor', $spec['content']);
            $content  = '';
            // A container this Elementor cannot render: refused before the
            // page is created (wpmcp-pro#322).
            $refusal = Elementor_Page_Data::container_refusal([], (array) ($composed['elements'] ?? []));
            if (null !== $refusal) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused carries a WP_Error, returned to the caller, never echoed.
                throw new \WPMCP\Safety\Post_Write_Refused($refusal);
            }
        } else {
            $composed = Block_Composer::compose($spec['content']);
            $content  = $composed['markup'];
        }

        // A prop value the installed builder rejects, or a schema that could
        // not be read, refuses the whole build before anything is written
        // (wpmcp-pro#257); dry_run lists every one of them instead.
        $refused = self::composed_errors($composed);
        if ([] !== $refused) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- returned to the caller as a tool error, never echoed.
            throw new \InvalidArgumentException('Nothing was written. ' . implode(' ', $refused));
        }

        // What kses will remove from the composed page is reported (#1243).
        $sanitized = $this->kses->sanitization(0, $content);

        $operation_id  = wp_generate_uuid4();
        $post_id       = 0;
        $menu_item_ids = [];

        try {
            $postarr = [
                'post_type'    => 'page',
                'post_status'  => $spec['status'],
                'post_title'   => sanitize_text_field($spec['title']),
                'post_content' => $content,
            ];
            if ('' !== $spec['slug']) {
                $postarr['post_name'] = sanitize_title($spec['slug']);
            }

            $result = wp_insert_post(wp_slash($postarr), true);
            if (is_wp_error($result)) {
                throw new \RuntimeException('Could not create the page: ' . esc_html($result->get_error_message()));
            }
            $post_id = (int) $result;

            if ('elementor' === $spec['dialect']) {
                Elementor_Page_Data::save($post_id, $composed['elements']);
                update_post_meta($post_id, '_elementor_edit_mode', 'builder');
            }

            if (! empty($spec['media']['featured'])) {
                set_post_thumbnail($post_id, (int) $spec['media']['featured']);
            }

            if ([] !== $spec['menu']) {
                $menu_item_ids[] = $this->place_in_menu($spec['menu'], $post_id, $spec['title']);
            }

            $this->record_operation($operation_id, (string) ($args['session_id'] ?? 'default'), $post_id, $menu_item_ids, $args);
        } catch (\Throwable $e) {
            $this->compensate($post_id, $menu_item_ids);
            throw $e;
        }

        $out = [
            'post_id'          => $post_id,
            'status'           => $spec['status'],
            'edit_url'         => admin_url('post.php?post=' . $post_id . '&action=edit'),
            'preview_url'      => 'publish' === $spec['status']
                ? (string) get_permalink($post_id)
                : (string) get_preview_post_link($post_id),
            'created_elements' => $composed['count'],
            'menu_item_id'     => $menu_item_ids[0] ?? null,
            'operation_id'     => $operation_id,
            'recoverable'      => true,
        ];

        // Prop repairs the builder dialect had to make are reported on the
        // real build too, not just in dry_run, so a caller that skipped the
        // dry run still learns what was changed on the way in.
        if ([] !== ($composed['coerced'] ?? [])) {
            $out['coerced'] = array_values($composed['coerced']);
        }
        if ([] !== ($composed['warnings'] ?? [])) {
            $out['warnings'] = array_values($composed['warnings']);
        }

        return $out + $sanitized;
    }

    /**
     * Referential validation against live site state - everything the spec
     * points at must exist BEFORE any write happens, path-addressed like the
     * structural checks. The first problem aborts the build; dry_run uses the
     * same inspection but reports the whole list instead of throwing.
     */
    private function preflight(array $spec): void
    {
        $problems = $this->inspect($spec);

        if ([] !== $problems) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- inspect() escapes the operands it interpolates; paths are literal segments and integer indexes.
            throw new \InvalidArgumentException($problems[0]);
        }
    }

    /**
     * Every referential problem in the spec, in document order, addressed by
     * node path. Pure: reads live state, writes nothing.
     *
     * @return array<int,string>
     */
    private function inspect(array $spec): array
    {
        $problems = [];

        // The build creates a page in the spec's status: the caller needs
        // the page type's create_posts, and its publish_posts to publish
        // (issue #482).
        $denial = Post_Status_Guard::denial('page', (string) $spec['status'], true);
        if (null !== $denial) {
            $problems[] = esc_html($denial);
        }

        if (! empty($spec['media']['featured'])) {
            $missing = $this->missing_attachment((int) $spec['media']['featured'], 'spec.media.featured');
            if (null !== $missing) {
                $problems[] = $missing;
            }
        }

        foreach ([ $this->dialect_refusal($spec), $this->media_refusal($spec) ] as $access) {
            // A missing licence is no problem with the spec: the preview
            // carries it as its upgrade note (wordpress-mcp#1902).
            if (null !== $access && 'pro_required' !== $access->get_error_code()) {
                $problems[] = $access->get_error_message();
            }
        }

        $menu_refusal = $this->menu_refusal($spec);
        if (null !== $menu_refusal) {
            $problems[] = $menu_refusal->get_error_message();
        } elseif (null !== self::menu_id($spec) && false === wp_get_nav_menu_object(self::menu_id($spec))) {
            $problems[] = sprintf('spec.menu: menu %d was not found', self::menu_id($spec));
        }

        $this->walk($spec['content'], 'content', function (array $node, string $path) use ($spec, &$problems): void {
            if ('pattern' === $node['type']) {
                $slug = (string) $node['settings']['slug'];
                if (! \WP_Block_Patterns_Registry::get_instance()->is_registered($slug)) {
                    $problems[] = sprintf('%s: block pattern "%s" is not registered', $path, esc_html($slug));
                }
            }
            if ('image' === $node['type'] && ! empty($node['settings']['attachment_id'])) {
                $missing = $this->missing_attachment((int) $node['settings']['attachment_id'], $path);
                if (null !== $missing) {
                    $problems[] = $missing;
                }
            }
            if ('widget' === $node['type'] && 'elementor' === $spec['dialect']) {
                $problem = $this->widget_problem((string) $node['settings']['widget']);
                if (null !== $problem) {
                    $problems[] = $path . ': ' . $problem;
                }
            }
            if ('widget' !== $node['type']) {
                return;
            }
            foreach (self::widget_settings_problems($node, $path) as $message) {
                $problems[] = $path . ': ' . $message;
            }
        });

        return $problems;
    }

    /**
     * Why the caller may not place the page in a menu, or null when the spec
     * asks for no placement or the caller may make it (wpmcp-pro#328).
     *
     * The placement writes a published nav-menu item, which is what
     * wpmcp/add-menu-item does, so it takes that tool's permission as the
     * Registrar decides it: its capability (edit_theme_options), the menus
     * governance switches (ability, domain, operation and their filters),
     * identity scope and the connection's access level. A tool switched off
     * is not registered at all, so a missing ability is a refusal too.
     * would_permit() writes no audit row; the build-page call is audited.
     *
     * A call with no user is server-side code, never an MCP caller (the
     * Registrar refuses every ability to a logged-out request), and is left
     * alone, as Post_Status_Guard leaves it.
     *
     * @param array<mixed> $spec
     */
    private function menu_refusal(array $spec): ?\WP_Error
    {
        $menu_id = self::menu_id($spec);
        if (null === $menu_id || 0 === get_current_user_id()) {
            return null;
        }

        $registrar = Plugin::instance()->registrar();
        $ability   = $registrar->get(self::MENU_ABILITY);
        $input     = [ 'menu_id' => $menu_id ];
        if (null !== $ability && $registrar->would_permit($ability, $input)) {
            return null;
        }

        $data = [ 'status' => 403, 'path' => 'spec.menu', 'requires' => self::MENU_ABILITY, 'tool' => 'wpmcp-build-page' ];
        $fix  = ' Nothing was written. Leave spec.menu out to build the page without a menu placement.';

        if (null === $ability || ! Governance::is_ability_enabled($ability)) {
            $data['reason'] = 'governance';
            $message        = sprintf('spec.menu: the menu tools are switched off on this site (%s is disabled), so build-page may not place the page in a menu.', self::MENU_ABILITY);
        } elseif (! current_user_can($ability->capability)) {
            $data['reason']     = 'capability';
            $data['capability'] = $ability->capability;
            $message            = sprintf('spec.menu: placing the page in a menu needs the "%1$s" capability, as %2$s does, and this user does not have it.', $ability->capability, self::MENU_ABILITY);
        } else {
            $data['reason'] = 'scope';
            $message        = sprintf('spec.menu: this connection may not use %s, so build-page may not place the page in a menu.', self::MENU_ABILITY);
        }

        return new \WP_Error('operation_denied', $message . $fix, $data);
    }

    /**
     * Why the caller may not build in the spec's dialect, or null: a dialect
     * whose composer is a Permission_Gated_Composer takes the permission of
     * the tool it names, as the Registrar decides it, like menu_refusal()
     * (wpmcp-pro#499). No user: server-side code.
     *
     * @param array<mixed> $spec
     */
    private function dialect_refusal(array $spec): ?\WP_Error
    {
        $dialect = is_string($spec['dialect'] ?? null) ? $spec['dialect'] : 'gutenberg';
        if ('gutenberg' === $dialect || 0 === get_current_user_id()) {
            return null;
        }
        $composer = Page_Composers::from_hooks()->for_dialect($dialect);
        if (! $composer instanceof Permission_Gated_Composer) {
            return null;
        }
        $name      = $composer->required_ability();
        $registrar = Plugin::instance()->registrar();
        // Not in this edition or not licensed, which is neither switched off
        // nor a matter of who is asking (wordpress-mcp#1902).
        $pro = $registrar->pro_required($name);
        if (null !== $pro) {
            return $pro;
        }
        // Governance drops a switched-off ability from the registered set
        // but keeps it declared, so the declared one is judged then.
        $ability = $registrar->get($name);
        foreach (null === $ability ? $registrar->declared() : [] as $declared) {
            if ($name === $declared->name) {
                $ability = $declared;
                break;
            }
        }
        if (null !== $ability && $registrar->would_permit($ability, [])) {
            return null;
        }
        $off = null === $ability || ! Governance::is_ability_enabled($ability);

        return new \WP_Error(
            'operation_denied',
            sprintf(
                'spec.dialect: the %1$s dialect writes what %2$s writes, and %3$s, so build-page may not build it. Nothing was written. Pass dialect "gutenberg" to build the page with blocks instead.',
                $dialect,
                $name,
                $off ? 'that tool is switched off on this site' : 'this user or connection may not use that tool'
            ),
            [ 'status' => 403, 'path' => 'spec.dialect', 'requires' => $name, 'reason' => $off ? 'governance' : 'capability', 'tool' => 'wpmcp-build-page' ]
        );
    }

    /**
     * Why the caller may not place a referenced attachment (the featured
     * image or an image node), or null: they must be able to read it, and
     * so its parent post (wpmcp-pro#502). No user: server-side code.
     *
     * @param array<mixed> $spec
     */
    private function media_refusal(array $spec): ?\WP_Error
    {
        if (0 === get_current_user_id()) {
            return null;
        }
        $refs  = [];
        $media = is_array($spec['media'] ?? null) ? $spec['media'] : [];
        if (is_numeric($media['featured'] ?? null) && (int) $media['featured'] > 0) {
            $refs['spec.media.featured'] = (int) $media['featured'];
        }
        $this->walk(is_array($spec['content'] ?? null) ? $spec['content'] : [], 'content', static function (array $node, string $path) use (&$refs): void {
            $settings = is_array($node['settings'] ?? null) ? $node['settings'] : [];
            if ('image' === ($node['type'] ?? '') && is_numeric($settings['attachment_id'] ?? null) && (int) $settings['attachment_id'] > 0) {
                $refs[ $path ] = (int) $settings['attachment_id'];
            }
        });
        foreach ($refs as $path => $id) {
            $post = get_post($id);
            if (! $post instanceof \WP_Post || 'attachment' !== $post->post_type) {
                continue; // missing_attachment() reports it.
            }
            if (null !== Content_Guard::post_object_denial($id, 'read')) {
                return new \WP_Error(
                    'operation_denied',
                    sprintf('%s: attachment %d belongs to content this user may not read, so build-page may not place it. Nothing was written.', $path, $id),
                    [ 'status' => 403, 'path' => $path, 'reason' => 'post-capability', 'tool' => 'wpmcp-build-page' ]
                );
            }
        }
        return null;
    }

    /**
     * The menu a spec asks the page to be placed in, or null for none.
     *
     * @param array<mixed> $spec
     */
    private static function menu_id(array $spec): ?int
    {
        $menu = $spec['menu'] ?? [];
        if (! is_array($menu) || [] === $menu) {
            return null;
        }
        $id = $menu['menu_id'] ?? 0;

        return is_numeric($id) ? (int) $id : 0;
    }

    /**
     * Why a widget type cannot be built here, or null when it can.
     *
     * Registration on THIS site stays the authority: a spec must never
     * compose an element the site cannot render. The curated Widget_Catalog
     * is consulted only to explain the failure: a widget we know but Elementor
     * has not registered means its plugin is missing or inactive, which is a
     * very different fix from a typo, and worth saying out loud.
     */
    private function widget_problem(string $widget): ?string
    {
        if (Atomic_Prop_Schema::known($widget)) {
            return null;
        }

        $registered = class_exists('\\Elementor\\Plugin')
            && null !== \Elementor\Plugin::instance()->widgets_manager->get_widget_types($widget);

        if ($registered) {
            return null;
        }

        $entry = Widget_Catalog::get($widget);
        if (null !== $entry) {
            return sprintf(
                'Elementor widget type "%s" is in the wpmcp catalog but is not registered on this site; it needs %s to be active',
                esc_html($widget),
                esc_html((string) $entry['requires'])
            );
        }

        return sprintf('unknown Elementor widget type "%s"', esc_html($widget));
    }

    /**
     * Problems with a widget node's widget_settings, from the
     * wpmcp_build_page_widget_settings_problems filter (args: problems so
     * far, widget type, widget_settings, node path). Free adds no callback;
     * Pro checks the settings against the live widget schema, as add-widget
     * and update-widget do (wpmcp-pro#481, #483). Every message refuses the
     * real build and is listed by dry_run.
     *
     * @param array<mixed> $node
     * @return list<string>
     */
    private static function widget_settings_problems(array $node, string $path): array
    {
        $settings = is_array($node['settings'] ?? null) ? $node['settings'] : [];
        $widget   = is_string($settings['widget'] ?? null) ? $settings['widget'] : '';
        $values   = is_array($settings['widget_settings'] ?? null) ? $settings['widget_settings'] : [];

        // The literal of self::WIDGET_SETTINGS_FILTER: WPCS checks a hook's prefix only on a string literal.
        $found = apply_filters('wpmcp_build_page_widget_settings_problems', [], $widget, $values, $path);
        $out   = [];
        foreach (is_array($found) ? $found : [] as $message) {
            if (is_string($message) && '' !== trim($message)) {
                $out[] = $message;
            }
        }

        return $out;
    }

    /** Depth-first walk over normalized nodes with spec paths. */
    private function walk(array $nodes, string $prefix, callable $visit): void
    {
        foreach (array_values($nodes) as $i => $node) {
            $path = $prefix . '[' . $i . ']';
            $visit($node, $path);
            if ([] !== $node['children']) {
                $this->walk($node['children'], $path . '.children', $visit);
            }
        }
    }

    private function missing_attachment(int $attachment_id, string $path): ?string
    {
        $post = get_post($attachment_id);
        if (! $post || 'attachment' !== $post->post_type) {
            return sprintf('%s: attachment %d was not found', $path, $attachment_id);
        }

        return null;
    }

    /**
     * Compose with the composer for a dialect other than gutenberg. Pro
     * registers the elementor one (wpmcp_page_composers); without it the
     * dialect refuses.
     *
     * @return array<string, mixed>
     */
    private static function compose_dialect(string $dialect, mixed $content): array
    {
        $composer = Page_Composers::from_hooks()->for_dialect($dialect);
        if (null === $composer) {
            throw new \RuntimeException(sprintf('The %s dialect of build-page is not available in this build of WPMCP. The Gutenberg dialect is free and always available: pass dialect "gutenberg" to build the page with blocks instead.', $dialect)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- returned to the caller as a tool error, never echoed.
        }
        $sections = [];
        foreach (is_array($content) ? $content : [] as $section) {
            if (is_array($section)) {
                $sections[] = $section;
            }
        }

        return $composer->compose($sections);
    }

    /**
     * The values a dialect refused outright (its `errors` list), as strings.
     *
     * @param array<string, mixed> $composed
     * @return list<string>
     */
    private static function composed_errors(array $composed): array
    {
        $errors = $composed['errors'] ?? [];

        return is_array($errors) ? array_values(array_filter($errors, 'is_string')) : [];
    }

    /**
     * The builder dialect's dry run on a site without the edition that
     * writes it (wpmcp-pro#30): the same report as any dry run, plus the
     * note that writing the page is part of WPMCP Pro. Nothing is written.
     *
     * @param array<mixed> $spec
     * @return array<mixed>
     */
    private function builder_preview(array $spec): array
    {
        if (null === (new Elementor_Host())->plugin()) {
            throw new \RuntimeException('The builder dialect requires Elementor to be active on this site.');
        }

        $report            = $this->dry_run($spec);
        $report['upgrade'] = Pro_Refusal::message('Writing this Elementor page');

        return $report;
    }

    /**
     * dry_run: validate, inspect, and compose, then write nothing.
     *
     * The spec has already been through Page_Spec (structure) by the time we
     * get here; this adds the two things an agent cannot check for itself
     * before committing: what the composition would actually produce (element
     * counts per node type, nesting depth, markup size) and everything the
     * live site would object to (missing attachments, unregistered patterns
     * and widget types, atomic props that had to be renamed, rewrapped, or
     * refused). Composition is a pure transform, so running it here has no
     * side effects at all.
     */
    private function dry_run(array $spec): array
    {
        $problems = $this->inspect($spec);

        if ('elementor' === $spec['dialect']) {
            $composed = self::compose_dialect('elementor', $spec['content']);
            $markup   = 0;
        } else {
            $composed = Block_Composer::compose($spec['content']);
            $markup   = strlen($composed['markup']);
        }

        $counts  = [];
        $depth   = 0;
        $unknown = [];

        $this->walk($spec['content'], 'content', function (array $node, string $path) use (&$counts, &$depth, &$unknown, $spec): void {
            $type = 'widget' === $node['type'] && 'elementor' === $spec['dialect']
                ? 'widget:' . (string) $node['settings']['widget']
                : $node['type'];

            $counts[ $type ] = ($counts[ $type ] ?? 0) + 1;
            $depth           = max($depth, substr_count($path, '.children[') + 1);

            if ('widget' === $node['type'] && 'elementor' === $spec['dialect']) {
                if (null !== $this->widget_problem((string) $node['settings']['widget'])) {
                    $unknown[] = (string) $node['settings']['widget'];
                }
            }
        });

        ksort($counts);

        $problems = array_merge($problems, self::composed_errors($composed));
        $warnings = array_merge($problems, $composed['warnings'] ?? []);
        if ($composed['count'] > self::LARGE_PAGE_ELEMENTS) {
            $warnings[] = sprintf(
                'This spec composes %d elements. Pages over %d elements are slow to edit and easy to get wrong in one shot; '
                . 'consider building the page in sections and appending them.',
                $composed['count'],
                self::LARGE_PAGE_ELEMENTS
            );
        }

        return [
            'dry_run'          => true,
            'valid'            => [] === $problems,
            'title'            => $spec['title'],
            'status'           => $spec['status'],
            'dialect'          => $spec['dialect'],
            'created_elements' => $composed['count'],
            'element_counts'   => $counts,
            'max_depth'        => $depth,
            'markup_bytes'     => $markup,
            'unknown_widgets'  => array_values(array_unique($unknown)),
            'coerced'          => array_values($composed['coerced'] ?? []),
            'warnings'         => array_values($warnings),
            'would_create'     => [
                'page'      => 1,
                'menu_item' => [] !== $spec['menu'] ? 1 : 0,
                'featured'  => ! empty($spec['media']['featured']) ? (int) $spec['media']['featured'] : 0,
            ],
        ];
    }

    /** Add the created page to the requested menu; WP_Error becomes a build failure (compensated by the caller). */
    private function place_in_menu(array $menu, int $post_id, string $page_title): int
    {
        $item_id = wp_update_nav_menu_item((int) $menu['menu_id'], 0, wp_slash([
            'menu-item-title'     => '' !== trim((string) ($menu['title'] ?? '')) ? (string) $menu['title'] : $page_title,
            'menu-item-type'      => 'post_type',
            'menu-item-object'    => 'page',
            'menu-item-object-id' => $post_id,
            'menu-item-status'    => 'publish',
            'menu-item-parent-id' => (int) ($menu['parent'] ?? 0),
            'menu-item-position'  => (int) ($menu['position'] ?? 0),
        ]));

        if (is_wp_error($item_id)) {
            throw new \RuntimeException('The menu placement step failed: ' . esc_html($item_id->get_error_message()));
        }

        return (int) $item_id;
    }

    /**
     * Persist the single 'page_build' history row for the whole composition.
     * The post type and post_date_gmt are captured for the same identity
     * check the post-restore path uses: rollback must never delete a
     * different post that has since reclaimed the id. The page's fingerprint
     * as the build left it is captured too, so an undo sees a page someone
     * published or edited since as a conflict (wpmcp-pro#326).
     */
    private function record_operation(string $operation_id, string $session_id, int $post_id, array $menu_item_ids, array $args): void
    {
        Snapshot_Store::save(
            $operation_id,
            $session_id,
            [
                'object_type' => Page_Build_Undo::TYPE,
                'object_id'   => $post_id,
                'data'        => Page_Build_Undo::data($post_id, $menu_item_ids, true, $this->created_media),
            ],
            'build-page',
            hash('sha256', (string) wp_json_encode($args))
        );
        Snapshot_Store::prune();
    }

    /** Undo a partial build: delete everything created so far, newest first. */
    private function compensate(int $post_id, array $menu_item_ids): void
    {
        foreach ($menu_item_ids as $item_id) {
            wp_delete_post((int) $item_id, true);
        }
        if ($post_id > 0) {
            wp_delete_post($post_id, true);
        }
    }
}
