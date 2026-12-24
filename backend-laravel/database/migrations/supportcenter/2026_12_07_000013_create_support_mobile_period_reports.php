<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        \App\SupportCenter\LocalDatabase::guard();
        Schema::create('support_mobile_period_reports', function(Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->charset = 'utf8mb4';
            $t->collation = 'utf8mb4_unicode_ci';
            $t->string('workspace_slug',32);
            $t->foreign('workspace_slug')->references('slug')->on('workspaces')->cascadeOnDelete();$t->enum('period_key',['today','30','60','90']);
            $t->primary(['workspace_slug','period_key'],'sc_period_pk');$t->dateTime('source_synced_at',6);$t->dateTime('published_at',6);$t->json('summary');$t->json('report');$t->index(['workspace_slug','source_synced_at'],'sc_period_source_idx');
        });
    }
    public function down(): void { throw new RuntimeException('Destructive rollback disabled. Use an explicitly reviewed local backup/restore.'); }
};
