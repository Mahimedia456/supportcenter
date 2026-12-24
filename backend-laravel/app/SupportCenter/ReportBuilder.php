<?php
namespace App\SupportCenter;
final class ReportBuilder {
 public const PERIODS=['today','30','60','90'];
 public const PARTS=['tickets','fields','forms','agents','groups','satisfaction','metrics','metric-events'];
 public static function timestamp(mixed $value): ?int {if(!is_string($value)||trim($value)==='')return null;$t=strtotime($value);return $t===false?null:$t;}
 public static function date(array $row): ?int{return self::timestamp($row['created_at']??null)??self::timestamp($row['updated_at']??null);}
 public static function cutoff(string $period,int $end):int {
  if($period==='today')return (new \DateTimeImmutable('@'.$end))->setTimezone(new \DateTimeZone('Asia/Karachi'))->setTime(0,0)->getTimestamp();
  if(!in_array($period,['7','30','60','90'],true))throw new \InvalidArgumentException('Invalid period');return $end-(int)$period*86400;
 }
 public static function within(array $row,int $begin,int $end):bool{$t=self::date($row);return $t!==null&&$t>=$begin&&$t<=$end;}
 public static function select(array $payload,string $period,int $end):array {
  $begin=self::cutoff($period,$end);$out=$payload;
  foreach(['tickets','satisfaction'] as $p){$out[$p]=array_values(array_filter($payload[$p],fn($r)=>self::within($r,$begin,$end)));usort($out[$p],fn($a,$b)=>self::date($b)<=>self::date($a));}
  $ids=array_fill_keys(array_map(fn($r)=>(string)$r['id'],$out['tickets']),true);
  foreach(['metrics','metric-events'] as $p)$out[$p]=array_values(array_filter($payload[$p],fn($r)=>isset($ids[(string)($r['ticket_id']??'')])&&($p!=='metric-events'||($r['type']??null)==='breach')));
  return $out;
 }
 public static function summary(array $p,int $end):array {
  $s=array_fill_keys(['totalTickets','open','pending','highPriority','unassigned','slaBreached','noReplyOver4h','firstReplyOver4h','unsolvedOver72h','satisfactionTotal','satisfactionGood','satisfactionBad'],0);
  $metrics=[];$breaches=[];foreach($p['metrics'] as $m){$id=(string)($m['ticket_id']??'');if($id==='')continue;$old=$metrics[$id]??[0,0];$metrics[$id]=[max($old[0],(int)($m['replies']??0)),max($old[1],(float)($m['reply_time_in_minutes']['calendar']??0))];}
  foreach($p['metric-events'] as $m)if(($m['type']??'')==='breach')$breaches[(string)($m['ticket_id']??'')]=true;
  foreach($p['tickets'] as $t){$s['totalTickets']++;$id=(string)$t['id'];$status=strtolower((string)($t['status']??''));$priority=strtolower((string)($t['priority']??''));$unresolved=in_array($status,['new','open','pending','hold'],true);$created=self::date($t);
   if(in_array($status,['new','open'],true))$s['open']++;if($status==='pending')$s['pending']++;if(in_array($priority,['high','urgent'],true))$s['highPriority']++;if(in_array((string)($t['assignee_id']??''),['','0'],true))$s['unassigned']++;if(isset($breaches[$id]))$s['slaBreached']++;
   if($unresolved&&isset($metrics[$id])&&$metrics[$id][0]===0&&$created!==null&&$created<=$end-14400)$s['noReplyOver4h']++;if(($metrics[$id][1]??0)>240)$s['firstReplyOver4h']++;if($unresolved&&$created!==null&&$created<=$end-259200)$s['unsolvedOver72h']++;
  }
  foreach($p['satisfaction'] as $r){$s['satisfactionTotal']++;$score=strtolower((string)($r['score']??''));if($score==='good')$s['satisfactionGood']++;if($score==='bad')$s['satisfactionBad']++;}return $s;
 }
 private static function project(array $rows,array $keys):array{return array_map(fn($r)=>array_replace(array_fill_keys($keys,null),array_intersect_key($r,array_flip($keys))),$rows);}
 public static function report(string $slug,string $version,array $p):array {
  return ['meta'=>['workspace'=>$slug,'snapshotStatus'=>'ready','syncStatus'=>'ok','syncedAt'=>$version,'lastError'=>null],
   'tickets'=>self::project($p['tickets'],['id','subject','status','priority','created_at','updated_at','description','assignee_id','requester_id','group_id','ticket_form_id','type','tags','custom_fields']),
   'fields'=>$p['fields'],'forms'=>$p['forms'],'agents'=>$p['agents'],'groups'=>$p['groups'],
   'satisfaction'=>self::project($p['satisfaction'],['id','ticket_id','score','comment','created_at','updated_at']),
   'metrics'=>self::project($p['metrics'],['ticket_id','replies','reopens','reply_time_in_minutes']),
   'slaEvents'=>self::project($p['metric-events'],['ticket_id','type','time','created_at','updated_at']), 'slaLoaded'=>true,'satisfactionLoaded'=>true,'metricsLoaded'=>true];
 }
 public static function json(array $v):string{return json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
 public static function version(string $value):string{return (new \DateTimeImmutable($value,new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');}
}
