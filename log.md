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
| `app/Services/TripService.php` | (1) active routes with no active assignment for a shift are now listed in `skipped` (`unassignedShiftReasons`); (2) the trip insert catches `UniqueConstraintViolationException` and reports "already scheduled" instead of failing; (3) an assignment whose vehicle, driver or attendant belongs to another provider is refused with a reason; (4) `createTrip` changed `private` to `protected` so the race path can be tested |
| `tests/Feature/TripGenerationTest.php` | New, 24 tests, synthetic data only, independent of the demo seeder |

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

### Review round 1 (Sonnet 5.5 xhigh, read-only): PASS WITH SUGGESTIONS, then corrections

No BLOCKER/HIGH findings. Findings and what was done:

| # | Finding | Action |
|---|---|---|
| 1 | LOW: the scheduler test depends on `routes/console.php` being loaded in the test app; cannot be confirmed without running | **Left.** It fails loudly (cannot pass falsely); confirm on the first real run |
| 2 | LOW: tenant guard checked vehicle and driver but not the attendant that `createTrip` also copies | **Fixed.** Guard now also covers the attendant (eager-loaded); new test |
| 3 | LOW: race test threw on every insert, so it did not prove the run continues | **Fixed.** Only the morning insert collides; test asserts the afternoon trip is still created and the morning is reported as already scheduled |
| 4 | LOW: unstaffed message could read wrongly on a re-run | **Fixed.** Now "no active staff assignment for this shift, so no trip can be created." |
| 5 | SUGGESTION: HTTP test should assert the session `details` | **Done** |

Not addressed: a MySQL deadlock (error 1213) inside the insert is still uncaught (acceptable edge). Verification after corrections: still **not executed** (no PHP). Re-review of the corrective diff requested.

### Test execution (added after the toolchain was set up on D:)

PHP 8.3.36 and Composer 2.11.2 were installed on D: (SHA-256 verified), `composer install` run from `composer.lock`. Local `.env` is untracked.

- `php -l` on every changed PHP file: no syntax errors.
- `php artisan test --filter=TripGenerationTest`: **24 passed (77 assertions)**, including the scheduler-registration test (the reviewer could not confirm it statically; it passes).
- Full suite: **53 passed, 1 failed**. The existing seeder-based `TripSchedulingTest` and `MonthlyBillingTest` pass. The failure is `Tests\Feature\ExampleTest` (skeleton test expecting 200 on `/`), which fails identically on the F5 branch; `main` redirects `/` to the dashboard. This branch changes no routes or views, so it is pre-existing and was left alone.
- Executed on SQLite in memory (per `phpunit.xml`). **MySQL 8 behaviour is unverified**, as is real cron execution of the 05:00 schedule.

## 2026-11-18 — F6 holidays: per-provider holiday table (owner-approved design)

Branch `feature/f6-automatic-trip-scheduling`. Closes the "holidays pending" gap above. Owner decision: each provider keeps its own holiday table; no public holidays are hard-coded and no wider calendar feature is built.

### Changes made
- `database/migrations/2026_11_18_000020_create_holidays_table.php` (new): `holidays(id, provider_id FK cascade, date, name<=120, timestamps)` with `UNIQUE(provider_id, date)`.
- `app/Models/Holiday.php` (new): `forProvider` scope, `forProviderOn(providerId, date)` lookup (uses `whereDate`, because the `date` cast stores `Y-m-d 00:00:00`).
- `app/Services/TripService.php`: after the operating-day check, `generateForDate` returns early with a skip reason naming the holiday when the provider has one on that date. Weekday and assignment logic untouched; it still runs for every provider independently, so another provider's holiday never applies.
- `app/Http/Controllers/HolidayController.php` + `resources/views/holidays/index.blade.php` (new): list / add / remove. Provider always comes from the signed-in user (never from the request); destroy returns 404 for another provider's row; duplicate date gives a `date` validation error, including when a concurrent insert wins (`UniqueConstraintViolationException` caught).
- `routes/web.php`: three routes inside the existing `role:admin,dispatcher` group. `DashboardController`: Holidays link for both roles.
- Tests: new `tests/Feature/HolidayTest.php` (12 tests: create, validation, tenant separation, authorization, duplicate and lost-race handling); 6 holiday tests added to `TripGenerationTest` (exclusion, other-provider unaffected, other date unaffected, repeated runs and removal then idempotent regeneration, button message, scheduled command).

### Technical impact and risks
- New table only; no existing table altered. Existing generation behaviour is unchanged when a provider has no holidays.
- Who may manage holidays is my interpretation (the SRS is silent): admin and dispatcher, the roles that already generate trips. Flagged for owner confirmation.
- Existing trips are not cancelled when a holiday is added after generation; only future generation is affected.

### Implementation decisions
- Table over config/env/hard-coded list: required for per-provider scope and editable without a deploy. Unique `(provider_id, date)` is safe because a provider cannot meaningfully have two holidays on one date.
- Test harness note: a raw `DB::table` insert stores `2026-12-16`, the model stores `2026-12-16 00:00:00` on SQLite, so the lost-race test inserts the competitor through the model. This is a SQLite storage-format artifact; MySQL `date` columns normalise both.

### Verification (SQLite in-memory only)
- `php -l` clean on all changed files.
- `HolidayTest` 12 passed; `TripGenerationTest` 30 passed; full suite 71 passed, 1 failed. The failure is the pre-existing `Tests\Feature\ExampleTest` (`/` redirects 302 to `/dashboard`), identical on `main`.
- Not verified: MySQL 8 (migration, unique index, error class), browser rendering of the Blade page, real cron run.

### F6 holidays — review round 1 (Sonnet 5.5 xhigh, read-only, commit 6950de6): PASS WITH SUGGESTIONS
No BLOCKER/HIGH. Tenant isolation, authorization, `whereDate` handling, race handling and test validity were checked and confirmed by the reviewer.

| # | Sev | Finding | Action |
|---|-----|---------|--------|
| 1 | MEDIUM | Flash said "No trips will be generated" though trips already made for that day remain | Fixed: wording is "No new trips…", and a count of the provider's non-cancelled trips already on that date is appended. Holidays deliberately do not cancel trips (that would be a new behaviour; owner decision). Test added. |
| 2 | LOW | Redundant `trim()` after TrimStrings middleware | Removed. Existence pre-check kept as the friendly path beside the unique-violation catch. |
| 3 | LOW | `date_format` accepts years 0000-9999 (MySQL strict-mode risk) | Fixed: `after_or_equal:2000-01-01`, `before:2100-01-01`; tests added. |
| 4 | LOW | `provider_id` compared raw against an int-typed id | Fixed: cast to int. |
| 5 | LOW | Field errors not linked to inputs; small Remove button | Deferred (layout shows errors globally; browser rendering unverified). |
| 6 | LOW | Test gaps | Added: null-provider 403, HTML escaping of a name, the existing-trips warning, year bounds. Pagination and the "(past)" marker not covered. |
| 7 | LOW | Name may contain control characters | Deferred: same-tenant staff only, negligible. |
| 8 | SUGGESTION | Unused `provider()` relation | Removed. |

Verification after fixes (SQLite): full suite 74 passed, 1 failed (pre-existing `ExampleTest`, 302 vs 200). MySQL 8 and browser still unverified.

### F6 holidays — re-review of corrections (same reviewer, commit 31e876d): PASS WITH SUGGESTIONS
All fixes confirmed correct; no BLOCKER/HIGH/MEDIUM. Optional suggestions taken: the warning test now also proves a cancelled trip is excluded from the count; the accepted year-range edges (2000-01-01, 2099-12-31) have an acceptance test; a spacing nit fixed. Final run (SQLite): full suite 75 passed, 1 failed (pre-existing `ExampleTest`).

## 2026-11-18 — F6 holidays: accessibility and control-character handling (deferred review items 5 and 7)

Branch `feature/f6-automatic-trip-scheduling`. Minimal changes; business rules untouched.

### Changes made
- `resources/views/holidays/index.blade.php`: each field's error is now shown next to its input (`<p id="date-error">` / `id="name-error"`), and the input gets `aria-invalid="true"` and `aria-describedby` pointing at it only when that field has an error. The global alert summary in the layout is unchanged.
- `app/Http/Controllers/HolidayController.php`: the name must match `/^[^\p{Cc}]+$/u`, i.e. no control characters (line breaks, tabs, NUL, bell, carriage return), with a plain-language message. Only `\p{Cc}` is refused on purpose: zero-width joiner/non-joiner (format characters) are still accepted because Bengali text needs them.
- `tests/Feature/HolidayTest.php`: +4 tests — control characters rejected (5 variants); ordinary, Bengali and ZWJ/ZWNJ names accepted; a field error is tied to its own input (and the other field is not flagged), for both a name error and the duplicate-date error; a clean form carries no error markup.

### Verification (SQLite)
- RED confirmed: with the app and view changes stashed, the control-character and association tests FAIL; they pass with the changes (the clean-form test is a guard and passes either way).
- `HolidayTest` 19 passed; full suite 79 passed, 1 failed (pre-existing `ExampleTest`, 302 vs 200, unchanged).
- Not verified: how a screen reader or browser actually announces the association (no browser run yet).

### F6 a11y / control characters — review round 1 (Sonnet 5.5 xhigh, read-only, commit 72f3c24): PASS WITH SUGGESTIONS
No BLOCKER/HIGH/MEDIUM. Reviewer rendered the Blade fragment both ways (valid HTML), confirmed id uniqueness, label pairing, that invalid UTF-8 fails closed, and that Cf joiners are rightly allowed.

| # | Sev | Finding | Action |
|---|-----|---------|--------|
| 1 | LOW | `$` tolerates one trailing "\n", so the guarantee leaned on TrimStrings | Fixed: `\z` anchor; a validator-level test proves the rule alone rejects "ab\n". |
| 2 | SUGGESTION | U+2028/U+2029 (Zl/Zp, not Cc) accepted; name is echoed into line-based output | Taken: rule is now `[^\p{Cc}\p{Zl}\p{Zp}]`; message updated; tests added. Zero-width joiners (Cf) still allowed for Bengali. |
| 3 | LOW | Tests could be tighter | Taken: association asserted on the input element itself (regex on the tag) for both fields, the message text asserted, DEL / C1 / U+2028 / U+2029 / invalid UTF-8 cases added, stored ZWJ/ZWNJ names asserted. |
| 4 | LOW | Generic message also shown for invalid UTF-8 | No action (fails closed). |
| 5 | LOW | `flex items-end` form: an errored field grows a line, so inputs sit at different heights | Deferred until a browser run (visual only). |

Verification (SQLite): full suite 80 passed, 1 failed (pre-existing `ExampleTest`).

### F6 a11y / control characters — re-review (same reviewer, commit fd73250): PASS WITH SUGGESTIONS
Regex identical in controller and test; message strings identical; HTML assertions anchored per `<input>` with `[^>]*` so they cannot span tags; invalid UTF-8 reaches the rule over HTTP and fails closed. One LOW test weakness (the "does not rely on trimming" test validated its own copy of the regex): fixed by posting `"ab\n"` through the real route with `TrimStrings` disabled. RED proven by mutation: with the controller anchor changed to `$` the test FAILS; with `\z` it passes. (A first mutation attempt via `sed` silently did not apply and proved nothing; it was redone with an exact edit and verified by `git diff`.) This last test-only change was not re-reviewed separately. Final F6 run (SQLite): 80 passed, 1 failed (pre-existing `ExampleTest`).

## 2026-11-18 — F6 verification on MySQL 8.0.46, scheduler and browser (owner-approved verification phase)

Branch `feature/f6-automatic-trip-scheduling`. Private disposable MySQL 8.0.46 (official ZIP from dev.mysql.com, vendor MD5 matched and GPG signature "Good", key fingerprint BCA4 3417 C3B4 85DD 128E C6D4 B7B3 B788 A8D3 785C; the fetched key copy is flagged expired although the signature is dated April 2026), loopback 127.0.0.1:3307, own datadir, not a service, separate from the MariaDB service which was never touched. A guard checked host, port, database name, server version and datadir before every run.

### MySQL 8 results
- Full suite: 80 tests, 79 passed; only the stale `ExampleTest` fails (fixed on `test/example-test-root-redirect`). Tables were wiped first and rebuilt by the tests, proving MySQL was used.
- `holidays` migration: rollback and re-apply fine; `UNIQUE(provider_id, date)` raises error 1062 for the same provider and date, allows the same date for another provider; deleting a provider cascades its holidays.
- Concurrency (real `POST /trips/generate` and `POST /holidays` in 8 parallel PHP processes behind a timing barrier, real session cookie, 3 rounds each): 8 simultaneous "Generate trips" produce exactly the 4 trips a single run makes, no duplicate (route, date, shift), the "created" counts across the 8 responses sum to 4; 8 simultaneous clicks on a holiday create 0 trips; 8 simultaneous attempts to add one holiday date produce 1 row and 7 validation errors. 0 server errors. MySQL raised 97 duplicate-key errors, all absorbed, and 0 deadlocks / lock-wait errors.
- `lockForUpdate`: F6's generation uses a transaction plus the unique key and no row lock; the only `lockForUpdate` in these branches is F5's admin decision (tested in the F5 entry) and an older one in billing outside both features.

### Scheduler (isolated MySQL scratch database, nothing installed in Task Scheduler/cron)
`trips:generate` is registered `0 5 * * *` with `withoutOverlapping`; the app timezone is Asia/Dhaka and the schedule follows it (not due 04:59 Dhaka, due 05:00 Dhaka, NOT due 05:00 UTC, due 23:00 UTC the day before). A real `schedule:run` at a faked 05:00 spawned the real command: 4 trips; a second run: still 4, no duplicates; a holiday stops the scheduled run from creating trips for that provider; adding a holiday does not cancel existing trips; the command prints "N trip(s) created" and the skip reasons (unfit vehicle, unstaffed route), and names a holiday. Deployment needs: an OS entry that runs `php artisan schedule:run` EVERY minute (Linux `* * * * * cd /path && php artisan schedule:run >> /dev/null 2>&1`, or a Windows Task Scheduler task repeating every minute), the same PHP/user/environment as the web app, the server clock/timezone correct, and a cache store that supports locks (`database` or `redis`, not `array`/`file` across processes) for `withoutOverlapping`. Not verified: a real wall-clock 05:00 firing and the OS-level trigger itself.

### Browser (Brave Nightly 158 via the cached Playwright library; synthetic data; private MySQL)
25 of 25 checks pass on the final code: access control (guest 302; guardian/driver 403 on holidays and generation; dashboard link only for admin/dispatcher), add/duplicate/control-character/Bengali-ZWJ/year-range cases with the error tied to its input (aria-invalid + aria-describedby), delete with confirm dialog, tenant separation (provider B sees none of A's holidays, can add the same date, cannot delete A's holiday: 404), Generate trips (4 created, skip reasons shown, second click 0 new + "already scheduled", holiday day creates nothing and names it, non-operating Friday explained, holiday added after generation warns that existing trips are unchanged, provider B creates nothing and sees none of A's trips, invalid date handled), labels and button names, no console errors.
Defects found by the browser and fixed here:
1. Layout shift (the owner asked): with `items-end`, an error under one field left the date and name inputs 22px apart. Fix: `items-start` plus `sm:mt-6` on the button. Measured after: date, name and button tops equal (219/219/219 before an error, 289/289/289 after).
2. Phone overflow on `/trips`: the page was 639px wide on a 390px screen because the `sr-only` "Open" header text is absolutely positioned and its scroll wrapper was not `relative`. This is a pre-existing line in `trips/index.blade.php` (not F6 code) but it is the page holding the Generate trips button, so a one-class fix (`relative`) is included. The same latent pattern was fixed in the holidays view.
Harness mistakes (a fetch from a blank page, etc.) were fixed in the script, not in the app.

### Verification after the view fixes
SQLite full suite unchanged (see the line below this entry's commit). Not verified: a physical phone; browsers other than Brave.

### Review of the view fixes (fresh Sonnet 5.5 xhigh, read-only) and corrections — 2026-11-18
Verdict: PASS WITH SUGGESTIONS. Findings and what was done:
- MEDIUM (confirmed by measurement, my earlier fix was incomplete): `sm:mt-6` on the Add-holiday button only applied from 640px, but the button can share a row with the inputs below that. Measured in Brave before the fix: button 24px above the inputs at 390, 412, 540, 600 and 639px. Fixed by using plain `mt-6` (1.5rem = label line 1.25rem + input `mt-1` 0.25rem). Measured after: button top equals the input top at 390, 412, 540, 600, 639, 640, 900 and 1280px; when the button wraps onto its own row (360 and 450px) it simply has extra space above it; no horizontal page overflow at any tested width (scrollWidth = innerWidth).
- LOW (done): the Blade comment now states the real arithmetic.
- LOW (done): the earlier entry above says "SQLite full suite unchanged (see the line below this entry's commit)"; that line did not exist. The actual result is recorded here: before this correction the F6 SQLite suite was 81 tests, 80 passed, 1 failed (the stale `ExampleTest`, fixed on `test/example-test-root-redirect`), run on the committed view fixes.
- Optional, not applied: `border border-transparent` on the button to make it 38px like the inputs (2px bottom mismatch); the same latent `sr-only`-in-non-relative-scroller pattern exists in `invoices/dues.blade.php`, `invoices/index.blade.php` and `trips/show.blade.php`, none touched by F6 — reported to the owner, not fixed here.
- No test asserts on these classes; layout is covered only by the browser measurements, not by PHPUnit.

### Correction to the MySQL test count — 2026-11-18
The entry above says 80 tests / 79 passed on MySQL; that figure was taken before the final test additions. Re-run on the final code (HEAD of the view-fix commit) against the private MySQL 8.0.46 (identity guard OK, database `stt_scratch`): 81 tests, 80 passed, 1 failed — only the stale `ExampleTest` (fixed on `test/example-test-root-redirect`). The SQLite run gives the same 81/80/1. The re-review of the alignment correction returned PASS.
