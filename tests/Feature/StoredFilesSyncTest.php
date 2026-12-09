<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StoredFilesSyncTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/qf-files-' . uniqid();
        mkdir($this->root . '/private/datasets', 0777, true);
        $this->app->useStoragePath($this->root . '-storage');
        @mkdir($this->root . '-storage', 0777, true);
        @symlink($this->root, $this->root . '-storage/app');
        putenv('FILES_IN_DATABASE=true');
    }

    protected function tearDown(): void
    {
        putenv('FILES_IN_DATABASE');
        exec('rm -rf ' . escapeshellarg($this->root) . ' ' . escapeshellarg($this->root . '-storage'));
        parent::tearDown();
    }

    public function test_files_survive_a_wiped_disk(): void
    {
        $binary = random_bytes(5000) . "\0\xff"; // non-UTF-8 content
        file_put_contents($this->root . '/private/datasets/a.csv', "x,y\n1,2\n");
        file_put_contents($this->root . '/private/evidence.bin', $binary);

        $this->artisan('qualiforge:files sync')->assertSuccessful();
        $this->assertSame(2, DB::table('stored_files')->count());

        // Simulate the host wiping its disk on restart.
        exec('rm -rf ' . escapeshellarg($this->root . '/private'));
        $this->assertFileDoesNotExist($this->root . '/private/datasets/a.csv');

        $this->artisan('qualiforge:files restore')->assertSuccessful();
        $this->assertSame("x,y\n1,2\n", file_get_contents($this->root . '/private/datasets/a.csv'));
        $this->assertSame($binary, file_get_contents($this->root . '/private/evidence.bin'));
    }

    public function test_deleted_files_are_removed_and_changes_are_updated(): void
    {
        file_put_contents($this->root . '/private/datasets/a.csv', 'v1');
        file_put_contents($this->root . '/private/datasets/b.csv', 'keep');
        $this->artisan('qualiforge:files sync')->assertSuccessful();

        unlink($this->root . '/private/datasets/a.csv');
        file_put_contents($this->root . '/private/datasets/b.csv', 'changed');
        $this->artisan('qualiforge:files sync')->assertSuccessful();

        $this->assertSame(['private/datasets/b.csv'], DB::table('stored_files')->pluck('path')->all());
        $this->assertSame(base64_encode('changed'), DB::table('stored_files')->value('contents'));
    }

    public function test_traversal_paths_are_never_restored(): void
    {
        DB::table('stored_files')->insert([
            'path' => '../escape.txt', 'size' => 1, 'sha256' => hash('sha256', 'x'),
            'contents' => base64_encode('x'), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('qualiforge:files restore')->assertSuccessful();
        $this->assertFileDoesNotExist(dirname($this->root) . '/escape.txt');
    }

    public function test_disabled_by_default(): void
    {
        putenv('FILES_IN_DATABASE');
        file_put_contents($this->root . '/private/datasets/a.csv', 'x');
        $this->artisan('qualiforge:files sync')->assertSuccessful();
        $this->assertSame(0, DB::table('stored_files')->count());
    }
}
