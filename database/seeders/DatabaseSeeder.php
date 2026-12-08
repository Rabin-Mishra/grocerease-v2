<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            ProductSeeder::class,
        ]);

        // ── Admin User ────────────────────────────
        User::create([
            'name' => 'Admin',
            'username' => 'admin',
            'email' => 'admin@grocerease.com',
            'password' => Hash::make($this->seedPassword('SEED_ADMIN_PASSWORD', 'admin@grocerease.com')),
            'is_admin' => true,
        ]);

        // ── Test User ─────────────────────────────
        User::create([
            'name' => 'Test User',
            'username' => 'testuser',
            'email' => 'test@grocerease.com',
            'password' => Hash::make($this->seedPassword('SEED_TEST_PASSWORD', 'test@grocerease.com')),
            'is_admin' => false,
        ]);
    }

    /**
     * Read a seed account password from the environment. If it is not set,
     * generate a random one and print it once so the developer can log in.
     */
    private function seedPassword(string $envKey, string $email): string
    {
        $password = env($envKey);

        if (is_string($password) && $password !== '') {
            return $password;
        }

        $password = Str::password(16);

        $this->command?->warn("{$envKey} is not set. Generated password for {$email}: {$password}");

        return $password;
    }
}
