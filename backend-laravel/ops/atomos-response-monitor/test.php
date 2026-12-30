<?php
declare(strict_types=1);

require __DIR__.'/Rules.php';
require __DIR__.'/Monitor.php';
use AtomosResponseMonitor\{Rules,Monitor};

$now=1767225600; $ticket=['id'=>999,'status'=>'open','requester_id'=>10];
$roles=[10=>'end-user',20=>'agent',30=>'admin',40=>'end-user',55=>'agent'];
$assertions=0;
function check(bool $ok,string $name): void {global $assertions;if(!$ok){fwrite(STDERR,"FAIL $name\n");exit(1);}++$assertions;}
function c(int $id,int $author,int $hours,bool $public=true,string $channel='web'): array {global $now;return ['id'=>$id,'author_id'=>$author,'created_at'=>gmdate('c',$now-$hours*3600),'public'=>$public,'via'=>['channel'=>$channel]];}
function analyze(array $comments,array $overrides=[],array $ignored=[]): array {global $ticket,$roles,$now;return Rules::analyze(array_replace($ticket,$overrides),$comments,$roles,$ignored,$now);}

$a=analyze([c(1,10,25)]);check($a['kind']===Rules::FIRST,'first reply');check(Rules::due($a,$now),'25h first reply due');
check(!Rules::due(analyze([c(1,10,23)]),$now),'23h not due');check(Rules::due(analyze([c(1,10,24)]),$now),'exact 24h due');
$a=analyze([c(1,10,40),c(2,10,1)]);check($a['anchor']==='1'&&Rules::due($a,$now),'customer follow-up does not reset first reply deadline');
$a=analyze([c(1,10,80),c(2,20,50),c(3,10,30),c(4,10,2)]);check($a['kind']===Rules::AGENT&&$a['anchor']==='3','first unanswered customer reply');
check($a['last_customer']===$now-7200&&$a['last_agent']===$now-180000,'latest public reply timestamps');
$a=analyze([c(1,10,40),c(2,20,30),c(3,20,25)]);check($a['kind']===Rules::CUSTOMER&&$a['anchor']==='3'&&Rules::due($a,$now),'customer waits from latest agent message');
check(!Rules::due(analyze([c(1,10,100),c(2,20,25),c(3,20,5)]),$now),'new agent reply resets customer follow-up timer');
check(analyze([c(1,10,30),c(2,20,1,false)])['kind']===Rules::FIRST,'internal note ignored');
check(analyze([c(1,10,30),c(2,20,1,true,'rule')])['kind']===Rules::FIRST,'trigger ignored');
check(analyze([c(1,10,30),c(2,55,1)],[],['55'])['kind']===Rules::FIRST,'explicit bot author ignored');
check(analyze([c(2,20,1),c(1,10,30)])['kind']===Rules::CUSTOMER,'out of order comments sorted');
check(analyze([c(1,10,30),c(2,30,1)])['kind']===Rules::CUSTOMER,'admin public reply counts');
check(analyze([c(1,10,40),c(2,20,30),c(3,40,25)])['kind']===Rules::AGENT,'end-user collaborator reply counts');
check(analyze([c(1,10,30)],['status'=>'solved'])['kind']===null,'solved excluded');
check(analyze([c(1,10,30)],['status'=>'closed'])['kind']===null,'closed excluded');
check(Rules::due(analyze([c(1,10,30)],['status'=>'pending']),$now),'pending active');
check(Rules::due(analyze([c(1,10,30)],['status'=>'hold']),$now),'hold active');
check(analyze([c(1,10,30),c(2,999,5)])['reason']==='unknown_public_author','unknown authors do not falsely blame agent');
check(analyze([])['reason']==='no_public_conversation','no public conversation handled');
$a=analyze([c(1,10,30)]);$fp=Rules::fingerprint($a);
check(Rules::emailDue($a,null,null,$now),'new episode alert');
check(!Rules::emailDue($a,$fp,$now-3600,$now),'no duplicate before one day');
check(Rules::emailDue($a,$fp,$now-86400,$now),'daily reminder');
$b=analyze([c(1,10,80),c(2,20,70),c(3,10,30)]);check(Rules::emailDue($b,$fp,$now-60,$now),'new episode independent of prior reminder');
$field=['id'=>123,'title'=>'Agent Name','type'=>'tagger','custom_field_options'=>[['value'=>'agent_tag','name'=>'Example Agent']]];
$rma=['id'=>456,'title'=>'RMA Type','custom_field_options'=>[['value'=>'repair_status','name'=>'Repair']]];
$t=['custom_fields'=>[['id'=>123,'value'=>'agent_tag'],['id'=>456,'value'=>'repair_status']],'assignee_id'=>777];
check(Rules::fieldValue($t,$field)==='Example Agent','custom agent option mapped');
check(Rules::fieldValue(['assignee_id'=>777],$field)==='','no fallback to assigned user');
check(Rules::category($t,[$field,$rma],['456'])==='RMA','structured RMA classification');
check(Rules::category(['custom_fields'=>[['id'=>456,'value'=>'no_rma']]],[$field,$rma],['456'])==='Ticket','no-rma option excluded');
check(Rules::category(['tags'=>['rma']],[$field],[])==='RMA','exact rma tag fallback');
check(Rules::category(['subject'=>'RMA question'],[$field],[])==='Ticket','subject does not imply RMA');
$row=['id'=>'12345','agent'=>'<script>','group'=>'Test Group','category'=>'RMA','ticket_status'=>'open','analysis'=>$a,'hours'=>30,'reminder'=>false];
$html=Monitor::html([$row],['active'=>2,'overdue'=>1,'ambiguous'=>0],'fake-test-reference');
check(str_contains($html,'https://atomos.zendesk.com/agent/tickets/12345'),'direct Zendesk link');
check(str_contains($html,'&lt;script&gt;')&&!str_contains($html,'<script>'),'HTML injection escaped');
check(str_contains($html,'Example')===false&&str_contains($html,'Test Group'),'group displayed');
check(str_contains($html,'First Reply Overdue')&&str_contains($html,'PKT'),'alert and local time displayed');
echo "RULES_AND_DIGEST_TEST_PASS assertions=$assertions\n";
