'use strict';
(() => {
const inputs = [
 ['opening','Starting cash on Dec 20',10861.77],['dec20','Dec 20 sales',12611.30],['uplift','Holiday sales uplift (%)',20,100],
 ['dec26','Dec 26 sales if open',13964.50],['dec27','Dec 27 sales if open',12611.30],
 ['dec24','Dec 24 platter collections',17505],['dec31','Dec 31 platter collections',9725],
 ['first','Dec 22 restock',20000],['second','Dec 29 restock',20000],
 ['pay20','Dec 20 payroll',3350],['payWeekend','Extra Dec 26–27 payroll',6700],['payPlatter24','Dec 24 staff and cook',1350],['payPlatter31','Dec 31 staff and cook',1350],
 ['extraOpen','Other costs to open Dec 26–27',0],['janInstal','Jan 15 installments',6896.54],
 ['overdue','Existing overdue bills',3550],['janRent','January rent',0],['janPay','January payroll',0],['janOther','Other January costs',0],
 ['febInstal','Feb 15 installments',4626.35],['febOther','Other February reserves',0],['febTarget','February restock budget',20000]
];
const defaults = Object.fromEntries(inputs.map(([k,,v])=>[k,v]));
const scenarios = [['closed','Closed: conservative'],['holiday','Closed: holiday uplift'],['open','Open Dec 26–27']];
const cents = x=>Math.round(x*100);
function forecast(data, scenario) {
 const a=Object.fromEntries(Object.entries(data).map(([k,v])=>[k,cents(v)]));
 const open=scenario==='open';
 const result={opening:a.opening,dec20:scenario==='holiday'?Math.round(a.dec20*(1+a.uplift/10000)):a.dec20,dec26:open?a.dec26:0,dec27:open?a.dec27:0,dec24:a.dec24,dec31:a.dec31,first:-a.first,second:-a.second,pay20:-a.pay20,payWeekend:open?-a.payWeekend:0,payPlatter24:-a.payPlatter24,payPlatter31:-a.payPlatter31,extraOpen:open?-a.extraOpen:0};
 result.janOpening=Object.values(result).reduce((t,v)=>t+v,0);
 result.janInstal=-a.janInstal;result.overdue=-a.overdue;result.janRent=-a.janRent;result.janPay=-a.janPay;result.janOther=-a.janOther;
 result.afterJan=result.janOpening+result.janInstal+result.overdue+result.janRent+result.janPay+result.janOther;
 result.febInstal=-a.febInstal;result.febOther=-a.febOther;result.afterFeb=result.afterJan+result.febInstal+result.febOther;
 result.available=Math.max(0,result.afterFeb);result.febTarget=a.febTarget;result.gap=Math.max(0,a.febTarget-result.afterFeb);
 return Object.fromEntries(Object.entries(result).map(([k,v])=>[k,v/100]));
}
const rows=[
 ['opening','Starting cash, Dec 20'],['dec20','Dec 20 sales'],['dec26','Dec 26 sales'],['dec27','Dec 27 sales'],
 ['dec24','Dec 24 platter collections'],['dec31','Dec 31 platter collections'],['first','Dec 22 restock'],['second','Dec 29 restock'],
 ['pay20','Dec 20 payroll'],['payWeekend','Extra Dec 26–27 payroll'],['payPlatter24','Dec 24 staff and cook'],['payPlatter31','Dec 31 staff and cook'],['extraOpen','Other open-weekend costs'],
 ['janOpening','Cash entering January',true],['janInstal','Jan 15 installments'],['overdue','Existing overdue bills'],['janRent','January rent'],
 ['janPay','January payroll'],['janOther','Other January costs'],['afterJan','Cash after January bills',true],['febInstal','Feb 15 installment reserve'],
 ['febOther','Other February reserves'],['afterFeb','Cash after February reserves',true],['available','Available for February stock',true],
 ['febTarget','February restock budget'],['gap','New cash needed for full restock',true]
];
if(typeof module==='object'&&module.exports){module.exports={defaults,forecast};return;}
const money = new Intl.NumberFormat('en-PH',{style:'currency',currency:'PHP'});
const el=(tag,text,style)=>{const node=document.createElement(tag);if(text!==undefined)node.textContent=text;if(style)node.className=style;return node;};
const form=document.getElementById('assumptions'), fields=document.getElementById('fields');
const controls=new Map();
for(const [key,label,value,max=10000000] of inputs){
 const field=el('input');field.type='number';field.step='0.01';field.min='0';field.max=String(max);field.defaultValue=String(value);field.name=key;
 const wrapper=el('label',label);wrapper.append(field);fields.append(wrapper);controls.set(key,field);
}
const cards=document.getElementById('cards'), breakdown=document.getElementById('breakdown'), status=document.getElementById('update');
const tone=n=>n<0?'negative':n>0?'positive':'';
function render(){
 const data=Object.fromEntries(inputs.map(([k,,fallback,max=10000000])=>{const value=controls.get(k).valueAsNumber;return [k,Number.isFinite(value)?Math.min(max,Math.max(0,value)):fallback];}));
 const results=scenarios.map(([key])=>forecast(data,key));
 cards.replaceChildren(...results.map((v,i)=>{
  const card=el('article',undefined,'card');card.append(el('h3',scenarios[i][1]),el('strong',money.format(v.available),'number '+tone(v.available)),
   el('small',v.gap>0?money.format(v.gap)+' more needed to cover bills and the full restock.':'The full restock fits after listed bills.'));return card;
 }));
 breakdown.replaceChildren(...rows.map(([key,label,total])=>{
  const row=el('tr',undefined,total?'total':'');const th=el('th',label);th.scope='row';row.append(th);
  for(const rs of results)row.append(el('td',money.format(rs[key]),total?tone(rs[key]):''));return row;
 }));
 status.textContent='Open Dec 26 to 27: '+money.format(results[2].available)+' available for February stock.';
}
form.addEventListener('input',render);form.addEventListener('submit',e=>e.preventDefault());form.addEventListener('reset',()=>setTimeout(render,0));render();
})();
