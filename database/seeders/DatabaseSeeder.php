<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            CvTemplateSeeder::class,
            JobTitleSeeder::class,
            SaudiCitySeeder::class,
            JobNewsSeeder::class,
            AppLocalizationSeeder::class,
        ]);

        // User::factory(10)->create();

        // Seed a local/testing demo account idempotently; never create default-password accounts in production.
        if (app()->environment(['local', 'testing'])) {
            $raw = User::factory()->raw([
                'name' => 'Test User',
                'email' => 'test@example.com',
            ]);
            $user = User::query()->firstOrCreate(
                ['email' => 'test@example.com'],
                [
                    'name' => $raw['name'],
                    'password' => $raw['password'],
                ],
            );
            if ($user->wasRecentlyCreated) {
                $user->forceFill([
                    'email_verified_at' => $raw['email_verified_at'],
                    'remember_token' => $raw['remember_token'],
                ])->save();
            }
        }
    }
}
