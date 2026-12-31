<?php
declare(strict_types=1);

namespace AtomosResponseMonitor;

use App\SupportCenter\ZendeskLocal;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Mail,Schema};

final class Monitor
{
    public const TICKETS = 'sc_atomos_response_monitor_tickets';
    public const DELIVERIES = 'sc_atomos_response_monitor_deliveries';
    public const ZENDESK = 'https://atomos.zendesk.com';
    private array $roles = [];
    private array $fields = [];
    private array $groups = [];
    private array $rmaIds = [];
    private array $agentField = [];

    public function __construct(private ZendeskLocal $z, private array $config)
    {
        if ($z->url('/api/v2/users/me.json') !== self::ZENDESK.'/api/v2/users/me.json') throw new \RuntimeException('WRONG_ZENDESK_WORKSPACE');
    }

    public static function init(): void
    {
        if (!Schema::hasTable(self::TICKETS)) Schema::create(self::TICKETS,static function(Blueprint $t){
            $t->unsignedBigInteger('ticket_id')->primary();
            $t->string('source_revision',64);
            $t->json('analysis');
            $t->unsignedBigInteger('checked_at');
            $t->string('seen_run',36)->index();
            $t->boolean('active')->default(true);
            $t->string('sent_fingerprint',64)->nullable();
            $t->unsignedBigInteger('sent_at')->nullable();
        });
        if (!Schema::hasTable(self::DELIVERIES)) Schema::create(self::DELIVERIES,static function(Blueprint $t){
            $t->string('id',36)->primary();
            $t->string('state',20)->index();
            $t->json('items');
            $t->unsignedBigInteger('created_at');
            $t->unsignedBigInteger('sent_at')->nullable();
        });
    }

    public static function ready(): bool
    {
        return Schema::hasTable(self::TICKETS) && Schema::hasTable(self::DELIVERIES);
    }

    public function fields(): array
    {
        return iterator_to_array($this->z->pages('/api/v2/ticket_fields.json?per_page=100','ticket_fields',100),false);
    }

    public function reference(): void
    {
        $this->fields = $this->fields();
        $configured = Rules::id($this->config['agent_field_id'] ?? null);
        $matches = array_values(array_filter($this->fields,static fn($f)=>($f['active']??true)!==false && Rules::id($f['id']??null)===$configured));
        if ($configured==='' || count($matches)!==1) throw new \RuntimeException('AGENT_CUSTOM_FIELD_NOT_FOUND_RUN_FIELDS');
        $this->agentField = $matches[0];
        if (!in_array($this->agentField['type']??'',['tagger','multiselect','text','regexp'],true)) throw new \RuntimeException('AGENT_CUSTOM_FIELD_TYPE_UNSUPPORTED');
        $this->rmaIds = array_values(array_map(static fn($id)=>Rules::id($id),$this->config['rma_field_ids']??[]));
        if ($this->rmaIds===[]) {
            foreach ($this->fields as $f) if (($f['active']??true)!==false && in_array(Rules::normalize((string)($f['title']??'')),['rma','rma type','rma category','return type','return authorization','return merchandise'],true)) $this->rmaIds[]=Rules::id($f['id']??null);
        }
        foreach ($this->rmaIds as $id) if ($id==='' || !array_filter($this->fields,static fn($f)=>Rules::id($f['id']??null)===$id)) throw new \RuntimeException('RMA_CUSTOM_FIELD_NOT_FOUND');
        foreach ($this->z->pages('/api/v2/groups.json?page%5Bsize%5D=100','groups',100) as $g) {
            $id=Rules::id($g['id']??null); if ($id!=='') $this->groups[$id]=(string)($g['name']??'');
        }
    }

    private function rolesFor(array $comments, array $ticket): void
    {
        $ids=[]; $requester=Rules::id($ticket['requester_id']??null);
        foreach ($comments as $c) {
            if (!Rules::usable($c,$this->config['ignore_author_ids'])) continue;
            $id=Rules::id($c['author_id']??null);
            if ($id!=='' && $id!==$requester && !array_key_exists($id,$this->roles)) $ids[$id]=$id;
        }
        foreach (array_chunk(array_values($ids),100) as $chunk) {
            $res=$this->z->get('/api/v2/users/show_many.json?include_deleted=true&ids='.rawurlencode(implode(',',$chunk)));
            if (!isset($res['users']) || !is_array($res['users'])) throw new \RuntimeException('AUTHOR_LOOKUP_INCOMPLETE');
            foreach ($chunk as $id) $this->roles[$id]=null;
            foreach ($res['users'] as $u) {
                $id=Rules::id($u['id']??null); if ($id!=='' && in_array($id,$chunk,true)) $this->roles[$id]=$u['role']??null;
            }
        }
    }

    private function analyzeTicket(array $ticket, int $now): array
    {
        $id=Rules::id($ticket['id']??null);
        if ($id==='') throw new \RuntimeException('INVALID_TICKET_ID');
        if (!in_array($ticket['status']??'',Rules::ACTIVE,true)) return Rules::analyze($ticket,[],[],[],$now);
        $comments=iterator_to_array($this->z->pages('/api/v2/tickets/'.$id.'/comments.json?page%5Bsize%5D=100','comments',100),false);
        $this->rolesFor($comments,$ticket);
        return Rules::analyze($ticket,$comments,$this->roles,$this->config['ignore_author_ids'],$now);
    }

    private function label(array $ticket, array $a, ?object $old, int $now): array
    {
        $group=Rules::id($ticket['group_id']??null);
        $agent=Rules::fieldValue($ticket,$this->agentField);
        return ['id'=>Rules::id($ticket['id']??null),'agent'=>$agent!==''?$agent:'Unassigned',
            'group'=>$group!==''?($this->groups[$group]??('Group #'.$group)):'No group',
            'category'=>Rules::category($ticket,$this->fields,$this->rmaIds),'ticket_status'=>(string)($ticket['status']??''),
            'analysis'=>$a,'fingerprint'=>Rules::fingerprint($a),'hours'=>intdiv(max(0,$now-(int)$a['since']),3600),
            'reminder'=>$old && $old->sent_fingerprint===Rules::fingerprint($a) && $old->sent_at!==null];
    }

    private static function cache(string $id, string $stamp, array $a, int $now, string $run, bool $active): void
    {
        DB::table(self::TICKETS)->upsert([['ticket_id'=>$id,'source_revision'=>$stamp,'analysis'=>json_encode($a,JSON_THROW_ON_ERROR),
            'checked_at'=>$now,'seen_run'=>$run,'active'=>$active]],['ticket_id'],['source_revision','analysis','checked_at','seen_run','active']);
    }

    public function scan(bool $write, bool $verifyDue): array
    {
        $this->reference();
        $run=bin2hex(random_bytes(16)); $start=time(); $ready=self::ready();
        if ($write && !$ready) throw new \RuntimeException('MONITOR_TABLES_MISSING_RUN_INIT');
        $cutoff=$start-90*86400; $since=gmdate('Y-m-d\TH:i:s\Z',$cutoff);
        $stats=['lookback_days'=>90,'created_since'=>$since,'active'=>0,'overdue'=>0,'ambiguous'=>0,'new_or_reminder'=>0,'cache_hits'=>0,'rma_overdue'=>0];
        $rows=[];$seen=[];
        $query='/api/v2/search/export?filter%5Btype%5D=ticket&query='.rawurlencode('status<solved created>='.$since).'&page%5Bsize%5D=100';
        foreach ($this->z->pages($query,'results',1000) as $ticket) {
            if (time()-$start>1500) throw new \RuntimeException('SCAN_TIME_BUDGET_EXCEEDED_CACHE_RETAINED');
            $id=Rules::id($ticket['id']??null);
            if ($id==='' || ($ticket['result_type']??'ticket')!=='ticket') throw new \RuntimeException('INVALID_SEARCH_RESULT');
            if (isset($seen[$id])) continue; $seen[$id]=true;
            if (count($seen)>100000) throw new \RuntimeException('TICKET_SAFETY_LIMIT');
            if (!in_array($ticket['status']??'',Rules::ACTIVE,true)) continue;
            $created=Rules::timestamp($ticket['created_at']??null);
            if ($created===null) throw new \RuntimeException('SOURCE_CREATED_TIME_MISSING');
            if ($created<$cutoff) continue;
            $stamp=(string)($ticket['updated_at']??'');
            if (Rules::timestamp($stamp)===null) throw new \RuntimeException('SOURCE_UPDATE_TIME_MISSING');
            $revision=hash('sha256',$stamp.'|rules-v1|'.json_encode($this->config['ignore_author_ids'],JSON_THROW_ON_ERROR));
            $old=$ready?DB::table(self::TICKETS)->where('ticket_id',$id)->first():null;
            $now=time(); $checkedAt=$now;
            if ($old && $old->source_revision===$revision && $now-(int)$old->checked_at<86400) {
                $a=json_decode($old->analysis,true,512,JSON_THROW_ON_ERROR);$checkedAt=(int)$old->checked_at;$stats['cache_hits']++;
            } else $a=$this->analyzeTicket($ticket,$now);
            $due=Rules::emailDue($a,$old->sent_fingerprint??null,isset($old->sent_at)?(int)$old->sent_at:null,$now);
            if ($due && $verifyDue) {
                // Search can be briefly stale. Re-read the ticket directly and the complete
                // public conversation before claiming an overdue episode, even on cache hit.
                $live=$this->z->get('/api/v2/tickets/'.$id.'.json')['ticket']??null;
                if (!is_array($live)||Rules::id($live['id']??null)!==$id) throw new \RuntimeException('LIVE_TICKET_VERIFICATION_FAILED');
                $ticket=$live;$stamp=(string)($ticket['updated_at']??'');
                if (Rules::timestamp($stamp)===null) throw new \RuntimeException('LIVE_UPDATE_TIME_MISSING');
                $revision=hash('sha256',$stamp.'|rules-v1|'.json_encode($this->config['ignore_author_ids'],JSON_THROW_ON_ERROR));
                $now=time();$checkedAt=$now;$a=$this->analyzeTicket($ticket,$now);
                $due=Rules::emailDue($a,$old->sent_fingerprint??null,isset($old->sent_at)?(int)$old->sent_at:null,$now);
            }
            $active=in_array($ticket['status']??'',Rules::ACTIVE,true);
            if ($write) self::cache($id,$revision,$a,$checkedAt,$run,$active);
            if (!$active) continue;
            $stats['active']++;
            if (($a['reason']??null)!==null) $stats['ambiguous']++;
            if (Rules::due($a,$now)) {
                $stats['overdue']++;
                $row=$this->label($ticket,$a,$old,$now);
                if ($row['category']==='RMA') $stats['rma_overdue']++;
                if ($due) $rows[]=$row;
            }
        }
        // Only reconcile the absent tickets after a completely paginated successful scan.
        if ($write) DB::table(self::TICKETS)->where('active',true)->where('seen_run','<>',$run)->update(['active'=>false]);
        $stats['new_or_reminder']=count($rows);
        usort($rows,static fn($a,$b)=>($b['hours']<=>$a['hours'])?:strcmp($a['id'],$b['id']));
        return ['stats'=>$stats,'rows'=>$rows];
    }

    public static function validateSmtp(string $recipient): void
    {
        $smtp=config('mail.mailers.smtp'); $from=(string)config('mail.from.address');
        if (!filter_var($recipient,FILTER_VALIDATE_EMAIL) || !filter_var($from,FILTER_VALIDATE_EMAIL) || str_ends_with(strtolower($from),'@example.com')) throw new \RuntimeException('EMAIL_RECIPIENT_OR_FROM_NOT_CONFIGURED');
        if (config('mail.default')!=='smtp' || !is_array($smtp) || ($smtp['transport']??null)!=='smtp' || empty($smtp['host']) || in_array($smtp['host'],['127.0.0.1','localhost'],true) || empty($smtp['username']) || empty($smtp['password'])) throw new \RuntimeException('SMTP_REQUIRED_CONFIGURE_LARAVEL_MAIL');
    }

    private static function esc(mixed $v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}

    private static function stamp(?int $v): string
    {
        return $v===null?'Not available':(new \DateTimeImmutable('@'.$v))->setTimezone(new \DateTimeZone('Asia/Karachi'))->format('d M Y H:i').' PKT';
    }

    public static function html(array $rows, array $stats, string $delivery): string
    {
        $html='<html><body><h2>Atomos Support | 24-Hour Ticket Monitoring</h2><p>New overdue episodes and 24-hour reminders. Times: Pakistan (PKT). No customer text included.</p><p>Active tickets checked: '.(int)$stats['active'].'; overdue: '.(int)$stats['overdue'].'; due in this email: '.count($rows).'; ambiguous/no public conversation: '.(int)$stats['ambiguous'].'</p>';
        $summary=[]; $groups=[];
        foreach ($rows as $r) { $summary[$r['agent']]=($summary[$r['agent']]??0)+1;$groups[$r['group']]=($groups[$r['group']]??0)+1; }
        foreach (['Agent'=>$summary,'Assigned group'=>$groups] as $label=>$counts) {
            arsort($counts);$html.='<h3>'.self::esc($label).' summary</h3><ul>';
            foreach ($counts as $k=>$n) $html.='<li>'.self::esc($k).': '.(int)$n.'</li>';
            $html.='</ul>';
        }
        $html.='<table cellpadding="7" cellspacing="0" border="1" style="border-collapse:collapse;font:13px Arial,sans-serif"><thead><tr style="background:#eee"><th>Ticket ID</th><th>Agent (custom field)</th><th>Assigned group</th><th>Category</th><th>Ticket status</th><th>Last customer reply</th><th>Last agent reply</th><th>Waiting since</th><th>Hours</th><th>Alert status</th><th>Notice</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $a=$r['analysis'];$id=self::esc($r['id']);
            $color=$a['kind']===Rules::CUSTOMER?'#825500':'#aa1717';
            $html.='<tr><td><a href="'.self::ZENDESK.'/agent/tickets/'.$id.'">#'.$id.'</a></td>';
            foreach ([$r['agent'],$r['group'],$r['category'],$r['ticket_status'],self::stamp($a['last_customer']),self::stamp($a['last_agent']),self::stamp($a['since']),(string)$r['hours']] as $v) $html.='<td>'.self::esc($v).'</td>';
            $html.='<td style="color:'.$color.'">'.self::esc($a['kind']).'</td><td>'.($r['reminder']?'Reminder':'New').'</td></tr>';
        }
        return $html.'</tbody></table><p>Delivery reference: '.self::esc($delivery).'</p></body></html>';
    }

    public static function unresolvedDelivery(): ?object
    {
        return DB::table(self::DELIVERIES)->whereIn('state',['sending','uncertain'])->orderBy('created_at')->first();
    }

    public static function markSent(string $id, int $now): void
    {
        DB::transaction(static function()use($id,$now){
            $row=DB::table(self::DELIVERIES)->where('id',$id)->lockForUpdate()->first();
            if (!$row || !in_array($row->state,['sending','uncertain'],true)) throw new \RuntimeException('DELIVERY_NOT_PENDING');
            foreach (json_decode($row->items,true,512,JSON_THROW_ON_ERROR) as $item) {
                DB::table(self::TICKETS)->where('ticket_id',$item['id'])->update(['sent_fingerprint'=>$item['fingerprint'],'sent_at'=>$now]);
            }
            DB::table(self::DELIVERIES)->where('id',$id)->update(['state'=>'sent','sent_at'=>$now]);
        });
    }

    public function send(array $scan): void
    {
        $recipient=$this->config['recipient']; self::validateSmtp($recipient);
        if ($pending=self::unresolvedDelivery()) throw new \RuntimeException('DELIVERY_REVIEW_REQUIRED '.$pending->id);
        if ($scan['rows']===[]) {echo "NO_NEW_OR_DUE_REMINDERS\n"; return;}
        $id=bin2hex(random_bytes(16));$html=self::html($scan['rows'],$scan['stats'],$id);
        // Reserve before sending. On ambiguous transport failure/crash, require operator
        // confirmation instead of risking duplicate external mail on the next cron run.
        DB::table(self::DELIVERIES)->insert(['id'=>$id,'state'=>'sending','items'=>json_encode(array_map(static fn($r)=>['id'=>$r['id'],'fingerprint'=>$r['fingerprint']],$scan['rows']),JSON_THROW_ON_ERROR),'created_at'=>time()]);
        try {
            $sent=Mail::mailer('smtp')->html($html,static fn($m)=>$m->to($recipient)->subject('Atomos Support | 24-Hour Ticket Monitoring | '.count($scan['rows']).' tickets'));
            if ($sent===null) throw new \RuntimeException('MAIL_NOT_ACCEPTED');
            self::markSent($id,time());
        } catch (\Throwable) {
            DB::table(self::DELIVERIES)->where('id',$id)->where('state','sending')->update(['state'=>'uncertain']);
            throw new \RuntimeException('MAIL_DELIVERY_REVIEW_REQUIRED '.$id);
        }
        echo 'DIGEST_ACCEPTED_BY_SMTP '.$id.' tickets='.count($scan['rows'])."\n";
    }

    public static function resolve(string $id, string $action): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$id)) throw new \RuntimeException('INVALID_DELIVERY_ID');
        if ($action==='sent') self::markSent($id,time());
        elseif ($action==='retry') {
            $n=DB::table(self::DELIVERIES)->where('id',$id)->whereIn('state',['sending','uncertain'])->update(['state'=>'retry_authorized']);
            if ($n!==1) throw new \RuntimeException('DELIVERY_NOT_PENDING');
        } else throw new \RuntimeException('INVALID_DELIVERY_ACTION');
    }
}
