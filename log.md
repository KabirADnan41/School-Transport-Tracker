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
