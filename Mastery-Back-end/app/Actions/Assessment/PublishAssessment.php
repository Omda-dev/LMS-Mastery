<?php

namespace App\Actions\Assessment;

use App\Models\Assessment;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PublishAssessment
{
    public function handle(Assessment $assessment): Assessment
    {
        return DB::transaction(function () use ($assessment) {
            $assessment->loadMissing([
                'forms.formQuestions',
                'forms.items',
                'audiences',
            ]);

            if ($assessment->forms->isEmpty()) {
                throw new RuntimeException(
                    'Assessment must have a form before publishing.'
                );
            }

            $hasItems = $assessment->forms->contains(
                fn ($form) => $form->isDeliverable()
            );

            if (! $hasItems) {
                throw new RuntimeException(
                    'Assessment must contain at least one item.'
                );
            }

            if ($assessment->audiences->isEmpty()) {
                throw new RuntimeException(
                    'Assessment must have an audience before publishing.'
                );
            }

            // IMPORTANT:
            // Use the actual status Enum already present in the project.
            // Do not invent a new Enum/value here.

            $assessment->update([
                'status' => 'published',
            ]);

            return $assessment->refresh();
        });
    }
}
