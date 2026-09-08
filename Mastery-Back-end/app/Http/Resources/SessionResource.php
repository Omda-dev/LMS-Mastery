<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SessionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,

            'course_id' => $this->course_id,

            'sequence' => $this->sequence,

            'start_at' => $this->official_start_at,
            'end_at' => $this->official_end_at,

            'content_status' => $this->content_status,

            'published_at' => $this->published_at,

            'topics' => TopicResource::collection(
                $this->whenLoaded('topics')
            ),

            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
