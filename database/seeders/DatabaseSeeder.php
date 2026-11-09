<?php

namespace Database\Seeders;

use App\Models\Provider;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed a demo provider with one account per role. All demo passwords are "password".
     */
    public function run(): void
    {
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
        ];

        foreach ($accounts as [$name, $email, $phone, $role]) {
            User::updateOrCreate(
                ['email' => $email],
                [
                    'provider_id' => $provider->id,
                    'name' => $name,
                    'phone' => $phone,
                    'password' => 'password',
                    'role' => $role,
                    'is_active' => true,
                ],
            );
        }
    }
}
