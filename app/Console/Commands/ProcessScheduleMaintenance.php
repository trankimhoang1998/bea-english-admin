<?php

namespace App\Console\Commands;

use App\Models\Schedule;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ProcessScheduleMaintenance extends Command
{
    protected $signature = 'schedules:process-maintenance';

    protected $description = 'Reactivate schedules whose pause window has ended and delete temporary schedules that have expired';

    public function handle(): int
    {
        $today = now('Asia/Ho_Chi_Minh')->toDateString();

        $resumed = 0;
        $blocked = 0;

        // Delete expired Temporary schedules first: a substitute whose expires_on has
        // passed must not still count as a conflict when we try to resume the original
        // it replaced below (they commonly share the same expiry/pause-end date).
        $expiredTemporary = Schedule::where('is_temporary', true)
            ->whereNotNull('expires_on')
            ->where('expires_on', '<', $today)
            ->get();

        foreach ($expiredTemporary as $schedule) {
            $schedule->delete();
        }

        $deleted = $expiredTemporary->count();

        $expiredPauses = Schedule::whereNotNull('paused_until')
            ->where('paused_until', '<', $today)
            ->get();

        foreach ($expiredPauses as $schedule) {
            $data = [
                'day_of_week' => $schedule->day_of_week,
                'start_time' => $schedule->start_time,
                'end_time' => $schedule->end_time,
                'teacher_id' => $schedule->teacher_id,
                'student_id' => $schedule->student_id,
            ];

            if ($error = Schedule::conflictsWith($data, $schedule->id)) {
                Log::warning("schedules:process-maintenance: schedule #{$schedule->id} pause expired but reactivation blocked by conflict: {$error}");
                $blocked++;

                continue;
            }

            $schedule->update(['paused_from' => null, 'paused_until' => null]);
            $resumed++;
        }

        $summary = "Resumed {$resumed} schedule(s), deleted {$deleted} expired temporary schedule(s).";
        if ($blocked > 0) {
            $summary .= " {$blocked} schedule(s) left paused due to a conflict — needs manual review.";
        }

        $this->info($summary);
        Log::info("schedules:process-maintenance: {$summary}");

        return self::SUCCESS;
    }
}
