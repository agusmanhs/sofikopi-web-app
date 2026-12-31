<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

class MediaUrl
{
    public static function url(?string $path, ?string $disk = null): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        if (static::isRemote()) {
            return Storage::disk('public')->temporaryUrl(
                $path,
                now()->addMinutes((int) config('filesystems.media_url_ttl', 30))
            );
        }

        return $disk === null ? Storage::url($path) : Storage::disk($disk)->url($path);
    }

    public static function isRemote(): bool
    {
        return config('filesystems.disks.public.driver') === 's3';
    }
}
