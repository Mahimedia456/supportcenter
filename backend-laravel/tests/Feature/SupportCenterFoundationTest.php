<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Firebase\JWT\JWT;

final class SupportCenterFoundationTest extends TestCase {
    public function test_health_and_invalid_auth(): void {
        $this->getJson('/health')->assertOk()->assertJsonPath('ok',true);
        $this->getJson('/auth/me')->assertUnauthorized();
        $this->getJson('/api/zendesk-mobile-period?period=today')->assertUnauthorized();
        $this->postJson('/api/zendesk-cache-sync')->assertForbidden();
    }
    public function test_local_auth_rotation_and_period_contract(): void {
        if(config('database.default')!=='mysql'||config('database.connections.mysql.database')!=='supportcenter_local'||config('database.connections.mysql.host')!=='127.0.0.1') $this->fail('LOCAL_DATABASE_GUARD_FAIL');
        \App\SupportCenter\LocalDatabase::guard();
        DB::beginTransaction();
        try {
            $now=gmdate('Y-m-d H:i:s'); $w=(string)Str::uuid(); $u=(string)Str::uuid(); $email='l03-'.Str::uuid().'@example.test';
            $existing=DB::table('workspaces')->where('slug','atomos')->first();
            if($existing) $w=$existing->id; else DB::table('workspaces')->insert(['id'=>$w,'slug'=>'atomos','name'=>'Atomos','support_label'=>'Atomos Support','created_at'=>$now,'updated_at'=>$now]);
            DB::table('users')->insert(['id'=>$u,'email'=>$email,'display_name'=>'Local fixture','password_hash'=>password_hash('LocalFixture123!',PASSWORD_BCRYPT),'created_at'=>$now,'updated_at'=>$now]);
            DB::table('workspace_members')->insert(['id'=>(string)Str::uuid(),'user_id'=>$u,'workspace_id'=>$w,'role'=>'manager','created_at'=>$now]);
            $this->postJson('/auth/login',['email'=>$email,'password'=>'wrong'])->assertUnauthorized();
            $s=$this->postJson('/auth/login',['email'=>$email,'password'=>'LocalFixture123!'])->assertOk()->assertJsonPath('workspace.slug','atomos')->assertJsonStructure(['user'=>['id','email','displayName','role'],'workspace'=>['id','slug','name','supportLabel'],'accessToken','refreshToken','accessTokenExpiresAt'])->json();
            $this->withToken($s['accessToken'])->getJson('/auth/me')->assertOk()->assertJsonPath('user.id',$u);
            $this->withToken($s['refreshToken'])->getJson('/auth/me')->assertUnauthorized();
            $bad=JWT::encode(['sub'=>$u,'workspaceId'=>(string)Str::uuid(),'type'=>'access','exp'=>time()+900],config('supportcenter.access_secret'),'HS256');
            $this->withToken($bad)->getJson('/auth/me')->assertUnauthorized();
            $this->withToken($s['accessToken'])->getJson('/api/zendesk-mobile-period?period=invalid')->assertStatus(400);
            // Fixture data in transaction only. Do not touch existing real report rows.
            if(!DB::table('support_mobile_period_active')->where('workspace_slug','atomos')->exists()&&!DB::table('support_mobile_period_reports')->where('workspace_slug','atomos')->where('period_key','today')->exists()) {
                $this->getJson('/api/zendesk-mobile-period?period=today')->assertStatus(503);
                $report=['meta'=>['workspace'=>'atomos','snapshotStatus'=>'ready','syncStatus'=>'ok','syncedAt'=>'old','lastError'=>null],'tickets'=>[],'fields'=>[],'forms'=>[],'agents'=>[],'groups'=>[],'slaEvents'=>[],'satisfaction'=>[],'metrics'=>[],'slaLoaded'=>true,'satisfactionLoaded'=>true,'metricsLoaded'=>true];
                DB::table('support_mobile_period_reports')->insert(['workspace_slug'=>'atomos','period_key'=>'today','source_synced_at'=>$now,'published_at'=>$now,'summary'=>'{}','report'=>json_encode($report)]);
                $m=$this->getJson('/api/zendesk-mobile-period?period=today&meta=1')->assertOk()->json();
                $this->getJson('/api/zendesk-mobile-period?period=today')->assertOk()->assertJsonPath('report.meta.syncedAt',$m['version']);
                $version=gmdate('Y-m-d H:i:s',time()+1);
                foreach(['today','30','60','90'] as $period) DB::table('support_mobile_period_versions')->insert(['workspace_slug'=>'atomos','period_key'=>$period,'source_synced_at'=>$version,'staged_at'=>$now,'summary'=>'{}','report'=>json_encode($report)]);
                DB::table('support_mobile_period_active')->insert(['workspace_slug'=>'atomos','source_synced_at'=>$version,'published_at'=>$now]);
                $active=$this->getJson('/api/zendesk-mobile-period?period=today&meta=1')->assertOk()->json();
                $this->assertNotSame($m['version'],$active['version']);
                $gz=$this->getJson('/api/zendesk-mobile-period?period=90',['Accept-Encoding'=>'gzip'])->assertOk()->assertHeader('Content-Encoding','gzip');
                $decoded=json_decode(gzdecode($gz->getContent()),true,512,JSON_THROW_ON_ERROR);
                $this->assertSame($active['version'],$decoded['report']['meta']['syncedAt']);
                $this->assertSame('90',$decoded['period']);
            }
            $next=$this->postJson('/auth/refresh',['refreshToken'=>$s['refreshToken']])->assertOk()->json();
            $this->assertNotSame($s['refreshToken'],$next['refreshToken']);
            $this->postJson('/auth/refresh',['refreshToken'=>$s['refreshToken']])->assertUnauthorized();
            $this->postJson('/auth/logout',['refreshToken'=>$next['refreshToken']])->assertOk();
            $this->postJson('/auth/refresh',['refreshToken'=>$next['refreshToken']])->assertUnauthorized();
        } finally { DB::rollBack(); }
    }
}
