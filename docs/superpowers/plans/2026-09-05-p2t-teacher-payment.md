# P2T Teacher Payment Tracking Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add a "P2T" (teacher-payment) number to every teaching-history record, visible only to Manager (read/write) and Vice Manager (read-only), with per-session paid/unpaid toggling and filtered-total displays, plus two small unrelated feedback items (dashboard card swap, sidebar badge mirror).

**Architecture:** Two new nullable integer/timestamp columns (`schedules.default_p2t_amount`, `teaching_histories.p2t_amount` + `p2t_paid_at`). All code changes live only under `app/Http/Controllers/{Manager,ViceManager}/*` and `resources/views/{manager,vice-manager}/*` — `Teacher/*` and `Student/*` are never touched, so those roles are structurally unable to reach P2T data. The paid/unpaid toggle reuses this codebase's existing AJAX pattern (`ManagerRegistrationController::quickStatus` + `Registration::statusBadge()` + the `quickStatus()` JS in `manager/registrations/index.blade.php`) rather than inventing a new interaction pattern.

**Tech Stack:** Laravel (Blade views, Eloquent), Alpine.js (already used project-wide for client-side interactivity), vanilla `fetch` for the one AJAX endpoint (matches the existing `quick-status` pattern — no new JS library).

**Spec:** `docs/superpowers/specs/2026-09-05-p2t-teacher-payment-design.md`

## Global Constraints

- `p2t_amount` is stored in **thousands of VNĐ** (e.g. `150` = 150,000đ). Always displayed as a bare number — never a currency-formatted string, never with "đ"/"₫", never near words like "tiền"/"thanh toán"/"lương".
- Validation everywhere P2T is user-input: `nullable|integer|min:0|max:999`.
- No changes to any file under `app/Http/Controllers/Teacher/`, `app/Http/Controllers/Student/`, `resources/views/teacher/`, or `resources/views/student/`.
- Manager: full read/write on P2T. Vice Manager: read-only — no edit input, no clickable paid-toggle, and (per existing project pattern) no controller route that could mutate it.
- No automated test suite exists in this project for the admin flows being touched (confirmed in `docs/superpowers/specs/2026-08-16-article-editor-ckeditor-design.md`'s Testing section and this feature's own design spec) — every task below is verified by running `php artisan migrate` / `php artisan tinker` checks and by manually exercising the page in a browser, not by writing PHPUnit tests.
- Existing rows: after migration, `p2t_amount`/`p2t_paid_at`/`default_p2t_amount` are `null` for all pre-existing rows. Render null `p2t_amount` as `—`, never `0` (0 is a distinct future value).

---

### Task 1: Migrations + Model updates

**Files:**
- Create: `database/migrations/2026_09_05_000001_add_default_p2t_amount_to_schedules_table.php`
- Create: `database/migrations/2026_09_05_000002_add_p2t_to_teaching_histories_table.php`
- Modify: `app/Models/Schedule.php`
- Modify: `app/Models/TeachingHistory.php`

**Interfaces:**
- Produces: `Schedule::$fillable` includes `default_p2t_amount`. `TeachingHistory::$fillable` includes `p2t_amount`, `p2t_paid_at`; `TeachingHistory::casts()` includes `'p2t_paid_at' => 'datetime'`; new method `TeachingHistory::p2tBadge(): array` returning `['label' => string, 'class' => string]` — consumed by every view task below (Tasks 6, 8-14) and by the toggle endpoint (Task 6).

- [ ] **Step 1: Create the schedules migration**

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedules', function (Blueprint $table) {
            $table->unsignedSmallInteger('default_p2t_amount')->nullable()->after('end_time');
        });
    }

    public function down(): void
    {
        Schema::table('schedules', function (Blueprint $table) {
            $table->dropColumn('default_p2t_amount');
        });
    }
};
```

- [ ] **Step 2: Create the teaching_histories migration**

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teaching_histories', function (Blueprint $table) {
            $table->unsignedSmallInteger('p2t_amount')->nullable()->after('homework_link');
            $table->timestamp('p2t_paid_at')->nullable()->after('p2t_amount');
        });
    }

    public function down(): void
    {
        Schema::table('teaching_histories', function (Blueprint $table) {
            $table->dropColumn(['p2t_amount', 'p2t_paid_at']);
        });
    }
};
```

- [ ] **Step 3: Run the migrations**

Run: `php artisan migrate`
Expected: both new migrations run and show `Migrated` with no errors.

- [ ] **Step 4: Update `app/Models/Schedule.php`**

Change the `$fillable` array (currently lines 12-18):

```php
    protected $fillable = [
        'teacher_id',
        'student_id',
        'day_of_week',
        'start_time',
        'end_time',
        'default_p2t_amount',
    ];
```

- [ ] **Step 5: Update `app/Models/TeachingHistory.php`**

Replace the whole file with:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeachingHistory extends Model
{
    use HasFactory;

    protected $fillable = [
        'teacher_id',
        'student_id',
        'lesson_number',
        'taught_date',
        'time_from',
        'time_to',
        'duration',
        'video_path',
        'video_link',
        'note',
        'homework_link',
        'p2t_amount',
        'p2t_paid_at',
    ];

    protected function casts(): array
    {
        return [
            'taught_date'  => 'date',
            'p2t_paid_at'  => 'datetime',
        ];
    }

    protected function timeFrom(): Attribute
    {
        return Attribute::make(get: fn(string $v) => substr($v, 0, 5));
    }

    protected function timeTo(): Attribute
    {
        return Attribute::make(get: fn(string $v) => substr($v, 0, 5));
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function p2tBadge(): array
    {
        if ($this->p2t_amount === null) {
            return ['label' => '—', 'class' => 'bg-transparent text-secondary'];
        }

        return $this->p2t_paid_at
            ? ['label' => (string) $this->p2t_amount, 'class' => 'bg-gray-100 text-gray-600']
            : ['label' => (string) $this->p2t_amount, 'class' => 'bg-orange-100 text-orange-700'];
    }
}
```

- [ ] **Step 6: Verify via tinker**

Run: `php artisan tinker --execute="echo (new App\Models\TeachingHistory(['p2t_amount' => 150]))->p2tBadge()['label'];"`
Expected output: `150`

- [ ] **Step 7: Commit**

```bash
git add database/migrations/2026_09_05_000001_add_default_p2t_amount_to_schedules_table.php \
        database/migrations/2026_09_05_000002_add_p2t_to_teaching_histories_table.php \
        app/Models/Schedule.php app/Models/TeachingHistory.php
git commit -m "feat: add P2T columns to schedules and teaching_histories"
```

---

### Task 2: Manager Schedule create/edit — P2T default input

**Files:**
- Modify: `app/Http/Controllers/Manager/ScheduleController.php:59-65` (store validation), `:88-94` (update validation)
- Modify: `resources/views/manager/schedules/create.blade.php`
- Modify: `resources/views/manager/schedules/edit.blade.php`

**Interfaces:**
- Consumes: `Schedule::$fillable` includes `default_p2t_amount` (Task 1).
- Produces: `schedules.default_p2t_amount` gets set on create/update — consumed by Task 3 (index display) and Task 5 (Teacher's silent inheritance).

- [ ] **Step 1: Add validation rule in `store()`**

In `app/Http/Controllers/Manager/ScheduleController.php`, change the `store()` validation (lines 59-65) to:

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

- [ ] **Step 2: Add the same rule in `update()`**

Change the `update()` validation (lines 88-94) to:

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

(No other change needed in the controller — `Schedule::create($data)` / `$schedule->update($data)` already pass through whatever `validate()` returns.)

- [ ] **Step 3: Add the input to the create form**

In `resources/views/manager/schedules/create.blade.php`, insert this block right after the closing `</div>` of the "Student" field block (after line 137, before the `{{-- Day of Week --}}` comment on line 139):

```blade
                {{-- P2T --}}
                <div class="space-y-xs">
                    <label for="default_p2t_amount" class="block text-label-md font-semibold text-on-surface">
                        P2T <span class="text-secondary font-normal">(optional)</span>
                    </label>
                    <input id="default_p2t_amount" name="default_p2t_amount" type="number" min="0" max="999" inputmode="numeric"
                           value="{{ old('default_p2t_amount') }}"
                           class="w-32 border border-outline-variant rounded-lg px-md py-sm focus:border-primary focus:ring-1 focus:ring-primary/20 outline-none transition-all text-body-sm text-on-surface bg-surface-container-lowest">
                    @error('default_p2t_amount')
                        <p class="text-label-sm text-error">{{ $message }}</p>
                    @enderror
                </div>
```

- [ ] **Step 4: Add the input to the edit form**

In `resources/views/manager/schedules/edit.blade.php`, insert this block right after the closing `</div>` of the "Student" field block (after line 141, before the `{{-- Day of Week --}}` comment on line 143):

```blade
                {{-- P2T --}}
                <div class="space-y-xs">
                    <label for="default_p2t_amount" class="block text-label-md font-semibold text-on-surface">
                        P2T <span class="text-secondary font-normal">(optional)</span>
                    </label>
                    <input id="default_p2t_amount" name="default_p2t_amount" type="number" min="0" max="999" inputmode="numeric"
                           value="{{ old('default_p2t_amount', $schedule->default_p2t_amount) }}"
                           class="w-32 border border-outline-variant rounded-lg px-md py-sm focus:border-primary focus:ring-1 focus:ring-primary/20 outline-none transition-all text-body-sm text-on-surface bg-surface-container-lowest">
                    @error('default_p2t_amount')
                        <p class="text-label-sm text-error">{{ $message }}</p>
                    @enderror
                </div>
```

- [ ] **Step 5: Manual verification**

Run `php artisan serve` (or your usual dev server), log in as a manager, go to Schedules → Add Schedule, fill the form including a P2T value (e.g. `150`), submit. Confirm no validation error and the schedule saves. Edit it again and confirm the P2T field is pre-filled with `150`.

- [ ] **Step 6: Commit**

```bash
git add app/Http/Controllers/Manager/ScheduleController.php \
        resources/views/manager/schedules/create.blade.php \
        resources/views/manager/schedules/edit.blade.php
git commit -m "feat: add P2T default input to manager schedule create/edit"
```

---

### Task 3: Manager Schedule index — P2T column

**Files:**
- Modify: `resources/views/manager/schedules/index.blade.php:171-176` (header), `:193-196` (row)

**Interfaces:**
- Consumes: `schedules.default_p2t_amount` (Task 1, Task 2).

- [ ] **Step 1: Add the table header**

In `resources/views/manager/schedules/index.blade.php`, change lines 171-176 from:

```blade
                        <th class="px-lg py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Day</th>
                        <th class="px-lg py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Time</th>
                        <th class="px-lg py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Teacher</th>
                        <th class="px-lg py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Student</th>
                        <th class="px-lg py-md text-right text-label-sm font-semibold text-secondary uppercase tracking-wide">Actions</th>
```

to:

```blade
                        <th class="px-lg py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Day</th>
                        <th class="px-lg py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Time</th>
                        <th class="px-lg py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Teacher</th>
                        <th class="px-lg py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Student</th>
                        <th class="px-lg py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">P2T</th>
                        <th class="px-lg py-md text-right text-label-sm font-semibold text-secondary uppercase tracking-wide">Actions</th>
```

- [ ] **Step 2: Add the table cell**

Change lines 193-196 (the Student `<td>`) from:

```blade
                            <td class="px-lg py-md">
                                <p class="font-medium text-body-sm text-on-surface">{{ $schedule->student->user->name }}</p>
                                <p class="text-label-sm text-secondary">{{ $schedule->student->student_id }}</p>
                            </td>
```

to:

```blade
                            <td class="px-lg py-md">
                                <p class="font-medium text-body-sm text-on-surface">{{ $schedule->student->user->name }}</p>
                                <p class="text-label-sm text-secondary">{{ $schedule->student->student_id }}</p>
                            </td>
                            <td class="px-lg py-md text-body-sm text-on-surface">
                                {{ $schedule->default_p2t_amount ?? '—' }}
                            </td>
```

- [ ] **Step 3: Update the empty-state colspan**

Change `<td colspan="5" class="px-lg py-2xl text-center">` (line 218) to `<td colspan="6" class="px-lg py-2xl text-center">`.

- [ ] **Step 4: Manual verification**

Log in as manager, open Schedules list, confirm a new "P2T" column appears right of "Student" showing the value set in Task 2 (or `—` for schedules without one).

- [ ] **Step 5: Commit**

```bash
git add resources/views/manager/schedules/index.blade.php
git commit -m "feat: show P2T column in manager schedules list"
```

---

### Task 4: Vice-Manager Schedule index — P2T column (read-only)

**Files:**
- Modify: `resources/views/vice-manager/schedules/index.blade.php:157-161` (header), `:178-181` (row), `:185` (colspan)

**Interfaces:**
- Consumes: `schedules.default_p2t_amount` (Task 1).

- [ ] **Step 1: Add the table header**

Change lines 157-161 from:

```blade
                        <th class="px-lg py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Day</th>
                        <th class="px-lg py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Time</th>
                        <th class="px-lg py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Teacher</th>
                        <th class="px-lg py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Student</th>
```

to:

```blade
                        <th class="px-lg py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Day</th>
                        <th class="px-lg py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Time</th>
                        <th class="px-lg py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Teacher</th>
                        <th class="px-lg py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Student</th>
                        <th class="px-lg py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">P2T</th>
```

- [ ] **Step 2: Add the table cell**

Change lines 178-181 from:

```blade
                            <td class="px-lg py-md">
                                <p class="font-medium text-body-sm text-on-surface">{{ $schedule->student->user->name }}</p>
                                <p class="text-label-sm text-secondary">{{ $schedule->student->student_id }}</p>
                            </td>
```

to:

```blade
                            <td class="px-lg py-md">
                                <p class="font-medium text-body-sm text-on-surface">{{ $schedule->student->user->name }}</p>
                                <p class="text-label-sm text-secondary">{{ $schedule->student->student_id }}</p>
                            </td>
                            <td class="px-lg py-md text-body-sm text-on-surface">
                                {{ $schedule->default_p2t_amount ?? '—' }}
                            </td>
```

- [ ] **Step 3: Update the empty-state colspan**

Change `<td colspan="4" class="px-lg py-2xl text-center">` (line 185) to `<td colspan="5" class="px-lg py-2xl text-center">`.

- [ ] **Step 4: Manual verification**

Log in as vice-manager, open Schedules list, confirm the same P2T column appears, values matching what Manager sees, with no edit control.

- [ ] **Step 5: Commit**

```bash
git add resources/views/vice-manager/schedules/index.blade.php
git commit -m "feat: show P2T column in vice-manager schedules list"
```

---

### Task 5: Teacher store() — silent P2T default inheritance

**Files:**
- Modify: `app/Http/Controllers/Teacher/TeachingHistoryController.php:131-143`

**Interfaces:**
- Consumes: `Schedule::$fillable` includes `default_p2t_amount` (Task 1); `Schedule` is already imported in this file.
- Produces: newly created `teaching_histories` rows get `p2t_amount` pre-filled — consumed visually by Tasks 6, 8, 9, 11, 12, 13, 14.

- [ ] **Step 1: Add the lookup and include it in the insert payload**

In `app/Http/Controllers/Teacher/TeachingHistoryController.php`, change the `store()` method's tail (currently lines 131-143):

```php
        TeachingHistory::create([
            'teacher_id'    => $teacher->id,
            'student_id'    => $data['student_id'],
            'lesson_number' => $lessonNumber,
            'taught_date'   => $data['taught_date'],
            'time_from'     => $data['time_from'],
            'time_to'       => $data['time_to'],
            'duration'      => $data['duration'],
            'note'          => $data['note'] ?? null,
            'homework_link' => $data['homework_link'] ?? null,
            'video_path'    => $videoPath,
            'video_link'    => $videoLink,
        ]);
```

to:

```php
        $defaultP2t = Schedule::where('teacher_id', $teacher->id)
            ->where('student_id', $data['student_id'])
            ->value('default_p2t_amount');

        TeachingHistory::create([
            'teacher_id'    => $teacher->id,
            'student_id'    => $data['student_id'],
            'lesson_number' => $lessonNumber,
            'taught_date'   => $data['taught_date'],
            'time_from'     => $data['time_from'],
            'time_to'       => $data['time_to'],
            'duration'      => $data['duration'],
            'note'          => $data['note'] ?? null,
            'homework_link' => $data['homework_link'] ?? null,
            'video_path'    => $videoPath,
            'video_link'    => $videoLink,
            'p2t_amount'    => $defaultP2t,
        ]);
```

This is the only change in `Teacher/*` for this whole feature. `$defaultP2t` is never rendered anywhere in the teacher-facing form or response.

- [ ] **Step 2: Manual verification**

Via `php artisan tinker`, set a `default_p2t_amount` on an existing Schedule row (e.g. `Schedule::first()->update(['default_p2t_amount' => 150])`). Log in as the matching teacher, log a new teaching session for that same student, submit. Then, as manager, open Teaching Histories and confirm the new row's `p2t_amount` is `150` (you can check via `TeachingHistory::latest()->first()->p2t_amount` in tinker before Task 6's UI exists).

- [ ] **Step 3: Commit**

```bash
git add app/Http/Controllers/Teacher/TeachingHistoryController.php
git commit -m "feat: inherit P2T default from matching schedule on teacher lesson log"
```

---

### Task 6: Manager Teaching History index — P2T column, paid toggle, note truncation

**Files:**
- Modify: `app/Http/Controllers/Manager/TeachingHistoryManagerController.php` (add `toggleP2tPaid` method + `JsonResponse` import)
- Modify: `routes/web.php:76` (add route)
- Modify: `resources/views/manager/histories/index.blade.php` (header, row, note truncation, JS)

**Interfaces:**
- Consumes: `TeachingHistory::p2tBadge()` (Task 1).
- Produces: route `manager.histories.toggle-p2t-paid` (PATCH) — not consumed elsewhere, this is the terminal endpoint for this UI interaction.

- [ ] **Step 1: Add the controller method**

In `app/Http/Controllers/Manager/TeachingHistoryManagerController.php`, add this import alongside the existing ones (after line 9, `use Illuminate\Http\Request;`):

```php
use Illuminate\Http\JsonResponse;
```

Then add this new method right after `destroy()` (after line 165, before the closing `private function checkConflict`):

```php
    public function toggleP2tPaid(TeachingHistory $history): JsonResponse
    {
        $history->update(['p2t_paid_at' => $history->p2t_paid_at ? null : now()]);

        return response()->json($history->fresh()->p2tBadge());
    }
```

- [ ] **Step 2: Add the route**

In `routes/web.php`, right after line 76 (`Route::delete('histories/{history}/video', ...)->name('histories.deleteVideo');`), add:

```php
        Route::patch('histories/{history}/toggle-p2t-paid', [TeachingHistoryManagerController::class, 'toggleP2tPaid'])->name('histories.toggle-p2t-paid');
```

- [ ] **Step 3: Add the table header**

In `resources/views/manager/histories/index.blade.php`, change lines 176-180 from:

```blade
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide whitespace-nowrap">Session</th>
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Teacher</th>
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Student</th>
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Details</th>
                        <th class="px-md py-md text-right text-label-sm font-semibold text-secondary uppercase tracking-wide">Actions</th>
```

to:

```blade
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide whitespace-nowrap">Session</th>
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Teacher</th>
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Student</th>
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">P2T</th>
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Details</th>
                        <th class="px-md py-md text-right text-label-sm font-semibold text-secondary uppercase tracking-wide">Actions</th>
```

- [ ] **Step 4: Add the P2T cell and truncate the note**

Insert a new `<td>` between the Student `<td>` (ends line 213) and the Details `<td>` (starts line 216):

```blade
                            {{-- P2T --}}
                            <td class="px-md py-md align-top">
                                @php $badge = $history->p2tBadge(); @endphp
                                <button type="button"
                                        id="p2t-badge-{{ $history->id }}"
                                        onclick="toggleP2tPaid({{ $history->id }})"
                                        title="Click to toggle paid status"
                                        class="inline-flex items-center justify-center min-w-[2.5rem] px-sm py-xs rounded-full text-label-sm font-semibold hover:brightness-95 transition-all {{ $badge['class'] }}">
                                    {{ $badge['label'] }}
                                </button>
                            </td>
```

Then, in the existing Details `<td>` (lines 216-248), change the note line (line 239) from:

```blade
                                    <p class="text-label-sm text-secondary mt-xs truncate max-w-xs">{{ $history->note }}</p>
```

to:

```blade
                                    <p class="text-label-sm text-secondary mt-xs">{{ Str::limit($history->note, 4) }}</p>
```

- [ ] **Step 5: Update the empty-state colspan**

Change `<td colspan="5" class="px-lg py-2xl text-center">` (line 277) to `<td colspan="6" class="px-lg py-2xl text-center">`.

- [ ] **Step 6: Add the toggle JS**

Right before the closing `</x-app-layout>` tag (end of file), add:

```blade
<script>
async function toggleP2tPaid(id) {
    const res = await fetch(`/manager/histories/${id}/toggle-p2t-paid`, {
        method: 'PATCH',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            'Accept': 'application/json',
        },
    });
    if (!res.ok) return;
    const badge = await res.json();
    const el = document.getElementById('p2t-badge-' + id);
    if (el) {
        el.textContent = badge.label;
        el.className = 'inline-flex items-center justify-center min-w-[2.5rem] px-sm py-xs rounded-full text-label-sm font-semibold hover:brightness-95 transition-all ' + badge.class;
    }
}
</script>
```

- [ ] **Step 7: Manual verification**

Log in as manager, open Teaching Histories. Confirm the P2T column shows an orange badge with the number for the row created in Task 5 (and `—` for rows without a value). Click the badge: it should switch to gray without a page reload. Click again: it switches back to orange. Confirm the note text under Details now shows only ~4 characters + `…`.

- [ ] **Step 8: Commit**

```bash
git add app/Http/Controllers/Manager/TeachingHistoryManagerController.php routes/web.php \
        resources/views/manager/histories/index.blade.php
git commit -m "feat: add P2T column and paid-toggle to manager teaching history list"
```

---

### Task 7: Manager Teaching History index — filtered P2T total

**Files:**
- Modify: `app/Http/Controllers/Manager/TeachingHistoryManagerController.php:17-48` (`index()`)
- Modify: `resources/views/manager/histories/index.blade.php:148-167` (filter buttons row)

**Interfaces:**
- Consumes: same filter conditions already applied in `index()`.

- [ ] **Step 1: Compute the total in the controller**

In `TeachingHistoryManagerController::index()`, change:

```php
        $histories = $query->orderByDesc('taught_date')->orderByDesc('time_from')->paginate(10)->withQueryString();
        $teachers  = Teacher::with('user')->orderBy('id')->get();
        $students  = Student::with('user')->orderBy('id')->get();

        return view('manager.histories.index', compact('histories', 'teachers', 'students'));
```

to:

```php
        $p2tTotal  = (clone $query)->sum('p2t_amount');
        $histories = $query->orderByDesc('taught_date')->orderByDesc('time_from')->paginate(10)->withQueryString();
        $teachers  = Teacher::with('user')->orderBy('id')->get();
        $students  = Student::with('user')->orderBy('id')->get();

        return view('manager.histories.index', compact('histories', 'teachers', 'students', 'p2tTotal'));
```

- [ ] **Step 2: Add the total box to the filter form**

In `resources/views/manager/histories/index.blade.php`, change the "Buttons" block (lines 153-167):

```blade
            {{-- Buttons --}}
            <div class="flex gap-sm">
                <button type="submit"
                        class="inline-flex items-center gap-xs bg-primary-container text-on-primary font-label-md px-md py-sm rounded-lg hover:brightness-110 transition-all active:scale-95 shrink-0">
                    <span class="material-symbols-outlined text-[16px]">filter_alt</span>
                    Filter
                </button>
                @if(request()->anyFilled(['teacher_id', 'student_id', 'date_from', 'date_to', 'time_from', 'time_to', 'duration']))
                    <a href="{{ route('manager.histories.index') }}"
                       class="inline-flex items-center px-sm py-sm text-secondary hover:text-on-surface transition-colors shrink-0"
                       title="Clear filters">
                        <span class="material-symbols-outlined text-[18px]">close</span>
                    </a>
                @endif
            </div>
```

to:

```blade
            {{-- P2T total + Buttons --}}
            <div class="flex items-end gap-sm">
                <div class="shrink-0">
                    <label class="block text-label-sm font-semibold text-secondary uppercase tracking-wide">P2T</label>
                    <div class="px-md py-sm bg-surface-container border border-outline-variant rounded-lg text-body-sm font-semibold text-on-surface whitespace-nowrap">
                        {{ $p2tTotal }}
                    </div>
                </div>
                <button type="submit"
                        class="inline-flex items-center gap-xs bg-primary-container text-on-primary font-label-md px-md py-sm rounded-lg hover:brightness-110 transition-all active:scale-95 shrink-0">
                    <span class="material-symbols-outlined text-[16px]">filter_alt</span>
                    Filter
                </button>
                @if(request()->anyFilled(['teacher_id', 'student_id', 'date_from', 'date_to', 'time_from', 'time_to', 'duration']))
                    <a href="{{ route('manager.histories.index') }}"
                       class="inline-flex items-center px-sm py-sm text-secondary hover:text-on-surface transition-colors shrink-0"
                       title="Clear filters">
                        <span class="material-symbols-outlined text-[18px]">close</span>
                    </a>
                @endif
            </div>
```

- [ ] **Step 3: Manual verification**

Log in as manager, open Teaching Histories, filter by a date range that includes a few known P2T values, click Filter, confirm the "P2T" box shows their sum, and that it changes correctly when the filter changes.

- [ ] **Step 4: Commit**

```bash
git add app/Http/Controllers/Manager/TeachingHistoryManagerController.php \
        resources/views/manager/histories/index.blade.php
git commit -m "feat: show filtered P2T total on manager teaching history list"
```

---

### Task 8: Manager Teaching History edit — P2T amount input

**Files:**
- Modify: `app/Http/Controllers/Manager/TeachingHistoryManagerController.php:66-125` (`update()`)
- Modify: `resources/views/manager/histories/edit.blade.php`

**Interfaces:**
- Consumes: `teaching_histories.p2t_amount` (Task 1).

- [ ] **Step 1: Add validation + payload field in `update()`**

Change the `$rules` array (lines 68-78) from:

```php
        $rules = [
            'teacher_id'  => ['required', 'exists:teachers,id'],
            'student_id'  => ['required', 'exists:students,id'],
            'taught_date' => ['required', 'date'],
            'time_from'   => ['required', 'date_format:H:i'],
            'time_to'     => ['required', 'date_format:H:i', 'after:time_from'],
            'duration'    => ['required', 'in:25,50,90'],
            'note'          => ['nullable', 'string', 'max:2000'],
            'homework_link' => ['nullable', 'url', 'max:500'],
            'video_type'    => ['required', 'in:file,link'],
        ];
```

to:

```php
        $rules = [
            'teacher_id'  => ['required', 'exists:teachers,id'],
            'student_id'  => ['required', 'exists:students,id'],
            'taught_date' => ['required', 'date'],
            'time_from'   => ['required', 'date_format:H:i'],
            'time_to'     => ['required', 'date_format:H:i', 'after:time_from'],
            'duration'    => ['required', 'in:25,50,90'],
            'note'          => ['nullable', 'string', 'max:2000'],
            'homework_link' => ['nullable', 'url', 'max:500'],
            'video_type'    => ['required', 'in:file,link'],
            'p2t_amount'    => ['nullable', 'integer', 'min:0', 'max:999'],
        ];
```

Then change the `$history->update([...])` call (lines 110-121) from:

```php
        $history->update([
            'teacher_id'  => $data['teacher_id'],
            'student_id'  => $data['student_id'],
            'taught_date' => $data['taught_date'],
            'time_from'   => $data['time_from'],
            'time_to'     => $data['time_to'],
            'duration'    => $data['duration'],
            'note'          => $data['note'] ?? null,
            'homework_link' => $data['homework_link'] ?? null,
            'video_path'    => $videoPath,
            'video_link'    => $videoLink,
        ]);
```

to:

```php
        $history->update([
            'teacher_id'  => $data['teacher_id'],
            'student_id'  => $data['student_id'],
            'taught_date' => $data['taught_date'],
            'time_from'   => $data['time_from'],
            'time_to'     => $data['time_to'],
            'duration'    => $data['duration'],
            'note'          => $data['note'] ?? null,
            'homework_link' => $data['homework_link'] ?? null,
            'video_path'    => $videoPath,
            'video_link'    => $videoLink,
            'p2t_amount'    => $data['p2t_amount'] ?? null,
        ]);
```

Note this deliberately never touches `p2t_paid_at` — editing the amount does not change the paid/unpaid state.

- [ ] **Step 2: Add the input to the edit view**

In `resources/views/manager/histories/edit.blade.php`, insert this block right after the closing `</div>` of the "Duration" field (after line 221, before the `{{-- Note/Homework --}}` comment on line 223):

```blade
                {{-- P2T --}}
                <div class="space-y-xs">
                    <label for="p2t_amount" class="block text-label-md font-semibold text-on-surface">
                        P2T <span class="text-secondary font-normal">(optional)</span>
                    </label>
                    <input id="p2t_amount" name="p2t_amount" type="number" min="0" max="999" inputmode="numeric"
                           value="{{ old('p2t_amount', $history->p2t_amount) }}"
                           class="w-32 border border-outline-variant rounded-lg px-md py-sm focus:border-primary focus:ring-1 focus:ring-primary/20 outline-none transition-all text-body-sm text-on-surface bg-surface-container-lowest">
                    @error('p2t_amount')
                        <p class="text-label-sm text-error">{{ $message }}</p>
                    @enderror
                </div>
```

- [ ] **Step 3: Manual verification**

Log in as manager, open a teaching history record's Edit page, confirm the P2T field shows its current value, change it, save, and confirm the new value shows in the list (Task 6's column) and the paid/unpaid color is unchanged.

- [ ] **Step 4: Commit**

```bash
git add app/Http/Controllers/Manager/TeachingHistoryManagerController.php \
        resources/views/manager/histories/edit.blade.php
git commit -m "feat: allow editing P2T amount per teaching history record"
```

---

### Task 9: Vice-Manager Teaching History index — P2T column + note truncation

**Files:**
- Modify: `resources/views/vice-manager/histories/index.blade.php`

**Interfaces:**
- Consumes: `TeachingHistory::p2tBadge()` (Task 1).

- [ ] **Step 1: Add the table header**

Change lines 164-168 from:

```blade
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide whitespace-nowrap">Session</th>
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Teacher</th>
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Student</th>
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Details</th>
                        <th class="px-md py-md text-right text-label-sm font-semibold text-secondary uppercase tracking-wide">Actions</th>
```

to:

```blade
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide whitespace-nowrap">Session</th>
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Teacher</th>
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Student</th>
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">P2T</th>
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Details</th>
                        <th class="px-md py-md text-right text-label-sm font-semibold text-secondary uppercase tracking-wide">Actions</th>
```

- [ ] **Step 2: Add the read-only P2T cell and truncate the note**

Insert a new `<td>` between the Student `<td>` (ends line 195) and the Details `<td>` (starts line 196):

```blade
                            {{-- P2T --}}
                            <td class="px-md py-md align-top">
                                @php $badge = $history->p2tBadge(); @endphp
                                <span class="inline-flex items-center justify-center min-w-[2.5rem] px-sm py-xs rounded-full text-label-sm font-semibold {{ $badge['class'] }}">
                                    {{ $badge['label'] }}
                                </span>
                            </td>
```

Then change the note line (line 219) from:

```blade
                                    <p class="text-label-sm text-secondary mt-xs truncate max-w-xs">{{ $history->note }}</p>
```

to:

```blade
                                    <p class="text-label-sm text-secondary mt-xs">{{ Str::limit($history->note, 4) }}</p>
```

- [ ] **Step 3: Update the empty-state colspan**

Change `<td colspan="5" class="px-lg py-2xl text-center">` (line 241) to `<td colspan="6" class="px-lg py-2xl text-center">`.

- [ ] **Step 4: Manual verification**

Log in as vice-manager, open Teaching Histories, confirm the P2T column shows the same badges/colors as Manager, with no click behavior (clicking does nothing).

- [ ] **Step 5: Commit**

```bash
git add resources/views/vice-manager/histories/index.blade.php
git commit -m "feat: show read-only P2T column in vice-manager teaching history list"
```

---

### Task 10: Vice-Manager Teaching History index — filtered P2T total

**Files:**
- Modify: `app/Http/Controllers/ViceManager/TeachingHistoryController.php:15-46` (`index()`)
- Modify: `resources/views/vice-manager/histories/index.blade.php` (filter buttons row)

**Interfaces:**
- Consumes: same filter conditions already applied in `index()`.

- [ ] **Step 1: Compute the total in the controller**

Change:

```php
        $histories = $query->orderByDesc('taught_date')->orderByDesc('time_from')->paginate(10)->withQueryString();
        $teachers  = Teacher::with('user')->orderBy('id')->get();
        $students  = Student::with('user')->orderBy('id')->get();

        return view('vice-manager.histories.index', compact('histories', 'teachers', 'students'));
```

to:

```php
        $p2tTotal  = (clone $query)->sum('p2t_amount');
        $histories = $query->orderByDesc('taught_date')->orderByDesc('time_from')->paginate(10)->withQueryString();
        $teachers  = Teacher::with('user')->orderBy('id')->get();
        $students  = Student::with('user')->orderBy('id')->get();

        return view('vice-manager.histories.index', compact('histories', 'teachers', 'students', 'p2tTotal'));
```

- [ ] **Step 2: Add the total box to the filter form**

In `resources/views/vice-manager/histories/index.blade.php`, change the buttons block (lines 142-155):

```blade
            <div class="flex gap-sm">
                <button type="submit"
                        class="inline-flex items-center gap-xs bg-primary-container text-on-primary font-label-md px-md py-sm rounded-lg hover:brightness-110 transition-all active:scale-95 shrink-0">
                    <span class="material-symbols-outlined text-[16px]">filter_alt</span>
                    Filter
                </button>
                @if(request()->anyFilled(['teacher_id', 'student_id', 'date_from', 'date_to', 'time_from', 'time_to', 'duration']))
                    <a href="{{ route('vice-manager.histories.index') }}"
                       class="inline-flex items-center px-sm py-sm text-secondary hover:text-on-surface transition-colors shrink-0"
                       title="Clear filters">
                        <span class="material-symbols-outlined text-[18px]">close</span>
                    </a>
                @endif
            </div>
```

to:

```blade
            <div class="flex items-end gap-sm">
                <div class="shrink-0">
                    <label class="block text-label-sm font-semibold text-secondary uppercase tracking-wide">P2T</label>
                    <div class="px-md py-sm bg-surface-container border border-outline-variant rounded-lg text-body-sm font-semibold text-on-surface whitespace-nowrap">
                        {{ $p2tTotal }}
                    </div>
                </div>
                <button type="submit"
                        class="inline-flex items-center gap-xs bg-primary-container text-on-primary font-label-md px-md py-sm rounded-lg hover:brightness-110 transition-all active:scale-95 shrink-0">
                    <span class="material-symbols-outlined text-[16px]">filter_alt</span>
                    Filter
                </button>
                @if(request()->anyFilled(['teacher_id', 'student_id', 'date_from', 'date_to', 'time_from', 'time_to', 'duration']))
                    <a href="{{ route('vice-manager.histories.index') }}"
                       class="inline-flex items-center px-sm py-sm text-secondary hover:text-on-surface transition-colors shrink-0"
                       title="Clear filters">
                        <span class="material-symbols-outlined text-[18px]">close</span>
                    </a>
                @endif
            </div>
```

- [ ] **Step 3: Manual verification**

Log in as vice-manager, filter Teaching Histories the same way as in Task 7's manager test, confirm the total matches exactly.

- [ ] **Step 4: Commit**

```bash
git add app/Http/Controllers/ViceManager/TeachingHistoryController.php \
        resources/views/vice-manager/histories/index.blade.php
git commit -m "feat: show filtered P2T total on vice-manager teaching history list"
```

---

### Task 11: Manager Teacher show — P2T column, note truncation, filtered total

**Files:**
- Modify: `app/Http/Controllers/Manager/TeacherController.php:65-91` (`show()`)
- Modify: `resources/views/manager/teachers/show.blade.php`

**Interfaces:**
- Consumes: `TeachingHistory::p2tBadge()` (Task 1); same filter conditions already applied in `show()`.

- [ ] **Step 1: Compute the total in the controller**

Change:

```php
        $histories = $query->paginate(20)->withQueryString();

        return view('manager.teachers.show', compact('teacher', 'histories', 'historyStudents', 'historyStudentIds', 'totalHistories'));
```

to:

```php
        $p2tTotal  = (clone $query)->sum('p2t_amount');
        $histories = $query->paginate(20)->withQueryString();

        return view('manager.teachers.show', compact('teacher', 'histories', 'historyStudents', 'historyStudentIds', 'totalHistories', 'p2tTotal'));
```

- [ ] **Step 2: Add the total box to the filter form**

Change the "Buttons" cell in the filter form (lines 206-219):

```blade
                    <div class="flex items-end gap-sm">
                        <button type="submit"
                                class="inline-flex items-center gap-xs text-label-sm bg-primary-container text-on-primary px-md py-sm rounded-lg hover:brightness-110 transition-all">
                            <span class="material-symbols-outlined text-[16px]">filter_list</span>
                            Apply
                        </button>
                        @if(request()->hasAny(['student_id','date_from','date_to','duration','time_from','time_to']))
                            <a href="{{ route('manager.teachers.show', $teacher) }}"
                               class="inline-flex items-center gap-xs text-label-sm text-secondary hover:text-on-surface transition-colors py-sm">
                                <span class="material-symbols-outlined text-[18px]">close</span>
                                Clear
                            </a>
                        @endif
                    </div>
```

to:

```blade
                    <div class="flex items-end gap-sm">
                        <div class="shrink-0">
                            <label class="block text-label-sm font-semibold text-secondary uppercase tracking-wide">P2T</label>
                            <div class="px-md py-sm bg-surface-container border border-outline-variant rounded-lg text-body-sm font-semibold text-on-surface whitespace-nowrap">
                                {{ $p2tTotal }}
                            </div>
                        </div>
                        <button type="submit"
                                class="inline-flex items-center gap-xs text-label-sm bg-primary-container text-on-primary px-md py-sm rounded-lg hover:brightness-110 transition-all">
                            <span class="material-symbols-outlined text-[16px]">filter_list</span>
                            Apply
                        </button>
                        @if(request()->hasAny(['student_id','date_from','date_to','duration','time_from','time_to']))
                            <a href="{{ route('manager.teachers.show', $teacher) }}"
                               class="inline-flex items-center gap-xs text-label-sm text-secondary hover:text-on-surface transition-colors py-sm">
                                <span class="material-symbols-outlined text-[18px]">close</span>
                                Clear
                            </a>
                        @endif
                    </div>
```

- [ ] **Step 3: Add the table header**

Change lines 227-233:

```blade
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Date</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Student</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Lesson</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Duration</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Video</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Note/Homework</th>
                            <th class="px-lg py-sm text-right text-label-sm font-semibold text-secondary">Actions</th>
```

to:

```blade
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Date</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Student</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Lesson</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Duration</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Video</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Note/Homework</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">P2T</th>
                            <th class="px-lg py-sm text-right text-label-sm font-semibold text-secondary">Actions</th>
```

- [ ] **Step 4: Truncate the note and add the P2T cell**

Change the Note/Homework `<td>` (lines 277-283) from:

```blade
                                <td class="px-lg py-md">
                                    @if($h->note)
                                        <span class="block truncate text-body-sm text-secondary max-w-[180px]">{{ $h->note }}</span>
                                    @else
                                        <span class="text-secondary">—</span>
                                    @endif
                                </td>
```

to:

```blade
                                <td class="px-lg py-md">
                                    @if($h->note)
                                        <span class="block text-body-sm text-secondary">{{ Str::limit($h->note, 4) }}</span>
                                    @else
                                        <span class="text-secondary">—</span>
                                    @endif
                                </td>
                                <td class="px-lg py-md">
                                    @php $badge = $h->p2tBadge(); @endphp
                                    <span class="inline-flex items-center justify-center min-w-[2.5rem] px-sm py-xs rounded-full text-label-sm font-semibold {{ $badge['class'] }}">
                                        {{ $badge['label'] }}
                                    </span>
                                </td>
```

- [ ] **Step 5: Update the empty-state colspan**

Change `<td colspan="7" class="px-lg py-xl text-center text-secondary">` (line 294) to `<td colspan="8" class="px-lg py-xl text-center text-secondary">`.

- [ ] **Step 6: Manual verification**

Log in as manager, open a teacher's profile, confirm P2T column + total box appear and the total matches the sum of the visible rows for at least two different filter combinations.

- [ ] **Step 7: Commit**

```bash
git add app/Http/Controllers/Manager/TeacherController.php \
        resources/views/manager/teachers/show.blade.php
git commit -m "feat: add P2T column and filtered total to manager teacher profile"
```

---

### Task 12: Manager Student show — P2T column, note truncation, filtered total

**Files:**
- Modify: `app/Http/Controllers/Manager/StudentController.php:67-93` (`show()`)
- Modify: `resources/views/manager/students/show.blade.php`

**Interfaces:**
- Consumes: `TeachingHistory::p2tBadge()` (Task 1); same filter conditions already applied in `show()`.

- [ ] **Step 1: Compute the total in the controller**

Change:

```php
        $histories = $query->paginate(20)->withQueryString();

        return view('manager.students.show', compact('student', 'histories', 'historyTeachers', 'historyTeacherIds', 'totalHistories'));
```

to:

```php
        $p2tTotal  = (clone $query)->sum('p2t_amount');
        $histories = $query->paginate(20)->withQueryString();

        return view('manager.students.show', compact('student', 'histories', 'historyTeachers', 'historyTeacherIds', 'totalHistories', 'p2tTotal'));
```

- [ ] **Step 2: Add the total box to the filter form**

Change the "Buttons" cell (lines 211-224):

```blade
                    <div class="flex items-end gap-sm">
                        <button type="submit"
                                class="inline-flex items-center gap-xs text-label-sm bg-primary-container text-on-primary px-md py-sm rounded-lg hover:brightness-110 transition-all">
                            <span class="material-symbols-outlined text-[16px]">filter_list</span>
                            Apply
                        </button>
                        @if(request()->hasAny(['teacher_id','date_from','date_to','duration','time_from','time_to']))
                            <a href="{{ route('manager.students.show', $student) }}"
                               class="inline-flex items-center gap-xs text-label-sm text-secondary hover:text-on-surface transition-colors py-sm">
                                <span class="material-symbols-outlined text-[18px]">close</span>
                                Clear
                            </a>
                        @endif
                    </div>
```

to:

```blade
                    <div class="flex items-end gap-sm">
                        <div class="shrink-0">
                            <label class="block text-label-sm font-semibold text-secondary uppercase tracking-wide">P2T</label>
                            <div class="px-md py-sm bg-surface-container border border-outline-variant rounded-lg text-body-sm font-semibold text-on-surface whitespace-nowrap">
                                {{ $p2tTotal }}
                            </div>
                        </div>
                        <button type="submit"
                                class="inline-flex items-center gap-xs text-label-sm bg-primary-container text-on-primary px-md py-sm rounded-lg hover:brightness-110 transition-all">
                            <span class="material-symbols-outlined text-[16px]">filter_list</span>
                            Apply
                        </button>
                        @if(request()->hasAny(['teacher_id','date_from','date_to','duration','time_from','time_to']))
                            <a href="{{ route('manager.students.show', $student) }}"
                               class="inline-flex items-center gap-xs text-label-sm text-secondary hover:text-on-surface transition-colors py-sm">
                                <span class="material-symbols-outlined text-[18px]">close</span>
                                Clear
                            </a>
                        @endif
                    </div>
```

- [ ] **Step 3: Add the table header**

Change lines 232-238:

```blade
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Teacher</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Lesson</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Date</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Duration</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Video</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Note/Homework</th>
                            <th class="px-lg py-sm text-right text-label-sm font-semibold text-secondary">Actions</th>
```

to:

```blade
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Teacher</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Lesson</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Date</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Duration</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Video</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Note/Homework</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">P2T</th>
                            <th class="px-lg py-sm text-right text-label-sm font-semibold text-secondary">Actions</th>
```

- [ ] **Step 4: Truncate the note and add the P2T cell**

Change the Note/Homework `<td>` (lines 282-288) from:

```blade
                                <td class="px-lg py-md">
                                    @if($h->note)
                                        <span class="block truncate text-body-sm text-secondary max-w-[180px]">{{ $h->note }}</span>
                                    @else
                                        <span class="text-secondary">—</span>
                                    @endif
                                </td>
```

to:

```blade
                                <td class="px-lg py-md">
                                    @if($h->note)
                                        <span class="block text-body-sm text-secondary">{{ Str::limit($h->note, 4) }}</span>
                                    @else
                                        <span class="text-secondary">—</span>
                                    @endif
                                </td>
                                <td class="px-lg py-md">
                                    @php $badge = $h->p2tBadge(); @endphp
                                    <span class="inline-flex items-center justify-center min-w-[2.5rem] px-sm py-xs rounded-full text-label-sm font-semibold {{ $badge['class'] }}">
                                        {{ $badge['label'] }}
                                    </span>
                                </td>
```

- [ ] **Step 5: Update the empty-state colspan**

Change `<td colspan="7" class="px-lg py-xl text-center text-secondary">` (line 299) to `<td colspan="8" class="px-lg py-xl text-center text-secondary">`.

- [ ] **Step 6: Manual verification**

Log in as manager, open a student's profile, confirm P2T column + total box appear and the total matches the sum of the visible rows for at least two different filter combinations.

- [ ] **Step 7: Commit**

```bash
git add app/Http/Controllers/Manager/StudentController.php \
        resources/views/manager/students/show.blade.php
git commit -m "feat: add P2T column and filtered total to manager student profile"
```

---

### Task 13: Vice-Manager Teacher show — P2T column, note truncation, client-side total

**Files:**
- Modify: `resources/views/vice-manager/teachers/show.blade.php`

**Interfaces:**
- Consumes: `TeachingHistory::p2tBadge()` (Task 1). No controller change — this page loads all of `$teacher->teachingHistories` unpaginated and filters client-side via Alpine, so the total is computed the same way (in Alpine), not via a backend query.

- [ ] **Step 1: Extend the Alpine `x-data` with a `rows` array and a `p2tTotal` getter**

Change the wrapping `<div>`'s `x-data` (lines 148-160):

```blade
        <div class="bg-surface-container-lowest border border-outline-variant rounded-xl shadow-sm overflow-hidden"
             x-data="{
                 fs: '', fd: '', ft: '', fdu: '', ftf: '', ftt: '',
                 ok(s, d, du, tf) {
                     if (this.fs  && s  !== this.fs)  return false;
                     if (this.fd  && d  < this.fd)   return false;
                     if (this.ft  && d  > this.ft)   return false;
                     if (this.fdu && du !== this.fdu) return false;
                     if (this.ftf && tf < this.ftf)  return false;
                     if (this.ftt && tf > this.ftt)  return false;
                     return true;
                 }
             }">
```

to:

```blade
        <div class="bg-surface-container-lowest border border-outline-variant rounded-xl shadow-sm overflow-hidden"
             x-data="{
                 fs: '', fd: '', ft: '', fdu: '', ftf: '', ftt: '',
                 rows: @json($teacher->teachingHistories->map(fn($h) => [
                     's'   => (string) $h->student_id,
                     'd'   => $h->taught_date->format('Y-m-d'),
                     'du'  => (string) $h->duration,
                     'tf'  => $h->time_from,
                     'p2t' => $h->p2t_amount,
                 ])),
                 ok(s, d, du, tf) {
                     if (this.fs  && s  !== this.fs)  return false;
                     if (this.fd  && d  < this.fd)   return false;
                     if (this.ft  && d  > this.ft)   return false;
                     if (this.fdu && du !== this.fdu) return false;
                     if (this.ftf && tf < this.ftf)  return false;
                     if (this.ftt && tf > this.ftt)  return false;
                     return true;
                 },
                 get p2tTotal() {
                     return this.rows.filter(r => this.ok(r.s, r.d, r.du, r.tf))
                         .reduce((sum, r) => sum + (r.p2t || 0), 0);
                 }
             }">
```

- [ ] **Step 2: Add the total box next to "Clear filters"**

Change the "Clear filters" cell (lines 204-211):

```blade
                    <div class="flex items-end">
                        <button type="button" @click="fs=''; fd=''; ft=''; fdu=''; ftf=''; ftt=''"
                                x-show="fs || fd || ft || fdu || ftf || ftt" x-cloak
                                class="inline-flex items-center gap-xs text-label-sm text-secondary hover:text-on-surface transition-colors py-sm">
                            <span class="material-symbols-outlined text-[18px]">close</span>
                            Clear filters
                        </button>
                    </div>
```

to:

```blade
                    <div class="flex items-end gap-sm">
                        <div class="shrink-0">
                            <label class="block text-label-sm font-semibold text-secondary uppercase tracking-wide">P2T</label>
                            <div class="px-md py-sm bg-surface-container border border-outline-variant rounded-lg text-body-sm font-semibold text-on-surface whitespace-nowrap" x-text="p2tTotal"></div>
                        </div>
                        <button type="button" @click="fs=''; fd=''; ft=''; fdu=''; ftf=''; ftt=''"
                                x-show="fs || fd || ft || fdu || ftf || ftt" x-cloak
                                class="inline-flex items-center gap-xs text-label-sm text-secondary hover:text-on-surface transition-colors py-sm">
                            <span class="material-symbols-outlined text-[18px]">close</span>
                            Clear filters
                        </button>
                    </div>
```

- [ ] **Step 3: Add the table header**

Change lines 219-225:

```blade
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Date</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Student</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Lesson</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Duration</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Video</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Note/Homework</th>
                            <th class="px-lg py-sm text-right text-label-sm font-semibold text-secondary">Actions</th>
```

to:

```blade
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Date</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Student</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Lesson</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Duration</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Video</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Note/Homework</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">P2T</th>
                            <th class="px-lg py-sm text-right text-label-sm font-semibold text-secondary">Actions</th>
```

- [ ] **Step 4: Truncate the note and add the P2T cell**

Change the Note/Homework `<td>` (lines 270-276) from:

```blade
                                <td class="px-lg py-md">
                                    @if($h->note)
                                        <span class="block truncate text-body-sm text-secondary max-w-[180px]">{{ $h->note }}</span>
                                    @else
                                        <span class="text-secondary">—</span>
                                    @endif
                                </td>
```

to:

```blade
                                <td class="px-lg py-md">
                                    @if($h->note)
                                        <span class="block text-body-sm text-secondary">{{ Str::limit($h->note, 4) }}</span>
                                    @else
                                        <span class="text-secondary">—</span>
                                    @endif
                                </td>
                                <td class="px-lg py-md">
                                    @php $badge = $h->p2tBadge(); @endphp
                                    <span class="inline-flex items-center justify-center min-w-[2.5rem] px-sm py-xs rounded-full text-label-sm font-semibold {{ $badge['class'] }}">
                                        {{ $badge['label'] }}
                                    </span>
                                </td>
```

- [ ] **Step 5: Update the empty-state colspan**

Change `<td colspan="7" class="px-lg py-xl text-center text-secondary">` (line 287) to `<td colspan="8" class="px-lg py-xl text-center text-secondary">`.

- [ ] **Step 6: Manual verification**

Log in as vice-manager, open a teacher's profile, confirm the P2T column shows and the "P2T" total box updates live (no page reload) as the client-side filters (Student/Duration dropdowns, date/time inputs) change, matching the sum you'd expect from the visible rows.

- [ ] **Step 7: Commit**

```bash
git add resources/views/vice-manager/teachers/show.blade.php
git commit -m "feat: add P2T column and client-side total to vice-manager teacher profile"
```

---

### Task 14: Vice-Manager Student show — P2T column, note truncation, client-side total

**Files:**
- Modify: `resources/views/vice-manager/students/show.blade.php`

**Interfaces:**
- Consumes: `TeachingHistory::p2tBadge()` (Task 1). Same client-side-only approach as Task 13.

- [ ] **Step 1: Extend the Alpine `x-data` with a `rows` array and a `p2tTotal` getter**

Change the wrapping `<div>`'s `x-data` (lines 148-160):

```blade
        <div class="bg-surface-container-lowest border border-outline-variant rounded-xl shadow-sm overflow-hidden"
             x-data="{
                 ft: '', fd: '', fte: '', fdu: '', ftf: '', ftt: '',
                 ok(t, d, du, tf) {
                     if (this.ft  && t  !== this.ft)  return false;
                     if (this.fd  && d  < this.fd)   return false;
                     if (this.fte && d  > this.fte)  return false;
                     if (this.fdu && du !== this.fdu) return false;
                     if (this.ftf && tf < this.ftf)  return false;
                     if (this.ftt && tf > this.ftt)  return false;
                     return true;
                 }
             }">
```

to:

```blade
        <div class="bg-surface-container-lowest border border-outline-variant rounded-xl shadow-sm overflow-hidden"
             x-data="{
                 ft: '', fd: '', fte: '', fdu: '', ftf: '', ftt: '',
                 rows: @json($student->teachingHistories->map(fn($h) => [
                     't'   => (string) $h->teacher_id,
                     'd'   => $h->taught_date->format('Y-m-d'),
                     'du'  => (string) $h->duration,
                     'tf'  => $h->time_from,
                     'p2t' => $h->p2t_amount,
                 ])),
                 ok(t, d, du, tf) {
                     if (this.ft  && t  !== this.ft)  return false;
                     if (this.fd  && d  < this.fd)   return false;
                     if (this.fte && d  > this.fte)  return false;
                     if (this.fdu && du !== this.fdu) return false;
                     if (this.ftf && tf < this.ftf)  return false;
                     if (this.ftt && tf > this.ftt)  return false;
                     return true;
                 },
                 get p2tTotal() {
                     return this.rows.filter(r => this.ok(r.t, r.d, r.du, r.tf))
                         .reduce((sum, r) => sum + (r.p2t || 0), 0);
                 }
             }">
```

- [ ] **Step 2: Add the total box next to "Clear filters"**

Change the "Clear filters" cell (lines 203-210):

```blade
                    <div class="md:col-span-2 flex items-end">
                        <button type="button" @click="ft=''; fd=''; fte=''; fdu=''; ftf=''; ftt=''"
                                x-show="ft || fd || fte || fdu || ftf || ftt" x-cloak
                                class="inline-flex items-center gap-xs text-label-sm text-secondary hover:text-on-surface transition-colors py-sm">
                            <span class="material-symbols-outlined text-[18px]">close</span>
                            Clear filters
                        </button>
                    </div>
```

to:

```blade
                    <div class="md:col-span-2 flex items-end gap-sm">
                        <div class="shrink-0">
                            <label class="block text-label-sm font-semibold text-secondary uppercase tracking-wide">P2T</label>
                            <div class="px-md py-sm bg-surface-container border border-outline-variant rounded-lg text-body-sm font-semibold text-on-surface whitespace-nowrap" x-text="p2tTotal"></div>
                        </div>
                        <button type="button" @click="ft=''; fd=''; fte=''; fdu=''; ftf=''; ftt=''"
                                x-show="ft || fd || fte || fdu || ftf || ftt" x-cloak
                                class="inline-flex items-center gap-xs text-label-sm text-secondary hover:text-on-surface transition-colors py-sm">
                            <span class="material-symbols-outlined text-[18px]">close</span>
                            Clear filters
                        </button>
                    </div>
```

- [ ] **Step 3: Add the table header**

Change lines 217-223:

```blade
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Teacher</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Lesson</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Date</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Duration</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Video</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Note/Homework</th>
                            <th class="px-lg py-sm text-right text-label-sm font-semibold text-secondary">Actions</th>
```

to:

```blade
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Teacher</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Lesson</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Date</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Duration</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Video</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">Note/Homework</th>
                            <th class="px-lg py-sm text-left text-label-sm font-semibold text-secondary">P2T</th>
                            <th class="px-lg py-sm text-right text-label-sm font-semibold text-secondary">Actions</th>
```

- [ ] **Step 4: Truncate the note and add the P2T cell**

Change the Note/Homework `<td>` (lines 268-274) from:

```blade
                                <td class="px-lg py-md">
                                    @if($h->note)
                                        <span class="block truncate text-body-sm text-secondary max-w-[180px]">{{ $h->note }}</span>
                                    @else
                                        <span class="text-secondary">—</span>
                                    @endif
                                </td>
```

to:

```blade
                                <td class="px-lg py-md">
                                    @if($h->note)
                                        <span class="block text-body-sm text-secondary">{{ Str::limit($h->note, 4) }}</span>
                                    @else
                                        <span class="text-secondary">—</span>
                                    @endif
                                </td>
                                <td class="px-lg py-md">
                                    @php $badge = $h->p2tBadge(); @endphp
                                    <span class="inline-flex items-center justify-center min-w-[2.5rem] px-sm py-xs rounded-full text-label-sm font-semibold {{ $badge['class'] }}">
                                        {{ $badge['label'] }}
                                    </span>
                                </td>
```

- [ ] **Step 5: Update the empty-state colspan**

Change `<td colspan="7" class="px-lg py-xl text-center text-secondary">` (line 285) to `<td colspan="8" class="px-lg py-xl text-center text-secondary">`.

- [ ] **Step 6: Manual verification**

Log in as vice-manager, open a student's profile, confirm the P2T column shows and the total box updates live as filters change.

- [ ] **Step 7: Commit**

```bash
git add resources/views/vice-manager/students/show.blade.php
git commit -m "feat: add P2T column and client-side total to vice-manager student profile"
```

---

### Task 15: Dashboard — replace Materials card with P2T total (Manager + Vice Manager)

**Files:**
- Modify: `resources/views/manager/dashboard.blade.php:16` and `:72-82`
- Modify: `resources/views/vice-manager/dashboard.blade.php:16` and `:72-82`

**Interfaces:**
- Consumes: `TeachingHistory::sum('p2t_amount')` (aggregate over Task 1's new column).

- [ ] **Step 1: Manager dashboard — swap the stat query**

In `resources/views/manager/dashboard.blade.php`, change line 16 from:

```blade
        $materialCount = \App\Models\LearningMaterial::count();
```

to:

```blade
        $p2tTotal = \App\Models\TeachingHistory::sum('p2t_amount');
```

- [ ] **Step 2: Manager dashboard — swap the card markup**

Change the Materials card (lines 72-82):

```blade
        <a href="{{ route('manager.materials.index') }}"
           class="bg-surface-container-lowest border border-outline-variant rounded-xl p-lg shadow-sm hover:shadow-md hover:-translate-y-0.5 transition-all group">
            <div class="flex items-center justify-between mb-md">
                <div class="w-10 h-10 rounded-lg bg-secondary-container/50 flex items-center justify-center">
                    <span class="material-symbols-outlined text-secondary text-[22px]">folder_open</span>
                </div>
                <span class="material-symbols-outlined text-secondary text-[18px] group-hover:text-primary transition-colors">arrow_forward</span>
            </div>
            <p class="font-bold text-2xl md:text-display-lg text-on-surface leading-none">{{ $materialCount }}</p>
            <p class="text-label-sm text-secondary mt-xs">Materials</p>
        </a>
```

to:

```blade
        <div class="bg-surface-container-lowest border border-outline-variant rounded-xl p-lg shadow-sm">
            <div class="flex items-center justify-between mb-md">
                <div class="w-10 h-10 rounded-lg bg-secondary-container/50 flex items-center justify-center">
                    <span class="material-symbols-outlined text-secondary text-[22px]">bookmark</span>
                </div>
            </div>
            <p class="font-bold text-2xl md:text-display-lg text-on-surface leading-none">{{ $p2tTotal }}</p>
            <p class="text-label-sm text-secondary mt-xs">P2T</p>
        </div>
```

(This card is now a plain `<div>`, not a link — there is no dedicated P2T page to link to.)

- [ ] **Step 3: Vice-Manager dashboard — repeat both changes**

In `resources/views/vice-manager/dashboard.blade.php`, make the identical two changes: line 16 becomes `$p2tTotal = \App\Models\TeachingHistory::sum('p2t_amount');`, and the Materials card (lines 72-82, which links to `vice-manager.materials.index` instead of `manager.materials.index` but is otherwise identical) is replaced with the same non-link `<div>` markup as Step 2.

- [ ] **Step 4: Manual verification**

Log in as manager, open Dashboard, confirm the 5th card now shows "P2T" with a number instead of "Materials", and it's no longer clickable. Repeat as vice-manager.

- [ ] **Step 5: Commit**

```bash
git add resources/views/manager/dashboard.blade.php resources/views/vice-manager/dashboard.blade.php
git commit -m "feat: replace Materials dashboard card with P2T total"
```

---

### Task 16: Navigation — mirror pending-registrations badge onto Dashboard link

**Files:**
- Modify: `resources/views/layouts/navigation.blade.php:30-115` (Manager block only)

**Interfaces:**
- Consumes: `App\Models\Registration` (existing model, unchanged).

- [ ] **Step 1: Hoist the pending-count query and add the badge to the Dashboard link**

Change the start of the Manager block (lines 30-35) from:

```blade
        @if(Auth::user()->isManager())
            <a href="{{ route('dashboard') }}" @click="sidebarOpen = false"
               class="flex items-center gap-md py-md rounded-lg transition-all duration-200 {{ request()->routeIs('dashboard') ? 'nav-active font-semibold' : 'text-secondary hover:bg-surface-container-low px-lg' }}">
                <span class="material-symbols-outlined text-[22px]" @if(request()->routeIs('dashboard')) style="font-variation-settings: 'FILL' 1, 'wght' 400, 'GRAD' 0, 'opsz' 24;" @endif>dashboard</span>
                <span class="text-label-md">Dashboard</span>
            </a>
```

to:

```blade
        @if(Auth::user()->isManager())
            @php $pendingRegistrations = \App\Models\Registration::where('status', 'pending')->count(); @endphp
            <a href="{{ route('dashboard') }}" @click="sidebarOpen = false"
               class="flex items-center gap-md py-md rounded-lg transition-all duration-200 {{ request()->routeIs('dashboard') ? 'nav-active font-semibold' : 'text-secondary hover:bg-surface-container-low px-lg' }}">
                <span class="material-symbols-outlined text-[22px]" @if(request()->routeIs('dashboard')) style="font-variation-settings: 'FILL' 1, 'wght' 400, 'GRAD' 0, 'opsz' 24;" @endif>dashboard</span>
                <span class="text-label-md">Dashboard</span>
                @if($pendingRegistrations > 0)
                <span class="ml-auto bg-primary-container text-white text-[11px] font-bold px-1.5 py-0.5 rounded-full min-w-[20px] text-center">{{ $pendingRegistrations }}</span>
                @endif
            </a>
```

- [ ] **Step 2: Reuse the same variable at "Đăng Ký Tư Vấn" instead of re-querying**

Change (lines 107-115):

```blade
            <a href="{{ route('manager.registrations.index') }}" @click="sidebarOpen = false"
               class="flex items-center gap-md py-md rounded-lg transition-all duration-200 {{ request()->routeIs('manager.registrations*') ? 'nav-active font-semibold' : 'text-secondary hover:bg-surface-container-low px-lg' }}">
                <span class="material-symbols-outlined text-[22px]" @if(request()->routeIs('manager.registrations*')) style="font-variation-settings: 'FILL' 1, 'wght' 400, 'GRAD' 0, 'opsz' 24;" @endif>contact_phone</span>
                <span class="text-label-md">Đăng Ký Tư Vấn</span>
                @php $pending = \App\Models\Registration::where('status', 'pending')->count(); @endphp
                @if($pending > 0)
                <span class="ml-auto bg-primary-container text-white text-[11px] font-bold px-1.5 py-0.5 rounded-full min-w-[20px] text-center">{{ $pending }}</span>
                @endif
            </a>
```

to:

```blade
            <a href="{{ route('manager.registrations.index') }}" @click="sidebarOpen = false"
               class="flex items-center gap-md py-md rounded-lg transition-all duration-200 {{ request()->routeIs('manager.registrations*') ? 'nav-active font-semibold' : 'text-secondary hover:bg-surface-container-low px-lg' }}">
                <span class="material-symbols-outlined text-[22px]" @if(request()->routeIs('manager.registrations*')) style="font-variation-settings: 'FILL' 1, 'wght' 400, 'GRAD' 0, 'opsz' 24;" @endif>contact_phone</span>
                <span class="text-label-md">Đăng Ký Tư Vấn</span>
                @if($pendingRegistrations > 0)
                <span class="ml-auto bg-primary-container text-white text-[11px] font-bold px-1.5 py-0.5 rounded-full min-w-[20px] text-center">{{ $pendingRegistrations }}</span>
                @endif
            </a>
```

- [ ] **Step 3: Manual verification**

Ensure at least one `Registration` row has `status = 'pending'` (create one via the public "Đăng ký tư vấn" form, or `Registration::factory()->create(['status' => 'pending'])` in tinker if a factory exists, or a direct `Registration::create([...])`). Log in as manager, confirm the same badge count now shows next to both "Dashboard" and "Đăng Ký Tư Vấn" in the sidebar, and that menu order is unchanged. Log in as vice-manager and confirm no badge appears anywhere (this feature is Manager-only, matching where the badge already existed).

- [ ] **Step 4: Commit**

```bash
git add resources/views/layouts/navigation.blade.php
git commit -m "feat: mirror pending-registration badge onto Dashboard sidebar link"
```
