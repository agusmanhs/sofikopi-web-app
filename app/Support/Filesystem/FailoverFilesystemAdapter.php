<?php

namespace App\Support\Filesystem;

use App\Services\MediaPendingService;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\StreamInterface;
use Throwable;

class FailoverFilesystemAdapter extends AwsS3V3Adapter
{
    public function put($path, $contents, $options = [])
    {
        if ($contents instanceof File || $contents instanceof UploadedFile) {
            return parent::put($path, $contents, $options);
        }

        if ($contents instanceof StreamInterface) {
            $contents = $contents->detach();
        }

        $service = $this->pending();
        $error = $this->tryRemote($service, $path, $contents, $options);

        if ($error === null) {
            $this->clearLocalCopy($service, $path);

            return true;
        }

        return $this->writeFallback($service, $path, $contents, $options, $error);
    }

    public function delete($paths)
    {
        $paths = is_array($paths) ? $paths : func_get_args();
        $service = $this->pending();
        $remotePaths = [];

        foreach ($paths as $path) {
            $service->isPending($path) ? $this->clearLocalCopy($service, $path) : $remotePaths[] = $path;
        }

        return $remotePaths === [] ? true : parent::delete($remotePaths);
    }

    public function exists($path)
    {
        return $this->isPending($path) ? $this->local()->exists($path) : parent::exists($path);
    }

    public function get($path)
    {
        return $this->isPending($path) ? $this->local()->get($path) : parent::get($path);
    }

    public function size($path)
    {
        return $this->isPending($path) ? $this->local()->size($path) : parent::size($path);
    }

    public function readStream($path)
    {
        return $this->isPending($path) ? $this->local()->readStream($path) : parent::readStream($path);
    }

    private function tryRemote(MediaPendingService $service, string $path, mixed $contents, mixed $options): ?string
    {
        try {
            if ($service->remoteDisk()->put($path, $contents, $options) !== false) {
                return null;
            }

            return 'remote put returned false';
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }

    private function writeFallback(MediaPendingService $service, string $path, mixed $contents, mixed $options, string $error): mixed
    {
        Log::error('Media remote write failed, falling back to local', ['path' => $path, 'error' => $error]);

        if (is_resource($contents)) {
            rewind($contents);
        }

        $result = $this->local()->put($path, $contents, $options);

        if ($result === false) {
            return false;
        }

        $service->record($path, $error);
        $service->alertOnce($path, $error);

        return $result;
    }

    private function clearLocalCopy(MediaPendingService $service, string $path): void
    {
        if (! $service->isPending($path)) {
            return;
        }

        $this->local()->delete($path);
        $service->resolve($path);
    }

    private function isPending(string $path): bool
    {
        return $this->pending()->isPending($path);
    }

    private function pending(): MediaPendingService
    {
        return app(MediaPendingService::class);
    }

    private function local(): Filesystem
    {
        return Storage::disk($this->config['fallback'] ?? 'local-public');
    }
}
