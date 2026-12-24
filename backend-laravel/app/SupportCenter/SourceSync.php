<?php
namespace App\SupportCenter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
final class SourceSync {
 public const COLS=['tickets','forms','fields','groups','agents','satisfaction','metrics','metric_events'];
 private static function timestamp(array $r,string $key='created_at'): ?int {
  $v=$r[$key]??$r['updated_at']??$r['created_at']??null;$t=is_string($v)?strtotime($v):false;return $t===false?null:$t;
 }
 public static function run(string $slug,ZendeskLocal $z,int $maxPages,callable $progress): array {
  LocalDatabase::guard();if(!in_array($slug,['atomos','angelbird'],true)||$maxPages<1||$maxPages>5000)throw new \InvalidArgumentException('Invalid sync options');
  $w=DB::table('workspaces')->where('slug',$slug)->where('is_active',true)->first();if(!$w)throw new \RuntimeException('Workspace missing');
  $lock='supportcenter-local-sync-'.$slug;$conn=DB::connection();$pdo=$conn->getPdo();$stmt=$pdo->prepare('SELECT GET_LOCK(?,0)');$stmt->execute([$lock]);if((int)$stmt->fetchColumn()!==1)throw new \RuntimeException('Workspace sync already running');$stmt->closeCursor();
  $stage='reference';$data=[];$start=time()-90*86400;
  try{
   if(($z->identity()['role']??null)!=='admin')throw new \RuntimeException('Zendesk admin permissions needed for incremental exports');
   $spec=['forms'=>['/api/v2/ticket_forms.json?active=true&per_page=100','ticket_forms'],'fields'=>['/api/v2/ticket_fields.json?per_page=100','ticket_fields'],'groups'=>['/api/v2/groups.json?page%5Bsize%5D=100','groups'],'agents'=>['/api/v2/users.json?role%5B%5D=agent&role%5B%5D=admin&page%5Bsize%5D=100','users'],'tickets'=>['/api/v2/incremental/tickets/cursor.json?start_time='.$start,'tickets'],'satisfaction'=>['/api/v2/satisfaction_ratings.json?start_time='.$start.'&page%5Bsize%5D=100','satisfaction_ratings'],'metrics'=>['/api/v2/ticket_metrics.json?page%5Bsize%5D=100','ticket_metrics'],'metric_events'=>['/api/v2/incremental/ticket_metric_events.json?start_time='.$start,'ticket_metric_events']];
   foreach($spec as $stage=>[$path,$key]){
    $items=[];$ticketIds=$stage==='metrics'?array_fill_keys(array_map(fn($r)=>(string)$r['id'],$data['tickets']),true):[];
    $stop=$stage==='metrics'?fn($rows)=>count($rows)>0&&count(array_filter($rows,fn($r)=>self::timestamp($r)!==null&&self::timestamp($r)<$start))===count($rows):null;
    foreach($z->pages($path,$key,$maxPages,in_array($stage,['tickets','metric_events'],true),$stop) as $row){
     if($stage==='tickets'&&(($row['status']??'')==='deleted'||($row['deleted']??false)===true)){unset($items[(string)($row['id']??'')]);continue;}
     if(in_array($stage,['tickets','satisfaction','metric_events'],true)){$date=self::timestamp($row,$stage==='metric_events'?'time':'created_at');if($date!==null&&$date<$start)continue;}
     if($stage==='metrics'&&!isset($ticketIds[(string)($row['ticket_id']??'')]))continue;
     if(!isset($row['id']))throw new \RuntimeException('Zendesk row missing id');$items[(string)$row['id']]=$row;
     if(count($items)>500000)throw new \RuntimeException('Source row safety limit exceeded');
    }
    $data[$stage]=array_values($items);unset($items);$progress($stage,count($data[$stage]));
   }
   $stage='commit';$now=now('UTC')->format('Y-m-d H:i:s.u');$row=['workspace_slug'=>$slug,'synced_at'=>$now,'updated_at'=>$now,'sync_status'=>'ok','last_error'=>null];
   foreach(self::COLS as $col)$row[$col]=json_encode($data[$col],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
   DB::transaction(function()use($pdo,$conn,$lock,$row,$slug,$w,$now){
    if($conn->getPdo()!==$pdo)throw new \RuntimeException('Database lock connection changed');
    $s=$pdo->prepare('SELECT IS_USED_LOCK(?)=CONNECTION_ID()');$s->execute([$lock]);$held=(int)$s->fetchColumn();$s->closeCursor();if($held!==1)throw new \RuntimeException('Sync lock lost');
    DB::table('zendesk_cache_snapshots')->upsert([$row],['workspace_slug'],array_diff(array_keys($row),['workspace_slug']));
    DB::table('sync_state')->upsert([['id'=>(string)Str::uuid(),'workspace_id'=>$w->id,'resource'=>'source','status'=>'ok','last_synced_at'=>$now,'last_error'=>null,'updated_at'=>$now]],['workspace_id','resource'],['status','last_synced_at','last_error','updated_at']);
   });
   return array_map('count',$data);
  }catch(\Throwable $e){
   // Never alter the previous complete raw snapshot; errors go to separate status.
   try{DB::table('sync_state')->upsert([['id'=>(string)Str::uuid(),'workspace_id'=>$w->id,'resource'=>'source','status'=>'error','last_error'=>'Failed at '.$stage,'updated_at'=>now('UTC')]],['workspace_id','resource'],['status','last_error','updated_at']);}catch(\Throwable){}
   throw new \RuntimeException('Source sync failed at '.$stage.'; prior snapshot preserved (check Zendesk permissions, pagination, memory or DB packet limits)');
  }finally{try{$s=$pdo->prepare('SELECT RELEASE_LOCK(?)');$s->execute([$lock]);$s->closeCursor();}catch(\Throwable){}}
 }
}
