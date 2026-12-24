<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        \App\SupportCenter\LocalDatabase::guard();
        Schema::create('zendesk_cache_snapshots', function(Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->charset = 'utf8mb4';
            $t->collation = 'utf8mb4_unicode_ci';
            $t->string('workspace_slug',32);
            $t->foreign('workspace_slug')->references('slug')->on('workspaces')->cascadeOnDelete();$t->primary('workspace_slug');$t->json('tickets');$t->json('forms');$t->json('fields');$t->json('groups');$t->json('agents');$t->json('satisfaction');$t->json('metrics');$t->json('metric_events');$t->dateTime('synced_at',6)->nullable();$t->string('sync_status',32)->default('never');
            $t->text('last_error')->nullable();
            $t->index('synced_at');$t->dateTime('updated_at',6);
        });
    }
    public function down(): void { throw new RuntimeException('Destructive rollback disabled. Use an explicitly reviewed local backup/restore.'); }
};
