<?php
use App\SupportCenter\Auth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;

$health=fn()=>response()->json(['ok'=>true,'service'=>'Support Command Center API','environment'=>'local','phase'=>'L02-L03','timestamp'=>now('UTC')->toISOString()]);
foreach(['/','/health','/api/health'] as $path) Route::get($path,$health);
Route::post('/auth/login',fn(Request $r,Auth $a)=>response()->json($a->login($r))->header('Cache-Control','private, no-store'))->middleware('throttle:10,1');
Route::post('/auth/refresh',fn(Request $r,Auth $a)=>response()->json($a->refresh($r))->header('Cache-Control','private, no-store'))->middleware('throttle:30,1');
Route::post('/auth/logout',fn(Request $r,Auth $a)=>response()->json($a->logout($r)));
Route::get('/auth/me',fn(Request $r,Auth $a)=>response()->json($a->context($r))->header('Cache-Control','private, no-store'));

// Implemented P31/P30 read path only. Publisher/import are deliberately not activated in L02-L03.
Route::get('/api/zendesk-mobile-period',fn(Request $r,Auth $a)=>\App\SupportCenter\PeriodReads::get($r,$a));
Route::post('/api/zendesk-cache-sync',fn(Request $r,Auth $a)=>response()->json(['error'=>'Manual Zendesk imports are disabled. Refresh the saved server snapshot instead.'],403));
Route::post('/zendesk/cache/sync',fn()=>response()->json(['error'=>'Manual Zendesk imports are disabled.'],403));
// Explicit not-implemented responses avoid fabricating empty or ready reports.
$pending=function(Request $r,Auth $a){$a->context($r);return response()->json(['error'=>'L04_LATER_PHASE_NOT_IMPLEMENTED'],501)->header('Cache-Control','private, no-store');};
foreach(['/api/zendesk-mobile-snapshot','/api/zendesk-cache-snapshot','/api/zendesk-ticket-conversation','/zendesk/views','/zendesk/views/{id}/tickets','/zendesk/tickets','/zendesk/analytics/tickets','/zendesk/ticket-metrics','/zendesk/metric-events','/zendesk/satisfaction','/zendesk/forms','/zendesk/fields','/zendesk/groups','/zendesk/agents','/zendesk/tickets/{id}','/zendesk/cache/snapshot'] as $path) Route::get($path,$pending);
foreach(['/api/diagnose','/api/auth-diagnose','/api/zendesk-diagnose','/zendesk/oauth/{workspace}/start','/zendesk/oauth/{workspace}/status','/zendesk/oauth/callback'] as $path) Route::get($path,fn()=>response()->json(['error'=>'OPERATOR_ROUTE_DISABLED_LOCAL_FOUNDATION'],503));
Route::match(['get','post'],'/api/zendesk-hourly-sync',fn()=>response()->json(['error'=>'SCHEDULER_DISABLED_LOCAL_FOUNDATION'],503));

require __DIR__.'/supportcenter-l0405-api.php';

require __DIR__.'/supportcenter-l0607-api.php';
