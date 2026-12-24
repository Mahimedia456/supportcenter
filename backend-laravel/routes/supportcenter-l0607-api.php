<?php
use App\SupportCenter\{Auth,MobileReads};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
Route::get('/api/zendesk-mobile-snapshot',fn(Request $r,Auth $a)=>MobileReads::snapshot($r,$a->context($r)['workspace']['slug'],false));
Route::get('/api/zendesk-cache-snapshot',fn(Request $r,Auth $a)=>MobileReads::snapshot($r,$a->context($r)['workspace']['slug'],true));
Route::get('/zendesk/cache/snapshot',fn(Request $r,Auth $a)=>MobileReads::snapshot($r,$a->context($r)['workspace']['slug'],true));
Route::get('/api/zendesk-ticket-conversation',fn(Request $r,Auth $a)=>MobileReads::response(MobileReads::conversation($a->context($r)['workspace']['slug'],MobileReads::ticketId($r->query('ticketId')))))->middleware('throttle:30,1');
foreach(['views'=>'views','tickets'=>'tickets','analytics/tickets'=>'analytics','ticket-metrics'=>'metrics','metric-events'=>'metric-events','satisfaction'=>'satisfaction','forms'=>'forms','fields'=>'fields','groups'=>'groups','agents'=>'agents'] as $path=>$kind)Route::get('/zendesk/'.$path,fn(Request $r,Auth $a)=>MobileReads::legacy($r,$a->context($r)['workspace']['slug'],$kind));
Route::get('/zendesk/views/{id}/tickets',fn(Request $r,Auth $a,string $id)=>MobileReads::legacy($r,$a->context($r)['workspace']['slug'],'view-tickets',$id))->middleware('throttle:20,1');
Route::get('/zendesk/tickets/{id}',fn(Request $r,Auth $a,string $id)=>MobileReads::legacy($r,$a->context($r)['workspace']['slug'],'detail',$id))->middleware('throttle:30,1');
// Operator OAuth, remote cron, and manual bulk-import endpoints remain intentionally disabled locally.
