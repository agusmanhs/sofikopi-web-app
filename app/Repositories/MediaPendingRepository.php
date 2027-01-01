<?php

namespace App\Repositories;

use App\Interfaces\Repositories\MediaPendingRepositoryInterface;
use App\Models\MediaPending;
use Illuminate\Support\Facades\DB;

class MediaPendingRepository extends BaseRepository implements MediaPendingRepositoryInterface
{
    public function __construct(MediaPending $model)
    {
        $this->model = $model;
    }

    public function add(string $path, ?string $error = null): void
    {
        $values = ['last_error' => $error];

        if (! $this->model->newQuery()->where('path', $path)->exists()) {
            $values += ['created_at' => now(), 'attempts' => 0];
        }

        $this->model->newQuery()->updateOrInsert(['path' => $path], $values);
    }

    public function remove(string $path): void
    {
        $this->model->newQuery()->where('path', $path)->delete();
    }

    public function paths(): array
    {
        return $this->model->newQuery()->pluck('path')->all();
    }

    public function markFailed(string $path, string $error): void
    {
        $this->model->newQuery()
            ->where('path', $path)
            ->update([
                'attempts' => DB::raw('attempts + 1'),
                'last_error' => $error,
            ]);
    }
}
