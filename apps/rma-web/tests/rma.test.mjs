import test from 'node:test';
import assert from 'node:assert/strict';
import {categorize,counts,filterRows} from '../src/rma.js';
import {destination} from '../server/proxy.mjs';
const report={
 fields:[{id:1,title:'Device Model',custom_field_options:[{value:'ninja_tx',name:'Ninja TX'}]},{id:2,title:'Region',custom_field_options:[{value:'emea',name:'EMEA'}]}],
 forms:[{id:10,name:'Request a Repair'},{id:11,name:'General Support'}],
 tickets:[{id:100,ticket_form_id:10,subject:'Display issue',status:'open',custom_fields:[{id:1,value:'ninja_tx'},{id:2,value:'emea'}]},{id:101,ticket_form_id:11,subject:'How to update'},{id:102,ticket_form_id:11,subject:'RMA',tags:['rma'],custom_fields:[{id:1,value:'ninja_tx'}]}]
};
test('RMA classification uses repair form or RMA tags; field metadata resolves labels',()=>{
 const rows=categorize(report);
 assert.deepEqual(rows.map(t=>t.id),[102,100]);
 assert.equal(rows.find(t=>t.id===100).device,'Ninja TX');
 assert.equal(rows.find(t=>t.id===100).region,'EMEA');
 assert.deepEqual(counts(rows,'device'),[['Ninja TX',2]]);
 assert.equal(filterRows(rows,{region:'EMEA'}).length,1);
});
test('loaded conversation text can be searched',()=>{
 const rows=categorize(report).map(t=>({...t,conversationText:t.id===100?'Power connector was replaced':''}));
 assert.equal(filterRows(rows,{search:'power connector'}).length,1);
});
test('proxy only permits approved HTTPS endpoints and periods',()=>{
 assert.equal(destination('https://support.example.com','/api/support?action=period&period=60','GET').target.href,'https://support.example.com/api/zendesk-mobile-period?period=60');
 assert.throws(()=>destination('https://support.example.com','/api/support?action=period&period=45','GET'));
 assert.throws(()=>destination('http://support.example.com','/api/support?action=login','POST'));
 assert.throws(()=>destination('https://support.example.com','/api/support?action=conversation&ticketId=../../admin','GET'));
 assert.throws(()=>destination('https://support.example.com','/api/support?action=unknown','GET'));
});

import {buildKnowledgeDocument,matchingExcerpt,conversationMatches} from '../src/rma.js';
import {createClient} from '../src/api.js';
test('knowledge export is complete, workspace-isolated, and contains verified conversation text',()=>{
 const rows=categorize(report);
 const comments=[{id:1,author_id:44,body:'Repair complete. Power connector replaced.',public:true,created_at:'2026-01-01T12:00:00Z'}];
 const map=new Map(rows.map(t=>[t.id,{workspace:'atomos',ticketId:t.id,commentCount:1,comments,snapshotStatus:'ready'}]));
 const dataset=buildKnowledgeDocument({rows,conversations:map,workspace:'atomos',days:30,version:'verified-version',generatedAt:'now'});
 assert.equal(dataset.ticketCount,2);
 assert.equal(dataset.messageCount,2);
 assert.equal(dataset.tickets[0].comments[0].text,'Repair complete. Power connector replaced.');
 assert.ok(matchingExcerpt(map.get(100),'connector repair').includes('Power connector'));
 assert.equal(conversationMatches(comments[0],'replaced power'),true);
 assert.throws(()=>buildKnowledgeDocument({rows,conversations:new Map([[rows[0].id,map.get(rows[0].id)]]),workspace:'atomos',days:30,version:'v'}),/incomplete/);
 assert.throws(()=>buildKnowledgeDocument({rows,conversations:map,workspace:'angelbird',days:30,version:'v'}),/incomplete/);
});

test('ticket conversations use authenticated GET and reject mismatched workspace or incomplete count',async()=>{
 const originalFetch=globalThis.fetch;
 let reply={workspace:'atomos',ticketId:100,snapshotStatus:'ready',commentCount:1,comments:[{id:1,body:'Test only'}]};
 const calls=[];
 globalThis.fetch=async(url,init)=>{
  calls.push({url:String(url),method:init.method,auth:init.headers.Authorization});
  const action=new URL(String(url),'http://local.test').searchParams.get('action');
  if(action==='login') return Response.json({user:{id:'test-user'},workspace:{id:'a',slug:'atomos'},accessToken:'mock-access',refreshToken:'mock-refresh'});
  return Response.json(reply);
 };
 try{
  const client=createClient();
  await client.login('local-test@example.invalid','mock-password');
  assert.equal((await client.conversation(100)).comments.length,1);
  assert.equal(calls.at(-1).auth,'Bearer mock-access');
  assert.equal(calls.at(-1).method,'GET');
  assert.match(calls.at(-1).url,/action=conversation&ticketId=100/);
  reply={...reply,commentCount:2};
  await assert.rejects(client.conversation(100),/incomplete/);
  reply={...reply,commentCount:1,workspace:'angelbird'};
  await assert.rejects(client.conversation(100),/verified/);
 } finally {globalThis.fetch=originalFetch}
});

test('conversation proxy cannot post replies or redirect to another endpoint',()=>{
 assert.equal(destination('https://support.example.com','/api/support?action=conversation&ticketId=100','GET').target.href,'https://support.example.com/api/zendesk-ticket-conversation?ticketId=100');
 assert.throws(()=>destination('https://support.example.com','/api/support?action=conversation&ticketId=100','POST'));
 assert.throws(()=>destination('https://support.example.com','/api/support?action=reply&ticketId=100','POST'));
});
