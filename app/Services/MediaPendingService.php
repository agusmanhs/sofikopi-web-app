<?php

namespace App\Services;

use App\Interfaces\Repositories\MediaPendingRepositoryInterface;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class MediaPendingService extends BaseService
{
    private const CACHE_KEY = 'media-pending-paths';

    private const ALERT_KEY = 'media-fallback-alert';

    private ?array $memo = null;

    private ?Filesystem $remote = null;

    public function __construct(?MediaPendingRepositoryInterface $repository = null)
    {
        parent::__construct($repository ?? app(MediaPendingRepositoryInterface::class));
    }

    public function record(string $path, ?string $error = null): void
    {
        $this->repo()->add($path, $error);
        $this->invalidate();
    }

    public function resolve(string $path): void
    {
        $this->repo()->remove($path);
        $this->invalidate();
    }

    public function markFailed(string $path, string $error): void
    {
        $this->repo()->markFailed($path, $error);
    }

    public function isPending(string $path): bool
    {
        $this->memo ??= array_flip(
            Cache::rememberForever(self::CACHE_KEY, fn () => $this->repo()->paths())
        );

        return isset($this->memo[$path]);
    }

    public function alertOnce(string $path, string $error): void
    {
        try {
            if (! Cache::add(self::ALERT_KEY, true, now()->addHour())) {
                return;
            }

            $chatId = config('services.telegram.error_chat_id');

            app(TelegramService::class)->notify(
                'FALLBACK MEDIA KE STORAGE LOKAL',
                ['File' => $path, 'Error' => $error],
                '⚠️',
                null,
                $chatId ?: null
            );
        } catch (Throwable $e) {
            Log::warning('Media fallback alert failed', ['error' => $e->getMessage()]);
        }
    }

    public function remoteDisk(): Filesystem
    {
        return $this->remote ??= Storage::build(
            ['driver' => 's3', 'throw' => true, 'report' => false] + config('filesystems.disks.public')
        );
    }

    private function repo(): MediaPendingRepositoryInterface
    {
        if (! isset($this->repository)) {
            $this->repository = app(MediaPendingRepositoryInterface::class);
        }

        return $this->repository;
    }

    private function invalidate(): void
    {
        $this->memo = null;
        Cache::forget(self::CACHE_KEY);
    }
}
