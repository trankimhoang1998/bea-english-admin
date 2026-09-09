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
        $base = fn (string $col, mixed $val) => self::where($col, $val)
            ->where('day_of_week', $data['day_of_week'])
            ->where('start_time', '<', $data['end_time'])
            ->where('end_time', '>', $data['start_time'])
            ->notPausedToday()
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
}
