<?php
namespace App\SupportCenter;
use Illuminate\Support\Facades\DB;
final class LocalDatabase {
    public static function guard(): void {
        $c=config('database.connections.mysql');
        if(!app()->environment('local','testing')||config('database.default')!=='mysql'||($c['host']??null)!=='127.0.0.1'||($c['database']??null)!=='supportcenter_local'||($c['username']??null)!=='supportcenter_local_app'||!empty($c['url'])||!empty($c['unix_socket'])) throw new \RuntimeException('LOCAL_DATABASE_GUARD_FAIL');
        $actual=DB::selectOne('SELECT DATABASE() AS db');
        if(($actual->db??null)!=='supportcenter_local') throw new \RuntimeException('LOCAL_DATABASE_NAME_MISMATCH');
    }
}
