<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        \App\SupportCenter\LocalDatabase::guard();
        Schema::create('zendesk_oauth_tokens', function(Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->charset = 'utf8mb4';
            $t->collation = 'utf8mb4_unicode_ci';
            $t->string('workspace_slug',32);
            $t->foreign('workspace_slug')->references('slug')->on('workspaces')->cascadeOnDelete();$t->primary('workspace_slug');
            $t->text('access_token_enc');
            $t->text('refresh_token_enc')->nullable();
            $t->text('scope')->nullable();
            $t->string('token_type')->nullable();$t->dateTime('expires_at',6)->nullable();$t->dateTime('refresh_token_expires_at',6)->nullable();$t->dateTime('created_at',6);$t->dateTime('updated_at',6);
        });
    }
    public function down(): void { throw new RuntimeException('Destructive rollback disabled. Use an explicitly reviewed local backup/restore.'); }
};
