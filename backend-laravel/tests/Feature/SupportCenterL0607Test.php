<?php
namespace Tests\Feature;
use Tests\TestCase;
use App\SupportCenter\{FreshAccounts,LocalDatabase,Publisher,ReportBuilder};
use Illuminate\Support\Facades\{DB,Http};
use Illuminate\Support\Str;
final class SupportCenterL0607Test extends TestCase {
 public function test_atomic_publication_and_mobile_contract():void {
  LocalDatabase::guard();Http::preventStrayRequests();DB::beginTransaction();
  try{FreshAccounts::workspaces();$slug='atomos';$now=now('UTC');$stamp=$now->format('Y-m-d H:i:s.u');$date=$now->copy()->subMinutes(2)->toISOString();$email='l06-'.Str::uuid().'@example.test';$pass='FixtureOnly!12345';FreshAccounts::create($slug,$email,'Fixture',$pass,'manager');
   $source=['workspace_slug'=>$slug,'synced_at'=>$stamp,'updated_at'=>$stamp,'sync_status'=>'ok','last_error'=>null];foreach(ReportBuilder::PARTS as $part)$source[$part==='metric-events'?'metric_events':$part]='[]';$source['tickets']=ReportBuilder::json([['id'=>998877665,'created_at'=>$date,'updated_at'=>$date,'status'=>'open','priority'=>'high','subject'=>'Fixture','custom_fields'=>[['id'=>3,'value'=>['device','rma']]]]]);$source['satisfaction']=ReportBuilder::json([['id'=>123,'ticket_id'=>998877665,'created_at'=>$date,'score'=>'good']]);$source['metrics']=ReportBuilder::json([['id'=>88,'ticket_id'=>998877665,'replies'=>0,'reply_time_in_minutes'=>['calendar'=>250]]]);$source['metric_events']=ReportBuilder::json([['id'=>8,'ticket_id'=>998877665,'type'=>'breach'],['id'=>9,'ticket_id'=>998877665,'type'=>'fulfill']]);
   DB::table('zendesk_cache_snapshots')->upsert([$source],['workspace_slug'],array_diff(array_keys($source),['workspace_slug']));$pub=Publisher::publish($slug);$this->assertSame(4,$pub['periods']);$this->assertSame(1,$pub['summary']['90']['totalTickets']);$this->assertSame(1,$pub['summary']['90']['slaBreached']);$this->assertSame(1,$pub['summary']['90']['firstReplyOver4h']);
   $s=$this->postJson('/auth/login',['email'=>$email,'password'=>$pass])->assertOk()->json();$this->withToken($s['accessToken']);$v=$pub['version'];
   $this->getJson('/api/zendesk-mobile-period?period=90&meta=1')->assertOk()->assertJsonPath('version',$v);$gz=$this->getJson('/api/zendesk-mobile-period?period=90',['Accept-Encoding'=>'gzip'])->assertOk()->assertHeader('Content-Encoding','gzip');$r=json_decode(gzdecode($gz->getContent()),true,512,JSON_THROW_ON_ERROR);$this->assertSame($v,$r['report']['meta']['syncedAt']);$this->assertCount(1,$r['report']['slaEvents']);
   $this->getJson('/api/zendesk-mobile-snapshot?part=tickets&period=90&limit=1')->assertOk()->assertJsonPath('workspace',$slug)->assertJsonPath('items.0.id',998877665)->assertJsonPath('done',true);
   $this->getJson('/api/zendesk-mobile-snapshot?part=tickets&period=90&version=wrong')->assertStatus(409);$this->getJson('/api/zendesk-mobile-snapshot?part=tickets&limit=61')->assertStatus(400);
   $this->getJson('/api/zendesk-cache-snapshot?part=meta')->assertOk()->assertJsonPath('syncedAt',$v);$this->getJson('/api/zendesk-cache-snapshot?part=tickets&limit=100&workspace=angelbird')->assertOk()->assertJsonPath('workspace',$slug);$this->getJson('/zendesk/analytics/tickets?scope=all&days=3650')->assertOk()->assertJsonPath('limited',true);
   $this->getJson('/api/zendesk-ticket-conversation?ticketId=998877664')->assertNotFound();
   DB::table('zendesk_ticket_conversation_snapshots')->upsert([['workspace_slug'=>$slug,'ticket_id'=>998877665,'ticket_updated_at'=>$stamp,'comments'=>'[{"id":1,"body":"fixture","public":true}]','comment_count'=>1,'synced_at'=>$stamp,'updated_at'=>$stamp]],['workspace_slug','ticket_id'],['ticket_updated_at','comments','comment_count','synced_at','updated_at']);$this->getJson('/api/zendesk-ticket-conversation?ticketId=998877665')->assertOk()->assertJsonPath('commentCount',1);
   DB::table('zendesk_cache_snapshots')->where('workspace_slug',$slug)->update(['sync_status'=>'error']);try{Publisher::publish($slug);$this->fail('Incomplete source published');}catch(\RuntimeException $e){$this->assertSame('Complete source required',$e->getMessage());}$this->getJson('/api/zendesk-mobile-period?period=90&meta=1')->assertOk()->assertJsonPath('version',$v);Http::assertNothingSent();
  }finally{DB::rollBack();}
 }
}
