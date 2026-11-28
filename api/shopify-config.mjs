import {loadConfigurator,prepareQuote,checkoutConfiguration,allowOrigin,rateAllowed} from '../commerce/shopify-configurator.mjs';
export default async function handler(req,res){
 const origin=req.headers.origin||'';res.setHeader('Cache-Control','no-store');res.setHeader('Vary','Origin');
 if(!allowOrigin(origin))return res.status(403).json({error:'This storefront is not authorised.'});
 if(origin)res.setHeader('Access-Control-Allow-Origin',origin);
 res.setHeader('Access-Control-Allow-Methods','GET, POST, OPTIONS');res.setHeader('Access-Control-Allow-Headers','Content-Type');
 if(req.method==='OPTIONS')return res.status(204).end();
 if(!['GET','POST'].includes(req.method))return res.status(405).json({error:'Method not allowed.'});
 if(req.method==='POST'&&!origin)return res.status(403).json({error:'Start the configuration from the PCTG storefront.'});
 const body=req.body||{};if(Buffer.byteLength(JSON.stringify(body))>12000)return res.status(413).json({error:'Configuration is too large.'});
 const action=req.method==='GET'?'load':body.action;
 if(!rateAllowed(String(req.headers['x-forwarded-for']||'unknown').split(',')[0],action))return res.status(429).json({error:'Please wait a moment before checking again.'});
 try{
  if(action==='load')return res.status(200).json(await loadConfigurator(req.query.productId));
  if(action==='quote')return res.status(200).json(await prepareQuote(body.productId,body.selection));
  if(action==='checkout')return res.status(200).json(await checkoutConfiguration(body.quoteToken));
  return res.status(400).json({error:'Choose a valid configuration action.'});
 }catch(error){console.warn('[shopify-configurator]',String(error.message).slice(0,220));return res.status(409).json({error:String(error.message).slice(0,240)});}
}
