// Ported from SupportCenter mobile's rma-analytics/support-dimensions logic.
const norm = v => String(v ?? '').trim().toLowerCase().replace(/[_\-\/:()?]+/g,' ').replace(/\s+/g,' ');
const includes = (text, terms) => terms.some(term=>text.includes(term));
const roles = {
  device:['device model','device name','which device','your device','atomos device','atomos product','product model','product 1','product name','which product','your product','device','product','monitor','recorder','model','hardware'],
  region:['region','customer region','support region','territory','market','country region','geography','geo'],
  rma:['rma type','rma category','return merchandise','return authorization','return type','rma']
};
function label(field, raw, clean=true) {
  if (raw === null || raw === undefined || raw === '') return '';
  if (Array.isArray(raw)) return raw.map(x=>label(field,x,clean)).filter(Boolean).join(', ');
  const text = String(raw);
  const option = (field?.custom_field_options || field?.system_field_options || []).find(o=>String(o.value)===text || String(o.id)===text);
  const value=String(option?.name || option?.raw_name || text).trim();
  return clean ? value.replace(/_/g,' ') : value;
}
function roleFields(fields, role) {
  return fields.filter(f=>f.active!==false).map(field=>{
    const title=norm([field.title,field.raw_title,field.description].filter(Boolean).join(' '));
    let score=0;
    if (role==='device' && title.includes('category')) return {field,score};
    roles[role].forEach((t,i)=>{
      const weight=roles[role].length-i;
      score=Math.max(score,title===t?1000+weight:title.startsWith(t)?700+weight:title.includes(t)?400+weight:0);
    });
    return {field,score};
  }).filter(x=>x.score).sort((a,b)=>b.score-a.score || (a.field.position??9999)-(b.field.position??9999)).map(x=>x.field);
}
function valueFor(ticket, candidates) {
  for (const field of candidates) {
    const value=label(field,(ticket.custom_fields||[]).find(x=>Number(x.id)===Number(field.id))?.value);
    if(value) return value;
  }
  return '';
}
export function categorize(report) {
  const fields=report.fields || [], forms=report.forms || [], agents=report.agents || [];
  const byId=new Map(fields.map(f=>[Number(f.id),f]));
  const formMap=new Map(forms.map(f=>[Number(f.id),f.display_name || f.name || '']));
  const names=new Map([...agents, ...(report.users || [])].map(a=>[Number(a.id),a.name||a.display_name||'']));
  const candidates=Object.fromEntries(Object.keys(roles).map(r=>[r,roleFields(fields,r)]));
  return (report.tickets||[]).flatMap(ticket=>{
    if(!Number.isSafeInteger(Number(ticket.id)) || Number(ticket.id)<=0) return [];
    const rows=(ticket.custom_fields||[]).flatMap(item=>{
      const field=byId.get(Number(item.id));
      if(!field) return [];
      const title=field.title||field.raw_title||field.description||'';
      const value=label(field,item.value,false);
      return value ? [{title: norm(title),value}] : [];
    });
    const form=formMap.get(Number(ticket.ticket_form_id))||'';
    const repairForm=includes(norm(form),['request a repair','request repair','repair request','rma','return merchandise']);
    const rmaValue=valueFor(ticket,candidates.rma);
    const relevant=rows.some(row=>includes(row.title,['rma','return merchandise','return authorization','repair request','repair type','repair status','replacement','date returned','return date','date shipped','shipped date']));
    const rmaTag=(ticket.tags||[]).some(tag=>includes(norm(tag),['rma','repair request','return merchandise']));
    if(!rmaValue&&!relevant&&!repairForm&&!rmaTag) return [];
    const explicit=rows.find(row=>includes(row.title,['rma type','rma category','return type','return category','repair type','repair category']))?.value;
    const category=rmaValue||explicit||(repairForm?form:'')||'Uncategorized RMA';
    const dispositionText=norm([category,...rows.filter(row=>includes(row.title,['rma','repair','replacement','replace','resolution','outcome','disposition','action taken','solution'])).map(row=>row.value)].join(' '));
    const tags=norm((ticket.tags||[]).join(' '));
    const disposition=includes(dispositionText,['replacement','replaced','replace unit','unit replaced','swap','exchanged','exchange unit'])||includes(tags,['replacement','replaced','unit replaced']) ? 'Replacement' : includes(dispositionText,['repair','repaired','repair unit','unit repaired','service repair'])||includes(tags,['repair','repaired']) ? 'Repair' : 'Not classified';
    return [{...ticket,id:Number(ticket.id),category,device:valueFor(ticket,candidates.device)||'Unknown device',region:valueFor(ticket,candidates.region)||'Unspecified',form:form||'Unspecified',disposition,requester:names.get(Number(ticket.requester_id))|| (ticket.requester_id?'Requester #'+ticket.requester_id:'Unspecified'),assignee:names.get(Number(ticket.assignee_id))|| (ticket.assignee_id?'Agent #'+ticket.assignee_id:'Unassigned'),names}];
  }).sort((a,b)=>String(b.created_at||'').localeCompare(String(a.created_at||'')) || b.id-a.id);
}
export function counts(rows,key) {
  const map=new Map();
  for(const row of rows) { const value=row[key]||'Unspecified'; map.set(value,(map.get(value)||0)+1); }
  return [...map.entries()].sort((a,b)=>b[1]-a[1]||a[0].localeCompare(b[0]));
}
export function filterRows(rows, filters) {
  const terms=norm(filters.search).split(' ').filter(Boolean);
  return rows.filter(row=>Object.entries(filters).every(([key,value])=>{
    if(!value||key==='search') return true;
    return row[key]===value;
  })&&terms.every(term=>norm([row.id,row.subject,row.requester,row.assignee,row.device,row.region,row.category,row.form,row.description,row.conversationText].join(' ')).includes(term)));
}
export function commentText(comment) {
  // Plain text only. Never interpret Zendesk-supplied HTML in the browser.
  return String(comment.plain_body || comment.body || '').trim();
}
export function authorName(comment,ticket) {
  return ticket.names.get(Number(comment.author_id)) || (Number(comment.author_id)===Number(ticket.requester_id) ? ticket.requester : comment.author_id ? 'Author #'+comment.author_id : 'Unknown author');
}

export function conversationSearchText(conversation) {
  return (conversation?.comments || []).map(commentText).join(' ');
}
export function conversationMatches(comment,query) {
  const words=norm(query).split(' ').filter(Boolean);
  const text=norm(commentText(comment));
  return words.every(word=>text.includes(word));
}
export function matchingExcerpt(conversation,query) {
  if(!norm(query)) return '';
  const comment=(conversation?.comments||[]).find(c=>conversationMatches(c,query));
  if(!comment) return '';
  const text=commentText(comment).replace(/\s+/g,' ');
  const key=norm(query).split(' ')[0];
  const index=text.toLowerCase().indexOf(key);
  const start=Math.max(0,index-38);
  return (start?'…':'')+text.slice(start,start+145)+(text.length>start+145?'…':'');
}
export function buildKnowledgeDocument({rows,conversations,workspace,days,version,generatedAt=new Date().toISOString()}) {
  if(![30,60,90].includes(days)||!version||!workspace||!rows.length) throw new Error('A verified non-empty period is required');
  const ids=new Set();
  const tickets=rows.map(ticket=>{
    const c=conversations.get(ticket.id);
    if(ids.has(ticket.id)||!c || c.workspace!==workspace || c.snapshotStatus!=='ready' || Number(c.ticketId)!==ticket.id || !Array.isArray(c.comments) || Number(c.commentCount)!==c.comments.length) throw new Error('Knowledge dataset is incomplete. Load all conversations first.');
    ids.add(ticket.id);
    return {ticketId:ticket.id,subject:ticket.subject||'',status:ticket.status||'',priority:ticket.priority||'',region:ticket.region,device:ticket.device,rmaCategory:ticket.category,disposition:ticket.disposition,form:ticket.form,createdAt:ticket.created_at||null,updatedAt:ticket.updated_at||null,requester:ticket.requester,assignee:ticket.assignee,conversationRetrievedAt:c.syncedAt||null,conversationCount:Number(c.commentCount),comments:[...c.comments].sort((a,b)=>String(a.created_at).localeCompare(String(b.created_at))).map(message=>({id:message.id,author:authorName(message,ticket),createdAt:message.created_at||null,visibility:message.public===true?'public':message.public===false?'internal':'unspecified',text:commentText(message),attachments:(Array.isArray(message.attachments)?message.attachments:[]).map(a=>a.file_name||a.name||'Attachment')}))};
  });
  return {schema:'supportcenter-rma-knowledge/v1',workspace,periodDays:days,sourceVersion:version,generatedAt,scope:'Complete server-returned RMA conversations for the selected published period',ticketCount:tickets.length,messageCount:tickets.reduce((total,t)=>total+t.conversationCount,0),tickets};
}
