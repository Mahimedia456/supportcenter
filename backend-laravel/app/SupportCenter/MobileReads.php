<?php
namespace App\SupportCenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
final class MobileReads {
 public static function response(array $body,int $status=200){return response()->json($body,$status)->header('Cache-Control','private, no-store, max-age=0');}
 private static function fail(string $msg,int $status):never{throw new HttpException($status,$msg);}
 public static function published(string $slug,bool $payload=true):?object{return DB::table('support_mobile_published')->where('workspace_slug',$slug)->first($payload?['*']:['source_synced_at','published_at','report_timezone','summary']);}
 public static function data(object $row):array{return json_decode($row->payload,true,512,JSON_THROW_ON_ERROR);}
 public static function meta(?object $row,string $slug):array{return ['workspace'=>$slug,'scopeDays'=>90,'syncedAt'=>$row?ReportBuilder::version($row->source_synced_at):null,'syncStatus'=>$row?'ok':'never','lastError'=>null,'snapshotStatus'=>$row?'ready':'missing'];}
 private static function number(mixed $raw,int $min,int $max):int {if((!is_string($raw)&&!is_int($raw))||!preg_match('/^\d+$/D',(string)$raw)||strlen((string)$raw)>10||(int)$raw<$min||(int)$raw>$max)self::fail('Invalid pagination',400);return (int)$raw;}
 public static function snapshot(Request $r,string $slug,bool $legacy){
  $part=$r->query('part',$legacy?'':'meta');$period=$legacy?'90':$r->query('period','today');
  if(!is_string($period)||!in_array($period,['today','7','30','60','90'],true))return self::response(['error'=>'Invalid period'],400);
  if(!is_string($part)||!in_array($part,array_merge(ReportBuilder::PARTS,$legacy?['','meta']:['meta','summary']),true))return self::response(['error'=>'Invalid part'],400);
  if(in_array($part,ReportBuilder::PARTS,true)){
   $offset=self::number($r->query('offset','0'),0,1000000);$limit=self::number($r->query('limit',$legacy?'100':'30'),1,$legacy?150:60);
   return SnapshotPages::get($r,$slug,$part,$period,$legacy,$offset,$limit);
  }
  $metaOnly=in_array($part,['meta','summary'],true);$row=self::published($slug,!$metaOnly);$meta=self::meta($row,$slug);
  if($legacy&&$part==='meta')return self::response($meta);
  if(!$legacy&&!$row)return self::response($meta+['source'=>'published-db','period'=>$period,'items'=>[],'done'=>true,'nextOffset'=>null]);
  if(!$legacy&&$metaOnly){$summary=json_decode($row->summary,true,512,JSON_THROW_ON_ERROR)[$period]??(object)[];return self::response($part==='meta'?$meta+['publishedAt'=>ReportBuilder::version($row->published_at),'reportTimezone'=>$row->report_timezone,'source'=>'published-db','period'=>$period,'summary'=>$summary]:['workspace'=>$slug,'period'=>$period,'syncedAt'=>$meta['syncedAt'],'summary'=>$summary,'complete'=>true,'source'=>'published-db']);}
  $p=$row?self::data($row):array_fill_keys(ReportBuilder::PARTS,[]);
  if($legacy&&$part===''){ $p['metricEvents']=$p['metric-events'];unset($p['metric-events']);return self::response($meta+$p);}
  if(!$legacy){$v=$r->query('version','');if(!is_string($v)||($v!==''&&$v!==$meta['syncedAt']))return self::response(['error'=>'SNAPSHOT_VERSION_CHANGED','syncedAt'=>$meta['syncedAt']],409);$p=ReportBuilder::select($p,$period,ReportBuilder::timestamp($meta['syncedAt']));}
  $offset=self::number($r->query('offset','0'),0,1000000);$limit=self::number($r->query('limit',$legacy?'100':'30'),1,$legacy?150:60);$items=$p[$part];$done=$offset+$limit>=count($items);
  $result=['workspace'=>$slug,'part'=>$part,'items'=>array_slice($items,$offset,$limit),'done'=>$done,'nextOffset'=>$done?null:$offset+$limit];if(!$legacy)$result+=['period'=>$period,'syncedAt'=>$meta['syncedAt']];return self::response($result);
 }
 public static function ticketId(mixed $raw):int {if((!is_int($raw)&&!is_string($raw))||!preg_match('/^[1-9]\d*$/D',(string)$raw)||strlen((string)$raw)>15)self::fail('Valid ticketId required',400);return (int)$raw;}
 public static function conversation(string $slug,int $id):array {
  $ticket=SnapshotPages::findTicket($slug,$id);if(!$ticket)self::fail('Ticket not found in workspace snapshot',404);
  $updated=$ticket['updated_at']??$ticket['created_at']??null;$ts=ReportBuilder::timestamp($updated);$row=DB::table('zendesk_ticket_conversation_snapshots')->where('workspace_slug',$slug)->where('ticket_id',$id)->first();
  if($row&&$ts!==null&&$row->ticket_updated_at&&strtotime($row->ticket_updated_at.' UTC')>=$ts){$comments=json_decode($row->comments,true,512,JSON_THROW_ON_ERROR);$synced=ReportBuilder::version($row->synced_at);}
  else {try{$comments=iterator_to_array(ZendeskLocal::forWorkspace($slug)->pages('/api/v2/tickets/'.$id.'/comments.json?per_page=100','comments',100),false);}catch(\Throwable){self::fail('Zendesk conversation unavailable',503);}
   $now=now('UTC')->format('Y-m-d H:i:s.u');$stamp=$ts===null?null:gmdate('Y-m-d H:i:s',$ts);DB::transaction(function()use($slug,$id,$stamp,$comments,$now){$q=DB::table('zendesk_ticket_conversation_snapshots')->where('workspace_slug',$slug)->where('ticket_id',$id);$old=$q->lockForUpdate()->first();if($old&&$old->ticket_updated_at&&(!$stamp||$old->ticket_updated_at>$stamp))return;DB::table('zendesk_ticket_conversation_snapshots')->upsert([['workspace_slug'=>$slug,'ticket_id'=>$id,'ticket_updated_at'=>$stamp,'comments'=>ReportBuilder::json($comments),'comment_count'=>count($comments),'synced_at'=>$now,'updated_at'=>$now]],['workspace_slug','ticket_id'],['ticket_updated_at','comments','comment_count','synced_at','updated_at']);});$synced=ReportBuilder::version($now);
  }
  return ['workspace'=>$slug,'ticketId'=>$id,'comments'=>$comments,'commentCount'=>count($comments),'syncedAt'=>$synced,'ticketUpdatedAt'=>$ts===null?null:gmdate('Y-m-d\TH:i:s',$ts).'.000Z','snapshotStatus'=>'ready'];
 }
 public static function legacy(Request $r,string $slug,string $kind,?string $id=null){
  // These two legacy endpoints require Zendesk views, which are not stored in the source snapshot.
  if(in_array($kind,['views','view-tickets'],true)){try{$z=ZendeskLocal::forWorkspace($slug);$key=$kind==='views'?'views':'tickets';$path=$kind==='views'?'/api/v2/views.json?active=true':'/api/v2/views/'.self::ticketId($id).'/tickets.json?per_page=100';$items=iterator_to_array($z->pages($path,$key,100),false);return self::response([$key=>$items]);}catch(HttpException $e){throw $e;}catch(\Throwable){return self::response(['error'=>'Zendesk views unavailable'],503);}}
  $pub=self::published($slug);if(!$pub)return self::response(['error'=>'SNAPSHOT_NOT_PUBLISHED'],503);$p=self::data($pub);$end=ReportBuilder::timestamp(ReportBuilder::version($pub->source_synced_at));
  if($kind==='detail'){$tid=self::ticketId($id);$ticket=null;$metric=null;foreach($p['tickets'] as $t)if((string)$t['id']===(string)$tid){$ticket=$t;break;}if(!$ticket)return self::response(['error'=>'Ticket not found in workspace snapshot'],404);foreach($p['metrics'] as $m)if((string)($m['ticket_id']??'')===(string)$tid){$metric=$m;break;}$conv=self::conversation($slug,$tid);return self::response(['ticket'=>$ticket,'comments'=>$conv['comments'],'ticket_metric'=>$metric]);}
  $keys=['forms'=>'ticket_forms','fields'=>'ticket_fields','groups'=>'groups','agents'=>'users'];if(isset($keys[$kind]))return self::response([$keys[$kind]=>$p[$kind]]);
  if($kind==='tickets'){$tickets=$p['tickets'];usort($tickets,fn($a,$b)=>(ReportBuilder::timestamp($b['updated_at']??null)??0)<=>(ReportBuilder::timestamp($a['updated_at']??null)??0));return self::response(['tickets'=>array_slice($tickets,0,100)]);}
  $max=$kind==='analytics'?3650:($kind==='metric-events'?90:365);$daysRaw=$r->query('days',$kind==='metric-events'?'30':'90');$days=is_scalar($daysRaw)&&is_numeric($daysRaw)?max(1,min($max,(int)$daysRaw)):($kind==='metric-events'?30:90);$start=$end-min(90,$days)*86400;
  $tickets=array_values(array_filter($p['tickets'],fn($x)=>ReportBuilder::within($x,$start,$end)));$ids=array_fill_keys(array_map(fn($t)=>(string)$t['id'],$tickets),true);$limited=$days>90||($kind==='analytics'&&$r->query('scope')==='all');
  if($kind==='analytics')return self::response(['days'=>$days,'scope'=>$r->query('scope')==='all'?'all':'recent','tickets'=>$tickets,'count'=>count($tickets),'limited'=>$limited]);
  if($kind==='satisfaction'){$rows=array_values(array_filter($p['satisfaction'],fn($x)=>ReportBuilder::within($x,$start,$end)));return self::response(['days'=>$days,'ratings'=>$rows,'count'=>count($rows),'limited'=>$limited]);}
  if($kind==='metrics'){$rows=array_values(array_filter($p['metrics'],fn($x)=>isset($ids[(string)($x['ticket_id']??'')])));return self::response(['days'=>$days,'metrics'=>$rows,'count'=>count($rows),'limited'=>$limited]);}
  // Raw metric events intentionally kept in source, but only breach events in the mobile published snapshot.
  $rows=array_values(array_filter($p['metric-events'],fn($x)=>($t=ReportBuilder::timestamp($x['time']??null)??ReportBuilder::date($x))!==null&&$t>=$start&&$t<=$end));return self::response(['available'=>true,'days'=>$days,'events'=>$rows,'count'=>count($rows),'limited'=>true,'reason'=>'Published SLA breach events only']);
 }
}
