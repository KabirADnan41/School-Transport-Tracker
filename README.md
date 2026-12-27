# School Transport Tracker (CSE470)

## Project Overview

School Transport Tracker is a web application that helps schools and school-van operators run daily school trips safely. A provider (a school or an operator) manages routes, stops, vehicles, staff and students; drivers and attendants run each trip; guardians follow their own children and pay transport fees. Each provider's data is kept separate from every other provider's.

Release reference: commit `1fe0a3d`; 333 tests, 1955 assertions, passing on MySQL 8.0.46.

## Technology Stack

| Area | Choice |
|---|---|
| Language and framework | PHP `^8.2` (see [Prerequisites](#prerequisites)), Laravel 12 |
| Pattern | MVC with service classes |
| Views | Blade templates, Tailwind CSS loaded from its CDN |
| Database | MySQL 8; SQLite for development and testing |
| Maps | Leaflet with OpenStreetMap tiles; OSRM and Overpass for road-following route lines |
| Real time | HTTP polling every 10 seconds. Laravel Reverb is installed but not used |
| Testing | PHPUnit 11 |

## Architecture

```text
Browser -> routes/web.php -> middleware (auth, role) -> Controller -> Service -> Eloquent Model -> Database
                                                          |
                                                          +-> Blade view or JSON
```

| Path | Contents |
|---|---|
| `app/Http/Controllers` | Request validation, authorization checks and responses |
| `app/Http/Middleware` | `EnsureRole`, used as `role:admin,dispatcher` |
| `app/Services` | Business rules that span several models (trips, boarding and handover, billing, notices) |
| `app/Models` | Eloquent models and data rules |
| `app/Console/Commands` | Scheduled tasks |
| `resources/views` | One folder per area or role |
| `database/migrations`, `database/seeders` | Schema and local demo data |
| `tests` | Automated tests |

## User Roles

| Role | Main tasks |
|---|---|
| Provider admin (`admin`) | Transport setup, trips, alerts, guardian links, pickup approval, fees, payments, notices. No boarding, handover, incident, absence or route change screens |
| Dispatcher (`dispatcher`) | Routes, vehicles, staff, students, trips, alerts, incidents, route change decisions, notices, view absences, record final handovers, correct boarding marks (and mark boarding when a trip has no working attendant) |
| Driver (`driver`) | Pre-trip checklist, run the trip, share location, mark stop arrivals, report incidents |
| Attendant (`attendant`) | Mark boarding, hand children over, report incidents |
| Guardian (`guardian`) | Track the bus, report absences, request route changes, nominate pickup persons, pay fees, read notices |

## Features

Sprint numbers follow the Software Requirements Specification (SRS).

| ID | Name | Sprint | Status on `main` | Short description |
|---|---|---|---|---|
| F1 | Route and stop management | 1 | Implemented | Ordered stops with scheduled times and reordering; a stop with students cannot be deleted |
| F2 | Fleet management | 1 | Implemented | Registration, capacity and fitness expiry; expired vehicles cannot be assigned |
| F3 | Staff management and assignment | 1 | Implemented | Driver and attendant assignment per route and shift, without double booking |
| F4 | Student enrollment and seat allocation | 1 | Implemented | Route and stop enrollment with capacity checks |
| F5 | Guardian linking and authorized pickups | 1 | Implemented | Guardians nominate pickup persons with a photo; the admin approves |
| F6 | Trip generation | 1 | Implemented | Morning and afternoon trips, skipping non-operating days, holidays and duplicates |
| F7 | Pre-trip safety checklist | 2 | Implemented | A trip cannot start until the mandatory items pass |
| F8 | Live location tracking | 2 | Implemented | Driver's phone sends its position every 10 seconds; maps poll for it |
| F9 | Stop arrival and progress | 2 | Implemented | Current stop, stops remaining and expected times |
| F10 | Delay alerts | 3 | Implemented | Alerts for late stops (default 10 minutes; the SRS says 15) |
| F11 | Boarding attendance | 2 | Implemented | Boarded, absent or no-show for each child, with guardian notification |
| F12 | Planned absence requests | 2 | Implemented | Guardian reports an absence before a cut-off (default 06:00 on the first day) |
| F13 | Head-count reconciliation | 3 | Implemented | A trip cannot close while a child is unaccounted for; missing-child alert |
| F14 | Verified handover with daily PIN | 3 | **Not implemented** | No PIN or lock-out. A handover is recorded with an approved pickup person or a written note |
| F15 | Unattended drop exception | 3 | Implemented | "No one at stop" keeps the case open and alerts the dispatcher and guardian |
| F16 | Incident reporting and resolution | 3 | Implemented | Report with photo; open, in progress, resolved with a note |
| F17 | Fee invoicing and payments | 4 | Implemented | Monthly invoices, recorded payments and sandbox online payments |
| F18 | Dues reminders and suspension | 4 | Implemented | In-app reminders; suspension 15 days after the due date, lifted on payment |
| F19 | Route change requests | 4 | Implemented | Guardian requests, dispatcher decides, change applies on its effective date |
| F20 | Notices and notifications | 4 | Implemented | Notices per route or for all routes; in-app notification list |

## Prerequisites

- Git
- **PHP 8.3 or newer for a development install.** `composer.json` allows `^8.2`, but the locked development tool `laravel/pint` requires PHP 8.3, so a plain `composer install` fails on 8.2.
- PHP extensions: `ctype`, `curl`, `dom`, `fileinfo`, `mbstring`, `openssl`, `tokenizer`, `xml`, and `pdo_sqlite` or `pdo_mysql`. `intl` is recommended.
- Composer 2
- MySQL 8, unless you use SQLite

Node.js is **not** needed: the pages load Tailwind and Leaflet from CDNs, so there is nothing to build.

## Installation

### 1. Get the code and dependencies

Same commands in PowerShell, Linux and macOS:

```sh
git clone https://github.com/fabiheshaaa/School-Transport-Tracker.git
cd School-Transport-Tracker
composer install
```

### 2. Create the environment file

PowerShell:

```powershell
if (!(Test-Path .env)) { Copy-Item .env.example .env }
php artisan key:generate
```

Linux or macOS:

```sh
[ -f .env ] || cp .env.example .env
php artisan key:generate
```

Run `key:generate` only for a new installation; changing the key signs everyone out.

### 3a. Database: MySQL 8

In a MySQL client, with your own password:

```sql
CREATE DATABASE school_transport CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'stt'@'localhost' IDENTIFIED BY 'choose-a-password';
GRANT ALL PRIVILEGES ON school_transport.* TO 'stt'@'localhost';
```

Then set these lines in `.env`:

```ini
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=school_transport
DB_USERNAME=stt
DB_PASSWORD=choose-a-password
```

### 3b. Database: SQLite (quickest)

Keep `DB_CONNECTION=sqlite` from `.env.example` and create the file.

PowerShell:

```powershell
if (!(Test-Path database\database.sqlite)) { New-Item database\database.sqlite -ItemType File | Out-Null }
```

Linux or macOS:

```sh
touch database/database.sqlite
```

### 4. Create the tables and demo data, then run

```sh
php artisan migrate
php artisan db:seed
php artisan serve
```

Open `http://127.0.0.1:8000`. An internet connection is needed for styling and maps.

To create today's trips without waiting for the scheduler, run `php artisan trips:generate`. The default operating days are Sunday to Thursday; use `--date=YYYY-MM-DD` for another day.

On Windows, if route lines are not drawn along roads because PHP has no CA certificate bundle, set `TRANSPORT_ROUTING_CA_BUNDLE` in `.env` to the path of a `cacert.pem` file.

## Demo Accounts

**Local demonstration only. Never seed these into a public or production system.** Every password is `password`.

| Role | Email |
|---|---|
| Provider admin | `admin@example.com` |
| Dispatcher | `dispatcher@example.com` |
| Driver | `driver@example.com`, `driver2@example.com`, `driver3@example.com` |
| Attendant | `attendant@example.com`, `attendant2@example.com` |
| Guardian | `guardian@example.com`, `guardian2@example.com` |

The seeder also creates the provider "Sunrise School Transport" with routes, stops, vehicles (one with an expired certificate, on purpose), assignments, students and last month's invoices. Running it again resets the demo passwords. Running the seeder again also resets demo passwords, route fees, stop times, vehicles and crew assignments.

## Scheduler and Background Services

Times use the application timezone (`APP_TIMEZONE`, default `Asia/Dhaka`). They are defined in `routes/console.php`.

| Command | When | Purpose |
|---|---|---|
| `transport:warm-routes` | Daily 03:30 | Fetch road paths between stops |
| `route-changes:apply` | Daily 04:30 | Apply approved route changes that are due |
| `trips:generate` | Daily 05:00 | Create the day's trips |
| `trips:check-delays` | Every minute | Raise delay alerts |
| `billing:generate-invoices` | 1st of the month 06:00 | Create monthly invoices |
| `billing:enforce-suspensions` | Daily 07:00 | Suspend or restore service |
| `billing:send-reminders` | Daily 08:00 | Send payment reminders |

Locally, run `php artisan schedule:work` in a second terminal. On a Linux server, add one cron entry:

```cron
* * * * * cd /path/to/School-Transport-Tracker && php artisan schedule:run >> /dev/null 2>&1
```

On Windows, use a Task Scheduler task that runs `php artisan schedule:run` every minute.

No queue worker and no Reverb server are needed: the application queues no jobs and broadcasts no events. `composer run dev` and `composer run setup` come from the Laravel skeleton and expect Node.js (and, for `dev`, tools that may not work on Windows); you do not need them.

## Running Tests

If you have cached configuration, run `php artisan config:clear` first, or the tests could use (and wipe) your configured database.

By default the tests use an in-memory SQLite database (`phpunit.xml`), so `pdo_sqlite` is required. No server has to be running.

```sh
php artisan test
php artisan test --filter=BoardingAttendanceTest
```

Latest recorded result: 333 tests, 1955 assertions, on MySQL 8.0.46 at commit `1fe0a3d`. On the default SQLite setup one test is skipped (332 pass).

### Testing against MySQL

**Warning: the tests delete every table in the database they connect to.** Create a separate, empty database (for example `school_transport_test`, with its own user as in step 3a) and never point the tests at a database whose data you want to keep. Environment variables set in the shell override `phpunit.xml`.

PowerShell:

```powershell
php artisan config:clear
$env:DB_CONNECTION = 'mysql'
$env:DB_HOST = '127.0.0.1'
$env:DB_DATABASE = 'school_transport_test'
$env:DB_USERNAME = 'stt_test'
$env:DB_PASSWORD = 'your-test-password'
php artisan test
Remove-Item Env:DB_CONNECTION, Env:DB_HOST, Env:DB_DATABASE, Env:DB_USERNAME, Env:DB_PASSWORD
```

Linux or macOS:

```sh
php artisan config:clear
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=school_transport_test \
DB_USERNAME=stt_test DB_PASSWORD=your-test-password php artisan test
```

Make sure `DB_URL` is not set in your shell, as it would override these values.

## Hosting and Deployment Prerequisites

- Point the web server's document root at `public/`, never at the project root.
- Set `APP_ENV=production`, `APP_DEBUG=false`, the real `APP_URL` and a private `APP_KEY`.
- Use HTTPS. Browsers only share a driver's location on a secure origin (or `localhost`). Set `SESSION_SECURE_COOKIE=true`.
- Install with `composer install --no-dev --optimize-autoloader`, then run `php artisan migrate --force` after backing up the database. **Do not run `db:seed`.**
- Make `storage/` and `bootstrap/cache/` writable by the web server user.
- Pickup and incident photos are stored privately in `storage/app/private` and served only after an access check. Do not expose that folder, and include it in backups. `php artisan storage:link` is not needed for them.
- Add the scheduler cron entry above.
- Deploy while no trip is in progress: a trip that is already running takes its roster late.
- **Online payments are not ready for production.** The sandbox gateway moves no money and is refused when `APP_ENV=production`. A real gateway must implement `App\Services\Gateways\PaymentGateway`.
- The application depends on outside services: the Tailwind and cdnjs CDNs, OpenStreetMap tiles, the public OSRM demo server (`TRANSPORT_ROUTING_URL` can point to your own) and public Overpass servers. Check their usage policies before real use.

## Known Limitations

- F14 (daily handover PIN, lock-out after wrong entries) is not implemented.
- There is no sign-up or provider onboarding screen, and no screen that creates admin or guardian accounts. Outside the demo data these must be created directly, for example by a developer.
- Notifications are in-app only: no SMS, email or push.
- Not built from the SRS overview: trip replay, route deviation and overspeed alerts, moving a trip to another vehicle after a breakdown, progressive web app support and ETA prediction. The SRS R8 item "review operational performance" is also not built.
- F10's default delay threshold is 10 minutes, not the 15 in the SRS (`TRANSPORT_DELAY_ALERT_MINUTES`).
- A multi-day absence cannot be shortened after the first day's cut-off.
- A child who is suspended when a trip starts is not on its head-count roster and cannot be recorded, even if they board.
- If the assigned attendant does not show up but is still active in the system, the dispatcher cannot mark in their place, so the trip cannot be closed. Marking the absent attendant inactive lets the dispatcher mark instead.
- Enrolling or moving a student directly does not reserve seats already promised to approved route changes; such a change is then blocked when it falls due.
- The pages use the Tailwind CDN build, which Tailwind does not recommend for production.
- MySQL row locking and browser behaviour have only been partly verified; see `log.md`.

## Academic Compliance

Course: CSE470, Software Engineering.

### Team attribution (from git history)

This lists commit authors as recorded in git; it is not a measure of effort.

| Commit author | Work visible in that author's commits |
|---|---|
| fabiheshaaa | Database migrations; trip scheduling, delay alert and billing base; F8, F9; F17, F18 work; road-following route lines; login and dashboard design |
| lubabatasin | F1, F2, F15, F16; documentation |
| Hasan / Rabbi Mohammad (GitHub `hez3n`) | Role-based login and dashboards; F3, F4, F7 |
| KabirADnan41 | Pull request merge |
| Claude Code commit identities | See AI usage disclosure below |

TODO (team): confirm names and add each member's own contribution statement.

### AI usage disclosure

Based on commit authors in git history. AI use that is not visible there must be added by the team.

| Feature or task | AI tool | How it was used | Team can explain the code (Yes/No) |
|---|---|---|---|
| F5, F6 | Claude Code | Implementation, review fixes and tests | TODO |
| Sprint 1 integration (F5, F6) | Claude Code | Merging, accessibility fixes and verification | TODO |
| F11, F12, F13, F19, F20 | Claude Code | Implementation, review fixes and tests | TODO |
| Code review and verification | Claude Code | Reviews and test runs recorded in `log.md` | TODO |
| This README | Claude Code | Drafted from the repository and SRS | TODO |
| F1, F4, F15 safety fixes | Claude Code | Stop-removal, student-deletion and handover safety fixes, and one test fix | TODO |
| Other features | TODO | TODO (team to disclose) | TODO |
