<?php

namespace WPMCP\Tests\Free\Backup;

use WPMCP\Tools\Backup\Backup_Job_Store;
use WPMCP\Tools\Backup\Run_Backup_Job;
use WPMCP\Tools\Backup\Site_Archive_Builder;
use WPMCP\Tools\Backup\Site_Backup_Dir;

/**
 * Issue #1266: a backup stopped because WPMCP_BACKUP_DIR changed while it
 * ran must not leave its SQL dump, file list or partial archive in the old
 * folder. Under uploads, a dump left there is readable on a server that
 * ignores .htaccess.
 *
 * Cleanup still refuses anything outside a WPMCP backup folder, so a
 * tampered job record cannot delete other files.
 */
class BackupDirChangeCleanupTest extends \WP_UnitTestCase
{
    private string $base = '';
    private string $uploads = '';

    /** @var callable|null */
    private $redirect = null;

    protected function setUp(): void
    {
        parent::setUp();
        delete_option(Backup_Job_Store::OPTION);
        $this->base    = rtrim(get_temp_dir(), '/') . '/wpmcp-1266-' . wp_generate_password(8, false, false);
        $this->uploads = $this->base . '-uploads';
        wp_mkdir_p($this->uploads);
        wp_mkdir_p($this->base);

        $uploads        = $this->uploads;
        $this->redirect = static function (array $dirs) use ($uploads): array {
            $dirs['basedir'] = $uploads;
            $dirs['path']    = $uploads;
            return $dirs;
        };
        add_filter('upload_dir', $this->redirect);
        add_filter('wpmcp_backup_chunked', '__return_true');
        add_filter('wpmcp_backup_step_limits', [ $this, 'limits' ]);
    }

    protected function tearDown(): void
    {
        Site_Backup_Dir::reset_for_tests();
        remove_filter('upload_dir', $this->redirect);
        remove_filter('wpmcp_backup_chunked', '__return_true');
        remove_filter('wpmcp_backup_step_limits', [ $this, 'limits' ]);
        wp_clear_scheduled_hook(Run_Backup_Job::HOOK);
        $this->remove_tree($this->base);
        $this->remove_tree($this->uploads);
        delete_option(Backup_Job_Store::OPTION);
        parent::tearDown();
    }

    /** One unit of work per request, so the test can stop mid-dump. */
    public function limits(array $limits): array
    {
        return array_merge($limits, [ 'seconds' => 0, 'hard_seconds' => null, 'dump_rows' => 1 ]);
    }

    public function test_a_database_backup_stopped_by_setting_the_constant_leaves_nothing_under_uploads(): void
    {
        $old = Site_Backup_Dir::uploads_path();
        $id  = $this->start_mid_dump();
        $this->assertNotSame([], $this->scratch_files($old), 'The dump has started in the uploads folder.');

        Site_Backup_Dir::set_constant_for_tests(true, $this->base);
        $this->assertNotSame($old, Site_Backup_Dir::path());
        $this->drive($id);

        $job = Backup_Job_Store::get($id);
        $this->assertSame('failed', $job['status']);
        $this->assertStringContainsString('not in the current backup folder', (string) $job['error']);
        $this->assertSame([], $this->scratch_files($old), 'No dump, file list or partial archive is left in the old folder.');
        $this->assertSame([], $this->scratch_files(Site_Backup_Dir::path()));
    }

    public function test_a_database_backup_stopped_by_removing_the_constant_leaves_nothing_in_the_old_folder(): void
    {
        Site_Backup_Dir::set_constant_for_tests(true, $this->base);
        $old = Site_Backup_Dir::path();
        $this->assertSame($this->base . '/' . Site_Backup_Dir::DIR_NAME, $old);
        $id = $this->start_mid_dump();
        $this->assertNotSame([], $this->scratch_files($old), 'The dump has started in the constant folder.');

        Site_Backup_Dir::set_constant_for_tests(false);
        $this->assertNotSame($old, Site_Backup_Dir::path());
        $this->drive($id);

        $job = Backup_Job_Store::get($id);
        $this->assertSame('failed', $job['status']);
        $this->assertSame([], $this->scratch_files($old), 'No dump, file list or partial archive is left in the old folder.');
        $this->assertSame([], $this->scratch_files(Site_Backup_Dir::path()));
    }

    public function test_a_cancel_after_the_folder_changed_removes_the_old_scratch_files(): void
    {
        $old = Site_Backup_Dir::uploads_path();
        $id  = $this->start_mid_dump();
        Site_Backup_Dir::set_constant_for_tests(true, $this->base);

        Site_Archive_Builder::discard_partial(Backup_Job_Store::get($id)['progress']);

        $this->assertSame([], $this->scratch_files($old));
    }

    /**
     * A tampered record cannot reach a file outside a WPMCP backup folder,
     * nor a file inside one that is not a backup's scratch file.
     */
    public function test_cleanup_still_refuses_paths_outside_a_backup_folder(): void
    {
        $outside = $this->base . '/elsewhere';
        wp_mkdir_p($outside);
        $kept = [
            $outside . '/db-abcdefghijkl.sql',
            $outside . '/wpmcp-list-abcdefghijkl.jsonl',
            $this->uploads . '/wpmcp-database-20261126-171715-IzwOwVAh.zip.part',
        ];
        // A folder with the backup folder's name, but not one WPMCP uses,
        // holding files that do not look like a backup's scratch files.
        $lookalike = $this->base . '/other/' . Site_Backup_Dir::DIR_NAME;
        wp_mkdir_p($lookalike);
        $kept[] = $lookalike . '/notes.sql';
        $kept[] = $lookalike . '/wpmcp-list-abc.txt';
        foreach ($kept as $file) {
            file_put_contents($file, 'keep me');
        }

        Site_Archive_Builder::discard_partial([
            'scratch_file' => $kept[0],
            'list_file'    => $kept[1],
            'partial_file' => $kept[2],
        ]);
        Site_Archive_Builder::discard_partial([
            'scratch_file' => $kept[3],
            'list_file'    => $kept[4],
        ]);

        foreach ($kept as $file) {
            $this->assertFileExists($file);
        }
    }

    /** Queue a database backup and run its first step: the dump is on disk. */
    private function start_mid_dump(): int
    {
        // One row per step: the dump is far from finished after the first.
        $job = Backup_Job_Store::create('database', 'all');
        $id  = (int) $job['id'];
        wp_clear_scheduled_hook(Run_Backup_Job::HOOK, [ $id ]);
        ( new Run_Backup_Job() )->handle_scheduled($id);
        $job = Backup_Job_Store::get($id);
        $this->assertSame('running', $job['status'], (string) ( $job['error'] ?? '' ));
        $this->assertSame('dump', $job['build']['phase'] ?? null);

        return $id;
    }

    private function drive(int $id): void
    {
        for ($i = 0; $i < 20; $i++) {
            wp_clear_scheduled_hook(Run_Backup_Job::HOOK, [ $id ]);
            ( new Run_Backup_Job() )->handle_scheduled($id);
            if (! in_array(Backup_Job_Store::get($id)['status'], [ 'queued', 'running' ], true)) {
                return;
            }
        }
        $this->fail('The job did not stop.');
    }

    /** @return string[] the scratch files of a build in $dir */
    private function scratch_files(string $dir): array
    {
        $found = [];
        foreach ([ 'db-*.sql', 'wpmcp-list-*', 'wpmcp-dirs-*', '*.zip.part', '*.zip.part.*' ] as $pattern) {
            $found = array_merge($found, glob($dir . '/' . $pattern) ?: []);
        }

        return array_map('basename', $found);
    }

    private function remove_tree(string $dir): void
    {
        if ('' === $dir || ! is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
