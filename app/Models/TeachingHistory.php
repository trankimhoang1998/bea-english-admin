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
