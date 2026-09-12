# Schedule Pause Window & Temporary Substitute Schedules — Design

**Goal:** Let a Manager temporarily take a recurring Schedule out of service for an arbitrary date range (a student traveling 10 days, a month-long break) and, independently, create a bounded-lifetime **Temporary** substitute Schedule (a stand-in teacher covering a slot for a known period) — both resolve themselves automatically (the paused Schedule reactivates, the Temporary Schedule is deleted) once their end date passes, so a Manager juggling 10-20 of these never has to remember to manually revert anything.

**Supersedes:** This replaces the per-week `is_active` toggle + `schedules:reset-active` weekly command shipped earlier this session (commit `88132bf`). That mechanism only supported "off for the current week, resets every Monday" and had no effect on conflict-checking (by original design). It cannot express "off from Sept 1–10" or "this substitute is only valid until the 31st," and the Manager explicitly needs the Off state to free up the slot for a substitute — so it is removed rather than kept alongside the new mechanism.

**Architecture:** Four new nullable columns on `schedules` (`is_temporary`, `expires_on`, `paused_from`, `paused_until`) replace the single `is_active` boolean. A schedule is "paused today" whenever `paused_from <= today <= paused_until`; this is computed on read (`Schedule::isPausedToday()`), never stored as a separate flag, so there is one source of truth. `checkConflict()` excludes paused-today schedules from overlap checks, which is what actually frees a slot for a substitute. A single daily command (replacing the weekly one) clears pauses whose `paused_until` has passed and deletes Temporary schedules whose `expires_on` has passed.

## Global Constraints

- **One pause window per schedule at a time** — `paused_from`/`paused_until` are two columns, not a child table. Setting a new pause overwrites any existing one. Planning multiple future pause periods in advance is out of scope (confirmed acceptable — re-pause after the first one clears).
- **Temporary always requires `expires_on`** — the create/edit form will not submit without it when "Temporary" is selected; there is no "Temporary with no end date" state (that's just Permanent).
- **Temporary schedules are active from the moment they're created — there is no future-dated "start."** If a substitute should only begin partway through a pause window (e.g. paused 1/1–31/1 but the substitute only starts 15/1), the Manager creates the Temporary schedule on the day it should start (15/1), not in advance on the 1st. This matches how the feature was described and avoids adding a second date pair (`starts_on`) purely for a case that hasn't come up.
- **Conflict-check is "as of today" only** — excluding a paused schedule from conflict checks looks at whether it is paused *right now*, not full date-range-interval overlap against other schedules' future pause/validity windows. This matches the "one pause window at a time" scoping — no interval-overlap math needed.
- **Daily job, not weekly** — `paused_until`/`expires_on` can land on any calendar day, not just Sundays, so the maintenance command must run every day at 00:00 Asia/Ho_Chi_Minh (was `weeklyOn(1, '00:00')`, becomes `dailyAt('00:00')`).
- **`teaching_histories` still has no FK to `schedules`** (confirmed: no `schedule_id` column exists). Logging a lesson against a Temporary schedule and later having that schedule auto-deleted never touches already-logged history rows — the only requirement is that the log happens while the schedule row still exists (before the daily delete), same requirement that already exists for any schedule today.
- Removed entirely: `schedules.is_active` column, `app/Console/Commands/ResetScheduleActiveStatus.php`, the `manager.schedules.toggle-active` route, and the On/Off switch UI in `manager/schedules/index.blade.php`.

## Components

### 1. Migration

**`database/migrations/2026_09_08_000002_replace_is_active_with_pause_and_temporary_fields.php`**
```php
Schema::table('schedules', function (Blueprint $table) {
    $table->dropColumn('is_active');
    $table->boolean('is_temporary')->default(false)->after('default_p2t_amount');
    $table->date('expires_on')->nullable()->after('is_temporary');
    $table->date('paused_from')->nullable()->after('expires_on');
    $table->date('paused_until')->nullable()->after('paused_from');
});
```
`down()` reverses: drop the four new columns, re-add `is_active` boolean default true.

### 2. Model — `app/Models/Schedule.php`

- `$fillable`: drop `is_active`, add `is_temporary`, `expires_on`, `paused_from`, `paused_until`.
- `$casts`: drop `is_active` boolean cast; add `is_temporary` boolean, `expires_on`/`paused_from`/`paused_until` as `date`.
- New method `isPausedToday(): bool`:
  ```php
  public function isPausedToday(): bool
  {
      if (! $this->paused_from || ! $this->paused_until) {
          return false;
      }
      $today = now()->toDateString();
      return $today >= $this->paused_from->toDateString() && $today <= $this->paused_until->toDateString();
  }
  ```
- New local scope `scopeNotPausedToday(Builder $query)` wrapping the same condition negated, for reuse in `checkConflict()`:
  ```php
  public function scopeNotPausedToday(Builder $query): Builder
  {
      $today = now()->toDateString();
      return $query->where(function ($q) use ($today) {
          $q->whereNull('paused_from')
            ->orWhereNull('paused_until')
            ->orWhere('paused_until', '<', $today)
            ->orWhere('paused_from', '>', $today);
      });
  }
  ```

### 3. `Manager\ScheduleController`

- **`store`/`update`**: add validation —
  - `is_temporary` => `['required', 'boolean']`
  - `expires_on` => `['required_if:is_temporary,1', 'nullable', 'date', 'after_or_equal:today']`
  - When `is_temporary` is false, force `expires_on` to `null` before saving (belt-and-suspenders against stray input).
- **Replace `toggleActive()` with two new actions:**
  - `pause(Request $request, Schedule $schedule): JsonResponse` — validates `paused_from`/`paused_until` (`required`, `date`, `after_or_equal:today` for `paused_from`, `after_or_equal:paused_from` for `paused_until`), updates the schedule, returns the two dates as JSON.
  - `resume(Schedule $schedule): JsonResponse` — sets `paused_from`/`paused_until` to `null` (manual early end), returns JSON.
- **`checkConflict()`**: add `->notPausedToday()` to both the teacher-side and student-side existence queries, so a schedule currently paused is excluded from the overlap check (this is what "frees the slot").

### 4. Routes (`routes/web.php`)

Replace:
```php
Route::patch('schedules/{schedule}/toggle-active', ...)->name('schedules.toggle-active');
```
with:
```php
Route::patch('schedules/{schedule}/pause', [ScheduleController::class, 'pause'])->name('schedules.pause');
Route::patch('schedules/{schedule}/resume', [ScheduleController::class, 'resume'])->name('schedules.resume');
```

### 5. Views

**`manager/schedules/create.blade.php` / `edit.blade.php`** — add a "Type" radio (Permanent / Temporary) plus a date input for "Expires on", shown only when Temporary is selected (small Alpine `x-show`, same pattern already used elsewhere in this file for the searchable dropdowns). Server still enforces the requirement regardless of client-side hiding.

**`manager/schedules/index.blade.php`** — replace the On/Off switch column with a "Status" column:
- Not paused: plain "Active" text.
- Paused today: "Paused until DD/MM/YYYY" + a "Resume now" link/button (calls `resume`).
- Not currently paused: a "Pause" button opens two inline date inputs (`paused_from`, `paused_until`) + an "Apply" button (calls `pause`). Simplest implementation: a small inline `<form>` toggled by Alpine `x-show`, consistent with the existing searchable-dropdown pattern in this same file — no modal library in use anywhere in this app.
- Also show a small "Temporary · expires DD/MM/YYYY" badge on rows where `is_temporary` is true.

**6 weekly-grid views** (`teacher/dashboard.blade.php`, `student/dashboard.blade.php`, `manager/teachers/show.blade.php`, `manager/students/show.blade.php`, `vice-manager/teachers/show.blade.php`, `vice-manager/students/show.blade.php`) — the existing dimmed-cell + "Off" badge condition changes from `! $schedule->is_active` to `$schedule->isPausedToday()`. No other markup changes.

### 6. Console command

Replace `app/Console/Commands/ResetScheduleActiveStatus.php` (`schedules:reset-active`) with **`app/Console/Commands/ProcessScheduleMaintenance.php`** (`schedules:process-maintenance`):
```php
public function handle(): int
{
    $resumed = Schedule::whereNotNull('paused_until')
        ->where('paused_until', '<', now()->toDateString())
        ->update(['paused_from' => null, 'paused_until' => null]);

    $deleted = Schedule::where('is_temporary', true)
        ->whereNotNull('expires_on')
        ->where('expires_on', '<', now()->toDateString())
        ->delete();

    $this->info("Resumed {$resumed} schedule(s), deleted {$deleted} expired temporary schedule(s).");

    return self::SUCCESS;
}
```

### 7. `bootstrap/app.php`

```php
->withSchedule(function (Schedule $schedule): void {
    $schedule->command('schedules:process-maintenance')
        ->dailyAt('00:00')
        ->timezone('Asia/Ho_Chi_Minh');
})
```
(was `weeklyOn(1, '00:00')`, command name updated.)

### 8. P2T default-lookup fix — `Teacher/TeachingHistoryController::store()`

Current lookup only matches `(teacher_id, student_id)`, which becomes ambiguous once a teacher can have a Temporary schedule with a student they already have a Permanent schedule with (at a different day/time). Tighten to prefer an exact day/time match, falling back to the old behavior if no exact slot matches (keeps working for ad-hoc sessions with no matching schedule at all):
```php
$dayOfWeek = match (\Carbon\Carbon::parse($data['taught_date'])->dayOfWeekIso) {
    1 => 'mon', 2 => 'tue', 3 => 'wed', 4 => 'thu', 5 => 'fri', 6 => 'sat', 7 => 'sun',
};

$defaultP2t = Schedule::where('teacher_id', $teacher->id)
    ->where('student_id', $data['student_id'])
    ->where('day_of_week', $dayOfWeek)
    ->where('start_time', $data['time_from'])
    ->where('end_time', $data['time_to'])
    ->value('default_p2t_amount')
    ?? Schedule::where('teacher_id', $teacher->id)
        ->where('student_id', $data['student_id'])
        ->value('default_p2t_amount');
```

## Data Flow

**Scenario A — student travels 10 days, no substitute:**
1. Manager clicks "Pause" on Schedule (A/B/C), sets `paused_from=2026-09-01`, `paused_until=2026-09-10`.
2. For those 10 days, the weekly grids show the dimmed "Off" badge for everyone viewing it; `checkConflict()` ignores this schedule.
3. On 2026-09-11 at 00:00, the daily command finds `paused_until < today`, clears both dates — schedule is normal again, no manual action taken.

**Scenario B — mid-month teacher swap, reverts next month:**
1. Manager pauses Schedule A (Teacher A/Student B/slot C): `paused_from=2026-01-01`, `paused_until=2026-01-31`.
2. Manager creates Schedule B (Teacher A1/Student B/slot C) with `is_temporary=true`, `expires_on=2026-01-31`. `checkConflict()` allows this because Schedule A is paused-today throughout Schedule B's creation and validity window.
3. Through January, Teacher A1 logs lessons against Schedule B normally (P2T lookup fix above ensures the correct rate is used even though A1/B might also have another schedule elsewhere).
4. On 2026-02-01 at 00:00, the daily command: clears Schedule A's pause (reactivates it) and deletes Schedule B (expired temporary) — both in the same run, no manual cleanup.

## Error Handling

- `pause`: rejects if `paused_until < paused_from`, or either date is in the past — standard Laravel validation redirect/JSON error (matches existing convention).
- `store`/`update` with `is_temporary=1` and no `expires_on`: rejected by `required_if` validation.
- Daily command is idempotent — running it twice in the same day (or manually via `schedule:test`) finds nothing left to change on the second run; safe to trigger manually at any time.
- If a Manager tries to create a substitute schedule while the original is **not** paused, the existing overlap error message is shown unchanged ("This teacher/student already has a schedule that overlaps this time slot on this day") — the fix only removes paused rows from consideration, everything else about conflict detection is untouched.

## Testing

Following this project's established TDD convention (feature tests, `RefreshDatabase`, mirroring existing test file locations):

- **Model**: `isPausedToday()` true/false cases (no pause set, pause covers today, pause is in the past, pause is in the future).
- **Pause/Resume** (`tests/Feature/Manager/SchedulePauseTest.php`, replacing `ScheduleToggleActiveTest.php`): manager can pause with valid range; validation rejects `paused_until < paused_from`; manager can resume early; vice-manager forbidden from both routes.
- **Conflict check**: creating an overlapping schedule fails when the existing one is not paused; succeeds when it is paused-today; still fails if the existing one's pause window doesn't cover today (past or future pause).
- **Temporary creation validation**: `is_temporary=1` without `expires_on` rejected; with `expires_on` accepted.
- **Daily command** (`tests/Feature/Console/ProcessScheduleMaintenanceTest.php`, replacing `ResetScheduleActiveStatusTest.php`): clears a pause whose `paused_until` is yesterday; leaves a pause whose `paused_until` is today or future untouched; deletes a temporary schedule whose `expires_on` is yesterday; leaves a permanent schedule and a not-yet-expired temporary schedule untouched.
- **Display** (6 existing test files, updated in place): assert the "Off" badge/dimming appears when `paused_from <= today <= paused_until`, and not otherwise — replacing the `is_active` setup with pause-date setup.
- **P2T lookup**: teacher has two schedules with the same student at different day/time slots with different `default_p2t_amount`; logging a history for one slot pulls that slot's value, not the other's.

## Addendum: post-implementation fixes and follow-ups (2026-09-08/09)

The sections above are the original design as implemented task-by-task. Review (task-level, whole-branch, and manual user testing) surfaced several real defects and two follow-up requests, all fixed on top of the original implementation. This addendum documents the current, corrected behavior — read it alongside the sections above rather than as a replacement.

**Timezone consistency.** The app's default timezone is UTC (`config/app.php`), but this feature's entire premise is Vietnam-local day boundaries. Every `now()->toDateString()` that decides a pause/expiry boundary was found to silently use UTC instead, causing a real one-day lag/lead depending on time of day. Fixed by using `now('Asia/Ho_Chi_Minh')->toDateString()` consistently in: `Schedule::isPausedToday()`, `Schedule::scopeNotPausedToday()` (also switched from plain `where()` to `whereDate()` for the boundary comparisons — plain string comparison broke exactly when a pause starts/ends "today," because the DB stores the `date`-cast columns with a spurious ` 00:00:00` time suffix), `ScheduleController::pause()`'s `paused_from` floor, and `store()`/`update()`'s `expires_on` floor (both now interpolate a Vietnam-computed date into `after_or_equal:` instead of the literal `'today'` keyword, which also resolves in UTC). `ProcessScheduleMaintenance` uses the same Vietnam-anchored `$today`.

**P2T lookup format fix.** `whereTime()` alone was not sufficient for the day/time-aware P2T match in `TeachingHistoryController::store()` — it normalizes the *column* via `strftime()` but not the bound comparison value, so `whereTime('start_time', '18:00')` (no seconds) still misses a stored `'18:00:00'`. Fixed by padding the request's `H:i` value with `:00` before comparing: `whereTime('start_time', $data['time_from'] . ':00')`. Also fixed a subtler bug where the lookup used `?? <fallback>` between two `->value()` calls — since SQL `NULL` and "no row matched" are both `null` in PHP, a schedule with a legitimately-null P2T rate at the exact matching slot would incorrectly fall through to a different slot's rate. Now resolves the exact-match *row* via `->first()` first, and only fallbacks when no row matched at all.

**`checkConflict()` extracted to `Schedule::conflictsWith()`.** What was a private method on `Manager\ScheduleController` is now a public static method on the `Schedule` model (`Schedule::conflictsWith(array $data, ?int $excludeId = null): ?string`), identical logic, so it can be reused outside the controller — specifically by `resume()` and by `ProcessScheduleMaintenance`'s automatic reactivation (see below), which both need the same overlap check the controller's `store()`/`update()` already used.

**`resume()` now checks for conflicts before clearing a pause.** Un-pausing schedule A while its live Temporary substitute B still occupies the same slot would otherwise silently double-book (and the weekly-grid `$lookup` array, keyed by slot+day, would only display one of the two rows). `resume()` now runs `Schedule::conflictsWith()` using the schedule's own current data and returns a 422 JSON error if resuming would conflict, leaving the schedule paused.

**`update()`'s paused-schedule conflict exemption narrowed.** Editing a currently-paused schedule A (e.g. just to fix its P2T amount) used to skip `checkConflict()` entirely if A was paused-today — correct for the common case (A's own live substitute B occupies the same slot), but wrong if the edit *also* relocates A (different teacher/student/day/time) to a slot some unrelated live schedule already occupies. The exemption is now: `! ($schedule->isPausedToday() && $slotUnchanged) && ...`, where `$slotUnchanged` compares teacher/student/day/time (start/end time compared via `substr(..., 0, 5)` to normalize `H:i` vs `H:i:s` storage) against the schedule's current values. Only skips the check when paused *and* nothing about the assignment is actually changing.

**`ProcessScheduleMaintenance`'s automatic reactivation now checks for conflicts too, and logs.** The daily job used to bulk-`update()` every expired pause with no per-row validation — if a Manager's Temporary substitute B outlived its counterpart's `paused_until` (a timing misalignment nothing enforces — see the "one pause window" constraint above), the job would silently reactivate A into a double-booked state. It now iterates expired pauses individually, runs `Schedule::conflictsWith()` per row, and — if reactivating would conflict — leaves that row paused and logs a warning (`Log::warning`) rather than reactivating it. The command's summary (both `$this->info()` and a durable `Log::info()`, since cron output is otherwise discarded) reports counts of resumed / deleted / left-paused-due-to-conflict.

**UI: future-scheduled pauses are no longer silent.** `Schedule::hasScheduledFuturePause(): bool` (true when `paused_from` is set and in the future) drives a new "Scheduled pause: DD/MM–DD/MM" line under "Active" status on `manager/schedules/index.blade.php`, and the Pause button's label changes to "Change pause"; the inline date inputs are pre-filled with the existing scheduled dates so re-opening the form doesn't blindly overwrite them.

**UI: Vice-Manager's schedule list now shows status too.** `vice-manager/schedules/index.blade.php` gained a read-only "Status" column (Active / Paused until DD/MM/YYYY / scheduled-pause line / Temporary badge) — previously this list had no status signal at all, unlike the Manager's index and the six weekly-grid views.

**UI: the six weekly-grid views now show a "Temp" badge.** `teacher/dashboard.blade.php`, `student/dashboard.blade.php`, and the four Manager/Vice-Manager teacher/student `show.blade.php` views previously only showed the dimmed "Off" badge for a paused schedule; they now also show a small "Temp" label (distinct color from "Off") when `is_temporary` is true, visible to every role that views that grid (read-only — no controls). Both badges can appear together on the same cell when a schedule happens to be both paused and temporary at once; this is treated as correct (both facts are true and relevant), not suppressed.

**`update()` auto-splits instead of overwriting when reassigning a Temporary schedule.** This was the significant follow-up: editing an *existing* schedule's `teacher_id` and/or `student_id` directly (via the Edit form) while marking it Temporary would silently repoint that row to the new people — the original teacher and/or student would lose all visibility of the slot (not even an "Off" badge), since the row itself now belongs to someone else. This defeats the whole point of Temporary substitution (the original assignment should remain visible, paused, and auto-resume later).

Fix: `update()` now detects `$reassigningTemporary = $data['is_temporary'] && (teacher_id or student_id differs from the schedule's current values)`. When true, instead of mutating the existing row:
1. Validates the new assignment doesn't conflict (`Schedule::conflictsWith($data, $schedule->id)` — excludes the original by ID, since it's about to be taken out of service regardless of its current pause state).
2. Creates a **new** `Schedule` row with the submitted (new) teacher/student/day/time/`is_temporary`/`expires_on`/P2T data.
3. Leaves the **original** row's teacher/student/day/time/P2T completely untouched, and pauses it (`paused_from = today`, `paused_until = expires_on`) *only if it wasn't already paused* — an already-paused original's existing pause window (which may cover a different, Manager-chosen range) is left exactly as-is, never overwritten.

This applies only when `is_temporary` is `true` and the assignment is actually changing — editing a schedule's other fields (P2T, day/time with the same people) still updates in place as before, and marking a schedule **Permanent** with a different teacher/student is still a direct, in-place reassignment (correct: that's a genuine permanent handoff, not a substitution, so the old parties losing visibility is the intended outcome). If the new assignment conflicts with something else, nothing is created or changed — the original row is left exactly as it was, including its pause state.

Covering tests: `tests/Feature/Manager/ScheduleUpdateAutoSplitTest.php` (different student only, different teacher only, both different, conflict-blocks-without-side-effects, no-op when teacher/student unchanged, Permanent-still-overwrites-in-place, and an already-paused original's window is preserved verbatim).

**Type (Permanent/Temporary) is now fixed at creation — the Edit form can no longer change it.** Follow-up request after the auto-split fix above: allowing Type to be flipped via Edit was itself judged confusing to manage (a Manager could still, in principle, try to turn a Permanent schedule into a Temporary one mid-edit, which is a different and more surprising action than the auto-split scenario the previous fix targeted). Decision: lock Type at creation.

- **Create form (`create.blade.php`) becomes a two-step flow on the same page/single POST** (no new route or backend change to `store()`): Step 1 shows only the Permanent/Temporary radio and a "Continue" button (`type="button"`, not submit); Step 2 (revealed via Alpine `x-show`, both steps always present in the DOM so nothing is lost on toggle) shows the rest of the form (teacher/student/day/time/P2T/expires_on-if-Temporary) plus "Back to Type" and the real submit button. On a validation-error redisplay, the Alpine `step` initializes to `2` directly (detected via `old('teacher_id')`/`old('student_id')`/`$errors->any()`) so the Manager isn't forced to re-click through Step 1 after a failed submission.
- **Edit form (`edit.blade.php`)**: the Type radio is replaced with read-only text ("Permanent" or "Temporary (fixed at creation — delete and recreate to change)"). The `expires_on` field remains editable **only when the schedule is already Temporary** (decided explicitly: extending/shortening a substitute's period is common enough to keep convenient, unlike changing Type itself).
- **`ScheduleController::update()`**: no longer accepts `is_temporary` from the request at all. `expires_on`'s validation is now conditioned on the schedule's own current `is_temporary` (`required` + `after_or_equal:today` if the schedule already is Temporary, otherwise not validated and forced to `null`) — not on anything submitted. `$data['is_temporary']` is always set from `$schedule->is_temporary` (the model's existing value), never from the request, before anything else runs.
- **Auto-split trigger updated accordingly**: since `is_temporary` can no longer be submitted/changed via `update()`, the condition simplifies from "submitted `is_temporary` is true and teacher/student differs" to `$schedule->is_temporary && (teacher/student differs)` — i.e. it now fires whenever an *already-Temporary* schedule's teacher and/or student is reassigned via Edit (still relevant: e.g. correcting a substitute's own assignment mid-flight), and it can no longer fire from a Permanent original at all — the only way to start a substitution is now the original documented flow (Pause the Permanent original, create a brand-new Temporary schedule via the two-step Add Schedule form), which the auto-split mechanism was never meant to replace, only to guard against being misused by mistake.
- One test scenario became impossible and was removed rather than adapted: `test_editing_a_temporary_schedule_to_permanent_clears_expires_on` (Task 3's fix-round test) — a Temporary schedule can no longer become Permanent via Edit at all, so this is now covered instead by tests proving `is_temporary` submitted via `update()` is simply ignored (`ScheduleTemporaryValidationTest::test_update_ignores_any_submitted_is_temporary_value`).

**The schedules index page (Manager and Vice-Manager) no longer offers manual Pause/Resume on Temporary schedules, and leads with a clear Type badge.** Manual Pause was designed to free a slot for a substitute — a Temporary schedule doesn't need that same mechanism for itself, since it already has a bounded lifetime (`expires_on`) and self-deletes; if its assignment needs to change mid-flight, editing it already triggers auto-split, which pauses the *old* row programmatically (bypassing the manual endpoints entirely). Manually pausing/resuming a Temporary row via the UI added confusion without a real use case.

- `ScheduleController::pause()` and `resume()` both reject (422 JSON) when `$schedule->is_temporary` is true — this is a defense-in-depth guard against the endpoints being called directly (e.g. a crafted request), since the UI no longer exposes the controls at all for Temporary rows. Auto-split's own internal pause-setting (`$schedule->update(['paused_from' => ..., 'paused_until' => ...])`) does **not** go through this `pause()` action, so the guard doesn't interfere with auto-split.
- Both index pages (`manager/schedules/index.blade.php`, `vice-manager/schedules/index.blade.php`) now show a colored **Type badge** ("Permanent" / "Temporary") as the first, most prominent element in the Status column — previously Type was a small secondary line under the Active/Paused status, easy to miss at a glance.
- For a **Temporary** row: shows only "Expires DD/MM/YYYY" — no Active/Paused labels, no Pause/Resume controls at all. If the row happens to be currently paused (because auto-split superseded it with a newer Temporary substitute), a read-only "Superseded · inactive" line is shown instead — informational only, no button, since un-superseding isn't a supported manual action.
- For a **Permanent** row: unchanged from the earlier design (Active / Paused-until / Scheduled-pause / Pause-Change-pause button, all as before).
- Covering tests: `ScheduleIndexPauseUiTest`/`ScheduleIndexStatusTest` (Type badge presence, no Pause/Active shown for Temporary, "Superseded" shown for a paused Temporary row) and `SchedulePauseTest` (`pause()`/`resume()` both reject a Temporary schedule directly).

**Auto-split removed entirely — reassigning a Temporary schedule's teacher/student now overwrites in place, same as Permanent.** Final simplification, requested immediately after the "Superseded · inactive" state above was explained to the user: given that `teaching_histories` has no `schedule_id` column at all (confirmed by reading its migration), a Schedule row's `teacher_id`/`student_id` are never referenced by already-logged P2T/history records — so the only thing auto-split was actually protecting was the *going-forward* weekly-grid visibility of the old assignee, for the remainder of a Temporary schedule's (inherently short, bounded) lifetime. Judged not worth the added complexity (a second Schedule row, a "Superseded" display state, extra guard rails on `pause()`/`resume()`).

- `ScheduleController::update()`: the entire `$reassigningTemporary` branch (conflict-check → create new row → pause original) is removed. `update()` now always does a single, direct overwrite for both Permanent and Temporary schedules: validate (`expires_on` required only if `$schedule->is_temporary`), run `Schedule::conflictsWith($data, $schedule->id)` unless the schedule is paused-today and the slot is unchanged (the existing, pre-auto-split exemption — untouched), then `$schedule->update($data)`.
- No new Schedule row is ever created by `update()` now — creating a genuinely new Schedule still only happens via `store()` (the two-step Add Schedule form), unchanged.
- The "Superseded · inactive" display state is removed from both `manager/schedules/index.blade.php` and `vice-manager/schedules/index.blade.php` — a Temporary row now always shows just "Expires DD/MM/YYYY", with no other state possible (it can no longer end up paused-by-auto-split, since nothing pauses it anymore).
- `pause()`/`resume()`'s Temporary-rejection guards (added for auto-split's benefit) are kept as-is — still correct defense-in-depth even without auto-split, since the UI still never exposes manual Pause/Resume for a Temporary row.
- `tests/Feature/Manager/ScheduleUpdateAutoSplitTest.php` deleted entirely. Replaced by: `ScheduleTemporaryValidationTest::test_update_on_a_temporary_schedule_overwrites_teacher_and_student_directly` (asserts a single row, teacher/student overwritten in place, `is_temporary` unchanged, not paused) and `ScheduleConflictPauseTest::test_editing_a_temporary_schedules_assignment_still_checks_for_conflicts` (asserts the conflict check still runs for a Temporary reassignment — no new row is created on conflict, the blocking schedule survives, the original's teacher is unchanged). `test_index_shows_superseded_status_for_a_paused_temporary_schedule` removed from both `ScheduleIndexPauseUiTest` and `ScheduleIndexStatusTest` (Manager and Vice-Manager), since the state it asserted can no longer occur.
- Full suite after this change: 94 passed, 3 failed — the 3 failures are the pre-existing, unrelated `Tests\Feature\Auth\LoginTest` failures (present on `main` before this feature's work began), no new regressions.

**All Vietnamese UI text reverted to English.** Follow-up request: the modal/message copy added for the "Confirm Delete"-style info modal (see the alert()-replacement item above) had been written in Vietnamese "for now" (`trước mắt`); the user later asked to switch it all back to English. `Alpine.store('infoModal')`'s default title (`layouts/app.blade.php`) is now `'Notice'`. On `manager/schedules/index.blade.php`, the now-redundant `SCHEDULE_ERROR_MESSAGE_TRANSLATIONS` map was removed entirely (the raw conflict-error strings from `Schedule::conflictsWith()` are already English, so no translation layer is needed — `describeScheduleErrors()` just falls through to the raw message for any field with no custom builder); `SCHEDULE_FIELD_ERROR_BUILDERS` (`paused_from`/`paused_until`) and the two Pause/Resume failure titles were rewritten in English. One regression surfaced and was fixed: an English builder string that started with the capitalized word "Pause" broke `ScheduleIndexPauseUiTest::test_index_does_not_show_pause_control_for_a_temporary_schedule`'s `assertDontSee('Pause')`, since that string lives in a `<script>` block rendered unconditionally on every page load regardless of row state — reworded to lead with "The pause start/end date..." (lowercase) to avoid the false match.

**Conflict messages now name the specific conflicting day and time.** Follow-up request: the generic "...overlaps this time slot on this day." message didn't tell the Manager *which* existing booking is in the way. `Schedule::conflictsWith()` now fetches the actual conflicting row (`->first()` instead of `->exists()`) and formats its `day_of_week` (via a new `Schedule::DAY_LABELS` map: `mon`→`Monday`, etc.) and `start_time`/`end_time` (trimmed to `H:i`) into the message: `"This teacher already has a schedule on Monday from 18:00 to 18:25."` / `"This student already has a schedule on Wednesday from 20:00 to 20:25."`. Because `store()` (Create form), `update()` (Edit form), and `resume()` all already call this one shared static method, the improved message applies consistently everywhere a conflict can be reported without touching each call site individually — exactly what was asked ("tất cả các chỗ validate trong form create và edit đều vậy"). Covering tests added to `ScheduleConflictPauseTest`: `test_creating_an_overlapping_schedule_reports_the_conflicting_day_and_time`, `test_editing_a_schedule_into_conflict_reports_the_conflicting_day_and_time`.

**Conflict messages also name the other party.** Immediate follow-up: naming just the day/time wasn't specific enough — the Manager also wants to know *whose* booking is in the way. `conflictsWith()`'s two branches now eager-load the conflicting row's counterpart (`->with('student.user')` for a teacher conflict, `->with('teacher.user')` for a student conflict) and interpolate `$conflict->student->user->name` / `$conflict->teacher->user->name` into the message: `"This teacher already has a schedule with {student name} on Monday from 18:00 to 18:25."` / `"This student already has a schedule with {teacher name} on Wednesday from 20:00 to 20:25."` Both existing tests updated to assert the exact interpolated name from the factory-generated user.

**P2T lookup could silently pick a superseded (paused) schedule's rate instead of the live one.** Real bug found during review, reproduced via tinker before fixing: `conflictsWith()` deliberately excludes paused rows (via `notPausedToday()`) so a Manager can pause an original schedule and create a live substitute for the exact same slot — including, it turns out, one with the *same teacher and same student* as the paused original (nothing about `conflictsWith()`'s exclusion cares whether the new schedule's people match the paused one's). This leaves two Schedule rows with identical `teacher_id`/`student_id`/`day_of_week`/`start_time`/`end_time` — one paused, one live. `TeachingHistoryController::store()`'s P2T lookup (`$exactMatch = Schedule::where(...)->first()`, and its no-exact-slot-match fallback `Schedule::where(...)->value('default_p2t_amount')`) had no `notPausedToday()` filter, so it could non-deterministically return either row's `default_p2t_amount` — including the stale, superseded one.

Fix: both the `$exactMatch` query and the fallback query in `TeachingHistoryController::store()` now chain `->notPausedToday()`, so a currently-paused schedule is never considered a candidate for a new lesson's P2T rate — only the live, operative schedule can supply it.

Covering tests added to `tests/Feature/Teacher/TeachingHistoryP2tLookupTest.php`: `test_logging_a_session_ignores_a_paused_duplicate_schedules_p2t_and_uses_the_live_ones` (exact-slot-match path) and `test_logging_a_session_fallback_ignores_a_paused_schedules_p2t_and_uses_the_live_ones` (fallback path) — both verified RED (asserted, then manually reverted the fix to confirm failure) before GREEN.

**Follow-up fix: the pause-exclusion above used "today," not the lesson's own date — late-logged lessons could lose a valid P2T rate.** Immediate follow-up question surfaced this: `notPausedToday()` (used by the fix above) checks whether a schedule is paused *right now*, at data-entry time — not whether it was paused on `taught_date`, the day the lesson actually happened. Reproduced via tinker: a schedule taught on Monday while fully live, then paused starting *today* for an unrelated reason (e.g. the student later went on a break) — if the teacher logs that Monday's lesson late, after the pause started, the exact-match and fallback queries now (incorrectly) exclude that schedule because it's paused *today*, even though it was not paused on the day the lesson was taught. Result: `p2t_amount` silently comes back `null` for a lesson that had a perfectly valid rate at the time.

Fix: added a date-parameterized `Schedule::isPausedOn(string $date): bool` and `Schedule::scopeNotPausedOn(Builder $query, string $date): Builder`; `isPausedToday()`/`scopeNotPausedToday()` are now thin wrappers that call these with `now('Asia/Ho_Chi_Minh')->toDateString()` (no behavior change for their existing callers — `conflictsWith()`, `resume()`, `ProcessScheduleMaintenance` — which are all correctly "as of right now" checks). `TeachingHistoryController::store()`'s two P2T lookup queries now call `->notPausedOn($data['taught_date'])` instead of `->notPausedToday()`, so pause-exclusion is evaluated against the day the lesson happened, not the day it's being logged.

Covering tests: `tests/Feature/ScheduleModelTest.php` gained `test_is_paused_on_is_true_when_the_given_date_is_within_the_pause_window`, `test_is_paused_on_is_false_when_the_given_date_is_outside_the_pause_window`, `test_is_paused_on_is_false_when_no_pause_set`, `test_not_paused_on_scope_excludes_schedules_paused_on_that_date` (all verified RED — `isPausedOn`/`notPausedOn` didn't exist yet — before GREEN). `TeachingHistoryP2tLookupTest` gained `test_logging_a_late_entry_still_finds_p2t_even_if_the_schedule_is_paused_as_of_today`, using `Carbon::setTestNow()` to freeze "today" after the lesson's date and prove the pause (which starts "today") no longer blocks the lookup for a lesson taught before it began; verified RED before the controller fix.

**Class Links now auto-delete when the last schedule linking a teacher-student pair is removed.** Follow-up request: "Temporary schedules should also have Class Links, deleted when the Temporary schedule is deleted, and shown correctly across all 4 roles." Investigation (via tinker, rolled back) found display already worked correctly for Temporary schedules across all 4 views (Manager, Vice-Manager, Teacher dashboard, Student dashboard) — none of them filter by `is_temporary`. The real gap: when the schedule linking a pair is deleted, all 4 views correctly *hide* the `ClassLink` row (each already filters via a `whereExists` sub-query against `schedules`), but the row itself was never actually deleted from the database — it became a dormant orphan that could silently reappear (with a now-stale `class_id`/`class_link`) if the same teacher-student pair was ever scheduled together again for an unrelated reason later.

Scope decision (confirmed with the user): apply the cleanup uniformly to **any** Schedule deletion, not just Temporary — the same orphaning risk exists for a manually-deleted Permanent schedule, and a single consistent rule is simpler than special-casing by type.

Implementation: `Schedule::booted()` now registers a `static::deleted(...)` hook — after any schedule row is deleted, it checks whether any other `Schedule` row still links the same `teacher_id`/`student_id` pair; if none remain, the corresponding `ClassLink` row (if any) is deleted outright (not just hidden). Because Eloquent model events only fire on per-model deletes (not bulk query-builder deletes), `ProcessScheduleMaintenance`'s expired-Temporary cleanup was changed from a single bulk `Schedule::where(...)->delete()` to fetching the expired rows (`->get()`) and calling `->delete()` on each individually, so the new hook fires for auto-expiry too. `Manager\ScheduleController::destroy()` already called `$schedule->delete()` on a single model instance, so it picks up the new behavior with no code change needed there.

Covering tests in new file `tests/Feature/ScheduleClassLinkCleanupTest.php`: deleting a schedule deletes the pair's `ClassLink` when no other schedule links them; keeps it when another schedule still links the same pair; leaves an unrelated pair's `ClassLink` untouched; `schedules:process-maintenance` deletes the orphaned `ClassLink` of an auto-expired Temporary schedule; the Manager's manual schedule-delete route deletes the orphaned `ClassLink` too. All verified RED before the `booted()` hook was added.

**Class Links now show a Permanent/Temporary badge, across all 4 roles.** Follow-up request, after confirming display already worked: "the class link area should distinguish Temporary and Permanent for clarity." Since `class_links` is keyed by (teacher, student) pair rather than by a specific Schedule row, a pair can have both a Permanent and a Temporary schedule live at once (e.g. a substitute reassignment sharing the pair) — so the badge logic shows **both** badges when both types are present, not just one.

Implementation: each of the 4 places that read `ClassLink` rows now adds two computed boolean columns via correlated subqueries — `has_permanent_schedule` (`Schedule::selectRaw('COUNT(*) > 0')->where('is_temporary', false)` correlated on `teacher_id`/`student_id`) and `has_temporary_schedule` (same, `is_temporary = true`) — using Eloquent's `addSelect([...])` with sub-query builders:
- `Manager\ClassLinkController::index()` and `ViceManager\ClassLinkController::index()`: added to the `ClassLink` query, correlated on `class_links.teacher_id`/`class_links.student_id`.
- `Teacher\TeachingHistoryController::dashboard()`: added to the `$students` query, correlated on `students.id` and the fixed `$teacher->id`.
- `Student\LearningHistoryController::dashboard()`: added inside the `classLinks` eager-load closure, correlated on `class_links.teacher_id`/`class_links.student_id` (student is already fixed by the `hasMany` relation).

Each of the 4 views (`manager/class-links/index.blade.php`, `vice-manager/class-links/index.blade.php`, `teacher/dashboard.blade.php`, `student/dashboard.blade.php`) renders the same badge markup (matching the existing Schedule-index Type badge style: `bg-primary/10 text-primary` "Permanent" / `bg-tertiary/10 text-tertiary` "Temporary"), showing either, both, or neither depending on the two computed columns.

Covering tests: `tests/Feature/Manager/ClassLinkIndexTypeTest.php` (3 tests — Permanent-only, Temporary-only, both), `tests/Feature/ViceManager/ClassLinkIndexTypeTest.php` (2 tests), `tests/Feature/Teacher/DashboardClassLinkTypeTest.php` (2 tests), `tests/Feature/Student/DashboardClassLinkTypeTest.php` (2 tests) — all 9 verified RED before the controller/view changes.

**Class Link cleanup extended to cover Edit-reassignment, not just deletion.** Follow-up question surfaced a gap in the cleanup mechanism above: reassigning a schedule's teacher/student via `update()` never calls `->delete()` (it's a plain overwrite), so `Schedule::booted()`'s `deleted` hook never fires for this path — the *old* pairing's `ClassLink` would become orphaned (hidden by the `whereExists` filters in all 4 views, same as before, but never actually deleted) exactly like the original bug, just via a different trigger.

Fix: extracted the hook's cleanup logic into a reusable `Schedule::cleanupOrphanedClassLink(int $teacherId, int $studentId): void` static method (the `deleted` hook now just calls it). `ScheduleController::update()` captures the schedule's `teacher_id`/`student_id` before the update; if either changed, it calls `Schedule::cleanupOrphanedClassLink($oldTeacherId, $oldStudentId)` afterward — same "no schedule still links this pair" condition, so the old `ClassLink` is preserved if some other schedule (e.g. a second slot) still connects that pair.

Covering tests added to `tests/Feature/ScheduleClassLinkCleanupTest.php`: `test_editing_a_schedule_to_a_new_student_deletes_the_old_pairs_orphaned_class_link` and `test_editing_a_schedule_to_a_new_student_keeps_the_old_pairs_class_link_if_another_schedule_still_links_them` — both verified RED (the "deletes" test failed; the "keeps" test happened to already pass since it required no new behavior) before the fix.

**Fixed: `ProcessScheduleMaintenance` processed pause-resume before temporary-expiry, so a substitute expiring the same day as the original's pause end wrongly blocked the resume.** Real bug found during deep review, reproduced via tinker before fixing: when an original schedule's `paused_until` and its Temporary substitute's `expires_on` land on the *same* date (the common case — a Manager typically sets the substitute to run exactly as long as the pause), the daily job processed pause-resumes *first*. At that point the substitute still existed (its own expiry-deletion happens later in the same run), so `Schedule::conflictsWith()` correctly found it occupying the slot and blocked the original's resume — logging a "left paused due to a conflict, needs manual review" warning that was actually spurious, since the very same run went on to delete that "conflicting" substitute a moment later. The original stayed paused for one extra day, until the next day's run finally found no conflict.

Fix: reordered `ProcessScheduleMaintenance::handle()` to delete expired Temporary schedules *first*, then process expired pauses — so by the time a resume's conflict check runs, any substitute that expired on or before today is already gone and can't falsely block it. No change to `Schedule::conflictsWith()` itself (kept shared/unmodified since it's reused by `store()`, `update()`, and `resume()`). A genuinely live, non-expired conflicting schedule still correctly blocks a resume (covered by the pre-existing `test_leaves_a_schedule_paused_when_reactivation_would_conflict`).

Covering test added to `tests/Feature/Console/ProcessScheduleMaintenanceTest.php`: `test_resumes_the_original_when_its_temporary_substitute_expires_on_the_same_day` — an original paused through yesterday plus a same-slot Temporary substitute expiring yesterday; asserts that after a single run, the substitute is deleted **and** the original's `paused_from`/`paused_until` are both cleared in that same run. Verified RED (the original stayed paused) before the reorder fix.

**Business-logic reads no longer depend on the daily cleanup job having already run.** Follow-up risk raised during review: `ProcessScheduleMaintenance` is the only thing that deletes an expired Temporary schedule — if it hasn't run yet (missed cron, scheduler down, or simply hasn't reached its next scheduled time), the expired row still exists in the DB and, until this fix, was treated everywhere as if it were still in effect: the six weekly-grid views still displayed it, the Class Link Permanent/Temporary badge still showed "Temporary," and P2T lookup could still pull its rate for a newly-logged lesson.

Fix: added `Schedule::isExpiredOn(string $date): bool` and `Schedule::scopeNotExpiredOn(Builder $query, string $date): Builder` (same pattern as `isPausedOn`/`scopeNotPausedOn` — a Temporary schedule is "not expired on" a date when `expires_on >= $date`; a Permanent schedule, or one with no `expires_on`, is never expired). Applied at three read paths, all evaluated as of "today" (`now('Asia/Ho_Chi_Minh')`) except the P2T lookup, which — consistent with the earlier late-entry pause fix — evaluates against the lesson's own `taught_date`:

- **Weekly grid (all 6 views)**: each of `Teacher\TeachingHistoryController::dashboard()`, `Student\LearningHistoryController::dashboard()`, `Manager\TeacherController::show()`, `Manager\StudentController::show()`, `ViceManager\TeacherController::show()`, `ViceManager\StudentController::show()` now eager-loads its `schedules` relation with a `notExpiredOn($today)` constraint (converted from dot-notation `'schedules.student.user'` eager loads to `'schedules' => fn ($q) => $q->notExpiredOn($today)->with('student.user')`), so an expired-but-undeleted row simply doesn't appear in the grid — same as if it had already been cleaned up.
- **Class Link Permanent/Temporary badge (all 4 places)**: the `has_temporary_schedule` correlated subquery in `Manager\ClassLinkController::index()`, `ViceManager\ClassLinkController::index()`, `Teacher\TeachingHistoryController::dashboard()`, and `Student\LearningHistoryController::dashboard()` now chains `->notExpiredOn($today)` after `->where('is_temporary', true)`, so an expired substitute no longer causes a stale "Temporary" badge to appear (`has_permanent_schedule` needs no change — permanent schedules never expire).
- **P2T lookup**: both the exact-slot-match and fallback queries in `TeachingHistoryController::store()` now also chain `->notExpiredOn($data['taught_date'])` alongside the existing `->notPausedOn($data['taught_date'])`, so a stale expired substitute can't supply a rate for a lesson taught after its expiry.

Deliberately left unchanged: `Schedule::conflictsWith()` and the Manager's own `manager/schedules/index` list — an expired-but-undeleted row should still be visible there (so a Manager notices the cleanup job is behind and can intervene manually) and still participate in conflict checks (a stricter, not looser, default). The daily command remains the mechanism that actually deletes these rows; this fix only stops other reads from treating an expired row as still active in the meantime.

Covering tests: 2 new tests in `TeachingHistoryP2tLookupTest` (exact-match and fallback paths), 1 new test in each of the 4 Class Link badge test files (`ClassLinkIndexTypeTest` ×2, `DashboardClassLinkTypeTest` ×2), 1 new test in each of the 6 `*ScheduleActiveStatusTest` files, plus 4 new tests in `ScheduleModelTest` (`isExpiredOn`/`notExpiredOn`) — 15 tests total, all verified RED before their respective fixes.

**Follow-up review found the Manager/Vice-Manager schedule index pages were still an inconsistent exception, and the fix there needed different treatment than the other 3.** The reviewer's follow-up flagged that `Manager\ScheduleController::index()` and `ViceManager\ScheduleController::index()` still had no `notExpiredOn()` filter at all — an expired-but-undeleted Temporary schedule kept showing there exactly as if it were still valid (Type badge, "Expires DD/MM/YYYY" line, no visual difference from a live one).

Discussed and deliberately resolved differently from the other 3 read paths: these two index pages are the Manager/Vice-Manager's **admin/audit view of the raw schedule data**, not an operational display like the weekly grids or a business-logic decision like P2T. If an expired row were filtered out of this list the same way, a stuck row (cron down, scheduler misconfigured) would become completely invisible to the one role positioned to notice and intervene (they can still delete it manually via the existing Delete button). So instead of hiding it, the row stays visible but is now visually distinguished from a live Temporary schedule:

- Added `Schedule::isExpiredToday(): bool` (thin wrapper: `isExpiredOn(now('Asia/Ho_Chi_Minh')->toDateString())`), for use in views where "as of right now" is the right check (as opposed to the date-parameterized scope used in the 3 fixes above).
- In both `manager/schedules/index.blade.php` and `vice-manager/schedules/index.blade.php`, the Temporary branch now checks `$schedule->isExpiredToday()`: if true, shows a red "Expired DD/MM/YYYY — pending cleanup" line (with an error icon) instead of the plain grey "Expires DD/MM/YYYY" line; the `is_temporary` check already fully suppresses the Active/Paused/Pause/Resume UI regardless, so nothing further needed there.
- Deliberately **not** changed: the underlying `ScheduleController::index()` queries themselves (no `notExpiredOn()` added) — the row must still be queried and rendered for the "pending cleanup" label to appear at all.

Covering tests: `test_index_shows_expired_temporary_schedule_as_pending_cleanup` added to both `Manager\ScheduleIndexPauseUiTest` and `ViceManager\ScheduleIndexStatusTest`, plus 3 new tests in `ScheduleModelTest` for `isExpiredToday()`. All verified RED before the fix.

**Fixed: `conflictsWith()` only ever checked "today," so a Temporary substitute could not be prepared ahead of a future-scheduled pause.** Real gap found during review: a Manager can already schedule a pause for a future date (`paused_from` in the future — the existing "Scheduled pause" UI). But if they then tried to create the Temporary substitute *immediately*, to have it ready the moment the pause takes effect, `conflictsWith()` rejected it — the original wasn't paused *today*, so it looked like a live, unresolvable double-booking, even though the substitute's own lifetime could have been scoped to start exactly when the pause begins. Reproduced via tinker (rolled back) before fixing. Business decision confirmed with the user: this advance-preparation workflow is common enough to warrant a full fix (schema change), not just a documentation/UI caveat.

Fix — new column and effective-window-aware conflict checking:

- **New column**: `schedules.starts_on` (nullable date, migration `2026_09_10_000003_add_starts_on_to_schedules_table.php`) — a Temporary schedule's effective start date. `null`/absent defaults to "today" at creation time. Added to `Schedule::$fillable`/`$casts` (`date`).
- **`Schedule::conflictsWith(array $data, ?int $excludeId = null)`** now computes the effective window of the schedule being checked: `$effectiveFrom = $isTemporary ? ($data['starts_on'] ?? $today) : $today` and `$effectiveUntil = $isTemporary ? ($data['expires_on'] ?? null) : null` (Permanent schedules remain unbounded — `null` until — exactly as before). The base query's `->notPausedToday()` call is replaced with a new `->stillOccupyingDuring($effectiveFrom, $effectiveUntil)`.
- **New `Schedule::scopeStillOccupyingDuring(Builder $query, string $from, ?string $until)`**: keeps only candidate rows that would still conflict for the *entire* `[$from, $until]` window being checked.
  - When `$until` is `null` (checking an unbounded Permanent schedule — the existing, common case): falls back to `notPausedOn($from)` verbatim — **no behavior change** here, since a finite pause can never be proven to cover an unbounded future window, and the whole system's working assumption has always been "pause frees the slot for right now," not "forever." This preserves every pre-existing pause/resume/conflict test unchanged.
  - When `$until` is a concrete date (checking a bounded Temporary schedule): a Permanent candidate is excluded from conflicting *only if* its pause window fully covers `[$from, $until]` (`paused_from <= $from AND paused_until >= $until`, both must be set) — i.e., the original is provably out of the way for the substitute's entire lifetime. A partial overlap (pause starts after `$from`, or ends before `$until`) still correctly conflicts, since there'd be at least one day of real double-booking.
- **`ScheduleController::store()`**: added `starts_on` validation (`nullable`, `date`, `after_or_equal:{$today}`, `before_or_equal:expires_on`); defaults to `$today` when omitted for a Temporary schedule, forced to `null` for Permanent.
- **`ScheduleController::update()`**: `starts_on` is locked at creation, exactly like `is_temporary` — always sourced from `$schedule->starts_on`, never accepted from the request.
- **UI**: the 2-step Create form's Temporary branch gained a "Starts On" date input (optional — "leave blank to start immediately") above "Expires On," with a hint explaining its purpose. The Edit form shows `starts_on` as fixed, read-only text (like Type) when set. Both Manager and Vice-Manager schedule index pages show a "Starts DD/MM/YYYY" line (new `Schedule::hasNotStartedYet(): bool` helper — `is_temporary && starts_on && today < starts_on`) above the Expires line when a Temporary schedule hasn't reached its `starts_on` date yet.
- **Deliberately not extended further**: this fix only touches `conflictsWith()` — the weekly-grid/class-link-badge/P2T-lookup `notExpiredOn()` filters added earlier in this addendum do not also check `starts_on` (a not-yet-started Temporary schedule still displays/counts as active everywhere else). This asymmetry is accepted for now since it wasn't part of the reported gap; a not-yet-started substitute showing up early elsewhere is a much smaller, cosmetic concern than being unable to create it at all.

Covering tests: 3 new tests in `ScheduleConflictPauseTest` (advance-prepared substitute exactly matching the pause window succeeds; starting before the pause begins still conflicts; extending past the pause's end still conflicts), 3 new tests in `ScheduleModelTest` for `hasNotStartedYet()`, and 1 new test in each of `Manager\ScheduleIndexPauseUiTest`/`ViceManager\ScheduleIndexStatusTest` for the "Starts" display. All verified RED before their respective fixes.

**Follow-up review found two real gaps in the above: `scopeStillOccupyingDuring()` ignored an existing Temporary candidate's own effective window, and `starts_on`'s validation could fail spuriously for a Permanent submission.**

**Gap 1 — existing Temporary candidates were treated as unconditionally occupying, regardless of their own `[starts_on, expires_on]`.** The original `scopeStillOccupyingDuring()` only ever inspected `paused_from`/`paused_until` — since a Temporary row's pause columns are always `null` (pause is Permanent-only), `whereNull('paused_from')` matched every Temporary candidate unconditionally, independent of whether its own effective window actually overlapped the window being checked. Concretely: Temporary A (`starts_on=2026-02-01`, `expires_on=2026-02-10`) would still block a brand new Temporary B (`starts_on=2026-03-01`, `expires_on=2026-03-10`) at the same slot, even though their date ranges don't overlap at all — the exact "prepare two non-overlapping substitutes in advance" case this whole fix was meant to support. The same blind spot meant an expired-but-not-yet-cleaned-up Temporary row (per item 18's known, accepted gap) could also still block unrelated future scheduling — a side effect nobody had asked for.

Fix: `scopeStillOccupyingDuring()` now branches on the *candidate's own* `is_temporary`, not just the schedule being checked:
- A Permanent candidate's occupancy check is unchanged from before this follow-up (pause-window logic, branching on whether `$until` is bounded, exactly as originally implemented).
- A Temporary candidate now only counts as still occupying if its own window overlaps `[$from, $until]`: `candidate.expires_on >= $from` (hasn't already ended before the window starts) and, when `$until` is not null, `candidate.starts_on <= $until` (hasn't started after the window ends). An unbounded check (`$until === null`, i.e. checking a new Permanent schedule) only applies the first half — any Temporary candidate that hasn't yet expired still counts as occupying "from now into the unknown future," matching the spirit of the unbounded-Permanent-check fallback used elsewhere.

This also naturally fixes the previously-accepted "expired-but-undeleted Temporary still blocks new scheduling" quirk from item 18 — since an expired candidate's `expires_on < $from` now excludes it. That was never a deliberate feature, just an accepted side effect of the original narrower fix; getting it right here for free is a strict improvement, not a scope change.

Covering tests added to `ScheduleConflictPauseTest`: `test_two_temporary_schedules_with_non_overlapping_date_ranges_do_not_conflict`, `test_two_temporary_schedules_with_overlapping_date_ranges_still_conflict` (regression guard — overlapping windows must still conflict), and `test_an_expired_but_undeleted_temporary_schedule_does_not_block_a_new_schedule`. All verified RED (or, for the overlap regression case, confirmed it already passed unaffected) before the fix.

**Gap 2 — `starts_on`'s validation rule always ran, even for a Permanent submission.** `'starts_on' => ['nullable', 'date', "after_or_equal:{$today}", 'before_or_equal:expires_on']` was unconditional; `before_or_equal:expires_on` requires `expires_on` to be present and parseable, but for a Permanent schedule `expires_on` is never required and is typically absent. If a stale `starts_on` value lingered in the form (the Alpine `x-show` toggle hides the field but never clears its value — e.g. a Manager toggles to Temporary, types a date, then toggles back to Permanent before submitting), validation could fail with a confusing error on a field the Manager no longer sees, blocking an otherwise-valid Permanent schedule creation.

Fix: added `exclude_unless:is_temporary,1` to the front of `starts_on`'s rule list — for a Permanent submission, the field (and its own validation) is skipped entirely regardless of what value was posted, mirroring how `expires_on` is force-nulled after validation for Permanent schedules. Covering test: `test_permanent_schedule_ignores_submitted_starts_on_without_requiring_expires_on` in `ScheduleTemporaryValidationTest`, verified RED before the fix.

**Gap 3 (second follow-up review) — editing an already-Temporary schedule's `expires_on` only checked it against "today," never against the schedule's own (immutable) `starts_on`.** For a schedule whose `starts_on` is still in the future (an advance-prepared substitute not yet in effect), `ScheduleController::update()`'s `expires_on` rule was `['required', 'date', "after_or_equal:{$today}"]` — a Manager could set `expires_on` to any date `>= today`, including one *before* `starts_on`, saving an inverted range (e.g. `starts_on=2026-02-10`, `expires_on=2026-02-05`) that's nonsensical and already "expired" the moment it's saved.

Fix: compute the actual floor for `expires_on` as the *later* of today and the schedule's `starts_on` — `$expiresOnFloor = $schedule->starts_on && $schedule->starts_on->toDateString() > $today ? $schedule->starts_on->toDateString() : $today;` — and use that in the `after_or_equal:` rule instead of the literal `$today`. For a schedule that has already started (`starts_on <= today`, or `null`), this is exactly the prior behavior (floor = today); only a not-yet-started schedule gets the stricter floor. Covering test: `test_update_on_a_future_starting_temporary_schedule_rejects_expires_on_before_starts_on`, verified RED before the fix.

**Gap 4 (third follow-up review) — the operational read paths from item 18 (`notExpiredOn`) checked expiry but never `starts_on`, so a future-dated advance-prepared Temporary schedule displayed and behaved as already active everywhere except `conflictsWith()`.** This was in fact the exact asymmetry item 20 explicitly flagged and deliberately deferred ("a not-yet-started Temporary schedule still displays/counts as active everywhere else") — closed now for full consistency, since it's the same underlying "effective window" concept the rest of this feature is built on.

Fix — two new composable scopes, and all 12 `notExpiredOn()` call sites switched to a new one that combines both:
- **`Schedule::scopeStartedOn(Builder $query, string $date)`**: the `starts_on` mirror of `scopeNotExpiredOn` — keeps Permanent rows unconditionally, and Temporary rows only when `starts_on` is null or `<= $date`.
- **`Schedule::scopeEffectiveOn(Builder $query, string $date)`**: `return $query->startedOn($date)->notExpiredOn($date);` — a schedule is "effective on" a date when it would actually govern that day: a Permanent schedule always; a Temporary schedule only within its own `[starts_on, expires_on]` window. `notExpiredOn()` itself is untouched and still directly tested — `effectiveOn()` composes it rather than duplicating its logic.
- All 12 former `->notExpiredOn($date)` call sites (the 6 weekly-grid eager-loads, the 4 Class Link `has_temporary_schedule` badge subqueries, the 2 P2T-lookup queries) now call `->effectiveOn($date)` instead — same call sites documented in items 18/20, no new files touched.
- The Manager/Vice-Manager schedule index pages are unaffected by this change (as before, they intentionally show every row, including a not-yet-started Temporary, for audit purposes) — the existing "Starts DD/MM/YYYY" line from item 20 already covers that display need there.

Covering tests: 2 new tests in `ScheduleModelTest` (`startedOn`/`effectiveOn` scopes), 2 new tests in `TeachingHistoryP2tLookupTest` (exact-match and fallback paths ignore a not-yet-started substitute), 1 new test in each of the 4 Class Link badge test files, and 1 new test in each of the 6 `*ScheduleActiveStatusTest` files — 15 tests total, all verified RED before the fix (the 2 controllers already touched by earlier P2T/badge work were confirmed to still need the grid-level fix independently, since weekly-grid and badge/P2T live in different queries within the same controller).

**Migration data-safety check on `2026_09_08_000002_replace_is_active_with_pause_and_temporary_fields.php`: confirmed safe, no patch needed.** Raised during the deep production-readiness review: this migration drops `schedules.is_active` outright with no step to carry its value forward into the new `paused_from`/`paused_until` columns — if any real production schedule had ever been toggled `is_active = false` (via the short-lived per-week toggle from commit `88132bf`, superseded by this whole feature), that "off" state would silently vanish the moment this migration runs there, with the schedule reverting to "always on." Confirmed directly with the user: the `is_active` toggle was **never used with real data in production** — safe to run this migration as-is, no data-preserving step required. No code change made; recorded here so this isn't re-investigated as an open risk in a future review pass.

**Fixed: re-pausing (or "Change pause"-ing) a Permanent schedule never re-checked whether an already-created Temporary substitute would end up outside the new window.** A Manager could pause A (Mon 18:00, `2026-09-15`→`2026-09-30`), create Temporary substitute B for the same slot spanning that exact window, then later narrow A's pause to `2026-09-20`→`2026-09-30` via "Change pause" — `pause()` only validated the date-range shape, never re-checked existing Temporary substitutes, so this silently succeeded, leaving A live (not paused) from `09-15`–`09-19` while B was also live — a genuine double-booking that would show on both people's dashboards and could double-count P2T.

Fix: new `Schedule::temporarySubstituteOutsidePauseWindow(Schedule $schedule, string $from, string $until): ?string` — mirrors `conflictsWith()`'s shape (two `teacher_id`/`student_id` branches, same day/time-overlap filter, same descriptive-message style) but checks the *inverse* condition: finds a live (`expires_on` not yet passed) Temporary schedule at the same slot whose own `[starts_on, expires_on]` is **not** fully contained within the proposed `[$from, $until]` (`starts_on` before `$from`, or `expires_on` after `$until`, or `starts_on` null). `ScheduleController::pause()` now calls this right after date-shape validation and before `$schedule->update()`, returning the same 422 JSON error shape as the existing pause/resume guards.

Covering tests added to `SchedulePauseTest`: `test_changing_pause_rejects_when_existing_temporary_would_fall_outside_new_pause_window` (narrowing the window leaves a gap — rejected, original pause untouched) and `test_changing_pause_succeeds_when_existing_temporary_stays_within_the_new_pause_window` (widening the window still fully covers the substitute — succeeds, regression guard). The first verified RED before the fix; the second already passed unaffected.

**Fixed: three end-user-facing Class Link paths still gated on "does any schedule exist for this pair," not "is a schedule currently usable today."** The Class Link Permanent/Temporary *badge* already used `effectiveOn()` (item 23), but the underlying row/content visibility (and, separately, a teacher's authorization to create a link) did not — so a real, joinable `class_link` URL could still render for a pair whose only schedule was a not-yet-started or already-expired-but-undeleted Temporary, or whose only schedule was currently **paused** (a case `effectiveOn()` alone never covered, since pausing is orthogonal to a Temporary's own start/expiry window).

Fix — all three tightened to `effectiveOn($today)->notPausedOn($today)`:
- `Student\LearningHistoryController::dashboard()`'s `classLinks` eager-load: the `whereExists` subquery previously used a raw `selectRaw('1')->from('schedules')` (plain query builder, no access to Eloquent scopes); rewritten to pass an `Schedule::whereColumn(...)->effectiveOn($today)->notPausedOn($today)` Eloquent builder directly to `whereExists()` instead of a closure, so the model scopes are usable.
- `Teacher\TeachingHistoryController::dashboard()`'s `$studentIds` (drives which students appear in the teacher's own Class Links table): added the same two scope calls before `->distinct()->pluck('student_id')`.
- `Teacher\ClassLinkController::store()`'s authorization check (`abort_unless(...->exists(), 403)`): same two scopes added — a teacher can no longer create/update a class link for a student whose only schedule with them isn't currently effective and unpaused.

Manager/Vice-Manager's own Class Link index pages and the Manager schedule index are deliberately **not** touched by this fix (same rationale as items 18/20/23: those are admin/audit views that should keep showing everything, including stale or paused rows).

A pre-existing, unrelated latent bug was also fixed in passing while touching `ClassLinkController::store()`: `$data['class_id']` and `$data['class_link']` were read directly instead of with `?? null`, so submitting the form with either field omitted (both are `nullable`) threw an undefined-array-key error — only `expires_on` had the `?? null` guard. Both now match.

Covering tests: new files `tests/Feature/Student/DashboardClassLinkVisibilityTest.php` (4 tests: normal case still shows; not-started-yet, expired-undeleted, and paused all hide the link content) and `tests/Feature/Teacher/DashboardClassLinkVisibilityTest.php` (3 tests: normal case; not-started-yet and paused both hide the student's Class Links row), plus new `tests/Feature/Teacher/ClassLinkAuthorizationTest.php` (3 tests: normal case succeeds; not-started-yet and paused are both rejected with 403). All verified RED before their respective fixes.

**Fixed: the same "any schedule ever existed" gap in Class Link also existed in Teaching History logging itself.** `TeachingHistoryController::store()`/`update()`'s `student_id` rule was `Rule::exists('schedules', 'student_id')->where('teacher_id', $teacher->id)` — same class of gap as the Class Link one just fixed above: any schedule row, regardless of whether it's usable *on the taught date*, authorized logging a lesson for that student. A teacher could log a session for a student whose only schedule hadn't started yet, had already expired (undeleted), or was paused on the taught date — previously this silently succeeded with `p2t_amount = null` (since the P2T lookup itself already correctly excluded such a schedule from supplying a rate); now it's rejected outright, since there was never a valid teaching arrangement for that date in the first place.

Fix: after the existing `$request->validate($rules)` call in both `store()` and `update()`, added an explicit check: `Schedule::where('teacher_id', ...)->where('student_id', $data['student_id'])->effectiveOn($data['taught_date'])->notPausedOn($data['taught_date'])->exists()`; if false, returns `back()->withInput()->withErrors(['student_id' => 'This student does not have an active schedule with you on the taught date.'])` before any conflict-check or persistence happens.

This tightening **superseded 4 pre-existing tests** in `TeachingHistoryP2tLookupTest` whose whole scenario was "the only schedule for this pair is ineffective on the taught date" (2 already-expired-relative-to-taught_date cases, 2 not-yet-started cases) — under the old rule these succeeded with a null rate; under the new rule there's no usable schedule at all, so they're correctly rejected instead. All 4 were renamed and their assertions changed from `assertRedirect(...) + assertNull($history->p2t_amount)` to `assertSessionHasErrors('student_id') + assertDatabaseCount('teaching_histories', 0)` — this is a deliberate strengthening of already-covered behavior, not a weakening: a "late log" of a lesson that was genuinely valid *at the time it was taught* (schedule effective on `taught_date`, even if paused/expired by the time it's entered) still works exactly as before (unaffected — see the existing `test_logging_a_late_entry_still_finds_p2t_even_if_the_schedule_is_paused_as_of_today`, still green, since that scenario's `taught_date` *was* within the schedule's effective/unpaused window).

Covering tests: new file `tests/Feature/Teacher/TeachingHistoryUsableScheduleTest.php` (5 tests: normal case allowed; not-started-yet, expired-undeleted, and paused-on-taught-date all rejected on `store()`; one parity test confirming `update()` enforces the same rule). All verified RED before the fix.

**Follow-up review found 3 Low-severity gaps around the fixes above — all fixed.**

1. **Teacher's own `index()`/`create()`/`edit()` student dropdowns still listed students via bare schedule existence, so a teacher could pick a student in the UI only to have `store()`/`update()` reject it — confusing, though never a data-integrity issue.** Fixed each to match its actual purpose: `create()` (logging a *new* lesson) now lists only `Student::whereHas('schedules', ...->effectiveOn($today)->notPausedOn($today))` — the same standard the submission itself enforces. `edit()` uses the same filter but **or**s in the history's own `student_id`, so editing an old record never makes its current student vanish from the dropdown. `index()`'s filter dropdown is conceptually different — it's "which students have I logged history for," not "who can I log for today" — so it was changed to `whereHas('teachingHistories', ...)` instead, decoupled from live schedule state entirely (a student's past logged sessions remain filterable forever, matching how the history rows themselves are permanent regardless of schedule changes). Covered by 8 new tests in `tests/Feature/Teacher/TeachingHistoryStudentOptionsTest.php`, all verified RED first (the `index()` test needed a schedule-aware, string-exact assertion — `"{name} ({student_id})"` — since the *history table itself* also renders the student's bare name, which would otherwise make the dropdown-specific assertion pass for the wrong reason).

2. **Manager/Vice-Manager Class Link index rows with no currently-effective schedule showed no badge at all — a "blank" that didn't say whether the row was stale data or something else.** Consistent with the established admin/audit-view philosophy (never hide rows — items 18/20/23), added a third badge state: when neither `has_permanent_schedule` nor `has_temporary_schedule` is true, show an orange "No active schedule" badge instead of nothing. Covered by 3 new tests (2 in `Manager\ClassLinkIndexTypeTest`, 1 in `ViceManager\ClassLinkIndexTypeTest`), verified RED first.

3. **Test coverage gap: `update()`'s new usable-schedule check only had a "not-started-yet" test, not "expired" or "paused" — a future refactor could silently regress either without any test catching it.** Added `test_update_rejects_a_student_whose_only_schedule_is_expired_but_undeleted` and `test_update_rejects_a_student_whose_only_schedule_is_paused_on_the_taught_date` to `TeachingHistoryUsableScheduleTest` — both passed immediately (no code change needed, since `update()` already shared the exact same check as `store()`), closing the coverage gap without changing behavior.
