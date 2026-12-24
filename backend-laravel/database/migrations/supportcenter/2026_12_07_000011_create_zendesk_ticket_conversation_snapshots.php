<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        \App\SupportCenter\LocalDatabase::guard();
        Schema::create('zendesk_ticket_conversation_snapshots', function(Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->charset = 'utf8mb4';
            $t->collation = 'utf8mb4_unicode_ci';
            $t->string('workspace_slug',32);
            $t->foreign('workspace_slug')->references('slug')->on('workspaces')->cascadeOnDelete();$t->unsignedBigInteger('ticket_id');
            $t->primary(['workspace_slug','ticket_id'],'sc_conversation_pk');$t->dateTime('ticket_updated_at',6)->nullable();$t->json('comments');$t->unsignedInteger('comment_count')->default(0);$t->dateTime('synced_at',6);$t->dateTime('updated_at',6);$t->index(['workspace_slug','synced_at'],'sc_conversation_sync_idx');
        });
    }
    public function down(): void { throw new RuntimeException('Destructive rollback disabled. Use an explicitly reviewed local backup/restore.'); }
};
