<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        \App\SupportCenter\LocalDatabase::guard();
        Schema::create('support_mobile_published', function(Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->charset = 'utf8mb4';
            $t->collation = 'utf8mb4_unicode_ci';
            $t->string('workspace_slug',32);
            $t->foreign('workspace_slug')->references('slug')->on('workspaces')->cascadeOnDelete();$t->primary('workspace_slug');$t->dateTime('source_synced_at',6);$t->dateTime('published_at',6);$t->string('report_timezone',64)->default('Asia/Karachi');$t->json('payload');$t->json('summary');$t->index('source_synced_at');
        });
    }
    public function down(): void { throw new RuntimeException('Destructive rollback disabled. Use an explicitly reviewed local backup/restore.'); }
};
