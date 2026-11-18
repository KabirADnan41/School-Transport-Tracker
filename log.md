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
