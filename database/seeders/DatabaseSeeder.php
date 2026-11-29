<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    /**
     * Synthetic members for local development and load tests ONLY.
     * Refuses to run anywhere else: fictional profiles must never reach production.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Seeding synthetic profiles is only allowed in local and testing environments.');
        }

        $count = (int) config('lovmi.seed_members', 50);
        $genders = ['man', 'woman', 'non_binary'];
        $interests = ['men', 'women', 'everyone'];

        for ($i = 0; $i < $count; $i++) {
            User::factory()->member([
                'gender' => $genders[$i % 2],
                'birth_date' => now()->subYears(19 + $i % 30)->subDays($i)->toDateString(),
                'latitude' => 40.18 + (($i % 21) - 10) * 0.01,
                'longitude' => 44.51 + (($i % 17) - 8) * 0.01,
            ], ['interested_in' => $interests[$i % 3]])->create([
                // Synthetic accounts have no Telegram id, so the bot can never message them.
                'telegram_id' => null,
                'telegram_username' => null,
            ]);
        }
    }
}
