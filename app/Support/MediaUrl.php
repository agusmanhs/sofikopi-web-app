<?php

namespace App\Support;

use App\Services\MediaPendingService;
use Illuminate\Support\Facades\Storage;
use Throwable;

class MediaUrl
{
    public static function url(?string $path, ?string $disk = null): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        if (static::isRemote()) {
            if (static::isPending($path)) {
                return Storage::disk('local-public')->url($path);
            }

            return Storage::disk('public')->temporaryUrl(
                $path,
                now()->addMinutes((int) config('filesystems.media_url_ttl', 30))
            );
        }

        return $disk === null ? Storage::url($path) : Storage::disk($disk)->url($path);
    }

    private static function isPending(string $path): bool
    {
        try {
            return app(MediaPendingService::class)->isPending($path);
        } catch (Throwable) {
            return false;
        }
    }

    public static function isRemote(): bool
    {
        return in_array(config('filesystems.disks.public.driver'), ['s3', 'failover'], true);
    }
}
