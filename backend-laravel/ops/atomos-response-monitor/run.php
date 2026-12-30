<?php
declare(strict_types=1);

use App\SupportCenter\{LocalDatabase,ZendeskLocal};
use AtomosResponseMonitor\{Monitor,Rules};
use Illuminate\Support\Facades\{DB,Mail};

if (PHP_SAPI!=='cli') { http_response_code(404); exit(1); }
require __DIR__.'/Rules.php';
require __DIR__.'/Monitor.php';

$root=dirname(__DIR__,2);
require $root.'/vendor/autoload.php';
$app=require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
ini_set('memory_limit','512M');
set_time_limit(0);
umask(0077);
$dir=storage_path('app/private/atomos-response-monitor');
$configPath=$dir.'/config.json';
$verifyPath=$dir.'/verification.json';

function say(string $message): void {echo gmdate('Y-m-d\TH:i:s\Z').' '.$message.PHP_EOL;}
function writePrivate(string $path,array $value): void {
    $tmp=$path.'.'.bin2hex(random_bytes(8)).'.tmp';
    if (file_put_contents($tmp,json_encode($value,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL,LOCK_EX)===false || !chmod($tmp,0600) || !rename($tmp,$path)) throw new RuntimeException('PRIVATE_STATE_WRITE_FAILED');
}
function readPrivate(string $path): array {
    if (!is_file($path)) return [];
    $raw=file_get_contents($path); if ($raw===false) throw new RuntimeException('PRIVATE_STATE_READ_FAILED');
    $v=json_decode($raw,true,512,JSON_THROW_ON_ERROR); if (!is_array($v)) throw new RuntimeException('PRIVATE_STATE_INVALID');return $v;
}
function prompt(string $label): string {echo $label.' ';$v=fgets(STDIN);if($v===false)throw new RuntimeException('INPUT_CANCELLED');return trim($v);}
function ids(string $raw): array {
    if (trim($raw)==='') return [];
    $out=[]; foreach (explode(',',$raw) as $v){$id=Rules::id(trim($v));if($id==='')throw new RuntimeException('INVALID_FIELD_OR_AUTHOR_ID');$out[]=$id;}
    return array_values(array_unique($out));
}
function validConfig(array $c): array {
    if (!filter_var($c['recipient']??'',FILTER_VALIDATE_EMAIL) || Rules::id($c['agent_field_id']??null)==='') throw new RuntimeException('MONITOR_CONFIG_REQUIRED_RUN_CONFIGURE');
    foreach (['rma_field_ids','ignore_author_ids'] as $key) {
        if (!isset($c[$key]) || !is_array($c[$key])) throw new RuntimeException('INVALID_MONITOR_CONFIG');
        $c[$key]=ids(implode(',',$c[$key]));
    }
    return $c;
}
function configHash(array $c): string {unset($c['enabled']);return hash('sha256',json_encode($c,JSON_THROW_ON_ERROR));}
function updateVerification(string $path,array $c,string $key): void {
    $v=readPrivate($path);$h=configHash($c);if(($v['config_hash']??null)!==$h)$v=['config_hash'=>$h];$v[$key]=time();writePrivate($path,$v);
}

$mode=$argv[1]??'--help';
if ($mode==='--help') {
    echo "Commands: --fields, --configure, --init, --dry-run, --scan, --test-email, --enable, --disable, --status, --send, --resolve-delivery ID sent|retry\n";exit(0);
}
if (!in_array($mode,['--fields','--configure','--init','--dry-run','--scan','--test-email','--enable','--disable','--status','--send','--resolve-delivery'],true)) {say('UNKNOWN_COMMAND');exit(1);}
if (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir)) {say('PRIVATE_DIR_CREATE_FAILED');exit(1);}
$lock=fopen($dir.'/monitor.lock','c');
if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) {if(is_resource($lock))fclose($lock);say('MONITOR_BUSY_SKIP');exit(0);}
$stage='preflight';$exit=0;
try {
    // Use the existing hosted/local database safety guard without changing it.
    LocalDatabase::guard();
    $workspace=DB::table('workspaces')->where('slug','atomos')->where('is_active',true)->first();
    if (!$workspace || ($workspace->zendesk_subdomain??null)!=='atomos') throw new RuntimeException('ATOMOS_WORKSPACE_NOT_READY');
    if ($mode==='--fields') {
        $stage='fields';$m=new Monitor(ZendeskLocal::forWorkspace('atomos'),[]);
        foreach($m->fields() as $f) if(($f['active']??true)!==false) echo Rules::id($f['id']??null).' | '.str_replace(["\r","\n"],' ',(string)($f['title']??'')).' | '.(string)($f['type']??'').PHP_EOL;
        say('FIELD_DISCOVERY_COMPLETE');
    } elseif ($mode==='--configure') {
        $stage='configure';
        $c=['recipient'=>prompt('Internal alert inbox (single email address):'),'agent_field_id'=>prompt('Exact Agent Name custom field ID:'),
            'rma_field_ids'=>ids(prompt('RMA classification field IDs, comma separated (blank = exact-name discovery):')),
            'ignore_author_ids'=>ids(prompt('Known bot/system author IDs, comma separated (blank = none):')),'enabled'=>false];
        $c=validConfig($c);$m=new Monitor(ZendeskLocal::forWorkspace('atomos'),$c);$m->reference();
        writePrivate($configPath,$c);writePrivate($verifyPath,[]);say('CONFIGURED_DISABLED_MAIL');
    } elseif ($mode==='--disable') {
        $c=validConfig(readPrivate($configPath));$c['enabled']=false;writePrivate($configPath,$c);say('MONITOR_EMAIL_DISABLED');
    } elseif ($mode==='--init') {
        $stage='init';validConfig(readPrivate($configPath));Monitor::init();say('MONITOR_TABLES_READY');
    } elseif ($mode==='--status') {
        $c=readPrivate($configPath);$ready=Monitor::ready();$v=readPrivate($verifyPath);
        say('STATUS enabled='.(($c['enabled']??false)===true?'yes':'no').' configured='.($c!==[]?'yes':'no').' tables='.($ready?'yes':'no'));
        say('SCAN_VERIFIED_AT '.(isset($v['scan_at'])?gmdate('c',$v['scan_at']):'none').' SMTP_TEST_AT '.(isset($v['smtp_at'])?gmdate('c',$v['smtp_at']):'none'));
        if($ready){say('ACTIVE_CACHED '.DB::table(Monitor::TICKETS)->where('active',true)->count());$p=Monitor::unresolvedDelivery();say('DELIVERY_REVIEW '.($p?$p->id:'none'));$d=DB::table(Monitor::DELIVERIES)->where('state','sent')->orderByDesc('sent_at')->first();say('LAST_ACCEPTED '.($d?gmdate('c',(int)$d->sent_at).' '.$d->id:'none'));}
    } elseif ($mode==='--resolve-delivery') {
        $stage='delivery';if(!Monitor::ready())throw new RuntimeException('MONITOR_TABLES_MISSING_RUN_INIT');
        Monitor::resolve($argv[2]??'',$argv[3]??'');say('DELIVERY_REVIEW_RESOLVED');
    } else {
        $c=validConfig(readPrivate($configPath));
        if ($mode==='--send' && ($c['enabled']??false)!==true) {say('MONITOR_DISABLED_SKIP');}
        elseif ($mode==='--test-email') {
            $stage='smtp-test';Monitor::validateSmtp($c['recipient']);
            $sent=Mail::mailer('smtp')->raw('Atomos response monitor SMTP test. No real ticket data included.',static fn($m)=>$m->to($c['recipient'])->subject('Atomos Support | Monitoring SMTP Test'));
            if($sent===null)throw new RuntimeException('SMTP_TEST_NOT_ACCEPTED');updateVerification($verifyPath,$c,'smtp_at');say('SMTP_TEST_ACCEPTED_CHECK_INBOX');
        } elseif ($mode==='--enable') {
            $stage='enable';if(!Monitor::ready())throw new RuntimeException('MONITOR_TABLES_MISSING_RUN_INIT');Monitor::validateSmtp($c['recipient']);
            $v=readPrivate($verifyPath);if(($v['config_hash']??null)!==configHash($c)||time()-(int)($v['scan_at']??0)>86400||time()-(int)($v['smtp_at']??0)>86400)throw new RuntimeException('FRESH_SCAN_AND_SMTP_TEST_REQUIRED');
            $c['enabled']=true;writePrivate($configPath,$c);say('MONITOR_ENABLED');
        } else {
            $stage='scan';$write=$mode!=='--dry-run';
            if ($write && !Monitor::ready()) throw new RuntimeException('MONITOR_TABLES_MISSING_RUN_INIT');
            if($mode==='--send'){Monitor::validateSmtp($c['recipient']);if($p=Monitor::unresolvedDelivery())throw new RuntimeException('DELIVERY_REVIEW_REQUIRED '.$p->id);}
            $m=new Monitor(ZendeskLocal::forWorkspace('atomos'),$c);$scan=$m->scan($write,$mode==='--send');
            say('SCAN_COMPLETE '.json_encode($scan['stats'],JSON_THROW_ON_ERROR));
            if($mode==='--send'){$stage='send';$m->send($scan);}
            else {updateVerification($verifyPath,$c,'scan_at');
                foreach(array_slice($scan['rows'],0,30) as $r) echo '#'.$r['id'].' | '.str_replace(["\r","\n"],' ',$r['agent'].' | '.$r['group'].' | '.$r['category']).' | '.$r['hours'].'h | '.$r['analysis']['kind'].PHP_EOL;
                say('NO_ALERT_EMAIL_SENT');
            }
        }
    }
} catch(Throwable $e) {
    // Never dump exceptions, connection details, email bodies or Zendesk credentials.
    $message=$e->getMessage();$safe=preg_match('/^[A-Z][A-Z0-9_]+(?: [a-f0-9]{32})?$/D',$message)?$message:'CHECK_HOST_CONFIGURATION_API_OR_DATABASE';
    say('MONITOR_FAILED stage='.$stage.' code='.$safe);$exit=1;
} finally {flock($lock,LOCK_UN);fclose($lock);}
exit($exit);
