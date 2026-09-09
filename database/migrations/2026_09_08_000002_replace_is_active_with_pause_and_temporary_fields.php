<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedules', function (Blueprint $table) {
            $table->dropColumn('is_active');
            $table->boolean('is_temporary')->default(false)->after('default_p2t_amount');
            $table->date('expires_on')->nullable()->after('is_temporary');
            $table->date('paused_from')->nullable()->after('expires_on');
            $table->date('paused_until')->nullable()->after('paused_from');
        });
    }

    public function down(): void
    {
        Schema::table('schedules', function (Blueprint $table) {
            $table->dropColumn(['is_temporary', 'expires_on', 'paused_from', 'paused_until']);
            $table->boolean('is_active')->default(true)->after('default_p2t_amount');
        });
    }
};
