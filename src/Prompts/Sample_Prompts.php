<?php

declare(strict_types=1);

namespace WPMCP\Prompts;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The free samples, adapted from prompts/ in the repository: the same jobs,
 * with form fields where those files have <placeholders>. They name free
 * tools only.
 */
final class Sample_Prompts
{
    private const UNDO_SESSION = 'Tell me the session_id and how to undo: rollback-session with it takes back the whole job, rollback-operation with an operation_id takes back one change, and WPMCP > History in wp-admin has a Restore button for each. An undo refuses if somebody changed the same thing since. Undo only when I ask, then read it back to prove the old version is there.';

    /** @return array<string, Prompt_Body> */
    public static function bodies(): array
    {
        return [
            'homepage-hero' => self::homepage_hero(),
            'landing-page'  => self::landing_page(),
            'seo-titles'    => self::seo_titles(),
            'campaign-page' => self::campaign_page(),
            'price-update'  => self::price_update(),
        ];
    }

    private static function homepage_hero(): Prompt_Body
    {
        return new Prompt_Body(
            intro: "Rewrite the first section (the hero) of my homepage.\n\nWhat I offer and to whom: {{offer}}\nButton link: {{button_link}}",
            steps: [
                'Find the homepage with get-settings (group reading: page_on_front holds its id) and read it with get-page-snapshot and parse-blocks. Tell me what the hero says now: heading, short text, button text and link. If a page builder made the page, stop and tell me.',
                'Write a new heading, short text and button text for it. Keep the same structure. Show me the new text next to the old one and wait for my go.',
                'After my go, change only the hero blocks with update-block. Pass the newest expected_hash each time. Touch no other section.',
            ],
            check: 'Read the page again with parse-blocks and confirm that the new text is there and the other sections are the same as before. Give me the page address.',
            undo: self::UNDO_SESSION,
            undo_level: Undo_Level::Full,
            tools: ['get-settings', 'get-page-snapshot', 'parse-blocks', 'update-block', 'rollback-session', 'rollback-operation'],
            fields: [
                new Prompt_Field('offer', __('What you offer, and to whom', 'wpmcp'), __('Wedding cakes for couples in Leeds', 'wpmcp'), multiline: true),
                new Prompt_Field('button_link', __('Button link', 'wpmcp'), '/contact/', 'keep the link the button has now'),
            ],
            session: 'hero',
        );
    }

    private static function landing_page(): Prompt_Body
    {
        return new Prompt_Body(
            intro: "Build a landing page for one offer, as a draft.\n\nOffer: {{offer}}\nFor: {{audience}}\nButton text and link: {{button}}\nFacts you may use: {{facts}}",
            steps: [
                'Write the page text in the language of my site (get-site-context tells you which). Sections in order: a heading with a short text and the button, three short benefits side by side, three questions with answers, and a closing line with the button again. Use only the facts above. Do not invent reviews, prices or numbers.',
                'Call build-page with dry_run true and fix every problem it lists. The theme prints the page title as the main heading, so start the section headings at level 2.',
                'Call build-page again without dry_run, with status draft. Do not publish the page, and do not change any other page or menu.',
            ],
            check: 'Read the new page with get-page-snapshot and confirm that every section is there, in order, and that both buttons have the right link. Give me the preview address from get-preview-link, and list what you left out because I gave no facts for it.',
            undo: 'Tell me the operation_id from build-page. rollback-operation with it deletes the draft for good, not to the trash. It refuses once the page was edited or published; then I move the page to the trash myself under Pages. Undo only when I ask.',
            undo_level: Undo_Level::Full,
            tools: ['get-site-context', 'build-page', 'get-page-snapshot', 'get-preview-link', 'rollback-operation'],
            fields: [
                new Prompt_Field('offer', __('The offer', 'wpmcp'), __('Free boiler check in October', 'wpmcp')),
                new Prompt_Field('audience', __('Who it is for', 'wpmcp'), __('Home owners in Bristol', 'wpmcp')),
                new Prompt_Field('button', __('Button text and link', 'wpmcp'), 'Book now, /contact/'),
                new Prompt_Field('facts', __('Facts to use', 'wpmcp'), __('Prices, dates, conditions', 'wpmcp'), 'none beyond the lines above', multiline: true),
            ],
            session: 'landing',
        );
    }

    private static function seo_titles(): Prompt_Body
    {
        return new Prompt_Body(
            intro: "Fix weak SEO titles on my published posts.\n\nName to end each title with: {{brand}}",
            steps: [
                'List my published posts with list-posts (status publish, per_page 50) and read the SEO title of each one with get-seo-meta.',
                'Make a table of the posts whose SEO title is missing, used twice or longer than 60 characters. Show the title now and your new title side by side. Change nothing yet.',
                'When I approve the table or some of its rows, set each new title with update-seo-meta. Send only the title. Leave descriptions, keywords, canonical addresses and robots settings alone.',
            ],
            check: 'Read each changed post again with get-seo-meta and give me a list: post, old title, new title, operation_id. Say which posts you did not look at, if there are more than 50.',
            undo: self::UNDO_SESSION,
            undo_level: Undo_Level::Full,
            tools: ['list-posts', 'get-seo-meta', 'update-seo-meta', 'rollback-session', 'rollback-operation'],
            fields: [new Prompt_Field('brand', __('Name at the end of each title', 'wpmcp'), 'North Studio', 'keep the ending my titles have now')],
            needs: [Plugin_Need::Seo],
            session: 'seo-titles',
        );
    }

    private static function campaign_page(): Prompt_Body
    {
        return new Prompt_Body(
            intro: "Change the offer on one published page, then check what visitors get.\n\nPage: {{page}}\nOld text that must go: {{old_text}}\nNew text: {{new_text}}\nButton text and its new link: {{button}}",
            steps: [
                'Find the page with list-posts and read it with get-page-snapshot. Use search-content to find every place that has the old text. If the page is not published or a page builder made it, stop and tell me.',
                'Tell me what you will change and the checks you will run afterwards: the main heading, the old text that must be gone, and the button with its link. Wait for my go.',
                'After my go, read the page with get-post and make only that change with update-post. Pass the content_hash you got as expected_hash.',
            ],
            check: 'Call get-rendered-html once with the post_id, checks_only true and the agreed checks (h1_equals, text_absent, link_equals). Report each one as pass, fail or inconclusive, with its reason. Inconclusive is not a pass. If one is not a pass, stop and tell me what it could mean, such as a cached copy. Do not edit again unless I ask.',
            undo: self::UNDO_SESSION,
            undo_level: Undo_Level::Full,
            tools: ['list-posts', 'get-page-snapshot', 'search-content', 'get-post', 'update-post', 'get-rendered-html', 'rollback-session', 'rollback-operation'],
            fields: [
                new Prompt_Field('page', __('Page name or address', 'wpmcp'), '/summer-sale/'),
                new Prompt_Field('old_text', __('Old text', 'wpmcp'), 'Summer sale'),
                new Prompt_Field('new_text', __('New text', 'wpmcp'), 'Winter sale'),
                new Prompt_Field('button', __('Button text and new link', 'wpmcp'), 'Buy now, /checkout/', 'leave the buttons as they are'),
            ],
            session: 'campaign',
        );
    }

    private static function price_update(): Prompt_Body
    {
        return new Prompt_Body(
            intro: "Change prices in my WooCommerce store.\n\nCategory: {{category}}\nChange: {{change}}",
            steps: [
                'Find the category with list-product-categories and list its products with list-products, page by page. For variable products, list the variations with list-variations.',
                'Show me a table: name, SKU, price now, sale price now, new price, new sale price. Change nothing yet.',
                'When I approve the table, apply it with bulk-update-products, at most 50 items in one call. One failed item must not stop the rest. Report each failure with its reason.',
            ],
            check: 'Read all changed rows again with list-products and list-variations, compare them with the table and list any difference.',
            undo: self::UNDO_SESSION . ' Orders placed in the meantime keep the price the customer paid.',
            undo_level: Undo_Level::Full,
            tools: ['list-product-categories', 'list-products', 'list-variations', 'bulk-update-products', 'rollback-session', 'rollback-operation'],
            fields: [
                new Prompt_Field('category', __('Product category', 'wpmcp'), 'Mugs'),
                new Prompt_Field('change', __('What should change', 'wpmcp'), __('Sale price 15% below the regular price, rounded to .99', 'wpmcp'), multiline: true),
            ],
            needs: [Plugin_Need::WooCommerce],
            session: 'prices',
        );
    }
}
