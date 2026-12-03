<?php

namespace WPMCP\Tests\Free\Privacy;

use WPMCP\Integrations\WS_Form_Pack;
use WPMCP\Privacy\Masking;

/**
 * The shared list/export masking rule (#708, #866 and the list masking audit).
 */
class MaskingTest extends \WP_UnitTestCase
{
    public function test_an_email_keeps_its_first_character_and_domain(): void
    {
        $this->assertSame('j***@example.com', Masking::value('jane.doe@example.com'));
        $this->assertSame('j***@example.com', Masking::email(' jane.doe@example.com '));
    }

    public function test_other_text_keeps_its_first_character(): void
    {
        $this->assertSame('J***', Masking::value('Jane Doe'));
        $this->assertSame('2***', Masking::value('203.0.113.7'));
        $this->assertSame('É***', Masking::value('Émile'));
    }

    public function test_arrays_mask_item_by_item_and_empty_values_stay(): void
    {
        $this->assertSame([ 'a' => 'J***', 'b' => [ 'x***@y.test' ], 'c' => '', 'd' => null, 'e' => false ], Masking::value([ 'a' => 'Jane', 'b' => [ 'xx@y.test' ], 'c' => '', 'd' => null, 'e' => false ]));
    }

    public function test_keys_masks_only_the_named_keys(): void
    {
        $this->assertSame([ 'id' => 7, 'email' => 'j***@e.test', 'name' => 'J***' ], Masking::keys([ 'id' => 7, 'email' => 'jane@e.test', 'name' => 'Jane' ], [ 'email', 'name', 'absent' ]));
    }

    public function test_the_ws_form_helper_is_the_shared_rule(): void
    {
        $this->assertSame(Masking::value('jane@e.test'), WS_Form_Pack::mask('jane@e.test'));
    }

    /**
     * Issue #1352: [ name, text, expected ]. The name is masked where it is
     * a word of its own.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function names_on_their_own(): array
    {
        return [
            'the whole text'                  => [ 'admin', 'admin', 'a***' ],
            'in a sentence'                   => [ 'admin', 'Changed the role of user admin to editor.', 'Changed the role of user a*** to editor.' ],
            'before a full stop'              => [ 'admin', 'Deleted by admin.', 'Deleted by a***.' ],
            'before other punctuation'        => [ 'admin', 'admin, admin: admin; admin! admin?', 'a***, a***: a***; a***! a***?' ],
            'in quotes and brackets'          => [ 'admin', '"admin" \'admin\' (admin) [admin] <admin>', '"a***" \'a***\' (a***) [a***] <a***>' ],
            'in typographic quotes'           => [ 'admin', "\u{201C}admin\u{201D}", "\u{201C}a***\u{201D}" ],
            'possessive'                      => [ 'admin', "admin's profile", "a***'s profile" ],
            'at line start and line end'      => [ 'admin', "admin\nby admin\nadmin", "a***\nby a***\na***" ],
            'after a label'                   => [ 'admin', 'Username: admin, user=admin', 'Username: a***, user=a***' ],
            'a mention'                       => [ 'admin', 'cc @admin', 'cc @a***' ],
            'before an @ that is no address'  => [ 'admin', 'admin@localhost', 'a***@localhost' ],
            'twice in one text'               => [ 'admin', 'admin and admin', 'a*** and a***' ],
            'against text that is not ASCII'  => [ 'admin', "\u{30E6}\u{30FC}\u{30B6}\u{30FC}admin\u{304C}\u{30ED}\u{30B0}\u{30A4}\u{30F3}", "\u{30E6}\u{30FC}\u{30B6}\u{30FC}a***\u{304C}\u{30ED}\u{30B0}\u{30A4}\u{30F3}" ],
            'after a link'                    => [ 'admin', "See https://example.org/wp-admin/ admin\nProfile: http://example.org/wp-admin/user-edit.php?user_id=1\nadmin", "See https://example.org/wp-admin/ a***\nProfile: http://example.org/wp-admin/user-edit.php?user_id=1\na***" ],
            'beside a link, a word, an email' => [ 'admin', 'admin opened https://example.org/wp-admin/admin.php?page=admin (administrator), mail admin@example.com', 'a*** opened https://example.org/wp-admin/admin.php?page=admin (administrator), mail admin@example.com' ],
            'a name with a dot'               => [ 'jane.doe', 'Login jane.doe failed.', 'Login j*** failed.' ],
            'a name of two words'             => [ 'John Smith', 'Edited by John Smith, twice', 'Edited by J***, twice' ],
            'a name that is not ASCII'        => [ "\u{00C9}mile", "par \u{00C9}mile.", "par \u{00C9}***." ],
            'a login that is an email'        => [ 'jane@example.com', 'Login jane@example.com failed.', 'Login j***@example.com failed.' ],
        ];
    }

    /**
     * @dataProvider names_on_their_own
     */
    public function test_name_in_text_masks_a_name_that_stands_on_its_own(string $name, string $text, string $expected): void
    {
        $this->assertSame($expected, Masking::name_in_text($text, $name));
    }

    /**
     * Issue #1352: [ name, text ]. The name is only a run of letters inside
     * a link, a path, a file or host name, an email address or a longer
     * word, so the text comes back as it went in.
     *
     * @return array<string, array{string, string}>
     */
    public static function names_inside_longer_strings(): array
    {
        return [
            'the reported link'              => [ 'admin', 'View plugin information: https://your-site/wp-admin/plugin-install.php?tab=plugin-information&plugin=events-manager&TB_iframe=true' ],
            'every part of a link'           => [ 'admin', 'https://example.org/admin/?page=admin&user=admin#admin' ],
            'a multisite admin link'         => [ 'network', 'https://example.org/wp-admin/network/plugin-install.php' ],
            'a login that is a link scheme'  => [ 'http', 'http://example.org/' ],
            'paths, hyphens and underscores' => [ 'admin', 'wp-admin/admin-ajax.php and admin_url() and network_admin' ],
            'a file path'                    => [ 'admin', '/home/admin/public_html/wp-content/plugins/admin/admin.php' ],
            'a Windows path'                 => [ 'admin', 'C:\\Users\\admin\\site' ],
            'host names'                     => [ 'admin', 'admin.example.com and www.admin.org' ],
            'a longer word'                  => [ 'admin', 'Previous role: administrator' ],
            'a word that ends with it'       => [ 'ada', 'Canada trip' ],
            'a word that holds it'           => [ 'info', 'View plugin information' ],
            'other logins and slugs'         => [ 'admin', 'admin2 and superadmin and admin-two and sub_admin' ],
            'another case'                   => [ 'admin', 'Admin Columns by ADMIN' ],
            'a longer name'                  => [ 'John Smith', 'John Smithson' ],
            'the domain of an email'         => [ 'admin', 'bob@admin.example.com' ],
            'an email, left for its mask'    => [ 'admin', 'admin@example.com' ],
            'a tag in an email'              => [ 'shop', 'jane+shop@example.com' ],
        ];
    }

    /**
     * @dataProvider names_inside_longer_strings
     */
    public function test_name_in_text_leaves_links_paths_addresses_and_longer_words(string $name, string $text): void
    {
        $this->assertSame($text, Masking::name_in_text($text, $name));
    }

    /** Issue #1352: the name is matched as written, whatever characters it has, and odd input never errors. */
    public function test_name_in_text_edge_inputs(): void
    {
        $this->assertSame('by admin', Masking::name_in_text('by admin', ''), 'no name, nothing to mask');
        $this->assertSame('', Masking::name_in_text('', 'admin'));

        $this->assertSame('a*** and aXb', Masking::name_in_text('a.b and aXb', 'a.b'), 'a dot in a name is a dot');
        $this->assertSame('by a*** now', Masking::name_in_text('by a~b now', 'a~b'));
        $this->assertSame('by c*** now', Masking::name_in_text('by c$1\\d now', 'c$1\\d'), 'a name is never read as a pattern or a replacement');
        $this->assertSame('by (*** now', Masking::name_in_text('by (a|b)+ now', '(a|b)+'));

        $this->assertSame("\xC3 a*** wp-admin", Masking::name_in_text("\xC3 admin wp-admin", 'admin'), 'text that is not valid UTF-8 is still masked, never emptied');

        // A link written with raw non-ASCII letters stops being a link at the
        // first of them. wp-admin still survives as a hyphenated word, and
        // what follows is masked like any other text (in doubt, mask).
        $this->assertSame("https://m\u{00FC}nchen.example/wp-admin/admin.php by a***", Masking::name_in_text("https://m\u{00FC}nchen.example/wp-admin/admin.php by admin", 'admin'));
        $this->assertSame("https://m\u{00FC}nchen.example/wp-admin/?page=a***", Masking::name_in_text("https://m\u{00FC}nchen.example/wp-admin/?page=admin", 'admin'));
    }
}
