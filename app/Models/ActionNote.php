<?php

namespace App\Models;

use App\Enums\ActionStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class ActionNote extends Model
{
    use HasFactory;

    protected $fillable = [
        'action_date',
        'content',
        'status',
        'created_by',
    ];

    protected $casts = [
        'action_date' => 'date',
        'status' => ActionStatus::class,
    ];

    public function notable(): MorphTo
    {
        return $this->morphTo();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
