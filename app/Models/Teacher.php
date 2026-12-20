<?php

namespace App\Models;

use App\Models\Concerns\HasActionNotes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Teacher extends Model
{
    use HasActionNotes, HasFactory, SoftDeletes;

    protected $fillable = [
        'user_id',
        'teacher_id',
        'experience',
        'show_p2t',
        'voov_account',
    ];

    protected $casts = [
        'show_p2t' => 'boolean',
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
}
