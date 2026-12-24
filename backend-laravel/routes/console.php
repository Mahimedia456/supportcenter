<?php
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

Artisan::command('supportcenter:guard-db',function(){ \App\SupportCenter\LocalDatabase::guard(); $this->info('LOCAL_DATABASE_GUARD_PASS'); return 0; });
Artisan::command('supportcenter:verify',function(){
    \App\SupportCenter\LocalDatabase::guard();
    if(config('database.default')!=='mysql'||config('database.connections.mysql.database')!=='supportcenter_local'||config('database.connections.mysql.host')!=='127.0.0.1') { $this->error('LOCAL_DATABASE_GUARD_FAIL'); return 1; }
    $tables=['users','workspaces','workspace_members','user_sessions','alert_preferences','device_push_tokens','watchlists','sync_state','zendesk_oauth_tokens','zendesk_cache_snapshots','zendesk_ticket_conversation_snapshots','support_mobile_published','support_mobile_period_reports','support_mobile_period_versions','support_mobile_period_active'];
    foreach($tables as $table) { if(!Schema::hasTable($table)) { $this->error('MISSING_TABLE '.$table); return 1; } $this->line('TABLE_PASS '.$table); }
    $this->info('L03_SCHEMA_TABLES_PASS 15'); return 0;
});
Artisan::command('supportcenter:create-local-user',function(){
    \App\SupportCenter\LocalDatabase::guard();
    if(!app()->environment('local')||config('database.default')!=='mysql'||config('database.connections.mysql.database')!=='supportcenter_local'||config('database.connections.mysql.host')!=='127.0.0.1') { $this->error('LOCAL_DATABASE_GUARD_FAIL'); return 1; }
    $slug=$this->choice('Workspace',['atomos','angelbird']);
    $email=strtolower(trim((string)$this->ask('Local test email'))); $name=trim((string)$this->ask('Display name'));
    $password=$this->secret('New local test password (minimum 12 characters, maximum 72 bytes)');
    if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>254||$name===''||strlen($name)>255||!is_string($password)||strlen($password)<12||strlen($password)>72) { $this->error('Invalid local account details'); return 1; }
    if(DB::table('users')->where('email',$email)->exists()){ $this->error('Existing user not modified'); return 1; }
    DB::transaction(function()use($slug,$email,$name,$password){
        $now=gmdate('Y-m-d H:i:s');
        $w=DB::table('workspaces')->where('slug',$slug)->first();
        if(!$w){ $id=(string)Str::uuid(); $label=$slug==='atomos'?'Atomos':'Angelbird'; DB::table('workspaces')->insert(['id'=>$id,'slug'=>$slug,'name'=>$label,'support_label'=>$label.' Support','created_at'=>$now,'updated_at'=>$now]); } else {$id=$w->id;}
        $u=(string)Str::uuid(); DB::table('users')->insert(['id'=>$u,'email'=>$email,'display_name'=>$name,'password_hash'=>password_hash($password,PASSWORD_BCRYPT),'created_at'=>$now,'updated_at'=>$now]);
        DB::table('workspace_members')->insert(['id'=>(string)Str::uuid(),'user_id'=>$u,'workspace_id'=>$id,'role'=>'manager','created_at'=>$now]);
    });
    $this->info('LOCAL_USER_CREATED'); return 0;
});

require __DIR__.'/supportcenter-l0405-console.php';

require __DIR__.'/supportcenter-l0607-console.php';
