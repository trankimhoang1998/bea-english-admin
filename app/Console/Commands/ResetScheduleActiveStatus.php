<?php

namespace App\Console\Commands;

use App\Models\Schedule;
use Illuminate\Console\Command;

class ResetScheduleActiveStatus extends Command
{
    protected $signature = 'schedules:reset-active';

    protected $description = 'Turn all schedules back on at the start of the week';

    public function handle(): int
    {
        $count = Schedule::where('is_active', false)->update(['is_active' => true]);

        $this->info("Reactivated {$count} schedule(s).");

        return self::SUCCESS;
    }
}
