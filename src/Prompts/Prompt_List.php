<?php

declare(strict_types=1);

namespace WPMCP\Prompts;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The name and one-line summary of every prompt, in screen order. Names
 * only: the text of a prompt that is not a free sample is never here.
 */
final class Prompt_List
{
    /** @return array<string, array{Prompt_Group, string, string}> id => [group, title, summary] */
    public static function entries(): array
    {
        return self::pages() + self::content() + self::store() + self::translation() + self::health();
    }

    /** @return array<string, array{Prompt_Group, string, string}> */
    private static function pages(): array
    {
        $group = Prompt_Group::Pages;

        return [
            'homepage-hero'    => [$group, __('Rewrite the top of your homepage', 'wpmcp'), __('New heading, short text and button for the first section. You approve the text first.', 'wpmcp')],
            'landing-page'     => [$group, __('Landing page for one offer', 'wpmcp'), __('A draft page with benefits, questions and answers, and one clear button.', 'wpmcp')],
            'page-dental'      => [$group, __('Dental clinic homepage', 'wpmcp'), __('Treatments, first visit, opening hours and a call button.', 'wpmcp')],
            'page-bakery'      => [$group, __('Bakery or cafe homepage', 'wpmcp'), __('What you bake, opening hours, how to order and how to find you.', 'wpmcp')],
            'page-restaurant'  => [$group, __('Restaurant homepage', 'wpmcp'), __('The food, sample dishes, hours and how to book a table.', 'wpmcp')],
            'page-plumber'     => [$group, __('Plumber or home repair page', 'wpmcp'), __('Jobs you do, areas you cover, how a visit works and a call button.', 'wpmcp')],
            'page-law-firm'    => [$group, __('Law firm homepage', 'wpmcp'), __('Areas of practice, the first meeting and contact, without promises of results.', 'wpmcp')],
            'page-salon'       => [$group, __('Hair or beauty salon page', 'wpmcp'), __('Services with prices, the team, hours and booking.', 'wpmcp')],
            'page-gym'         => [$group, __('Gym or personal trainer page', 'wpmcp'), __('Classes or coaching, who it suits, prices and a first session.', 'wpmcp')],
            'page-accountant'  => [$group, __('Accountant or bookkeeper page', 'wpmcp'), __('Services, who you work with, how you start and contact.', 'wpmcp')],
            'page-shop'        => [$group, __('Local shop page', 'wpmcp'), __('What you sell, why people come, hours and directions.', 'wpmcp')],
            'page-event'       => [$group, __('Event or conference page', 'wpmcp'), __('Date, place, programme, speakers and tickets.', 'wpmcp')],
        ];
    }

    /** @return array<string, array{Prompt_Group, string, string}> */
    private static function content(): array
    {
        $group = Prompt_Group::Content;

        return [
            'seo-titles'        => [$group, __('Fix weak SEO titles', 'wpmcp'), __('Finds missing, repeated and too long titles, and fixes the ones you approve.', 'wpmcp')],
            'campaign-page'     => [$group, __('Change a campaign page and check it', 'wpmcp'), __('Swaps the old offer for the new one, then checks what visitors get.', 'wpmcp')],
            'meta-descriptions' => [$group, __('Write missing meta descriptions', 'wpmcp'), __('One short description for each page that has none.', 'wpmcp')],
            'replace-text'      => [$group, __('Replace a phrase across the site', 'wpmcp'), __('An old phone number, name or address, changed everywhere after a preview.', 'wpmcp')],
            'broken-links'      => [$group, __('Find and fix broken links', 'wpmcp'), __('Lists dead links inside your site and fixes the ones you approve.', 'wpmcp')],
            'orphan-posts'      => [$group, __('Link to forgotten posts', 'wpmcp'), __('Finds posts nothing links to and adds links from related posts.', 'wpmcp')],
            'refresh-post'      => [$group, __('Refresh an old article', 'wpmcp'), __('Updates a hidden copy. The live article changes only when you say so.', 'wpmcp')],
        ];
    }

    /** @return array<string, array{Prompt_Group, string, string}> */
    private static function store(): array
    {
        $group = Prompt_Group::Store;

        return [
            'price-update'         => [$group, __('Change prices in one category', 'wpmcp'), __('Shows old and new prices first, then changes them in one batch.', 'wpmcp')],
            'stock-delivery'       => [$group, __('Book in a stock delivery', 'wpmcp'), __('Adds what arrived to the stock numbers of the matching products.', 'wpmcp')],
            'product-descriptions' => [$group, __('Write missing product descriptions', 'wpmcp'), __('Uses only facts the product already has, and lists what it does not know.', 'wpmcp')],
            'end-sale'             => [$group, __('End a sale', 'wpmcp'), __('Removes the sale price from a category and leaves the regular price.', 'wpmcp')],
            'new-products'         => [$group, __('Add new products as drafts', 'wpmcp'), __('Turns your list into draft products for you to check and publish.', 'wpmcp')],
            'sales-report'         => [$group, __('Sales report in plain words', 'wpmcp'), __('Compares two periods, top products, open orders and low stock.', 'wpmcp')],
        ];
    }

    /** @return array<string, array{Prompt_Group, string, string}> */
    private static function translation(): array
    {
        $group = Prompt_Group::Translation;

        return [
            'translation-gaps' => [$group, __('Find pages without a translation', 'wpmcp'), __('A list of what is missing in each language.', 'wpmcp')],
            'translate-page'   => [$group, __('Translate one page', 'wpmcp'), __('A linked draft in the other language, with the same layout.', 'wpmcp')],
            'library-alt-text' => [$group, __('Describe images in the Media Library', 'wpmcp'), __('Writes missing alt text for the images you approve.', 'wpmcp')],
            'page-alt-text'    => [$group, __('Fix image descriptions on one page', 'wpmcp'), __('Adds missing alt text on the page and scans it again.', 'wpmcp')],
            'unused-images'    => [$group, __('Find images nothing uses', 'wpmcp'), __('A list with sizes. Nothing is deleted.', 'wpmcp')],
        ];
    }

    /** @return array<string, array{Prompt_Group, string, string}> */
    private static function health(): array
    {
        $group = Prompt_Group::Health;

        return [
            'security-check' => [$group, __('Security check in plain words', 'wpmcp'), __('Scans the site and ranks what to fix first.', 'wpmcp')],
            'health-check'   => [$group, __('Monthly site check', 'wpmcp'), __('Site Health, waiting updates, scheduled tasks and recent errors.', 'wpmcp')],
            'plugin-updates' => [$group, __('Update plugins with a way back', 'wpmcp'), __('Backs up first, updates a few at a time and checks the site.', 'wpmcp')],
            'admin-review'   => [$group, __('Review who can get in', 'wpmcp'), __('Lists administrators and their application passwords.', 'wpmcp')],
            'speed-check'    => [$group, __('Speed check', 'wpmcp'), __('Ranks what slows the site down, then clears the caches if you agree.', 'wpmcp')],
        ];
    }
}
