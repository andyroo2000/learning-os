<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_tutor_preferences', function (Blueprint $table): void {
            $table->string('feedback_level', 16)->default('balanced');
        });
    }

    public function down(): void
    {
        Schema::table('journal_tutor_preferences', function (Blueprint $table): void {
            $table->dropColumn('feedback_level');
        });
    }
};
