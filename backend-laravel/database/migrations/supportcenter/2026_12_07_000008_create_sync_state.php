<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        \App\SupportCenter\LocalDatabase::guard();
        Schema::create('sync_state', function(Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->charset = 'utf8mb4';
            $t->collation = 'utf8mb4_unicode_ci';
            $t->uuid('id')->primary();$t->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();$t->string('resource',64);
            $t->text('cursor_value')->nullable();
            $t->string('status',32)->default('idle');
            $t->text('last_error')->nullable();
            $t->unique(['workspace_id','resource']);$t->dateTime('last_synced_at',6)->nullable();$t->dateTime('updated_at',6);
        });
    }
    public function down(): void { throw new RuntimeException('Destructive rollback disabled. Use an explicitly reviewed local backup/restore.'); }
};
