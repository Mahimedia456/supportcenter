<?php
namespace App\SupportCenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Read bounded MySQL JSON slices without decoding the entire published snapshot. */
final class SnapshotPages {
 public const MAX_BYTES=4194304;
 public static function path(string $part):string {
  if(!in_array($part,ReportBuilder::PARTS,true))throw new \InvalidArgumentException('Invalid part');
  return '$."'.$part.'"';
 }
 public static function pagination(int $offset,int $total,int $size):array {
  if($size<0||($offset<$total&&$size===0)||$size>max(0,$total-$offset))throw new \RuntimeException('Invalid page length');
  $done=$offset+$size >= $total;
  return ['done'=>$done,'nextOffset'=>$done?null:$offset+$size];
 }
 public static function selectedIndexes(array $rows,string $part,int $begin,int $end,array $ids=[]):array {
  $selected=[];
  foreach($rows as $row){
   $i=(int)$row->ord-1;
   if($part==='tickets'||$part==='satisfaction'){
    $t=ReportBuilder::timestamp($row->created_at??null)??ReportBuilder::timestamp($row->updated_at??null);
    if($t!==null&&$t>=$begin&&$t<=$end)$selected[]=[$i,$t];
   }elseif(isset($ids[(string)($row->ticket_id??'')])&&($part!=='metric-events'||$row->event_type==='breach'))$selected[]=[$i,0];
  }
  if($part==='tickets'||$part==='satisfaction')usort($selected,fn($a,$b)=>($b[1]<=>$a[1])?:($a[0]<=>$b[0]));
  return array_column($selected,0);
 }
 private static function indexRows(string $slug,string $part):array {
  // Only scalar metadata and ordinality cross the DB connection. Whitelisted JSON path.
  $path=self::path($part).'[*]';
  $sql="SELECT j.ord,j.id,j.ticket_id,j.created_at,j.updated_at,j.event_type FROM support_mobile_published p JOIN JSON_TABLE(p.payload, '$path' COLUMNS (ord FOR ORDINALITY, id VARCHAR(32) PATH '$.id' NULL ON EMPTY NULL ON ERROR, ticket_id VARCHAR(32) PATH '$.ticket_id' NULL ON EMPTY NULL ON ERROR, created_at VARCHAR(64) PATH '$.created_at' NULL ON EMPTY NULL ON ERROR, updated_at VARCHAR(64) PATH '$.updated_at' NULL ON EMPTY NULL ON ERROR, event_type VARCHAR(32) PATH '$.type' NULL ON EMPTY NULL ON ERROR)) AS j ON TRUE WHERE p.workspace_slug=? ORDER BY j.ord";
  return DB::select($sql,[$slug]);
 }
 private static function selection(string $slug,string $part,string $period,string $version):?array {
  if(!in_array($part,['tickets','satisfaction','metrics','metric-events'],true))return null;
  $end=ReportBuilder::timestamp($version);if($end===null)throw new \RuntimeException('Invalid version');$begin=ReportBuilder::cutoff($period,$end);
  $ids=[];
  if($part==='metrics'||$part==='metric-events'){
   foreach(self::indexRows($slug,'tickets') as $t){$date=ReportBuilder::timestamp($t->created_at??null)??ReportBuilder::timestamp($t->updated_at??null);if($date!==null&&$date>=$begin&&$date<=$end&&$t->id!==null)$ids[(string)$t->id]=true;}
  }
  return self::selectedIndexes(self::indexRows($slug,$part),$part,$begin,$end,$ids);
 }
 public static function rawPage($q,string $part,int $offset,int $limit,?array $indexes=null):array {
  $base=self::path($part);
  if($indexes===null){
   $m=(clone $q)->selectRaw('JSON_TYPE(JSON_EXTRACT(payload,?)) AS kind, JSON_LENGTH(JSON_EXTRACT(payload,?)) AS n',[$base,$base])->first();
   if(!$m||$m->kind!=='ARRAY')throw new \RuntimeException('Invalid collection');$total=(int)$m->n;
  }else $total=count($indexes);
  $size=min($limit,max(0,$total-$offset));
  while($size>0){
   if($indexes===null){$last=$offset+$size-1;$paths=[$base.($size===1?"[$offset]":"[$offset to $last]")];}
   else $paths=array_map(fn($i)=>$base."[$i]",array_slice($indexes,$offset,$size));
   $expr='JSON_EXTRACT(payload,'.implode(',',array_fill(0,count($paths),'?')).')';
   $page=(clone $q)->selectRaw("CASE WHEN OCTET_LENGTH(CAST($expr AS CHAR CHARACTER SET utf8mb4)) <= ".self::MAX_BYTES." THEN $expr ELSE NULL END AS chunk",array_merge($paths,$paths))->first();
   if($page&&is_string($page->chunk)){
    $raw=$size===1?'['.$page->chunk.']':$page->chunk;
    if(!str_starts_with($raw,'['))throw new \RuntimeException('Invalid page JSON');
    return ['raw'=>$raw]+self::pagination($offset,$total,$size);
   }
   if($size===1)throw new HttpException(503,'SNAPSHOT_ROW_TOO_LARGE');
   $size=max(1,intdiv($size,2));
  }
  return ['raw'=>'[]']+self::pagination($offset,$total,0);
 }
 public static function wire(array $head,array $page):string {
  $header=ReportBuilder::json($head);
  return substr($header,0,-1).',"items":'.$page['raw'].',"done":'.($page['done']?'true':'false').',"nextOffset":'.($page['nextOffset']===null?'null':(string)$page['nextOffset']).'}';
 }
 public static function get(Request $r,string $slug,string $part,string $period,bool $legacy,int $offset,int $limit){
  $headers=['Content-Type'=>'application/json; charset=utf-8','Cache-Control'=>'private, no-store, max-age=0'];
  try{
   $result=DB::transaction(function()use($r,$slug,$part,$period,$legacy,$offset,$limit){
    $q=DB::table('support_mobile_published')->where('workspace_slug',$slug);
    $row=(clone $q)->sharedLock()->first(['source_synced_at']);
    $head=['workspace'=>$slug,'part'=>$part];
    if(!$row){if(!$legacy)return ['missing'=>true];return ['head'=>$head,'page'=>['raw'=>'[]','done'=>true,'nextOffset'=>null]];}
    $version=ReportBuilder::version($row->source_synced_at);
    $requested=$r->query('version','');
    if(!$legacy&&(!is_string($requested)||($requested!==''&&$requested!==$version)))return ['conflict'=>$version];
    if(!$legacy)$head+=['period'=>$period,'syncedAt'=>$version];
    $indices=$legacy?null:self::selection($slug,$part,$period,$version);
    return ['head'=>$head,'page'=>self::rawPage($q,$part,$offset,$limit,$indices)];
   });
   if(isset($result['conflict']))return response()->json(['error'=>'SNAPSHOT_VERSION_CHANGED','syncedAt'=>$result['conflict']],409,$headers);
   if(isset($result['missing']))return MobileReads::response(MobileReads::meta(null,$slug)+['source'=>'published-db','period'=>$period,'items'=>[],'done'=>true,'nextOffset'=>null]);
   return response(self::wire($result['head'],$result['page']),200,$headers);
  }catch(HttpException $e){return response()->json(['error'=>'SNAPSHOT_ROW_TOO_LARGE'],$e->getStatusCode(),$headers);}
  catch(\Throwable $e){$state=$e instanceof \Illuminate\Database\QueryException?(string)($e->errorInfo[0]??''):'none';$code=$e instanceof \Illuminate\Database\QueryException?(int)($e->errorInfo[1]??0):0;\Illuminate\Support\Facades\Log::warning('L09_SNAPSHOT_PAGE_FAILED',['part'=>$part,'workspace'=>$slug,'sqlstate'=>preg_replace('/[^A-Z0-9]/','',$state),'mysql_errno'=>$code]);return response()->json(['error'=>'SNAPSHOT_PAGE_FAILED'],503,$headers);}
 }
 public static function findTicket(string $slug,int $id):?array {
  return DB::transaction(function()use($slug,$id){
   $q=DB::table('support_mobile_published')->where('workspace_slug',$slug);
   if(!(clone $q)->sharedLock()->first(['source_synced_at']))throw new HttpException(503,'Snapshot not published');
   $hit=DB::selectOne("SELECT j.ord FROM support_mobile_published p JOIN JSON_TABLE(p.payload, '$.\"tickets\"[*]' COLUMNS (ord FOR ORDINALITY, id VARCHAR(32) PATH '$.id' NULL ON EMPTY NULL ON ERROR)) AS j ON TRUE WHERE p.workspace_slug=? AND j.id=? LIMIT 1",[$slug,(string)$id]);
   if(!$hit)return null;
   $page=self::rawPage($q,'tickets',(int)$hit->ord-1,1);
   $items=json_decode($page['raw'],true,512,JSON_THROW_ON_ERROR);
   $ticket=$items[0]??null;return is_array($ticket)&&(string)($ticket['id']??'')===(string)$id?$ticket:null;
  });
 }
}
