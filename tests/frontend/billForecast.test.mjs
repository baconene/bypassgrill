import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import ts from 'typescript';
const source=fs.readFileSync(new URL('../../resources/js/utils/billForecast.ts',import.meta.url),'utf8');
const js=ts.transpileModule(source,{compilerOptions:{module:ts.ModuleKind.ESNext,target:ts.ScriptTarget.ES2022}}).outputText;
const {allocation,addDays,monthAt,scheduled,outstanding,statusOf,within,csv}=await import('data:text/javascript;base64,'+Buffer.from(js).toString('base64'));
const row=(patch={})=>({key:'i1',bill_id:1,name:'Purchase',category:'Equipment',usage:null,business_percentage:null,payment_type:'installment',is_estimated:false,frequency:'monthly',installment_id:1,number:1,count:3,amount:100.01,due_date:'2027-01-31',paid_at:null,payment_date_known:false,can_pay:true,...patch});
test('business allocation is cent exact and missing allocations stay unresolved',()=>{
 assert.equal(allocation(row(),false),10001);assert.equal(allocation(row(),true),null);
 assert.equal(allocation(row({usage:'business'}),true),10001);assert.equal(allocation(row({usage:'personal'}),true),0);
 assert.equal(allocation(row({usage:'shared'}),true),null);assert.equal(allocation(row({usage:'shared',business_percentage:0}),true),0);
 assert.equal(allocation(row({usage:'shared',business_percentage:'37.5'}),true),3750);
 assert.equal(allocation(row({usage:'shared',business_percentage:100}),true),10001);
});
test('paid rows and overdue balances never become future cash payments',()=>{
 const today='2027-02-01';const overdue=row();const paid=row({paid_at:today});const future=row({due_date:'2027-03-31'});
 assert.equal(statusOf(overdue,today),'overdue');assert.equal(outstanding(overdue,today),true);assert.equal(scheduled(overdue,today),false);
 assert.equal(statusOf(paid,today),'paid');assert.equal(outstanding(paid,today),false);assert.equal(scheduled(paid,today),false);
 assert.equal(scheduled(future,today),true);assert.equal(outstanding(future,today),true);
 assert.equal(outstanding(row({installment_id:null,due_date:'2027-03-01',can_pay:false}),today),false);
});
test('seven-day windows and calendar months cross years without browser timezone drift',()=>{
 assert.equal(addDays('2026-12-29',6),'2027-01-04');assert.equal(monthAt('2026-12-31',1),'2027-01');
 assert.equal(addDays('2028-03-01',-1),'2028-02-29');assert.equal(monthAt('2027-01-31',1),'2027-02');
 assert.equal(within('2027-01-04','2026-12-29','2027-01-04'),true);assert.equal(within('2027-01-05','2026-12-29','2027-01-04'),false);
});
test('category allocations reconcile to dashboard and separate unresolved full amounts',()=>{
 const rows=[row({usage:'business'}),row({bill_id:2,category:'Supplies',usage:'shared',business_percentage:25}),row({bill_id:3,category:'Uncategorized'}),row({bill_id:4,usage:'personal'})];
 const total=rows.reduce((s,r)=>s+(allocation(r,true)??0),0);
 const categories=[...new Set(rows.map(r=>r.category))].map(c=>rows.filter(r=>r.category===c).reduce((s,r)=>s+(allocation(r,true)??0),0));
 assert.equal(categories.reduce((s,n)=>s+n,0),total);assert.equal(total,12501);
 assert.equal(rows.filter(r=>allocation(r,true)===null).reduce((s,r)=>s+Math.round(r.amount*100),0),10001);
});
test('CSV protects formulas and preserves commas, quotes, newlines and identity',()=>{
 const text=csv(['ID','Name'],[[1,'=HYPERLINK("evil")'],[2,'Same, name\nline'],[3,'Same, name\nline']]);
 assert.match(text,/"'=HYPERLINK\(""evil""\)"/);assert.match(text,/"2","Same, name\nline"/);assert.match(text,/"3","Same, name\nline"/);
});
