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
