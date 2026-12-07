<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table): void {
            $table->unsignedSmallInteger('etims_replay_attempts')->default(0);
            $table->timestamp('etims_replay_at')->nullable();
            $table->timestamp('etims_replay_alerted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table): void {
            $table->dropColumn(['etims_replay_attempts', 'etims_replay_at', 'etims_replay_alerted_at']);
        });
    }
};
