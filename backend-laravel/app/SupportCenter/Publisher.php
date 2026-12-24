<?php
namespace App\SupportCenter;
use Illuminate\Support\Facades\DB;
final class Publisher {
 public static function decode(object $source):array {
  $p=[];foreach(ReportBuilder::PARTS as $part){$col=$part==='metric-events'?'metric_events':$part;$v=json_decode($source->$col,true,512,JSON_THROW_ON_ERROR);if(!is_array($v)||!array_is_list($v))throw new \RuntimeException('Invalid source collection '.$part);foreach($v as $r)if(!is_array($r))throw new \RuntimeException('Invalid source row');$p[$part]=$v;}
  $p['metric-events']=array_values(array_filter($p['metric-events'],fn($r)=>($r['type']??null)==='breach'));return $p;
 }
 public static function publish(string $slug):array {
  LocalDatabase::guard();if(!in_array($slug,['atomos','angelbird'],true))throw new \InvalidArgumentException('Invalid workspace');
  return DB::transaction(function()use($slug){
   $source=DB::table('zendesk_cache_snapshots')->where('workspace_slug',$slug)->lockForUpdate()->first();if(!$source||$source->sync_status!=='ok'||!$source->synced_at)throw new \RuntimeException('Complete source required');
   $stamp=$source->synced_at;$version=ReportBuilder::version($stamp);$end=ReportBuilder::timestamp($version);if($end===null)throw new \RuntimeException('Invalid source version');
   $active=DB::table('support_mobile_period_active')->where('workspace_slug',$slug)->lockForUpdate()->first();if($active&&$active->source_synced_at>$stamp)throw new \RuntimeException('Source older than active version');
   $p=self::decode($source);$summaries=[];$now=now('UTC')->format('Y-m-d H:i:s.u');
   foreach(['today','7','30','60','90'] as $period){$selected=ReportBuilder::select($p,$period,$end);$summary=ReportBuilder::summary($selected,$end);$summaries[$period]=$summary;
    if($period==='7')continue;$report=ReportBuilder::report($slug,$version,$selected);
    if(count($report['tickets'])!==$summary['totalTickets']||count($report['satisfaction'])!==$summary['satisfactionTotal'])throw new \RuntimeException('Period count mismatch');
    DB::table('support_mobile_period_versions')->upsert([['workspace_slug'=>$slug,'source_synced_at'=>$stamp,'period_key'=>$period,'staged_at'=>$now,'summary'=>ReportBuilder::json($summary),'report'=>ReportBuilder::json($report)]],['workspace_slug','source_synced_at','period_key'],['staged_at','summary','report']);unset($report,$selected);
   }
   $n=DB::table('support_mobile_period_versions')->where('workspace_slug',$slug)->where('source_synced_at',$stamp)->whereIn('period_key',ReportBuilder::PERIODS)->count();if($n!==4)throw new \RuntimeException('Four reports required');
   DB::table('support_mobile_published')->upsert([['workspace_slug'=>$slug,'source_synced_at'=>$stamp,'published_at'=>$now,'report_timezone'=>'Asia/Karachi','payload'=>ReportBuilder::json($p),'summary'=>ReportBuilder::json($summaries)]],['workspace_slug'],['source_synced_at','published_at','report_timezone','payload','summary']);
   DB::table('support_mobile_period_active')->upsert([['workspace_slug'=>$slug,'source_synced_at'=>$stamp,'published_at'=>$now]],['workspace_slug'],['source_synced_at','published_at']);
   // No destructive retention cleanup during initial local validation.
   return ['workspace'=>$slug,'version'=>$version,'periods'=>4,'summary'=>$summaries];
  });
 }
}
