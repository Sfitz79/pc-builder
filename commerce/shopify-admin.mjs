const API_VERSION = '2026-07';
const SHOP_DOMAIN_RE = /^[a-z0-9][a-z0-9-]*\.myshopify\.com$/i;

export class ShopifyConfigError extends Error {
  constructor(message, missing = []) {
    super(message);
    this.name = 'ShopifyConfigError';
    this.missing = missing;
  }
}

export class ShopifyApiError extends Error {
  constructor(message) {
    super(message);
    this.name = 'ShopifyApiError';
  }
}

function shopifyConfig() {
  const domain = String(process.env.SHOPIFY_STORE_DOMAIN || '').trim().toLowerCase();
  const token = String(process.env.SHOPIFY_ADMIN_ACCESS_TOKEN || '').trim();
  const missing = [];

  if (!domain) missing.push('SHOPIFY_STORE_DOMAIN');
  else if (!SHOP_DOMAIN_RE.test(domain)) {
    throw new ShopifyConfigError('SHOPIFY_STORE_DOMAIN must be a *.myshopify.com hostname.');
  }
  const clientId=String(process.env.SHOPIFY_CLIENT_ID||'').trim();
  const clientSecret=String(process.env.SHOPIFY_CLIENT_SECRET||'').trim();
  if (!token && (!clientId || !clientSecret)) missing.push('SHOPIFY_ADMIN_ACCESS_TOKEN or SHOPIFY_CLIENT_ID and SHOPIFY_CLIENT_SECRET');
  if (missing.length) {
    throw new ShopifyConfigError('Shopify is not configured on the server.', missing);
  }

  return { domain, token, clientId, clientSecret };
}

export function shopifyConfigurationStatus() {
  try {
    const { domain } = shopifyConfig();
    return { configured: true, domain };
  } catch (error) {
    if (error instanceof ShopifyConfigError) {
      return { configured: false, missing: error.missing, error: error.message };
    }
    throw error;
  }
}

let cachedToken=null;
let tokenPromise=null;
async function accessToken(config){
  if(config.token)return config.token;
  if(cachedToken?.domain===config.domain && Date.now()<cachedToken.expiresAt-60000)return cachedToken.value;
  if(tokenPromise)return tokenPromise;
  tokenPromise=(async()=>{
    const response=await fetch(`https://${config.domain}/admin/oauth/access_token`,{
      method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
      body:new URLSearchParams({grant_type:'client_credentials',client_id:config.clientId,client_secret:config.clientSecret}),
      signal:AbortSignal.timeout(15000),cache:'no-store'
    });
    const data=await response.json().catch(()=>null);
    if(!response.ok || !data?.access_token || !Number.isFinite(Number(data.expires_in)) || Number(data.expires_in)<=60){
      throw new ShopifyApiError(`The Aigen Shopify app could not authenticate (HTTP ${response.status}). Check that the app is installed on this store.`);
    }
    cachedToken={domain:config.domain,value:data.access_token,expiresAt:Date.now()+Number(data.expires_in)*1000};
    return cachedToken.value;
  })();
  try{return await tokenPromise;}finally{tokenPromise=null;}
}

export async function adminGraphql(query, variables = {}) {
  const config=shopifyConfig();
  const domain=config.domain;
  const token=await accessToken(config);
  let response;
  try {
    response = await fetch(`https://${domain}/admin/api/${API_VERSION}/graphql.json`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-Shopify-Access-Token': token,
      },
      body: JSON.stringify({ query, variables }),
      signal: AbortSignal.timeout(15000),
      cache: 'no-store',
    });
  } catch (error) {
    throw new ShopifyApiError(`Shopify Admin API request failed: ${String(error?.message || error).slice(0, 180)}`);
  }

  let payload;
  try {
    payload = await response.json();
  } catch {
    throw new ShopifyApiError(`Shopify Admin API returned an unreadable response (HTTP ${response.status}).`);
  }

  if (!response.ok) {
    if (response.status === 401 || response.status === 403) {
      throw new ShopifyApiError(`Shopify rejected the credentials or required app permissions (HTTP ${response.status}).`);
    }
    throw new ShopifyApiError(`Shopify Admin API returned HTTP ${response.status}.`);
  }
  if (Array.isArray(payload.errors) && payload.errors.length) {
    throw new ShopifyApiError(payload.errors.map((item) => item.message).filter(Boolean).join('; ').slice(0, 500) || 'Shopify GraphQL request failed.');
  }
  if (!payload.data) throw new ShopifyApiError('Shopify Admin API response did not contain data.');
  return payload.data;
}

function throwUserErrors(errors, operation) {
  if (!Array.isArray(errors) || errors.length === 0) return;
  const messages = errors.map((item) => item.message).filter(Boolean);
  throw new Error(`${operation} failed: ${messages.join('; ') || 'Shopify rejected the request.'}`.slice(0, 700));
}

