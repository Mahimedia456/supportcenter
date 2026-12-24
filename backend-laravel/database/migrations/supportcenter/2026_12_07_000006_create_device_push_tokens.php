<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        \App\SupportCenter\LocalDatabase::guard();
        Schema::create('device_push_tokens', function(Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->charset = 'utf8mb4';
            $t->collation = 'utf8mb4_unicode_ci';
            $t->uuid('id')->primary();$t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();$t->string('token',512)->collation('utf8mb4_bin')->unique();
            $t->string('platform')->nullable();
            $t->string('device_name')->nullable();
            $t->boolean('is_active')->default(true);$t->dateTime('created_at',6);$t->dateTime('updated_at',6);
        });
    }
    public function down(): void { throw new RuntimeException('Destructive rollback disabled. Use an explicitly reviewed local backup/restore.'); }
};
