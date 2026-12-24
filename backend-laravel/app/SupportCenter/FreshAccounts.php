<?php
namespace App\SupportCenter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
final class FreshAccounts {
 public static function workspaces(): void {
  LocalDatabase::guard();
  DB::transaction(function(){foreach(['atomos'=>'Atomos','angelbird'=>'Angelbird'] as $slug=>$name){
   if(!DB::table('workspaces')->where('slug',$slug)->exists()) DB::table('workspaces')->insert(['id'=>(string)Str::uuid(),'slug'=>$slug,'name'=>$name,'support_label'=>$name.' Support','created_at'=>now('UTC'),'updated_at'=>now('UTC')]);
  }});
 }
 public static function create(string $slug,string $email,string $name,string $password,string $role): void {
  LocalDatabase::guard();$email=strtolower(trim($email));$name=trim($name);
  if(!in_array($slug,['atomos','angelbird'],true)||!in_array($role,['manager','admin'],true)||!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>254||$name===''||strlen($name)>255||strlen($password)<12||strlen($password)>72||str_contains($password,"\0")) throw new \InvalidArgumentException('Invalid new account details');
  DB::transaction(function()use($slug,$email,$name,$password,$role){
   $w=DB::table('workspaces')->where('slug',$slug)->where('is_active',true)->lockForUpdate()->first();
   if(!$w||DB::table('users')->where('email',$email)->exists())throw new \RuntimeException('Workspace unavailable or email already used; existing user preserved');
   $u=(string)Str::uuid();$now=now('UTC');
   DB::table('users')->insert(['id'=>$u,'email'=>$email,'display_name'=>$name,'role'=>$role,'password_hash'=>password_hash($password,PASSWORD_BCRYPT),'is_active'=>true,'created_at'=>$now,'updated_at'=>$now]);
   DB::table('workspace_members')->insert(['id'=>(string)Str::uuid(),'user_id'=>$u,'workspace_id'=>$w->id,'role'=>$role,'is_active'=>true,'created_at'=>$now]);
  });
 }
}
