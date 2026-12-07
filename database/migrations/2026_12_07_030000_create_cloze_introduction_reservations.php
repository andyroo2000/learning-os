<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloze_introduction_reservations', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->char('lease_id', 26);
            $table->char('card_id', 26);
            $table->timestamp('reserved_at', 3);
            $table->unique(['lease_id', 'card_id'], 'cloze_intro_lease_card_unique');
            $table->index('card_id', 'cloze_intro_card_index');
            $table->foreign('lease_id')->references('id')->on('cloze_offline_leases')->cascadeOnDelete();
            $table->foreign('card_id')->references('id')->on('cards')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cloze_introduction_reservations');
    }
};
