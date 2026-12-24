<?php
use App\SupportCenter\{Auth,ZendeskLocal};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
Route::get('/zendesk/health',function(Request $r,Auth $a){
 $slug=$a->context($r)['workspace']['slug'];
 try{$u=ZendeskLocal::forWorkspace($slug)->identity();return response()->json(['ok'=>true,'workspace'=>$slug,'account'=>$u['email']??null,'role'=>$u['role'],'authMode'=>'api_token'])->header('Cache-Control','private, no-store');}
 catch(\Throwable){return response()->json(['ok'=>false,'workspace'=>$slug,'error'=>'Zendesk not configured or unavailable'],503)->header('Cache-Control','private, no-store');}
})->middleware('throttle:15,1');
