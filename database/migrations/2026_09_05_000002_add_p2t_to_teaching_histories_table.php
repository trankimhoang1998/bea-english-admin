<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teaching_histories', function (Blueprint $table) {
            $table->unsignedSmallInteger('p2t_amount')->nullable()->after('homework_link');
            $table->timestamp('p2t_paid_at')->nullable()->after('p2t_amount');
        });
    }

    public function down(): void
    {
        Schema::table('teaching_histories', function (Blueprint $table) {
            $table->dropColumn(['p2t_amount', 'p2t_paid_at']);
        });
    }
};
