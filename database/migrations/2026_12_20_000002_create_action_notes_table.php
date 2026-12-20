<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('action_notes', function (Blueprint $table) {
            $table->id();
            $table->morphs('notable');
            $table->date('action_date');
            $table->text('content');
            $table->string('status', 20);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['notable_type', 'notable_id', 'action_date', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('action_notes');
    }
};
