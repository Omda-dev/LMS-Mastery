<?php

namespace App\Actions\Mastery;

use App\Contracts\Repositories\MasteryRepositoryInterface;
use Illuminate\Support\Collection;

class GetWeaknessMap
{
    public function __construct(
        private readonly MasteryRepositoryInterface $repository,
    ) {}

    public function handle(
        string $instructorId,
        float $threshold
    ): Collection {
        return $this->repository->getWeaknessMap(
            $instructorId,
            $threshold
        );
    }
}
