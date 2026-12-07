<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cloze_pilot_attempts', fn (Blueprint $table) => $table->boolean('initial_learning')->default(false));
    }

    public function down(): void
    {
        Schema::table('cloze_pilot_attempts', fn (Blueprint $table) => $table->dropColumn('initial_learning'));
    }
};
