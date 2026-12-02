<?php

declare(strict_types=1);

namespace WPMCP\Tests\Free\Safety\Kses;

use WPMCP\Safety\Snapshot_Store;
use WPMCP\Tools\Content\Update_Post;
use WPMCP\Tools\Media\Update_Media;

/**
 * Issue #1262: update-post's excerpt and update-media's caption report the
 * markup the save removes the way content and description writes do since
 * #1243, with sanitized:true and a removed list, for a user without
 * unfiltered_html (a site administrator on a network, an administrator the
 * capability was taken from on a single site). A value stored as sent
 * carries no sanitized key.
 */
final class ExcerptCaptionKsesTest extends \WP_UnitTestCase
{
    use Without_Unfiltered_Html;

    private const EXCERPT = 'Hello <span onmouseover="alert(1)">hover</span><script>alert(2)</script> end';

    private const CAPTION = 'Clean caption.<script>alert(3)</script><b onmouseover="alert(4)">hover</b>';

    protected function setUp(): void
    {
        parent::setUp();
        Snapshot_Store::install();
    }

    public function test_update_post_reports_what_kses_removed_from_the_excerpt(): void
    {
        $id = self::factory()->post->create([ 'post_status' => 'draft', 'post_excerpt' => 'Plain excerpt.' ]);
        $this->log_in_without_unfiltered_html();

        $out = (new Update_Post())->handle([ 'post_id' => $id, 'excerpt' => self::EXCERPT ]);

        $this->assertTrue($out['sanitized'] ?? false, (string) wp_json_encode($out));
        $this->assertContains('<script> element', $out['removed']);
        $this->assertContains('onmouseover attribute on <span>', $out['removed']);
        $this->assertStringNotContainsString('<script', get_post($id)->post_excerpt);
        $this->assertStringNotContainsString('onmouseover', get_post($id)->post_excerpt);
    }

    public function test_an_excerpt_stored_as_sent_reports_nothing(): void
    {
        $id = self::factory()->post->create([ 'post_status' => 'draft', 'post_excerpt' => 'Plain excerpt.' ]);
        $this->log_in_without_unfiltered_html();

        $out = (new Update_Post())->handle([ 'post_id' => $id, 'excerpt' => 'A <strong>safe</strong> excerpt &amp; more' ]);

        $this->assertArrayNotHasKey('sanitized', $out);
        $this->assertArrayNotHasKey('removed', $out);
    }

    public function test_content_and_excerpt_report_one_merged_list(): void
    {
        $id = self::factory()->post->create([ 'post_status' => 'draft' ]);
        $this->log_in_without_unfiltered_html();

        $out = (new Update_Post())->handle([
            'post_id' => $id,
            'content' => '<p>Hi <a href="#" onclick="alert(1)">x</a></p><script>alert(2)</script>',
            'excerpt' => self::EXCERPT,
        ]);

        $this->assertTrue($out['sanitized'] ?? false);
        $this->assertContains('onclick attribute on <a>', $out['removed']);
        $this->assertContains('onmouseover attribute on <span>', $out['removed']);
        $this->assertSame(array_values(array_unique($out['removed'])), $out['removed'], 'Each entry once.');
    }

    public function test_update_media_reports_what_the_caption_lost(): void
    {
        $id = self::factory()->attachment->create_object('photo-1262.jpg', 0, [ 'post_mime_type' => 'image/jpeg', 'post_excerpt' => 'Clean caption.' ]);
        $this->log_in_without_unfiltered_html();

        $out = (new Update_Media())->handle([ 'media_id' => $id, 'caption' => self::CAPTION ]);

        $this->assertSame([ 'caption' ], $out['updated']);
        $this->assertTrue($out['sanitized'] ?? false, (string) wp_json_encode($out));
        $this->assertContains('<script> element', $out['removed']);
        // The caption keeps no tags at all, so the <b> goes with its handler.
        $this->assertContains('<b> element', $out['removed']);
        $this->assertSame('Clean caption.hover', get_post($id)->post_excerpt);
    }

    public function test_a_caption_stored_as_sent_reports_nothing(): void
    {
        $id = self::factory()->attachment->create_object('photo-1262b.jpg', 0, [ 'post_mime_type' => 'image/jpeg' ]);
        $this->log_in_without_unfiltered_html();

        $out = (new Update_Media())->handle([ 'media_id' => $id, 'caption' => 'A plain caption & more.' ]);

        $this->assertArrayNotHasKey('sanitized', $out);
        $this->assertArrayNotHasKey('removed', $out);
    }

    public function test_a_caption_and_description_report_one_merged_list(): void
    {
        $id = self::factory()->attachment->create_object('photo-1262c.jpg', 0, [ 'post_mime_type' => 'image/jpeg' ]);
        $this->log_in_without_unfiltered_html();

        $out = (new Update_Media())->handle([
            'media_id'    => $id,
            'caption'     => self::CAPTION,
            'description' => 'Desc <a href="#" onclick="alert(5)">x</a>',
        ]);

        $this->assertTrue($out['sanitized'] ?? false);
        $this->assertContains('onclick attribute on <a>', $out['removed']);
        $this->assertContains('<b> element', $out['removed']);
    }
}
