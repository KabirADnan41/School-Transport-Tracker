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
| `tests/Feature/GuardianPickupTest.php` | New, 32 tests, synthetic data only |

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
