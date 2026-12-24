<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        \App\SupportCenter\LocalDatabase::guard();
        Schema::create('user_sessions', function(Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->charset = 'utf8mb4';
            $t->collation = 'utf8mb4_unicode_ci';
            $t->uuid('id')->primary();$t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();$t->char('refresh_token_hash',64)->unique();
            $t->string('device_id')->nullable();$t->dateTime('expires_at',6);$t->dateTime('revoked_at',6)->nullable();$t->dateTime('created_at',6);$t->index(['user_id','expires_at']);
        });
    }
    public function down(): void { throw new RuntimeException('Destructive rollback disabled. Use an explicitly reviewed local backup/restore.'); }
};
