import React,{useState,useEffect,useMemo,useRef} from 'react';
import {createRoot} from 'react-dom/client';
import {createClient} from './api.js';
import {categorize,counts,filterRows,commentText,authorName,conversationSearchText,conversationMatches,matchingExcerpt,buildKnowledgeDocument} from './rma.js';
import './styles.css';

const blankFilters={search:'',status:'',region:'',device:'',category:'',disposition:'',form:''};
const PAGE=30;
const statusName=s=>s?s.replaceAll('_',' ').replace(/^./,c=>c.toUpperCase()):'Unspecified';
const formatDate=(value,full=false)=>{const d=new Date(value);return value&&!Number.isNaN(d.getTime())?new Intl.DateTimeFormat('en-GB',{dateStyle:'medium',...(full?{timeStyle:'short'}:{})}).format(d):'Unavailable'};
const escError=e=>e?.name==='AbortError'?'Request cancelled':e?.message||'Unable to complete request';

function Icon({name,size=20}) {
 const paths={shield:<><path d="M12 22s7-3 7-10V5l-7-3-7 3v7c0 7 7 10 7 10Z"/><path d="m9 12 2 2 4-4"/></>,refresh:<><path d="M20 11a8 8 0 1 0-2.3 6L20 14"/><path d="M20 6v5h-5"/></>,search:<><circle cx="11" cy="11" r="7"/><path d="m16 16 4 4"/></>,pdf:<><path d="M14 2H6v20h12V6zM14 2v4h4M9 12h6M9 16h6"/></>,logout:<><path d="M9 4H4v16h5M13 8l4 4-4 4m4-4H8"/></>,close:<path d="m6 6 12 12M18 6 6 18"/>,chevron:<path d="m9 18 6-6-6-6"/>,box:<><path d="m12 2 9 5v10l-9 5-9-5V7zM3 7l9 5 9-5M12 12v10"/></>,globe:<><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a15 15 0 0 1 0 18M12 3a15 15 0 0 0 0 18"/></>};
 return <svg width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.75" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">{paths[name]}</svg>;
}
function Login({client,onLogin}) {
 const [email,setEmail]=useState(''),[password,setPassword]=useState(''),[busy,setBusy]=useState(false),[error,setError]=useState('');
 async function handle(event){event.preventDefault();setBusy(true);setError('');try{const s=await client.login(email,password);setPassword('');onLogin(s);}catch(e){setError(escError(e));}finally{setBusy(false);}}
 return <main className="login-shell"><section className="login-art"><div className="brand-mark"><Icon name="shield" size={34}/></div><div><div className="eyebrow">MAHIMEDIA SOLUTIONS</div><h1>Support Center</h1><p>Private RMA workspace for ticket and conversation review.</p><div className="login-features"><span><Icon name="globe"/> Regional overview</span><span><Icon name="box"/> Device categorization</span><span><Icon name="pdf"/> Conversation reports</span></div></div><div className="secure-label"><Icon name="shield" size={17}/> Authorized workspace access only</div></section><section className="login-panel"><div className="login-form"><h2>Sign in</h2><p>Use your existing Support Center account.</p><form onSubmit={handle}><label>Email address<input type="email" autoComplete="username" value={email} onChange={e=>setEmail(e.target.value)} required placeholder="name@company.com"/></label><label>Password<input type="password" autoComplete="current-password" value={password} onChange={e=>setPassword(e.target.value)} required placeholder="Your password"/></label>{error&&<div className="error" role="alert">{error}</div>}<button className="primary wide" disabled={busy}>{busy?'Signing in…':'Sign in'}</button></form></div></section></main>
}
function Breakdown({title,icon,rows,field,value,onChange}) {
 const entries=counts(rows,field), max=entries[0]?.[1]||1;
 return <section className="panel breakdown"><div className="section-title"><div className="icon-box"><Icon name={icon}/></div><h3>{title}</h3>{value&&<button className="link" onClick={()=>onChange('')}>Clear</button>}</div>{entries.length ? <div className="bar-list">{entries.map(([name,count])=><button key={name} className={'bar-row '+(value===name?'active':'')} onClick={()=>onChange(value===name?'':name)} title={name}><div className="bar-text"><span>{name}</span><strong>{count}</strong></div><div className="bar-track"><div style={{width:(count/max*100)+'%'}}/></div></button>)}</div>:<p className="muted">No RMA cases in this period.</p>}</section>
}
function CommentList({ticket,conversation}) {
 return <div className="conversation-list">{[...conversation.comments].sort((a,b)=>String(a.created_at).localeCompare(String(b.created_at))).map((comment,i)=><article className={'comment '+(comment.public===false?'internal':'')} key={comment.id||i}><div className="comment-head"><strong>{authorName(comment,ticket)}</strong><span className="visibility">{comment.public===false?'Internal note':comment.public===true?'Public reply':'Visibility unspecified'}</span><time>{formatDate(comment.created_at,true)}</time></div><p>{commentText(comment)||'No text body available.'}</p>{Array.isArray(comment.attachments)&&comment.attachments.length>0&&<div className="attachments">Attachments: {comment.attachments.map(a=>a.file_name||a.name||'Attachment').join(', ')}</div>}</article>)}</div>
}
function TicketDetails({ticket,conversation,error,loading,onClose,onRetry,onExport}) {
 const [query,setQuery]=useState('');
 const shown=conversation ? {...conversation,comments:conversation.comments.filter(comment=>conversationMatches(comment,query))} : null;
 useEffect(()=>{const handler=e=>{if(e.key==='Escape')onClose()};window.addEventListener('keydown',handler);return()=>window.removeEventListener('keydown',handler)},[onClose]);
 return <div className="drawer-backdrop" onMouseDown={e=>{if(e.target===e.currentTarget)onClose()}}><aside className="drawer" role="dialog" aria-modal="true" aria-label={'Ticket '+ticket.id}><div className="drawer-top"><div><div className="eyebrow">RMA CASE #{ticket.id}</div><h2>{ticket.subject||'Untitled ticket'}</h2></div><button className="icon-btn" onClick={onClose} aria-label="Close ticket"><Icon name="close"/></button></div><div className="ticket-facts">{[['Region',ticket.region],['Device',ticket.device],['RMA type',ticket.category],['Status',statusName(ticket.status)],['Requester',ticket.requester],['Assigned to',ticket.assignee],['Created',formatDate(ticket.created_at,true)],['Updated',formatDate(ticket.updated_at,true)]].map(([key,val])=><div key={key}><span>{key}</span><strong>{val}</strong></div>)}</div><div className="section-title conversation-title"><h3>Conversation</h3>{conversation&&<span className="muted">{conversation.commentCount} messages</span>}<button className="outline" onClick={onExport} disabled={!conversation||loading}><Icon name="pdf" size={17}/> Export PDF</button></div>{conversation&&<div className="conversation-search"><label><span>Find a message</span><div className="search-input"><Icon name="search" size={17}/><input value={query} onChange={e=>setQuery(e.target.value)} placeholder="Search conversation text…"/></div></label><span className="muted">{shown.comments.length} of {conversation.commentCount} messages</span></div>}{loading?<div className="placeholder">Loading complete conversation…</div>:error?<div className="error">{error}<button onClick={onRetry} className="link">Retry</button></div>:shown?.comments.length?<CommentList ticket={ticket} conversation={shown}/>:<div className="placeholder">{query?'No matching messages.':'No conversation messages returned.'}</div>}</aside></div>
}
function Printable({job}) {
 if(!job)return null;
 return <article className="print-report"><header><h1>{job.workspace} | RMA Conversation Report</h1><p>{job.days} days • {job.items.length} RMA case(s) • Published period: {formatDate(job.version,true)}</p><p>Generated: {formatDate(new Date(),true)} • Private support information</p></header>{job.items.map(({ticket,conversation})=><section className="print-ticket" key={ticket.id}><h2>#{ticket.id} | {ticket.subject||'Untitled ticket'}</h2><div className="print-facts">Region: {ticket.region} | Device: {ticket.device} | Status: {statusName(ticket.status)}<br/>RMA type: {ticket.category} | Requester: {ticket.requester} | Agent: {ticket.assignee}<br/>Created: {formatDate(ticket.created_at,true)} | Updated: {formatDate(ticket.updated_at,true)}<br/>Conversation: {conversation.commentCount} messages | Retrieved: {formatDate(conversation.syncedAt,true)}</div>{conversation.comments.length?<CommentList ticket={ticket} conversation={conversation}/>:<p>No usable conversation messages returned.</p>}</section>)}</article>
}
function Dashboard({session,client,onLogout}) {
 const [days,setDays]=useState(30),[report,setReport]=useState(null),[version,setVersion]=useState(''),[loading,setLoading]=useState(true),[error,setError]=useState(''),[tick,setTick]=useState(0),[filters,setFilters]=useState(blankFilters),[page,setPage]=useState(0),[selected,setSelected]=useState(new Set()),[active,setActive]=useState(null),[conversation,setConversation]=useState(null),[conversationError,setConversationError]=useState(''),[conversationLoading,setConversationLoading]=useState(false),[conversationTick,setConversationTick]=useState(0),[exporting,setExporting]=useState(null),[exportError,setExportError]=useState(''),[printJob,setPrintJob]=useState(null),[indexVersion,setIndexVersion]=useState(0),[indexing,setIndexing]=useState(null);
 const exportAbort=useRef(null),conversationCache=useRef(new Map()),searchIndex=useRef(new Map());
 function storeConversation(id,c){conversationCache.current.set(id,c);searchIndex.current.set(id,conversationSearchText(c));setIndexVersion(v=>v+1)}
 useEffect(()=>{const stop=new AbortController();setLoading(true);setError('');setReport(null);setVersion('');setSelected(new Set());setPage(0);setActive(null);conversationCache.current.clear();searchIndex.current.clear();setIndexVersion(0);client.period(days,stop.signal).then(({report,version})=>{if(!stop.signal.aborted){setReport(report);setVersion(version)}}).catch(e=>{if(!stop.signal.aborted)setError(escError(e))}).finally(()=>{if(!stop.signal.aborted)setLoading(false)});return()=>stop.abort()},[client,days,tick]);
 useEffect(()=>{if(!active)return;const stop=new AbortController();setConversationError('');setConversation(null);setConversationLoading(true);const cached=conversationCache.current.get(active.id);const operation=cached?Promise.resolve(cached):client.conversation(active.id,stop.signal);operation.then(c=>{if(!stop.signal.aborted){storeConversation(active.id,c);setConversation(c)}}).catch(e=>{if(!stop.signal.aborted)setConversationError(escError(e))}).finally(()=>{if(!stop.signal.aborted)setConversationLoading(false)});return()=>stop.abort()},[active,client,conversationTick]);
 useEffect(()=>{if(!printJob)return;const title=document.title;document.title='SupportCenter-RMA-'+printJob.days+'d-'+new Date().toISOString().slice(0,10);const t=setTimeout(()=>window.print(),180);const end=()=>{document.title=title;setPrintJob(null)};window.addEventListener('afterprint',end);return()=>{clearTimeout(t);window.removeEventListener('afterprint',end);document.title=title}},[printJob]);
 useEffect(()=>()=>exportAbort.current?.abort(),[]);
 const rows=useMemo(()=>report?categorize(report):[],[report]);
 const searchableRows=useMemo(()=>rows.map(row=>({...row,conversationText:searchIndex.current.get(row.id)||''})),[rows,indexVersion]);
 const filtered=useMemo(()=>filterRows(searchableRows,filters),[searchableRows,filters]);
 const totalPages=Math.max(1,Math.ceil(filtered.length/PAGE)),visible=filtered.slice(page*PAGE,page*PAGE+PAGE);
 const change=(key,value)=>{setFilters(x=>({...x,[key]:value}));setPage(0);};
 const clear=()=>{setFilters(blankFilters);setPage(0);};
 const toggle=id=>setSelected(old=>{const next=new Set(old);next.has(id)?next.delete(id):next.add(id);return next});
 const selectedRows=filtered.filter(row=>selected.has(row.id));
 const visibleSelected=visible.length>0&&visible.every(row=>selected.has(row.id));
 const toggleVisible=()=>setSelected(old=>{const next=new Set(old);visible.forEach(row=>visibleSelected?next.delete(row.id):next.add(row.id));return next});
 const sessionName=session.workspace.supportLabel||session.workspace.name||session.workspace.slug;
 async function exportRows(targets) {
  if(!targets.length || exporting || indexing)return;setExportError('');const stop=new AbortController();exportAbort.current=stop;setExporting({done:0,total:targets.length});
  const items=[];
  try{
   for(const ticket of targets){
    if(stop.signal.aborted)throw new DOMException('Cancelled','AbortError');
    const c=conversationCache.current.get(ticket.id)||await client.conversation(ticket.id,stop.signal);
    if(stop.signal.aborted)throw new DOMException('Cancelled','AbortError');
    storeConversation(ticket.id,c);items.push({ticket,conversation:c});setExporting({done:items.length,total:targets.length});
   }
   setPrintJob({items,days,version,workspace:sessionName});
  }catch(e){setExportError(escError(e)+'. No incomplete PDF was generated.');}
  finally{exportAbort.current=null;setExporting(null);}
 }
 async function loadPeriodConversations() {
  if(indexing||exporting||!rows.length)return;
  const stop=new AbortController();exportAbort.current=stop;setExportError('');
  setIndexing({done:rows.filter(r=>conversationCache.current.has(r.id)).length,total:rows.length});
  try {
    for(const ticket of rows){
      if(stop.signal.aborted)throw new DOMException('Cancelled','AbortError');
      if(!conversationCache.current.has(ticket.id)){
        const loaded=await client.conversation(ticket.id,stop.signal);
        if(stop.signal.aborted)throw new DOMException('Cancelled','AbortError');
        storeConversation(ticket.id,loaded);
      }
      setIndexing({done:rows.filter(r=>conversationCache.current.has(r.id)).length,total:rows.length});
    }
  } catch(e) {setExportError(escError(e)+'. Loaded conversations remain available for this session; retry to finish.');}
  finally {exportAbort.current=null;setIndexing(null);}
 }
 const indexedCount=rows.filter(r=>conversationCache.current.has(r.id)).length;
 function exportKnowledge(){
  try{
   const dataset=buildKnowledgeDocument({rows,conversations:conversationCache.current,workspace:session.workspace.slug,days,version});
   const blob=new Blob([JSON.stringify(dataset,null,2)],{type:'application/json'});
   const url=URL.createObjectURL(blob),link=document.createElement('a');
   link.href=url;link.download='SupportCenter-RMA-knowledge-'+days+'d-'+new Date().toISOString().slice(0,10)+'.json';
   document.body.appendChild(link);link.click();link.remove();setTimeout(()=>URL.revokeObjectURL(url),1000);
  }catch(e){setExportError(escError(e))}
 }

 function singleExport(){if(active&&conversation)setPrintJob({items:[{ticket:active,conversation}],days,version,workspace:sessionName})}
 const filterSelect=(key,label)=> <label key={key}>{label}<select value={filters[key]} onChange={e=>change(key,e.target.value)}><option value="">All {label.toLowerCase()}</option>{counts(rows,key).map(([val])=><option key={val} value={val}>{key==='status'?statusName(val):val}</option>)}</select></label>;
 return <><div className="app"><header className="topbar"><div className="top-brand"><span className="small-mark"><Icon name="shield" size={24}/></span><div><strong>Support Center</strong><small>{sessionName}</small></div></div><nav aria-label="Main navigation"><span className="current-tab"><Icon name="box" size={17}/> RMA</span></nav><div className="account"><div className="avatar">{(session.user.displayName||session.user.email||'S')[0].toUpperCase()}</div><div className="account-name"><strong>{session.user.displayName||session.user.email}</strong><small>{session.user.role||'Authorized user'}</small></div><button className="icon-btn logout" title="Sign out" onClick={onLogout}><Icon name="logout"/></button></div></header><main className="work"><div className="page-head"><div><div className="eyebrow">SUPPORT OPERATIONS</div><h1>RMA cases</h1><p>Review returns and repairs, explore conversations and export reports.</p></div><div className="page-actions"><div className="period" aria-label="Date range">{[30,60,90].map(n=><button key={n} disabled={!!exporting||!!indexing} onClick={()=>{setDays(n);clear()}} className={days===n?'active':''}>{n} days</button>)}</div><button className="outline" disabled={loading||!!exporting||!!indexing} onClick={()=>setTick(n=>n+1)}><Icon name="refresh" size={18}/> Refresh</button></div></div>
 {loading?<div className="panel placeholder">Loading verified {days}-day RMA period…</div>:error?<div className="panel error-panel"><h3>Unable to load RMA data</h3><p>{error}</p><button className="primary" onClick={()=>setTick(n=>n+1)}>Try again</button></div>:<><div className="snapshot"><span className="live-dot"/> Published data: {formatDate(version,true)} <span className="sync-divider"/> Automatic server sync is managed by Support Center cron.</div><section className="metrics"><div className="panel metric"><span>RMA cases</span><strong>{rows.length}</strong><small>Last {days} days</small></div><div className="panel metric"><span>Regions</span><strong>{counts(rows,'region').length}</strong><small>Including unspecified</small></div><div className="panel metric"><span>Devices</span><strong>{counts(rows,'device').length}</strong><small>Including unknown</small></div><div className="panel metric"><span>Open / pending</span><strong>{rows.filter(t=>['new','open','pending','hold'].includes(t.status)).length}</strong><small>Active tickets</small></div></section>
 <div className="breakdowns"><Breakdown title="By region" icon="globe" rows={rows} field="region" value={filters.region} onChange={v=>change('region',v)}/><Breakdown title="By device" icon="box" rows={rows} field="device" value={filters.device} onChange={v=>change('device',v)}/><Breakdown title="RMA categories" icon="box" rows={rows} field="category" value={filters.category} onChange={v=>change('category',v)}/></div>
 <section className="panel knowledge"><div><div className="section-title"><div className="icon-box"><Icon name="search"/></div><h3>RMA conversation knowledge</h3></div><p className="muted">{indexedCount} of {rows.length} conversations loaded for this login session. Load the complete period once to search all message text, reuse it for PDF exports, and download a private AI-ready knowledge dataset.</p></div><div className="export-actions"><button className="outline" disabled={!rows.length||indexedCount===rows.length||!!indexing||!!exporting} onClick={loadPeriodConversations}>{indexedCount===rows.length&&rows.length?'All conversations loaded':indexing?'Loading conversations…':'Load conversations'}</button><button className="outline" disabled={!rows.length||indexedCount!==rows.length||!!indexing||!!exporting} onClick={exportKnowledge}>Download AI-ready JSON</button></div>{indexing&&<div className="export-progress"><span>{indexing.done} / {indexing.total} conversations</span><progress max={indexing.total} value={indexing.done}/><button className="link" onClick={()=>exportAbort.current?.abort()}>Cancel</button></div>}</section>
 <section className="panel tickets"><div className="section-title ticket-toolbar"><div><h2>RMA tickets</h2><p className="muted">{filtered.length} of {rows.length} cases{selectedRows.length?' • '+selectedRows.length+' selected':''}</p></div><div className="export-actions"><button className="outline" disabled={!selectedRows.length||!!exporting||!!indexing} onClick={()=>exportRows(selectedRows)}><Icon name="pdf" size={17}/> Export selected</button><button className="primary" disabled={!filtered.length||!!exporting||!!indexing} onClick={()=>exportRows(filtered)}><Icon name="pdf" size={18}/> Export filtered PDF</button></div></div>
 {exporting&&<div className="export-progress" role="status"><span>Loading complete conversations: {exporting.done}/{exporting.total}</span><progress value={exporting.done} max={exporting.total}/><button className="link" onClick={()=>exportAbort.current?.abort()}>Cancel</button></div>}{exportError&&<div className="error" role="alert">{exportError}</div>}
 <div className="filters"><label className="search"><span>Search tickets</span><div className="search-input"><Icon name="search" size={17}/><input value={filters.search} onChange={e=>change('search',e.target.value)} placeholder="Ticket, device, requester, loaded conversation…"/></div></label>{[['status','Status'],['region','Region'],['device','Device'],['category','RMA type'],['disposition','Disposition'],['form','Form']].map(([key,label])=>filterSelect(key,label))}<button className="link clear" onClick={clear}>Clear filters</button></div>
 <div className="table-scroll"><table><thead><tr><th><input type="checkbox" checked={visibleSelected} onChange={toggleVisible} aria-label="Select all visible tickets"/></th><th>Ticket / subject</th><th>Region</th><th>Device</th><th>RMA type</th><th>Status</th><th>Created</th><th><span className="sr-only">Details</span></th></tr></thead><tbody>{visible.map(row=><tr key={row.id}><td><input type="checkbox" checked={selected.has(row.id)} onChange={()=>toggle(row.id)} aria-label={'Select ticket '+row.id}/></td><td><button className="ticket-link" onClick={()=>setActive(row)}><span>#{row.id}</span><strong>{row.subject||'Untitled ticket'}</strong></button><small className="muted">{row.requester}</small>{matchingExcerpt(conversationCache.current.get(row.id),filters.search)&&<span className="match-excerpt">{matchingExcerpt(conversationCache.current.get(row.id),filters.search)}</span>}</td><td>{row.region}</td><td>{row.device}</td><td>{row.category}</td><td><span className={'status '+(row.status||'').replace(/[^a-z]/g,'')}>{statusName(row.status)}</span></td><td>{formatDate(row.created_at)}</td><td><button className="icon-btn detail" aria-label={'Open conversation for '+row.id} onClick={()=>setActive(row)}><Icon name="chevron" size={18}/></button></td></tr>)}</tbody></table>{!visible.length&&<div className="placeholder">No matching RMA tickets.</div>}</div>
 <footer className="pagination"><span>{filtered.length?page*PAGE+1:0}–{Math.min((page+1)*PAGE,filtered.length)} of {filtered.length}</span><div><button className="outline" disabled={page===0} onClick={()=>setPage(p=>p-1)}>Previous</button><span>{page+1} / {totalPages}</span><button className="outline" disabled={page+1>=totalPages} onClick={()=>setPage(p=>p+1)}>Next</button></div></footer></section></>}
 </main></div>{active&&<TicketDetails key={active.id} ticket={active} conversation={conversation} error={conversationError} loading={conversationLoading} onClose={()=>setActive(null)} onRetry={()=>setConversationTick(n=>n+1)} onExport={singleExport}/>}<Printable job={printJob}/></>
}
function App(){
 const [session,setSession]=useState(null);
 const client=useMemo(()=>createClient(()=>setSession(null)),[]);
 const logout=()=>{setSession(null);void client.logout()};
 return session?<Dashboard session={session} client={client} onLogout={logout}/>:<Login client={client} onLogin={setSession}/>;
}
createRoot(document.getElementById('root')).render(<App/>);
