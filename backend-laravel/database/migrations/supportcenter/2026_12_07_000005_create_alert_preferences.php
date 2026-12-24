<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        \App\SupportCenter\LocalDatabase::guard();
        Schema::create('alert_preferences', function(Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->charset = 'utf8mb4';
            $t->collation = 'utf8mb4_unicode_ci';
            $t->uuid('id')->primary();$t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();$t->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();$t->boolean('sla_risk')->default(true);$t->boolean('no_reply')->default(true);$t->boolean('bad_feedback')->default(true);$t->boolean('device_spike')->default(true);$t->boolean('region_spike')->default(true);$t->boolean('form_spike')->default(true);$t->dateTime('created_at',6);$t->dateTime('updated_at',6);$t->unique(['user_id','workspace_id']);
        });
    }
    public function down(): void { throw new RuntimeException('Destructive rollback disabled. Use an explicitly reviewed local backup/restore.'); }
};
