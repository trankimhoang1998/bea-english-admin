<?php

namespace App\Enums;

enum ActionStatus: string
{
    case Done = 'done';
    case InProgress = 'in_progress';
    case Pending = 'pending';
    case NotNeeded = 'not_needed';

    public function label(): string
    {
        return match ($this) {
            self::Done => 'Done',
            self::InProgress => 'In progress',
            self::Pending => 'Not handled',
            self::NotNeeded => 'Not needed',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::Done => 'bg-emerald-100 text-emerald-800',
            self::InProgress => 'bg-amber-100 text-amber-800',
            self::Pending => 'bg-rose-100 text-rose-800',
            self::NotNeeded => 'bg-gray-100 text-gray-700',
        };
    }
}
