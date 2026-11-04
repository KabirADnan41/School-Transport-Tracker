# School Transport Tracker (CSE470)

A multi-tenant Laravel MVC web application for managing school transport routes, vehicles, live GPS tracking, boarding attendance, verified guardian handovers, incident management, and monthly transport fee billing.

## Tech Stack
- **Backend:** PHP 8.x, Laravel
- **Frontend:** Blade Templates, Tailwind CSS, Leaflet + OpenStreetMap
- **Database:** MySQL 8
- **Real-time:** Laravel Reverb

## MVC Structure Overview
- `app/Models/` — Eloquent models representing all entities (Routes, Stops, Vehicles, Trips, Students, BoardingEvents, Invoices, etc.)
- `app/Http/Controllers/` — Thin controllers handling request validation and delegating to services
- `app/Services/` — Multi-model business workflows (`TripService`, `ReconciliationService`, `BillingService`)
- `resources/views/` — Role-based Blade views (`driver/`, `attendant/`, `guardian/`, `dispatcher/`, and admin resource views)
- `routes/web.php` — Application routes mapped to MVC controllers
