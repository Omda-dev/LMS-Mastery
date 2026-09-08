<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AiDocumentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'diploma_id' => $this->diploma_id,
            'module_id' => $this->module_id,
            'session_id' => $this->session_id,
            'source_file' => $this->source_file,
            'file_type' => $this->file_type,
            'content_type' => $this->content_type,
            'status' => $this->status,
            'release_date' => $this->release_date,
            'metadata' => $this->metadata,
            'file_hash' => $this->file_hash,
            'session_num' => $this->session_num,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}