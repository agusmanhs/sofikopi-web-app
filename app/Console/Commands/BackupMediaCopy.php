<?php

namespace App\Console\Commands;

use App\Services\TelegramService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;
use Throwable;

class BackupMediaCopy extends Command
{
    protected $signature = 'media:backup-copy';

    protected $description = 'Salin foto dari bucket R2 utama ke bucket cadangan memakai rclone';

    public function handle(): int
    {
        $config = config('filesystems.media_backup');
        $dest = trim((string) ($config['dest'] ?? ''));

        if ($dest === '') {
            $this->info('Backup media dinonaktifkan (MEDIA_BACKUP_DEST kosong).');

            return self::SUCCESS;
        }

        $bin = (string) $config['rclone_bin'];
        $source = (string) $config['source'];
        $timeout = (int) $config['timeout'];

        $copy = Process::timeout($timeout)->run([$bin, 'copy', $source, $dest, '--ignore-existing', '-v']);

        if ($copy->failed()) {
            return $this->reportFailure('Salin gagal: '.$this->shorten($copy->errorOutput() ?: $copy->output()));
        }

        $sourceSize = $this->size($bin, $source, $timeout);
        $destSize = $sourceSize === null ? null : $this->size($bin, $dest, $timeout);

        if ($sourceSize === null || $destSize === null) {
            return $this->reportFailure('Gagal membaca ukuran bucket (output rclone size bukan JSON valid).');
        }

        $new = preg_match_all('/Copied \(new\)/', $copy->output()."\n".$copy->errorOutput());

        if ($destSize['count'] < $sourceSize['count']) {
            return $this->reportFailure("⚠️ <b>Backup foto tidak lengkap</b>\nFoto baru: {$new}\nTotal sumber: {$sourceSize['count']}\nTotal cadangan: {$destSize['count']}");
        }

        $this->notify("✅ <b>Backup foto berhasil</b>\nFoto baru: {$new}\nTotal sumber: {$sourceSize['count']}\nTotal cadangan: {$destSize['count']}");
        $this->info("Backup selesai. Foto baru: {$new}.");

        return self::SUCCESS;
    }

    private function size(string $bin, string $target, int $timeout): ?array
    {
        $result = Process::timeout($timeout)->run([$bin, 'size', $target, '--json']);
        $data = json_decode($result->output(), true);

        if ($result->failed() || ! is_array($data) || ! isset($data['count'])) {
            return null;
        }

        return ['count' => (int) $data['count'], 'bytes' => (int) ($data['bytes'] ?? 0)];
    }

    private function reportFailure(string $message): int
    {
        $this->error(strip_tags($message));
        $this->notify(str_starts_with($message, '⚠️') ? $message : '❌ <b>Backup foto gagal</b>'."\n".$message);

        return self::FAILURE;
    }

    private function shorten(string $text): string
    {
        return htmlspecialchars(mb_substr(trim($text), 0, 1000));
    }

    private function notify(string $message): void
    {
        try {
            app(TelegramService::class)->sendMessage($message, 'HTML', config('services.telegram.backup_chat_id'));
        } catch (Throwable $e) {
            $this->warn('Telegram gagal: '.$e->getMessage());
        }
    }
}
