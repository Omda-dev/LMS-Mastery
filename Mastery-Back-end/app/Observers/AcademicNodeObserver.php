<?php

namespace App\Observers;

use App\Models\AcademicNode;
use App\Services\LearningMaterialCleanupService;

class AcademicNodeObserver
{
    public function __construct(private readonly LearningMaterialCleanupService $materials)
    {
    }

    public function deleting(AcademicNode $node): void
    {
        if ($node->level !== 'diploma') {
            return;
        }

        $this->materials->deleteMaterialsForDiploma($node);
    }
}
