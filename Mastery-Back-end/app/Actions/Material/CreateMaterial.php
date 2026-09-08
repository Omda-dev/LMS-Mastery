<?php

namespace App\Actions\Material;

use App\Models\Material;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class CreateMaterial
{
    public function handle(
        array $data,
        UploadedFile $file
    ): Material {
        return DB::transaction(function () use (
            $data,
            $file
        ) {
            $path = $file->store(
                'materials',
                'private'
            );

            return Material::query()->create([
                'session_id' => $data['session_id'],
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'file_path' => $path,
                'status' => 'draft',
            ]);
        });
    }
}