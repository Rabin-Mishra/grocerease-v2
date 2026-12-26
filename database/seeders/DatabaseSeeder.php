<?php

namespace Database\Seeders;

use App\Models\User;
use App\Support\DemoMode;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            ProductSeeder::class,
        ]);

        // ── Admin User ────────────────────────────
        if (DemoMode::enabled()) {
            $this->seedDemoCustomer();

            return;
        }

        (new User)->forceFill([
            'name' => 'Admin',
            'username' => 'admin',
            'email' => 'admin@grocerease.com',
            'password' => Hash::make($this->seedPassword('SEED_ADMIN_PASSWORD', 'admin@grocerease.com')),
            'is_admin' => true,
        ])->save();

        // ── Test User ─────────────────────────────
        User::create([
            'name' => 'Test User',
            'username' => 'testuser',
            'email' => 'test@grocerease.com',
            'password' => Hash::make($this->seedPassword('SEED_TEST_PASSWORD', 'test@grocerease.com')),
        ]);
    }

    /**
     * The public demo gets one shared customer and no admin account.
     */
    private function seedDemoCustomer(): void
    {
        ['email' => $email, 'password' => $password] = config('demo.customer');

        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || blank($password)) {
            throw new RuntimeException('Demo mode needs DEMO_CUSTOMER_EMAIL and DEMO_CUSTOMER_PASSWORD.');
        }

        $customer = User::create([
            'name' => 'Demo Customer',
            'username' => 'demo_customer',
            'email' => $email,
            'password' => $password, // hashed by the model cast
        ]);

        // Ready to use, so visitors do not have to type a real address.
        $customer->addresses()->create([
            'address_line1' => 'Demo Street 1',
            'city' => 'Kathmandu',
            'district' => 'Kathmandu',
            'is_default' => true,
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
