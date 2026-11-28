<?php

use App\Support\OrphanStatsRelinker;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        OrphanStatsRelinker::ensureLogTable();
        OrphanStatsRelinker::run();
    }

    public function down(): void
    {
        OrphanStatsRelinker::rollback();
        Schema::dropIfExists('player_relinks');
    }
};
