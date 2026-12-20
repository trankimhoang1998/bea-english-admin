<?php

namespace App\Models;

use App\Models\Concerns\HasActionNotes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Student extends Model
{
    use HasActionNotes, HasFactory, SoftDeletes;

    protected $fillable = [
        'user_id',
        'student_id',
        'age',
        'course',
        'paid_lessons',
    ];

    protected $casts = [
        'paid_lessons' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(Schedule::class);
    }

    public function teachingHistories(): HasMany
    {
        return $this->hasMany(TeachingHistory::class);
    }

    public function learningMaterials(): BelongsToMany
    {
        return $this->belongsToMany(LearningMaterial::class);
    }

    public function classLinks(): HasMany
    {
        return $this->hasMany(ClassLink::class);
    }
}
