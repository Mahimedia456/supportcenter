<?php
namespace App\SupportCenter;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class Auth
{
    private function fail(string $message='Session expired.'): never { throw new HttpException(401,$message); }
    private function secret(string $type): string {
        $s=(string)config('supportcenter.'.$type.'_secret');
        if(strlen($s)<32) throw new \RuntimeException('Local JWT key not configured.');
        return $s;
    }
    private function decode(string $token,string $type): object {
        $key=$this->secret($type);
        try { $p=JWT::decode($token,new Key($key,'HS256')); }
        catch (\Exception $e) { $this->fail('Access token expired or invalid.'); }
        if(($p->type??null)!==$type || !is_string($p->sub??null) || !isset($p->exp)) $this->fail();
        return $p;
    }
    private function user(string $id): object {
        $u=DB::table('users')->where('id',$id)->where('is_active',true)->first();
        if(!$u) $this->fail(); return $u;
    }
    private function membership(string $id, ?string $workspaceId=null): object {
        $q=DB::table('workspace_members as m')->join('workspaces as w','w.id','=','m.workspace_id')
            ->where('m.user_id',$id)->where('m.is_active',true)->where('w.is_active',true)
            ->whereIn('m.role',['manager','admin'])->whereIn('w.slug',['atomos','angelbird']);
        if($workspaceId!==null) $q->where('w.id',$workspaceId);
        $w=$q->orderBy('m.created_at')->orderBy('m.id')->first(['w.id','w.slug','w.name','w.support_label','m.role']);
        if(!$w) $this->fail('No active workspace assigned.'); return $w;
    }
    private function identity(object $u,object $w): array {
        return ['user'=>['id'=>$u->id,'email'=>$u->email,'displayName'=>$u->display_name,'role'=>$w->role],
                'workspace'=>['id'=>$w->id,'slug'=>$w->slug,'name'=>$w->name,'supportLabel'=>$w->support_label]];
    }
    private function issue(object $u, object $w): array {
        $now=time(); $accessExp=$now+(int)config('supportcenter.access_ttl'); $refreshExp=$now+(int)config('supportcenter.refresh_days')*86400;
        $access=JWT::encode(['sub'=>$u->id,'email'=>$u->email,'workspaceId'=>$w->id,'role'=>$w->role,'type'=>'access','iat'=>$now,'exp'=>$accessExp],$this->secret('access'),'HS256');
        $refresh=JWT::encode(['sub'=>$u->id,'type'=>'refresh','nonce'=>(string)Str::uuid(),'iat'=>$now,'exp'=>$refreshExp],$this->secret('refresh'),'HS256');
        DB::table('user_sessions')->insert(['id'=>(string)Str::uuid(),'user_id'=>$u->id,'refresh_token_hash'=>hash('sha256',$refresh),'expires_at'=>gmdate('Y-m-d H:i:s',$refreshExp),'created_at'=>gmdate('Y-m-d H:i:s',$now)]);
        return $this->identity($u,$w)+['accessToken'=>$access,'refreshToken'=>$refresh,'accessTokenExpiresAt'=>gmdate('Y-m-d\TH:i:s',$accessExp).'.000Z'];
    }
    public function login(Request $r): array {
        $email=$r->input('email'); $password=$r->input('password');
        if(!is_string($email)||!is_string($password)||strlen($email)>254||strlen($password)>1024||trim($email)===''||$password==='') throw new HttpException(400,'Email and password are required.');
        $u=DB::table('users')->where('email',strtolower(trim($email)))->where('is_active',true)->first();
        if(!$u||!password_verify($password,$u->password_hash)) $this->fail('Invalid email or password.');
        return $this->issue($u,$this->membership($u->id));
    }
    public function refresh(Request $r): array {
        $token=$r->input('refreshToken'); if(!is_string($token)||$token==='') $this->fail();
        $p=$this->decode($token,'refresh');
        return DB::transaction(function() use($p,$token){
            $s=DB::table('user_sessions')->where('user_id',$p->sub)->where('refresh_token_hash',hash('sha256',$token))->lockForUpdate()->first();
            if(!$s||$s->revoked_at!==null||strtotime($s->expires_at.' UTC')<=time()) $this->fail();
            $u=$this->user($p->sub); $w=$this->membership($u->id);
            DB::table('user_sessions')->where('id',$s->id)->update(['revoked_at'=>gmdate('Y-m-d H:i:s')]);
            return $this->issue($u,$w);
        },3);
    }
    public function context(Request $r): array {
        $token=$r->bearerToken(); if(!$token) $this->fail('Missing access token.');
        $p=$this->decode($token,'access'); if(!is_string($p->workspaceId??null)) $this->fail();
        $u=$this->user($p->sub); $w=$this->membership($u->id,$p->workspaceId);
        return $this->identity($u,$w);
    }
    public function logout(Request $r): array {
        // Preserve idempotent logout, allow revocation even if access token expired.
        $token=$r->input('refreshToken');
        if(is_string($token)&&$token!=='') DB::table('user_sessions')->where('refresh_token_hash',hash('sha256',$token))->whereNull('revoked_at')->update(['revoked_at'=>gmdate('Y-m-d H:i:s')]);
        return ['ok'=>true];
    }
}
