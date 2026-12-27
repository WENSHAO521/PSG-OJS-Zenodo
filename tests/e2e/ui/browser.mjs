/**
 * @file plugins/generic/psgZenodo/tests/e2e/ui/browser.mjs
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Opens a page of a running OJS in jsdom, with all of OJS's own scripts, signed in as somebody.
 *   jsdom runs the scripts and the DOM. It draws nothing, so it says nothing about how a page looks.
 */
import {JSDOM, CookieJar, VirtualConsole} from 'jsdom';
const base = process.env.PSG_E2E_URL;
export async function open(journal, page, {user, pass, locale = 'en'}) {
  const jar = new CookieJar();
  const login = await JSDOM.fromURL(`${base}/index.php/${journal}/en/login`, {cookieJar: jar});
  const csrf = login.window.document.querySelector('[name=csrfToken]').value;
  const cookie = await jar.getCookieString(base);
  const r = await fetch(`${base}/index.php/${journal}/en/login/signIn`, {method:'POST', redirect:'manual', headers:{cookie,'content-type':'application/x-www-form-urlencoded'}, body:new URLSearchParams({csrfToken:csrf,username:user,password:pass})});
  for (const c of r.headers.getSetCookie()) await jar.setCookie(c, base);
  const errors = []; const vc = new VirtualConsole();
  vc.on('jsdomError', e => { if (!/Not implemented|parse CSS|Could not load (link|img)/i.test(e.message)) errors.push('page: '+(e.detail?.stack||e.cause?.stack||e.message).toString().slice(0,600)); });
  vc.on('error', (...a) => errors.push('console.error: '+a.map(x=>x?.stack||String(x)).join(' ').slice(0,500)));
  vc.on('warn', (...a) => { const m=a.map(String).join(' '); if (/psg/i.test(m)) errors.push('warn: '+m.slice(0,400)); });
  const dom = await JSDOM.fromURL(`${base}/index.php/${journal}/${locale}/${page}`, {cookieJar: jar, runScripts:'dangerously', resources:'usable', pretendToBeVisual:true, virtualConsole:vc,
    beforeParse(w){
      w.matchMedia ||= () => ({matches:false, addListener(){}, removeListener(){}, addEventListener(){}, removeEventListener(){}});
      for (const n of ['ResizeObserver','IntersectionObserver']) w[n] ||= class { observe(){} unobserve(){} disconnect(){} takeRecords(){return []} };
      w.fetch = async (u,o={}) => { const url=new URL(u,w.location.href).href; const h=new Headers(o.headers||{}); h.set('cookie',await jar.getCookieString(url)); const res=await fetch(url,{...o,signal:undefined,headers:h}); return res; };
      w.Headers=Headers; w.Response=Response; w.Request=Request; w.scrollTo=()=>{}; w.HTMLElement.prototype.scrollIntoView=()=>{};
      w.structuredClone ||= structuredClone; w.TextEncoder ||= TextEncoder; w.TextDecoder ||= TextDecoder;
      if (!w.HTMLDialogElement?.prototype.showModal) { w.HTMLElement.prototype.showModal=function(){this.open=true}; }
    }});
  const until = async (f, ms=15000) => { const t=Date.now(); for(;;){ let v; try{v=f()}catch{} if(v) return v; if(Date.now()-t>ms) throw new Error('timed out: '+f+'\n'+errors.slice(0,5).join('\n')+'\n'+[...dom.window.document.querySelectorAll('[role=dialog], .psgZenodo, .app__notifications, [role=status]')].map(e=>'> '+e.textContent.replace(/\s+/g,' ').trim().slice(0,1200)).join('\n')); await new Promise(r=>setTimeout(r,60)); } };
  return {dom, w:dom.window, d:dom.window.document, errors, until, text:(e=dom.window.document.body)=>e.textContent.replace(/\s+/g,' ').trim()};
}
