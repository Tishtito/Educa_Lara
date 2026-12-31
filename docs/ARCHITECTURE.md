# Elimu Pass — Architecture

Elimu Pass is a multi-school (SaaS) rewrite of `Educa_vol_1`, a PHP school-management
system deployed as four near-duplicate codebases against three unrelated MySQL
databases. This document records the decisions that shape the rewrite and why
each one exists, because most of them are responses to a specific defect in the
old system rather than general good practice.

---

## 1. Where the old system was

Four sibling deployments — `lower-classes/`, `upper-classes/`,
`Upper-classes-combined/`, `JSS/` — each with three portals (admin,
class-teacher, examiner), each portal a hand-rolled router + controllers with
SQL written inline. ~35,000 lines of PHP, of which roughly one quarter is
unique; the rest is copies.

The fork was forced by one table. `exam_results` carried **one column per
subject**, and the subject set differed per deployment:

| Deployment | `exam_results` subject columns |
|---|---|
| lower-classes | `Math, English, LS/SP, GRM, WRI, RDG, Kiswahili, KUS/KUZ, KUS, LUG, KUA, Enviromental, Creative, Religious` |
| upper-classes | `Math, English, Kiswahili, SciTech, AgricNutri, Creative, CRE, SST, CA_SST_CRE` |
| Upper-classes-combined | `Math, Gramma, Compo, English, Lugha, Insha, Kiswahili, SciTech, AgricNutri, Creative, CRE, SST` |
| JSS | `Math, Paper1English, Paper2English, English, paper1Kiswahili, paper2Kiswahili, Kiswahili, Technical, Agriculture, Creative, Religious, SST, Science` |

Every marklist, report and analytics controller string-concatenated its own
column list into SQL, so each had to be forked four ways. Normalising that table
is what collapses the four codebases into one.

Multi-school was achieved by copying the directory tree and creating another
database. There was no `schools` table, no roles table, and no authorization
beyond "which portal directory did you log into".

---

## 2. Tenancy

**Single database, shared schema, `school_id` discriminator.** Not
database-per-tenant, and not `stancl/tenancy` — the kernel is hand-written in
`app/Domain/Tenancy/`.

Every tenant-owned table carries
`foreignId('school_id')->constrained()->cascadeOnDelete()`, and **every unique
index on such a table is prefixed with `school_id`** — for example
`unique(['school_id', 'assessment_no'])`. That prefixing is what lets two schools
each have an assessment number `ADM-001`.

### The three model categories

| Category | Examples | `school_id` | Scoped? |
|---|---|---|---|
| Tenant-owned | `Student`, `Exam`, `SchoolClass`, `Subject` | required | yes, via `BelongsToSchool` |
| Platform reference | `Level`, `Grade`, `Role` | absent | no — shared by every tenant |
| Nullable-tenant | `GradingScale`, `SubjectAlias` | nullable; NULL = platform default | no — filtered explicitly |
| Auth | `User` | nullable; NULL = platform superadmin | no — see below |

`User` is deliberately not scoped: authentication has to find the user *before* a
tenant exists, and a superadmin belongs to no tenant. `username` and `email` are
unique **platform-wide** (2026_09_16_000100), because sign-in is
(username-or-email, password) with no school code — the account names its own
school. Until then uniqueness was per school, through a `school_key` column
(= `COALESCE(school_id, 0)`) that the same migration dropped. The tenant check
for users is done by `ResolveTenant`, which 403s when the hostname's school and
the user's school disagree.

### Enforcement

`TenantScope` (`app/Domain/Tenancy/Scopes/TenantScope.php`) is a global Eloquent
scope applied by the `BelongsToSchool` trait, which also stamps `school_id` on
create. **It fails closed**: with no tenant resolved it applies
`whereRaw('1 = 0')` rather than returning every school's rows. That default is
the single most important behaviour in the codebase and is pinned by
`tests/Feature/TenantScopeFailsClosedTest.php`.

`TenantManager` **must be bound as a singleton** (it is, in
`AppServiceProvider::register()`). `TenantScope` resolves it from the container
on every query; without the binding, auto-wiring returns a fresh instance and the
tenant set by middleware is invisible to the scope. It is also cleared between
queued jobs, so a long-lived worker never inherits the previous job's tenant.

### The repository rule

Global scopes are **Eloquent-only**. `DB::table()`, `DB::select()` and raw joins
bypass them completely — and the marklist is inherently a large raw join. So:

> All raw SQL lives in a class under a `Repositories/` directory that takes
> `int $schoolId` as a **required constructor argument**.

`tests/Feature/ArchitectureTest.php` enforces both halves: no raw query helper
outside `Repositories/`, and no repository without a `$schoolId` constructor
parameter. `MarklistRepository` is the first example.

### Resolution

`app/Http/Middleware/ResolveTenant.php`, aliased `tenant`. Because the API uses
**bearer tokens** rather than subdomain cookies, precedence is:

1. Hostname found in `school_domains` (production subdomains, and the compat
   window where several legacy hostnames map onto one tenant).
2. Otherwise the authenticated user's `school_id`.
3. Platform superadmins (`school_id` NULL) must name a school with an
   `X-School` header carrying its `uuid` or `slug`. Without one, no tenant is
   set and the fail-closed scope returns nothing — which is correct.
4. Hostname school ≠ user's school → **403**.

A suspended school is refused.

**Ordering is load-bearing, in both directions.** `tenant` must run **after**
`auth:sanctum` (it needs the user), so it is listed per route group rather than
appended to the API group, whose middleware runs before route middleware. It must
also run **before** route model binding: `SubstituteBindings` sits in the API
group, and when it ran first, `{exam}` was looked up with no tenant, the
fail-closed scope hid it, and every `GET /api/exams/{exam}` returned 404 — for
the school's own exams too. `bootstrap/app.php` fixes this with
`prependToPriorityList(before: SubstituteBindings::class, ...)`, giving
auth → tenant → bindings. `ExamsApiTest::test_it_shows_the_schools_own_exam`
pins it.

---

## 3. Authentication and authorization

- **Sanctum bearer tokens.** `POST /api/auth/login` returns a plain-text token.
  A session ends 90 days after sign-in, or after 30 days unused; each records
  its app, platform and sign-in method, and people can sign their devices out
  (`docs/authentication.md`).
- **Continue with Google** signs in an existing account by the Google ID token's
  verified email, then by the connected Google account (`users.google_sub`). It
  never creates accounts.
- **Credentials are `(identity, password)`**, where identity is the username or
  the email address, matched case-insensitively. No school code: both columns are
  unique platform-wide, so one account can be found from what the person typed.
  Legacy needed a school (one database each), and the first version of this API
  carried that over; `ResolveTenant` still resolves the tenant afterwards, from
  the user's own `school_id` (or the hostname, or `X-School` for superadmins).
- Two accounts can no longer share a username, so the administrator screens and
  the legacy importer check it platform-wide; the importer suffixes a clashing
  name with the school's code (`admin` -> `admin.riverside`) and says so in its
  report.
- Unknown user and wrong password return the **same** 422, so the endpoint
  cannot be used to enumerate usernames. Each auth route is rate-limited under
  its own counter (`throttle:6,1,login`) — unnamed throttles share one counter
  per IP, which let a few sign-in attempts use up the forgot-password
  allowance.
- **Self-service registration is not carried over.** Legacy exposed an open
  `POST /signup/register` on all three portals of every deployment: anyone could
  create an admin account. Users are created by a school admin.
- **Permissions, not roles, guard actions** (`docs/permissions.md`). Routes use
  `can:<permission>`, answered through `Gate::before` from the user's roles *in
  the resolved school*. Built-in roles are `super_admin` (everything),
  `school_admin` (every school permission, fixed), and `class_teacher` and
  `examiner` (code defaults a school may edit). Schools may also create their own
  roles. `RouteAccessMatrixTest` proved the switch from the old `role:` gates
  changed nobody's access, and still pins it.
- **Forced password change.** Users with `must_change_password` (every account
  imported from legacy) get 403 `{password_change_required: true}` from every
  route behind `password.changed` (`EnsurePasswordChanged`) until they call
  `POST /api/auth/password`. `auth/me`, `auth/logout` and `auth/password` stay
  reachable. Changing the password revokes the user's other tokens.

---

## 4. The examination model

The heart of the conversion. Four wide tables become two narrow ones.

### `exam_subject_scores` — two kinds of row

| Kind | `subject_paper_id` | `is_derived` | Meaning |
|---|---|---|---|
| entered | NOT NULL | false | one per paper an examiner marks |
| derived | NULL | true | the rolled-up subject score |

A single-paper subject still gets both. That uniformity is what removes the
four-way fork: every read path selects derived rows only and never needs to know
how many papers a subject has.

`max_marks` is **snapshotted onto the score at entry time**, not looked up.
Legacy recomputed aggregates against the *current* `marks_out_of`, so an admin
correcting a typo in it retroactively changed percentages on report cards
already issued.

### Aggregation is data, not code

`level_subjects.aggregation_rule` carries one of five `AggregationRule` cases.
The legacy behaviours map onto it exactly:

| Rule | Legacy source |
|---|---|
| `single` | upper-classes, and every non-split subject |
| `percentage_of_combined_max` | lower-classes (RDG+GRM → English) and JSS (Paper1+Paper2, hardcoded 50/50) |
| `sum` | Upper-classes-combined (Gramma+Compo → English, Lugha+Insha → Kiswahili) |
| `average`, `weighted_sum` | unused by any deployment; configurable without code |

The rule lives on `level_subjects` rather than `subjects` because the same
subject aggregates differently per level.

### `exam_student_results` keeps both `total_marks` and `mean_marks`

Upper-classes-combined stored a **mean** in the column named `total_marks` (its
`SubjectController.php:449` divides by subject count) while every other
deployment stored a sum. Collapsing them would silently rewrite every UCC report.

### Legacy-compatibility fields

- `exams.tie_policy = legacy_ordinal` — legacy ranked with `$rank = $index + 1`,
  no tie handling, totals cast to `(int)`. Imported exams keep that so their
  positions match the report cards parents already hold. New exams may not
  select it (rejected by `StoreExamRequest`).
- `exams.mean_policy` — legacy's mean queries required every subject column to be
  non-null, so a pupil missing one paper vanished from the class mean. That was
  never a decision; it fell out of the SQL. Now explicit.
- `exam_student_results.legacy_total_marks` / `legacy_grade_position` /
  `legacy_stream_position` — carried by the ETL so `legacy:verify` can compare
  without the source database online. **Dropped after cutover.**

### The computation pipeline

`ExamComputationService::compute(Exam)` turns entered paper marks into
everything the reports read. It is triggered explicitly — `POST
/api/exams/{exam}/compute` (school admin) or `php artisan exams:compute {id}` —
never as a side effect of viewing a page, which is what legacy did.

**Inputs are only the entered rows.** Derived subject rows, result aggregates
and positions, and `exam_statistics` are all rebuilt from scratch in one
transaction, under a row lock on the exam, so a run is idempotent and concurrent
runs serialise. `legacy_*` columns are never written. It runs as the exam's own
school whatever the ambient tenant, so console, queue and HTTP agree.

Allowed while the exam is `marking` or `locked` (recomputing a locked exam is
harmless — its marks cannot change). `draft`, `open`, `published` and
`archived` are refused, the API answering 409: a published exam has report
cards in circulation.

| Service | Pure? | Does |
|---|---|---|
| `AggregationService` | yes | papers → subject score, per `aggregation_rule` |
| `RankingService` | yes | scores → positions, per `tie_policy` |
| `StatisticsService` | yes | results → `exam_statistics` rows, per `mean_policy` |
| `GradeResolver` | no (one per school) | picks the scale, resolves the band |
| `ExamComputationService` | no | loads, orchestrates, writes |

Rules, and the legacy behaviour each settles:

- **A paper with no entered row leaves its subject pending**: no derived score,
  student not complete. lower-classes rejected RDG without GRM;
  Upper-classes-combined treated a missing paper as 0, so a half-marked English
  looked like a genuinely low score.
- **An absent paper scores 0 but its max still counts.** Only when every paper
  is absent is the subject absent (null score, no band). Absent subjects are
  excluded from totals, means and subject statistics. Absent counts as entered,
  so an absentee is still complete.
- **A genuine 0 is a score.** UCC skipped any subject whose sum was 0.
- **Positions rank `total_marks`**: grade position within the grade, stream
  position within the class (legacy "streams" are today's classes), subject
  position within grade and subject. Ties compare at 2 decimal places. Under
  `legacy_ordinal`, ties break by ascending id — legacy's tiebreak was MySQL row
  order, which is not reproducible; imported exams carry `legacy_*` positions
  for exact comparison.
- **Overall statistics summarise `mean_marks`, not totals**, because totals are
  not comparable across levels that sit different numbers of subjects.
- **Scale precedence**: exam paper scale → level-subject scale → school default
  for the level → school default → platform default for the level → platform
  default. `legacy_broken` scales are never chosen, and a scale id belonging to
  another school is ignored rather than trusted.

`DemoSchoolSeeder` enters only paper marks and then runs the real pipeline, so
the rows the marklist reads come from the same code a school uses.

### Which papers an exam sets

`subject_papers` is the **catalogue** of papers a subject can have; an exam's
own `exam_subject_papers` rows say which of them it actually sets, and out of
how many marks. That is what lets a Mid-Term set one English paper where the
End-Term sets two, without inventing a second subject — schools' paper counts
change per exam type, and before this the curriculum count applied to every
exam forever.

`App\Domain\Examination\ExamPapers` is the single answer to "what are this
exam's papers": the exam's rows for a subject, or, when it has none, the whole
catalogue — so exams configured before this, and any exam left on defaults,
behave exactly as they did. Marking, computation, report cards and the
marks-out-of editor all read it, so the sheet, the score and the card cannot
disagree.

The combination rule stays on the subject (`aggregation_rule`). `ExamSetupService`
refuses a selection the rule cannot serve: a `single` subject may keep several
catalogue papers as alternatives, but an exam sets exactly one of them.

### Exam lifecycle

`draft <-> open -> marking <-> locked -> published -> archived`, moved only by
`POST /api/exams/{exam}/transition` (school admin) through `ExamLifecycleService`.
Legacy `ExamsController::update` set any status on any exam.

- **→ open**: the exam must cover at least one class. If no subjects were chosen
  it takes every active subject at its classes' levels, each paper at its
  curriculum default marks-out-of. A hand-made selection is left alone —
  including a subject the school deliberately gave fewer papers.
- **→ locked**: results are computed synchronously.
- **→ published**: stamps `published_at`. Nothing leaves `published` except
  `archived`; correcting published results is a data fix, not a button.

Only `marking` accepts marks. Marks-out-of may change in `draft`, `open` and
`marking`, and is frozen from `locked` on.

### Mark entry

A **mark sheet** is one exam × one class × one subject. `MarkingController`
over `MarksheetService` (the exam's rules) and `MarkingAccess` (who may touch
which sheet):

| Endpoint | Who |
|---|---|
| `GET /api/exams/{exam}/marking` — sheets I can open, with progress | admin, examiner, class teacher |
| `GET /api/exams/{exam}/marksheet?class_id=&level_subject_id=` | as above, per sheet |
| `PUT /api/exams/{exam}/marksheet` — bulk save | admin, assigned examiner |
| `PUT /api/exams/{exam}/max-marks` | admin; an examiner only for one class they mark |
| `GET`/`PUT /api/me/selected-exam` | anyone signed in |

**Access is the full triple — class, subject, and the exam's academic year.**
Legacy JSS checked `(examiner, subject)` and ignored the class, so an examiner
assigned English in one Grade 7 class could mark English in all of them; its
Paper1/Paper2 branch skipped the check entirely. A term-scoped assignment only
applies to that term's exams. Class teachers of the class can view, not enter.

Saving is **all or nothing**. Each row is `{enrolment_id, subject_paper_id,
raw_score, is_absent}`:

- The max comes only from the exam's configuration (class override → exam-wide
  → curriculum default) and is **snapshotted** onto the score. JSS used a
  marks-out-of sent by the client.
- Marks are range-checked 0..max; an absent row may not carry a mark, and needs
  a max to exist too (a null snapshot would break the whole exam's computation).
- The enrolment must be in this class for the exam's year. Legacy looked the
  enrolment up by `student_id` alone.
- `raw_score: null` with `is_absent: false` **clears** the mark, returning the
  subject to pending.
- Rows whose value has not changed are not rewritten, so re-saving a whole
  sheet keeps who entered each mark (`entered_by`, `entered_at`).

**Changing marks-out-of under existing marks is refused (409)** unless the
request sets `apply_to_existing`, which re-snapshots those marks and rescales
them; no existing mark may exceed the new max. An exam-wide change leaves
classes that have their own override alone. Legacy let any examiner change it
at any time, silently changing what entered marks meant.

### Recomputation after saves

A save that changes anything stamps `exams.marks_changed_at` and dispatches
`App\Jobs\ComputeExamResults` on the dedicated `results` queue, after the
transaction commits. The job is `ShouldBeUniqueUntilProcessing` on the exam id,
so a burst of saves collapses into one run while a save made during a run still
queues another. Its lock expires after 5 minutes (`uniqueFor`): a job lost before
a worker starts it would otherwise hold the lock for a day and silently swallow
every later dispatch for that exam.

Results carry their own freshness. `ExamComputationService` stamps
`exams.results_computed_at` with the moment it **starts** reading marks, both at
microsecond precision, so a mark saved mid-run still reads as stale. The
marking, marksheet, marklist and exam responses expose `results_up_to_date`.

`exams:recompute-stale` (every 5 minutes) re-queues any computable exam still
stale after a 2-minute grace, releasing a lost job's lock first. Lost jobs,
failed jobs and downtime heal on their own.

The job holds the exam **id**, not the model: `SerializesModels` would re-fetch
the exam through `TenantScope` on a worker with no tenant, fail closed, and
throw.

**Operating it** — workers, scheduler, alerting, deploys — is in
[deployment-vps.md](./deployment-vps.md).

### Report cards

Two cards, as legacy produced (`App\Domain\Reporting`):

| Layout | Shows | Legacy |
|---|---|---|
| `single` | one exam; each subject once with a percentage and performance level | `ReportsController::download()` |
| `term` | the term's Mid-Term and End-Term side by side; each multi-paper subject's papers (strands) above it, marked but unbanded and not totalled | `reportCombined()` + `marklistSubjects()` / `coreSubjects()` (lower-classes, Dev) |

**One builder, three consumers.** `ReportCardBuilder` assembles each card's
content as a plain array; the JSON API, the dompdf PDF and the publication
snapshot all use it, so they cannot disagree. It runs a fixed number of queries
per class, however many students (legacy ran three per student).

**Read cards only through `ReportCardService`.** For a published or archived
exam it serves the snapshot frozen at publication (`report_card_snapshots`,
one per student, SHA-256 checksum over a canonical encoding); anything else is
built live. Every card says which (`is_snapshot`). Publishing snapshots every
student in the same transaction as the status change.

Legacy defects this closes:
- **Wrong-year term cards.** `reportCombined()` found the companion exam by
  `term = 'Term 1'` with no year. Companions must share the exam's academic year
  and term.
- **Current class on historical cards.** Legacy printed `students.class` and
  found the tutor by it. Class and class teacher come from the enrolment and
  assignment for the exam's year.
- **Hardcoded school name** ("PCEA Junior Secondary School" on lower-classes
  cards). School details come from `schools`; head teacher and footer from
  school settings.
- **Cards from unfinished marking.** Results must be final: `locked`,
  `published` or `archived`.
- **Token-in-URL access.** Cards are for school admins and the class teacher of
  that class in that year; examiners do not issue cards.
- **Rendering in the request.** A whole class is a queued
  `GenerateReportCardBatch` on the `reports` queue; one student's PDF is
  immediate.

**Typed onto the card** (legacy printed blank lines): class teacher's remarks
and fee balance per student per exam (`report_card_entries`, frozen on
publication); closing date, next opening date and next term's feeding amount
from `terms`; the head teacher's name from settings. Signatures stay blank
lines. Anything not filled in prints legacy's blank line.

**Templates.** A school chooses the design its cards are printed in
(`ReportTemplate`: `classic` — the ported legacy card and the default —
`modern`, `formal`; school setting `report_card.template`, under
`manage_school_profile`). A template changes how a card looks, never what it
says: all three print the same builder payload. Not to be confused with
`ReportLayout`, which is the card's content.

- The template is **on the card** (`template` in the payload), not looked up at
  render time, so publication freezes it with everything else: an issued card
  keeps the design it went home in, whatever the school chooses later. A
  snapshot row's template is fixed for good — freezing the exam again (the
  legacy importer's finalise step does, on every run) carries the stored
  template over, so a second run still changes nothing.
- Cards frozen before templates existed have no `template` key. They read as
  `classic` on the way out and are never rewritten: the checksum is over what
  was issued.
- `GET school/report-card-templates/{template}/preview` prints
  `ReportCardSample` — a made-up pupil under the school's own name and logo. It
  reads no pupil data and sits outside `subscribed`.
- **Adding a template:** a case in `ReportTemplate` (with label and
  description) and `resources/views/reports/templates/<value>/card.blade.php`
  + `card.css`. Every selector goes under a prefix of its own (`rp-` classic,
  `rm-` modern, `rf-` formal) and nothing styles `body` or changes `@page`,
  because one document can mix templates (a class batch of cards issued under
  different ones) and gets each stylesheet once. Add it to nothing else: the
  settings API, picker, renderer and the one-page tests in `ReportCardApiTest`
  go by `ReportTemplate::cases()`. Never rename or remove a case that cards
  could have been issued with. The static designs the new templates were
  ported from are in `design/report-cards/`.
- **Capacity.** Classic's stylesheet is legacy's, unchanged, and holds about
  ten subjects on a single-exam card, or six subjects plus four strand rows on
  a term card, before a second page. Modern and Formal hold twelve subjects
  plus seven strand rows. The sample card is sized to fit Classic.

**Rendering.** dompdf, each card through its template's view and print
stylesheet (`resources/views/reports/templates/<template>/`; table layout, one
A4 page per student). Locked down harder than legacy, which enabled remote loading: remote
resources, PHP and JavaScript are off, the filesystem is chrooted to the report
views, and the logo is read from the school's storage and inlined. Teacher text
is escaped.

---

## 5. Grading

`grading_scales` + `grade_bands` replace `point_boundaries`.

Legacy was broken two ways at once. Its 48 seeded rows (four per subject) all had
`min_marks = 0, max_marks = 100`, and the lookup was
`... BETWEEN min_marks AND max_marks LIMIT 1` **with no `ORDER BY`** — so the
first row always won and **every pupil in the school read "EXCEEDING
EXPECTATIONS"**.

`GradingScale::validateBands()` returns human-readable problems for overlaps,
gaps and inverted ranges. `PlatformGradingScaleSeeder` asserts it returns empty
before finishing, and `GradingScaleValidateBandsTest` pins it against the exact
legacy shape.

The platform default (`school_id` NULL) is four contiguous bands: BE-1 0–25,
AE-2 26–50, ME-3 51–75, EE-4 76–100.

### Marks are rounded half-up before band lookup

Bands are whole-number ranges but scores are decimals, and aggregation produces
fractions — a two-paper English at 50.50 falls between AE-2's 50 and ME-3's 51
and matches no band. **Always resolve through `GradingScale::bandFor()`**, which
rounds half-up first; never compare a raw score against `min_marks`/`max_marks`
directly.

Half-up is what legacy did implicitly: it wrote the float from
`((RDG + GRM) / combinedMax) * 100` into the `INT` column `exam_results.English`,
and MySQL rounds on insert. Matching it keeps imported pupils in the band their
printed report card shows. `GradingScaleValidateBandsTest` checks that every
hundredth from 0.00 to 100.00 resolves.

---

## 6. Other legacy defects the schema closes

- **Cross-year result bleed.** Legacy declared `exam_results.student_class_id`
  NOT NULL but then read by `student_id` alone, so historical results leaked
  across academic years. Results now hang off `enrolment_id`, with
  `unique(['exam_id', 'enrolment_id'])`.
- **Free-text class names.** `students.class` was a VARCHAR with nothing keeping
  it agreeing with `classes.class_name`. `class_aliases` is the permanent
  reconciler for the five legacy columns that held such strings.
- **Four incompatible examiner models.** JSS had `examiner_subject_classes`
  triples; upper-classes had `examiner_subjects` × `examiner_classes`;
  lower-classes and UCC had only `examiners.class_assigned`, so an examiner
  implicitly marked every subject in their class. All collapse onto
  `examiner_assignments`, with `origin` tagging the inferred ones.
- **Write-on-read.** `MarkListController` recomputed totals and positions and
  wrote them back to `exam_results` on every page load. Viewing a marklist
  mutated it. The new endpoint is strictly read-only
  (`MarklistApiTest::test_reading_a_marklist_does_not_write_to_it`).

### Importing legacy schools

Runbook: `docs/legacy-import.md`. The design choices that are not visible from
the commands:

- **Gate on raw marks, report on derived values.** Profiling the production
  databases showed legacy totals double-counted strands, most stored positions
  were stale, and stored combined English disagreed with its papers in dozens of
  rows. So `legacy:verify` requires every non-null mark *cell* to arrive exactly
  (or be accounted for), and the pipeline recomputes everything derived.
  Legacy's own totals and positions ride along in `legacy_*` columns for the
  comparison report.
- **Placement from the exam's year, not the stored link.** Production results
  of 2026 exams point at the pupil's 2025 `student_classes` row — the
  cross-year bug above, live. The importer ignores `student_class_id` except to
  break ties.
- **Curriculum is chosen per exam and class from the data**
  (`Profiles/`, `SubjectVariant`): a lower-classes exam in early 2026 has some
  classes marked on Reading + Grammar and others on a single English mark.
  Curriculum versions are `level_subjects` rows distinguished by
  `effective_from_year_id` and `paper_count`.
- **Questions, not guesses.** `DecisionBook` stores a checksum of each question;
  if legacy changes so the question changes, the old answer is not reused.
  Questions and quarantine are written after the import transaction, so a dry
  run or a refused run still leaves them for the school.
- **Legacy password hashes are written with the query builder.** The `hashed`
  cast refuses a bcrypt hash whose cost differs from `BCRYPT_ROUNDS`, and legacy
  hashes are cost 10.

---

## 7. Timetabling

New build, not conversion: legacy had no timetable. The design starts from the
standalone CBC generator (`../Timetable-Generater--CBC-`) and closes its defects.
Code in `app/Domain/Timetabling/`.

### Inputs

| Table | Holds | Replaces (CBC generator) |
|---|---|---|
| `bell_schedules` + `bell_periods` | The school day per level (NULL level = school default): days, and lesson/break/lunch periods with real times | One periods-per-day number per level, with clock times hardcoded in JavaScript (max 9) |
| `lesson_requirements` | Lessons per week per grade and subject, with a daily limit and how many are doubles | `grade_subject_requirements` |
| `teacher_subjects` | The level subjects each teacher can teach in a year (ticks) | `teacher_subject_grades`, without its NULL "all streams" rows |
| `teaching_assignments` | Optional **pin**: one teacher for a class, subject and year | — |

A teacher ticks subjects, not classes; **the generator decides which classes
each one gets** (`TeacherAllocator`, pure PHP, seeded). A pin in
`teaching_assignments` always wins over the ticks, so an admin can still fix a
class to a person. Both are separate from `examiner_assignments` on purpose:
who marks a subject is not always who teaches it. `POST
/teacher-subjects/from-examiners` ticks each examiner's subjects (and
`/teaching-assignments/from-examiners` pins), so a school does not enter the
mapping twice. Only active staff count.

The allocator takes every class-subject a timetable needs, fixes the pinned
ones (counted in their teacher's load), then decides the rest scarcest first
(fewest teachers who ticked it), each to the least-loaded teacher who still
has room. A teacher's room is the distinct non-overlapping lesson times across
every class they could be given. A locked lesson kept by `keep_locked_from`
keeps its teacher while they still tick the subject (or are pinned to it).

### Generation

`POST /timetables` checks readiness (`ReadinessCheck`: missing bell schedule,
lessons per week, teachers; inactive teachers; more lessons than periods; a
teacher with more lessons than their classes have periods; daily limits that
cannot fit; a subject nobody ticked or pinned, `missing_teacher`; a subject
whose unpinned classes need more lessons than its teachers have periods,
`subject_capacity`), answers 422 with the list if anything blocks, and otherwise
records a `queued` timetable and dispatches `GenerateTimetable` on the
`timetables` queue (long connection). One run per school and year at a time; a
run silent for `elimupass.timetable.stale_minutes` is presumed lost.

`TimetableSolver` is pure PHP with no database (`SolverInput` → `SolverResult`),
so it can be unit-tested and later replaced by an external solver:

- hardest lessons first (doubles, busiest teachers, fullest classes);
- greedy placement by soft cost (spread a subject over the week, no
  back-to-back repeats, even days for classes and teachers);
- a lesson with nowhere to go evicts at most two lessons in its way and
  re-places them, two levels deep, before the attempt gives up on it — the CBC
  generator restarted the whole school instead, up to 80 times;
- local search improves the soft cost once everything fits;
- seeded: the seed is stored, so a run can be reproduced.

`TimetableGenerator::run` allocates teachers with the timetable's seed, then
solves. If the allocation leaves a class without a teacher, or the solve fails
with a teacher busy, it re-allocates with seed + 1, + 2, … — at most five
allocations, all inside `elimupass.timetable.time_limit_ms` (`stats.allocations`).
When every subject is pinned there is nothing to re-allocate and the solver
gets the whole time limit.

**Teacher clashes are clock-time overlaps, not equal period numbers**: levels
can run different bells (30-minute lessons in lower primary, 40 in junior
secondary), so period 3 of one is not period 3 of the other. That is why
`timetable_lessons` has a unique index for the class slot but none for the
teacher; the solver and `TimetableEditor` check overlaps.

A failed run stores `diagnostics` naming each lesson it could not place and why
(class full, teacher busy at every free period, daily limit, no consecutive
periods for a double). A successful one writes every lesson in one
transaction; times are **snapshotted** onto the lessons, so editing a bell
schedule later never moves a timetable already issued.

### Lifecycle

`queued → generating → draft | failed`, then `draft → published → archived`.
Only a draft can be edited: move a lesson to a free period or swap it
(`TimetableEditor` refuses a teacher clash with 409, and warns when a daily
limit is exceeded), and lock lessons so `keep_locked_from` regeneration keeps
them. Publishing archives the previously published timetable for the same year
and term in the same transaction. A published timetable is changed by
duplicating it as a draft and publishing that.

### Who sees what

`manage_timetables` (set-up, generate, edit, publish) and `view_timetables`
(any class or teacher) are admin permissions. `view_own_timetable` is a
staff-portal duty (`DefaultRoles::PORTAL_ONLY`; default for class teachers and
examiners): `GET /me/timetable` returns the signed-in teacher's lessons from the
**published** timetable only (current year; the current term's if one exists,
else the year's), and `GET /my/classes/{class}/timetable` a class teacher's
class (`ClassTeachingAccess`). Every timetable route is behind `subscribed`.

---

## 8. Layout

```
app/Domain/
  Academics/    AcademicYear, Term, Level, Grade, Stream, SchoolClass, ClassAlias
  Curriculum/   Subject, LevelSubject, SubjectPaper, SubjectAlias + AggregationRule
  Examination/  Exam, ExamSubject, ExamSubjectPaper, ExamStudentResult,
                ExamSubjectScore, ExamStatistic + enums + Repositories/
  Grading/      GradingScale, GradeBand
  People/       User, Role, Student, StudentEnrolment, assignments, UserPreference
  Tenancy/      School, SchoolDomain, SchoolSetting, TenantManager, TenantScope,
                BelongsToSchool
  Timetabling/  BellSchedule, BellPeriod, LessonRequirement, TeachingAssignment,
                Timetable, TimetableLesson + Solver/ (pure) + Services/
  Resources/    TeachingMaterial + TeachingMaterialAccess + Services/
  Finance/      Fee* models + Ledger/ (money, balances, allocation: the only writers),
                Approvals/, Setup/, Invoicing/, Awards/, Payments/, Reports/,
                Printing/, Repositories/ (arrears, revenue, statements)
  LegacyImport/ LegacyImporter + Steps/, Profiles/ (per-section curriculum),
                Mapping/ (MigrationMap, class and name parsing), Review/
                (DecisionBook), Verification/, Repositories/ (legacy reads)
app/Http/       Controllers/Api, Middleware, Requests, Resources
```

Models use `protected $guarded = ['id']`; the migrations are the authority on
columns. Factories mirror the domain namespaces under
`database/factories/Domain/...`.

**Tenant-owned factories pass `school_id` explicitly.** Relying on
`BelongsToSchool`'s stamping would attach rows to whichever school the test
happened to have resolved.

---

## 9. Conversion status

Verified 2026-09-13: `migrate:fresh --seed` clean on MySQL, 261/261 tests
passing, the computation, marking, queue-operations and report-card code mutation-checked (42 injected bugs, all caught),
and the slice exercised by hand against `php artisan serve`: login, tenant
isolation between two seeded schools, marklist, role refusals, superadmin
`X-School`, token revocation, computing exams through the API and console, and the
full marking workflow (create → open → mark → queue worker recomputes → lock →
publish → edits refused) with a real database queue worker, and the checked-in
Supervisor config run under a real supervisord through an outage: stale flags,
`/up` failing, one alert mail, recovery mail, a lost job healed, graceful
`queue:restart`; and report cards end to end (remarks typed, exam published,
edits refused, class PDF generated by a real database-long worker, one page per
student).

| Area | State |
|---|---|
| Schema (30+ tables) | done, migrates on MySQL |
| Domain models + tenancy kernel | done |
| Tenancy resolution + enforcement | done, tested |
| Sanctum auth, roles | done, tested |
| Reference + demo seeders, factories | done |
| Exams API, marklist read endpoint | done, tested |
| Computation pipeline (aggregation, grading, ranking, statistics) + compute endpoint and command | done, tested |
| Exam lifecycle, mark entry, marks-out-of, selected exam, queued recompute | done, tested |
| Queue operations: dedicated workers, stale-results self-healing, heartbeats, `/up`, ops email, Supervisor + cron config | done, tested, run under real Supervisor |
| Report cards: single + term layouts, typed remarks / fee balance / term dates, PDF (one student, queued class batch), publication snapshots | done, tested; follows the lower-classes `Dev` layout as of 2026-09-13 — later legacy changes must be carried over |
| Legacy import: `legacy:import` / `legacy:review` / `legacy:verify`, forced password change | done, tested on a synthetic fixture of every measured production quirk; runbook `docs/legacy-import.md` |
| Admin API for the React admin app (`../Educa_Admin`): CORS for the PWA and Capacitor origins, lookup lists (levels, grades, years, streams, classes), platform school list | done, tested |
| School set-up API: academic years + terms (create, current, delete-if-unused), streams, classes; subjects, level subjects + papers (the catalogue; existing papers and the combination rule frozen once examined, adding a paper stays open because each exam names its own); grading scales + bands (contiguous 0-100, platform scales read-only, bands on published results immutable, live exams recomputed via `ResultsInvalidation`); exam edit (structure draft-only, name/dates until published), delete untouched drafts, choose subjects | done, tested |
| People API: staff accounts (temporary passwords, forced change, last-admin guard), class teacher and examiner assignments (copy between years, inferred legacy grants confirmed on save), pupils (admit, move, status, results history, delete-if-unrecorded; assessment numbers unique per school), CSV import (all-or-nothing, dry run), year-end promotion (dry run on the same code path, never re-places a pupil) | done, tested |
| Analytics (read-only): grade-wide stream list, exam statistics (MSS by class/grade/level/school, subject means), dashboard with set-up gaps; school profile + logo upload (feeds report card PDFs); platform school provisioning and suspension | done, tested |
| Staff portal API for `../Educa_Portal`: my assignments, my exams with marking progress (`MarkingOverview`, shared with the marking tab), class-teacher pupils (roster, admit into own class, move out, profile and results of pupils taught — `ClassTeachingAccess`); mark list now limited to the class teacher's own classes and to classes in the exam | done, tested |
| Email: `ElimuPassMail` base (queued after commit, school-branded sender, reply-to school, delivery log, encrypted secrets), `mail:test`; staff invitations by email (resend/cancel, first admin of a new school), forgot-password links, password-changed notices — `docs/email.md` | done, tested |
| Permissions: registry in code + `permissions:sync`, `can:` on every route, per-school role permissions, schools' own roles, no-escalation, `/auth/me` permissions, Roles & permissions screen — `docs/permissions.md` | done, tested |
| Sign-in: Continue with Google (web, Android, iOS; invitations too), session lifetime + idle expiry + `sessions:prune`, signed-in devices and staff sign-out — `docs/authentication.md` | done, tested (Google verified against a local key set; not yet against real Google clients) |
| Subscriptions: one per school (price and cycle set by the superadmin, trial, credit balance), `subscribed` lock (402) on exams, marking, mark lists and report cards, M-Pesa STK push + Paybill webhooks with reconciliation, receipts and reminders, platform billing — `docs/billing.md` | done, tested (Daraja faked; not yet run against the sandbox) |
| SMS | not started — legacy only ever appended to `logs/sms.log`; no gateway existed |
| Timetables: bell schedules per level (CBC defaults), lessons per week, subject teachers (filled from examiners, copied between years), readiness check, queued generation with a repairing solver, draft editing (move/swap/lock), publication, staff portal "my timetable" and class timetable | done, tested (`TimetableSolverTest`, `TimetablesApiTest`); new build |
| Teaching materials: files shared with teachers by section and grade, private disk, draft/publish, replace, soft delete + `materials:prune`, portal "My grades" — `docs/teaching-materials.md` | done, tested (`TeachingMaterialsApiTest`); new build, paid feature |
| Finance (optional add-on, `module:finance`): fee types, guardians, versioned structures with approval, invoices, notes, scholarships and sponsors, payments, refunds and deposits, arrears, statements, balance notices — `docs/finance.md` | done, tested (`tests/Feature/Finance`), and used end to end in a browser; new build. Parents' M-Pesa payments, SMS notices and a general ledger are not started |
| Attendance, parent/student portals | absent from legacy; new build, not conversion |

Remaining conversion work, in the order it unblocks the most: the first real
school's import and cutover, then SMS. The admin app is `../Educa_Admin`; the
staff portal for class teachers and examiners is `../Educa_Portal`.

---

## 10. Running it

```bash
composer install
cp .env.example .env && php artisan key:generate
php artisan migrate:fresh --seed     # MySQL: educa_lara
php artisan test                     # MySQL: educa_lara_test
composer run dev                     # serve + queue:listen on every queue + logs + vite + ngrok tunnel (M-Pesa callbacks)
composer run dev:workers             # optional, in a second terminal: the servers' queue:work workers, so the queue health page is accurate; restart after code changes
```

Seeded logins (password `password` for all): `superadmin` (platform, needs an
`X-School` header), and `admin` / `teacher` / `examiner` in each of the `gatimu`
and `riverside` demo schools.

```bash
TOKEN=$(curl -s -X POST localhost:8000/api/auth/login \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"username":"admin","password":"password","school":"gatimu"}' \
  | python3 -c 'import sys,json; print(json.load(sys.stdin)["data"]["token"])')

curl -s localhost:8000/api/exams -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json'
```
