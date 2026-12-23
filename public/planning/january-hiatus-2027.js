'use strict';
(() => {
const inputs = [
 ['opening','Cash + GCash as of Dec 23',6320.77],
 ['dec24','Dec 24 unpaid collections',22670],['dec28','Dec 28 collections (adjusted for note)',2230],['dec31','Dec 31 unpaid collections',16840],
 ['dec26','Dec 26 sales if open',13964.50],['dec27','Dec 27 sales if open',12611.30],
 ['dec31Gross','Dec 31 total order value for product costing',16840],['dec28Gross','Dec 28 total order value for costing',2230],
 ['margin','Product gross margin (%) before labor',50,100],['buffer','Dec 29 extra product contingency (%)',10,100],['covered28','Dec 28 product cost already covered',0],
 ['payPlatter24','Dec 24 labor (two staff + cook at 3×)',2250],['pay28','Dec 28 staffing reserve (estimate)',1350],['payPlatter31','Dec 31 labor (two staff + cook at 3×)',2250],
 ['premium','Holiday premium contingency for other staff (both dates)',1060],
 ['payWeekend','Extra Dec 26–27 payroll',6700],['extraOpen','Other costs to open Dec 26–27',0],
 ['janInstal','Jan 15 installments',6896.54],['overdue','Existing overdue bills',4800],
 ['janRent','January rent',0],['janPay','January payroll',0],['janOther','Other January costs',0],
 ['febInstal','Feb 15 installments',4626.35],['febOther','Other February reserves',0],['febTarget','February restock budget',20000]
];
const defaults = Object.fromEntries(inputs.map(([k,,v])=>[k,v]));
const scenarios = [['closed','Closed: order-based restock'],['staged','Closed: restock with buffer'],['open','Open Dec 26–27']];
const cents = x=>Math.round(x*100);
function forecast(data, scenario) {
 const a=Object.fromEntries(Object.entries(data).map(([k,v])=>[k,cents(v)]));
 const open=scenario==='open', staged=scenario==='staged';
 const productCost=sales=>Math.round(sales*(1-a.margin/10000));
 const restock=productCost(a.dec31Gross), reserve=staged?Math.round(restock*a.buffer/10000):0;
 const result={opening:a.opening,dec24:a.dec24,dec26:open?a.dec26:0,dec27:open?a.dec27:0,dec28:a.dec28,dec31:a.dec31,cost28:-Math.max(0,productCost(a.dec28Gross)-a.covered28),second:-restock,restockBuffer:-reserve,openProducts:open?-productCost(a.dec26+a.dec27):0,payPlatter24:-a.payPlatter24,pay28:-a.pay28,payPlatter31:-a.payPlatter31,premium:-a.premium,payWeekend:open?-a.payWeekend:0,extraOpen:open?-a.extraOpen:0};
 result.janOpening=Object.values(result).reduce((t,v)=>t+v,0);
 result.janInstal=-a.janInstal;result.overdue=-a.overdue;result.janRent=-a.janRent;result.janPay=-a.janPay;result.janOther=-a.janOther;
 result.afterJan=result.janOpening+result.janInstal+result.overdue+result.janRent+result.janPay+result.janOther;
 result.febInstal=-a.febInstal;result.febOther=-a.febOther;result.afterFeb=result.afterJan+result.febInstal+result.febOther;
 result.available=Math.max(0,result.afterFeb);result.febTarget=a.febTarget;result.gap=Math.max(0,a.febTarget-result.afterFeb);
 return Object.fromEntries(Object.entries(result).map(([k,v])=>[k,v===0?0:v/100]));
}
const rows=[
 ['opening','Cash + GCash, Dec 23'],['dec24','Dec 24 unpaid collections'],['dec26','Dec 26 sales'],['dec27','Dec 27 sales'],
 ['dec28','Dec 28 expected collections'],['dec31','Dec 31 unpaid collections'],['cost28','Dec 28 product cost reserve'],['second','Dec 29 product restock for Dec 31'],['restockBuffer','Dec 29 additional product contingency'],['openProducts','Dec 26–27 product costs if open'],
 ['payPlatter24','Dec 24 staff and cook'],['pay28','Dec 28 staffing reserve'],['payPlatter31','Dec 31 staff and cook'],
 ['premium','Holiday premium contingency'],['payWeekend','Extra Dec 26–27 payroll'],['extraOpen','Other open-weekend costs'],
 ['janOpening','Cash entering January',true],['janInstal','Jan 15 installments'],['overdue','Existing overdue bills'],['janRent','January rent'],
 ['janPay','January payroll'],['janOther','Other January costs'],['afterJan','Cash after January bills',true],['febInstal','Feb 15 installment reserve'],
 ['febOther','Other February reserves'],['afterFeb','Cash after February reserves',true],['available','Available for February stock',true],
 ['febTarget','February restock budget'],['gap','New cash needed for full restock',true]
];
if(typeof module==='object'&&module.exports){module.exports={defaults,forecast};return;}
const labels={closed:['Stay closed','Order-based restock'],staged:['Stay closed','Restock with buffer'],open:['Open Dec 26–27','Conditional sales forecast']};
const areas=[
 ['February reopening',['febTarget','febInstal','febOther'],true],
 ['Remaining December collections',['opening','dec24','dec28','dec31','dec26','dec27']],
 ['Remaining December restocking and staffing',['dec31Gross','dec28Gross','margin','buffer','covered28','payPlatter24','pay28','payPlatter31','premium','payWeekend','extraOpen']],
 ['January bills and overdue balances',['janInstal','overdue','janRent','janPay','janOther']]
];
const get=id=>document.getElementById(id);
const el=(tag,text,klass)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=text;if(klass)n.className=klass;return n;};
const money=new Intl.NumberFormat('en-PH',{style:'currency',currency:'PHP'});
const fmt=n=>money.format(n===0?0:n);
const color=n=>n<0?'negative':n>0?'positive':'';
const form=get('assumptions'), decision=get('decision'), status=get('status'), controls=new Map(), planNodes=new Map();
let selected='closed', latest={}, timer;
function say(message){clearTimeout(timer);status.textContent='';timer=setTimeout(()=>{status.textContent=message;},120);}
for(const [key] of scenarios){
 const [name,note]=labels[key], label=el('label',undefined,'plan'), radio=el('input'), amt=el('span',undefined,'number'), small=el('small','For February stock','plan-note');
 radio.type='radio';radio.name='scenario';radio.value=key;radio.checked=key===selected;radio.setAttribute('aria-label',name+', '+note);
 radio.addEventListener('change',()=>{if(radio.checked){selected=key;render(true);}});
 label.append(radio,el('strong',name),el('small',note),amt,small);get('plans').append(label);planNodes.set(key,amt);
}
const defs=new Map(inputs.map(x=>[x[0],x]));
for(const [title,keys,open] of areas){
 const group=el('details',undefined,'group');group.open=Boolean(open);const fields=el('div',undefined,'fields');
 for(const key of keys){
  const [,label,value,max=10000000]=defs.get(key), field=el('input'), wrapper=el('label',label,'field');
  field.type='number';field.step='0.01';field.min='0';field.max=String(max);field.defaultValue=String(value);field.name=key;
  wrapper.append(field);fields.append(wrapper);controls.set(key,field);
 }
 group.append(el('summary',title),fields);get('groups').append(group);
}
function render(announce=false){
 const data=Object.fromEntries(inputs.map(([k,,fallback,max=10000000])=>{const value=controls.get(k).valueAsNumber;return [k,Number.isFinite(value)?Math.min(max,Math.max(0,value)):fallback];}));
 latest=Object.fromEntries(scenarios.map(([key])=>[key,forecast(data,key)]));
 for(const [key,amount] of planNodes){amount.textContent=fmt(latest[key].available);amount.className='number '+color(latest[key].available);}
 const r=latest[selected], target=r.febTarget, targetMet=r.gap===0;
 const headline=el('div');
 headline.append(el('p',labels[selected].join(' · '),'eyebrow'),el('strong',fmt(r.available),'number hero-number '+color(r.available)),el('p','Available for February opening stock','hero-label'));
 const message=r.afterFeb<0 ? fmt(-r.afterFeb)+' still needed for listed bills before buying stock.' :
   targetMet ? 'The '+fmt(target)+' restock fits after the listed reserves.' : fmt(r.gap)+' short of the '+fmt(target)+' restock budget.';
 headline.append(el('p',message,'decision-state '+(targetMet?'positive':'negative')));
 if(target>0){const bar=el('progress',undefined,'meter');bar.max=target;bar.value=Math.min(target,r.available);bar.setAttribute('aria-label','Share of February restock budget covered');headline.append(bar,el('small',Math.min(100,Math.round(100*r.available/target))+'% of the restock budget covered'));}
 const steps=el('dl',undefined,'steps');
 for(const [label,value] of [['Dec 29 product restock',-r.second-r.restockBuffer],['Cash entering January',r.janOpening],['January bills and overdue',r.afterJan-r.janOpening],['February reserves',r.afterFeb-r.afterJan],['Cash after listed bills',r.afterFeb]]){
  const line=el('div');line.append(el('dt',label),el('dd',fmt(value),'number '+color(value)));steps.append(line);
 }
 const beforePickup=r.opening+r.payPlatter24-Math.round(data.premium*50)/100;
 const timing=el('p',beforePickup<0?fmt(-beforePickup)+' cash short before Dec 24 collections, even before paying overdue bills.':fmt(beforePickup)+' left before Dec 24 collections and overdue bills, after reserving staff pay.','decision-state '+color(beforePickup));
 steps.append(timing);
 decision.replaceChildren(headline,steps);
 get('input-result').replaceChildren(el('span',labels[selected].join(' · ')),el('strong',fmt(r.available)+' available for stock','number '+color(r.available)));
 get('breakdown').replaceChildren(...rows.map(([key,label,total])=>{
  const row=el('tr',undefined,total?'total':'');const th=el('th',label);th.scope='row';row.append(th);
  for(const [k] of scenarios){const n=latest[k][key];row.append(el('td',fmt(n),total?color(n):''));}return row;
 }));
 if(announce)say(labels[selected].join(', ')+': '+fmt(r.available)+' available for February stock. '+message);
}
form.addEventListener('input',()=>render(true));form.addEventListener('submit',e=>e.preventDefault());form.addEventListener('reset',()=>setTimeout(()=>render(true),0));
const copy=get('copy');
if(!navigator.clipboard?.writeText)copy.hidden=true;
copy.addEventListener('click',async()=>{
 const r=latest[selected], summary=['Bypass Grill: January hiatus and February reopening',labels[selected].join(' / '),'Dec 29 product restock: '+fmt(-r.second-r.restockBuffer),'After January bills: '+fmt(r.afterJan),'February reserves: '+fmt(-r.febInstal-r.febOther),'Available for February stock: '+fmt(r.available),'Extra cash needed for full restock: '+fmt(r.gap),'Snapshot Dec 23, 2026. Collections are projected, not cash on hand.'].join('\n');
 try{await navigator.clipboard.writeText(summary);copy.textContent='Summary copied';say('Selected scenario summary copied.');setTimeout(()=>{copy.textContent='Copy selected summary';},1700);}
 catch{copy.textContent='Could not copy';say('Could not copy the summary.');setTimeout(()=>{copy.textContent='Copy selected summary';},1700);}
});
render();
})();
