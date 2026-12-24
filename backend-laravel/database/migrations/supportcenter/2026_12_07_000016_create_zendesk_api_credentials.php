<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  \App\SupportCenter\LocalDatabase::guard();
  Schema::create('zendesk_api_credentials',function(Blueprint $t){
   $t->engine='InnoDB';$t->charset='utf8mb4';$t->collation='utf8mb4_unicode_ci';
   $t->string('workspace_slug',32)->primary();
   $t->foreign('workspace_slug')->references('slug')->on('workspaces')->cascadeOnDelete();
   $t->text('credentials_enc');$t->dateTime('updated_at',6);
  });
 }
 public function down(): void {throw new RuntimeException('Destructive rollback disabled');}
};
