# Action Notes + Paid Lessons Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let the Manager keep dated, status-tagged action notes on students and teachers (newest shown + filterable on list pages), and track Paid / Studied / Course lesson counts for students.

**Architecture:** One polymorphic `action_notes` table (morph map `student`/`teacher`) behind a `HasActionNotes` trait shared by `Student` and `Teacher`; "newest" is a single `latestActionNote()` `ofMany` relation reused by list column, filter and profile. One Manager-only `ActionNoteController` for writes; one Blade partial renders the Actions section on 4 profile pages (read-only for Vice-Manager). Student gets a nullable `paid_lessons` column; the Account input is removed and `username` follows `student_id`.

**Tech Stack:** Laravel 13, PHP 8.3, Blade + Alpine.js, Tailwind (project tokens: `bg-surface-container-low`, `text-secondary`, `px-lg py-md`, `material-symbols-outlined`…), MySQL (prod) / SQLite in-memory (tests), PHPUnit 12.

**Spec:** `docs/superpowers/specs/2026-12-20-action-notes-design.md`

## Global Constraints

- **The docker MySQL `bea_english` is PRODUCTION.** Never run `migrate:fresh|refresh|reset|rollback`, `db:seed`, `db:wipe`, `config:cache`, or manual UPDATE/DELETE against it. Migrations are additive only.
- Tests run with `docker exec bea-english-admin-php-1 php artisan test …` (SQLite `:memory:` via `phpunit.xml`). Before the first run of each session confirm `bootstrap/cache/config.php` does not exist.
- Baseline: 57 passed, 3 failed (`Tests\Feature\Auth\LoginTest`, stale test — fixed in Task 0). After Task 0, "suite green" means 0 failures.
- Statuses (value → label → badge): `done` → Done → green; `in_progress` → In progress → amber; `pending` → Not handled → red; `not_needed` → Not needed → gray. Defined in one place only.
- "Newest" = max `action_date`, tie → max `id`. Everywhere.
- Filter query param name: `status`; accepted values: the 4 status values + `none`; anything else ignored.
- COURSE list cell: `{paid_lessons ?? 0}/{studied}/{course}` with `course` raw. Paid card shows `paid_lessons ?? 0`. Studied card shows bare number.
- Dates displayed `d/m/Y`.
- Vice-Manager: read-only; no new vice-manager routes.
- UI copy in English, matching existing admin UI.
- Commit after each task (local commits only; no push).

## Review Focus

1. An older note has status X, a newer note has status Y → filtering by X must **not** return that row (Task 1 test `test_filter_matches_only_newest_note_status`).
2. Two notes on the same date → the later-created one is "newest" in list column and filter (Task 1 `test_same_date_tie_breaks_on_id`; Task 5 list render test).
3. Manager edits a student without changing Student ID while their username differs → login must not change (Task 4 `test_update_keeps_username_when_student_id_unchanged`).
4. Student ID equal to an existing teacher/manager username → validation error, not a 500 (Task 4 `test_student_id_cannot_collide_with_other_username`).
5. Note content with HTML/newlines → shown escaped with line breaks kept, no XSS (Task 3 `test_note_content_is_escaped_and_keeps_line_breaks`).

---

### Task 0: Fix stale LoginTest (pre-existing 3 failures)

Root cause: commit `1a2e458` switched login from `email` to `username`, and post-login routes are `dashboard` (`/dashboard`, manager & vice-manager), `teacher.dashboard` (`/teacher`), `student.dashboard` (`/student`); the test still posts `email` and expects `/manager/dashboard`, `/teacher/dashboard`, `/student/dashboard`. App code is correct — **only the test file changes.**

**Files:**
- Modify: `tests/Feature/Auth/LoginTest.php`

- [ ] **Step 1:** In the 3 failing tests post `['username' => $user->username, 'password' => 'password']` and assert `assertRedirect(route('dashboard'))` (manager), `route('teacher.dashboard')`, `route('student.dashboard')`; also `$this->assertAuthenticatedAs($user)`.
- [ ] **Step 2:** Add `test_vice_manager_redirected_to_dashboard_after_login` (`User::factory()->state(['role' => 'vice-manager'])`) → `route('dashboard')`.
- [ ] **Step 3: Run** `docker exec bea-english-admin-php-1 php artisan test` → **all pass, 0 failures** (61 tests). From here on "suite green" means 0 failures.
- [ ] **Step 4: Commit** `test: update LoginTest for username login and current dashboard routes`

---

### Task 1: Data layer — migrations, enum, model, trait, factory

**Files:**
- Create: `database/migrations/2026_12_20_000001_add_paid_lessons_to_students_table.php`
- Create: `database/migrations/2026_12_20_000002_create_action_notes_table.php`
- Create: `app/Enums/ActionStatus.php`
- Create: `app/Models/ActionNote.php`
- Create: `app/Models/Concerns/HasActionNotes.php`
- Create: `database/factories/ActionNoteFactory.php`
- Modify: `app/Models/Student.php`, `app/Models/Teacher.php`, `app/Providers/AppServiceProvider.php`
- Test: `tests/Feature/ActionNotes/NewestActionTest.php`

**Interfaces:**
- Produces:
  - `enum ActionStatus: string { Done='done'; InProgress='in_progress'; Pending='pending'; NotNeeded='not_needed'; public function label(): string; public function badgeClasses(): string; }` (badgeClasses returns Tailwind bg+text classes, e.g. green `bg-emerald-100 text-emerald-800`, amber, red `bg-rose-100 text-rose-800`, gray).
  - `ActionNote` — fillable `action_date, content, status, created_by`; casts `action_date => 'date'`, `status => ActionStatus::class`; `notable(): MorphTo`; `creator(): BelongsTo`.
  - Trait `HasActionNotes`: `actionNotes(): MorphMany` (ordered `action_date desc, id desc`), `latestActionNote(): MorphOne` (`morphOne(ActionNote::class,'notable')->ofMany(['action_date'=>'max','id'=>'max'])`), `scopeWhereNewestActionStatus(Builder $q, ?string $status): Builder` (`none` → `whereDoesntHave('actionNotes')`; valid status → `whereHas('latestActionNote', fn => where status)`; else no-op).
  - `Student`: `paid_lessons` fillable, cast `integer`.
  - Morph map in `AppServiceProvider::boot()`: `Relation::enforceMorphMap(['student' => Student::class, 'teacher' => Teacher::class])`.
  - `ActionNoteFactory`: defaults `action_date` today, `content` sentence, `status` `pending`, `notable` → `Student::factory()`; `created_by` null.

Migration details: `paid_lessons` `unsignedSmallInteger()->nullable()->after('course')`, down drops column. `action_notes`: `id`, `morphs('notable')`, `date('action_date')`, `text('content')`, `string('status', 20)`, `foreignId('created_by')->nullable()->constrained('users')->nullOnDelete()`, `timestamps()`, `index(['notable_type','notable_id','action_date','id'])`.

- [ ] **Step 1: Write failing tests** in `tests/Feature/ActionNotes/NewestActionTest.php` (`RefreshDatabase`):
  - `test_latest_note_is_the_one_with_greatest_date` — notes 2026-12-01 (done), 2026-12-10 (pending), 2026-12-05 (in_progress) → `$student->latestActionNote->status === ActionStatus::Pending`.
  - `test_same_date_tie_breaks_on_id` — two notes same date, first `done`, second `in_progress` → latest is `InProgress`.
  - `test_filter_matches_only_newest_note_status` — student A: older `done`, newer `pending`; student B: only `done` → `Student::whereNewestActionStatus('done')->pluck('id')` equals `[B]`; `'pending'` equals `[A]`.
  - `test_filter_none_returns_owners_without_notes` — A has note, C none → `whereNewestActionStatus('none')` = `[C]`.
  - `test_invalid_status_is_ignored` — `whereNewestActionStatus('bogus')->count()` equals total.
  - `test_teacher_notes_are_stored_with_morph_alias` — note on a teacher → `assertDatabaseHas('action_notes', ['notable_type' => 'teacher'])`; teacher latestActionNote works.
- [ ] **Step 2: Run** `docker exec bea-english-admin-php-1 php artisan test --filter=NewestActionTest` → FAIL (class/table missing).
- [ ] **Step 3: Implement** the files above.
- [ ] **Step 4: Run** same filter → PASS; then full suite → green.
- [ ] **Step 5: Commit** `feat: add action_notes table, ActionStatus enum and paid_lessons column`

---

### Task 2: Manager write routes for notes + cleanup on delete

**Files:**
- Create: `app/Http/Controllers/Manager/ActionNoteController.php`
- Modify: `routes/web.php` (inside `role:manager` group, after Students resource)
- Modify: `app/Http/Controllers/Manager/StudentController.php::destroy`, `app/Http/Controllers/Manager/TeacherController.php::destroy`
- Test: `tests/Feature/Manager/ActionNoteCrudTest.php`

**Interfaces:**
- Consumes: Task 1 `ActionNote`, `ActionStatus`, `actionNotes()`.
- Produces routes:
  - `POST students/{student}/action-notes` → `storeForStudent(Request, Student): RedirectResponse` — name `manager.students.action-notes.store`
  - `POST teachers/{teacher}/action-notes` → `storeForTeacher(Request, Teacher)` — `manager.teachers.action-notes.store`
  - `PUT action-notes/{actionNote}` → `update(Request, ActionNote)` — `manager.action-notes.update`
  - `DELETE action-notes/{actionNote}` → `destroy(ActionNote)` — `manager.action-notes.destroy`
- Validation (shared private method): `action_date` required|date; `content` required|string|max:2000; `status` required|`Rule::enum(ActionStatus::class)`. Use `validateWithBag('actionNote', …)`. For update, also put the note id in the session (`withErrors` bag + `->with('editing_note_id', $id)` via `back()->withInput()` is acceptable; builder's call) so the partial can reopen the edited row.
- Redirect: to `manager.students.show`/`manager.teachers.show` of the note's owner + `#actions`, flash `success` ("Action added." / "Action updated." / "Action deleted.").
- `store*` sets `created_by = $request->user()->id`.

- [ ] **Step 1: Failing tests:**
  - `test_manager_can_add_note_to_student` — post `{action_date:'2026-12-20', content:'Nhắc nộp học phí', status:'pending'}` → redirect to `route('manager.students.show',$s).'#actions'`; DB has row with `notable_type 'student'`, `created_by` = manager id.
  - `test_manager_can_add_note_to_teacher` — same for teacher.
  - `test_manager_can_update_note` — status → `done`, content changed → DB updated, redirect to owner show.
  - `test_manager_can_delete_note` — row gone.
  - `test_validation_rejects_bad_input` — missing date / empty content / status `'xyz'` → session has errors in bag `actionNote`; no row.
  - `test_non_managers_cannot_write_notes` — vice-manager, teacher, student each get 403 on all 4 routes (data provider over roles).
  - `test_deleting_student_deletes_their_notes` / `test_deleting_teacher_deletes_their_notes` — owner without histories, with 2 notes → after `DELETE manager.students.destroy` count of `action_notes` for that owner = 0, other owners' notes untouched.
- [ ] **Step 2: Run** `--filter=ActionNoteCrudTest` → FAIL.
- [ ] **Step 3: Implement** controller, routes; in both `destroy()` add `$x->actionNotes()->delete();` next to `schedules()->delete()`.
- [ ] **Step 4: Run** filter → PASS; full suite → green.
- [ ] **Step 5: Commit** `feat: manager CRUD routes for action notes`

---

### Task 3: Actions section on the 4 profile pages

**Files:**
- Create: `resources/views/partials/action-status-badge.blade.php` (`@props`-free include: expects `$status` ActionStatus)
- Create: `resources/views/partials/action-notes.blade.php`
- Modify: `app/Http/Controllers/Manager/StudentController.php::show`, `Manager/TeacherController.php::show`, `ViceManager/StudentController.php::show`, `ViceManager/TeacherController.php::show` — eager-load `actionNotes`
- Modify: `resources/views/manager/students/show.blade.php` (after Weekly Learning Schedule card, before Learning History), `resources/views/vice-manager/students/show.blade.php` (same spot), `resources/views/manager/teachers/show.blade.php` and `resources/views/vice-manager/teachers/show.blade.php` (after Weekly Teaching Schedule, before Teaching History)
- Test: `tests/Feature/ActionNotes/ProfileActionsSectionTest.php`

**Interfaces:**
- Consumes: Task 1 relations/enum; Task 2 route names.
- Partial include signature: `@include('partials.action-notes', ['notes' => $student->actionNotes, 'storeUrl' => route('manager.students.action-notes.store', $student)])`; read-only when `storeUrl` is `null` (vice-manager passes `null`). Edit/Delete controls render only when `storeUrl` is non-null.
- Section: card with `id="actions"`, header icon `task_alt` + "Actions". Add form (date default `now()->toDateString()`, textarea, status select default `pending`, "Add" button). Table Date | Content | Status | (manager) Edit/Delete. Content rendered `{!! nl2br(e($note->content)) !!}`. Inline edit via Alpine `x-data="{ editing: false }"` per row. Delete: hidden form + `$store.confirmModal.show('Delete this action?', formId)`. Errors from bag `actionNote` shown under the form. Empty: "No actions yet."

- [ ] **Step 1: Failing tests:**
  - `test_manager_student_profile_lists_notes_newest_first` — notes dated 01/12 and 10/12 → `assertSeeInOrder(['10/12/2026','01/12/2026'])`, sees "Actions", sees `manager.students.action-notes.store` URL.
  - `test_manager_teacher_profile_shows_actions_section` — sees note content + store URL.
  - `test_vice_manager_profiles_show_notes_read_only` — student & teacher VM show: sees content and "Not handled"; `assertDontSee` the store URL and `assertDontSee(route('manager.action-notes.destroy', $note))`.
  - `test_note_content_is_escaped_and_keeps_line_breaks` — content `"<b>x</b>\nline2"` → `assertSee('&lt;b&gt;x&lt;/b&gt;<br />', false)`; `assertDontSee('<b>x</b>', false)`.
  - `test_empty_state` — no notes → sees "No actions yet."
- [ ] **Step 2: Run** `--filter=ProfileActionsSectionTest` → FAIL.
- [ ] **Step 3: Implement** partials, controller eager-loads, includes.
- [ ] **Step 4: Run** filter → PASS; full suite → green.
- [ ] **Step 5: Manual check** in browser (manager + vice-manager login): add, inline-edit, delete with confirm, validation error display, mobile width. Note: this writes to the production DB only **after** Task 6 migrate — so do this check after Task 6, on a test note you delete afterwards.
- [ ] **Step 6: Commit** `feat: show action notes on student and teacher profiles`

---

### Task 4: Student Paid field, Studied card, Account removal

**Files:**
- Modify: `app/Http/Controllers/Manager/StudentController.php` (`store`, `update`)
- Modify: `resources/views/manager/students/create.blade.php`, `edit.blade.php` (remove `username` block; add Paid input after Course)
- Modify: `resources/views/manager/students/show.blade.php`, `resources/views/vice-manager/students/show.blade.php` (cards: Student ID | Age | Course | Studied | Paid; grid `md:grid-cols-5`)
- Test: `tests/Feature/Manager/StudentFormTest.php`, `tests/Feature/ActionNotes/StudentProfileCardsTest.php`

**Interfaces:**
- Validation for both: drop `username`; add `paid_lessons` `nullable|integer|min:0|max:65535`; `student_id` additionally `Rule::unique('users','username')` (on update `->ignore($student->user_id)`).
- `store`: `User::create([... 'username' => $data['student_id'] ...])`.
- `update`: `if ($data['student_id'] !== $student->student_id) $userUpdate['username'] = $data['student_id'];` — otherwise never touch username.
- Paid input: `<input type="number" name="paid_lessons" min="0" step="1">`, label "Paid", value `old('paid_lessons', $student->paid_lessons)`.
- Studied card label "Studied", value bare count (manager: `$totalHistories`; VM: `$student->teachingHistories->count()`). Paid card: `$student->paid_lessons ?? 0`.

- [ ] **Step 1: Failing tests** (`StudentFormTest`):
  - `test_store_sets_username_to_student_id` — post without `username` → user `username === 'STU9001'`; `paid_lessons` saved.
  - `test_student_can_log_in_with_student_id` — after store, POST `route('login')` with `username: 'STU9001'` + password → authenticated.
  - `test_update_keeps_username_when_student_id_unchanged` — student with username `'legacy_name'`, update other fields → username still `'legacy_name'`.
  - `test_update_syncs_username_when_student_id_changes` → username equals new student_id.
  - `test_student_id_cannot_collide_with_other_username` — teacher with username `'TEA500'`; store with `student_id 'TEA500'` → session error on `student_id`, no new user.
  - `test_paid_lessons_validation` — `-1`, `'abc'`, `1.5` rejected; `''` saves null; `20` saves 20.
  - `test_forms_have_no_account_field_and_have_paid_field` — GET create/edit → `assertDontSee('name="username"', false)`, `assertSee('name="paid_lessons"', false)`.
  (`StudentProfileCardsTest`):
  - `test_manager_profile_shows_studied_and_paid` — 3 histories, paid 20 → sees "Studied", "Paid", "20"; `assertDontSee('Total Lessons')`, `assertDontSee('3 lessons')`.
  - `test_vice_manager_profile_shows_studied_and_paid` — same on VM show.
  - `test_paid_null_shows_zero`.
- [ ] **Step 2: Run** `--filter='StudentFormTest|StudentProfileCardsTest'` → FAIL.
- [ ] **Step 3: Implement.** Check the login form field name in `resources/views/auth/login.blade.php` / `AuthenticatedSessionController` before writing the login test.
- [ ] **Step 4: Run** filter → PASS; full suite → green.
- [ ] **Step 5: Commit** `feat: add Paid lessons, rename Total Lessons to Studied, drop Account field from student form`

---

### Task 5: List pages — Course column, Newest Action column, status filter

**Files:**
- Create: `resources/views/partials/newest-action-cell.blade.php` (expects `$note` nullable `ActionNote`: date line `d/m/Y` + status badge; null → `—`)
- Create: `resources/views/partials/action-status-filter.blade.php` (`<select name="status">`: All, 4 statuses, "No actions" = `none`; selected from `request('status')`)
- Modify controllers `index()`: `Manager/StudentController`, `ViceManager/StudentController` (`with(['user','latestActionNote'])->withCount('teachingHistories')->whereNewestActionStatus($request->input('status'))`), `Manager/TeacherController`, `ViceManager/TeacherController` (`with(['user','latestActionNote'])->whereNewestActionStatus(...)`)
- Modify views: `resources/views/{manager,vice-manager}/students/index.blade.php`, `resources/views/{manager,vice-manager}/teachers/index.blade.php` — header ACCOUNT → "Newest Action", cell → partial; students Course cell → `{{ $student->paid_lessons ?? 0 }}/{{ $student->teaching_histories_count }}/{{ $student->course }}`; filter select inside search form before Search button; the clear (×) link shows when `search` **or** `status` is set and resets both; empty-state text when filters active: "No students match the current filters." / teachers equivalent.
- Test: `tests/Feature/ActionNotes/ListNewestActionTest.php`

**Interfaces:**
- Consumes: Task 1 `latestActionNote`, `whereNewestActionStatus`, `ActionStatus`; Task 3 `partials.action-status-badge`.

- [ ] **Step 1: Failing tests** (run each for manager and vice-manager routes via data provider where noted):
  - `test_student_list_course_column_format` — paid 20, 2 histories, course `'120 lessons (50 mins)'` → sees `20/2/120 lessons (50 mins)`; paid null → sees `0/0/60 lessons`. (both roles)
  - `test_student_list_shows_newest_action_not_username` — student whose username differs from student_id (`'legacy_x'`) → `assertDontSee('legacy_x')`; newest note 10/12/2026 pending → sees `10/12/2026` and `Not handled`; older `Done` note not shown in its row. (both roles)
  - `test_list_shows_dash_without_notes`.
  - `test_student_list_filters_by_newest_status` — A newest pending (older done), B done → `?status=done` sees B name, not A; `?status=none` sees only owner without notes. (both roles)
  - `test_teacher_list_newest_action_and_filter` — same essentials on teachers index, both roles; `assertDontSee` teacher username.
  - `test_filter_and_search_combine_and_persist_in_pagination` — 11 students with `pending` notes, `?status=pending&search=` → pagination link contains `status=pending`.
  - `test_list_query_count_is_constant` — `DB::enableQueryLog()`; render manager students index with 3 then 10 students each with notes → query counts equal.
- [ ] **Step 2: Run** `--filter=ListNewestActionTest` → FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** filter → PASS; full suite → green.
- [ ] **Step 5: Commit** `feat: show newest action and paid/studied/course on student and teacher lists`

---

### Task 6: Release on the production database (requires user confirmation)

**Files:** none (operations only)

- [ ] **Step 1:** Full suite green; `git status` clean.
- [ ] **Step 2: Backup** — `docker exec bea-english-admin-mysql-1 mysqldump -ubea_user -psecret --single-transaction bea_english > ~/bea_english_backup_2026-12-20_pre_action_notes.sql`; verify file size > 0 and it contains `CREATE TABLE \`students\``.
- [ ] **Step 3: Pre-check** — `select count(*) from students s join users u on u.id=s.user_id where u.username <> s.student_id;` → expected `0` (informational; design is safe either way).
- [ ] **Step 4: Preview** — `docker exec bea-english-admin-php-1 php artisan migrate --pretend` → expected only: `alter table students add paid_lessons …` and `create table action_notes …` (+ index/FK). Anything else → STOP.
- [ ] **Step 5: ASK THE USER** to confirm, showing the pretend output. Do not proceed without an explicit yes.
- [ ] **Step 6:** `docker exec bea-english-admin-php-1 php artisan migrate` (no `--force` needed locally unless APP_ENV=production; if it prompts, stop and ask).
- [ ] **Step 7: Verify** — `select count(*) from students` = 22, `select count(*) from users` = 38 (same as before), `describe action_notes`.
- [ ] **Step 8:** Build assets if needed (`npm run build`) only if new Tailwind classes don't render — ask the user first if a build is part of their deploy routine.
- [ ] **Step 9:** Do Task 3 Step 5 manual browser check; delete the test note afterwards.
