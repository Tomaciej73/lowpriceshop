<?php

namespace Tests\Feature\Diagnostics;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

class LogRetentionTest extends TestCase
{
    use RefreshDatabase;

    private string $originalStorage;
    private string $temporaryStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalStorage = storage_path();
        $this->temporaryStorage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cenowiec-retention-'.Str::uuid();
        app()->useStoragePath($this->temporaryStorage);
        File::ensureDirectoryExists(storage_path('logs'));
        config(['diagnostics.file_retention_days' => 14]);
        Log::spy();
    }

    protected function tearDown(): void
    {
        app()->useStoragePath($this->originalStorage);
        File::deleteDirectory($this->temporaryStorage);
        parent::tearDown();
    }

    private function logFile(string $name, int $age): string
    {
        $path = storage_path('logs/'.$name);
        File::put($path, 'Przykładowy wpis diagnostyczny.');
        touch($path, now()->subDays($age)->getTimestamp());
        return $path;
    }

    public function test_only_expired_laravel_files_are_removed_and_other_files_and_links_remain(): void
    {
        $old = $this->logFile('laravel-2025-01-01.log', 15);
        $legacy = $this->logFile('laravel.log', 20);
        $recent = $this->logFile('laravel-2025-01-02.log', 1);
        $other = $this->logFile('user-export.log', 20);
        $link = storage_path('logs/laravel-2025-01-03.log');
        symlink($other, $link);

        $this->artisan('cenowiec:prune-log-files')->expectsOutputToContain('Usunięto: 2')->assertSuccessful();
        $this->assertFileDoesNotExist($old);
        $this->assertFileDoesNotExist($legacy);
        $this->assertFileExists($recent);
        $this->assertFileExists($other);
        $this->assertTrue(is_link($link));
        Log::shouldHaveReceived('info')->once();
    }

    public function test_dry_run_reports_expired_files_without_deleting_them(): void
    {
        $old = $this->logFile('laravel.log', 20);
        $this->artisan('cenowiec:prune-log-files', ['--dry-run' => true])
            ->expectsOutputToContain('Do usunięcia: 1')->assertSuccessful();
        $this->assertFileExists($old);
        Log::shouldNotHaveReceived('info');
    }

    public function test_invalid_retention_does_not_remove_anything(): void
    {
        $old = $this->logFile('laravel.log', 20);
        config(['diagnostics.file_retention_days' => 0]);
        $this->artisan('cenowiec:prune-log-files')->expectsOutputToContain('LOG_DAILY_DAYS')->assertFailed();
        $this->assertFileExists($old);
    }
}
