<?php

namespace App\Actions\Groups;

use App\Models\MasteryGroup;
use Illuminate\Support\Facades\DB;

class UpdateMasteryGroup
{
    public function handle(
        MasteryGroup $group,
        array $data,
    ): MasteryGroup {
        return DB::transaction(function () use ($group, $data) {
            $group->update($data);

            return $group->refresh();
        });
    }
}
