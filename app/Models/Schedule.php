<?php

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
        'starts_on',
        'expires_on',
        'paused_from',
        'paused_until',
    ];

    protected $casts = [
        'is_temporary' => 'boolean',
        'starts_on' => 'date',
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

    protected static function booted(): void
    {
        static::deleted(function (self $schedule): void {
            self::cleanupOrphanedClassLink($schedule->teacher_id, $schedule->student_id);
        });
    }

    public static function cleanupOrphanedClassLink(int $teacherId, int $studentId): void
    {
        $stillLinked = self::where('teacher_id', $teacherId)
            ->where('student_id', $studentId)
            ->exists();

        if (! $stillLinked) {
            ClassLink::where('teacher_id', $teacherId)
                ->where('student_id', $studentId)
                ->delete();
        }
    }

    public function isPausedOn(string $date): bool
    {
        if (! $this->paused_from || ! $this->paused_until) {
            return false;
        }

        return $date >= $this->paused_from->toDateString() && $date <= $this->paused_until->toDateString();
    }

    public function isPausedToday(): bool
    {
        return $this->isPausedOn(now('Asia/Ho_Chi_Minh')->toDateString());
    }

    public function isExpiredOn(string $date): bool
    {
        if (! $this->is_temporary || ! $this->expires_on) {
            return false;
        }

        return $date > $this->expires_on->toDateString();
    }

    public function isExpiredToday(): bool
    {
        return $this->isExpiredOn(now('Asia/Ho_Chi_Minh')->toDateString());
    }

    public function hasNotStartedYet(): bool
    {
        if (! $this->is_temporary || ! $this->starts_on) {
            return false;
        }

        return now('Asia/Ho_Chi_Minh')->toDateString() < $this->starts_on->toDateString();
    }

    public function hasScheduledFuturePause(): bool
    {
        if (! $this->paused_from || ! $this->paused_until) {
            return false;
        }

        return now('Asia/Ho_Chi_Minh')->toDateString() < $this->paused_from->toDateString();
    }

    public const DAY_LABELS = [
        'mon' => 'Monday',
        'tue' => 'Tuesday',
        'wed' => 'Wednesday',
        'thu' => 'Thursday',
        'fri' => 'Friday',
        'sat' => 'Saturday',
        'sun' => 'Sunday',
    ];

    public static function conflictsWith(array $data, ?int $excludeId = null): ?string
    {
        $today = now('Asia/Ho_Chi_Minh')->toDateString();

        $isTemporary = $data['is_temporary'] ?? false;
        $effectiveFrom = $isTemporary ? ($data['starts_on'] ?? $today) : $today;
        $effectiveUntil = $isTemporary ? ($data['expires_on'] ?? null) : null;

        $base = fn (string $col, mixed $val) => self::where($col, $val)
            ->where('day_of_week', $data['day_of_week'])
            ->where('start_time', '<', $data['end_time'])
            ->where('end_time', '>', $data['start_time'])
            ->stillOccupyingDuring($effectiveFrom, $effectiveUntil)
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId));

        $describe = fn (self $conflict) => sprintf(
            '%s from %s to %s',
            self::DAY_LABELS[$conflict->day_of_week] ?? $conflict->day_of_week,
            substr($conflict->start_time, 0, 5),
            substr($conflict->end_time, 0, 5)
        );

        if ($conflict = $base('teacher_id', $data['teacher_id'])->with('student.user')->first()) {
            return "This teacher already has a schedule with {$conflict->student->user->name} on {$describe($conflict)}.";
        }

        if ($conflict = $base('student_id', $data['student_id'])->with('teacher.user')->first()) {
            return "This student already has a schedule with {$conflict->teacher->user->name} on {$describe($conflict)}.";
        }

        return null;
    }

    /**
     * When (re)pausing a Permanent schedule to [$from, $until], checks whether any
     * live Temporary substitute at the same slot (same teacher or student) would fall
     * partly outside that window — i.e. would end up simultaneously active alongside
     * the original once it resumes, or before the pause has even started.
     */
    public static function temporarySubstituteOutsidePauseWindow(self $schedule, string $from, string $until): ?string
    {
        $today = now('Asia/Ho_Chi_Minh')->toDateString();

        $base = fn (string $col, mixed $val) => self::where($col, $val)
            ->where('is_temporary', true)
            ->where('id', '!=', $schedule->id)
            ->where('day_of_week', $schedule->day_of_week)
            ->where('start_time', '<', $schedule->end_time)
            ->where('end_time', '>', $schedule->start_time)
            ->where(function (Builder $q) use ($today) {
                $q->whereNull('expires_on')->orWhereDate('expires_on', '>=', $today);
            })
            ->where(function (Builder $q) use ($from, $until) {
                $q->whereNull('starts_on')
                    ->orWhereDate('starts_on', '<', $from)
                    ->orWhereDate('expires_on', '>', $until);
            });

        $describe = fn (self $conflict) => sprintf(
            '%s from %s to %s',
            self::DAY_LABELS[$conflict->day_of_week] ?? $conflict->day_of_week,
            substr($conflict->start_time, 0, 5),
            substr($conflict->end_time, 0, 5)
        );

        if ($conflict = $base('teacher_id', $schedule->teacher_id)->with('student.user')->first()) {
            return "This teacher has a Temporary substitute with {$conflict->student->user->name} on {$describe($conflict)} that would fall outside the new pause window.";
        }

        if ($conflict = $base('student_id', $schedule->student_id)->with('teacher.user')->first()) {
            return "This student has a Temporary substitute with {$conflict->teacher->user->name} on {$describe($conflict)} that would fall outside the new pause window.";
        }

        return null;
    }

    public function scopeNotPausedOn(Builder $query, string $date): Builder
    {
        return $query->where(function (Builder $q) use ($date) {
            $q->whereNull('paused_from')
                ->orWhereNull('paused_until')
                ->orWhereDate('paused_until', '<', $date)
                ->orWhereDate('paused_from', '>', $date);
        });
    }

    public function scopeNotPausedToday(Builder $query): Builder
    {
        return $query->notPausedOn(now('Asia/Ho_Chi_Minh')->toDateString());
    }

    public function scopeNotExpiredOn(Builder $query, string $date): Builder
    {
        return $query->where(function (Builder $q) use ($date) {
            $q->where('is_temporary', false)
                ->orWhereNull('expires_on')
                ->orWhereDate('expires_on', '>=', $date);
        });
    }

    public function scopeStartedOn(Builder $query, string $date): Builder
    {
        return $query->where(function (Builder $q) use ($date) {
            $q->where('is_temporary', false)
                ->orWhereNull('starts_on')
                ->orWhereDate('starts_on', '<=', $date);
        });
    }

    /**
     * A schedule is "effective on" a date when it would actually govern that
     * day's teaching — a Permanent schedule always is; a Temporary schedule
     * only within its own [starts_on, expires_on] window.
     */
    public function scopeEffectiveOn(Builder $query, string $date): Builder
    {
        return $query->startedOn($date)->notExpiredOn($date);
    }

    /**
     * Keeps only rows that are still "in the way" — i.e. would conflict — for the
     * full [$from, $until] effective window. $until === null means an unbounded
     * window (a Permanent schedule), in which case this preserves the original
     * "not paused as of $from" check: a finite pause can never be guaranteed to
     * cover an unbounded future, so we only ever check the single boundary date.
     */
    public function scopeStillOccupyingDuring(Builder $query, string $from, ?string $until): Builder
    {
        return $query->where(function (Builder $q) use ($from, $until) {
            $q->where(function (Builder $permanent) use ($from, $until) {
                $permanent->where('is_temporary', false);

                if ($until === null) {
                    $permanent->notPausedOn($from);
                } else {
                    $permanent->where(function (Builder $q2) use ($from, $until) {
                        $q2->whereNull('paused_from')
                            ->orWhereNull('paused_until')
                            ->orWhereDate('paused_from', '>', $from)
                            ->orWhereDate('paused_until', '<', $until);
                    });
                }
            })->orWhere(function (Builder $temporary) use ($from, $until) {
                // A Temporary candidate only occupies the slot for its own
                // [starts_on, expires_on] window — it's out of the way once that
                // window doesn't overlap [$from, $until] (already expired, not yet
                // started relative to $until, or simply a different date range).
                $temporary->where('is_temporary', true)
                    ->where(function (Builder $q2) use ($from) {
                        $q2->whereNull('expires_on')->orWhereDate('expires_on', '>=', $from);
                    });

                if ($until !== null) {
                    $temporary->where(function (Builder $q2) use ($until) {
                        $q2->whereNull('starts_on')->orWhereDate('starts_on', '<=', $until);
                    });
                }
            });
        });
    }
}
