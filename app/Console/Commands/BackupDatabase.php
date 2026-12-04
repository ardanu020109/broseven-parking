<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class BackupDatabase extends Command
{
    public const DIR = 'backups';

    protected $signature = 'broseven:backup {--keep= : Jumlah cadangan terbaru yang disimpan (bawaan dari BACKUP_KEEP)}';

    protected $description = 'Membuat cadangan database terkompresi (.sql.gz) dan menghapus cadangan yang lebih lama';

    public function handle(): int
    {
        $connection = (array) config('database.connections.' . config('database.default'));

        if (! in_array($connection['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            return $this->failWith('Pencadangan hanya mendukung MySQL atau MariaDB.');
        }

        if (! function_exists('gzopen')) {
            return $this->failWith('Ekstensi PHP zlib belum aktif.');
        }

        $extra = trim((string) config('deployment.backup.mysqldump_args'));

        if ($extra !== '' && preg_match('/^[A-Za-z0-9=_.\- ]+$/', $extra) !== 1) {
            return $this->failWith('BACKUP_MYSQLDUMP_ARGS berisi karakter yang tidak diizinkan.');
        }

        $keep = max(1, (int) ($this->option('keep') ?: config('deployment.backup.keep')));

        $disk = Storage::disk('local');
        $disk->makeDirectory(self::DIR);

        $dir = rtrim($disk->path(self::DIR), '\\/');
        $stamp = now()->format('Ymd-His');
        $sql = "{$dir}/.dump-{$stamp}.sql";
        $cnf = "{$dir}/.client-{$stamp}.cnf";
        $target = "{$dir}/broseven-{$stamp}.sql.gz";

        try {
            // Kredensial lewat berkas opsi sementara agar kata sandi tidak tampil di daftar proses.
            touch($cnf);
            @chmod($cnf, 0600);
            file_put_contents($cnf, $this->optionFile($connection));

            $command = array_merge(
                [
                    (string) config('deployment.backup.mysqldump'),
                    "--defaults-extra-file={$cnf}",
                    '--single-transaction',
                    '--quick',
                    '--routines',
                    '--triggers',
                    '--default-character-set=utf8mb4',
                ],
                $extra === '' ? [] : preg_split('/\s+/', $extra),
                ["--result-file={$sql}", (string) ($connection['database'] ?? '')]
            );

            $result = Process::timeout(1800)->run($command);

            if ($result->failed()) {
                return $this->failWith('mysqldump gagal: ' . $this->clip($result->errorOutput() ?: $result->output()));
            }

            if (! is_file($sql) || ! $this->looksComplete($sql)) {
                return $this->failWith('Berkas dump tidak lengkap (tidak diakhiri penanda selesai dari mysqldump). Cadangan dibatalkan.');
            }

            $this->compress($sql, $target);
        } catch (Throwable $e) {
            return $this->failWith($e->getMessage());
        } finally {
            foreach ([$cnf, $sql, "{$target}.part"] as $temporary) {
                @unlink($temporary);
            }
        }

        $this->info(sprintf('Cadangan dibuat: %s (%s)', $target, $this->size((int) filesize($target))));
        $this->warn('Salin berkas ini ke lokasi lain (disk eksternal atau penyimpanan cloud). Cadangan di server yang sama tidak melindungi dari kerusakan server.');

        $this->prune($keep);

        return self::SUCCESS;
    }

    /** @param  array<string, mixed>  $connection */
    private function optionFile(array $connection): string
    {
        $quote = function (string $value): string {
            if (preg_match('/[\r\n\0]/', $value) === 1) {
                throw new RuntimeException('Pengaturan database berisi karakter yang tidak didukung.');
            }

            return '"' . addcslashes($value, '\\"') . '"';
        };

        return implode("\n", [
            '[client]',
            'user=' . $quote((string) ($connection['username'] ?? '')),
            'password=' . $quote((string) ($connection['password'] ?? '')),
            'host=' . $quote((string) ($connection['host'] ?? '127.0.0.1')),
            'port=' . (int) ($connection['port'] ?? 3306),
        ]) . "\n";
    }

    /** mysqldump mengakhiri berkas dengan "-- Dump completed". Dump yang terpotong tidak memilikinya. */
    private function looksComplete(string $path): bool
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        fseek($handle, max(0, (int) filesize($path) - 512));
        $tail = (string) stream_get_contents($handle);
        fclose($handle);

        return str_contains($tail, 'Dump completed');
    }

    private function compress(string $source, string $target): void
    {
        $in = fopen($source, 'rb');
        $out = gzopen("{$target}.part", 'wb6');

        if ($in === false || $out === false) {
            throw new RuntimeException('Tidak dapat membuat berkas cadangan. Periksa izin folder penyimpanan.');
        }

        while (! feof($in)) {
            $chunk = fread($in, 1048576);

            if ($chunk === false || ($chunk !== '' && gzwrite($out, $chunk) === false)) {
                throw new RuntimeException('Gagal menulis berkas cadangan.');
            }
        }

        fclose($in);
        gzclose($out);

        if (! rename("{$target}.part", $target)) {
            throw new RuntimeException('Gagal menyelesaikan berkas cadangan.');
        }
    }

    /** Menyimpan hanya $keep cadangan terbaru (nama berkas memuat waktu sehingga urutan nama = urutan waktu). */
    private function prune(int $keep): void
    {
        $disk = Storage::disk('local');

        $files = collect($disk->files(self::DIR))
            ->filter(fn (string $file) => preg_match('#/?broseven-\d{8}-\d{6}\.sql\.gz$#', $file) === 1)
            ->sort()
            ->values();

        $old = $files->slice(0, max(0, $files->count() - $keep));

        foreach ($old as $file) {
            $disk->delete($file);
        }

        if ($old->isNotEmpty()) {
            $this->line("Cadangan lama dihapus: {$old->count()} berkas (disimpan {$keep} terbaru).");
        }
    }

    private function failWith(string $message): int
    {
        $this->error($message);
        Log::error('Pencadangan database gagal: ' . $message);

        return self::FAILURE;
    }

    private function clip(string $text): string
    {
        $text = trim($text);

        return mb_strlen($text) > 400 ? mb_substr($text, 0, 400) . '...' : $text;
    }

    private function size(int $bytes): string
    {
        return $bytes >= 1048576 ? number_format($bytes / 1048576, 1, ',', '.') . ' MB' : number_format($bytes / 1024, 1, ',', '.') . ' KB';
    }
}
