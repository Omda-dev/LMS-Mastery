<?php

namespace App\Actions\Session;

use App\Contracts\Repositories\CourseSessionRepositoryInterface;
use App\Models\CourseSession;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class EnrichSession
{
    public function __construct(
        private readonly CourseSessionRepositoryInterface $repository,
    ) {
    }

    public function handle(
        CourseSession $session,
        array $data,
    ): CourseSession {
        return DB::transaction(function () use (
            $session,
            $data
        ) {
            if (! $session->is_crm_owned) {
                throw new RuntimeException(
                    'Invalid session ownership state.'
                );
            }

            return $this->repository->updateEnrichment(
                $session,
                $data
            );
        });
    }
}