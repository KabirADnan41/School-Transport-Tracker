# Change log

Newest entries last. Each entry is written before independent review (global CLAUDE.md §27).

## 2026-11-18 — F6 Automatic trip generation (completion, partial: holidays pending)

- **Branch:** `feature/f6-automatic-trip-scheduling` (from `origin/main` @ `99098e69`). Local only, not pushed.
- **SRS:** F6, Sprint 1. "Dispatcher clicks 'Generate trips' to create morning and afternoon trips for every active route for a chosen date; holidays are skipped and duplicate trips are prevented." Actor: Dispatcher. View `trips/index`, controller `TripController`, models `Trip`, `TripStop`.
- **Existing implementation preserved.** `TripService::generateDailyTrips`, `TripController::generate`, the `trips:generate` command, the 05:00 schedule, the `(route_id, trip_date, shift)` unique key and the existing `TripSchedulingTest` are untouched in behaviour. Only the gaps below were closed.

### Re-verified against current code (earlier audit findings)

| Finding | Result |
|---|---|
| Weekday generation exists | Confirmed (`config('transport.operating_days')`, default Sun-Thu) |
| Duplicate prevention | Confirmed: existence check plus DB unique key |
| Holiday exclusion missing | **Confirmed absent; NOT implemented here** (see Open decision) |
| Missing assignments not reported | Confirmed; fixed |
| Duplicate-key race unhandled | Confirmed; fixed |
| Scheduler only runs with server cron | Confirmed; application side already wired, documented in `routes/console.php` |

### Changes made

| File | Change |
|---|---|
| `app/Services/TripService.php` | (1) active routes with no active assignment for a shift are now listed in `skipped` (`unassignedShiftReasons`); (2) the trip insert catches `UniqueConstraintViolationException` and reports "already scheduled" instead of failing; (3) an assignment whose vehicle or driver belongs to another provider is refused with a reason; (4) `createTrip` changed `private` to `protected` so the race path can be tested |
| `tests/Feature/TripGenerationTest.php` | New, 23 tests, synthetic data only, independent of the demo seeder |

No migration, route, view or controller change was needed.

### Open decision (blocks only the holiday rule)

The SRS requires holidays to be skipped but does not say where holidays come from. Options awaiting the owner: (a) a config/env list of dates, (b) a per-provider `holidays` table the admin manages, (c) another source. This changes the data model, so it is deliberately not guessed. Nothing hardcodes public holidays.

### Technical impact and risks

- `skipped` now also contains "no active staff assignment" lines for unstaffed active route/shift pairs; the Trips page already prints `skipped` as details. The only existing assertion on `skipped` is a substring check and is unaffected.
- Scheduler: `trips:generate` runs `dailyAt('05:00')` in the app timezone (`Asia/Dhaka` default) with `withoutOverlapping`. It only fires if the host runs `* * * * * php artisan schedule:run` (or `schedule:work`). **Not verified at runtime.** A missed run is recoverable: generation is idempotent, the dispatcher can press Generate, or run `php artisan trips:generate --date=YYYY-MM-DD`.

### Verification

- **Not executed.** PHP, Composer and MySQL 8 are not installed on this machine, so neither the suite nor `php -l` ran. No claim of passing tests is made.
- The race test simulates the unique-key failure by throwing the exception from an overridden `createTrip`; it does not exercise a real concurrent insert.
- Known untested: MySQL 8 behaviour, real cron execution.
