<?php

namespace Tests\Concerns;

use RuntimeException;

/**
 * Menjalankan beberapa proses PHP terpisah secara serentak, menyerupai beberapa
 * karyawan yang bertransaksi bersamaan. Setiap proses punya koneksi database sendiri.
 */
trait RunsParallelWorkers
{
    /**
     * @param  string  $script  path skrip pekerja
     * @param  array<int, array<int, string|int>>  $argumentSets  argumen tambahan untuk tiap pekerja
     * @return array<int, array<mixed>> hasil JSON dari tiap pekerja
     */
    protected function runWorkers(string $script, array $argumentSets): array
    {
        // Semua pekerja menunggu sampai waktu ini agar benar-benar serentak.
        $startAt = sprintf('%.4F', microtime(true) + 4.0);
        $env = $this->workerEnvironment();

        $processes = [];

        foreach ($argumentSets as $arguments) {
            $command = array_merge([PHP_BINARY, $script, $startAt], array_map('strval', $arguments));

            $process = proc_open(
                $command,
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                base_path(),
                $env
            );

            if (! is_resource($process)) {
                throw new RuntimeException('Gagal menjalankan proses pekerja.');
            }

            fclose($pipes[0]);
            $processes[] = [$process, $pipes];
        }

        $results = [];

        foreach ($processes as $index => [$process, $pipes]) {
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);

            fclose($pipes[1]);
            fclose($pipes[2]);

            $code = proc_close($process);

            $this->assertSame(0, $code, "Pekerja #{$index} gagal (kode {$code}). STDERR: {$stderr} STDOUT: {$stdout}");

            $lines = array_values(array_filter(array_map('trim', explode("\n", $stdout)), 'strlen'));
            $decoded = json_decode((string) end($lines), true);

            $this->assertIsArray($decoded, "Keluaran pekerja #{$index} bukan JSON: {$stdout}");

            $results[] = $decoded;
        }

        return $results;
    }

    /** @return array<string, string> */
    protected function workerEnvironment(): array
    {
        $connection = config('database.default');
        $db = config("database.connections.{$connection}");

        $env = array_merge(
            array_filter(getenv(), 'is_string'),
            array_filter($_ENV, 'is_string'),
            [
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => (string) $connection,
                'DB_DATABASE' => (string) $db['database'],
                'CACHE_STORE' => 'array',
                'SESSION_DRIVER' => 'array',
                'QUEUE_CONNECTION' => 'sync',
                'BCRYPT_ROUNDS' => '4',
            ]
        );

        foreach (['host' => 'DB_HOST', 'port' => 'DB_PORT', 'username' => 'DB_USERNAME', 'password' => 'DB_PASSWORD'] as $key => $name) {
            if (! empty($db[$key])) {
                $env[$name] = (string) $db[$key];
            }
        }

        return $env;
    }
}
