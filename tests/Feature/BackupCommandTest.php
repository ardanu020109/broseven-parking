<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BackupCommandTest extends TestCase
{
    private const DUMP = "-- MySQL dump\nCREATE TABLE contoh (id int);\nINSERT INTO contoh VALUES (1);\n-- Dump completed on 2026-12-04 02:00:00\n";

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-04 02:00:00'));

        config([
            'database.connections.mysql.username' => 'broseven',
            'database.connections.mysql.password' => 'rahasia"unik\\123',
            'database.connections.mysql.host' => '127.0.0.1',
            'database.connections.mysql.database' => 'broseven_parking',
            'deployment.backup.mysqldump' => 'mysqldump',
            'deployment.backup.mysqldump_args' => '',
            'deployment.backup.keep' => 14,
        ]);
    }

    /** Menirukan mysqldump: menulis berkas pada --result-file dan melaporkan sukses. */
    private function fakeDump(string $content = self::DUMP, ?array &$seen = null): void
    {
        Process::fake(function ($process) use ($content, &$seen) {
            $command = (array) $process->command;
            $seen = ['command' => $command];

            $cnf = collect($command)->first(fn ($arg) => str_starts_with((string) $arg, '--defaults-extra-file='));
            $result = collect($command)->first(fn ($arg) => str_starts_with((string) $arg, '--result-file='));

            $seen['cnf'] = file_get_contents(substr($cnf, strlen('--defaults-extra-file=')));
            file_put_contents(substr($result, strlen('--result-file=')), $content);

            return Process::result(output: '', errorOutput: '', exitCode: 0);
        });
    }

    /** @return array<int, string> */
    private function backups(): array
    {
        return collect(Storage::disk('local')->allFiles('backups'))->sort()->values()->all();
    }

    public function test_it_writes_a_compressed_dump_and_cleans_up_after_itself(): void
    {
        $seen = null;
        $this->fakeDump(self::DUMP, $seen);

        $this->artisan('broseven:backup')->assertSuccessful();

        $files = $this->backups();

        $this->assertSame(['backups/broseven-20261204-020000.sql.gz'], $files);
        $this->assertSame(self::DUMP, gzdecode(Storage::disk('local')->get($files[0])));

        // Kata sandi hanya ada di berkas opsi sementara, tidak di baris perintah.
        $this->assertStringNotContainsString('rahasia', implode(' ', $seen['command']));
        $this->assertStringContainsString('password="rahasia\\"unik\\\\123"', $seen['cnf']);
        $this->assertStringContainsString('user="broseven"', $seen['cnf']);

        $this->assertSame('mysqldump', $seen['command'][0]);
        $this->assertStringStartsWith('--defaults-extra-file=', $seen['command'][1], 'Opsi berkas kredensial harus menjadi argumen pertama.');
        $this->assertContains('--single-transaction', $seen['command']);
        $this->assertSame('broseven_parking', end($seen['command']));

        // Tidak ada berkas sementara yang tersisa (dump mentah dan kredensial).
        $this->assertSame([], array_values(array_filter($files, fn ($f) => str_contains($f, '.dump-') || str_contains($f, '.client-') || str_ends_with($f, '.part'))));
        $this->assertSame(
            [],
            array_values(array_filter(scandir(Storage::disk('local')->path('backups')), fn ($f) => $f !== '.' && $f !== '..' && ! str_starts_with($f, 'broseven-')))
        );
    }

    public function test_only_the_newest_backups_are_kept(): void
    {
        foreach (['20260101-000001', '20260102-000001', '20260103-000001', '20260104-000001', '20260105-000001'] as $stamp) {
            Storage::disk('local')->put("backups/broseven-{$stamp}.sql.gz", 'lama');
        }

        Storage::disk('local')->put('backups/catatan-saya.txt', 'bukan cadangan');

        $this->fakeDump();

        $this->artisan('broseven:backup', ['--keep' => 3])->assertSuccessful();

        $this->assertSame([
            'backups/broseven-20260104-000001.sql.gz',
            'backups/broseven-20260105-000001.sql.gz',
            'backups/broseven-20261204-020000.sql.gz',
            'backups/catatan-saya.txt',
        ], $this->backups());
    }

    public function test_a_failing_dump_leaves_no_backup_behind(): void
    {
        Process::fake(fn () => Process::result(output: '', errorOutput: 'mysqldump: Got error: 1045: Access denied', exitCode: 2));

        $this->artisan('broseven:backup')->assertFailed();

        $this->assertSame([], $this->backups());
    }

    public function test_a_truncated_dump_is_rejected(): void
    {
        $this->fakeDump("-- MySQL dump\nCREATE TABLE contoh (id int);\n");

        $this->artisan('broseven:backup')->assertFailed();

        $this->assertSame([], $this->backups());
    }

    public function test_only_mysql_and_mariadb_are_supported(): void
    {
        config(['database.connections.mysql.driver' => 'sqlite']);

        Process::fake();

        $this->artisan('broseven:backup')->assertFailed();

        Process::assertNothingRan();
    }

    public function test_extra_arguments_are_passed_only_when_they_are_safe(): void
    {
        $seen = null;
        $this->fakeDump(self::DUMP, $seen);
        config(['deployment.backup.mysqldump_args' => '--no-tablespaces']);

        $this->artisan('broseven:backup')->assertSuccessful();

        $this->assertContains('--no-tablespaces', $seen['command']);

        Process::fake();
        config(['deployment.backup.mysqldump_args' => '--x; calc.exe']);

        $this->artisan('broseven:backup')->assertFailed();

        Process::assertNothingRan();
    }
}
