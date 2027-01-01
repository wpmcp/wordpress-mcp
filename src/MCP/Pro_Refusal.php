<?php

namespace WPMCP\MCP;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The sentence a free install answers with when an AI client asks for a
 * Pro-only tool, skill or ability.
 *
 * The moment a free user asks the agent for something Pro does is the
 * strongest upgrade trigger after the admin banner, so the refusal names
 * the plan and carries the same offer the banner does
 * (Pro_Banner::current_offer: the dated lifetime offer inside its window,
 * the plain upgrade link outside it), with tool-refusal as the screen
 * (utm_content inside the campaign window, utm_medium outside it, see
 * Admin\Promotions::utm()) so the pricing page can tell the two apart.
 * The copy is one plain sentence pair an AI client can relay verbatim.
 *
 * The directory flavor strips Pro_Banner (scripts/flavors/wporg/policy.php),
 * so this class is guarded on it and falls back to a sentence with no link,
 * no coupon and no upgrade copy, which keeps that build clear of the
 * compliance Admin_Nag_Rule phrases.
 * @api pro
 */
final class Pro_Refusal
{
    /** @api pro */
    public const MEDIUM = 'tool-refusal';

    /**
     * @param string $subject What was asked for, as the start of a sentence:
     *                        'This tool', 'The skill "x"', 'Settings sync'.
     * @api pro
     */
    public static function message(string $subject): string
    {
        $subject = trim($subject);
        if ('' === $subject) {
            $subject = 'This tool';
        }

        $offer = self::offer();
        if (null === $offer) {
            return sprintf('%s is part of WPMCP Pro and is not available on this install.', $subject);
        }

        return sprintf('%s is part of WPMCP Pro.', $subject) . self::pitch($offer, 'Upgrade');
    }

    /**
     * The upgrade sentence alone, for a refusal that already says what is
     * missing (Registrar::pro_required), from pitch(), with a leading
     * space, or '' when this build carries no offer.
     * @api pro
     */
    public static function upgrade_sentence(): string
    {
        $offer = self::offer();
        if (null === $offer) {
            return '';
        }

        return self::pitch($offer, 'Or upgrade');
    }

    /**
     * One sentence with the link, with a leading space: the lifetime offer
     * ("Until <last day>, Pro for unlimited sites is $<price> once, for
     * life, with code <code>: <url>", all from Admin\Promotions) or the
     * plain one ("<lead> at <url>", plus "(code X takes N% off)." while a
     * coupon runs). The URL ends the plain sentence with no full stop, so a
     * client never makes the stop part of the link.
     *
     * @param array{kind: string, coupon: string, url: string, percent: int, price: int, ends: int} $offer
     */
    private static function pitch(array $offer, string $lead): string
    {
        if ('lifetime' === $offer['kind']) {
            return sprintf(
                ' Until %s, Pro for unlimited sites is $%d once, for life, with code %s: %s',
                gmdate('M j', $offer['ends']),
                $offer['price'],
                $offer['coupon'],
                $offer['url']
            );
        }

        if ('' === $offer['coupon']) {
            return sprintf(' %s at %s', $lead, $offer['url']);
        }

        return sprintf(' %s at %s (code %s takes %d%% off).', $lead, $offer['url'], $offer['coupon'], $offer['percent']);
    }

    /**
     * The upgrade link alone, for a refusal's data, or null when this build carries no offer.
     *
     * @api pro
     */
    public static function upgrade_url(): ?string
    {
        $offer = self::offer();

        return null === $offer ? null : $offer['url'];
    }

    /** @return array{kind: string, coupon: string, url: string, percent: int, price: int, ends: int}|null */
    private static function offer(): ?array
    {
        $banner = '\\WPMCP\\Admin\\Pro_Banner';
        if (! class_exists($banner)) {
            return null;
        }

        return $banner::current_offer(self::MEDIUM);
    }
}
