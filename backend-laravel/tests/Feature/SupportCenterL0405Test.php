<?php
namespace Tests\Feature;
use Tests\TestCase;
use App\SupportCenter\{FreshAccounts,LocalDatabase,ZendeskLocal};
use Illuminate\Support\Facades\{DB,Http};
use Illuminate\Support\Str;
use Firebase\JWT\JWT;
final class SupportCenterL0405Test extends TestCase {
 public function test_two_fresh_accounts_cannot_cross_workspace(): void {
  LocalDatabase::guard();DB::beginTransaction();
  try{FreshAccounts::workspaces();$emails=[];$sessions=[];$password='FixtureOnly!12345';
   foreach(['atomos','angelbird'] as $slug){$email='l04-'.Str::uuid().'@example.test';$emails[$slug]=$email;FreshAccounts::create($slug,$email,'Fixture',$password,'manager');$sessions[$slug]=$this->postJson('/auth/login',['email'=>$email,'password'=>$password])->assertOk()->assertJsonPath('workspace.slug',$slug)->json();}
   $a=$sessions['atomos'];$b=$sessions['angelbird'];$forged=JWT::encode(['sub'=>$a['user']['id'],'workspaceId'=>$b['workspace']['id'],'type'=>'access','exp'=>time()+60],config('supportcenter.access_secret'),'HS256');
   $this->withToken($forged)->getJson('/auth/me')->assertUnauthorized();
   $this->withToken($a['accessToken'])->getJson('/auth/me?workspace=angelbird')->assertOk()->assertJsonPath('workspace.slug','atomos');
   $next=$this->postJson('/auth/refresh',['refreshToken'=>$a['refreshToken']])->assertOk()->assertJsonPath('workspace.slug','atomos')->json();
   $this->postJson('/auth/refresh',['refreshToken'=>$a['refreshToken']])->assertUnauthorized();
   DB::table('users')->where('id',$a['user']['id'])->update(['is_active'=>false]);$this->withToken($next['accessToken'])->getJson('/auth/me')->assertUnauthorized();
  }finally{DB::rollBack();}
 }
 public function test_zendesk_pages_use_get_and_reject_cross_host(): void {
  Http::preventStrayRequests();Http::fake(['https://fixture.zendesk.com/api/v2/tickets*'=>Http::sequence()->push(['tickets'=>[['id'=>1]],'meta'=>['has_more'=>true],'links'=>['next'=>'https://fixture.zendesk.com/api/v2/tickets.json?page=2']])->push(['tickets'=>[['id'=>2]],'meta'=>['has_more'=>false]])]);
  $z=new ZendeskLocal('fixture','fixture@example.test','fixture-token');$rows=iterator_to_array($z->pages('/api/v2/tickets.json','tickets',2),false);$this->assertSame([1,2],array_column($rows,'id'));Http::assertSentCount(2);Http::assertSent(fn($r)=>$r->method()==='GET'&&$r->hasHeader('Authorization'));
  $this->expectException(\RuntimeException::class);$z->url('https://other.zendesk.com/api/v2/tickets.json');
 }
 public function test_incomplete_incremental_export_fails_closed(): void {
  Http::preventStrayRequests();Http::fake(['https://fixture.zendesk.com/*'=>Http::response(['tickets'=>[['id'=>1]],'end_of_stream'=>false])]);$z=new ZendeskLocal('fixture','fixture@example.test','fixture-token');$this->expectException(\RuntimeException::class);iterator_to_array($z->pages('/api/v2/incremental/tickets.json','tickets',1,true),false);
 }
}
