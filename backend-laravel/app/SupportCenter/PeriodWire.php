<?php
namespace App\SupportCenter;

/** Stored MySQL JSON documents are already valid JSON. Do not expand report trees in PHP. */
final class PeriodWire {
 public static function encode(string $workspace,string $period,string $version,string $summary,string $report,bool $gzip):string {
  $prefix=json_encode(['workspace'=>$workspace,'period'=>$period,'version'=>$version,'snapshotStatus'=>'ready'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
  $raw=substr($prefix,0,-1).',"summary":'.$summary.',"report":'.$report.'}';
  if(!$gzip)return $raw;
  $compressed=gzencode($raw,4);
  if($compressed===false)throw new \RuntimeException('PERIOD_GZIP_FAILED');
  return $compressed;
 }
}
