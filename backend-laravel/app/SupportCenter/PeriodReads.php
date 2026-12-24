<?php
namespace App\SupportCenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
final class PeriodReads {
 public static function get(Request $r,Auth $a){
  $slug=$a->context($r)['workspace']['slug'];$period=$r->query('period','today');
  $headers=['Content-Type'=>'application/json; charset=utf-8','Cache-Control'=>'private, no-store','Vary'=>'Authorization, Accept-Encoding'];
  if(!is_string($period)||!in_array($period,ReportBuilder::PERIODS,true))return response()->json(['error'=>'Invalid period'],400,$headers);
  $meta=$r->query('meta')==='1';
  $entry=DB::transaction(function()use($slug,$period,$meta){
   $active=DB::table('support_mobile_period_active')->where('workspace_slug',$slug)->sharedLock()->first(['source_synced_at']);
   $q=DB::table($active?'support_mobile_period_versions':'support_mobile_period_reports')->where('workspace_slug',$slug)->where('period_key',$period);
   if($active)$q->where('source_synced_at',$active->source_synced_at);
   $row=(clone $q)->first(['source_synced_at']);if(!$row)return null;
   $version=ReportBuilder::version($row->source_synced_at);
   if($meta)return ['version'=>$version];
   $info=(clone $q)->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(report,'$.meta.workspace')) AS ws, JSON_UNQUOTE(JSON_EXTRACT(report,'$.meta.snapshotStatus')) AS state, JSON_UNQUOTE(JSON_EXTRACT(report,'$.meta.syncedAt')) AS stamp, JSON_TYPE(report) AS report_type, JSON_TYPE(summary) AS summary_type, OCTET_LENGTH(CAST(report AS CHAR CHARACTER SET utf8mb4)) AS report_bytes, OCTET_LENGTH(CAST(summary AS CHAR CHARACTER SET utf8mb4)) AS summary_bytes")->first();
   if(!$info||$info->ws!==$slug||$info->state!=='ready'||$info->report_type!=='OBJECT'||$info->summary_type!=='OBJECT')return ['error'=>'P31_REPORT_INVALID'];
   // Guard against process OOM before asking PDO to materialize the document. Estimate is conservative, not a guarantee.
   $bytes=(int)$info->report_bytes+(int)$info->summary_bytes;$limit=ini_get('memory_limit');
   $unit=strtolower(substr((string)$limit,-1));$max=(int)$limit; if($max>0)$max*=match($unit){'g'=>1073741824,'m'=>1048576,'k'=>1024,default=>1};
   if($max>0&&$bytes*4+memory_get_usage(true)+16777216>$max)return ['error'=>'PERIOD_MEMORY_BUDGET','bytes'=>$bytes];
   // P31 usually already has canonical version. P30 compatibility uses SQL to normalize only when needed.
   $raw=$info->stamp===$version?(clone $q)->first(['summary','report']):(clone $q)->selectRaw("summary, JSON_SET(report,'$.meta.syncedAt',?) AS report",[$version])->first();
   if(!$raw||!is_string($raw->report)||!is_string($raw->summary))return ['error'=>'P31_REPORT_INVALID'];
   return ['version'=>$version,'summary'=>$raw->summary,'report'=>$raw->report];
  });
  if(!$entry)return response()->json(['error'=>'P30_PERIOD_NOT_PUBLISHED','workspace'=>$slug,'period'=>$period],503,$headers);
  if(isset($entry['error']))return response()->json(['error'=>$entry['error']]+(isset($entry['bytes'])?['reportBytes'=>$entry['bytes']]:[]),503,$headers);
  $version=$entry['version'];if($meta)return response()->json(['workspace'=>$slug,'period'=>$period,'version'=>$version,'snapshotStatus'=>'ready'],200,$headers);
  $gzip=str_contains(strtolower($r->header('Accept-Encoding','')),'gzip');
  $wire=PeriodWire::encode($slug,$period,$version,$entry['summary'],$entry['report'],$gzip);
  if($gzip)$headers['Content-Encoding']='gzip';
  return response($wire,200,$headers);
 }
}
