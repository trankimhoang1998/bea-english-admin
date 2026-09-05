# P2T (Teacher Payment Tracking) + Dashboard/Menu Feedback — Design

**Goal:** Give Manager (and read-only, Vice Manager) a way to track and control the amount owed to each teacher per completed lesson — labeled only as **"P2T"** everywhere in the UI, with no wording that reveals it is money/payment — so Manager can pay teachers per period, evaluate teacher cost-effectiveness, and track cost per student. Teacher and Student accounts must never see or reach this data. Also folds in two small, unrelated feedback items from the same review round: mirroring the "pending consultation" badge onto the Dashboard menu item, and swapping the Dashboard's "Materials" stat card for a P2T total.

**Architecture:** Two new nullable columns on existing tables (`schedules.default_p2t_amount`, `teaching_histories.p2t_amount` + `teaching_histories.p2t_paid_at`) — no new tables, no new relationships, no package added. The app has no permission package (`role` string column + `RoleMiddleware` + `User::isManager()/isViceManager()/isTeacher()/isStudent()` helpers) and already keeps fully separate controllers/views per role (`app/Http/Controllers/{Manager,ViceManager,Teacher,Student}/...`, `resources/views/{manager,vice-manager,teacher,student}/...`). P2T is therefore added ONLY inside the `Manager/*` and `ViceManager/*` controllers and `resources/views/{manager,vice-manager}/*` views — the `Teacher/*` and `Student/*` code paths are never touched, which is what makes those two roles structurally unable to see P2T (not a UI-level hide, an absence of code).

**Unit:** `p2t_amount` is stored as an integer in **thousands of VNĐ** (e.g., `150` = 150,000đ). Display is always the bare number (optionally with a "P2T" label/icon) — never formatted as currency, never with a "đ"/"₫" suffix, per the requirement to not visually reveal it's money.

## Global Constraints

- No new tables; no changes to `Teacher`, `Student`, `User` models or to any `Teacher/*` / `Student/*` controller, route, or view.
- No new permission package — reuse `User::isManager()` / `isViceManager()` and route-level `role:manager` / `role:vice-manager` groups already in `routes/web.php`.
- Manager: full control (view, edit amount, edit paid/unpaid state). Vice Manager: view-only (value + totals visible, no edit controls rendered, no update route reachable — mirrors the existing pattern where `ViceManager/*` controllers already lack `store`/`update`/`destroy`).
- All labels in the UI say "P2T" only — no "tiền", "thanh toán", "lương", "trả", etc. anywhere near it (icons, tooltips, column headers, aria-labels included).
- `teaching_histories` has no `schedule_id` and no FK/Eloquent relationship to `schedules` today (confirmed by reading `TeachingHistory::store()` in `Teacher/TeachingHistoryController.php` — it validates `student_id` against `schedules` via `Rule::exists('schedules','student_id')->where('teacher_id', ...)` but never stores which schedule matched). The P2T default-inheritance logic must do its own lookup by `(teacher_id, student_id)` — it does not get to rely on an existing link.
- Existing rows: after migration, `p2t_amount` and `p2t_paid_at` are `null` for all historical `teaching_histories` rows, and `default_p2t_amount` is `null` for all existing `schedules` rows. Null `p2t_amount` renders as an empty/dash cell, not `0` (0 is a legitimate future value meaning "no payment for this session").

---

## Components

### 1. Migrations (new)

**`database/migrations/2026_09_xx_add_default_p2t_amount_to_schedules_table.php`**
- `$table->unsignedSmallInteger('default_p2t_amount')->nullable()->after('end_time');`

**`database/migrations/2026_09_xx_add_p2t_to_teaching_histories_table.php`**
- `$table->unsignedSmallInteger('p2t_amount')->nullable()->after('homework_link');`
- `$table->timestamp('p2t_paid_at')->nullable()->after('p2t_amount');`
- (Pattern matches the existing `2026_07_06_000001_add_homework_link_to_teaching_histories_table.php` additive-column style.)

`unsignedSmallInteger` (max 65535) comfortably covers a 3-digit-thousands value (e.g. up to 999 = 999,000đ) with headroom.

### 2. Models

**`app/Models/Schedule.php`** — add `default_p2t_amount` to `$fillable`.

**`app/Models/TeachingHistory.php`** — add `p2t_amount`, `p2t_paid_at` to `$fillable`; add `p2t_paid_at` to `$casts` as `datetime`. Add a small accessor `isP2tPaid(): bool` (`p2t_paid_at !== null`) used by both Manager and ViceManager views to avoid duplicating the null-check.

### 3. Schedule create/edit (Manager only — Vice Manager cannot create/edit schedules today, unchanged)

**`app/Http/Controllers/Manager/ScheduleController.php`** (`store`, `update`) — add `default_p2t_amount` to validation (`nullable|integer|min:0|max:999`) and to the create/update payload.

**`resources/views/manager/schedules/create.blade.php`, `edit.blade.php`** — add a "P2T" number input next to/after the Student field, narrow width (per the mockup — 3-digit field, no need for a wide input).

**`resources/views/manager/schedules/index.blade.php`** — add a "P2T" column immediately right of the Student column, showing `default_p2t_amount` (or blank if null).

*Vice Manager schedules views (`resources/views/vice-manager/schedules/index.blade.php`) are read-only already; add the same P2T column there for visibility, no input anywhere (Vice Manager has no create/edit schedule view to touch).*

### 4. Default-value inheritance (Teacher's own create flow, touched minimally)

**`app/Http/Controllers/Teacher/TeachingHistoryController.php::store()`** — after validation passes and before `TeachingHistory::create([...])` (around line 131), add one lookup:
```php
$defaultP2t = Schedule::where('teacher_id', $teacher->id)
    ->where('student_id', $request->student_id)
    ->value('default_p2t_amount');
```
and include `'p2t_amount' => $defaultP2t` in the insert payload. This is the ONLY change inside `Teacher/*` — it is a silent server-side fill, never exposed in the teacher-facing form, response, or view. If multiple schedules exist for the same teacher/student pair (different days), the first match's value is used; this is an accepted edge case (values are expected to be identical for the same pair in practice) and not worth extra UI complexity.

### 5. Teaching History list/detail — column, colors, toggle, edit (Manager: full; Vice Manager: read-only)

Applies identically, with the Manager/Vice-Manager permission split noted per file, to:
- `resources/views/manager/histories/index.blade.php` / `app/Http/Controllers/Manager/TeachingHistoryManagerController.php`
- `resources/views/manager/teachers/show.blade.php` / `app/Http/Controllers/Manager/TeacherController.php::show`
- `resources/views/manager/students/show.blade.php` / `app/Http/Controllers/Manager/StudentController.php::show`
- `resources/views/vice-manager/histories/index.blade.php` / `app/Http/Controllers/ViceManager/TeachingHistoryController.php`
- `resources/views/vice-manager/teachers/show.blade.php` / `app/Http/Controllers/ViceManager/TeacherController.php`
- `resources/views/vice-manager/students/show.blade.php` / `app/Http/Controllers/ViceManager/StudentController.php`

Changes per table:
- Add a **P2T** column at the position shown in the mockups (left of "Detail" in the list view; right of "Note/Homework" in the teacher/student profile view).
- Truncate the existing Note/Homework cell to its first 3–4 characters + "…" (full text still available via the existing "View" action — no change to that page).
- Render P2T as a colored badge: **orange** when `p2t_paid_at` is null (unpaid), **gray** when set (paid). Blank/dash when `p2t_amount` itself is null (no value entered).
- **Manager only:** clicking the badge toggles `p2t_paid_at` (null ⇄ now()) via a small AJAX PATCH to a new route (e.g. `PATCH manager/histories/{history}/toggle-p2t-paid`). Show a brief inline confirmation (toast with an "Undo" action, ~5s) rather than a blocking `confirm()` dialog, so an accidental click is cheaply reversible without a second click round-trip — clicking "Undo" (or clicking the badge again) flips it back.
- **Manager only:** the existing per-row "Edit" flow (`manager/histories/edit.blade.php` + `TeachingHistoryManagerController::update`) gains a `p2t_amount` number input (nullable, 0–999) so a specific session's value can be corrected independently of the schedule default (covers the "partial lesson, partial payment" case).
- **Vice Manager:** badge renders with the same coloring but is not clickable (no `<button>`/no toggle route reachable — `ViceManager/TeachingHistoryController` has no `update` for this field), and the Vice Manager edit view (if any exists for this controller) does not expose a P2T input. Since `ViceManager/*` controllers already lack write actions for this resource, this is enforced by the controller having no route for it, not by a UI-only disable.

### 6. Filtered-total ("Tổng P2T") box

Applies to the same three filter panels (Manager write context + Vice Manager read-only context, both showing the same total, computed identically):
- `manager/histories/index.blade.php` + `Manager/TeachingHistoryManagerController::index`
- `manager/teachers/show.blade.php` + `Manager/TeacherController::show`
- `manager/students/show.blade.php` + `Manager/StudentController::show`
- and the three ViceManager equivalents.

In each controller's filter query, alongside the existing paginated/`->get()` result, run one additional aggregate against the **same** `where` conditions (teacher/student/date range/duration — whatever that page already filters by) but without pagination:
```php
$p2tTotal = (clone $query)->sum('p2t_amount');
```
Pass `$p2tTotal` to the view. In the filter form, add a non-editable display box labeled "P2T" showing this number, positioned immediately before the "Apply"/"Filter" button as shown in the mockups. It updates whenever the filter is (re-)applied, exactly like the rest of the filtered table — no separate AJAX needed since these forms already do a full page reload on filter submit.

### 7. Dashboard

**`resources/views/manager/dashboard.blade.php`** and **`resources/views/vice-manager/dashboard.blade.php`** (both currently compute stats inline in the blade, e.g. `$materialCount = \App\Models\LearningMaterial::count();` at line 16):
- Replace the "Materials" card (`$materialCount`, folder icon) with a "P2T" card: `$p2tTotal = \App\Models\TeachingHistory::sum('p2t_amount');` — an all-time total across every recorded session (paid + unpaid), consistent with how the other cards (Schedules, Lessons, Teachers, Students) are all-time totals, not filtered/pending counts. Same icon slot, label becomes "P2T" (no currency wording).
- This is the only stat-card change; Schedules/Lessons/Teachers/Students cards are untouched.

**`resources/views/layouts/navigation.blade.php`** (badge currently only at the "Đăng Ký Tư Vấn" link, lines ~107-115, via `\App\Models\Registration::where('status','pending')->count()`):
- Hoist that count into a single `@php $pendingRegistrations = ... @endphp` computed once per render of the sidebar (avoids running the query twice), and render the same badge markup at both the "Dashboard" link and the "Đăng Ký Tư Vấn" link. Menu order/structure is unchanged — this only adds a second badge showing the same number.
- Scope: apply this to whichever role blocks in `navigation.blade.php` currently have the "Đăng Ký Tư Vấn" item (per the earlier codebase survey, this is a Manager-only menu item) — no badge is added anywhere else.

## Data Flow

1. Manager creates/edits a Schedule with an optional P2T default (`schedules.default_p2t_amount`).
2. Teacher logs a completed lesson via their existing `teacher/histories` create form (unchanged form — no P2T field visible to Teacher). Server-side, `TeachingHistoryController::store()` looks up a matching Schedule by `(teacher_id, student_id)` and silently copies its `default_p2t_amount` into the new row's `p2t_amount`; `p2t_paid_at` stays null (unpaid/orange).
3. Manager reviews Teaching History (list, or via a Teacher's/Student's profile page), sees the orange P2T badge per session, optionally corrects the amount via Edit (e.g., partial lesson), and clicks the badge once the teacher has actually been paid, flipping it to gray. Vice Manager sees the same badges/colors read-only.
4. Manager/Vice Manager filter by date range + teacher (or student) to see the P2T total owed/paid for that batch, displayed in the "Tổng P2T" box next to the filter's Apply button, for use when paying a teacher for a period.
5. Dashboard shows the all-time P2T total as a quick top-level indicator, next to Schedules/Lessons/Teachers/Students.
6. Teacher and Student accounts never execute any of the above code paths — their controllers/views are untouched, so P2T data is structurally unreachable from those roles, not merely hidden.

## Error Handling

- Toggle-paid route: guarded by the existing `role:manager` middleware group (Vice Manager has no route to it at all, so no authorization check needs to distinguish them at the controller level beyond the route not existing in their group).
- P2T amount input (schedule default and per-session edit): validated `nullable|integer|min:0|max:999` server-side in both the Schedule and TeachingHistory update paths; out-of-range values return the existing standard Laravel validation-error redirect the app already uses elsewhere (no new error-handling pattern introduced).
- If a Teacher logs a session for a `(teacher_id, student_id)` pair with no matching Schedule (e.g., ad-hoc/trial student not on a recurring schedule), `p2t_amount` is simply left null — Manager fills it in later via Edit. This is expected, not an error.

## Testing

- Manual verification only (matches this project's existing convention — no automated test suite covers the admin flows touched here).
- Run `php artisan migrate` locally, confirm both new migrations apply cleanly and existing `teaching_histories`/`schedules` rows show null P2T fields (not 0).
- As Manager: create a Schedule with a P2T default, have a Teacher log a session for that pair, confirm the session's P2T pre-fills with the schedule's default and displays orange; edit the session to a different value; click the badge to mark paid (turns gray) and click again / use Undo to revert; verify the filtered-total box on Teaching History, and on a specific Teacher's and Student's profile page, matches the sum of the currently-displayed rows for a few different filter combinations (date range only, teacher+date range, student+date range).
- As Vice Manager: confirm the same P2T column/colors/totals are visible everywhere Manager sees them, but no click/edit control is present or reachable (attempt the toggle route directly and confirm it 403s/404s via the route not existing in the vice-manager group).
- As Teacher and as Student: browse every existing page (dashboard, schedules, teaching history, teacher/student profile equivalents available to those roles) and confirm no P2T value, column, badge, or total appears anywhere, and that server responses (view-source / network tab) contain no leaked `p2t_amount`/`p2t_paid_at` data.
- Confirm the Dashboard P2T card (Manager and Vice Manager) shows the correct all-time sum, and the "Đăng Ký Tư Vấn" badge count now also appears next to "Dashboard" in the sidebar with the same number, without changing menu order.
