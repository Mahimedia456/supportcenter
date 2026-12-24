<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        \App\SupportCenter\LocalDatabase::guard();
        Schema::create('users', function(Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->charset = 'utf8mb4';
            $t->collation = 'utf8mb4_unicode_ci';
            $t->uuid('id')->primary();$t->string('email',254)->unique();
            $t->string('display_name');
            $t->string('password_hash');
            $t->string('role',32)->default('manager');
            $t->boolean('is_active')->default(true);$t->dateTime('created_at',6);$t->dateTime('updated_at',6);
        });
    }
    public function down(): void { throw new RuntimeException('Destructive rollback disabled. Use an explicitly reviewed local backup/restore.'); }
};
