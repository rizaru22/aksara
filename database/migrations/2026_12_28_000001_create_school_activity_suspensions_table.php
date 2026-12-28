<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_activity_suspensions', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->boolean('disable_attendance')->default(false);
            $table->boolean('disable_journals')->default(false);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['is_active', 'starts_on', 'ends_on'], 'school_activity_suspensions_active_dates_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_activity_suspensions');
    }
};
