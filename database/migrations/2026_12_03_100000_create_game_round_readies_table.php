<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Betting Phase READY: one row per player (and the banker) who confirmed they are ready for the
 * round. The unique key makes READY once-only and irreversible; nothing ever deletes a row
 * except the round itself (cascade). See BankerMatchService::markReady().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('game_round_readies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('ready_at');
            $table->unique(['game_session_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_round_readies');
    }
};
