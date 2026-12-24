<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        \App\SupportCenter\LocalDatabase::guard();
        Schema::create('workspace_members', function(Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->charset = 'utf8mb4';
            $t->collation = 'utf8mb4_unicode_ci';
            $t->uuid('id')->primary();$t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();$t->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();$t->string('role',32)->default('manager');
            $t->boolean('is_active')->default(true);
            $t->unique(['user_id','workspace_id']);$t->dateTime('created_at',6);
        });
    }
    public function down(): void { throw new RuntimeException('Destructive rollback disabled. Use an explicitly reviewed local backup/restore.'); }
};
