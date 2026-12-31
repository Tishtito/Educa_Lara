# Elimu Pass

Multi-school (SaaS) Laravel 13 rewrite of `Educa_vol_1`, a PHP school-management
system that shipped as four near-duplicate codebases against three separate
MySQL databases.

**Read `docs/ARCHITECTURE.md` before changing anything.** Most of the design here
is a response to a specific defect in the old system, and the reasoning is not
recoverable from the code alone.

## The rules that matter

1. **Tenancy fails closed.** `TenantScope` applies `whereRaw('1 = 0')` when no
   tenant is resolved. Never "fix" an empty result by loosening it.
2. **`TenantManager` must stay a singleton** (`AppServiceProvider::register()`).
   Unbind it and every scoped query silently returns nothing.
3. **Raw SQL only in `Repositories/`, and every repository takes `int $schoolId`
   as a required constructor argument.** Global scopes do not reach
   `DB::table()`. `tests/Feature/ArchitectureTest.php` enforces both halves.
4. **`Rule::exists` is not tenant-scoped** — it uses the query builder, not
   Eloquent. Add `->where('school_id', $schoolId)` to every exists rule against a
   tenant-owned table.
5. **`tenant` runs after `auth:sanctum` and before route model binding.** It is
   listed per route group (never appended to the API group), and
   `bootstrap/app.php` prioritises it ahead of `SubstituteBindings`. Get either
   wrong and bound models 404 for their own school.
6. **Resolve grade bands only through `GradingScale::bandFor()`.** It rounds
   half-up first; bands are whole-number ranges and a raw decimal like 50.50
   falls between them.
7. **MySQL identifiers max out at 64 chars.** Name composite indexes explicitly
   (`esr_exam_class_total_idx` style) — SQLite never complains.
8. **Derived data is output, never input.** Derived subject rows, result
   aggregates, positions and `exam_statistics` are rebuilt by
   `ExamComputationService` from entered paper rows. Never write them from a
   read path or by hand — change the entered marks and recompute.
9. **Every job declares its queue.** `results` for result computation;
   anything that can run for minutes goes on the `database-long` connection
   (report PDFs → `reports`, outbound messages → `notifications`). A new job's
   `$timeout` must stay below its connection's `retry_after`. Unique jobs need
   a `uniqueFor()` — the default lets a lost job block its key for a day.
   Operations: `docs/deployment-vps.md`.
10. **Read report cards only through `ReportCardService`.** It serves the
   snapshot frozen at publication for published exams. Building a card straight
   from `ReportCardBuilder` for a published exam would show parents something
   other than what was issued.
11. **`SchoolSetting` is not tenant-scoped.** Always filter by `school_id`.
12. **Long-running jobs take their connection from
   `config('elimupass.queue.long_connection')`**, never a hardcoded
   `'database-long'` — a named connection bypasses the sync queue in tests.
13. **Queued jobs hold ids, not tenant-owned models.** A worker has no tenant, so
   `SerializesModels` re-fetching through `TenantScope` fails closed. Load
   inside `handle()` with `TenantManager::withoutScope()` and run the work as
   the record's own school.
14. **Throw `ExaminationRuleViolation` subclasses for exam state rules** (409 by
   default). `bootstrap/app.php` renders them; controllers do not catch them.
15. **Tenant-owned factories pass `school_id` explicitly.** Do not rely on
   `BelongsToSchool` stamping it from the ambient tenant.
16. **Legacy data is children's personal data.** Real dumps are restored and
   imported locally only. Never commit a dump or an import/verify report, and
   never put a real name in a test — `tests/Support/LegacyFixture.php` is
   synthetic and reproduces each production quirk instead.
17. **The legacy importer must stay re-runnable.** Every row it writes is
   recorded in `legacy_migration_map`; a second run with unchanged legacy data
   must change nothing (`LegacyImportRunTest::test_importing_twice_changes_nothing`).
   Never write an admission number, password or other field the school can
   edit after import on a re-run. Anything the importer cannot decide goes to
   the quarantine or to a `legacy_decisions` question — never a guess.

18. **People-facing email extends `App\Notifications\ElimuPassMail`.** It queues
   on `notifications` after commit, sends under the school's name, logs to
   `email_log`, and must be `ShouldBeEncrypted` if it carries a sign-in link.
   Never `Mail::send` to a person directly. Links go through `AccountLinks`,
   which stores only token hashes. `docs/email.md`.

19. **Guard actions with permissions, never role slugs.** Routes use
   `->middleware('can:<slug>')`; code asks `$user->can(...)`. Slugs live in
   `App\Domain\Access\PermissionRegistry`; roles grant them per school.
   Record-level rules (which class, which marksheet) stay in the access services.
   `PermissionsTest` rejects unknown slugs and any `role:` middleware;
   `RouteAccessMatrixTest` pins who reaches every route. `docs/permissions.md`.
20. **Paid features sit behind `subscribed`.** A new route for exams, marking,
   mark lists, report cards, timetables or teaching materials goes inside the `subscribed` group in
   `routes/api.php`; `SubscriptionLockTest` lists every locked route and fails
   until the list is updated. Money only turns into days in
   `SubscriptionLedger`. Billing tables are not tenant-scoped (webhooks have no
   tenant), so every billing query names its `school_id`. `docs/billing.md`.

21. **Finance is an add-on: every fee route goes in `routes/finance/*`**, behind
   `module:finance`. Issued fee documents and payments are never edited (notes
   and reversals correct them), no balance is ever stored, and
   `LedgerAllocator::settle()` runs after anything that changes a pupil's
   account. Money is integer cents through `Money`. `docs/finance.md`.

## Conventions

- `declare(strict_types=1)` in every file.
- Models use `protected $guarded = ['id']`; migrations are the authority on
  columns.
- Comments explain *why*, and cite the legacy file and line where a decision
  reverses a specific old behaviour. Keep that habit — it is how the conversion
  stays reviewable.
- PHPUnit, not Pest. Tests run against MySQL (`educa_lara_test`), not SQLite.
- `./vendor/bin/pint` before committing.

## Legacy source

`../Educa_vol_1` — `lower-classes/` is the most current deployment and the best
reference for behaviour. Importing a school's data: `docs/legacy-import.md`.
