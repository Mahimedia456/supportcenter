<?php
declare(strict_types=1);

namespace AtomosResponseMonitor;

final class Rules
{
    public const ACTIVE = ['new', 'open', 'pending', 'hold'];
    public const THRESHOLD = 86400;
    public const FIRST = 'First Reply Overdue';
    public const AGENT = 'Agent Reply Overdue';
    public const CUSTOMER = 'Awaiting Customer Response';

    public static function id(mixed $id): string
    {
        return (is_int($id) || is_string($id)) && preg_match('/^[1-9][0-9]{0,19}$/D', (string)$id) ? (string)$id : '';
    }

    public static function timestamp(mixed $value): ?int
    {
        if (!is_string($value) || $value === '') return null;
        try { return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->getTimestamp(); }
        catch (\Exception) { return null; }
    }

    public static function normalize(string $value): string
    {
        return trim((string)preg_replace('/[^a-z0-9]+/i', ' ', strtolower($value)));
    }

    // Do not count private notes, triggers, known system/bot authors, etc. as replies.
    public static function usable(array $c, array $ignoreAuthors): bool
    {
        if (($c['public'] ?? null) !== true) return false;
        $author = self::id($c['author_id'] ?? null);
        if ($author !== '' && in_array($author, $ignoreAuthors, true)) return false;
        $via = $c['via'] ?? $c['metadata']['via'] ?? [];
        $channel = self::normalize((string)($via['channel'] ?? ''));
        $rel = self::normalize((string)($via['source']['rel'] ?? ''));
        $auto = ['rule','system','automation','automated','trigger','bot','answer bot','ai agent','chatbot'];
        return !in_array($channel, $auto, true) && !in_array($rel, $auto, true);
    }

    // Returns only derived metadata, never bodies or attachments. A missing role or malformed
    // public comment makes the ticket ambiguous; do not guess or blame an agent.
    public static function analyze(array $ticket, array $comments, array $roles, array $ignoreAuthors, int $now): array
    {
        $empty = ['kind'=>null,'anchor'=>null,'since'=>null,'last_customer'=>null,'last_agent'=>null,'reason'=>null];
        if (!in_array($ticket['status'] ?? '', self::ACTIVE, true)) return $empty + [];
        $requester = self::id($ticket['requester_id'] ?? null);
        $events = [];
        foreach ($comments as $c) {
            if (!is_array($c)) return array_replace($empty,['reason'=>'malformed_comment']);
            if (!self::usable($c,$ignoreAuthors)) continue;
            $id = self::id($c['id'] ?? null);
            $author = self::id($c['author_id'] ?? null);
            $at = self::timestamp($c['created_at'] ?? null);
            if ($id === '' || $author === '' || $at === null || $at > $now + 60) return array_replace($empty,['reason'=>'invalid_public_comment']);
            $role = $roles[$author] ?? null;
            if ($author === $requester || $role === 'end-user') $side = 'customer';
            elseif (in_array($role,['agent','admin'],true)) $side = 'agent';
            else return array_replace($empty,['reason'=>'unknown_public_author']);
            $events[$id] = ['id'=>$id,'at'=>$at,'side'=>$side];
        }
        $events = array_values($events);
        usort($events,static fn($a,$b)=>($a['at'] <=> $b['at']) ?: (strlen($a['id']) <=> strlen($b['id'])) ?: strcmp($a['id'],$b['id']));
        $anchor = null; $previous = null; $lastCustomer = null; $lastAgent = null;
        foreach ($events as $e) {
            if ($e['side'] === 'customer') {
                // Multiple customer follow-ups cannot restart the agent's SLA clock.
                if ($previous !== 'customer') $anchor = $e;
                $lastCustomer = $e['at'];
            } else {
                // The customer has 24 hours from the latest genuine public agent reply.
                $anchor = $e;
                $lastAgent = $e['at'];
            }
            $previous = $e['side'];
        }
        if ($anchor === null) return array_replace($empty,['reason'=>'no_public_conversation']);
        $kind = $previous === 'agent' ? self::CUSTOMER : ($lastAgent === null ? self::FIRST : self::AGENT);
        return ['kind'=>$kind,'anchor'=>$anchor['id'],'since'=>$anchor['at'],'last_customer'=>$lastCustomer,'last_agent'=>$lastAgent,'reason'=>null];
    }

    public static function fingerprint(array $a): ?string
    {
        return ($a['kind'] ?? null) !== null && self::id($a['anchor'] ?? null) !== ''
            ? hash('sha256',$a['kind'].'|'.$a['anchor']) : null;
    }

    public static function due(array $a, int $now): bool
    {
        return self::fingerprint($a) !== null && is_int($a['since'] ?? null) && $now-$a['since'] >= self::THRESHOLD;
    }

    public static function emailDue(array $a, ?string $sentFingerprint, ?int $sentAt, int $now): bool
    {
        return self::due($a,$now) && ($sentFingerprint !== self::fingerprint($a) || $sentAt === null || $now-$sentAt >= self::THRESHOLD);
    }

    public static function fieldValue(array $ticket, array $field): string
    {
        foreach ($ticket['custom_fields'] ?? [] as $item) {
            if (self::id($item['id'] ?? null) !== self::id($field['id'] ?? null)) continue;
            $raw = $item['value'] ?? null;
            if ($raw === null || $raw === '' || $raw === false) return '';
            $values = is_array($raw) ? $raw : [$raw]; $labels = [];
            foreach ($values as $v) {
                if (!is_scalar($v)) continue;
                $label = (string)$v;
                foreach ($field['custom_field_options'] ?? [] as $option) {
                    if ((string)($option['value'] ?? '') === (string)$v) {
                        $label = (string)($option['name'] ?? $option['raw_name'] ?? $v); break;
                    }
                }
                $labels[] = trim($label);
            }
            return implode(', ',array_filter($labels,static fn($x)=>$x!==''));
        }
        return '';
    }

    public static function category(array $ticket, array $fields, array $rmaIds): string
    {
        $rma = []; $other = [];
        foreach ($fields as $f) {
            $id = self::id($f['id'] ?? null); $title = self::normalize((string)($f['title'] ?? ''));
            $v = self::fieldValue($ticket,$f); if ($v==='') continue;
            $n = self::normalize($v);
            if (in_array($id,$rmaIds,true) && !in_array($n,['no','no rma','none','not applicable','false','n a','0'],true)) $rma[]=$v;
            if (in_array($title,['category','support type','support category','ticket category','case category','issue type','request type'],true)) $other[]=$v;
        }
        // Use structured field data; known explicit RMA tags as fallback, never subject keyword guesses.
        foreach ($other as $v) if (preg_match('/\brma\b/i',$v)) return 'RMA';
        if ($rma !== []) return 'RMA';
        foreach ($ticket['tags'] ?? [] as $tag) if (in_array(self::normalize((string)$tag),['rma','rma request','rma case'],true)) return 'RMA';
        return $other[0] ?? 'Ticket';
    }
}
