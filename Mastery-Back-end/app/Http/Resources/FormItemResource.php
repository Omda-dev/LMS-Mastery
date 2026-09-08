<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FormItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $configuration = $this->questionVersion?->configuration ?? [];

        return [
            'id' => $this->id,
            'form_item_id' => $this->id,
            'position' => $this->position,
            'question_id' => $this->questionVersion?->question_id,
            'question_version_id' => $this->question_version_id,
            'type' => $this->questionVersion?->type?->value ?? $this->questionVersion?->type,
            'prompt' => $configuration['prompt'] ?? null,
            'options' => $configuration['options'] ?? null,
        ];
    }
}
