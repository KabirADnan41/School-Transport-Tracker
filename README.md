# School Transport Tracker (CSE470)

A multi-tenant Laravel MVC web application for managing school transport operations: route timetables, fleet management, crew assignments, student seat allocations, daily trip generation, real-time GPS tracking, attendance boarding, verified guardian handovers, and monthly transport fee billing.

---

## Tech Stack
* **Framework:** Laravel 12.x (PHP ^8.2)
* **Frontend:** Blade Templates, Tailwind CSS (CDN), Leaflet / OpenStreetMap
* **Database:** SQLite / MySQL 8
* **Real-time & WebSockets:** Laravel Reverb
* **Testing:** PHPUnit / Pest

---

## Architecture & Multi-Tenancy

The application is built around a **tenant-scoped provider architecture**:
* All operational entities (`routes`, `stops`, `vehicles`, `students`, `guardians`, `trips`, `invoices`) belong to a `Provider` (e.g. *Sunrise School Transport*).
* Controllers enforce provider boundary checks on every request via `$request->user()->provider_id`.
* Strict role-based middleware (`EnsureRole`) isolates administrative capabilities from operational crew and guardians.

### Roles & Access Control
| Role | System Identifier | Responsibilities & Access Scope |
| :--- | :--- | :--- |
| **Provider Admin** | `admin` | Full operational control: routes, fleet, staff, billing, student enrollments, system settings. |
| **Dispatcher** | `dispatcher` | Daily operations: managing routes & fleet, generating daily trips, monitoring live delays and incidents. |
| **Driver** | `driver` | Vehicle operation: pre-trip safety checklist, start/complete trip, transmit GPS location pings. |
| **Attendant** | `attendant` | Student safety: mark stop arrivals, record student boarding/alighting, verify authorized guardian handover. |
| **Guardian** | `guardian` | Parent portal: live bus tracking for enrolled children, submit absence requests, manage authorized pickups, pay fees. |

---

## Sprint 1 Implementation Status

### ✅ Feature 1 (F1): Route & Stop Management
* **Roles:** Admin, Dispatcher
* **Models:** `Route`, `Stop`, `RouteStop`
* **Controller:** `RouteController`
* **Views:** `resources/views/routes/index.blade.php`, `resources/views/routes/create.blade.php`, `resources/views/routes/edit.blade.php`
* **Implemented Capabilities & Business Rules:**
  1. **Route Administration:** Create, view, update, and manage routes with names, monthly transport fees, and active/inactive status.
  2. **Ordered Stop Sequencing:** Routes consist of an ordered sequence of stops (`stop_order`: 1, 2, ... N).
  3. **Timetable Scheduling:** Each stop on a route maintains separate scheduled arrival times for morning pickups (`morning_scheduled_time`) and afternoon drop-offs (`afternoon_scheduled_time`).
  4. **Stop Reordering:** Interactive Move Up / Move Down controls allow reordering stops. Reordering logic uses atomic transactions and temporary sequence ordering to prevent database unique constraint collisions.
  5. **Contiguous Sequence Re-indexing:** Removing a stop automatically re-indexes remaining stops so there are never order gaps.
  6. **Student Deletion Guard (Crucial Business Rule):** Enforced via `Stop::hasAssignedStudents()` and `RouteController::destroyStop()`. A stop with enrolled students cannot be deleted; attempts return a clear validation error.
  7. **Route Deletion Safety:** Routes with enrolled students or historical trips cannot be deleted directly (must be deactivated).
  8. **Stop Location Management:** Dedicated interface to register GPS latitude/longitude coordinates for stops across the provider.
* **Test Suite:** `tests/Feature/RouteManagementTest.php`

---

### ✅ Feature 2 (F2): Fleet Management
* **Roles:** Admin, Dispatcher
* **Models:** `Vehicle`
* **Controller:** `VehicleController`
* **Views:** `resources/views/vehicles/index.blade.php`, `resources/views/vehicles/create.blade.php`, `resources/views/vehicles/edit.blade.php`, `resources/views/vehicles/show.blade.php`
* **Implemented Capabilities & Business Rules:**
  1. **Fleet Tracking:** Manage vehicles with official registration numbers, seating capacities (passenger count), and operational status (`active`, `maintenance`, `retired`).
  2. **Fitness Certificate Expiry Monitoring:** Record and track vehicle fitness expiration dates (`fitness_expiry_date`).
  3. **Assignment Safety Rule (Crucial Business Rule):** A vehicle with an expired fitness certificate **cannot be assigned** to any route or shift (`Vehicle::canBeAssigned() === false` and `Vehicle::isFitnessValid() === false`).
  4. **Proactive Fleet Alerts & Warnings:**
     - The fleet dashboard displays real-time KPI metrics for valid, expiring soon (< 30 days), and expired certificates.
     - Expired vehicles are highlighted with warning banners and blocked assignment status tags.
  5. **Safe Deletion & Retirement:** Vehicles linked to active staff assignments or historical trips cannot be deleted (users are guided to set their status to `retired`).
  6. **Vehicle Detail View:** Dedicated view displaying seating capacity, certificate health, active crew assignments, and recent trip history.
* **Test Suite:** `tests/Feature/FleetManagementTest.php`

---

### ✅ Feature 6 (F6): Trip Generation (Pre-Implemented)
* **Roles:** Dispatcher, Admin
* **Models:** `Trip`, `TripStop`
* **Controller:** `TripController::generate()`
* **Service:** `App\Services\TripService::generateDailyTrips()`
* **Views:** `resources/views/trips/index.blade.php`
* **Implemented Capabilities:**
  1. Automated and manual generation of morning and afternoon trips for all active routes on a chosen date.
  2. Operating day filter (Sunday–Thursday by default) skipping non-operating days.
  3. Duplicate prevention ensuring idempotent execution.
  4. Automatic route stop ordering: morning trips follow stops in forward order (1 &rarr; N); afternoon trips automatically reverse stop order (N &rarr; 1).
  5. Vehicle fitness validation: vehicles with expired fitness certificates are automatically skipped and trigger critical delay alerts.

---

### ⏳ Remaining Sprint 1 Features (Roadmap)
* **F3: Staff Management & Assignment:** Assigning dedicated driver & attendant pairs to vehicles and shifts while preventing double-booking conflict (`StaffAssignment::hasShiftConflict()`).
* **F4: Student Enrollment & Seat Allocation:** Enrolling students to routes and stops while strictly preventing overcapacity seat allocation against vehicle capacity.
* **F5: Guardian Linking & Authorized Pickup List:** Linking guardians to students, submission of authorized pickup individuals (with photo and contact details), and admin approval.

---

## Key Domain Enforcements Summary

| Business Rule | Domain Constraint | Enforcing Layer |
| :--- | :--- | :--- |
| **Stop Deletion Restriction** | A stop with students assigned cannot be deleted. | `Stop::hasAssignedStudents()` & `RouteController::destroyStop()` |
| **Route Stop Order Uniqueness** | Every stop on a route must have a contiguous, unique sequence number. | `RouteStop` compound unique key & `RouteController::moveStop()` transaction |
| **Vehicle Fitness Enforcement** | A vehicle with an expired fitness certificate cannot be assigned or run trips. | `Vehicle::canBeAssigned()`, `Vehicle::isFitnessValid()`, `TripService::generateDailyTrips()` |
| **Fleet Deletion Safety** | Vehicles with trip history or active crew assignments cannot be deleted. | `VehicleController::destroy()` with operational check |
| **Duplicate Trip Prevention** | Multiple trips cannot be generated for the same route, shift, and date. | `TripService::generateDailyTrips()` unique existence check |

---

## Directory Structure

```text
app/
├── Http/
│   ├── Controllers/
│   │   ├── RouteController.php         # F1: Route CRUD, stop timetables, stop reordering & deletions
│   │   ├── VehicleController.php       # F2: Fleet CRUD, capacity tracking, fitness certificate expiry
│   │   ├── TripController.php          # F6: Trip generation and dispatching
│   │   └── ...
│   └── Middleware/
│       └── EnsureRole.php              # Role enforcement ('role:admin,dispatcher')
├── Models/
│   ├── Route.php                       # Route model (monthly fee, active flag, stops relation)
│   ├── Stop.php                        # GPS stop model (canBeDeleted & hasAssignedStudents checks)
│   ├── RouteStop.php                   # Pivot: stop_order, morning & afternoon scheduled times
│   ├── Vehicle.php                     # Vehicle model (capacity, fitness expiry, canBeAssigned check)
│   ├── StaffAssignment.php             # Vehicle, driver, attendant & shift assignments
│   ├── Student.php                     # Student enrollment, assigned route & stop
│   └── Trip.php                        # Generated operational daily trip
└── Services/
    ├── TripService.php                 # Automated trip generation & delay tracking
    ├── DelayCauseAnalyzer.php          # Heuristic root cause analysis for transit delays
    └── BillingService.php              # Monthly student invoicing and dues enforcement

resources/views/
├── routes/
│   ├── index.blade.php                 # Route list & standalone stop manager
│   ├── create.blade.php                # New route form
│   └── edit.blade.php                  # Timetable scheduler & stop reordering
├── vehicles/
│   ├── index.blade.php                 # Fleet overview with fitness validity KPIs
│   ├── create.blade.php                # New vehicle registration form
│   ├── edit.blade.php                  # Vehicle update form with expired certificate warning
│   └── show.blade.php                  # Vehicle details, crew assignments & trip logs
└── trips/
    └── index.blade.php                 # Daily trips overview & generation trigger
```

---

## Local Development & Setup

### 1. Requirements
* PHP ^8.2 (with `pdo_sqlite` or `pdo_mysql`, `mbstring`, `openssl`)
* Composer
* Node.js & NPM (for frontend asset compilation)

### 2. First-Time Setup (Windows PowerShell)
Run these commands from the project directory. If you have not cloned the repository yet, clone it first and change into its directory.

```powershell
# Install PHP dependencies
composer install

# Create local environment configuration if it does not exist
if (!(Test-Path .env)) { Copy-Item .env.example .env }

# Create the SQLite database file if it does not exist
if (!(Test-Path database\database.sqlite)) { New-Item database\database.sqlite -ItemType File | Out-Null }

# Generate the application key, migrate the database, and create demo accounts
php artisan key:generate
php artisan migrate --seed

# Install JavaScript dependencies and build frontend assets
npm.cmd ci
npm.cmd run build
```

### 3. Run the Project
Open two PowerShell terminals in the project directory:

```powershell
# Terminal 1: start the Laravel application
php artisan serve
```

```powershell
# Terminal 2: start the frontend development server
npm.cmd run dev
```

Open the URL printed by `php artisan serve` (usually `http://127.0.0.1:8000`). Keep both terminals running while using the app. Use `npm.cmd` in PowerShell to avoid PowerShell's script execution policy blocking `npm`.

### 4. Demo Accounts
After running `php artisan db:seed`, all demo accounts are seeded with password: `password` (set `DEMO_PASSWORD` to use another; it is required in production and only applies when an account is first created)

| Role | Email |
| :--- | :--- |
| **Provider Admin** | `admin@example.com` |
| **Dispatcher** | `dispatcher@example.com` |
| **Driver** | `driver@example.com` |
| **Attendant** | `attendant@example.com` |
| **Guardian** | `guardian@example.com` |

### 5. Run Tests
Run the test suite from the project directory; the Laravel server does not need to be running:

```powershell
# Run all automated tests
php artisan test

# Run Sprint 1 feature tests
php artisan test --filter=RouteManagementTest
php artisan test --filter=FleetManagementTest
```

The current suite has one known failure in `tests/Feature/ExampleTest.php`: it expects `/` to return HTTP 200, but `/` redirects to the authenticated dashboard and returns HTTP 302. The other tests pass.
