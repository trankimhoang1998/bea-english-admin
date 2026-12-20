# Action Notes (Students & Teachers) + Paid lessons — Design

**Source:** client sheet `+Functions 19.12.26` (SiteMap - Vr1.xlsx), 4 screenshots: Students list, Student profile, Student info card, Edit Student form.

## Intent

The Manager needs a private-ish activity log per student and per teacher — "what did I do / need to do about this person" (checked learning quality, reminded about tuition, homework follow-up, anything). Each entry has a date, free-text content and a handling status. The list pages should surface the *newest* entry so the Manager can scan who needs attention and filter by status. For students, the Manager also wants to see at a glance how many lessons are **paid** vs **studied** vs the **course total**.

## Goals

1. **Students list** (Manager + Vice-Manager):
   - COURSE column shows `{paid}/{studied}/{course}` — e.g. `20/22/120 lessons (50 mins)`.
   - ACCOUNT column replaced by **NEWEST ACTION**: line 1 = date of newest note (`d/m/Y`), line 2 = status badge. No note → `—`.
   - New status filter next to the search box: `All` / 4 statuses / `No actions`. Filters on the status of the **newest** note only. Combines with the existing name/ID search, preserved through pagination.
2. **Student profile** (Manager + Vice-Manager):
   - "Total Lessons" card renamed **Studied**, value = bare number (no "lessons"), same source as today (count of teaching histories).
   - New **Paid** card, bare number (`0` when empty).
   - **Course** card unchanged.
   - New **Actions** section directly below "Weekly Learning Schedule": table Date | Content | Status, newest first.
3. **Student create/edit form** (Manager): remove "Account" input; add **Paid** input directly below "Course" (integer ≥ 0, optional).
4. **Teachers list** (Manager + Vice-Manager): ACCOUNT column replaced by **NEWEST ACTION** (same rendering) + same status filter.
5. **Teacher profile** (Manager + Vice-Manager): same **Actions** section below "Weekly Teaching Schedule" (above "Teaching History").
6. **Manager** can add, edit, delete notes on both profiles. **Vice-Manager** sees everything read-only (no form, no edit/delete controls, no reachable write route).

## Non-goals

- No Paid UI for Student or Teacher accounts. *(Update 2026-12-20: the user re-read the client note "NEWEST ACTION cho phép HS/GV nhìn thấy bình thường" and chose to show the **full Actions list, read-only**, on each student's and teacher's own dashboard — see "Own dashboards" below.)*
- ~~Teacher create/edit form is unchanged.~~ *(Update 2026-12-20: user asked to mirror the student rule — the teacher Account input is removed too; `username = teacher_id` on create, synced on update only when `teacher_id` changes, `teacher_id` unique against `users.username`. Data check: 10/10 teachers already had username = teacher_id, 0 collisions.)*
- No parsing of the free-text `course` string (it stays free text: "120 lessons (50 mins)", "Trial lessons", …).
- No notifications/reminders, no attachments, no note history/audit beyond `created_by`.
- No change to Paid from teaching histories or P2T — Paid is purely manual.

## Anti-goals (would be a failure even if it "works")

- Students unable to log in after the change (username sync done wrong).
- "Newest action" disagreeing between list column, filter, and profile (must be one definition everywhere).
- Vice-Manager able to write notes by crafting a request.
- N+1 queries on list pages (10 rows → must stay a constant number of queries).

## Decisions made with the user

| Topic | Decision |
|---|---|
| Storage | **One shared polymorphic table** for student & teacher notes (Approach A). |
| Username when "Account" field is removed | Create: `username = student_id`. Update: username is changed **only when `student_id` itself changes** (then `username = new student_id`); otherwise it is left untouched. Current data: 22/22 students already have `username == student_id`, so no existing login changes. |
| COURSE column format | `{paid}/{studied}/` + **raw `course` string**, no parsing. Paid empty → `0`. |
| Vice-Manager | **Read-only**: sees new Course column, Newest Action, status filter, Paid card, Actions list. |
| Student/Teacher accounts | *(Updated)* Each sees the full Actions list about themselves, read-only, on their own dashboard (after the weekly schedule, before Class Links). |
| "Newest" definition | Largest `action_date`; tie → largest `id` (created later). |
| No-note rows | Show `—`; filter has an extra option `No actions`. |
| Teacher list filter | Yes, same as students. |
| Paid input | Integer ≥ 0, nullable. Empty displays as `0`. |

## Approaches considered

- **A — one polymorphic `action_notes` table** (`notable_type`, `notable_id`). One model, one controller, one Blade partial reused on 4 profile pages. Slightly more involved "newest status" query. **Chosen.**
- **B — two tables `student_actions` / `teacher_actions`.** Simpler per-side code but everything duplicated twice; every future change done in two places. Rejected.
- **C — JSON column on students/teachers.** Can't filter correctly by newest status in SQL, can't edit single rows cleanly. Rejected up front.

## Design

### Data

**Migration 1 — `add_paid_lessons_to_students_table`**
- `students.paid_lessons` — `unsignedSmallInteger`, nullable, after `course`.

**Migration 2 — `create_action_notes_table`**
| column | type |
|---|---|
| `id` | bigint PK |
| `notable_type` / `notable_id` | `morphs('notable')` (indexed) |
| `action_date` | `date`, required |
| `content` | `text`, required |
| `status` | `string(20)`, required — one of `done`, `in_progress`, `pending`, `not_needed` |
| `created_by` | FK `users.id`, nullable, `nullOnDelete` |
| timestamps | |

Composite index `(notable_type, notable_id, action_date, id)` to support the newest-per-owner lookup.

Use Laravel's morph map (`Relation::enforceMorphMap(['student' => Student::class, 'teacher' => Teacher::class])` in `AppServiceProvider`) so `notable_type` stores `student`/`teacher` rather than class names. *(Builder: check `enforceMorphMap` doesn't break any existing morph usage — there is none today as far as we know; if anything breaks, fall back to `morphMap` without enforcing.)*

No data backfill: existing students get `paid_lessons = null`, nobody has notes.

### Statuses

Defined once (PHP enum `App\Enums\ActionStatus` or constants on the model — builder's call), each with label + badge color:

| value | label (UI) | client wording | badge |
|---|---|---|---|
| `done` | Done | đã xử lý | green |
| `in_progress` | In progress | đang xử lý | amber |
| `pending` | Not handled | chưa xử lý | red |
| `not_needed` | Not needed | ko cần xử lý | gray |

UI labels are English because the whole admin UI is English. *(My call — easy to switch to Vietnamese labels later since they live in one place.)*

### Models

- `ActionNote`: fillable `action_date, content, status, created_by`; casts `action_date => date`; `notable(): MorphTo`; `creator(): BelongsTo(User, 'created_by')`.
- `Student` / `Teacher`:
  - `actionNotes(): MorphMany` ordered newest first (`action_date desc, id desc`).
  - `latestActionNote(): MorphOne` via `->ofMany(['action_date' => 'max', 'id' => 'max'])` — the single source of truth for "newest".
  - A local scope `scopeWhereNewestActionStatus($q, string $status)`: `none` → `whereDoesntHave('actionNotes')`; otherwise `whereHas('latestActionNote', fn($q) => $q->where('status', $status))`. *(Builder: verify `whereHas` on an `ofMany` relation produces the correct "newest only" SQL on MySQL; write a test where an older note has the filtered status and the newer one doesn't — the row must NOT match.)* Shared via a trait `HasActionNotes` used by both models.
- `Student`: add `paid_lessons` to fillable, cast `integer`.

### Routes & controller (Manager only)

`App\Http\Controllers\Manager\ActionNoteController`:

| route | name |
|---|---|
| `POST manager/students/{student}/action-notes` | `manager.students.action-notes.store` |
| `POST manager/teachers/{teacher}/action-notes` | `manager.teachers.action-notes.store` |
| `PUT manager/action-notes/{actionNote}` | `manager.action-notes.update` |
| `DELETE manager/action-notes/{actionNote}` | `manager.action-notes.destroy` |

All inside the existing `role:manager` group. Validation: `action_date` required date; `content` required string max 2000; `status` required in the 4 values. `created_by = auth()->id()` on store. After each action redirect back to the owner's profile (`manager.students.show` / `manager.teachers.show`) with `#actions` fragment and a success flash. Validation errors go into a named error bag (e.g. `actionNote`) so the add form and the inline-edit rows can tell whose error it is (the history filter on the page is a plain GET form, no collision there).

No Vice-Manager routes are added → writes are structurally unreachable for that role.

### Students list (Manager + Vice-Manager controllers & views)

- Query: `Student::with(['user', 'latestActionNote'])->withCount('teachingHistories')`, existing search, plus `->whereNewestActionStatus($request->status)` when `status` is filled and is one of the 4 values or `none` (ignore anything else).
- Filter UI: a `<select name="status">` inside the existing search form, before the Search button. Clear (×) link resets both search and status.
- Columns: Name | Student ID | Age | **Course** (`{paid_lessons ?? 0}/{teaching_histories_count}/{course}`) | **Newest Action** | Actions.
- Empty-state message adapts when a status filter is active.

### Teachers list (Manager + Vice-Manager)

Same pattern: eager-load `latestActionNote`, status filter in the search form, ACCOUNT column → NEWEST ACTION. Other columns (Experience, Show P2T, …) unchanged.

### Profile pages

- **Student (Manager)**: info cards → Student ID | Age | Course | Studied | Paid (grid adjusts, e.g. `md:grid-cols-5`, or wrap — builder's call, must not overflow on mobile). Controller loads `actionNotes` (with nothing else needed).
- **Student (Vice-Manager)**: same cards; the "Studied" value keeps its current source (`teachingHistories->count()` already loaded there).
- **Teacher (Manager & Vice-Manager)**: info cards unchanged; add Actions section.
- **Actions section** — one Blade partial (e.g. `resources/views/partials/action-notes.blade.php`) with params: notes, owner store route (null = read-only), `canEdit` bool.
  - Header "Actions" with an icon, consistent with the other section cards; `id="actions"`.
  - Manager: an add row/form at the top — date (default today), content (textarea), status (select, default `pending`), Add button.
  - Table: Date (`d/m/Y`) | Content (preserve line breaks, escaped) | Status badge | (Manager only) Edit / Delete.
  - Edit: inline row edit via Alpine (row toggles to inputs + Save/Cancel), PUT to update route. Delete uses the existing `$store.confirmModal`.
  - Empty state: "No actions yet."
  - All notes shown (no pagination) newest first — volume per person is expected to be small. *(My call.)*

### Own dashboards (Student / Teacher) — added 2026-12-20

`Student\LearningHistoryController::dashboard` and `Teacher\TeachingHistoryController::dashboard` eager-load `actionNotes`; both dashboards include `partials.action-notes` with `storeUrl => null` (read-only, same rendering as the Vice-Manager view) right after the weekly schedule card. Only the logged-in user's own notes are shown. No write routes are added for these roles.

### Student create/edit (Manager)

- Remove the `username` ("Account") input from both forms.
- `store`: drop `username` from validation; create the user with `username = student_id`.
- `update`: drop `username` from validation; **only if `student_id` changed**, set `users.username = new student_id`. If unchanged, do not touch `username`.
- Validation: `student_id` must also be unique in `users.username` (ignoring the student's own user on update) — otherwise a Student ID equal to some teacher's/manager's username would hit the DB unique index.
- Add `paid_lessons` input below Course: `type="number" min="0" step="1"`, label "Paid"; validation `nullable|integer|min:0|max:65535`.

### Deleting a student/teacher

Existing `destroy` (Manager, both Student and Teacher) soft-deletes the owner, then hard-deletes the `User`; `students.user_id` / `teachers.user_id` are `cascadeOnDelete()`, so the owner row is actually removed from the DB. Polymorphic notes have no FK, so `destroy()` must explicitly delete the owner's `actionNotes()` before removing the user (inside the same flow as the existing `schedules()->delete()`). `destroy` is already refused when the person has teaching histories, so this path only affects people with no lessons. *(My call.)*

## Data safety (the local MySQL database IS production)

- Migrations are **additive only**: one new nullable column (`students.paid_lessons`), one new table (`action_notes`). No existing column, row, or value is modified or removed. Existing students show Paid = `0` (null) until the Manager fills it.
- No data backfill, no seeders, no change to `teaching_histories`, `schedules`, P2T, class links, or users.
- Feature tests run on **SQLite in-memory** (`phpunit.xml`: `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`; no cached config in `bootstrap/cache`), so `RefreshDatabase` never touches MySQL. The builder must verify this still holds before the first test run and must **never run `config:cache` before tests**.
- **Forbidden against MySQL:** `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback`, `db:seed`, `db:wipe`, any manual `DELETE/UPDATE` on existing tables.
- Before `php artisan migrate`: take a `mysqldump` backup into a dated file, and get explicit confirmation from the user. Run `php artisan migrate --pretend` first and show the SQL.
- Rollback note: the `down()` of the Paid migration drops the column (would lose entered Paid values); the `down()` of `action_notes` drops all notes. Only use with backup.

## Testing

Feature tests (pattern: existing `tests/Feature/Manager/*`, `RefreshDatabase`, `User::factory()->manager()`, vice-manager via `state(['role' => 'vice-manager'])`). New `ActionNoteFactory`.

- Manager can store/update/delete a note for a student and for a teacher; validation rejects bad status/missing date/content.
- Vice-Manager, teacher, student get 403 on all write routes.
- Newest definition: newer `action_date` wins; same date → higher id wins; list column and filter agree.
- Filter: older note with status X + newer note with status Y → row matches Y only, not X. `none` returns only owners without notes. Invalid status value is ignored.
- Students list renders `paid/studied/course` (with paid null → `0`).
- Student store: username equals student_id. Update: unchanged student_id leaves a *different* pre-existing username untouched; changing student_id sets username to the new value; student can log in with the student_id; student_id colliding with another user's username is rejected; Paid saved/cleared; negative/non-integer Paid rejected.
- Vice-Manager profile pages show notes but no add/edit/delete controls.
- Existing tests remain green. There are currently **no** student store/update tests — all student-form tests are new.

## Left to the builder

- Exact Tailwind classes/layout, consistent with existing cards and badges.
- Enum vs constants for statuses.
- Exact Alpine structure for inline edit.
- Migration timestamps/file names.
