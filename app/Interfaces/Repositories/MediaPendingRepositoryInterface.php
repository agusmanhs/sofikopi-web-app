<?php

namespace App\Interfaces\Repositories;

interface MediaPendingRepositoryInterface extends BaseRepositoryInterface
{
    public function add(string $path, ?string $error = null): void;

    public function remove(string $path): void;

    public function paths(): array;

    public function markFailed(string $path, string $error): void;
}
