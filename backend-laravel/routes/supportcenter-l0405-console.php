<?php
use App\SupportCenter\{FreshAccounts,LocalDatabase,ZendeskLocal,SourceSync};
use Illuminate\Support\Facades\{Artisan,DB,Crypt};
Artisan::command('supportcenter:workspaces',function(){FreshAccounts::workspaces();$this->info('L04_WORKSPACES_PASS atomos angelbird');return 0;});
Artisan::command('supportcenter:new-account {workspace}',function(){
 LocalDatabase::guard();$slug=(string)$this->argument('workspace');if(!in_array($slug,['atomos','angelbird'],true))return 1;
 $email=(string)$this->ask('New '.$slug.' app login email');$name=(string)$this->ask('Display name');$role=$this->choice('App role',['manager','admin'],0);
 $p=$this->secret('New app password (12-72 bytes)',false);$confirm=$this->secret('Repeat new app password',false);
 if(!is_string($p)||$p!==$confirm){$this->error('Passwords do not match');return 1;}
 try{FreshAccounts::create($slug,$email,$name,$p,$role);}catch(\Throwable){$this->error('Account creation failed; existing users not changed. Check email, password length and workspace.');return 1;}
 $this->info('L04_NEW_ACCOUNT_CREATED '.$slug);return 0;
});
Artisan::command('supportcenter:zendesk-configure {workspace}',function(){
 LocalDatabase::guard();$slug=(string)$this->argument('workspace');if(!in_array($slug,['atomos','angelbird'],true)||!DB::table('workspaces')->where('slug',$slug)->where('is_active',true)->exists())return 1;
 $sub=strtolower(trim((string)$this->ask('Zendesk subdomain only (without .zendesk.com)')));$email=trim((string)$this->ask('Zendesk admin email'));$token=$this->secret('Fresh Zendesk API token (NOT app password)',false);
 if(!is_string($token)||$token==='')return 1;
 try{$client=new ZendeskLocal($sub,$email,$token);$u=$client->identity();if($u['role']!=='admin')throw new \RuntimeException('Admin required');
 if(DB::table('zendesk_api_credentials')->where('workspace_slug',$slug)->exists()&&!$this->confirm('Replace existing LOCAL Zendesk credential?',false))return 1;
 DB::transaction(function()use($slug,$sub,$email,$token){DB::table('zendesk_api_credentials')->upsert([['workspace_slug'=>$slug,'credentials_enc'=>Crypt::encryptString(json_encode(['subdomain'=>$sub,'email'=>$email,'token'=>$token],JSON_THROW_ON_ERROR)),'updated_at'=>now('UTC')]],['workspace_slug'],['credentials_enc','updated_at']);DB::table('workspaces')->where('slug',$slug)->update(['zendesk_subdomain'=>$sub,'updated_at'=>now('UTC')]);});
 }catch(\Throwable){$this->error('Zendesk validation or local credential save failed. Existing credential preserved.');return 1;}
 $this->info('L05_ZENDESK_CONNECTION_PASS '.$slug);return 0;
});
Artisan::command('supportcenter:zendesk-check {workspace}',function(){
 LocalDatabase::guard();$slug=(string)$this->argument('workspace');if(!in_array($slug,['atomos','angelbird'],true))return 1;
 try{$u=ZendeskLocal::forWorkspace($slug)->identity();$this->info('L05_ZENDESK_CONNECTION_PASS '.$slug.' role='.$u['role']);return $u['role']==='admin'?0:1;}catch(\Throwable){$this->error('Zendesk connection not ready');return 1;}
});
Artisan::command('supportcenter:sync-source {workspace} {--max-pages=1000} {--confirm-read}',function(){
 LocalDatabase::guard();$slug=(string)$this->argument('workspace');if(!in_array($slug,['atomos','angelbird'],true)||!$this->option('confirm-read')){$this->error('Explicit workspace and --confirm-read required; GET-only Zendesk import');return 1;}
 try{$z=ZendeskLocal::forWorkspace($slug);$counts=SourceSync::run($slug,$z,(int)$this->option('max-pages'),fn($stage,$count)=>$this->line('L05_STAGE_PASS '.$slug.' '.$stage.' '.$count));$this->info('L05_SOURCE_SYNC_PASS '.$slug.' '.json_encode($counts));return 0;}
 catch(\Throwable $e){$this->error('L05_SOURCE_SYNC_FAILED '.$slug.'; previous complete source preserved. Review local sync_state for failing stage.');return 1;}
});
Artisan::command('supportcenter:l05-status',function(){LocalDatabase::guard();foreach(['atomos','angelbird'] as $slug){$r=DB::table('zendesk_cache_snapshots')->where('workspace_slug',$slug)->first(['synced_at','sync_status']);$this->line($slug.' credentials='.(DB::table('zendesk_api_credentials')->where('workspace_slug',$slug)->exists()?'configured':'missing').' source='.($r->sync_status??'missing').' syncedAt='.($r->synced_at??'none'));}return 0;});
