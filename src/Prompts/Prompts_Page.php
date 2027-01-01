<?php

declare(strict_types=1);

namespace WPMCP\Prompts;

use WPMCP\Admin\Management_Access;
use WPMCP\Admin\Upgrade_Page;
use WPMCP\Plugin;
use WPMCP\Pro\Gate;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * WPMCP > Prompts: ready-made prompts to copy into an AI app.
 *
 * What a person types into the fields stays in their browser. The fields
 * have no name and sit in no form, the prompt is filled by
 * assets/prompts.js, and this class has no request handler.
 *
 * The WordPress.org and WooCommerce builds leave src/Prompts out
 * (scripts/flavors/wporg/policy.php): the list shows locked prompts, and the
 * samples name tools those builds may not have.
 * @api pro
 */
final class Prompts_Page
{
    /** @api pro */
    public const SLUG = 'wpmcp-prompts';

    /** @api pro */
    public const HANDLE = 'wpmcp-prompts';

    /**
     * string, the address of a chat screen a filled prompt can be opened in; '' for none.
     *
     * @api pro
     */
    public const CHAT_URL_FILTER = 'wpmcp_prompts_chat_url';

    /**
     * The sessionStorage key the filled prompt is handed to the chat screen
     * under. It stays in the browser tab, so the text is in no address and
     * no server log.
     * @api pro
     */
    public const CHAT_STORAGE_KEY = 'wpmcpChatPrompt';

    /**
     * load-{screen} callback, before anything of this screen is sent. The
     * menu entry is made in Plugin.php without loading this class.
     *
     * @api pro
     */
    public static function on_load(): void
    {
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
    }

    /**
     * admin_enqueue_scripts callback, hooked on this screen only.
     *
     * @api pro
     */
    public static function enqueue(): void
    {
        $version = defined('WPMCP_VERSION') ? constant('WPMCP_VERSION') : false;
        $version = is_string($version) ? $version : false;
        wp_enqueue_style(self::HANDLE, plugins_url('assets/prompts.css', __FILE__), [], $version);
        wp_enqueue_script(self::HANDLE, plugins_url('assets/prompts.js', __FILE__), [], $version, true);
        wp_add_inline_script(self::HANDLE, 'window.wpmcpPrompts = ' . wp_json_encode([
            'chatKey' => self::CHAT_STORAGE_KEY,
            'i18n'    => [
                'copied'     => __('Prompt copied. Paste it into your AI app.', 'wpmcp'),
                'copyFailed' => __('Your browser did not allow copying. The prompt is selected: press Ctrl+C, or Cmd+C on a Mac.', 'wpmcp'),
                /* translators: %s: names of the empty fields, separated by commas. */
                'missing'    => __('Not copied yet. Fill in: %s', 'wpmcp'),
                /* translators: %s: names of the empty fields, separated by commas. */
                'chatMissing' => __('Not opened yet. Fill in: %s', 'wpmcp'),
                'required'   => __('This detail is needed.', 'wpmcp'),
                'chatFailed' => __('Your browser did not allow passing the prompt on. Copy it and paste it into the chat.', 'wpmcp'),
            ],
        ], JSON_HEX_TAG) . ';', 'before');
    }

    /** @api pro */
    public static function render(): void
    {
        if (! current_user_can(Management_Access::CAPABILITY)) {
            return;
        }
        $prompts = Prompt_Library::all();
        $locked  = count(array_filter($prompts, static fn (Prompt $prompt): bool => null === $prompt->body));
        $chat    = self::chat_url();

        echo '<div class="wrap wpmcp-prompts">';
        echo '<h1>' . esc_html(Plugin::page_title(_x('Prompts', 'admin menu', 'wpmcp'))) . '</h1>';
        echo '<hr class="wp-header-end">';
        echo '<p class="wpmcp-prompts__lead">' . esc_html__('Pick a job, fill in your details, copy the prompt and paste it into the AI app you connected to this site. Every prompt ends with a check and tells you how to undo the work.', 'wpmcp') . '</p>';
        echo '<p class="wpmcp-prompts__lead">' . esc_html__('What you type here stays in your browser until you paste it somewhere.', 'wpmcp') . '</p>';
        if ($locked > 0) {
            self::print_locked_note($locked);
        }
        self::print_nav();
        foreach (Prompt_Group::cases() as $group) {
            echo '<section aria-labelledby="wpmcp-prompts-' . esc_attr($group->value) . '">';
            echo '<h2 id="wpmcp-prompts-' . esc_attr($group->value) . '" tabindex="-1">' . esc_html($group->label()) . '</h2>';
            foreach ($prompts as $prompt) {
                if ($group !== $prompt->group) {
                    continue;
                }
                if (null === $prompt->body) {
                    self::print_locked($prompt);
                    continue;
                }
                self::print_prompt($prompt, $prompt->body, $chat);
            }
            echo '</section>';
        }
        echo '</div>';
    }

    private static function chat_url(): string
    {
        $url = apply_filters('wpmcp_prompts_chat_url', '');

        return is_string($url) ? $url : '';
    }

    private static function print_nav(): void
    {
        echo '<nav class="wpmcp-prompts__nav" aria-label="' . esc_attr__('Prompt groups', 'wpmcp') . '"><ul>';
        foreach (Prompt_Group::cases() as $group) {
            echo '<li><a href="#wpmcp-prompts-' . esc_attr($group->value) . '">' . esc_html($group->label()) . '</a></li>';
        }
        echo '</ul></nav>';
    }

    private static function print_locked_note(int $locked): void
    {
        echo '<div class="wpmcp-prompts__note"><p>';
        if (Gate::is_pro()) {
            // Licensed, but this copy is the free download.
            echo esc_html__('Your Pro licence is active, but this is the free plugin file. Install the WPMCP Pro file from your account to open the locked prompts.', 'wpmcp') . '</p></div>';
            return;
        }
        echo esc_html(sprintf(
            /* translators: %d: number of locked prompts. */
            _n('%d more prompt comes with WPMCP Pro. The ones marked Free sample are yours to use now.', '%d more prompts come with WPMCP Pro. The ones marked Free sample are yours to use now.', $locked, 'wpmcp'),
            $locked
        ));
        echo ' <a href="' . esc_url(Upgrade_Page::url()) . '">' . esc_html__('See WPMCP Pro', 'wpmcp') . '</a></p></div>';
    }

    private static function print_locked(Prompt $prompt): void
    {
        echo '<div class="wpmcp-prompts__card is-locked">';
        echo '<h3>' . esc_html($prompt->title) . ' <span class="wpmcp-prompts__badge">' . esc_html_x('Pro', 'badge on a locked prompt', 'wpmcp') . '</span></h3>';
        echo '<p>' . esc_html($prompt->summary) . '</p></div>';
    }

    private static function print_prompt(Prompt $prompt, Prompt_Body $body, string $chat): void
    {
        $id = 'wpmcp-prompt-' . $prompt->id;

        echo '<details class="wpmcp-prompts__card" id="' . esc_attr($id) . '" data-wpmcp-prompt>';
        echo '<summary><h3>' . esc_html($prompt->title) . '</h3>';
        if ($prompt->sample) {
            echo ' <span class="wpmcp-prompts__badge is-free">' . esc_html__('Free sample', 'wpmcp') . '</span>';
        }
        echo ' <span class="wpmcp-prompts__badge">' . esc_html($body->undo_level->label()) . '</span>';
        foreach ($body->needs as $need) {
            self::print_need_badge($need);
        }
        echo '<span class="wpmcp-prompts__summary">' . esc_html($prompt->summary) . '</span></summary>';

        echo '<div class="wpmcp-prompts__body">';
        foreach ($body->needs as $need) {
            if (null === $need->active_plugin()) {
                echo '<p class="wpmcp-prompts__warning">' . esc_html(sprintf(
                    /* translators: %s: a plugin, or a kind of plugin with examples. */
                    __('This prompt needs %s. Activate it before you use the prompt.', 'wpmcp'),
                    $need->label()
                )) . '</p>';
            }
        }
        foreach ($body->fields as $field) {
            self::print_field($id, $field);
        }
        self::print_text($id, $body);
        echo '<p class="wpmcp-prompts__actions">';
        echo '<button type="button" class="button button-primary" data-wpmcp-copy>' . esc_html__('Copy prompt', 'wpmcp')
            . '<span class="screen-reader-text">: ' . esc_html($prompt->title) . '</span></button>';
        if ('' !== $chat) {
            echo ' <a class="button" href="' . esc_url($chat) . '" data-wpmcp-chat>' . esc_html__('Open in Chat', 'wpmcp')
                . '<span class="screen-reader-text">: ' . esc_html($prompt->title) . '</span></a>';
        }
        echo '</p>';
        echo '<p class="wpmcp-prompts__status" role="status" aria-live="polite" data-wpmcp-status></p>';
        echo '</div></details>';
    }

    private static function print_need_badge(Plugin_Need $need): void
    {
        $active = $need->active_plugin();
        if (null !== $active) {
            echo ' <span class="wpmcp-prompts__badge is-active">' . esc_html(sprintf(
                /* translators: %s: plugin name. */
                __('%s: active', 'wpmcp'),
                $active
            )) . '</span>';
            return;
        }
        echo ' <span class="wpmcp-prompts__badge is-missing">' . esc_html(sprintf(
            /* translators: %s: a plugin, or a kind of plugin with examples. */
            __('Not active: %s', 'wpmcp'),
            $need->label()
        )) . '</span>';
    }

    private static function print_field(string $prompt_id, Prompt_Field $field): void
    {
        $id = $prompt_id . '-' . $field->name;
        $described = [];
        if ('' !== $field->example) {
            $described[] = $id . '-hint';
        }
        $described[] = $id . '-error';

        echo '<div class="wpmcp-prompts__field"><label for="' . esc_attr($id) . '">' . esc_html($field->label);
        if (! $field->required()) {
            echo ' <span class="wpmcp-prompts__optional">' . esc_html__('(optional)', 'wpmcp') . '</span>';
        }
        echo '</label>';
        printf(
            $field->multiline
                ? '<textarea id="%1$s" rows="3" class="large-text" maxlength="%2$s" autocomplete="off" aria-describedby="%3$s" data-wpmcp-token="%4$s" data-wpmcp-label="%5$s" data-wpmcp-empty="%6$s"%7$s></textarea>'
                : '<input type="text" id="%1$s" class="regular-text" maxlength="%2$s" autocomplete="off" aria-describedby="%3$s" data-wpmcp-token="%4$s" data-wpmcp-label="%5$s" data-wpmcp-empty="%6$s"%7$s />',
            esc_attr($id),
            esc_attr((string) $field->max_length()),
            esc_attr(implode(' ', $described)),
            esc_attr($field->name),
            esc_attr($field->label),
            esc_attr($field->if_empty),
            $field->required() ? ' aria-required="true"' : ''
        );
        if ('' !== $field->example) {
            echo '<p class="description" id="' . esc_attr($id) . '-hint">' . esc_html(sprintf(
                /* translators: %s: an example value. */
                __('Example: %s', 'wpmcp'),
                $field->example
            )) . '</p>';
        }
        echo '<p class="wpmcp-prompts__error" id="' . esc_attr($id) . '-error" hidden></p></div>';
    }

    /** The prompt as it will be copied. Without JavaScript it shows [Field name] to replace by hand. */
    private static function print_text(string $prompt_id, Prompt_Body $body): void
    {
        $template = $body->text();
        $shown    = $template;
        foreach ($body->fields as $field) {
            $shown = str_replace($field->token(), '[' . $field->label . ']', $shown);
        }
        echo '<h4 id="' . esc_attr($prompt_id) . '-text">' . esc_html__('The prompt', 'wpmcp') . '</h4>';
        echo '<pre class="wpmcp-prompts__text" tabindex="0" role="region" aria-labelledby="' . esc_attr($prompt_id) . '-text" data-wpmcp-template="' . esc_attr($template) . '">' . esc_html($shown) . '</pre>';
    }
}
