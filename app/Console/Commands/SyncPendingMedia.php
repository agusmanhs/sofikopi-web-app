<?php

namespace App\Console\Commands;

use App\Models\MediaPending;
use App\Services\MediaPendingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class SyncPendingMedia extends Command
{
    protected $signature = 'media:sync-pending';

    protected $description = 'Sinkronkan media pending dari storage lokal ke storage remote';

    public function handle(): int
    {
        $paths = MediaPending::query()->orderBy('id')->pluck('path');

        if ($paths->isEmpty()) {
            $this->info('Tidak ada media pending.');

            return self::SUCCESS;
        }

        $service = app(MediaPendingService::class);
        $synced = 0;

        foreach ($paths as $path) {
            try {
                $this->syncOne($service, $path);
                $synced++;
            } catch (Throwable $e) {
                $service->markFailed($path, $e->getMessage());
                $this->warn("Gagal: {$path} ({$e->getMessage()})");
            }
        }

        $this->info("Tersinkron {$synced} dari {$paths->count()} file.");

        return self::SUCCESS;
    }

    private function syncOne(MediaPendingService $service, string $path): void
    {
        $local = Storage::disk('local-public');

        if (! $local->exists($path)) {
            throw new RuntimeException('File lokal tidak ditemukan');
        }

        $remote = $service->remoteDisk();
        $size = $local->size($path);
        $stream = $local->readStream($path);

        try {
            $remote->put($path, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if (! $remote->exists($path) || $remote->size($path) !== $size) {
            throw new RuntimeException('Verifikasi remote gagal');
        }

        $local->delete($path);
        $service->resolve($path);
    }
}
