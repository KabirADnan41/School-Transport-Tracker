<?php

namespace Database\Seeders;

use App\Models\Guardian;
use App\Models\Invoice;
use App\Models\Provider;
use App\Models\Route;
use App\Models\RouteStop;
use App\Models\StaffAssignment;
use App\Models\Stop;
use App\Models\Student;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\BillingService;
use Illuminate\Database\Seeder;

/**
 * Routes, stops, buses, crew, students and last month's invoices for the
 * Sunrise demo provider. Safe to run more than once.
 */
class TransportDemoSeeder extends Seeder
{
    public function run(BillingService $billing): void
    {
        $provider = Provider::where('name', 'Sunrise School Transport')->firstOrFail();
        $user = fn (string $email) => User::where('email', $email)->firstOrFail();

        $stop = fn (string $name, float $lat, float $lng) => Stop::firstOrCreate(
            ['provider_id' => $provider->id, 'name' => $name],
            ['latitude' => $lat, 'longitude' => $lng],
        );

        $school = $stop('Sunrise School Campus', 23.7465, 90.3760);

        // [route name, monthly fee, [[stop, morning time, afternoon time], ...]]
        $routes = [
            ['Dhanmondi Line', 3500, [
                [$stop('Dhanmondi 27', 23.7561, 90.3755), '07:00', '14:20'],
                [$stop('Lalmatia Block D', 23.7580, 90.3680), '07:10', '14:10'],
                [$stop('Mohammadpur Town Hall', 23.7590, 90.3610), '07:20', '14:00'],
                [$stop('Shyamoli Square', 23.7745, 90.3655), '07:30', '13:50'],
                [$school, '07:50', '13:30'],
            ]],
            ['Gulshan Line', 4000, [
                [$stop('Gulshan 1 Circle', 23.7806, 90.4163), '06:50', '14:30'],
                [$stop('Banani Road 11', 23.7937, 90.4066), '07:05', '14:15'],
                [$stop('Mohakhali DOHS', 23.7832, 90.3935), '07:20', '14:00'],
                [$school, '07:50', '13:30'],
            ]],
            ['Uttara Express', 3000, [
                [$stop('Uttara Sector 7', 23.8697, 90.3950), '06:30', '14:40'],
                [$stop('Airport Road', 23.8433, 90.4000), '06:50', '14:20'],
                [$school, '07:50', '13:30'],
            ]],
        ];

        $routeModels = [];

        foreach ($routes as [$name, $fee, $stops]) {
            $route = Route::updateOrCreate(
                ['provider_id' => $provider->id, 'name' => $name],
                ['monthly_fee' => $fee, 'is_active' => true],
            );

            foreach ($stops as $order => [$stopModel, $morning, $afternoon]) {
                RouteStop::updateOrCreate(
                    ['route_id' => $route->id, 'stop_id' => $stopModel->id],
                    ['stop_order' => $order + 1, 'morning_scheduled_time' => "{$morning}:00", 'afternoon_scheduled_time' => "{$afternoon}:00"],
                );
            }

            $routeModels[$name] = $route;
        }

        $vehicle = fn (string $reg, int $capacity, $expiry) => Vehicle::updateOrCreate(
            ['registration_number' => $reg],
            ['provider_id' => $provider->id, 'capacity' => $capacity, 'fitness_expiry_date' => $expiry, 'status' => Vehicle::STATUS_ACTIVE],
        );

        $busA = $vehicle('DHAKA-METRO-BA-11-2345', 40, now()->addYear());
        $busB = $vehicle('DHAKA-METRO-BA-12-6789', 32, now()->addMonths(8));
        // Fitness certificate expired: trip generation skips it and raises an alert.
        $busC = $vehicle('DHAKA-METRO-BA-13-1111', 28, now()->subDays(10));

        $assign = fn (Route $route, Vehicle $bus, string $driver, string $attendant, string $shift) => StaffAssignment::updateOrCreate(
            ['route_id' => $route->id, 'shift' => $shift],
            [
                'vehicle_id' => $bus->id,
                'driver_id' => $user($driver)->id,
                'attendant_id' => $user($attendant)->id,
                'is_active' => true,
            ],
        );

        foreach (['morning', 'afternoon'] as $shift) {
            $assign($routeModels['Dhanmondi Line'], $busA, 'driver@example.com', 'attendant@example.com', $shift);
            $assign($routeModels['Gulshan Line'], $busB, 'driver2@example.com', 'attendant2@example.com', $shift);
        }
        $assign($routeModels['Uttara Express'], $busC, 'driver3@example.com', 'attendant3@example.com', 'morning');

        $guardian = fn (string $email) => Guardian::firstOrCreate(
            ['user_id' => $user($email)->id],
            ['provider_id' => $provider->id],
        );

        $tanvir = $guardian('guardian@example.com');
        $farhana = $guardian('guardian2@example.com');
        $nasrin = $guardian('guardian3@example.com');

        // [name, grade, route, stop, guardian]
        $students = [
            ['Arif Ahmed', '5', 'Dhanmondi Line', 'Lalmatia Block D', $tanvir],
            ['Sara Ahmed', '2', 'Dhanmondi Line', 'Lalmatia Block D', $tanvir],
            ['Rumana Islam', '7', 'Dhanmondi Line', 'Shyamoli Square', $farhana],
            ['Nabil Islam', '4', 'Gulshan Line', 'Banani Road 11', $farhana],
            ['Ishraq Chowdhury', '6', 'Gulshan Line', 'Gulshan 1 Circle', $farhana],
            ['Maliha Karim', '3', 'Uttara Express', 'Uttara Sector 7', $nasrin],
        ];

        foreach ($students as [$name, $grade, $routeName, $stopName, $parent]) {
            $student = Student::firstOrCreate(
                ['provider_id' => $provider->id, 'name' => $name],
                [
                    'route_id' => $routeModels[$routeName]->id,
                    'stop_id' => Stop::where('provider_id', $provider->id)->where('name', $stopName)->value('id'),
                    'grade' => $grade,
                    'status' => Student::STATUS_ACTIVE,
                ],
            );
            $student->guardians()->syncWithoutDetaching([$parent->id]);
        }

        // Last month's fees: the Ahmed and Karim families paid, the Islam family did not (a partly paid one).
        $lastMonth = now()->subMonthNoOverflow()->format('Y-m');
        $billing->generateMonthlyInvoices($provider->id, $lastMonth, keepPastDueDate: true);
        $admin = $user('admin@example.com');

        Invoice::query()
            ->where('billing_month', $lastMonth)
            ->whereDoesntHave('payments')
            ->with('student')
            ->get()
            ->each(function (Invoice $invoice) use ($billing, $admin, $tanvir, $nasrin) {
                if (in_array($invoice->guardian_id, [$tanvir->id, $nasrin->id], true)) {
                    $billing->recordPayment($invoice, ['amount' => $invoice->amount, 'method' => 'bkash', 'transaction_id' => 'BK'.random_int(100000, 999999)], $admin);
                } elseif ($invoice->student->name === 'Rumana Islam') {
                    $billing->recordPayment($invoice, ['amount' => 1500, 'method' => 'cash'], $admin);
                }
            });
    }
}
