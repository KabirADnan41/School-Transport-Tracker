<?php

namespace Database\Seeders;

use App\Models\Provider;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed a demo provider with one account per role. New accounts get DEMO_PASSWORD
     * ("password" outside production); existing ones keep theirs.
     */
    public function run(): void
    {
        $password = config('transport.demo_password') ?: (app()->isProduction()
            ? throw new RuntimeException('Set DEMO_PASSWORD before seeding demo accounts in production.')
            : 'password');

        $provider = Provider::updateOrCreate(
            ['name' => 'Sunrise School Transport'],
            ['type' => 'school', 'contact_phone' => '01700000000', 'is_active' => true],
        );

        $accounts = [
            ['Ayesha Rahman (Admin)', 'admin@example.com', '01700000001', User::ROLE_ADMIN],
            ['Karim Hossain (Dispatcher)', 'dispatcher@example.com', '01700000002', User::ROLE_DISPATCHER],
            ['Rafiq Uddin (Driver)', 'driver@example.com', '01700000003', User::ROLE_DRIVER],
            ['Nusrat Jahan (Attendant)', 'attendant@example.com', '01700000004', User::ROLE_ATTENDANT],
            ['Tanvir Ahmed (Guardian)', 'guardian@example.com', '01700000005', User::ROLE_GUARDIAN],
            // Extra crew and a second family for the transport and billing demo.
            ['Jamal Mia (Driver)', 'driver2@example.com', '01700000006', User::ROLE_DRIVER],
            ['Shirin Akter (Attendant)', 'attendant2@example.com', '01700000007', User::ROLE_ATTENDANT],
            ['Habib Sarkar (Driver)', 'driver3@example.com', '01700000008', User::ROLE_DRIVER],
            ['Farhana Islam (Guardian)', 'guardian2@example.com', '01700000009', User::ROLE_GUARDIAN],
            // A third crew attendant, and a spare crew for replacements.
            ['Rokeya Begum (Attendant)', 'attendant3@example.com', '01700000010', User::ROLE_ATTENDANT],
            ['Salma Khatun (Attendant)', 'attendant4@example.com', '01700000011', User::ROLE_ATTENDANT],
            ['Monir Hossain (Driver)', 'driver4@example.com', '01700000012', User::ROLE_DRIVER],
            // A third family: the Uttara Express rider has a guardian of her own.
            ['Nasrin Karim (Guardian)', 'guardian3@example.com', '01700000013', User::ROLE_GUARDIAN],
        ];

        foreach ($accounts as [$name, $email, $phone, $role]) {
            $user = User::firstOrNew(['email' => $email])->fill([
                'provider_id' => $provider->id,
                'name' => $name,
                'phone' => $phone,
                'role' => $role,
                'is_active' => true,
            ]);

            if (! $user->exists) {
                $user->password = $password;
            }

            $user->save();
        }

        $this->call(TransportDemoSeeder::class);
    }
}
