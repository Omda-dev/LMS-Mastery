<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InstructorWeaknessMapResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'topic_id' => $this->topic_id,

            'topic' => [
                'id' => $this->topic->id,
                'name' => $this->topic->name,
            ],

            'student_count' => $this->student_count,

            'students' => $this->students->map(
                fn ($score) => [
                    'student_id' => $score->student->id,
                    'score' => $score->score,
                    'band' => $score->band,
                    'confidence' => $score->confidence,
                ]
            ),
        ];
    }
}