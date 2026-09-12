# Schedule Pause Window & Temporary Substitute Schedules Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the per-week `is_active` toggle (shipped in commit `88132bf`) with a date-range "pause window" (`paused_from`/`paused_until`) and a bounded-lifetime "Temporary" schedule type (`is_temporary` + `expires_on`), so a Manager can free up a slot for a substitute teacher/student for an arbitrary period and never has to remember to manually revert it — a daily job resolves both automatically.

**Architecture:** Four new nullable columns on `schedules` replace `is_active`. "Paused today" is computed on read (`Schedule::isPausedToday()`), never stored as a flag. `checkConflict()` excludes paused-today schedules from overlap checks — that is what actually frees a slot. A daily (not weekly) Artisan command clears expired pauses and deletes expired Temporary schedules.

**Tech Stack:** Laravel 13 (PHP 8.3), Blade + Alpine.js (no SPA framework), MySQL, PHPUnit/Pest feature tests with `RefreshDatabase` + sqlite in-memory, run via `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test` (local PHP has a broken icu4c library — always use the `php` docker service, never bare `php artisan test`).

**Spec:** `docs/superpowers/specs/2026-09-08-schedule-pause-and-substitute-design.md`

## Global Constraints

- One pause window per schedule at a time (`paused_from`/`paused_until` are plain columns, not a child table) — setting a new pause overwrites any existing one.
- Temporary (`is_temporary = true`) always requires `expires_on`; Permanent must have `expires_on = null`.
- Conflict-check exclusion is "as of today" only — no interval-overlap math against other schedules' future windows.
- Daily job at 00:00 `Asia/Ho_Chi_Minh` (was weekly Monday-only).
- `teaching_histories` has no FK to `schedules` — deleting an expired Temporary schedule never touches already-logged history rows.
- A Temporary schedule is active from the moment it's created; there is no future-dated "start" field.
- Every task must introduce no *new* regressions beyond the specific, already-called-out pending failures noted in that task's own verification step (`is_active`-dependent tests fail until Tasks 4/7 replace them) — the full suite is fully green only from the end of Task 7 onward.

---

### Task 1: Migration + `Schedule` model (`is_temporary`, `expires_on`, `paused_from`, `paused_until`)

**Files:**
- Create: `database/migrations/2026_09_08_000002_replace_is_active_with_pause_and_temporary_fields.php`
- Modify: `app/Models/Schedule.php`
- Test: `tests/Feature/ScheduleModelTest.php`

**Interfaces:**
- Produces: `Schedule::isPausedToday(): bool`, `Schedule::scopeNotPausedToday(Builder $query): Builder` (usable as `Schedule::notPausedToday()`), fillable/cast fields `is_temporary` (bool), `expires_on`/`paused_from`/`paused_until` (Carbon date, nullable).

- [ ] **Step 1: Write the failing tests**

```php
<?php
// tests/Feature/ScheduleModelTest.php

namespace Tests\Feature;

use App\Models\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScheduleModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_is_paused_today_is_false_when_no_pause_set(): void
    {
        $schedule = Schedule::factory()->create(['paused_from' => null, 'paused_until' => null]);

        $this->assertFalse($schedule->isPausedToday());
    }

    public function test_is_paused_today_is_true_when_today_is_within_pause_window(): void
    {
        $schedule = Schedule::factory()->create([
            'paused_from' => now()->subDay()->toDateString(),
            'paused_until' => now()->addDay()->toDateString(),
        ]);

        $this->assertTrue($schedule->isPausedToday());
    }

    public function test_is_paused_today_is_false_when_pause_window_is_in_the_past(): void
    {
        $schedule = Schedule::factory()->create([
            'paused_from' => now()->subDays(10)->toDateString(),
            'paused_until' => now()->subDay()->toDateString(),
        ]);

        $this->assertFalse($schedule->isPausedToday());
    }

    public function test_is_paused_today_is_false_when_pause_window_is_in_the_future(): void
    {
        $schedule = Schedule::factory()->create([
            'paused_from' => now()->addDay()->toDateString(),
            'paused_until' => now()->addDays(10)->toDateString(),
        ]);

        $this->assertFalse($schedule->isPausedToday());
    }

    public function test_not_paused_today_scope_excludes_currently_paused_schedules(): void
    {
        $paused = Schedule::factory()->create([
            'paused_from' => now()->subDay()->toDateString(),
            'paused_until' => now()->addDay()->toDateString(),
        ]);
        $notPaused = Schedule::factory()->create(['paused_from' => null, 'paused_until' => null]);

        $ids = Schedule::notPausedToday()->pluck('id');

        $this->assertFalse($ids->contains($paused->id));
        $this->assertTrue($ids->contains($notPaused->id));
    }

    public function test_new_schedule_defaults_to_permanent_and_not_paused(): void
    {
        $schedule = Schedule::factory()->create();

        $this->assertFalse($schedule->fresh()->is_temporary);
        $this->assertNull($schedule->fresh()->expires_on);
        $this->assertFalse($schedule->fresh()->isPausedToday());
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test --filter ScheduleModelTest`
Expected: FAIL with `SQLSTATE[HY000]: General error: 1 table schedules has no column named paused_from` (or similar — the columns/method don't exist yet).

- [ ] **Step 3: Write the migration**

```php
<?php
// database/migrations/2026_09_08_000002_replace_is_active_with_pause_and_temporary_fields.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedules', function (Blueprint $table) {
            $table->dropColumn('is_active');
            $table->boolean('is_temporary')->default(false)->after('default_p2t_amount');
            $table->date('expires_on')->nullable()->after('is_temporary');
            $table->date('paused_from')->nullable()->after('expires_on');
            $table->date('paused_until')->nullable()->after('paused_from');
        });
    }

    public function down(): void
    {
        Schema::table('schedules', function (Blueprint $table) {
            $table->dropColumn(['is_temporary', 'expires_on', 'paused_from', 'paused_until']);
            $table->boolean('is_active')->default(true)->after('default_p2t_amount');
        });
    }
};
```

- [ ] **Step 4: Update the model**

```php
<?php
// app/Models/Schedule.php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Schedule extends Model
{
    use HasFactory;
    protected $fillable = [
        'teacher_id',
        'student_id',
        'day_of_week',
        'start_time',
        'end_time',
        'default_p2t_amount',
        'is_temporary',
        'expires_on',
        'paused_from',
        'paused_until',
    ];

    protected $casts = [
        'is_temporary' => 'boolean',
        'expires_on' => 'date',
        'paused_from' => 'date',
        'paused_until' => 'date',
    ];

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function isPausedToday(): bool
    {
        if (! $this->paused_from || ! $this->paused_until) {
            return false;
        }

        $today = now()->toDateString();

        return $today >= $this->paused_from->toDateString() && $today <= $this->paused_until->toDateString();
    }

    public function scopeNotPausedToday(Builder $query): Builder
    {
        $today = now()->toDateString();

        return $query->where(function (Builder $q) use ($today) {
            $q->whereNull('paused_from')
                ->orWhereNull('paused_until')
                ->orWhere('paused_until', '<', $today)
                ->orWhere('paused_from', '>', $today);
        });
    }
}
```

- [ ] **Step 5: Run migration and tests, verify pass**

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan migrate`
Expected: `2026_09_08_000002_replace_is_active_with_pause_and_temporary_fields ... DONE`

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test --filter ScheduleModelTest`
Expected: PASS (6 tests)

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test`
Expected: all previously-passing tests still pass EXCEPT `ScheduleToggleActiveTest`, `ResetScheduleActiveStatusTest`, and the six `*ScheduleActiveStatusTest` display tests, which now fail (they reference the dropped `is_active` column) — this is expected; Tasks 2, 4, and 7 replace them. Confirm no *other* test regressed.

- [ ] **Step 6: Commit**

```bash
git add database/migrations/2026_09_08_000002_replace_is_active_with_pause_and_temporary_fields.php app/Models/Schedule.php tests/Feature/ScheduleModelTest.php
git commit -m "feat: replace schedule is_active flag with pause window + temporary fields"
```

---

### Task 2: Pause/Resume actions + conflict-check exclusion

**Files:**
- Modify: `app/Http/Controllers/Manager/ScheduleController.php`
- Modify: `routes/web.php`
- Delete: `app/Http/Controllers/Manager/ScheduleController.php`'s old `toggleActive()` method (removed as part of the modify above)
- Delete: `tests/Feature/Manager/ScheduleToggleActiveTest.php`
- Test: `tests/Feature/Manager/SchedulePauseTest.php`
- Test: `tests/Feature/Manager/ScheduleConflictPauseTest.php`

**Interfaces:**
- Consumes: `Schedule::notPausedToday()` scope, `Schedule::isPausedToday()` (Task 1).
- Produces: routes `manager.schedules.pause` (PATCH `schedules/{schedule}/pause`), `manager.schedules.resume` (PATCH `schedules/{schedule}/resume`); `ScheduleController::pause()` returns JSON `{paused_from, paused_until}`; `ScheduleController::resume()` returns JSON `{paused: false}`.

- [ ] **Step 1: Delete the old toggle-active test**

```bash
rm tests/Feature/Manager/ScheduleToggleActiveTest.php
```

- [ ] **Step 2: Write the failing tests**

```php
<?php
// tests/Feature/Manager/SchedulePauseTest.php

namespace Tests\Feature\Manager;

use App\Models\Schedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SchedulePauseTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_pause_a_schedule_for_a_date_range(): void
    {
        $manager = User::factory()->manager()->create();
        $schedule = Schedule::factory()->create();

        $response = $this->actingAs($manager)->patch(route('manager.schedules.pause', $schedule), [
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDays(9)->toDateString(),
        ]);

        $response->assertOk();
        $fresh = $schedule->fresh();
        $this->assertSame(now()->toDateString(), $fresh->paused_from->toDateString());
        $this->assertSame(now()->addDays(9)->toDateString(), $fresh->paused_until->toDateString());
        $this->assertTrue($fresh->isPausedToday());
    }

    public function test_pause_rejects_until_date_before_from_date(): void
    {
        $manager = User::factory()->manager()->create();
        $schedule = Schedule::factory()->create();

        $response = $this->actingAs($manager)->patchJson(route('manager.schedules.pause', $schedule), [
            'paused_from' => now()->addDays(5)->toDateString(),
            'paused_until' => now()->addDays(1)->toDateString(),
        ]);

        $response->assertUnprocessable();
        $this->assertNull($schedule->fresh()->paused_from);
    }

    public function test_pause_rejects_a_past_start_date(): void
    {
        $manager = User::factory()->manager()->create();
        $schedule = Schedule::factory()->create();

        $response = $this->actingAs($manager)->patchJson(route('manager.schedules.pause', $schedule), [
            'paused_from' => now()->subDay()->toDateString(),
            'paused_until' => now()->addDay()->toDateString(),
        ]);

        $response->assertUnprocessable();
    }

    public function test_manager_can_resume_a_paused_schedule_early(): void
    {
        $manager = User::factory()->manager()->create();
        $schedule = Schedule::factory()->create([
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDays(9)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->patch(route('manager.schedules.resume', $schedule));

        $response->assertOk();
        $fresh = $schedule->fresh();
        $this->assertNull($fresh->paused_from);
        $this->assertNull($fresh->paused_until);
    }

    public function test_vice_manager_cannot_pause_a_schedule(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $schedule = Schedule::factory()->create();

        $response = $this->actingAs($viceManager)->patch(route('manager.schedules.pause', $schedule), [
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDay()->toDateString(),
        ]);

        $response->assertForbidden();
    }

    public function test_vice_manager_cannot_resume_a_schedule(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $schedule = Schedule::factory()->create();

        $response = $this->actingAs($viceManager)->patch(route('manager.schedules.resume', $schedule));

        $response->assertForbidden();
    }
}
```

```php
<?php
// tests/Feature/Manager/ScheduleConflictPauseTest.php

namespace Tests\Feature\Manager;

use App\Models\Schedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScheduleConflictPauseTest extends TestCase
{
    use RefreshDatabase;

    public function test_creating_an_overlapping_schedule_fails_when_original_is_not_paused(): void
    {
        $manager = User::factory()->manager()->create();
        $original = Schedule::factory()->create([
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
        ]);

        $response = $this->actingAs($manager)->post(route('manager.schedules.store'), [
            'teacher_id' => \App\Models\Teacher::factory()->create()->id,
            'student_id' => $original->student_id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'is_temporary' => '0',
        ]);

        $response->assertSessionHasErrors('start_time');
        $this->assertDatabaseCount('schedules', 1);
    }

    public function test_creating_an_overlapping_schedule_succeeds_when_original_is_paused_today(): void
    {
        $manager = User::factory()->manager()->create();
        $original = Schedule::factory()->create([
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDays(9)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->post(route('manager.schedules.store'), [
            'teacher_id' => \App\Models\Teacher::factory()->create()->id,
            'student_id' => $original->student_id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'is_temporary' => '1',
            'expires_on' => now()->addDays(9)->toDateString(),
        ]);

        $response->assertRedirect(route('manager.schedules.index'));
        $this->assertDatabaseCount('schedules', 2);
    }

    public function test_creating_an_overlapping_schedule_fails_when_original_pause_is_in_the_future(): void
    {
        $manager = User::factory()->manager()->create();
        $original = Schedule::factory()->create([
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'paused_from' => now()->addDays(5)->toDateString(),
            'paused_until' => now()->addDays(9)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->post(route('manager.schedules.store'), [
            'teacher_id' => \App\Models\Teacher::factory()->create()->id,
            'student_id' => $original->student_id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'is_temporary' => '0',
        ]);

        $response->assertSessionHasErrors('start_time');
        $this->assertDatabaseCount('schedules', 1);
    }
}
```

- [ ] **Step 3: Run tests to verify they fail**

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test --filter "SchedulePauseTest|ScheduleConflictPauseTest"`
Expected: FAIL — `pause`/`resume` routes don't exist yet (404s), and `is_temporary` isn't yet a valid `store` field.

- [ ] **Step 4: Update the controller**

In `app/Http/Controllers/Manager/ScheduleController.php`, replace the `toggleActive` method and update `checkConflict`:

```php
    public function pause(Request $request, Schedule $schedule): JsonResponse
    {
        $data = $request->validate([
            'paused_from' => ['required', 'date', 'after_or_equal:today'],
            'paused_until' => ['required', 'date', 'after_or_equal:paused_from'],
        ]);

        $schedule->update($data);

        return response()->json([
            'paused_from' => $schedule->paused_from->toDateString(),
            'paused_until' => $schedule->paused_until->toDateString(),
        ]);
    }

    public function resume(Schedule $schedule): JsonResponse
    {
        $schedule->update(['paused_from' => null, 'paused_until' => null]);

        return response()->json(['paused' => false]);
    }
```

(replaces the old `toggleActive(Schedule $schedule): JsonResponse` method in the same spot)

```php
    private function checkConflict(array $data, ?int $excludeId = null): ?string
    {
        $base = fn(string $col, mixed $val) => Schedule::where($col, $val)
            ->where('day_of_week', $data['day_of_week'])
            ->where('start_time', '<', $data['end_time'])
            ->where('end_time', '>', $data['start_time'])
            ->notPausedToday()
            ->when($excludeId, fn($q) => $q->where('id', '!=', $excludeId));

        if ($base('teacher_id', $data['teacher_id'])->exists()) {
            return 'This teacher already has a schedule that overlaps this time slot on this day.';
        }

        if ($base('student_id', $data['student_id'])->exists()) {
            return 'This student already has a schedule that overlaps this time slot on this day.';
        }

        return null;
    }
```

- [ ] **Step 5: Update routes**

In `routes/web.php`, replace:
```php
        Route::patch('schedules/{schedule}/toggle-active', [ScheduleController::class, 'toggleActive'])->name('schedules.toggle-active');
```
with:
```php
        Route::patch('schedules/{schedule}/pause', [ScheduleController::class, 'pause'])->name('schedules.pause');
        Route::patch('schedules/{schedule}/resume', [ScheduleController::class, 'resume'])->name('schedules.resume');
```

Note: `test_creating_an_overlapping_schedule_succeeds_when_original_is_paused_today` and both `test_creating_an_overlapping_schedule_fails_*` tests in Step 2 post `is_temporary` to `store` — that field isn't validated yet until Task 3. For this task, temporarily confirm these three tests pass once `is_temporary`/`expires_on` are simply ignored (not yet in the validated fieldset, so Laravel drops them silently) — re-run them again after Task 3 lands to confirm they still pass with the new validation in place.

- [ ] **Step 6: Run tests, verify pass**

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test --filter "SchedulePauseTest|ScheduleConflictPauseTest"`
Expected: PASS (9 tests)

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test`
Expected: same pre-existing failures as end of Task 1 (the display tests + `ResetScheduleActiveStatusTest`, not yet fixed), no new regressions.

- [ ] **Step 7: Commit**

```bash
git add app/Http/Controllers/Manager/ScheduleController.php routes/web.php tests/Feature/Manager/SchedulePauseTest.php tests/Feature/Manager/ScheduleConflictPauseTest.php
git rm tests/Feature/Manager/ScheduleToggleActiveTest.php
git commit -m "feat: replace schedule active toggle with pause/resume date ranges"
```

---

### Task 3: Temporary type validation on create/update

**Files:**
- Modify: `app/Http/Controllers/Manager/ScheduleController.php` (`store`, `update`)
- Test: `tests/Feature/Manager/ScheduleTemporaryValidationTest.php`

**Interfaces:**
- Consumes: `is_temporary`/`expires_on` fillable on `Schedule` (Task 1).
- Produces: `store`/`update` accept `is_temporary` (required boolean) and `expires_on` (required when temporary, must be a valid date `>= today`).

- [ ] **Step 1: Write the failing tests**

```php
<?php
// tests/Feature/Manager/ScheduleTemporaryValidationTest.php

namespace Tests\Feature\Manager;

use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScheduleTemporaryValidationTest extends TestCase
{
    use RefreshDatabase;

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'teacher_id' => Teacher::factory()->create()->id,
            'student_id' => Student::factory()->create()->id,
            'day_of_week' => 'tue',
            'start_time' => '19:00',
            'end_time' => '19:25',
            'is_temporary' => '0',
        ], $overrides);
    }

    public function test_temporary_schedule_requires_expires_on(): void
    {
        $manager = User::factory()->manager()->create();

        $response = $this->actingAs($manager)->post(
            route('manager.schedules.store'),
            $this->validPayload(['is_temporary' => '1'])
        );

        $response->assertSessionHasErrors('expires_on');
        $this->assertDatabaseCount('schedules', 0);
    }

    public function test_temporary_schedule_with_expires_on_is_created(): void
    {
        $manager = User::factory()->manager()->create();

        $response = $this->actingAs($manager)->post(
            route('manager.schedules.store'),
            $this->validPayload(['is_temporary' => '1', 'expires_on' => now()->addDays(14)->toDateString()])
        );

        $response->assertRedirect(route('manager.schedules.index'));
        $schedule = \App\Models\Schedule::sole();
        $this->assertTrue($schedule->is_temporary);
        $this->assertSame(now()->addDays(14)->toDateString(), $schedule->expires_on->toDateString());
    }

    public function test_temporary_schedule_rejects_a_past_expires_on(): void
    {
        $manager = User::factory()->manager()->create();

        $response = $this->actingAs($manager)->post(
            route('manager.schedules.store'),
            $this->validPayload(['is_temporary' => '1', 'expires_on' => now()->subDay()->toDateString()])
        );

        $response->assertSessionHasErrors('expires_on');
    }

    public function test_permanent_schedule_ignores_any_submitted_expires_on(): void
    {
        $manager = User::factory()->manager()->create();

        $response = $this->actingAs($manager)->post(
            route('manager.schedules.store'),
            $this->validPayload(['is_temporary' => '0', 'expires_on' => now()->addDays(14)->toDateString()])
        );

        $response->assertRedirect(route('manager.schedules.index'));
        $schedule = \App\Models\Schedule::sole();
        $this->assertFalse($schedule->is_temporary);
        $this->assertNull($schedule->expires_on);
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test --filter ScheduleTemporaryValidationTest`
Expected: FAIL — `is_temporary`/`expires_on` aren't validated or persisted yet (`assertSessionHasErrors('expires_on')` fails because no error is raised; the "permanent ignores expires_on" test fails because `expires_on` isn't in `$fillable`-driven mass update — actually it now IS in `$fillable` from Task 1, so this second one may pass by accident before the explicit-null step below is added; keep the assertion, it will hold once Step 3 adds the explicit nulling for non-temporary).

- [ ] **Step 3: Update `store` and `update`**

In `app/Http/Controllers/Manager/ScheduleController.php`, change the validation array in both `store()` and `update()` from:
```php
        $data = $request->validate([
            'teacher_id'  => ['required', 'exists:teachers,id'],
            'student_id'  => ['required', 'exists:students,id'],
            'day_of_week' => ['required', 'in:mon,tue,wed,thu,fri,sat,sun'],
            'start_time'  => ['required', 'date_format:H:i'],
            'end_time'    => ['required', 'date_format:H:i', 'after:start_time'],
            'default_p2t_amount' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);
```
to:
```php
        $data = $request->validate([
            'teacher_id'  => ['required', 'exists:teachers,id'],
            'student_id'  => ['required', 'exists:students,id'],
            'day_of_week' => ['required', 'in:mon,tue,wed,thu,fri,sat,sun'],
            'start_time'  => ['required', 'date_format:H:i'],
            'end_time'    => ['required', 'date_format:H:i', 'after:start_time'],
            'default_p2t_amount' => ['nullable', 'integer', 'min:0', 'max:999'],
            'is_temporary' => ['required', 'boolean'],
            'expires_on'  => ['required_if:is_temporary,1', 'nullable', 'date', 'after_or_equal:today'],
        ]);

        if (! $data['is_temporary']) {
            $data['expires_on'] = null;
        }
```
(identical block in both `store()` and `update()` — apply the same edit twice.)

- [ ] **Step 4: Run tests, verify pass**

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test --filter "ScheduleTemporaryValidationTest|SchedulePauseTest|ScheduleConflictPauseTest"`
Expected: PASS (all)

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test`
Expected: no new regressions vs. end of Task 2.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/Manager/ScheduleController.php tests/Feature/Manager/ScheduleTemporaryValidationTest.php
git commit -m "feat: validate is_temporary/expires_on when creating or editing a schedule"
```

---

### Task 4: Daily maintenance command (replaces weekly reset)

**Files:**
- Create: `app/Console/Commands/ProcessScheduleMaintenance.php`
- Delete: `app/Console/Commands/ResetScheduleActiveStatus.php`
- Delete: `tests/Feature/Console/ResetScheduleActiveStatusTest.php`
- Test: `tests/Feature/Console/ProcessScheduleMaintenanceTest.php`
- Modify: `bootstrap/app.php`

**Interfaces:**
- Consumes: `paused_until`, `is_temporary`, `expires_on` columns (Task 1).
- Produces: Artisan command `schedules:process-maintenance`.

- [ ] **Step 1: Delete the old command and its test**

```bash
rm app/Console/Commands/ResetScheduleActiveStatus.php
rm tests/Feature/Console/ResetScheduleActiveStatusTest.php
```

- [ ] **Step 2: Write the failing test**

```php
<?php
// tests/Feature/Console/ProcessScheduleMaintenanceTest.php

namespace Tests\Feature\Console;

use App\Models\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProcessScheduleMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_clears_a_pause_whose_end_date_has_passed(): void
    {
        $schedule = Schedule::factory()->create([
            'paused_from' => now()->subDays(10)->toDateString(),
            'paused_until' => now()->subDay()->toDateString(),
        ]);

        $this->artisan('schedules:process-maintenance')->assertExitCode(0);

        $fresh = $schedule->fresh();
        $this->assertNull($fresh->paused_from);
        $this->assertNull($fresh->paused_until);
    }

    public function test_leaves_a_pause_whose_end_date_is_today_or_future_untouched(): void
    {
        $schedule = Schedule::factory()->create([
            'paused_from' => now()->subDay()->toDateString(),
            'paused_until' => now()->toDateString(),
        ]);

        $this->artisan('schedules:process-maintenance')->assertExitCode(0);

        $fresh = $schedule->fresh();
        $this->assertNotNull($fresh->paused_from);
        $this->assertNotNull($fresh->paused_until);
    }

    public function test_deletes_a_temporary_schedule_whose_expiry_has_passed(): void
    {
        $schedule = Schedule::factory()->create([
            'is_temporary' => true,
            'expires_on' => now()->subDay()->toDateString(),
        ]);

        $this->artisan('schedules:process-maintenance')->assertExitCode(0);

        $this->assertModelMissing($schedule);
    }

    public function test_leaves_a_permanent_schedule_untouched(): void
    {
        $schedule = Schedule::factory()->create(['is_temporary' => false]);

        $this->artisan('schedules:process-maintenance')->assertExitCode(0);

        $this->assertModelExists($schedule);
    }

    public function test_leaves_a_not_yet_expired_temporary_schedule_untouched(): void
    {
        $schedule = Schedule::factory()->create([
            'is_temporary' => true,
            'expires_on' => now()->addDay()->toDateString(),
        ]);

        $this->artisan('schedules:process-maintenance')->assertExitCode(0);

        $this->assertModelExists($schedule);
    }
}
```

- [ ] **Step 3: Run test to verify it fails**

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test --filter ProcessScheduleMaintenanceTest`
Expected: FAIL — `Command "schedules:process-maintenance" is not defined.`

- [ ] **Step 4: Write the command**

```php
<?php
// app/Console/Commands/ProcessScheduleMaintenance.php

namespace App\Console\Commands;

use App\Models\Schedule;
use Illuminate\Console\Command;

class ProcessScheduleMaintenance extends Command
{
    protected $signature = 'schedules:process-maintenance';

    protected $description = 'Reactivate schedules whose pause window has ended and delete temporary schedules that have expired';

    public function handle(): int
    {
        $today = now()->toDateString();

        $resumed = Schedule::whereNotNull('paused_until')
            ->where('paused_until', '<', $today)
            ->update(['paused_from' => null, 'paused_until' => null]);

        $deleted = Schedule::where('is_temporary', true)
            ->whereNotNull('expires_on')
            ->where('expires_on', '<', $today)
            ->delete();

        $this->info("Resumed {$resumed} schedule(s), deleted {$deleted} expired temporary schedule(s).");

        return self::SUCCESS;
    }
}
```

- [ ] **Step 5: Update `bootstrap/app.php`**

Replace:
```php
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('schedules:reset-active')
            ->weeklyOn(1, '00:00')
            ->timezone('Asia/Ho_Chi_Minh');
    })
```
with:
```php
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('schedules:process-maintenance')
            ->dailyAt('00:00')
            ->timezone('Asia/Ho_Chi_Minh');
    })
```

- [ ] **Step 6: Run tests, verify pass**

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test --filter ProcessScheduleMaintenanceTest`
Expected: PASS (5 tests)

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan schedule:list`
Expected: shows `schedules:process-maintenance` with a cron expression matching daily midnight ICT (`0 17 * * *` in server UTC time), "Next Due" within 24h.

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test`
Expected: no regressions vs. end of Task 3 (the six display tests are still the only remaining known failures, fixed in Task 7).

- [ ] **Step 7: Commit**

```bash
git add app/Console/Commands/ProcessScheduleMaintenance.php tests/Feature/Console/ProcessScheduleMaintenanceTest.php bootstrap/app.php
git rm app/Console/Commands/ResetScheduleActiveStatus.php tests/Feature/Console/ResetScheduleActiveStatusTest.php
git commit -m "feat: run schedule pause/expiry maintenance daily instead of weekly"
```

---

### Task 5: Create/Edit form UI — Permanent/Temporary type + expiry date

**Files:**
- Modify: `resources/views/manager/schedules/create.blade.php`
- Modify: `resources/views/manager/schedules/edit.blade.php`
- Test: `tests/Feature/Manager/ScheduleFormTypeFieldsTest.php`

**Interfaces:**
- Consumes: `is_temporary`/`expires_on` validation from Task 3 (form fields must post those names).

- [ ] **Step 1: Write the failing tests**

```php
<?php
// tests/Feature/Manager/ScheduleFormTypeFieldsTest.php

namespace Tests\Feature\Manager;

use App\Models\Schedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScheduleFormTypeFieldsTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_form_has_type_and_expiry_fields(): void
    {
        $manager = User::factory()->manager()->create();

        $response = $this->actingAs($manager)->get(route('manager.schedules.create'));

        $response->assertOk();
        $response->assertSee('name="is_temporary"', false);
        $response->assertSee('name="expires_on"', false);
    }

    public function test_edit_form_preselects_temporary_type_and_expiry_value(): void
    {
        $manager = User::factory()->manager()->create();
        $schedule = Schedule::factory()->create([
            'is_temporary' => true,
            'expires_on' => now()->addDays(20)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->get(route('manager.schedules.edit', $schedule));

        $response->assertOk();
        $response->assertSee(now()->addDays(20)->toDateString());
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test --filter ScheduleFormTypeFieldsTest`
Expected: FAIL — neither field exists in the current form.

- [ ] **Step 3: Update `create.blade.php`**

Insert this block right after the closing `</div>` of the `{{-- P2T --}}` section (before `{{-- Day of Week --}}`):

```blade
                {{-- Type --}}
                <div class="space-y-xs" x-data="{ isTemporary: {{ old('is_temporary') === '1' ? 'true' : 'false' }} }">
                    <label class="block text-label-md font-semibold text-on-surface">Type</label>
                    <div class="flex items-center gap-lg">
                        <label class="inline-flex items-center gap-xs cursor-pointer">
                            <input type="radio" name="is_temporary" value="0"
                                   {{ old('is_temporary', '0') !== '1' ? 'checked' : '' }}
                                   @change="isTemporary = false">
                            <span class="text-body-sm text-on-surface">Permanent</span>
                        </label>
                        <label class="inline-flex items-center gap-xs cursor-pointer">
                            <input type="radio" name="is_temporary" value="1"
                                   {{ old('is_temporary') === '1' ? 'checked' : '' }}
                                   @change="isTemporary = true">
                            <span class="text-body-sm text-on-surface">Temporary</span>
                        </label>
                    </div>
                    @error('is_temporary')
                        <p class="text-label-sm text-error">{{ $message }}</p>
                    @enderror

                    <div x-show="isTemporary" x-cloak class="pt-sm space-y-xs">
                        <label for="expires_on" class="block text-label-md font-semibold text-on-surface">Expires On</label>
                        <input id="expires_on" name="expires_on" type="date"
                               value="{{ old('expires_on') }}"
                               class="w-full border border-outline-variant rounded-lg px-md py-sm focus:border-primary focus:ring-1 focus:ring-primary/20 outline-none transition-all text-body-sm text-on-surface bg-surface-container-lowest">
                        @error('expires_on')
                            <p class="text-label-sm text-error">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

```

- [ ] **Step 4: Update `edit.blade.php`**

Insert the same block (same location — right after the `{{-- P2T --}}` section, before `{{-- Day of Week --}}`), with pre-fill from `$schedule`:

```blade
                {{-- Type --}}
                <div class="space-y-xs" x-data="{ isTemporary: {{ old('is_temporary', $schedule->is_temporary ? '1' : '0') === '1' ? 'true' : 'false' }} }">
                    <label class="block text-label-md font-semibold text-on-surface">Type</label>
                    <div class="flex items-center gap-lg">
                        <label class="inline-flex items-center gap-xs cursor-pointer">
                            <input type="radio" name="is_temporary" value="0"
                                   {{ old('is_temporary', $schedule->is_temporary ? '1' : '0') !== '1' ? 'checked' : '' }}
                                   @change="isTemporary = false">
                            <span class="text-body-sm text-on-surface">Permanent</span>
                        </label>
                        <label class="inline-flex items-center gap-xs cursor-pointer">
                            <input type="radio" name="is_temporary" value="1"
                                   {{ old('is_temporary', $schedule->is_temporary ? '1' : '0') === '1' ? 'checked' : '' }}
                                   @change="isTemporary = true">
                            <span class="text-body-sm text-on-surface">Temporary</span>
                        </label>
                    </div>
                    @error('is_temporary')
                        <p class="text-label-sm text-error">{{ $message }}</p>
                    @enderror

                    <div x-show="isTemporary" x-cloak class="pt-sm space-y-xs">
                        <label for="expires_on" class="block text-label-md font-semibold text-on-surface">Expires On</label>
                        <input id="expires_on" name="expires_on" type="date"
                               value="{{ old('expires_on', $schedule->expires_on?->toDateString()) }}"
                               class="w-full border border-outline-variant rounded-lg px-md py-sm focus:border-primary focus:ring-1 focus:ring-primary/20 outline-none transition-all text-body-sm text-on-surface bg-surface-container-lowest">
                        @error('expires_on')
                            <p class="text-label-sm text-error">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

```

- [ ] **Step 5: Run tests, verify pass**

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test --filter ScheduleFormTypeFieldsTest`
Expected: PASS (2 tests)

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test`
Expected: no regressions.

- [ ] **Step 6: Commit**

```bash
git add resources/views/manager/schedules/create.blade.php resources/views/manager/schedules/edit.blade.php tests/Feature/Manager/ScheduleFormTypeFieldsTest.php
git commit -m "feat: add Permanent/Temporary type and expiry date to schedule forms"
```

---

### Task 6: Index page UI — Pause/Resume controls + Temporary badge

**Files:**
- Modify: `resources/views/manager/schedules/index.blade.php`
- Test: `tests/Feature/Manager/ScheduleIndexPauseUiTest.php`

**Interfaces:**
- Consumes: `Schedule::isPausedToday()` (Task 1), `manager.schedules.pause`/`manager.schedules.resume` routes (Task 2).

- [ ] **Step 1: Write the failing tests**

```php
<?php
// tests/Feature/Manager/ScheduleIndexPauseUiTest.php

namespace Tests\Feature\Manager;

use App\Models\Schedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScheduleIndexPauseUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_shows_active_status_and_pause_control_for_a_non_paused_schedule(): void
    {
        $manager = User::factory()->manager()->create();
        Schedule::factory()->create();

        $response = $this->actingAs($manager)->get(route('manager.schedules.index'));

        $response->assertOk();
        $response->assertSee('Active');
        $response->assertSee('Pause');
    }

    public function test_index_shows_paused_until_date_and_resume_control_for_a_paused_schedule(): void
    {
        $manager = User::factory()->manager()->create();
        Schedule::factory()->create([
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDays(9)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->get(route('manager.schedules.index'));

        $response->assertOk();
        $response->assertSee('Paused until ' . now()->addDays(9)->format('d/m/Y'));
        $response->assertSee('Resume now');
    }

    public function test_index_shows_temporary_badge_with_expiry_date(): void
    {
        $manager = User::factory()->manager()->create();
        Schedule::factory()->create([
            'is_temporary' => true,
            'expires_on' => now()->addDays(20)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->get(route('manager.schedules.index'));

        $response->assertOk();
        $response->assertSee('Temporary');
        $response->assertSee(now()->addDays(20)->format('d/m/Y'));
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test --filter ScheduleIndexPauseUiTest`
Expected: FAIL — the index page still renders the old On/Off switch, none of this markup exists.

- [ ] **Step 3: Replace the Active column and its JS**

In `resources/views/manager/schedules/index.blade.php`, change the header:
```blade
                        <th class="px-lg py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Active</th>
```
to:
```blade
                        <th class="px-lg py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Status</th>
```

Replace the switch `<td>` block:
```blade
                            <td class="px-lg py-md">
                                <label class="relative inline-flex items-center cursor-pointer">
                                    <input type="checkbox" class="sr-only peer" {{ $schedule->is_active ? 'checked' : '' }}
                                           onchange="toggleScheduleActive({{ $schedule->id }}, this)">
                                    <div class="w-9 h-5 bg-surface-container-high rounded-full peer peer-checked:bg-primary transition-colors relative after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:rounded-full after:h-4 after:w-4 after:transition-all peer-checked:after:translate-x-4"></div>
                                </label>
                            </td>
```
with:
```blade
                            <td class="px-lg py-md">
                                <div x-data="{ pausing: false }">
                                    @if($schedule->isPausedToday())
                                        <span class="inline-flex items-center gap-xs text-label-sm text-error">
                                            <span class="material-symbols-outlined text-[14px]">pause_circle</span>
                                            Paused until {{ $schedule->paused_until->format('d/m/Y') }}
                                        </span>
                                        <button type="button" onclick="resumeSchedule({{ $schedule->id }}, this)"
                                                class="block text-label-sm text-primary hover:underline mt-xs">Resume now</button>
                                    @else
                                        <span class="inline-flex items-center gap-xs text-label-sm text-on-surface">
                                            <span class="material-symbols-outlined text-[14px] text-primary">check_circle</span>
                                            Active
                                        </span>
                                        <button type="button" @click="pausing = true" x-show="!pausing"
                                                class="block text-label-sm text-primary hover:underline mt-xs">Pause</button>
                                        <form x-show="pausing" x-cloak onsubmit="return pauseSchedule(event, {{ $schedule->id }})"
                                              class="space-y-xs mt-xs">
                                            <input type="date" name="paused_from" required
                                                   class="w-full border border-outline-variant rounded-lg px-sm py-xs text-label-sm text-on-surface bg-surface-container-lowest">
                                            <input type="date" name="paused_until" required
                                                   class="w-full border border-outline-variant rounded-lg px-sm py-xs text-label-sm text-on-surface bg-surface-container-lowest">
                                            <div class="flex gap-xs">
                                                <button type="submit" class="text-label-sm text-primary hover:underline">Apply</button>
                                                <button type="button" @click="pausing = false" class="text-label-sm text-secondary hover:underline">Cancel</button>
                                            </div>
                                        </form>
                                    @endif
                                    @if($schedule->is_temporary)
                                        <span class="block mt-xs text-label-sm text-secondary">
                                            Temporary &middot; expires {{ $schedule->expires_on->format('d/m/Y') }}
                                        </span>
                                    @endif
                                </div>
                            </td>
```

Replace the `<script>` block's `toggleScheduleActive` function entirely:
```blade
    <script>
function pauseSchedule(event, id) {
    event.preventDefault();
    const form = event.target;
    fetch(`/manager/schedules/${id}/pause`, {
        method: 'PATCH',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            'Accept': 'application/json',
        },
        body: JSON.stringify({
            paused_from: form.paused_from.value,
            paused_until: form.paused_until.value,
        }),
    }).then(res => {
        if (res.ok) {
            window.location.reload();
        } else {
            alert('Could not pause this schedule. Check the dates and try again.');
        }
    });
    return false;
}

async function resumeSchedule(id, button) {
    button.disabled = true;
    const res = await fetch(`/manager/schedules/${id}/resume`, {
        method: 'PATCH',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            'Accept': 'application/json',
        },
    });
    if (res.ok) {
        window.location.reload();
    } else {
        button.disabled = false;
        alert('Could not resume this schedule.');
    }
}
    </script>
```

- [ ] **Step 4: Run tests, verify pass**

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test --filter ScheduleIndexPauseUiTest`
Expected: PASS (3 tests)

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test`
Expected: no regressions.

- [ ] **Step 5: Commit**

```bash
git add resources/views/manager/schedules/index.blade.php tests/Feature/Manager/ScheduleIndexPauseUiTest.php
git commit -m "feat: replace On/Off switch with Pause/Resume date-range controls on schedules list"
```

---

### Task 7: Weekly grid "Off" badge — switch from `is_active` to `isPausedToday()`

**Files:**
- Modify: `resources/views/teacher/dashboard.blade.php`
- Modify: `resources/views/student/dashboard.blade.php`
- Modify: `resources/views/manager/teachers/show.blade.php`
- Modify: `resources/views/manager/students/show.blade.php`
- Modify: `resources/views/vice-manager/teachers/show.blade.php`
- Modify: `resources/views/vice-manager/students/show.blade.php`
- Modify: `tests/Feature/Teacher/DashboardScheduleActiveStatusTest.php`
- Modify: `tests/Feature/Student/DashboardScheduleActiveStatusTest.php`
- Modify: `tests/Feature/Manager/TeacherShowScheduleActiveStatusTest.php`
- Modify: `tests/Feature/Manager/StudentShowScheduleActiveStatusTest.php`
- Modify: `tests/Feature/ViceManager/TeacherShowScheduleActiveStatusTest.php`
- Modify: `tests/Feature/ViceManager/StudentShowScheduleActiveStatusTest.php`

**Interfaces:**
- Consumes: `Schedule::isPausedToday()` (Task 1).

- [ ] **Step 1: Update the six test files (RED first)**

In each of the six test files, replace every `'is_active' => false` with `['paused_from' => now()->toDateString(), 'paused_until' => now()->addDay()->toDateString()]` (spread into the factory array, not nested) and every `'is_active' => true` with nothing (just omit — default is not paused). For example, `tests/Feature/Teacher/DashboardScheduleActiveStatusTest.php` becomes:

```php
<?php

namespace Tests\Feature\Teacher;

use App\Models\Schedule;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardScheduleActiveStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_marks_inactive_schedule_as_off(): void
    {
        $teacher = Teacher::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDay()->toDateString(),
        ]);

        $response = $this->actingAs($teacher->user)->get(route('teacher.dashboard'));

        $response->assertOk();
        $response->assertSee('Off');
    }

    public function test_dashboard_does_not_mark_active_schedule_as_off(): void
    {
        $teacher = Teacher::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id]);

        $response = $this->actingAs($teacher->user)->get(route('teacher.dashboard'));

        $response->assertOk();
        $response->assertDontSee('Off');
    }
}
```

Apply the same transformation to the other five files — each keeps its existing class name, namespace, and route, only the `Schedule::factory()->create([...])` arguments change:

```php
<?php
// tests/Feature/Student/DashboardScheduleActiveStatusTest.php

namespace Tests\Feature\Student;

use App\Models\Schedule;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardScheduleActiveStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_marks_inactive_schedule_as_off(): void
    {
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'student_id' => $student->id,
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDay()->toDateString(),
        ]);

        $response = $this->actingAs($student->user)->get(route('student.dashboard'));

        $response->assertOk();
        $response->assertSee('Off');
    }

    public function test_dashboard_does_not_mark_active_schedule_as_off(): void
    {
        $student = Student::factory()->create();
        Schedule::factory()->create(['student_id' => $student->id]);

        $response = $this->actingAs($student->user)->get(route('student.dashboard'));

        $response->assertOk();
        $response->assertDontSee('Off');
    }
}
```

```php
<?php
// tests/Feature/Manager/TeacherShowScheduleActiveStatusTest.php

namespace Tests\Feature\Manager;

use App\Models\Schedule;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeacherShowScheduleActiveStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_show_marks_inactive_schedule_as_off(): void
    {
        $manager = User::factory()->manager()->create();
        $teacher = Teacher::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDay()->toDateString(),
        ]);

        $response = $this->actingAs($manager)->get(route('manager.teachers.show', $teacher));

        $response->assertOk();
        $response->assertSee('Off');
    }

    public function test_show_does_not_mark_active_schedule_as_off(): void
    {
        $manager = User::factory()->manager()->create();
        $teacher = Teacher::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id]);

        $response = $this->actingAs($manager)->get(route('manager.teachers.show', $teacher));

        $response->assertOk();
        $response->assertDontSee('Off');
    }
}
```

```php
<?php
// tests/Feature/Manager/StudentShowScheduleActiveStatusTest.php

namespace Tests\Feature\Manager;

use App\Models\Schedule;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentShowScheduleActiveStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_show_marks_inactive_schedule_as_off(): void
    {
        $manager = User::factory()->manager()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'student_id' => $student->id,
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDay()->toDateString(),
        ]);

        $response = $this->actingAs($manager)->get(route('manager.students.show', $student));

        $response->assertOk();
        $response->assertSee('Off');
    }

    public function test_show_does_not_mark_active_schedule_as_off(): void
    {
        $manager = User::factory()->manager()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create(['student_id' => $student->id]);

        $response = $this->actingAs($manager)->get(route('manager.students.show', $student));

        $response->assertOk();
        $response->assertDontSee('Off');
    }
}
```

```php
<?php
// tests/Feature/ViceManager/TeacherShowScheduleActiveStatusTest.php

namespace Tests\Feature\ViceManager;

use App\Models\Schedule;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeacherShowScheduleActiveStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_show_marks_inactive_schedule_as_off(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $teacher = Teacher::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDay()->toDateString(),
        ]);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.teachers.show', $teacher));

        $response->assertOk();
        $response->assertSee('Off');
    }

    public function test_show_does_not_mark_active_schedule_as_off(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $teacher = Teacher::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id]);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.teachers.show', $teacher));

        $response->assertOk();
        $response->assertDontSee('Off');
    }
}
```

```php
<?php
// tests/Feature/ViceManager/StudentShowScheduleActiveStatusTest.php

namespace Tests\Feature\ViceManager;

use App\Models\Schedule;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentShowScheduleActiveStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_show_marks_inactive_schedule_as_off(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'student_id' => $student->id,
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDay()->toDateString(),
        ]);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.students.show', $student));

        $response->assertOk();
        $response->assertSee('Off');
    }

    public function test_show_does_not_mark_active_schedule_as_off(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $student = Student::factory()->create();
        Schedule::factory()->create(['student_id' => $student->id]);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.students.show', $student));

        $response->assertOk();
        $response->assertDontSee('Off');
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test --filter "DashboardScheduleActiveStatusTest|TeacherShowScheduleActiveStatusTest|StudentShowScheduleActiveStatusTest"`
Expected: FAIL — `is_active` column no longer exists (dropped in Task 1), so the *old* test bodies would already error; after Step 1's rewrite, they fail instead because the views still check `is_active` (undefined property access / no "Off" rendered).

- [ ] **Step 3: Update the six view files**

In each of the six files, the pattern is identical — find:
```blade
{{ $schedule->is_active ? '' : 'opacity-40' }}
```
replace with:
```blade
{{ $schedule->isPausedToday() ? 'opacity-40' : '' }}
```
and find:
```blade
@unless($schedule->is_active)
                                                        <span class="text-[10px] font-bold text-error">Off</span>
                                                    @endunless
```
replace with:
```blade
@if($schedule->isPausedToday())
                                                        <span class="text-[10px] font-bold text-error">Off</span>
                                                    @endif
```

Two of the six files (`manager/teachers/show.blade.php`, `vice-manager/teachers/show.blade.php`) use the loop variable `$sc` instead of `$schedule` for this cell — apply the same two substitutions using `$sc->isPausedToday()` / `$sc` in those two files instead of `$schedule`.

- [ ] **Step 4: Run tests, verify pass**

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test --filter "DashboardScheduleActiveStatusTest|TeacherShowScheduleActiveStatusTest|StudentShowScheduleActiveStatusTest"`
Expected: PASS (12 tests)

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test`
Expected: fully green, zero failures (the only remaining known-failing tests from earlier tasks are now fixed).

- [ ] **Step 5: Commit**

```bash
git add resources/views/teacher/dashboard.blade.php resources/views/student/dashboard.blade.php resources/views/manager/teachers/show.blade.php resources/views/manager/students/show.blade.php resources/views/vice-manager/teachers/show.blade.php resources/views/vice-manager/students/show.blade.php tests/Feature/Teacher/DashboardScheduleActiveStatusTest.php tests/Feature/Student/DashboardScheduleActiveStatusTest.php tests/Feature/Manager/TeacherShowScheduleActiveStatusTest.php tests/Feature/Manager/StudentShowScheduleActiveStatusTest.php tests/Feature/ViceManager/TeacherShowScheduleActiveStatusTest.php tests/Feature/ViceManager/StudentShowScheduleActiveStatusTest.php
git commit -m "feat: show Off badge on weekly grids based on pause window instead of is_active"
```

---

### Task 8: P2T default-lookup fix — match day/time, not just teacher+student

**Files:**
- Modify: `app/Http/Controllers/Teacher/TeachingHistoryController.php`
- Test: `tests/Feature/Teacher/TeachingHistoryP2tLookupTest.php`

**Interfaces:**
- Consumes: `Schedule::default_p2t_amount`, `day_of_week`, `start_time`, `end_time` (existing columns, unchanged).

- [ ] **Step 1: Write the failing test**

```php
<?php
// tests/Feature/Teacher/TeachingHistoryP2tLookupTest.php

namespace Tests\Feature\Teacher;

use App\Models\Schedule;
use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeachingHistoryP2tLookupTest extends TestCase
{
    use RefreshDatabase;

    public function test_logging_a_session_uses_the_matching_slots_p2t_not_a_different_slots(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();

        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'day_of_week' => 'mon',
            'start_time' => '18:00:00',
            'end_time' => '18:25:00',
            'default_p2t_amount' => 100,
        ]);
        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'day_of_week' => 'tue',
            'start_time' => '19:00:00',
            'end_time' => '19:25:00',
            'default_p2t_amount' => 150,
        ]);

        // Monday 2026-09-14 is the next Monday after this session's context date.
        $mondayDate = \Carbon\Carbon::parse('2026-09-14');
        $this->assertSame(1, $mondayDate->dayOfWeekIso);

        $response = $this->actingAs($teacher->user)->post(route('teacher.histories.store'), [
            'student_id' => $student->id,
            'taught_date' => $mondayDate->toDateString(),
            'time_from' => '18:00',
            'time_to' => '18:25',
            'duration' => '25',
            'video_type' => 'link',
            'video_link' => 'https://example.com/video',
        ]);

        $response->assertRedirect(route('teacher.histories.index'));
        $history = \App\Models\TeachingHistory::sole();
        $this->assertSame(100, $history->p2t_amount);
    }

    public function test_logging_a_session_falls_back_to_any_matching_pair_when_no_exact_slot_matches(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();

        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'day_of_week' => 'wed',
            'start_time' => '20:00:00',
            'end_time' => '20:25:00',
            'default_p2t_amount' => 200,
        ]);

        $tuesdayDate = \Carbon\Carbon::parse('2026-09-15');
        $this->assertSame(2, $tuesdayDate->dayOfWeekIso);

        $response = $this->actingAs($teacher->user)->post(route('teacher.histories.store'), [
            'student_id' => $student->id,
            'taught_date' => $tuesdayDate->toDateString(),
            'time_from' => '17:00',
            'time_to' => '17:25',
            'duration' => '25',
            'video_type' => 'link',
            'video_link' => 'https://example.com/video',
        ]);

        $response->assertRedirect(route('teacher.histories.index'));
        $history = \App\Models\TeachingHistory::sole();
        $this->assertSame(200, $history->p2t_amount);
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test --filter TeachingHistoryP2tLookupTest`
Expected: FAIL on the first test — with today's (teacher+student-only) lookup, `p2t_amount` is ambiguous between 100 and 150 (whichever row is returned first), so `assertSame(100, ...)` fails intermittently or consistently with the wrong value.

- [ ] **Step 3: Update the lookup**

In `app/Http/Controllers/Teacher/TeachingHistoryController.php::store()`, replace:
```php
        $defaultP2t = Schedule::where('teacher_id', $teacher->id)
            ->where('student_id', $data['student_id'])
            ->value('default_p2t_amount');
```
with:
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

- [ ] **Step 4: Run tests, verify pass**

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test --filter TeachingHistoryP2tLookupTest`
Expected: PASS (2 tests)

Run: `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test`
Expected: fully green, zero failures.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/Teacher/TeachingHistoryController.php tests/Feature/Teacher/TeachingHistoryP2tLookupTest.php
git commit -m "fix: match day/time when looking up a schedule's default P2T amount"
```

---

## Post-implementation (manual, not part of any task's automated test)

After all 8 tasks are committed and `docker compose -p sched-pause-wt run --rm --no-deps php php artisan test` is fully green:
1. Push to `origin/main` (only if the user asks — this project's convention this session has been to wait for an explicit "push" instruction).
2. On the production server: `git pull`, `php artisan migrate --force` (applies the Task 1 migration), confirm `php artisan schedule:list` shows `schedules:process-maintenance` with a daily cron expression (not weekly) and a "Next Due" within 24h — the existing crontab entry (`* * * * * ... php artisan schedule:run`) requires no changes since it already runs every minute.

## Post-merge follow-up fixes (2026-09-08/09, not part of the original 8 tasks)

After the 8 tasks above were implemented, reviewed (task-level + whole-branch), and merged, further review and manual user testing found several real defects and two follow-up feature requests. All are documented in full in the spec's **Addendum** section (`docs/superpowers/specs/2026-09-08-schedule-pause-and-substitute-design.md`) — this plan file was not re-run task-by-task for them (no SDD worktree/ledger), they were implemented directly with TDD (failing test → fix → full suite green) in the same style as the original tasks. Summary, in the order they were found:

1. Timezone consistency fixes across `Schedule::isPausedToday()`/`scopeNotPausedToday()`, `pause()`, `store()`/`update()`, and `ProcessScheduleMaintenance` (all `now()` → `now('Asia/Ho_Chi_Minh')` for boundary math).
2. `resume()` and `ProcessScheduleMaintenance`'s automatic reactivation both gained a `Schedule::conflictsWith()` check (the old private `checkConflict()` was extracted to a public static model method for this reuse) — resuming or auto-reactivating into a live conflict is now rejected/skipped-and-logged instead of silently double-booking.
3. `update()`'s paused-schedule conflict-check exemption was narrowed to only apply when the assignment (teacher/student/day/time) is actually unchanged — previously it skipped the check for *any* edit to a paused schedule, which could hide a genuine relocation conflict.
4. P2T lookup's `whereTime()` fix was itself refined (pad the compared value with `:00`) and a null-vs-no-match fallback ambiguity was fixed (resolve the exact-match row via `->first()`, not just its value via `?? `).
5. UI: a "Scheduled pause: DD/MM–DD/MM" indicator (`Schedule::hasScheduledFuturePause()`) so a future-dated pause is no longer invisible on the Manager's schedule list; the Vice-Manager's schedule list gained a read-only Status column; the six weekly-grid views gained a "Temp" badge alongside the existing "Off" badge.
6. **`update()` auto-splits instead of overwriting** when a Manager reassigns an existing schedule's teacher and/or student while it's Temporary — creates a new row for the new assignment and pauses (rather than mutates) the original, so the original teacher/student keep visibility of their paused slot instead of silently losing the row entirely. See the spec addendum for the exact trigger condition and the `ScheduleUpdateAutoSplitTest.php` coverage.
7. **UI: a browser-native `alert()` was replaced with a proper modal** matching the existing "Confirm Delete" modal's visual style (new `Alpine.store('infoModal')` + markup in `layouts/app.blade.php`, a single "OK" button, no Cancel/Confirm distinction since this is informational, not a destructive-action confirmation). Pause/Resume failures on `manager/schedules/index.blade.php` now show this modal with fully Vietnamese messages (translated from the known conflict-error strings, or built fresh per validation field rather than showing Laravel's raw English text).
8. **Schedule Type (Permanent/Temporary) is now fixed at creation — no longer editable.** The "Add Schedule" form became a two-step flow (Step 1: choose Type; Step 2: the rest of the form) on the same page/single POST, no backend change to `store()`. The Edit form shows Type as read-only text; `expires_on` stays editable on an already-Temporary schedule (explicit decision — convenient for extending/shortening a substitute period) but `is_temporary` itself is never read from the `update()` request anymore, always sourced from the schedule's own existing value. The auto-split trigger (item 6) changed accordingly: it now fires only when an *already-Temporary* schedule's teacher/student is reassigned via Edit, never from a Permanent original (which can no longer become Temporary via Edit at all — starting a substitution is now only possible via Pause + the two-step Add Schedule form). One test from Task 3's earlier fix round became impossible and was removed (`test_editing_a_temporary_schedule_to_permanent_clears_expires_on`), replaced by tests proving a submitted `is_temporary` is simply ignored.

9. **Index pages (Manager + Vice-Manager) no longer show Pause/Resume on Temporary schedules, and lead with a clear Type badge.** A Temporary row now shows just "Expires DD/MM/YYYY" (plus a read-only "Superseded · inactive" line if auto-split has paused it internally) — no Active/Paused labels, no manual Pause/Resume controls. `pause()`/`resume()` both reject (422) if called directly against a Temporary schedule, as defense-in-depth (auto-split's own pause-setting bypasses these endpoints, so this guard doesn't interfere with it). Both index pages now show a colored "Permanent"/"Temporary" badge as the first element in the Status column instead of a small secondary line.

10. **Auto-split (item 6) removed entirely — reassigning a Temporary schedule's teacher/student now overwrites in place, same as Permanent.** Reasoning: `teaching_histories` has no `schedule_id` column, so overwriting a Schedule row's teacher/student never affects already-logged P2T/history records for the old assignee — auto-split was only protecting the old assignee's *future* weekly-grid visibility for the remainder of a Temporary schedule's short, bounded lifetime, which was judged not worth the added complexity. `ScheduleController::update()`'s `$reassigningTemporary` branch (conflict-check → create new row → pause original) is removed; `update()` now always overwrites the existing row directly, for both Permanent and Temporary. The "Superseded · inactive" display state is removed from both index pages (a Temporary row now only ever shows "Expires DD/MM/YYYY"). `pause()`/`resume()`'s Temporary-rejection guards are kept. `ScheduleUpdateAutoSplitTest.php` deleted; replaced by direct-overwrite and conflict-check tests in `ScheduleTemporaryValidationTest`/`ScheduleConflictPauseTest`; the "Superseded" index tests removed from `ScheduleIndexPauseUiTest`/`ScheduleIndexStatusTest`. See spec addendum for full detail.

11. **All Vietnamese UI text reverted to English**, and **conflict error messages now name the specific conflicting day/time**. `infoModal`'s default title, the Pause/Resume failure builders, and both failure titles on `manager/schedules/index.blade.php` are now English (the now-unneeded Vietnamese translation map was removed rather than kept dormant); one English builder string was reworded to avoid a false `assertDontSee('Pause')` match. `Schedule::conflictsWith()` now fetches the actual conflicting row and reports its day (new `Schedule::DAY_LABELS` map) and start/end time, e.g. "This teacher already has a schedule on Monday from 18:00 to 18:25." — since `store()`, `update()`, and `resume()` all share this one method, Create, Edit, and Resume all get the improved message automatically. Immediate follow-up: the message now also names the other party (`"...with {name} on Monday from..."`), eager-loading `student.user`/`teacher.user` on the conflicting row.

12. **Fixed: P2T lookup could pick a paused/superseded schedule's rate instead of the live one.** `conflictsWith()`'s pause exclusion allows creating a live schedule with the *same* teacher+student+day+time as an already-paused one (not just a genuine different-teacher substitute) — leaving two exact-duplicate rows, one paused, one live. `TeachingHistoryController::store()`'s P2T lookup (both the exact-slot-match query and the no-match fallback) had no filter excluding paused rows, so it could non-deterministically grab the stale, paused row's rate. Fixed by chaining `->notPausedToday()` onto both queries. Covered by two new tests in `TeachingHistoryP2tLookupTest`, both verified RED before the fix.

13. **Fixed: that same pause-exclusion checked "today," not the lesson's own date — a late-logged lesson could lose a valid P2T rate.** If a schedule gets paused *today* for an unrelated reason (e.g. the student later went on a break) after a lesson was already taught on it while fully live, logging that lesson late would incorrectly find no schedule (since it's paused *as of today*) and store `p2t_amount = null` — even though the schedule had a valid rate on the day the lesson actually happened. Fixed by adding a date-parameterized `Schedule::isPausedOn(string $date)`/`scopeNotPausedOn($query, string $date)`, with `isPausedToday()`/`scopeNotPausedToday()` now thin wrappers over them (no behavior change for their other callers — `conflictsWith()`, `resume()`, `ProcessScheduleMaintenance` — which are correctly "as of right now" checks). `TeachingHistoryController::store()`'s two P2T queries now use `->notPausedOn($data['taught_date'])` instead of `->notPausedToday()`. Covered by 4 new tests in `ScheduleModelTest` and 1 new test in `TeachingHistoryP2tLookupTest` (using `Carbon::setTestNow()` to freeze "today" after the taught date), all verified RED before the fix.

14. **Class Links now auto-delete when the last schedule linking a teacher-student pair is removed.** Display across all 4 roles (Manager, Vice-Manager, Teacher, Student) already worked correctly for Temporary schedules — confirmed via investigation, no code change needed there. The real gap: deleting a schedule (manually, or via `schedules:process-maintenance`'s Temporary auto-expiry) already correctly hid the pair's `ClassLink` in all 4 views (`whereExists` filters), but never actually deleted the row — a stale link could silently reappear if the pair was ever scheduled together again. Fixed uniformly for any schedule deletion (confirmed scope with the user — not Temporary-only, since Permanent has the same risk) via a `Schedule::booted()` `deleted` hook that deletes the pair's `ClassLink` once no schedule links them anymore. `ProcessScheduleMaintenance`'s expired-Temporary cleanup was changed from a bulk delete to a per-row `get()->each(delete())` so the hook fires there too. Covered by 5 new tests in `tests/Feature/ScheduleClassLinkCleanupTest.php`, all verified RED first.

15. **Class Links now show a Permanent/Temporary badge across all 4 roles.** A `class_links` row is keyed by (teacher, student), not by a specific Schedule, so a pair can have both a Permanent and a Temporary schedule at once — the badge shows both when both are present. Each of the 4 read paths (`Manager`/`ViceManager\ClassLinkController::index()`, `Teacher\TeachingHistoryController::dashboard()`, `Student\LearningHistoryController::dashboard()`) now adds two correlated-subquery boolean columns (`has_permanent_schedule`, `has_temporary_schedule`) via `addSelect()`; the 4 corresponding views render the same badge markup as the existing Schedule-index Type badge. Covered by 9 new tests across 4 new test files, all verified RED first.

16. **Class Link cleanup extended to Edit-reassignment.** `ScheduleController::update()`'s teacher/student overwrite never calls `->delete()`, so the `deleted`-hook cleanup from item 14 never fired for it — the old pairing's `ClassLink` could still become an undeleted orphan via this path. Fixed by extracting `Schedule::cleanupOrphanedClassLink(int $teacherId, int $studentId)` (the `deleted` hook now delegates to it) and calling it from `update()` when the teacher/student actually changed, using the pre-update values. Covered by 2 new tests in `ScheduleClassLinkCleanupTest`.

See spec addendum for full detail.

17. **Fixed: `ProcessScheduleMaintenance` ran pause-resume before temporary-expiry, wrongly blocking same-day resumes.** When an original's `paused_until` and its substitute's `expires_on` fall on the same date (the common case), processing resumes first meant the substitute still existed at conflict-check time, spuriously blocking the resume for one extra day. Fixed by reordering `handle()` to delete expired Temporary schedules before processing expired pauses — `Schedule::conflictsWith()` itself is untouched. Covered by a new test in `ProcessScheduleMaintenanceTest`, verified RED before the reorder.

18. **Business-logic reads no longer depend on the daily cleanup job having already run.** If `ProcessScheduleMaintenance` hasn't run yet (missed cron, scheduler down), an expired Temporary schedule still in the DB was previously treated everywhere as still in effect: shown on all 6 weekly grids, shown as a "Temporary" Class Link badge, and usable as a P2T rate source. Added `Schedule::isExpiredOn($date)`/`scopeNotExpiredOn($query, $date)` (same pattern as the pause equivalents) and applied it at the 3 affected read paths: the 6 weekly-grid controllers now eager-load `schedules` constrained by `notExpiredOn($today)`; the 4 Class Link badge queries' `has_temporary_schedule` subquery adds `->notExpiredOn($today)`; the P2T lookup's two queries add `->notExpiredOn($data['taught_date'])` (lesson-date-relative, matching the earlier late-entry pause fix). Deliberately untouched: `conflictsWith()` and the Manager's own schedule list, so a Manager can still see and act on a stuck row — only the daily command deletes it. Covered by 15 new tests across `ScheduleModelTest`, `TeachingHistoryP2tLookupTest`, the 4 Class Link badge test files, and the 6 `*ScheduleActiveStatusTest` files, all verified RED first.

19. **The Manager/Vice-Manager schedule index pages stay unfiltered by design, but now visually flag stale rows.** Follow-up review correctly flagged these two pages as the one place item 18 didn't touch. Resolved deliberately, not by adding `notExpiredOn()`: these lists are the admin/audit view of raw schedule data, and hiding a stuck expired-but-undeleted row would make a cron failure invisible to the only role who can manually delete it. Instead, added `Schedule::isExpiredToday()` and used it in both index views' Temporary branch to swap the plain "Expires DD/MM/YYYY" line for a red "Expired DD/MM/YYYY — pending cleanup" line when applicable — the row stays visible and actionable, just no longer looks like a normal live Temporary schedule. Covered by a new test in both `Manager\ScheduleIndexPauseUiTest` and `ViceManager\ScheduleIndexStatusTest`, plus 3 new `ScheduleModelTest` cases, all verified RED first.

20. **Fixed: `conflictsWith()` only checked "today," blocking advance preparation of a Temporary substitute for a future-scheduled pause.** Confirmed with the user this workflow is common enough to warrant a full fix. Added `schedules.starts_on` (nullable date, defaults to today at creation) plus effective-window-aware conflict checking: `conflictsWith()` now computes `[effectiveFrom, effectiveUntil]` for the schedule being checked (Temporary: `[starts_on, expires_on]`; Permanent: `[today, null/unbounded]`, unchanged) and uses a new `Schedule::scopeStillOccupyingDuring()` instead of `notPausedToday()` — for an unbounded check this is byte-for-byte the old behavior; for a bounded (Temporary) check, a Permanent candidate is excluded only if its pause fully covers the whole window. `starts_on` is validated in `store()` (optional, defaults to today, must be `>=` today and `<=` expires_on) and locked immutable in `update()` like `is_temporary`. UI: a "Starts On" input on the Create form's Temporary branch, read-only display on Edit, and a "Starts DD/MM/YYYY" line on both index pages via new `Schedule::hasNotStartedYet()`. Deliberately not extended to the `notExpiredOn()` filters from item 18 — a not-yet-started substitute still displays elsewhere as if live, accepted as a minor asymmetry. Covered by 3 new tests in `ScheduleConflictPauseTest`, 3 in `ScheduleModelTest`, and 1 in each schedule-index test file, all verified RED first.

21. **Fixed two follow-up gaps in item 20.** (1) `scopeStillOccupyingDuring()` ignored an existing Temporary candidate's own `[starts_on, expires_on]` window entirely (its always-null pause columns made it match unconditionally) — two non-overlapping advance-prepared Temporary substitutes at the same slot wrongly conflicted, and as a side effect so did an expired-but-undeleted Temporary row blocking unrelated future scheduling. Fixed by branching the scope on the *candidate's* `is_temporary`: Permanent candidates keep the exact prior pause-window logic; Temporary candidates now only count as occupying if their own window overlaps the one being checked. Covered by 3 new tests (non-overlapping succeeds, overlapping still conflicts as a regression guard, expired-undeleted no longer blocks). (2) `starts_on`'s validation ran unconditionally, so `before_or_equal:expires_on` could spuriously fail a Permanent submission carrying a stale `starts_on` value (the Alpine `x-show` toggle never clears it) with no `expires_on` present. Fixed with `exclude_unless:is_temporary,1` on the rule. Covered by 1 new test. All verified RED first.

22. **Fixed: editing a future-starting Temporary schedule's `expires_on` only validated against "today," not its own `starts_on`.** A Manager could save an inverted range (`expires_on` before `starts_on`) for a not-yet-started advance-prepared substitute. Fixed by flooring the `after_or_equal:` rule at the later of today and `$schedule->starts_on` — schedules that have already started are unaffected (floor stays at today). Covered by 1 new test, verified RED first.

23. **Closed the last piece of item 20's deliberately-deferred asymmetry: operational reads now respect `starts_on`, not just `expires_on`.** A future-dated advance-prepared Temporary schedule displayed/counted as already active on every weekly grid, Class Link badge, and P2T lookup — only `conflictsWith()` knew about `starts_on`. Added `Schedule::scopeStartedOn()` (the `starts_on` mirror of `scopeNotExpiredOn()`) and `Schedule::scopeEffectiveOn()` (`startedOn($date)->notExpiredOn($date)` — composes rather than duplicates), then switched all 12 of item 18/20's `notExpiredOn()` call sites (6 weekly-grid, 4 Class Link badge, 2 P2T lookup) to `effectiveOn()`. Schedule index pages are unaffected by design (still show every row for audit, per item 20's "Starts DD/MM/YYYY" line). Covered by 15 new tests (2 model scope, 2 P2T, 4 badge, 6 grid, plus the 1 already-passing case each in the 2 controllers item 18/20 had already touched), all verified RED first.

24. **Confirmed safe: `is_active` migration data-loss check.** Confirmed with the user that the `is_active` per-week toggle (commit `88132bf`) was never used with real production data, so `2026_09_08_000002_replace_is_active_with_pause_and_temporary_fields.php` needs no data-preserving patch before it runs there. No code change; recorded so this isn't re-flagged later.

25. **Fixed: changing an already-paused Permanent schedule's pause window never re-checked existing Temporary substitutes, allowing a real double-booking gap.** Narrowing "Change pause" to start later than an already-created substitute's own `starts_on` silently succeeded, leaving both the original and the substitute simultaneously active for the gap days. Added `Schedule::temporarySubstituteOutsidePauseWindow()` (same shape as `conflictsWith()`, inverse condition: finds a live Temporary at the same slot whose own window isn't fully contained in the proposed pause range) and wired it into `ScheduleController::pause()` before the update. Covered by 2 new tests in `SchedulePauseTest` (narrowing rejects; widening still succeeds as a regression guard).

26. **Fixed: 3 end-user-facing Class Link paths still gated on "any schedule exists" instead of "effective and not paused today."** The Class Link badge already used `effectiveOn()` (item 23), but the actual link content/row visibility and the teacher's authorization to create one did not — and neither ever considered `notPausedOn()`. Tightened `Student\LearningHistoryController::dashboard()`'s classLinks `whereExists` (rewritten to pass an Eloquent builder directly since scopes aren't callable on the plain query builder a closure receives), `Teacher\TeachingHistoryController::dashboard()`'s `$studentIds`, and `Teacher\ClassLinkController::store()`'s authorization check — all now require `effectiveOn($today)->notPausedOn($today)`. Manager/Vice-Manager's own Class Link and schedule index pages are deliberately untouched (admin/audit views, same rationale as items 18/20/23). Also fixed a pre-existing unrelated bug found in passing: `ClassLinkController::store()` read `$data['class_id']`/`$data['class_link']` without `?? null`, erroring when either nullable field was omitted. Covered by 10 new tests across 3 new test files, all verified RED first.

27. **Fixed: the same "any schedule ever existed" gap from item 26 also existed in Teaching History logging.** `TeachingHistoryController::store()`/`update()` only checked that *some* schedule row ever linked the teacher/student pair, not that one was usable *on the taught date* — a teacher could log a lesson for a student whose only schedule hadn't started yet, had expired (undeleted), or was paused that day; it previously silently succeeded with `p2t_amount = null`. Added an explicit `effectiveOn($data['taught_date'])->notPausedOn($data['taught_date'])->exists()` check after validation in both methods, rejecting with a `student_id` error when false. This deliberately superseded 4 pre-existing `TeachingHistoryP2tLookupTest` tests whose scenario was exactly "no usable schedule on taught_date" — renamed and their assertions flipped from success-with-null-p2t to outright rejection, since that's the more correct behavior; the genuine late-log case (schedule *was* effective/unpaused on `taught_date`, just paused/expired by the time it's entered) is unaffected. Covered by 5 new tests in `TeachingHistoryUsableScheduleTest`, all verified RED first.

28. **Fixed 3 Low-severity follow-up gaps.** (1) Teacher's `create()`/`edit()`/`index()` student dropdowns used bare schedule-existence, so a teacher could pick a student in `create()`/`edit()` only for `store()`/`update()` to reject it. `create()` and `edit()` now use `effectiveOn($today)->notPausedOn($today)` (edit also OR-includes the record's own current student so it can't vanish); `index()`'s filter is conceptually different (history the teacher has ever logged, not who's currently teachable) so it switched to `whereHas('teachingHistories', ...)` instead. Covered by 8 new tests. (2) Manager/Vice-Manager Class Link index rows with no currently-effective schedule showed no badge at all; added a third "No active schedule" badge state, consistent with the never-hide-admin-rows philosophy. Covered by 3 new tests. (3) `update()`'s usable-schedule check only had a not-started-yet test; added expired and paused cases to close the coverage gap (both passed immediately, no code change needed).

Final state after all of the above: full test suite green except the 3 pre-existing, unrelated `Tests\Feature\Auth\LoginTest` failures (confirmed to also fail on `main` before any of this feature's work began).
