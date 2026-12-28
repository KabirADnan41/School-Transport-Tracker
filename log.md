# Change log

Newest entries last. Each entry is written before independent review (global CLAUDE.md §27).

## 2026-11-18 — F5 Guardian linking & authorized pickups

- **Branch:** `feature/f5-guardian-authorized-pickups` (from `origin/main` @ `99098e69`). Local only, not pushed.
- **SRS:** F5, Sprint 1. "Link guardians to students; guardians add pickup persons (name, relation, phone, photo) that the admin approves." Actors: Admin, Guardian. Views `guardians/*`, `pickups/*`.
- **Written from scratch.** No code taken from the old boarding branch.

### Changes made

| File | Change |
|---|---|
| `app/Models/AuthorizedPickup.php` | Status constants, `$fillable` (replaces `$guarded = []`), `guardian()`/`student()`, `scopeForProvider()`, `canTransitionTo()` |
| `app/Models/Guardian.php` | Added `authorizedPickups()` relation only |
| `app/Services/GuardianPickupService.php` | New. `syncStudents`, `addPickup`, `removePickup`, `review`; photo stored on private `local` disk |
| `app/Http/Controllers/GuardianController.php` | Stub replaced: `index`, `edit`, `updateStudents` (admin only) |
| `app/Http/Controllers/AuthorizedPickupController.php` | Stub replaced: `index`, `create`, `store`, `destroy`, `approve`, `reject`, `photo` |
| `routes/web.php` | Replaced the two `Route::resource` lines for guardians/pickups with explicit role-gated routes (smallest change) |
| `resources/views/guardians/{index,edit}.blade.php`, `resources/views/pickups/{index,create}.blade.php` | Placeholders replaced with working Blade/Tailwind pages |
| `app/Http/Controllers/DashboardController.php` | Admin gets a "Authorised Pickups" link; guardians link description reworded |
| `tests/Feature/GuardianPickupTest.php` | New, 33 tests, synthetic data only |

No migration was needed: `guardian_student` and `authorized_pickups` (with `photo_path`, `approval_status`) already exist on `main`.

### Behaviour and decisions

- Admin-only: list guardians, link/unlink students, approve/reject. Guardian-only: add/remove own nominations. Admin and guardian: list and view photos. Dispatchers have no F5 access (SRS actors are Admin and Guardian).
- **Photo required** (SRS lists photo as one of the four fields). jpg/jpeg/png/webp, max 2 MB, SVG refused (`image` rule). Stored under `pickups/{provider_id}/` on the private `local` disk, served only via `pickups.photo` to the owning guardian or the provider admin, `Cache-Control: private, no-store`, `nosniff`. Deleted with the nomination.
- Approval workflow: pending to approved/rejected; an approval can be revoked and a rejection reconsidered; repeating the same decision is refused. Row re-read with `lockForUpdate` inside a transaction.
- Tenant isolation: every record is checked against the signed-in user's `provider_id` (404 across providers); link ids are validated with `Rule::exists(...)->where('provider_id', ...)` and re-checked in the service.
- Unlinking a child deletes that guardian's nominations for the child and their photos (the guardian can no longer vouch for that child).
- A guardian cannot nominate for a child that is not linked to them; the same phone cannot be listed twice per guardian and child.
- No edit screen for a nomination (delete and re-add): the SRS does not require one and editing an approved record would need an invented re-approval rule.
- Guardian accounts and students are not created here (F3/F4 scope); F5 links existing records.

### Technical impact and risks

- `routes/web.php`: `guardians.create/store/show/update/destroy` and `pickups.show/edit/update` no longer exist. They were routed to stub controllers that had no such methods. Searched `app resources routes database tests` for references to these routes: none.
- `AuthorizedPickup` now uses `$fillable`. No other code creates it on `main` (searched).
- Other branches (`sprint1_f123`/`db`) also edit `routes/web.php` near the replaced lines; expect a small textual conflict when merging.
- Security: photos are never publicly reachable; no raw SQL beyond a constant `CASE` ordering expression.

### Verification

- **Not executed.** PHP, Composer and MySQL 8 are not installed on this machine, so neither the test suite nor `php -l` could run. No claim of passing tests is made.
- Done instead: line-by-line self review; the PNG fixture was decoded and checked (signature, 1x1 IHDR, CRC).
- Known untested: MySQL 8 behaviour (`lockForUpdate`, `CASE` ordering), real browser rendering of the Blade pages.

### Review round 1 (Sonnet 5.5 xhigh, read-only): PASS WITH SUGGESTIONS, then corrections

Reviewer found no BLOCKER/HIGH application defects. Findings and what was done:

| # | Finding | Action |
|---|---|---|
| 1 | MEDIUM: fake uploads report MIME from the file name, so a text file named `photo.png` would pass validation and the test would fail | **Fixed.** Test now uses `notes.txt` and a comment says content sniffing is not simulated |
| 2 | LOW: phone regex accepted digit-less values; duplicate check compared raw strings | **Fixed.** Regex requires 6+ digits; duplicates compared on digits only; tests cover `++++++`, `((((((`, `12345` and three formats of one number |
| 3 | LOW: duplicate check not atomic, no unique index | **Deferred.** Needs a unique-index migration (schema change); accepted risk, double-submit could add a duplicate |
| 4 | LOW: duplicate/photo errors attached to the `name` key | **Fixed.** Service raises `ValidationException` with `phone` / `photo` / `student_id` keys; controller try/catch removed |
| 5 | LOW: DB cascades (guardian/student/user/provider delete) leave pickup photos on disk | **Deferred, documented.** Not reachable today (other controllers are stubs); whoever builds those deletes must call `GuardianPickupService::removePickup` or clean `pickups/{provider_id}` |
| 6 | SUGGESTION: accessible names for repeated buttons; reuse model transition rule and `STATUSES` in the view | **Done.** `aria-label` per person; view uses `canTransitionTo()` and `AuthorizedPickup::STATUSES` |
| 7 | SUGGESTION: duplicated `providerId()` helper | Left as is (two controllers; avoids editing the shared base `Controller`, which teammates also change) |
| 8 | SUGGESTION: missing tests | **Partly done.** Added guardian-without-profile test. Admin with null provider and concurrent approve not tested |

Verification after corrections: still **not executed** (no PHP). Re-review of the corrective diff requested.

### Test execution (added after the toolchain was set up on D:)

PHP 8.3.36 and Composer 2.11.2 were installed on D: (SHA-256 verified), `composer install` run from `composer.lock`. Local `.env` is untracked.

- `php -l` on every changed PHP file: no syntax errors.
- `php artisan test --filter=GuardianPickupTest`: first run **31 passed, 2 failed**; both failures were test-harness artifacts (a flash message leaking from the `nominate()` helper into the next page, and a "guest" test still acting as the guardian). Fixed in the tests only (`flushSession()`, `forgetGuards()`); no application change.
- After the fix: **33 passed (191 assertions)**.
- Full suite: **62 passed, 1 failed**. The failure is `Tests\Feature\ExampleTest` (skeleton test expecting 200 on `/`); `main` redirects `/` to the dashboard, unrelated to F5 and not modified here.
- Executed on SQLite in memory (per `phpunit.xml`). **MySQL 8 behaviour is still unverified** (e.g. `lockForUpdate`, `CASE` ordering).

## 2026-11-18 — F5 hardening: duplicate-submission race on pickup nominations

Branch `feature/f5-guardian-authorized-pickups`. Scope: F5 only (no F3/F4 or other features).

### Problem (confirmed real)
`GuardianPickupService::addPickup` checked "same person already listed" with a read, then inserted. Two simultaneous submissions (double-click, retry, two tabs) can both pass the read and both insert: two identical pending rows, two stored photos, two admin approvals for one person. Nothing in the schema prevented it.

### Changes made
- `database/migrations/2026_11_18_000030_add_phone_digits_unique_to_authorized_pickups_table.php` (new): adds `phone_digits` (string 20), backfills it from `phone`, then `UNIQUE(guardian_id, student_id, phone_digits)`. Duplicates in existing data are detected in PHP BEFORE any schema change and abort the migration with a message; nothing is deleted. Column add is guarded so a re-run is safe (MySQL cannot roll DDL back). `down()` drops the key and column.
- `app/Models/AuthorizedPickup.php`: `saving` hook derives `phone_digits` from `phone`, so it cannot drift and callers never supply it.
- `app/Services/GuardianPickupService.php`: `UniqueConstraintViolationException` on create is caught, the just-stored photo is deleted, and a `phone` ValidationException is raised (same message as the pre-check). The existing pre-check stays as the friendly fast path. Message moved to one constant.
- `tests/Feature/GuardianPickupTest.php`: +5 tests (DB refuses formatted duplicates; digits derived and follow updates; simulated lost race gives a `phone` error and leaves no orphan photo; legitimate nominations still allowed; a removed nomination can be re-made).

### Why this key is safe for legitimate records
The key includes guardian and child, so these remain allowed: the same person for a second child; the same person nominated by a second guardian of the same child; different people (different phones). It matches the rule the service already enforced, so no previously accepted behaviour changes.
Known limitation (owner may wish to decide): two different people who share one phone number (e.g. a household landline) cannot both be listed by the same guardian for the same child. This was already true at service level; the SRS is silent. Rejected nominations also still count, so a guardian removes a rejected one before re-nominating.

### SRS re-check (local PDF)
The SRS lists name, relation, phone and photo as the nomination fields and says an admin approves. Photo stays required; only Admin can approve or reject (guardians, dispatchers and other providers' admins are refused; covered by existing tests).

### Verification (SQLite only)
- `php -l` clean. `GuardianPickupTest` 38 passed. Full suite 67 passed, 1 failed: the pre-existing `ExampleTest` (302 vs 200), unrelated.
- Migration exercised by hand on an isolated scratch SQLite file (not a shared DB): aborts with duplicates present and leaves the schema untouched; succeeds after cleanup and backfills digits; rolls back and re-migrates.
- Not verified: MySQL 8 (index creation, `UniqueConstraintViolationException` mapping), browser behaviour of a real double-click.

### F5 hardening — review round 1 (Sonnet 5.5 xhigh, read-only, commit 37b106e): PASS WITH SUGGESTIONS
No BLOCKER/HIGH. Reviewer confirmed: the race is real; the key matches the existing service rule; no other write path bypasses the model hook (no factory/seeder/raw writes); catch ordering and photo cleanup are correct; the lost-race test cannot pass falsely.

| # | Sev | Finding | Action |
|---|-----|---------|--------|
| 1 | MEDIUM (owner decision) | Two different people sharing one phone cannot both be listed by one guardian for one child; rejected rows hold the key until removed | Not changed (pre-existing service rule; adding name to the key would reopen the duplicate path). Surfaced to owner. |
| 2 | LOW | `down()` may fail on MySQL (guardian_id FK index) | Fixed: `down()` adds a plain `guardian_id` index only if none exists, then drops the unique key. A second rollback cycle initially FAILED on SQLite (index already present); the `hasIndex` guard fixed it and 3 migrate/rollback cycles now pass on scratch SQLite. Unverified on MySQL 8. |
| 3 | LOW | Key depends on the model hook; `default('')` | Documented in the model; always write through the model. Default kept (needed to add a NOT NULL column to existing rows). |
| 4 | LOW | Migration loads whole table; abort message gives only a count | Fixed: `cursor()` streaming; message lists up to 20 offending ids (`#2 (duplicates #1)`). |
| 5 | LOW | No automated migration test | Deferred: verified by hand on scratch SQLite only (abort, backfill, rollback cycles). |
| 6 | SUGGESTION | Digit regex duplicated | Fixed: `AuthorizedPickup::digitsOf()` is shared by the hook and the service pre-check (the migration stays self-contained on purpose). |

Verification after fixes (SQLite): `php -l` clean; full suite 67 passed, 1 failed (pre-existing `ExampleTest`).

## 2026-11-18 — F5: pickup identity is now guardian + child + NAME + PHONE (owner-approved rule change)

Branch `feature/f5-guardian-authorized-pickups`. Owner decision: two different people may share one phone number. The phone-only uniqueness from the previous migration (000030) is replaced; duplicate-submission protection stays at database level. F5 only.

### SRS check (local PDF, F5/F14 rows)
F5: "guardians add pickup persons (name, relation, phone, photo) that the admin approves." The SRS says nothing about uniqueness, rejection, or re-nomination; F14 (Sprint 3, not built) has the attendant "select an approved pickup person". Consequences kept: photo required, Admin-only approval, only `approved` persons can ever qualify for handover. The pending/approved/rejected states come from the team's existing schema; no new approval rule was added. A rejected nomination stays listed with its status, and the guardian can remove it and nominate again (covered by a test).

### Changes made
- `database/migrations/2026_11_18_000040_make_pickup_identity_name_and_phone.php` (new follow-up; 000030 left intact): adds `name_key`, backfills it with `AuthorizedPickup::nameKey()`, adds `UNIQUE(guardian_id, student_id, phone_digits, name_key)`, THEN drops the old phone-only key (so the guardian FK always has an index). On MySQL `name_key` is `utf8mb4_bin`: MySQL's default `*_ci` collations are accent/case-insensitive and ignore some combining marks (e.g. the Bengali nukta) and would merge distinct names. `down()` refuses with "Nothing was changed" if people sharing a phone now exist, otherwise restores the old key and drops the column. Every step is guarded so a partial run can be repeated.
- `app/Models/AuthorizedPickup.php`: saving hook derives `phone_digits` and `name_key`; new `nameKey()` = Unicode NFC (needs intl; skipped gracefully without it), lower-case, whitespace runs collapsed, trimmed. Punctuation and joiners are kept on purpose.
- `app/Services/GuardianPickupService.php`: duplicate pre-check now matches on `phone_digits` + `name_key` (indexed columns); the unique-key violation is still caught, the just-stored photo deleted, and a `phone` validation error raised. Message: "A person with that name and phone number is already listed for this child."
- Tests: `GuardianPickupTest` updated for the new rule (+8 tests: shared phone allowed, same person typed differently refused, photo still required, normalisation, composed/decomposed Unicode, accent/nukta names not merged, rejected-nomination behaviour, key unaffected by approval changes) and new `PickupIdentityMigrationTest` (6: upgrade + backfill, refused rollback, clean rollback + reapply, idempotent runs, FK cascade).

### Environment note
`intl` was enabled in the D: PHP `php.ini` (bundled DLL, one line; backup `php.ini.bak-before-intl`) for NFC normalisation. Not requested explicitly; reversible. Without intl the code still runs.

### Verification
- SQLite: `GuardianPickupTest` 46 passed; `PickupIdentityMigrationTest` 6 passed.
- **MySQL 8.0.46** (private instance 127.0.0.1:3307, db `stt_f5`; identity checked by a guard before every run): full suite 81 tests, 80 passed, 1 failed (stale `ExampleTest`, fixed on `test/example-test-root-redirect`). The schema was wiped first and rebuilt by the tests, proving they ran on MySQL.
- MySQL concurrency (real `POST /pickups` through the full stack in 8 parallel PHP processes released by a timing barrier, authenticated by a real session cookie; 3+4 rounds of 4 scenarios): 8 identical submissions -> exactly 1 row, 1 photo; 8 differently-typed identical -> 1 row; 8 different people on one phone -> 8 rows, 8 photos; 4x A + 4x B -> 2 rows. 0 server errors, 0 duplicate identities. MySQL raised 80 `ER_DUP_ENTRY` errors during the run, so the races did reach the unique key and were handled as validation errors.
- MySQL rollback: refused (nothing changed) while two people shared a phone; after removing the conflict, rolled back both migrations and re-applied them with a backfill; final keys correct; guardian delete still cascades.
- Not verified: browser behaviour of a real double-click; production MySQL (no production DB touched).

### F5 identity rule — review round 1 (Sonnet 5.5 xhigh, read-only, commit 5921814): PASS WITH SUGGESTIONS
No BLOCKER/HIGH. Reviewer confirmed the requirement is met, the migration order is right (new key before the old one is dropped), the service catch cannot mask another unique violation, and the lost-race test is genuine.

| # | Sev | Finding | Action |
|---|-----|---------|--------|
| 1 | MEDIUM | An admin's approve/reject re-saved the row and recomputed `phone_digits`/`name_key`; a row with a key from an older normaliser (or an environment without intl) could collide and turn the decision into a 500 | Fixed: keys are recomputed only when the row is new or `name`/`phone` is dirty. RED proven by mutation (guard removed -> the new stale-key approval test FAILS). |
| 2 | LOW | Invisible paste characters (ZWSP, word joiner, BOM, soft hyphen, LRM/RLM) made one person look like two | Fixed: stripped before comparison; ZWJ/ZWNJ deliberately kept. Test added. |
| 3 | LOW | `name_key` could exceed `varchar(255)` after expansion (U+FB2C: 120 chars -> 360) -> MySQL strict "Data too long" | Fixed: `varchar(480)` (4 x 120; index 2016 bytes < 3072). Test with the 120 x U+FB2C name. |
| 4 | LOW | Migration depends on app code / intl at migration time | Documented in the migration and `nameKey()` docblocks: re-backfill migration needed if the normaliser changes. |
| 5 | LOW | `php.ini` edit for intl was not explicitly requested | Disclosed (see environment note). Surfaced to the owner; also `ext-intl` is not declared in `composer.json` (a manifest change, needs approval). |
| 6 | LOW | Collation tests only prove something on MySQL | Added a MySQL-only test asserting `utf8mb4_bin` and that accent/nukta-different names coexist; it RAN on MySQL 8.0.46 (not skipped). |
| 7 | LOW (owner rule) | Two people with an identical name on one phone (father/son "Md. Karim") cannot both be listed; `relation` is not in the key | Inherent in the approved rule. Surfaced to the owner. |

### MySQL 8.0.46 re-verification on the final F5 code (private instance, guard before every run)
- Full suite 86 tests, 85 passed; only the stale `ExampleTest` fails (fixed on `test/example-test-root-redirect`). The MySQL-only collation test ran.
- Nomination races (8 parallel real `POST /pickups`, 4 scenarios x 3 rounds): all as expected, 0 server errors.
- Admin decisions (the `lockForUpdate` path, 8 parallel admins x 5 rounds): same action -> exactly 1 applied and 7 refused every round; 70 InnoDB row-lock waits, so requests genuinely queued.
- Mixed approve/reject on one nomination: no errors, every request applied or refused, valid final state. Because the existing rule lets an admin flip approved<->rejected, several opposite clicks can all apply in turn and the LAST one wins (sometimes 8 of 8 applied). This is the existing behaviour (`canTransitionTo`); the SRS says only that the admin "approves", so it is surfaced as an owner decision, not changed.

### F5 identity rule — re-review (same reviewer, commit abb70e6): PASS WITH SUGGESTIONS
MEDIUM-1 fix confirmed correct (create, replicate, firstOrCreate, update name/phone/status, fill+save with unchanged values). Column width and index arithmetic confirmed (max NFC+lowercase expansion measured at 3; 2016-byte key). Optional suggestions taken: invisible characters are now stripped BEFORE NFC (so an invisible character between a letter and its accent no longer blocks composition); the MySQL-only test now also asserts the real `name_key` column width (>= 360) and inserts the 120 x U+FB2C name under strict mode; ZWNJ-kept assertion added. Not taken: other bidi controls are not stripped (acceptable for Bengali/Latin names).
Note for the owner: the follow-up migration was edited in place before ever being applied anywhere outside local scratch/test databases (the branch is unpushed); a database that had already run the 255-wide version would need a new widening migration.
Final run: SQLite 56 passed + 1 skipped (MySQL-only). MySQL 8.0.46 (private instance, db `stt_scratch`): 86 tests, 85 passed, 1 failed (stale `ExampleTest`); the MySQL-only test RAN and passed.

### F5 browser verification (Brave Nightly 158 via the cached Playwright library; real UI flows; synthetic data; private MySQL 8.0.46)
31 of 31 checks pass on the final code (script and 27 screenshots under `D:\devtools\stt-verify`, nothing in the repo). Covered: Tailwind CDN styling; guest redirects; admin sees only provider A guardians; linking a child and undoing it with success feedback; provider B's guardian cannot be opened or changed by admin A (404, correct PUT); the create form (all fields + photo `required`, images only, no SVG); server-side rejection of an empty submit, a text file disguised as `.png`, and a `.txt`; a valid photo submits and shows Pending; the same person typed differently is refused as a duplicate; a different person on the same phone is accepted; guardians see only their own nominations; admin approve and reject with feedback; status filter; admin A cannot decide provider B's nomination (404); guardian 403 on admin pages and decisions; dispatcher 403; photo served only to the owner and own-provider admin (other guardian 404, other provider 404, dispatcher 403, guest 302) and no public URL; guardian removes a rejected nomination (confirm dialog) and re-nominates; control labels and accessible button names; `lang` set; no unexpected console errors or failed requests.

Real defect found by the browser and fixed: on a 390px phone the admin Guardians page scrolled sideways (page width 433px). Cause: the `sr-only` "Actions" header text is absolutely positioned and the table's scroll wrapper was not `relative`, so it escaped the wrapper's clipping. Fix: add `relative` to the wrapper in `resources/views/guardians/index.blade.php` (one class + a comment). Re-verified in the browser. Same pattern exists in F6's holidays view (checked there separately).
Remaining UX note (not changed): on a phone the "Link children" action column is off-screen until the table is scrolled sideways inside its card.
Harness note: my first browser runs reported failures that were script mistakes (a redirect probed as status 0, a selector that also matched the header's Sign-out button, a table-row locator for what are cards, and a POST used where the route is PUT). They were fixed in the script, not in the app.

---

<!-- Combined branch: the F6 history below is the unmodified log.md of feature/f6-automatic-trip-scheduling (its 3 header lines omitted). The F5 history above is the unmodified log.md of feature/f5-guardian-authorized-pickups. -->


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

## 2026-11-18 — Sprint 1 combined branch: F5 + F6 + ExampleTest fix on top of current `main` (F1–F4)
Branch `feature/sprint1-f5-f6-combined`, built from `origin/main` `e88f0a4` (which already contains the team's F1–F4, PRs #3 and #4). Merges, in order, with their histories intact: `test/example-test-root-redirect` (`5876714`), `feature/f5-guardian-authorized-pickups` (`800f652`), `feature/f6-automatic-trip-scheduling` (`78b9558`). Source branches untouched. Nothing was rebuilt; no F1–F4 file was edited.

### Merge resolution (the only non-mechanical edits)
- `routes/web.php` (conflict with main, which had been given placeholder `guardians`/`pickups` resource routes plus the F1–F4 route groups): kept main's F1–F4 groups unchanged; replaced only the two placeholder resource lines with F5's role-protected route groups (admin / guardian / admin+guardian). F6's `holidays` routes and `trips.generate` merged automatically.
- `log.md` (add/add): both feature histories kept verbatim, F5 first, F6 after a separator.
- Diff vs `origin/main`: 25 files, +3423 / −27; 13 modified existing files, all F5/F6-owned (F5 controllers/models/views, F6 `TripService`, `DashboardController` links, `trips/index` view which is F6's SRS view, `routes/web.php`) plus `ExampleTest`. No F1–F4 controller, model, view or test is modified. No composer/package change.

### Assessments requested by the owner
- `ext-intl`: `AuthorizedPickup::nameKey()` uses `\Normalizer`. `symfony/polyfill-intl-normalizer` v1.43.0 is in `composer.lock` (transitive, via `symfony/string`, i.e. Laravel itself), so `\Normalizer` exists even without the PHP extension. Proof: with a throwaway php.ini that disables `intl` (`extension_loaded('intl')` = false) the polyfill class loads from `vendor/symfony/polyfill-intl-normalizer` and `Normalizer::normalize("Jose\u{0301}")` equals `"Jos\u{00E9}"`; all 57 F5 tests pass (the NFC test runs, it is not skipped). Conclusion: `ext-intl` is NOT required for correctness; no `composer.json` change recommended. The earlier edit enabling `intl` in the local D: `php.ini` was therefore unnecessary (harmless, reversible, backup kept). Residual: the polyfill is slower than the extension; irrelevant at this scale.
- Migration `000040` in-place edits: `000020`, `000030` and `000040` exist on no remote ref (`git ls-tree` of every `origin/*` ref: 0 hits); they have only ever existed in local commits, so no shared environment can have applied an earlier version. The only copies of the earlier (255-wide) `name_key` were in disposable local test databases that were rebuilt with `migrate:fresh`. Not a blocker. Upgrade from the existing `authorized_pickups` table (migration `000015`, already on main) and rollback were tested earlier (F5 entries above) on MySQL 8.0.46.

### Verification on this exact tree (private MySQL 8.0.46, 127.0.0.1:3307, identity guard before every run; no shared DB, MariaDB never touched)
- Full suite on `stt_combined` after `migrate:fresh`: 153 tests, 715 assertions, 0 failures (team F1–F2 tests, billing/scheduling tests, F5 56+1, F6, ExampleTest).
- F6 scheduler harness on the combined tree: all checks pass (registered `0 5 * * *`, `withoutOverlapping`, Asia/Dhaka, real `schedule:run` spawns the command, idempotent, holiday excluded, skip reasons printed).
- Brave browser, clean reseed, server on this tree: F5 suite 31/31; F6 suite 25/25; cross-feature suite 14/14 (role matrix incl. provider-B admin, 108-page smoke crawl, dashboard links, nominate→approve→holiday→generate journey, mobile overflow); F1–F4↔F5/F6 chain 11/11 (F2 vehicle with valid vs expired fitness certificate; F3 new driver and a same-shift driver conflict refused; F6 skips the unstaffed shift with a reason, then after the F3 assignment generates the trip with that vehicle and driver; F4 enrolment through the team form, linked to a guardian through F5, guardian can nominate for that child, another guardian cannot see the child); F4 seats 3/3 (28-seat bus refuses enrolment when full, transfer onto a full route refused, provider B gets 404 on provider A's student and route).
- Gitleaks 8.30.1 on `origin/main..HEAD` (23 commits) and on the changed files: no leaks. No `.env`, `vendor/`, databases or `storage/` in the diff.
- No CI workflows, deployments, environments or Pages exist on the repository (GitHub API); repository webhooks could not be listed (needs the admin scope, not requested).
- Team-code observation, NOT changed (out of scope): `/staff` (630px) and `/students` (502px) overflow a 390px screen.
Not verified: real OS scheduler firing; production; physical phone; browsers other than Brave.

### Independent review of the combined diff (fresh Sonnet 5.5 xhigh, read-only) — verdict PASS WITH SUGGESTIONS; corrections
No BLOCKER or HIGH. The reviewer confirmed: merge clean (each F5/F6-owned file identical to its source branch; `routes/web.php` differs from main only by the HolidayController import, F5's explicit role-protected pickup/guardian routes replacing main's placeholder resources, and the three holiday routes; main's F1–F4 routes byte-identical); no F1–F4 file touched; tenant isolation, upload handling, photo route, migrations and F6 concurrency sound.
Fixed on this branch (F5 views only; source branches unchanged):
- LOW: Approve button contrast (white on green-600 ≈ 3.3:1) -> `bg-green-700` (measured 5.02:1 in the browser).
- LOW: every "Link children" link now has a per-guardian accessible name (`aria-label="Link children for <name>"`).
- LOW: pickup create form errors are now tied to their inputs (`aria-invalid`, `aria-describedby`, visible inline message); the global alert is unchanged.
Verified after the fixes: full suite on private MySQL 8.0.46 153 tests / 715 assertions green; F5 browser suite 31/31; new a11y script 3/3.
Deferred, with reasons (not blockers):
- LOW: deleting a student (team F4 code, `StudentController::destroy`) cascades `authorized_pickups` rows at the database but leaves the private photo files on disk (retention only, files unreachable). Fix needs a `Student::deleting` listener or a prune command; touches shared app code outside F5/F6, so left for the owner.
- LOW: a name made only of zero-width characters is accepted; no per-guardian cap on nominations (2 MB each). Behaviour/product decisions, not changed.
- SUGGESTION: `TripController::generate` (team code) passes a null `provider_id` for a provider-less admin (500; `HolidayController` returns 403); `TripService::createTrip` is `protected` only so a test can simulate the race; `000030`/`000040` could be squashed (never published, optional); `log.md` is force-tracked although `.gitignore` excludes `*.md` (kept: global policy requires a tracked `log.md`).

### Regression tests for the accessibility corrections (added after the re-review, tests only)
The re-reviewer suggested pinning the new markup. Added to `GuardianPickupTest`: `test_each_invalid_field_on_the_nomination_form_is_flagged_and_tied_to_its_own_message` (all five fields carry `aria-invalid` and an `aria-describedby` that points at a non-empty `<p id="<field>-error">`) and `test_a_clean_nomination_form_carries_no_error_markup`. RED/GREEN proven: green with the fix; with the pre-fix `pickups/create.blade.php` restored temporarily the first test fails. Full suite on private MySQL 8.0.46 afterwards: 155 tests, 734 assertions, 0 failures. No production code changed in this step.

## 2026-12-28 — F12 Planned absence requests (SRS R5)

- **Branch:** `work/f12-absences` (from `main` @ `8f0fba0`). Local only, not pushed.

### Changes made

| File | Change |
|---|---|
| `app/Models/AbsenceRequest.php` | Status constants, date casts, relations, `overlapping()` / `effectiveOn()` scopes, `cutoffFor()`, `isCancellable()` |
| `app/Services/AbsenceService.php` | New. `report` (cut-off, length, overlap under a student row lock), `cancel` |
| `app/Http/Controllers/AbsenceRequestController.php` | Stub replaced: `index`, `store`, `cancel` |
| `resources/views/guardian/absences.blade.php` | Placeholder replaced: form and list; read-only list for dispatchers |
| `app/Http/Controllers/HandoverController.php`, `resources/views/attendant/handover.blade.php` | Absent badge and confirm() on the not-yet-on-van list; warning after boarding an absent child |
| `routes/web.php` | `Route::resource('absences')` replaced with three role-protected routes |
| `config/transport.php` | `absence.cutoff_time` (06:00), `absence.max_days` (30) |
| `tests/Feature/AbsenceRequestTest.php` | New, 14 tests |

No migration: `absence_requests` already exists. No dependency changes.

### Decisions

- No approval step in the SRS: a request is effective at once. Status is `active` or `cancelled`; the column default `pending` is never written.
- Cut-off (not given by the SRS): add or cancel until 06:00 Asia/Dhaka on the first day; one value for both shifts.
- "Absent on date" is `AbsenceRequest::effectiveOn($date)`. F11 and F13 work should use it, not their own query.
- Either linked guardian sees and may cancel a child's request. Another family's or provider's child or request gives 404.
- Dispatchers get a read-only list because their dashboard already links to "Absences".
- Boarding is never blocked by an absence.

### Verification

- `AbsenceRequestTest`: 14 tests, 107 assertions, green (SQLite); seen failing before the implementation.
- `UnattendedDropTest`: 6 of 7 pass; `test_role_authorization_and_tenant_isolation` fails because a flash message from an earlier request in the test contains the child's name; it fails the same way with the handover controller, view and routes restored to `8f0fba0`.
- Not run: full suite, MySQL (so the row lock is untested under concurrency), browser.

### Limitations

- The attendant sees the flag only on the handover page, which lists children of in-progress trips.
- No notification is sent when an absence is reported or an absent child boards.
- Independent review: pending (left to the coordinating session).
---

## 2026-12-28: F20 Notices & in-app notifications (branch `work/f20-notices`, code commit 198478f, base 8f0fba0)

**Changed**
- New `app/Services/NoticeService::publish`: one transaction creates the `Notice` and fans out through the existing `NotificationService::send` (type `notice`). No second notification system.
- `NoticeController` (index/create/store), `NotificationController` (index/read/readAll), `Notice` model (cast, `route`, `visibleTo` scope).
- `routes/web.php`: the two placeholder resources replaced by explicit routes. Post: admin, dispatcher. Read notices: admin, dispatcher, guardian. Notifications: any signed-in user, own rows only (another user's row is 404).
- Views `notices/{index,create}`, `notifications/index`, new `partials/notification-badge` in the header (composer in `AppServiceProvider`, one indexed count per signed-in page).
- `DashboardController`: Notifications link for admin, dispatcher, guardian (driver/attendant had it).
- `config/transport.php` `notices.student_statuses` = active, suspended.

**Decisions (not given by the SRS)**
- Recipients: guardians of the provider's active and suspended students on the route; "all routes" = students with any route. Inactive students excluded.
- Guardians see provider-wide notices plus those for routes their children ride now.
- "All routes" must be chosen explicitly; a blank or missing route is rejected.
- Notices cannot be edited or deleted (not in F20).

**Verified (PHPUnit, SQLite, one class at a time)**
- `NoticeNotificationTest` 12 tests, 109 assertions, green (red first against the stubs).
- `LiveTrackingTest` 20, `DuesBannerTest` 2, `MonthlyBillingTest` 17, `ExampleTest` 3: green.
- `UnattendedDropTest`: 6 of 7. `test_role_authorization_and_tenant_isolation` fails the same way on untouched base 8f0fba0 (the previous request's flash message contains the child's name, so `assertDontSee` matches it). Not changed here.
- Pint passed on the new PHP files.

**Not done / limitations**
- No browser check (header at phone width unverified), no MySQL run.
- Ordinary boarding sends no notification yet: `HandoverService::markBoardedOnVan` calls no notifier. That producer belongs to F11; it will appear in this list once it uses `NotificationService`.
- Submitting the publish form twice creates two notices.
- Independent review (§27) still pending: this agent may not spawn sub-agents.

**Addendum (same day): remaining classes run one at a time**
- Green: `HolidayTest` 20, `GuardianPickupTest` 52, `IncidentReportingTest` 5, `FleetManagementTest` 7, `RouteManagementTest` 7, `PreTripChecklistTest` 9, `TripSchedulingTest` 16, `TripGenerationTest` 31, `BillingFixesTest` 9, `OnlinePaymentTest` 12, `OnlinePaymentFixesTest` 9, `RoadRouteTest` 3, `PickupIdentityMigrationTest` 7 (1 skipped).
- All 19 classes: 248 tests; the only failure is the `UnattendedDropTest` one already present on base.
- Existing producers write to the same table (asserted by `TripSchedulingTest`: `delay_alert`, `bus_delay`; `MonthlyBillingTest`: `invoice`, reminders, suspension). The list shows every type.
---

## 2026-12-28 — F19 Route change requests (SRS R8)

Branch `work/f19-route-changes` (base `8f0fba0`).

### Changes
- Migration `2026_12_28_000019`: `decided_by`, `decided_at`, `applied_at`, and `blocked_reason` on `route_change_requests`.
- `RouteChangeService` (new): submit, approve, reject, applyDue. `Route::seatsReserved()` added; `seatCapacity()`, `seatsTaken()`, `hasAvailableSeats()` unchanged.
- `RouteChangeRequestController`, `guardian/route-change`, `dispatcher/requests` replace the stubs; `Route::resource('route-changes')` replaced by four explicit role-protected routes.
- Command `route-changes:apply`, scheduled 04:30 (before `trips:generate` at 05:00).

### Decisions
- Approving never moves the student, even if the date has arrived by then; the next 04:30 run does. No `--date` option, so nothing can be applied early.
- Approval needs: current riders + approved, unapplied incoming < smallest active bus (no bus = no limit, as in F4). A stop change on the same route skips the seat check. At apply time only current riders count, so two approvals cannot block each other.
- A blocked change (route full or inactive, stop removed, guardian unlinked, student inactive) stays unapplied, is retried daily, and notifies dispatchers and linked guardians only when the reason changes. The dispatcher may reject any open request, which also frees the reserved seat.
- Only `students.route_id` / `stop_id` change; trips and boarding records are untouched.

### Tests run (SQLite)
- `RouteChangeTest` 22/22 (137 assertions). `FleetManagementTest` 7/7, `RouteManagementTest` 7/7, `TripGenerationTest` 31/31, `TripSchedulingTest` 16/16, `ExampleTest` 3/3.

### Limitations
- Row locking was not exercised on MySQL, and no browser check was run.
- F4 student enrolment/transfer does not count reserved seats (and does not lock the route), so it can take a promised seat; the change is then blocked at apply time.
- Deleting a route or stop still cascades away its requests (existing schema).
- Independent review (§27) not yet run.
---

## 2026-12-28: F13 head-count reconciliation (SRS R5), branch `work/f13-reconciliation`, base `8f0fba0`

Changes
- `ReconciliationService`: `check()` compares boarding records per child (not counts): boarded without a verified drop-off (open unattended cases included), and dropped off but never boarded. `reconcile()` keeps at most one non-resolved `headcount_mismatch` alert per trip.
- `TripService::completeTrip` (the only place that sets `completed`): locks the trip, reconciles, commits, then throws outside the transaction so the alert survives the refusal.
- `HandoverService`: trip row locked before the child's record in all three writes; `markBoardedOnVan` re-reads status under the lock; a handover refreshes or resolves an existing alert.
- New `GET trips/{trip}/arrival` (trip's attendant or provider's dispatcher): unaccounted list; on morning trips a per-child drop-off form posting to the existing `handover.verify`.
- `TripController::show`: guardians now see only delay and late-start alerts. Before this, unattended-drop alerts showed other families' children's names to guardians.

Decisions
- A new alert and a dispatcher notification come only from an attempt to close the trip; children on the van mid-trip are normal. Dispatchers are notified once per new alert or new list of names. Guardians are not notified (SRS F13 does not ask).
- `Trip::canClose()` unchanged, so End trip stays clickable and shows the refusal.
- No drop-all button, no prefilled drop-off note.

Verification (focused PHPUnit, SQLite, one at a time)
- `ReconciliationTest` 12/12 (failed before implementation). `TripScheduling` 16, `TripGeneration` 31 (constructor updated), `LiveTracking` 20, `PreTripChecklist` 9, `MonthlyBilling` 17, `IncidentReporting` 5, `Holiday` 20: all pass.
- `UnattendedDropTest` 6/7: `test_role_authorization_and_tenant_isolation` fails on the base code too (the attendant's flash message carries into the next request in the test).
- Gitleaks on the branch commit: no leaks.

Not verified / limitations
- No independent review yet. Row locks not exercised on MySQL. No browser check.
- Until F11 exists, a trip with no boarding records closes (nothing boarded).
- A "dropped off but never boarded" record has no correction screen, so that trip stays open. No current code path creates one.
- A dispatcher can resolve the alert by hand; the trip stays blocked and the next End trip raises a new one.
- Deleting a student (F4) still cascades their boarding records, which would remove them from the head count.

## 2026-12-28 — Integration of F12, F13, F19, F20 on `feature/f12-f13-f19-f20-completion` (base main `8f0fba0`)
- Cherry-picked the four feature branches; only conflicts were `log.md` (both sides kept) and `routes/web.php` (explicit F12/F19/F20 role-protected routes kept; placeholder resource lines dropped).
- `c6d85e0`: `UnattendedDropTest` tenant test failed on main because one test shares a session and the attendant's flash (naming the child) rendered on the next user's page. Added `flushSession()` plus assertions that provider B's three case lists are empty. No application code changed.
- Safety fix in team F4 code `StudentController::destroy`: refuse deletion while the child is boarded with no drop-off (the DB cascade would remove them from the F13 head count). Test added to `ReconciliationTest`.
- F12 business rules approved by the owner (06:00 Asia/Dhaka cut-off, max 30 days, either linked guardian may cancel; configurable in `config/transport.php`).
- Verified on private MySQL 8.0.46: migrate:fresh, rollback of the F19 migration and re-apply, full suite 296 tests / 1703 assertions green (before the delete guard; reconciliation class 13/13 after it).
- Known limitation: without F11 on main an attendant can only record boarding ("Mark on van"); children with no boarding record are not counted by reconciliation.

## 2026-12-28 — F12/F20 review (Sonnet xhigh, read-only): PASS WITH SUGGESTIONS; browser check
- Fixed: dashboard test could falsely pass (now asserts the links view data); added a test that cancelling an absence leaves boarding records unchanged; notice publish button is disabled after confirm (double click).
- Deferred (owner decision): a multi-day absence cannot be shortened after day 1's cut-off.
- Browser (Brave, private MySQL, synthetic data): F12, F13, F19, F20 workflows, 390px overflow and page errors: 11/12 on the first run; the one failure was the script's wording pattern, the app had correctly refused to close the trip.

## 2026-12-28 — F13/F19 review (Sonnet xhigh, read-only): PASS WITH SUGGESTIONS; all six fixed
- A route change whose effective date has passed can no longer be approved (guardians were told a date that would not happen).
- Boarding insert retries on InnoDB deadlock; student delete check+delete is one locked transaction.
- Head-count notification dedup is scoped to the provider's dispatchers; alert title length capped.
- One failing route change no longer stops the daily apply run.

---

## 2026-12-28 · F11 Boarding attendance (SRS R5) · branch `feature/f11-completion` (local only)

**Changes**
- `HandoverService::markAttendance` (new): boarded / absent / no-show with all rules; `markBoardedOnVan` now delegates to it, so the handover page's "Mark on van" also notifies guardians.
- `BoardingController` (was a stub), view `attendant/stop` (was a stub), explicit routes `boarding.index` (attendant, dispatcher) and `boarding.mark` (attendant) replacing `Route::resource('boarding')`.
- `BoardingEvent`: `BOARDING_NO_SHOW` and `BOARDING_MARKS`. No migration (column is `string(20)`).
- `trips/show`: "Boarding" link. Test: `tests/Feature/BoardingAttendanceTest.php`.

**Decisions**
- Guardians are notified only when the mark changes; a change is labelled "Correction:". Corrections only while handover is pending.
- Trip row is locked during a mark, serialising first-time marks (no boarding row exists to lock); 3 attempts on deadlock.
- Suspended children are never boarded; inactive children are now refused too (direct POST could board them before). Either can still be corrected off the van.
- Arrival at the stop is not required to mark (afternoon trips board at school). Planned absence (pending or approved row covering the trip date) is a hint only.
- "No drop-off without boarding" was already enforced by F15's `recordFinalHandover` / `markUnattended`; tests added, code unchanged.

**Verification** (PHP 8.3, SQLite)
- BoardingAttendanceTest 13/13; LiveTracking 20/20, MonthlyBilling 17/17, PreTripChecklist 9/9, TripScheduling 16/16.
- UnattendedDropTest 6/7: `test_role_authorization_and_tenant_isolation` (line 318) fails identically on base `8f0fba0`; not changed here.
- Not run: full suite, browser, MySQL (so the row locking is untested), independent §27 review.

**Limitations**
- A child whose stop is not on the trip is only listed by name (use the handover page to put them on the van).
- F13 head count and trip-close blocking are not part of this change.

---

## 2026-12-28 · F11 review fixes · branch `feature/f11-completion` (local only)

**Changes**
- HIGH (child safety), `HandoverService::markAttendance`: boarded -> absent/no-show is now a dispatcher-only correction. The assigned attendant is refused with "call dispatch"; dispatch can make no other mark. `boarded_at` is no longer erased, `attendant_id` stays the marking attendant, dispatchers get a `boarding_corrected` notification naming who did it, guardians get "Correction:" as before.
- `boarding.mark` now admits dispatchers (controller and service limit them to that correction); `attendant/stop` shows dispatch the Absent/No-show buttons for boarded children and tells the attendant to call dispatch.
- Planned-absence hint matches `status = 'active'` with `whereDate` range (F12 writes only active/cancelled); test no longer inserts `pending`.
- LOW: a child already marked stays on that trip's roster, under the marked stop, if moved to another route mid-trip, and can still be marked there.

**Verification** (SQLite): BoardingAttendanceTest 17/17 (146 assertions; 7 of the new/updated tests failed before the fix). UnattendedDropTest 6/7: the same line 318 failure as on base `8f0fba0`. Not run: full suite, browser, MySQL, independent §27 review.

**Limitations**
- A boarded child whose stop is not on the trip is listed by name only, so dispatch has no correction button for them.
- Corrections are only possible while the trip is in progress and handover is pending.
- At merge with F12, `AbsenceRequest::effectiveOn()` should replace the inline absence query.

---

## 2026-12-28 · F11 integration + roster snapshot (child safety) · branch `feature/f12-f13-f19-f20-completion` (local only)

**Merge** `cae7f30`: F11 into the combined branch. `markBoardedOnVan` wraps `markAttendance` (3 attempts) under `lockTrip`; marks refresh the head-count alert; `Route::resource('boarding')` removed; planned-absence hint uses `effectiveOn()`.

**Changes**
- Migration `2026_12_29_000001`: `trips.roster_taken_at` (null = no roster, set with 0 rows = genuinely empty).
- `ReconciliationService::takeRoster()`: one `pending` row per active route child whose stop is on the trip. Called under the trip lock by `startTrip` (now transactional), the first mark, and `completeTrip`.
- A trip cannot close while a row is unmarked and has no effective absence; names go into the head-count alert and the arrival page.
- Handover "not yet marked" list and the student delete guard (now a locking read) treat pending rows as not handled.

**Changed expectations** (`ReconciliationTest`): an unmarked child used to let the trip close; now only an effective absence excuses one. The unattended-case test now marks its second child absent. No assertion removed.

**Verification**: full SQLite suite 325 tests, 1896 assertions, 1 skipped, then `ReconciliationTest` 22/22 after adding the arrival section; migrate, rollback and re-migrate of the new migration on SQLite. Not run: MySQL (locks untested), browser, independent review.

**Limitations**: a route child with no stop, or a stop not on the trip, is not on the roster. A running trip with no roster snapshots the route as it is at the first mark or close.

---

## 2026-12-28 · Roster and marking safety fixes (F1/F11/F12/F13) · branch `feature/f12-f13-f19-f20-completion` (local only, base `dbcd23c`)

**Deploy while no trip is in progress**: running trips take the roster late (at the next mark or close), and a trip that already has a roster keeps the old stop-filtered one.

**Changes**
- `ReconciliationService::takeRoster`: every active (not suspended) route child, whatever the stop, including no stop.
- `boarding.mark` + `attendant/stop`: a child whose stop is not on the trip is marked through any trip stop (the page uses the first) in its own "not at a stop on this trip" card.
- `RouteController::removeStop`: refused, with an error, while students of that route (any status) are assigned to the stop.
- `HandoverService::markAttendance`: a rostered child suspended/inactive since can board; warning on screen and `boarding_not_active` notification to dispatchers. Not on the roster: still refused.
- `ReconciliationService::check`: a planned absence no longer accounts for a child. Badge kept; "Absent" for it has no confirm box (one tap).
- `Trip::hasAttendant()`: with none (unassigned, deactivated or role changed), the provider's dispatcher may mark boarded/absent/no-show on `boarding.index`. Otherwise dispatch is still limited to undoing "boarded".

**Changed expectations** (each follows from a rule above)
- `ReconciliationTest`: an excused unmarked child now blocks closing until marked absent; an off-stop child is now on the roster.
- `AbsenceRequestTest`: `BoardingEvent::sole()` scoped to the child, because its stopless fixture siblings are now rostered too.

**Verification**: full SQLite suite 333 tests, 1951 assertions, 1 skipped. Not run: MySQL (locks untested), browser, independent §27 review.

**Limitations**: "No one at stop" stays attendant-only, so on a trip with no attendant dispatch can only record the final handover. A trip with no stops at all cannot list off-stop children.

## 2026-12-28 — PR gate for F11, F12, F13, F19, F20
- Child-safety review (Sonnet xhigh): CHANGES REQUIRED, fixed in ab22bcb, re-review PASS WITH SUGGESTIONS.
- Open owner decisions: a child suspended before a trip starts cannot be rostered or recorded even if they board; a no-show attendant leaves a trip that dispatch cannot close; a multi-day absence cannot be shortened after day 1's cut-off.
- Verified on private MySQL 8.0.46: 333 tests / 1955 assertions; migrate, rollback and re-apply of the new migrations; Gitleaks clean on main..HEAD; no composer/package/env change.
- Browser (Brave): new workflows 12/12; F5 31/31, cross-feature 14/14, F1-F4 chain 11/11, F4 seats 3/3; F6 24/25 — the one miss is the script's hard-coded past date (the seeded unfit bus is dated relative to today, so it is still fit on that date).
- Deploy while no trip is in progress (running trips take their roster late).

## 2026-12-28 — Review hardening R1, R3, R4, R5, R13, R14 (branch fix/project-wide-fable-review, base 1fe0a3d)

**Changes** (all findings confirmed in code and by a failing test first)
- R1 `EnsureAccountActive` on the authenticated route group: a deactivated user/provider is logged out (JSON: 401). `User::$attributes` mirrors the `is_active` column default.
- R3 `DatabaseSeeder`: `DEMO_PASSWORD` (via `config/transport.php`), default `password` outside production, refused in production without it, set only on create.
- R4 `LoginController`: throttle key uses the normalised identifier.
- R5 `PaymentGatewayUnavailable` + `OnlinePaymentService::available()`: form hidden with a message, POST redirects with an error, dues banner says "View invoice".
- R13 `Trip::scopeVisibleTo` ignores a guardian's inactive students (suspended still see trips); `driver/live` escapes stop names before Leaflet.
- R14 stop used by past trips cannot be deleted; `trips.checklist` limited to index/store; AM/PM inputs have `aria-label`; `failure_reason` cut to fit VARCHAR(255), keeping the refund reference.

**Verification**: `tests/Feature/HardeningTest.php` (10, red then green); full SQLite suite 343 tests, 2006 assertions, 1 skipped, 0 failures. Not run: MySQL, browser, independent §27 review (not allowed to this agent).
---

## 2026-12-28 · Domain hardening R6-R10 · branch `work/hard-domain` (local only, base `1fe0a3d`)

**Changes**
- R7 `TripService::startTrip`: trip must be dated the day of the start, vehicle active with valid fitness, and the passed checklist from that day (`Trip::canStart`). The checklist save always stamps `updated_at`, so identical answers resubmitted today count.
- R8 `Route::seatError`: one check (locks the route; riders + approved unapplied route changes vs the smallest bus) used by enrolment, move/reactivation in `StudentController::update`, `RouteChangeService::approve`, crew assignment save and vehicle capacity reduction. Lock order: vehicle, route, student.
- R9 dispatch may mark "no one at stop" when `Trip::hasAttendant()` is false; button shown then.
- R10 dispatcher dashboard: Routes, Vehicles, Staff, Students links.
- R6 migration `2026_12_30_000001`: `boarding_events.pickup_name` / `pickup_relation`, copied at handover, backfilled for existing rows; history reads these.

**Decisions**: a replacement bus no smaller than the one it replaces is allowed on an already overfull route; raising capacity is never blocked; inactive students can be saved on a full route (they hold no seat); `applyDue` still counts real riders only.

**Verification**: new `DomainHardeningTest` 10 tests (all failed first); full SQLite suite 343 tests, 2005 assertions, 1 skipped. No existing test changed. Not run: MySQL (locks untested), browser, independent §27 review.

**Deploy**: run the migration.

## 2026-12-28 — Second project review (Sonnet xhigh): CHANGES REQUIRED; blank-phone login fixed
- A login of only punctuation normalised to null and could match an account without a phone (introduced by the throttle change, never published). Fixed with a test. Added DEMO_PASSWORD to .env.example.
- Deferred: assignment changes do not update already generated trips; rare deadlock between two concurrent fleet edits; Start button shown when start is refused.
## 2026-12-28 — README rewrite (documentation only), branch `docs/update-project-readme`, base `8f0fba0`
- **Changed:** `README.md` (replaced the Sprint 1 README) and this entry. No code, config or dependency changes.
- **Content:** describes `main` as expected after the pending merge of F11, F12, F13, F19 and F20 (read from `feature/f12-f13-f19-f20-completion` @ `dbcd23c`); F14 is described as not implemented. Merge this only after, or together with, that PR.
- **Found while writing:** the locked dev tool `laravel/pint` v1.32.1 requires PHP `^8.3.0`, although `composer.json` allows `^8.2`.
- **Verification:** commands, accounts, schedule and limits checked by reading the source and lockfile. No installation step, artisan command or test was run. No independent review.
- **Open:** `TODO-TEST-COUNT`, `TODO-COMMIT-SHA`, team contribution statements and the "can explain" column in the AI disclosure table.

## 2026-12-28 — README finalised after PR #13 (documentation only), branch `docs/update-project-readme`, `main` @ `1fe0a3d`
- **Changed:** merged `origin/main` (only conflict: `log.md`, both sides kept). README: filled commit and test figures (333 tests, 1955 assertions, MySQL 8.0.46, `1fe0a3d`, from the PR gate entry above); dispatcher's boarding role; replaced the stale no-stop roster limitation with the suspended-child and no-show-attendant ones.
- **Validated** (Windows 11, PHP 8.3.36, clean local clone of this branch): `composer install` from the lockfile; `.env` copy, `key:generate`, SQLite file, `migrate`, `db:seed`, `trips:generate`, `schedule:list`, `serve`; `GET /login` 200; admin, dispatcher, driver, attendant and guardian sign in to `/dashboard`; `php artisan test` on SQLite: 332 passed, 1 skipped, 1951 assertions. No setup step needed a fix.
- **Not validated:** MySQL setup and MySQL test run (figures are quoted, not re-run), Linux/macOS commands, cloning from GitHub, `schedule:work`/cron, production deployment notes, browser rendering. No independent review (documentation only).
- **Open (team):** contribution statements and the "can explain" column in the AI disclosure table.

### README review (Sonnet xhigh): PASS WITH SUGGESTIONS; all seven applied (2026-12-28)

## 2026-12-28 - F14 verified handover on top of hardening · branch `feature/f14-verified-handover` (local only, base `bc272d5`)

**Ported** F14 as reviewed on `integration/full-project-final-verification` (`9857fc5`): guardian daily PIN or approved pickup person, three-try lock with dispatcher alert, pickup photo for the carrying attendant only, delay-only trip alerts for guardians, morning school drop-off. README untouched.

**Owner-approved interpretation - school drop-off without a PIN.** The SRS defines no school arrival. A release without PIN or pickup is allowed only on a morning trip that is in progress with every stop reached, for a child marked boarded, recorded by the trip's assigned attendant with a note; the user and time are stored (`handover_recorded_by`, `dropped_off_at`, method `school`). Never for afternoon or roadside release; refused while PIN-locked.

**Added**
- Missing attendant. Cause: `staff_assignments.attendant_id` is nullable and neither generation nor start checked it. Both now require an active attendant (F3). A dispatcher can put a replacement (same provider, active, free in that shift) on a scheduled or running trip that has none (`trips.attendant`); it changes no handover.
- Dispatch can no longer close with only a note a case dispatch itself marked "no one at stop" (that was a note-only release on attendant-less trips). The note override for attendant-marked F15 cases is unchanged.
- Clearing a PIN lock needs a reason; `pin_lock_clearances` (migration `2026_12_31_000001`, with `down`) records provider, child, lock trip, dispatcher, time, reason. No PIN is stored. That dispatcher can then not be deleted, only made inactive.
- Guardians get one in-app notification (F20) for every release, not only for unattended cases; dispatchers as before.

**Changed expectations**: trip-generation fixtures now include attendants; the attendant-less reconciliation test now resolves through a replacement attendant.

**Limitations**: the staff assignment form still allows an empty attendant (trip generation skips it and says why). Clearance records have no screen. A dispatcher typing a PIN into the free-text reason is not detected.

**Verification**: full SQLite suite (counts in the commit message). Not run: MySQL, browser, independent review.
## 2026-12-28 — F10 delay alert threshold, branch `fix/delay-alert-threshold`, base `bc272d5`
- **Changed:** alert only when more than 15 minutes late (was 10 or more): `config/transport.php` default, `TripStop::isDelayed`, `TripService::detectOverdueStops`, `DelayCauseAnalyzer` (recurring, segment confidence), `trips/index` and `trips/show` badges.
- **Cause analysis:** "carried over" no longer requires the earlier stop to be above the threshold (an alert at 16+ with under 5 min lost means at least 12 carried); otherwise 14→16 would report no cause.
- **Unchanged:** severity tiers (major 20+, critical 30+), one alert per stop, re-notify only on escalation.
- **Limitation:** delay is in whole minutes, so 15 min 59 s counts as 15. An env override of `TRANSPORT_DELAY_ALERT_MINUTES` still wins.
- **Tests:** added 14/15/16 (arrival and overdue check) and duplicate prevention; moved existing 11–15 min fixtures to 16+ in `TripSchedulingTest` and `LiveTrackingTest`. SQLite only. No browser, MySQL or independent review.
## 2026-12-28 — F5: admin creates guardian accounts, branch `feature/guardian-accounts` (base `bc272d5`)
- **Gap:** no screen created guardian accounts (`guardians/create` was an unrouted stub).
- **Changed:** `GuardianController::create/store`, routes `guardians.create/store` (role:admin), `guardians/create.blade.php`, "Add guardian" button on the list, `tests/Feature/GuardianAccountTest.php`.
- **Behaviour:** email and/or phone (same normalisation and uniqueness as staff and sign-in), password min 8, role and provider set server-side, User + Guardian in one transaction, then the existing link-children page.
- **Limits:** no guardian edit, password reset or deactivate screen. Two simultaneous identical submits hit the database unique index (error page), as with staff accounts.
- **Verification:** new tests failed first, then 6 passed; full SQLite suite 360 tests, 2111 assertions, 1 skipped. Not run: MySQL, browser, independent §27 review (no sub-agents for this task).

## 2026-12-28 - F14 follow-ups · branch `feature/f14-verified-handover` (local only, base `06f324e`)

**Changes**
- `HandoverService::markUnattended`: a case dispatch marked on an attendant-less trip can be re-marked by the attendant assigned since (button "Confirm no one at stop"). Marker and time move to the attendant, so the existing dispatcher-note closure applies. No new release path, alert or notification; dispatch and the attendant still cannot close with a note before that.
- Staff assignment form and validation now require an attendant (SRS F3).
- `TripService::generateDailyTrips`: a crew skipped for a missing or inactive attendant sends one `crew_missing` notification to the provider's dispatchers per route, shift and date.
- `clearLock` transaction retries up to 3 times.

**Limitations**: the re-mark replaces the dispatcher as recorded marker (their note is kept unless a new one is typed; the original alert keeps its text). Notification de-duplication is by title and not guarded against two generation runs at the same instant.

**Verification**: new tests failed first; full SQLite suite 376 tests, 2301 assertions, 1 skipped, 0 failures. Not run: MySQL, browser, independent review (sub-agents not allowed for this task).

### Re-review of the crew fixes (Sonnet xhigh): PASS WITH SUGGESTIONS; three low items fixed (2026-12-28)
- Staff who marked or released a child cannot be deleted; final handover retries on deadlock; message no longer claims a new alert was sent.

## 2026-12-28: F14/F15 no note-only release, daily PIN attempt count (feature/final-project-completion)

**Changes**
- `HandoverService`: removed the dispatcher note-only release (and the attendant "Confirm no one at stop" re-mark that existed only to enable it). Release needs the guardian PIN, an approved pickup person, or the unchanged morning school drop-off.
- New `handover.note` route (dispatcher) and `handover_case_notes` table: author, time, note; never changes the child's record. Shown to dispatch only, not sent to guardians.
- `alerts.resolve` refuses (and the button is hidden for) an unattended-drop alert while its case is open; acknowledge still works.
- `guardians.pin_attempts_on`: wrong-PIN count restarts each Asia/Dhaka day; a lock persists until cleared.
- Guardians are now told once of a PIN lock and once of its clearance.
- `StaffController`: note authors cannot be deleted.

**Tests changed because the old expectation was wrong**
- `VerifiedHandoverTest`: `..._but_allows_a_dispatcher_note` and `..._re_marks_a_dispatch_marked_case_...` replaced.
- `UnattendedDropTest`: `test_case_remains_open_even_after_trip_completes...` now releases by approved pickup; `test_handover_requires_approved_pickup_or_note...` expects the error on `pin`.

**Verification:** full SQLite suite 395 tests, 2418 assertions, 1 skipped, passing. Not run: MySQL, browser, independent review.

**Limitations**
- Existing databases need `php artisan migrate`. Old rows with method `dispatcher` keep their "Dispatcher override" label.
- Not changed: dispatch can still correct a boarded, not-yet-handed-over child (even PIN-locked) to absent/no-show (F11), which lets the trip close.
- Replacement attendant assignment still does not record who assigned or why.

## 2026-12-28: close the dispatcher off-van correction gap (feature/final-project-completion)

**Changes**
- `HandoverService::markAttendance`: dispatch cannot take a boarded child off the van (absent / no-show) while a guardian is PIN-locked or the child has an unresolved pin-lock or unattended alert (on any trip). Otherwise a written reason is required and stored as a `HandoverCaseNote` (user, time). Existing guardian and dispatcher notifications unchanged.
- `attendant/stop.blade.php`: reason field (aria-label, inline error) on the dispatcher's correction control only. Attendant behaviour unchanged.
- Replacement attendant assignment now writes a case note with user, time and optional reason (new field on the trip page).
- Migration `2026_12_31_000004`: `handover_case_notes.boarding_event_id` nullable, new nullable `trip_id`.

**Tests updated for the new expectation**
- `BoardingAttendanceTest`: the `mark()` helper sends a reason when the user is the dispatcher; two tests added.
- `ReconciliationTest::test_dispatch_can_take_an_off_stop_child_off_the_van` sends a reason.
- `VerifiedHandoverTest::test_dispatch_assigns_a_replacement_attendant_without_releasing_anyone` also checks the note.

**Verification:** new tests failed first; full SQLite suite 397 tests, 2454 assertions, 1 skipped, passing; migration up, rollback and up again on a scratch SQLite file. Not run: MySQL, browser, independent review.

**Limitations**
- Existing databases need `php artisan migrate`.
- Correction and replacement notes are recorded but not shown on any page (replacement notes have no screen at all).

## 2026-12-28: dispatcher release limits and follow-ups (feature/final-project-completion)

**Changes**
- `HandoverController::verify`: dispatch may record a release only for an open unattended case or a trip with no working attendant, else 403; the pending-handover forms are hidden from dispatch otherwise. Attendant unchanged. A PIN sent together with a pickup person is rejected.
- `GuardianPickupService::syncStudents`: no child can be removed from a PIN-locked guardian (guardian row locked first).
- `Alert::heldOpenReason`: a pin_lock alert cannot be resolved by hand while the lock is on (button hidden); the unattended rule moved into the same method.
- `NotificationService::send`: titles cut with `Str::limit` to 255 characters.
- Demo seed: every crew has an attendant; 4 attendants and 4 drivers (one spare of each). The expired-certificate vehicle demo stays.

**Tests changed because the owner's rule made the old expectation wrong** (all in `VerifiedHandoverTest`)
- `test_a_note_alone_cannot_release_a_child`: dispatcher now 403.
- `test_assigned_attendant_records_a_school_drop_off_on_a_morning_trip`: dispatcher now 403; the old error is still checked with no attendant on the trip.
- `test_only_the_assigned_attendant_carrying_the_child_sees_the_pickup_photo`: dispatcher sees pickup choices only with no attendant on the trip.

**Verification:** new tests failed first (except the open-case release, and the crew title limit which `TripService` already handled); full SQLite suite 404 tests, 2502 assertions, 1 skipped, passing. Not run: MySQL, browser, independent review.

## 2026-12-28: F12 and F20 returned to placeholders (fix/restore-absence-and-notice-placeholders, base e0b24a8)

**Why:** owner's order to remove planned absence requests (F12) and notices/in-app notifications (F20) as implemented features.

**F12 removed:** absence report/list/cancel, `AbsenceService`, `AbsenceRequest` model, `transport.absence` config, the "Planned absence" hint and one-tap Absent on the attendant list, the "reported absent" badge/confirm/warning on the handover page. F11 marking (boarded/absent/no-show), F13 reconciliation and roster rules are unchanged.

**F20 removed:** posting and listing notices, `NoticeService`, `Notice` model, `transport.notices` config, unread badge, mark-as-read routes.

**Kept, and why:** `NotificationService`, the `Notification` model/table and a read-only `/notifications` list. In-app rows are the only delivery of checklist, delay, boarding, head-count, handover, dues and route-change alerts, so that page cannot become a placeholder. Old notice notifications remain visible there.

**Database:** no migration added or changed. `absence_requests` and `notices` tables and rows are kept. Leftover active absences no longer affect anything; to list them: `select * from absence_requests where status = 'active' and end_date >= curdate();` and tell those guardians.

**Tests:** `AbsenceRequestTest` and `NoticeNotificationTest` removed with their features; own-only alert visibility moved to `RemovedFeaturePlaceholdersTest`; the planned-absence hint test removed; the reconciliation test now shows a leftover absence row accounts for nobody.

**Verification:** new tests failed first; SQLite and MySQL 8.0.46 suites pass (379 tests). Browser and independent review: pending at time of writing.

**Review corrections:** a plain header link to `/notifications` (no count, no unread state) so alerts are reachable from every page; a test for it, the dashboard tile and the guest redirect. Not changed: README still mentions absence requests (owner: do not modify README); unused `Notification::markAsRead()` left in place.

**Final verification:** MySQL 8.0.46: 380 tests, 2356 assertions, no failures (the dashboard assertion was tightened afterwards and its file re-run on SQLite). Browser on this branch: all suites pass except `c_team` 39/44; the same five F17/F18 steps fail identically on unchanged `main`, because that script expects billing rules that are not merged. `c_new4` 9/9 (one earlier failure was cancelled map tiles). Secret scan clean. Independent review and re-check: pass with suggestions.
