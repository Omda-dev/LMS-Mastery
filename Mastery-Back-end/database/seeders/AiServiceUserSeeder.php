<?php

namespace Database\Seeders;

use App\Models\User;
use App\Support\AiServiceAccount;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Creates the machine account that owns AI-proposed Smart Groups. Safe to run in
 * every environment; issue its API token separately with `php artisan ai:issue-token`.
 */
class AiServiceUserSeeder extends Seeder
{
    public function run(): void
    {
        $user = User::query()->firstOrNew(['email' => AiServiceAccount::EMAIL]);

        $user->name = AiServiceAccount::NAME;
        $user->status = 'active';

        if (! $user->exists) {
            $user->password = Hash::make(Str::random(48));
            $user->email_verified_at = now();
        }

        $user->save();
    }
}
