<?php

namespace App\Models\Concerns;

use App\Enums\ActionStatus;
use App\Models\ActionNote;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

trait HasActionNotes
{
    public function actionNotes(): MorphMany
    {
        return $this->morphMany(ActionNote::class, 'notable')
            ->orderByDesc('action_date')
            ->orderByDesc('id');
    }

    public function latestActionNote(): MorphOne
    {
        return $this->morphOne(ActionNote::class, 'notable')
            ->ofMany(['action_date' => 'max', 'id' => 'max']);
    }

    public function scopeWhereNewestActionStatus(Builder $query, ?string $status): Builder
    {
        if ($status === 'none') {
            return $query->whereDoesntHave('actionNotes');
        }

        $enum = $status ? ActionStatus::tryFrom($status) : null;

        if (! $enum) {
            return $query;
        }

        return $query->whereHas('latestActionNote', fn ($q) => $q->where('action_notes.status', $enum->value));
    }
}
