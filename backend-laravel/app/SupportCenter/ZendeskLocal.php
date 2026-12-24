<?php
namespace App\SupportCenter;
use Illuminate\Support\Facades\{DB,Crypt,Http};
final class ZendeskLocal {
 public function __construct(private string $subdomain,private string $email,private string $token){
  if(!preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/D',$subdomain)||!filter_var($email,FILTER_VALIDATE_EMAIL)||$token===''||preg_match('/[\r\n]/',$token))throw new \InvalidArgumentException('Invalid Zendesk credentials');
 }
 public static function forWorkspace(string $slug): self {
  LocalDatabase::guard();
  $row=DB::table('zendesk_api_credentials')->where('workspace_slug',$slug)->first();
  if(!$row)throw new \RuntimeException('Zendesk credentials not configured');
  $c=json_decode(Crypt::decryptString($row->credentials_enc),true,512,JSON_THROW_ON_ERROR);
  return new self($c['subdomain'],$c['email'],$c['token']);
 }
 private function origin(): string {return 'https://'.$this->subdomain.'.zendesk.com';}
 public function url(string $path): string {
  $url=str_starts_with($path,'/api/v2/')?$this->origin().$path:$path;
  $u=parse_url($url);
  if(!$u||($u['scheme']??'')!=='https'||($u['host']??'')!==$this->subdomain.'.zendesk.com'||isset($u['user'],$u['pass'])||isset($u['user'])||isset($u['pass'])||isset($u['port'])||isset($u['fragment'])||!str_starts_with($u['path']??'','/api/v2/'))throw new \RuntimeException('Unexpected Zendesk pagination URL');
  return $url;
 }
 public function get(string $path): array {
  $url=$this->url($path);
  for($i=0;$i<4;$i++){
   try{$r=Http::acceptJson()->withBasicAuth($this->email.'/token',$this->token)->connectTimeout(15)->timeout(90)->withOptions(['allow_redirects'=>false])->get($url);}catch(\Throwable){throw new \RuntimeException('Zendesk connection failed');}
   if($r->successful()){$v=$r->json();if(!is_array($v))throw new \RuntimeException('Invalid Zendesk response');return $v;}
   if($i<3&&($r->status()===429||$r->status()>=500)){
    $delay=$r->header('Retry-After');$seconds=is_numeric($delay)?(int)ceil((float)$delay):($delay?max(1,(int)strtotime($delay)-time()):2**$i);
    if($seconds>120)throw new \RuntimeException('Zendesk rate limit; retry later');sleep(max(1,$seconds));continue;
   }
   throw new \RuntimeException('Zendesk HTTP '.$r->status());
  }
  throw new \RuntimeException('Zendesk retries exhausted');
 }
 public function pages(string $path,string $key,int $limit,bool $incremental=false,?callable $stop=null): \Generator {
  $seen=[];
  for($i=0;$i<$limit;$i++){
   $url=$this->url($path);$hash=hash('sha256',$url);if(isset($seen[$hash]))throw new \RuntimeException('Zendesk pagination stalled');$seen[$hash]=true;
   $body=$this->get($url);if(!isset($body[$key])||!is_array($body[$key])||!array_is_list($body[$key]))throw new \RuntimeException('Missing Zendesk collection '.$key);
   foreach($body[$key] as $row){if(!is_array($row))throw new \RuntimeException('Malformed Zendesk row');yield $row;}
   if($stop&&$stop($body[$key]))return;
   if(($body['end_of_stream']??null)===true||($body['meta']['has_more']??null)===false)return;
   $next=$body['links']['next']??$body['next_page']??$body['after_url']??null;
   if(!$next){if($incremental||($body['meta']['has_more']??false)===true)throw new \RuntimeException('Incomplete Zendesk pagination');if(!in_array($key,['ticket_forms','ticket_fields'],true)&&!array_key_exists('next_page',$body)&&!array_key_exists('has_more',$body['meta']??[]))throw new \RuntimeException('Missing pagination metadata');return;}
   if(!is_string($next))throw new \RuntimeException('Invalid pagination cursor');$path=$next;
  }
  throw new \RuntimeException('Zendesk page limit reached; no snapshot committed');
 }
 public function identity(): array {
  $u=$this->get('/api/v2/users/me.json')['user']??null;
  if(!is_array($u)||!isset($u['id'],$u['role']))throw new \RuntimeException('Zendesk identity missing');return $u;
 }
}
