<?php

namespace App\Actions\Groups;

use App\Models\MasteryGroup;
use Illuminate\Support\Facades\DB;

class UpdateStaticGroup
{
    public function handle(
        MasteryGroup $group,
        array $data,
    ): MasteryGroup {
        return DB::transaction(function () use ($group, $data) {
            $group->update([
                'name' => $data['name'] ?? $group->name,
                'purpose' => array_key_exists('purpose', $data) ? $data['purpose'] : $group->purpose,
                'is_active' => $data['is_active'] ?? $group->is_active,
            ]);

            return $group->refresh();
        });
    }
}
