import crypto from 'node:crypto';
export const BUILDER_ORIGIN='https://pctechguy.app';
export const BUILD_CATEGORIES=['cpu','motherboard','gpu','ram','storage','psu','case','cooler'];
const CHECKS=['cpuMotherboard','ramSupported','powerEnough','gpuClearance','coolerMount','storageSupported','pcieSlot','ramSpeedOptimal','gpuPowerConnector','formFactorFits','selectionValid'];
const LABELS={cpu:'Processor',motherboard:'Motherboard',gpu:'Graphics',ram:'Memory',storage:'Storage',psu:'Power supply',case:'Case',cooler:'CPU cooling'};


export function partName(item){
  let name=String(item.name||'');const brand=String(item.manufacturer||'');const specs=item.specs||{};
  if(brand&&!name.toLowerCase().includes(brand.toLowerCase()))name=brand+' '+name;
  const mpn=item.model_number||specs.mpn||specs.model_number||specs.part_number;
  if(mpn&&!name.toLowerCase().includes(String(mpn).toLowerCase()))name+=' — '+mpn;
  const extra=specs.module_config||/^DDR[345]$/i.test(String(specs.type||''))
    ? [specs.capacity,specs.module_config,specs.speed||specs.type]
    : specs.storage_type ? [specs.capacity_raw||specs.capacity,specs.storage_type,specs.interface] : [];
  for(const value of extra){if(value!==undefined&&value!==null){const text=String(value).trim();if(text&&!name.replace(/\s+/g,'').toLowerCase().includes(text.replace(/\s+/g,'').toLowerCase()))name+=' - '+text;}}
  const cl=specs.casLatency||specs.cas_latency||specs.cl;
  if(cl&&!/\bCL\s*\d+/i.test(name)){const n=String(cl).match(/\d+/);if(n)name+=' — CL'+n[0];}
  return name;
}
export async function liveComponents(){
  const response=await fetch(BUILDER_ORIGIN+'/builder/catalog',{cache:'no-store',signal:AbortSignal.timeout(30000)});
  if(!response.ok)throw new Error('The live Vercel component catalogue is unavailable. No changes were saved.');
  const catalogue=await response.json();
  for(const category of BUILD_CATEGORIES){
    if(!Array.isArray(catalogue[category]))throw new Error('The live component catalogue is incomplete.');
    catalogue[category]=catalogue[category].filter(p=>Number(p.stock)>0&&Number(p.price)>0).map(p=>({...p,label:partName(p)})).sort((a,b)=>Number(a.price)-Number(b.price));
  }
  return catalogue;
}
async function builderSession(){
  const page=await fetch(BUILDER_ORIGIN+'/builder/manual',{cache:'no-store',signal:AbortSignal.timeout(30000)});
  const html=await page.text();const token=html.match(/<meta\s+name=["']csrf-token["']\s+content=["']([^"']+)/)?.[1];
  if(!page.ok||!token)throw new Error('The live Vercel builder session could not start.');
  const cookies=page.headers.getSetCookie().map(v=>v.split(';')[0]).join('; ');
  return async(endpoint,selection)=>{
    const response=await fetch(BUILDER_ORIGIN+endpoint,{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':token,Cookie:cookies,Origin:BUILDER_ORIGIN,Referer:BUILDER_ORIGIN+'/builder/manual'},body:JSON.stringify({selection}),cache:'no-store',signal:AbortSignal.timeout(30000)});
    const result=await response.json().catch(()=>null);
    if(!response.ok||!result)throw new Error('The live Vercel builder could not validate this selection. Refresh and retry.');
    return result;
  };
}
export async function quoteSelection(input,{catalogue,request}={}){
  catalogue??=await liveComponents();const selection={},parts=[];
  if(!input||Object.keys(input).length!==8||Object.keys(input).some(k=>!BUILD_CATEGORIES.includes(k)))throw new Error('Choose one component in each of the eight categories.');
  for(const category of BUILD_CATEGORIES){
    const id=Number(input[category]?.id);const matches=catalogue[category].filter(p=>Number(p.id)===id);
    if(!Number.isSafeInteger(id)||id<=0||matches.length!==1)throw new Error('Choose an available '+LABELS[category].toLowerCase()+' from the live catalogue.');
    const p=matches[0];selection[category]={id};parts.push({category,id,slug:p.slug,name:partName(p)});
  }
  if(new Set(parts.map(p=>p.id)).size!==8)throw new Error('A component cannot be selected in two categories.');
  request??=await builderSession();const validation=await request('/builder/validate',selection);
  const failed=CHECKS.filter(key=>validation[key]!==true);
  if(failed.length)throw new Error('Compatibility check failed: '+failed.join(', ')+'. Adjust the selected components before saving.');
  const quote=await request('/builder/price',selection);
  const partsTotal=Number(quote.parts_total),total=Number(quote.total);
  if(!Number.isFinite(partsTotal)||partsTotal<=0||!Number.isFinite(total)||total<=partsTotal||Number(quote.complete_price)!==total||Number(quote.build_delivery)!==0)throw new Error('The live quote has an unexpected price or delivery structure.');
  const agreed=Math.round(((partsTotal+250)*1.05/.97+Number.EPSILON)*100)/100;
  if(Math.abs(total-agreed)>.001)throw new Error('The live builder pricing policy changed. Review it before saving.');
  const price=(Math.ceil((Math.round(total*100))/1000)*10).toFixed(2);
  return {selection,parts,validation,price,source:BUILDER_ORIGIN,pricedAt:new Date().toISOString(),signature:crypto.createHash('sha256').update(JSON.stringify(selection)).digest('hex')};
}
