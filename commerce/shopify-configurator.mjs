import crypto from 'node:crypto';
import seeds from './build-seeds.json' with {type:'json'};
import {adminGraphql} from './shopify-admin.mjs';
import {liveComponents,quoteSelection,BUILD_CATEGORIES} from './build-quote.mjs';
export const BASE_PRODUCT_QUERY=`query ConfigurablePC($id:ID!){product(id:$id){id title handle status tags updatedAt variants(first:1){nodes{id price}}configuration:metafield(namespace:"pctg",key:"build_configuration"){jsonValue}}}`;
export const FIND_VARIANT_QUERY=`query ConfigurationVariant($query:String!){productVariants(first:2,query:$query){nodes{id sku price selectedOptions{name value}product{id status}snapshot:metafield(namespace:"pctg",key:"build_snapshot"){jsonValue}}}}`;
export const CHECKOUT_PRODUCT_QUERY=`query CustomCheckoutProduct($id:ID!){product(id:$id){id status tags variantsCount{count}options{id name}}}`;
export const CREATE_CONFIGURATION_MUTATION=`mutation CreatePCConfiguration($productId:ID!,$variants:[ProductVariantsBulkInput!]!){productVariantsBulkCreate(productId:$productId,variants:$variants){productVariants{id sku price}userErrors{field message}}}`;
const ttl=15*60*1000;
function signingKey(){const key=process.env.SHOPIFY_CLIENT_SECRET;if(!key)throw new Error('Secure configuration checkout is not configured.');return key;}
export function sealQuote(payload,key=signingKey()){const data=Buffer.from(JSON.stringify(payload)).toString('base64url');return data+'.'+crypto.createHmac('sha256',key).update(data).digest('base64url');}
export function openQuote(token,key=signingKey(),now=Date.now()){
 if(typeof token!=='string'||token.length>6000)throw new Error('Check the selected configuration and price again.');
 const [data,signature,...extra]=token.split('.');const expected=crypto.createHmac('sha256',key).update(data||'').digest('base64url');
 if(extra.length||!signature||signature.length!==expected.length||!crypto.timingSafeEqual(Buffer.from(signature),Buffer.from(expected)))throw new Error('The configuration quote is invalid. Check the price again.');
 const payload=JSON.parse(Buffer.from(data,'base64url').toString());if(!Number.isFinite(payload.expiresAt)||payload.expiresAt<now||payload.expiresAt>now+ttl+10000)throw new Error('This quote expired. Check the live price again.');return payload;
}
export async function baseProduct(id,{query=adminGraphql}={}){
 if(!seeds[id])throw new Error('This is not an approved configurable PCTG system.');
 const {product}=await query(BASE_PRODUCT_QUERY,{id});
 if(!product||product.status!=='ACTIVE'||product.handle!==seeds[id].handle||!product.tags.includes('pc-builder-price-linked'))throw new Error('This system is not currently available for customisation.');
 const saved=product.configuration?.jsonValue;
 if(saved&&(saved.version!==1||saved.source!=='https://pctechguy.app'||saved.variantId!==product.variants.nodes[0]?.id))throw new Error('This system configuration needs a PCTG review.');
 return {...product,selection:saved?.selection||seeds[id].selection};
}
export async function loadConfigurator(id){const [product,components]=await Promise.all([baseProduct(id),liveComponents()]);return {product:{id:product.id,title:product.title,price:product.variants.nodes[0].price,updatedAt:product.updatedAt},selection:product.selection,components};}
export async function prepareQuote(id,selection){const product=await baseProduct(id);const quote=await quoteSelection(selection);const payload={productId:id,productUpdatedAt:product.updatedAt,selection:quote.selection,price:quote.price,signature:quote.signature,expiresAt:Date.now()+ttl};return {...quote,quoteToken:sealQuote(payload),expiresAt:payload.expiresAt};}
function checkoutId(){const id=process.env.SHOPIFY_CUSTOM_CHECKOUT_PRODUCT_ID;if(!/^gid:\/\/shopify\/Product\/\d+$/.test(id||''))throw new Error('Custom PC checkout is not configured.');return id;}
function cartResult(variant,snapshot){return {variantId:variant.id.split('/').pop(),price:variant.price,configuration:snapshot.reference,parts:snapshot.parts,properties:Object.fromEntries([['Configuration reference',snapshot.reference],...snapshot.parts.map(p=>[p.category,p.name])])};}
export async function checkoutConfiguration(token,{query=adminGraphql,quote=quoteSelection,getBase=baseProduct,key}={}){
 const payload=openQuote(token,key);const product=await getBase(payload.productId);
 if(product.updatedAt!==payload.productUpdatedAt)throw new Error('The base system changed. Refresh and check its price again.');
 const checked=await quote(payload.selection);
 if(checked.price!==payload.price||checked.signature!==payload.signature)throw new Error('The live component price changed. Review the new price before adding to your bag.');
 const reference='PCTG-CFG-'+crypto.createHash('sha256').update(payload.productId+'|'+checked.signature+'|'+checked.price).digest('hex').slice(0,24).toUpperCase();
 const bucket=checkoutId();const existing=await query(FIND_VARIANT_QUERY,{query:'sku:'+reference});
 const matches=existing.productVariants.nodes.filter(v=>v.sku===reference&&v.product.id===bucket&&v.product.status==='UNLISTED'&&Number(v.price)===Number(checked.price)&&v.snapshot?.jsonValue?.signature===checked.signature);
 if(matches.length===1)return cartResult(matches[0],matches[0].snapshot.jsonValue);
 if(matches.length>1||existing.productVariants.nodes.length)throw new Error('This configuration reference needs a PCTG review.');
 const {product:container}=await query(CHECKOUT_PRODUCT_QUERY,{id:bucket});
 if(!container||container.status!=='UNLISTED'||!container.tags.includes('pctg-custom-checkout')||container.variantsCount.count>=1900||container.options.length!==1||container.options[0].name!=='Configuration')throw new Error('Custom checkout is temporarily unavailable. Contact PCTG with your selection.');
 const snapshot={version:1,reference,baseProductId:product.id,selection:checked.selection,parts:checked.parts,signature:checked.signature,price:checked.price,source:checked.source,pricedAt:checked.pricedAt};
 const variant={price:checked.price,taxable:false,inventoryPolicy:'CONTINUE',inventoryItem:{sku:reference,tracked:false,requiresShipping:true},optionValues:[{optionId:container.options[0].id,name:reference}],metafields:[{namespace:'pctg',key:'build_snapshot',type:'json',value:JSON.stringify(snapshot)}]};
 const result=await query(CREATE_CONFIGURATION_MUTATION,{productId:bucket,variants:[variant]});
 if(result.productVariantsBulkCreate.userErrors.length)throw new Error('The configuration could not be added. Check your price and retry.');
 const saved=result.productVariantsBulkCreate.productVariants[0];if(!saved||Number(saved.price)!==Number(checked.price))throw new Error('The saved configuration price needs review.');return cartResult(saved,snapshot);
}
const origins=new Set(['https://u6wauz-py.myshopify.com','https://pctechguyonline.myshopify.com','https://pctechguyonline.com','https://www.pctechguyonline.com']);
const calls=new Map();
export function allowOrigin(origin){return !origin||origins.has(origin);}
export function rateAllowed(ip,action,now=Date.now()){
 const key=ip+'|'+action,window=action==='checkout'?3600000:60000,max=action==='checkout'?6:30;const current=calls.get(key);if(!current||now-current.since>=window){calls.set(key,{since:now,count:1});if(calls.size>5000)for(const [k,v]of calls)if(now-v.since>3600000)calls.delete(k);return true;}return ++current.count<=max;
}
