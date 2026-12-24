<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        \App\SupportCenter\LocalDatabase::guard();
        Schema::create('watchlists', function(Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->charset = 'utf8mb4';
            $t->collation = 'utf8mb4_unicode_ci';
            $t->uuid('id')->primary();$t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();$t->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();$t->string('entity_type',64);
            $t->string('entity_key',255);
            $t->string('label')->nullable();
            $t->unique(['user_id','workspace_id','entity_type','entity_key'],'sc_watchlist_unique');$t->dateTime('created_at',6);
        });
    }
    public function down(): void { throw new RuntimeException('Destructive rollback disabled. Use an explicitly reviewed local backup/restore.'); }
};
