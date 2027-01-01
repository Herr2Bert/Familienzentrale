'use strict';
const V='@@VERSION@@';
const $=(s,e=document)=>e.querySelector(s),$$=(s,e=document)=>[...e.querySelectorAll(s)];
const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const LS={g(k){try{return JSON.parse(localStorage.getItem('fz-'+k))}catch{return null}},s(k,v){try{localStorage.setItem('fz-'+k,JSON.stringify(v))}catch{}},d(k){try{localStorage.removeItem('fz-'+k)}catch{}}};
const TAFEL=(location.hash.match(/tafel=([0-9a-f]{20,})/)||[])[1]||'';
let tok=TAFEL||LS.g('tok')||'';
if(location.protocol==='http:'&&/\.[a-z]{2,}$/.test(location.hostname))location.replace('https:'+location.href.slice(5));
const ORT=location.origin+location.pathname.replace(/index\.php$/,'');

/* ---------- Datum ---------- */
const TAGE=['Sonntag','Montag','Dienstag','Mittwoch','Donnerstag','Freitag','Samstag'],KT=['So','Mo','Di','Mi','Do','Fr','Sa'];
const MON=['Jänner','Februar','März','April','Mai','Juni','Juli','August','September','Oktober','November','Dezember'];
const zz=n=>String(n).padStart(2,'0');
const dt=s=>new Date(s+'T12:00:00Z'),iso=d=>d.toISOString().slice(0,10);
const plus=(s,n)=>{const d=dt(s);d.setUTCDate(d.getUTCDate()+n);return iso(d)};
const diff=(a,b)=>Math.round((dt(b)-dt(a))/864e5);
const wtag=s=>dt(s).getUTCDay();
const montag=s=>plus(s,-((wtag(s)+6)%7));
const jetzt=()=>{const d=new Date();return zz(d.getHours())+':'+zz(d.getMinutes())};
const heute=()=>{const d=new Date();return d.getFullYear()+'-'+zz(d.getMonth()+1)+'-'+zz(d.getDate())};
const tnr=s=>+s.slice(8),mnr=s=>+s.slice(5,7)-1;
const kurzD=s=>tnr(s)+'. '+MON[mnr(s)]+(s.slice(0,4)!==heute().slice(0,4)&&Math.abs(diff(heute(),s))>300?' '+s.slice(0,4):'');
const langD=s=>TAGE[wtag(s)]+', '+kurzD(s);
const naheD=s=>({0:'Heute',1:'Morgen'})[diff(heute(),s)]||TAGE[wtag(s)];
const monatstage=s=>new Date(Date.UTC(+s.slice(0,4),+s.slice(5,7),0)).getUTCDate();
const FT={};
function feiertage(j){
  if(FT[j])return FT[j];
  const a=j%19,b=j/100|0,k=j%100,h=(19*a+b-(b>>2)-((b-((b+8)/25|0)+1)/3|0)+15)%30,l=(32+2*(b%4)+2*(k>>2)-h-k%4)%7,m=(a+11*h+22*l)/451|0,s=h+l-7*m+114;
  const o=j+'-'+zz(s/31|0)+'-'+zz(s%31+1);
  return FT[j]={[j+'-01-01']:'Neujahr',[j+'-01-06']:'Heilige Drei Könige',[plus(o,1)]:'Ostermontag',[j+'-05-01']:'Staatsfeiertag',[plus(o,39)]:'Christi Himmelfahrt',[plus(o,50)]:'Pfingstmontag',[plus(o,60)]:'Fronleichnam',[j+'-08-15']:'Mariä Himmelfahrt',[j+'-10-26']:'Nationalfeiertag',[j+'-11-01']:'Allerheiligen',[j+'-12-08']:'Mariä Empfängnis',[j+'-12-25']:'Christtag',[j+'-12-26']:'Stefanitag'};
}
const feiertag=s=>feiertage(+s.slice(0,4))[s]||'';

/* ---------- Daten und Abgleich ---------- */
const SAMML=['pers','term','eink','essen','aufg','reise','pack','vorl','muell','ausg','opt'];
const norm=d=>{for(const c of SAMML)if(!d[c]||Array.isArray(d[c]))d[c]={};return d};
let srv=norm(LS.g('d')||{}),q=LS.g('q')||[],D=norm({}),geladen=!!srv.rev,offline=false,laeuft=false,nochmal=false,memo={};
function anwenden(d,o){
  if(o.del){delete d[o.c][o.id];return}
  if(!d[o.c][o.id]&&!o.neu)return;
  const x=d[o.c][o.id]=d[o.c][o.id]||{};
  for(const[k,v]of Object.entries(o.set||{})){
    const[a,b]=k.split('.');
    if(b){if(!x[a]||Array.isArray(x[a])||typeof x[a]!=='object')x[a]={};if(v===null)delete x[a][b];else x[a][b]=v;if(!Object.keys(x[a]).length)delete x[a]}
    else if(v===null)delete x[k];else x[k]=v;
  }
}
function bauen(){D=JSON.parse(JSON.stringify(srv));for(const o of q)anwenden(D,o);memo={}}
function tu(...ops){
  ops=ops.flat();if(!ops.length)return;
  q.push(...JSON.parse(JSON.stringify(ops)));LS.s('q',q);bauen();zeig();sync();
}
const neuId=c=>c[0]+Date.now().toString(36)+Math.random().toString(36).slice(2,7);
async function api(was,daten={},lang=15){
  const st=new AbortController(),t=setTimeout(()=>st.abort(),lang*1000);
  let r;
  try{r=await fetch('./?api='+was,{method:'POST',cache:'no-store',credentials:'omit',headers:{'Content-Type':'application/json','X-Familie':tok},body:JSON.stringify(daten),signal:st.signal})}
  catch(e){throw Object.assign(new Error('Keine Verbindung zum Server.'),{netz:1})}
  finally{clearTimeout(t)}
  let j;try{j=await r.json()}catch{throw Object.assign(new Error('Der Server antwortet nicht richtig (Code '+r.status+'). Läuft PHP in diesem Ordner?'),{netz:r.ok||r.status>=500})}
  if(!r.ok)throw Object.assign(new Error(j.fehler||'Fehler '+r.status),{code:r.status});
  return j;
}
async function sync(){
  if(!tok)return;
  if(laeuft){nochmal=true;return}
  laeuft=true;const n=Math.min(q.length,400);
  try{
    const r=await api('sync',{rev:srv.rev||0,ops:q.slice(0,n)});
    if(n){if(q.slice(0,n).some(o=>o.c==='term'||o.c==='pers'))externBald();q.splice(0,n);LS.s('q',q)}
    const war=offline;offline=false;
    if(r.d){srv=norm(r.d);LS.s('d',srv);}
    if(r.d||n||!geladen){geladen=true;bauen();zeig()}else if(war)stand();
    if(r.erst&&r.v===V&&!q.length)ersterSkitag();
    if(r.v&&r.v!==V&&!$('dialog[open]')&&!q.length&&Date.now()-(+LS.g('neu')||0)>6e5){LS.s('neu',Date.now());location.reload();return}
    if(q.length)nochmal=true;
  }catch(e){
    if(e.code===401){laeuft=false;if(TAFEL)return tuerTafel();tok='';LS.d('tok');return tuer()}
    offline=true;stand();if(!e.netz&&e.code)toast(e.message);
  }
  laeuft=false;if(nochmal){nochmal=false;if(!offline)sync()}
}
function stand(){const s=$('#stand');if(s)s.textContent=offline?(q.length?'Offline, wird später gespeichert':'Offline'):''}

/* ---------- Personen ---------- */
const FARBEN=['#f4897b','#f9b26e','#f7c948','#b9d968','#8fd3b6','#5fbfc4','#8ec5ee','#c3a6e8','#f5a9cb','#b9c6d2'];
const alleP=()=>Object.entries(D.pers).map(([id,p])=>({id,...p})).sort((a,b)=>(a.o||0)-(b.o||0));
const leute=()=>alleP().filter(p=>!p.weg);
const pname=x=>D.pers[x]?.n??x,pfarbe=x=>D.pers[x]?.f||'#b9c6d2';
const marke=x=>`<span class="marke" style="--f:${esc(pfarbe(x))}">${esc(pname(x))}</span>`;
/* Wer: leer heißt alle. Sind alle einzeln ausgewählt, ist das dasselbe. */
const wer=p=>{const L=(p||[]).filter(x=>D.pers[x]);return !L.length||L.length>1&&leute().every(x=>L.includes(x.id))?[]:L};
/* Aus der gewählten Farbe eine kräftige für Kante und Punkt und eine blasse für die Fläche */
const stark=c=>{
  if(!/^#[0-9a-f]{6}$/i.test(c||''))return'var(--tinte)';
  const[r,g,b]=[1,3,5].map(i=>parseInt(c.slice(i,i+2),16)/255),x=Math.max(r,g,b),n=Math.min(r,g,b),d=x-n,l=(x+n)/2;
  const h=!d?0:x===r?((g-b)/d+6)%6:x===g?(b-r)/d+2:(r-g)/d+4,t=d?d/(1-Math.abs(2*l-1)):0;
  return`hsl(${Math.round(h*60)},${Math.round(t<.3?t*100:Math.min(1,t*1.12)*100)}%,${Math.round(Math.max(.38,l-.16)*100)}%)`};
const blass=c=>/^#[0-9a-f]{6}$/i.test(c||'')?`linear-gradient(${c}70,${c}70),var(--flaeche)`:'var(--druck)';
const farbe=p=>{let L=wer(p);if(filter&&L.includes(filter))L=[filter,...L.filter(x=>x!==filter)];const F=L.map(x=>stark(pfarbe(x))),n=F.length;
  return`--k:${n<2?F[0]||stark(''):`linear-gradient(${F.map((c,i)=>`${c} ${i*100/n}% ${(i+1)*100/n}%`).join(',')})`};--b:${blass(L[0]?pfarbe(L[0]):'')}`};
const punkte=(p,max=9)=>{const L=wer(p),n=L.length?L.map(pname).join(', '):'Alle';return`<span class="pkte" role="img" aria-label="${esc(n)}" title="${esc(n)}">${(L.length?L.slice(0,max):['']).map(x=>`<i style="--f:${stark(x?pfarbe(x):'')}"></i>`).join('')}${L.length>max?'+':''}</span>`};
const marken=p=>p?.length?`<span class="marken">${p.map(marke).join('')}</span>`:'';

/* ---------- Kalenderlogik (gleich wie am Server) ---------- */
const ferienL=()=>memo.ferien||(memo.ferien=Object.values(D.term).filter(e=>e.art==='ferien'));
const frei=s=>!!feiertag(s)||ferienL().some(f=>s>=f.d&&s<=(f.bis||f.d));
function beginnt(e,s){
  if(!e.d||s<e.d)return false;
  if(!e.w)return s===e.d;
  if(e.wbis&&s>e.wbis||e.ex?.[s])return false;
  if(e.w==='woche'||e.w==='woche2'){
    if(!(e.wt?.length?e.wt:[wtag(e.d)]).includes(wtag(s)))return false;
    if(e.w==='woche2'&&diff(montag(e.d),montag(s))/7%2)return false;
  }else if(e.w==='monat'||e.w==='jahr'){
    if(e.w==='jahr'&&s.slice(5,7)!==e.d.slice(5,7))return false;
    if(tnr(s)!==Math.min(tnr(e.d),monatstage(s)))return false;
  }else if(e.w!=='tag')return false;
  return !(e.ff&&frei(s));
}
/* Termine aus Google Kalender: kommen vom Server. ext.w: Es wird auch nach Google geschrieben */
let ext=LS.g('ext')||{e:{}},extAm=0;
let extT=0,extN=0;
function extNimm(r){
  if(r.e||!!r.w!==!!ext.w){ext=r.e?r:{...ext,w:r.w};LS.s('ext',ext);memo={};zeig()}
  if(r.d)sync();
  if(r.warte&&extN++<8){clearTimeout(extT);extT=setTimeout(()=>extern(1),3000)}else if(!r.warte)extN=0;
}
async function extern(sofort){
  if(!tok||!geladen||offline)return;extAm=Date.now();
  try{extNimm(await api('extern',{rev:ext.rev||'',...(sofort?{jetzt:1}:{})},90))}catch{}
}
/* Nach eigenen Änderungen gleich mit Google abgleichen, mehrere auf einmal */
const externBald=()=>{if(ext.w){clearTimeout(extT);extN=0;extT=setTimeout(()=>extern(1),1200)}};
function extTage(){
  if(memo.ext)return memo.ext;const m={};
  for(const[id,e]of Object.entries(ext.e||{})){const l=e.bis?Math.min(diff(e.d,e.bis),400):0;for(let k=0;k<=l;k++){const t=plus(e.d,k);(m[t]=m[t]||[]).push({id,e,s:e.d,t,k,l})}}
  return memo.ext=m;
}
function tag(s){
  const k='t'+s;if(memo[k])return memo[k];
  const r=[...(extTage()[s]||[])];
  for(const[id,e]of Object.entries(D.term)){
    const l=e.bis?Math.max(0,diff(e.d,e.bis)):0;
    if(!e.w){if(s>=e.d&&s<=plus(e.d,l))r.push({id,e,s:e.d,t:s,k:diff(e.d,s),l})}
    else for(let i=0;i<=Math.min(l,60);i++)if(beginnt(e,plus(s,-i))){r.push({id,e,s:plus(s,-i),t:s,k:i,l});break}
  }
  const z=o=>o.e.art==='ferien'?'0':o.e.art==='geb'?'1':!o.e.von||o.k?'2':'3'+o.e.von;
  return memo[k]=r.sort((a,b)=>z(a)<z(b)?-1:z(a)>z(b)?1:(a.e.t||'').localeCompare(b.e.t||'','de'));
}
const titel=o=>o.e.art==='geb'?(o.e.t||'')+(o.e.gj?' wird '+(+o.s.slice(0,4)-o.e.gj):' hat Geburtstag'):o.e.t||'Termin';
const zeit=o=>!o.e.von?'':o.l&&o.k?(o.k===o.l&&o.e.ende?'bis '+o.e.ende:''):o.e.von;
const vorbei=o=>o.t===heute()&&o.e.von&&(!o.l||o.k===o.l)&&(o.e.ende&&(o.l||o.e.ende>o.e.von)?o.e.ende:plusStd(o.e.von))<jetzt();
const plusStd=t=>+t.slice(0,2)>22?'23:59':zz(+t.slice(0,2)+1)+t.slice(2);
const fahrer=(o,k)=>o.e.f?.[o.s]?.[k]??o.e[k]??'';
const passt=p=>!filter||!p?.length||p.includes(filter);

/* Müllabfuhr: iv = alle so viele Wochen ab d, x = zusätzliche Tage, ex = ausgefallene, raus = steht schon draußen */
const MART=[['Restmüll','#6b7683'],['Altpapier','#e0604f'],['Gelber Sack','#f2c02e'],['Biomüll','#9a6a3c'],['Altglas','#4f9d6b'],['Metall','#5b8fc4']];
const mFarbe=t=>(MART.find((_,i)=>[/rest|haus/i,/papier|karton/i,/gelb|plastik|leicht|lvp/i,/bio|grün|garten/i,/glas/i,/metall|dosen|alt(eisen|metall)/i][i].test(t))||MART[0])[1];
const holt=(m,s)=>!!m.x?.[s]||!!m.iv&&!!m.d&&s>=m.d&&diff(m.d,s)%(7*m.iv)===0&&!m.ex?.[s];
const muellAm=s=>{const k='m'+s;return memo[k]||(memo[k]=Object.entries(D.muell).filter(([,m])=>holt(m,s)).sort((a,b)=>a[1].t.localeCompare(b[1].t,'de')))};
const mTage=(m,n,ab=heute())=>{const r=[];for(let i=0;i<400&&r.length<n;i++){const s=plus(ab,i);if(holt(m,s))r.push(s)}return r};
const mNamen=L=>L.map(([,m])=>m.t).join(', ');
/* Countdown: Urlaube und Termine mit Haken, der nächste zuerst */
function countdown(){
  const h=heute(),r=reisen().filter(([,x])=>x.d&&x.d>=h&&diff(h,x.d)<=150).map(([id,x])=>({n:diff(h,x.d),t:rTitel(x),a:'reise',id,s:''}));
  for(const[id,e]of Object.entries(D.term)){if(!e.cd)continue;for(let i=0;i<=400;i++){const s=plus(h,i);if(beginnt(e,s)){r.push({n:i,t:titel({e,s}),a:'term',id,s});break}if(!e.w&&s>e.d)break}}
  return r.sort((a,b)=>a.n-b.n).slice(0,4);
}

/* ---------- Bausteine ---------- */
const tonne=f=>`<svg class="tn" viewBox="0 0 24 24" aria-hidden="true" style="color:${esc(f)}"><path d="M5.200 8.500h13.600l-1.300 12a1.500 1.500 0 0 1-1.500 1.300H8a1.500 1.500 0 0 1-1.500-1.300zM3.500 4.800h17v2.400h-17zM9 2.500h6v1.500H9z"/></svg>`;
const mKachel=s=>{const L=muellAm(s);return L.length?`<button class="kachel mk" data-a="muell" data-id="${L[0][0]}" aria-label="Müllabfuhr: ${esc(mNamen(L))}">${L.map(([,m])=>tonne(m.f)).join('')}<span>${esc(mNamen(L))}</span></button>`:''};
/* Am Vortag ab Mittag und am Abholtag bis Mittag, bis jemand „Ist draußen“ tippt */
const mDran=()=>{const s=jetzt()>='12:00'?plus(heute(),1):heute();return{s,L:muellAm(s).filter(([,m])=>!m.raus?.[s])}};
const mHinweis=()=>{const{s,L}=mDran();return!L.length?'':`<div class="muell"><div class="ts">${L.map(([,m])=>tonne(m.f)).join('')}</div><div class="mt1"><b>${s===heute()?'Heute wird abgeholt':'Heute rausstellen'}</b><span>${esc(mNamen(L))}</span></div><button class="kn" data-a="raus" data-s="${s}">Ist draußen</button></div>`};
const zCount=()=>{const C=countdown();return C.length?`<div class="cds">${C.map(c=>`<button class="cd" data-a="${c.a}" data-id="${c.id}" data-s="${c.s}">${c.n>1?`<b>${c.n}</b><span>Tage<br>`:`<b>${c.n?'Morgen':'Heute'}</b><span>`}${esc(c.t).replace(/ wird (\d+)$/,' wird&nbsp;$1')}</span></button>`).join('')}</div>`:''};
const I={bon:'<path d="M6 3.500h12v17l-2.400-1.600L13.200 20.500 12 19.700l-1.200.8-2.400-1.600L6 20.500z"/><path d="M9 8h6M9 11.500h6M9 15h3.500"/>',reise:'<rect x="3.5" y="8" width="17" height="12" rx="2"/><path d="M9 8V5.500A1.500 1.500 0 0 1 10.500 4h3A1.500 1.500 0 0 1 15 5.500V8M8 8v12M16 8v12"/>',heute:'<path d="M4 11 12 4l8 7v9h-5.5v-6h-5v6H4z"/>',kal:'<rect x="3.5" y="5" width="17" height="15.5" rx="2"/><path d="M3.5 10h17M8 2.8v4M16 2.8v4"/>',eink:'<path d="M3 9h18l-2 11H5zM8 9l3.5-6M16 9l-3.500-6"/>',essen:'<path d="M3 11h18a9 9 0 0 1-18 0zM8 7c0-2 1.500-2 1.500-4M13 7c0-2 1.500-2 1.500-4"/>',aufg:'<path d="m4 6 1.500 1.500L8.500 4.500M4 13l1.500 1.500 3-3M4 20l1.500 1.500 3-3M12 6.500h8M12 13.500h8M12 20.500h8"/>',
 mehr:'<path d="M4 7h9M19 7h1M4 17h1M11 17h9"/><circle cx="16" cy="7" r="2.600"/><circle cx="8" cy="17" r="2.600"/>',plus:'<path d="M12 5v14M5 12h14"/>',zu:'<path d="m6 6 12 12M18 6 6 18"/>',ok:'<path d="m5 12.500 4.500 4.500L19 7.500"/>',vor:'<path d="m9 5 7 7-7 7"/>',rueck:'<path d="m15 5-7 7 7 7"/>',wdh:'<path d="M19.500 12a7.500 7.500 0 1 1-2.300-5.400M19.500 3.500v4h-4"/>',torte:'<path d="M4 20h16v-7a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2zM4 15.500c2 1.600 3.300 1.600 5.300 0 2 1.600 3.400 1.600 5.400 0 2 1.600 3.300 1.600 5.300 0M12 11V7.500M12 4.500v.01"/>',punkte:'<path d="M5 12h.01M12 12h.01M19 12h.01" stroke-width="3.500"/>'};
const ic=n=>`<svg class="i" viewBox="0 0 24 24" aria-hidden="true">${I[n]}</svg>`;
const zeichen=o=>o.e.art==='geb'?ic('torte'):o.e.w?ic('wdh'):'';
const zTermin=o=>`<button class="zeile karte${vorbei(o)?' vorbei':''}" style="${farbe(o.e.p)}" data-a="term" data-id="${o.id}" data-s="${o.s}"><span class="zeit">${esc(zeit(o))||'<small>ganzer Tag</small>'}${o.e.ende&&o.e.von&&!o.l?`<small>${esc(o.e.ende)}</small>`:''}</span><span class="txt">${esc(titel(o))}${zeichen(o)}${o.e.ort?`<br><small>${esc(o.e.ort)}</small>`:''}</span>${sicht==='kal'?punkte(o.e.p):o.e.art==='geb'?'':wer(o.e.p).length?marken(wer(o.e.p)):'<span class="marken"><span class="marke alle">Alle</span></span>'}</button>`;
const tagInfo=s=>[...new Set([feiertag(s),...tag(s).filter(o=>o.e.art==='ferien').map(o=>o.e.t)])].filter(Boolean).join(', ');
const termine=s=>tag(s).filter(o=>o.e.art!=='ferien'&&passt(o.e.p));
const fahrten=s=>tag(s).filter(o=>o.e.fahrt&&!o.k&&passt(o.e.p));
function zFahrt(o){
  const b=(k,w)=>{const x=fahrer(o,k);return`<button data-a="fahrer" data-id="${o.id}" data-s="${o.s}" data-k="${k}" class="${x?'':'offen'}" style="--f:${esc(D.pers[x]?pfarbe(x):'#b9c6d2')}"><small>${w}</small>${x?esc(pname(x)):'Noch offen'}</button>`};
  return`<div class="fahrt"><div class="oben"><div><b>${esc(o.e.t)}</b><br><small class="leise">${esc([o.e.von&&(o.e.ende?o.e.von+' bis '+o.e.ende:o.e.von),o.e.ort].filter(Boolean).join(', '))}</small></div>${marken(o.e.p)}</div><div class="fahrer">${b('b','Bringt')}${b('h','Holt ab')}</div></div>`;
}
const erledigt=(a,s)=>a.w?!!a.e?.[s]:!!a.fertig;
const aufgSort=(a,b)=>(erledigt(a[1],a[2])-erledigt(b[1],b[2]))||((a[1].von||'99')<(b[1].von||'99')?-1:(a[1].von||'99')>(b[1].von||'99')?1:(a[1].t||'').localeCompare(b[1].t||'','de'));
// Was an einem Tag zu tun ist. Liegengebliebenes rutscht auf heute.
const aufgAm=s=>{const h=heute();return Object.entries(D.aufg).filter(([,a])=>a.w?beginnt(a,s):a.d&&(a.fertig?(s===h?a.fertig===h&&a.d<=h||a.d===h:a.d===s&&a.d!==h):a.d===s&&s>=h||s===h&&a.d<h)).map(([id,a])=>[id,a,s]).sort(aufgSort)};
const aufgF=s=>aufgAm(s).filter(([,a])=>passt(a.p));
const ohneTag=()=>Object.entries(D.aufg).filter(([,a])=>!a.w&&!a.d&&passt(a.p)&&(!a.fertig||a.fertig===heute())).map(([id,a])=>[id,a,heute()]).sort(aufgSort);
function zAufg(id,a,s){
  const an=erledigt(a,s),sp=!a.w&&!an&&a.d&&a.d<heute(),plan=!a.w&&!a.d&&!an;
  const u=[a.von&&!sp?a.von+' Uhr':'',a.w?wieOft(a):sp?'war geplant: '+kurzD(a.d):a.d&&a.d!==s&&!an?langD(a.d):'',a.notiz].filter(Boolean).join(', ');
  return`<div class="zeile karte auf ${an?'an':''}" style="${farbe(a.p)}" ${a.w||an?'':`draggable="true" data-zieh="${id}"`}><button class="haken" data-a="haken" data-id="${id}" data-s="${s}" aria-pressed="${an}" aria-label="${esc(a.t)} erledigt">${ic('ok')}</button><button class="txt" data-a="aufg" data-id="${id}">${esc(a.t)}${u?`<br><small class="${sp?'spaet':''}">${esc(u)}</small>`:''}${plan&&a.p?.length?`<span class="marken links">${a.p.map(marke).join('')}</span>`:''}</button>${plan?`<button class="kn klein" data-a="planen" data-id="${id}">Einplanen</button>`:(sicht==='kal'?punkte(a.p):marken(wer(a.p)))+(sp?`<button class="rund neben" data-a="planen" data-id="${id}" aria-label="${esc(a.t)} neu einplanen">${ic('kal')}</button>`:'')}</div>`;
}
const wieOft=e=>{const t=(e.wt?.length?e.wt:[wtag(e.d)]).slice().sort((a,b)=>(a+6)%7-(b+6)%7),n=t.length===1?TAGE[t[0]]:t.map(x=>KT[x]).join(', ');
  return({tag:'jeden Tag',woche:t.length===7?'jeden Tag':t.length===5&&!t.includes(0)&&!t.includes(6)?'Montag bis Freitag':t.length===1?'jeden '+n:'jede Woche '+n,woche2:'alle zwei Wochen, '+n,monat:'jeden Monat am '+tnr(e.d)+'.',jahr:'jedes Jahr'})[e.w]||''};
const slot=(s,k)=>D.essen[s.replace(/^/,'e')+'-'+k];
const zEssen=(s,k,w)=>{const m=slot(s,k);return`<button class="zeile" data-a="essen" data-s="${s}" data-k="${k}"><span class="leise" style="width:58px;flex:none">${w}</span><span class="txt${m?'':' leise'}">${m?esc(m.t):'Noch nichts geplant'}</span></button>`};

/* ---------- Ansichten ---------- */
let sicht='heute',filter='',kalArt=LS.g('kalArt')||'planer',ab=heute(),mAb=heute().slice(0,7)+'-01',mTag=heute(),eAb=heute(),breit=innerWidth>=900;
const NAV=[['heute','Heute','heute'],['kal','Kalender','kal'],['eink','Einkauf','eink'],['essen','Essen','essen'],['aufg','Aufgaben','aufg'],['reise','Urlaub','reise']];
const filterL=()=>`<div class="filter" role="group" aria-label="Wessen Termine zeigen">${[{id:'',n:'Alle'},...leute()].map(p=>`<button data-a="filter" data-id="${p.id}" aria-pressed="${filter===p.id}" style="--k:${stark(p.f)};--b:${blass(p.f)}"><i></i>${esc(p.n)}</button>`).join('')}</div>`;
const S={};
S.heute=()=>{
  const h=heute(),m=plus(h,1),t=termine(h),tm=termine(m),f=fahrten(h).filter(o=>!vorbei(o)),fm=fahrten(m);
  const a=aufgAm(h),am=aufgAm(m);
  const neuT=`<button class="kn klein" data-a="neuT" data-s="${h}">${ic('plus')}Termin</button>`;
  const links=`<div class="datum"><div class="schild"><b>${tnr(h)}</b><span>${MON[mnr(h)]}</span></div><div><h1>${TAGE[wtag(h)]}</h1><div class="leise">${esc(tagInfo(h))}</div><div class="uhr" id="uhr">${jetzt()}</div></div></div>
  ${mHinweis()}${zCount()}<button class="kn klein tbl" data-a="tageAuf">Alle Tage bis … ansehen</button>
  <section><div class="kopfz"><h2>Heute</h2>${neuT}</div><div class="liste">${t.map(zTermin).join('')||'<div class="leer">Heute steht nichts im Kalender.</div>'}</div></section>
  ${f.length?`<section><div class="kopfz"><h2>Bringen und holen</h2></div><div class="liste">${f.map(zFahrt).join('')}</div></section>`:''}
  ${baldReisen().length?`<section><div class="kopfz"><h2>Urlaub</h2></div><div class="liste">${baldReisen().map(zReise).join('')}</div></section>`:''}
  <section><div class="kopfz"><h2>Essen</h2></div><div class="liste">${zEssen(h,'m','Mittag')}${zEssen(h,'a','Abend')}</div></section>
  <section><div class="kopfz"><h2>Aufgaben</h2><button class="kn klein" data-a="aufg" data-s="${h}">${ic('plus')}Aufgabe</button></div><div class="liste">${a.map(x=>zAufg(...x)).join('')||'<div class="leer">Für heute ist nichts eingeplant.</div>'}</div></section>
  ${fm.length?`<section><div class="kopfz"><h2>Morgen bringen und holen</h2></div><div class="liste">${fm.map(zFahrt).join('')}</div></section>`:''}`;
  if(breit)return`<div class="tafel"><div>${links}</div>${wochenliste(h)}</div>`;
  return links+`<section><div class="kopfz"><h2>Morgen</h2></div><div class="liste">${tm.map(zTermin).join('')+am.map(x=>zAufg(...x)).join('')||'<div class="leer">Morgen ist noch frei.</div>'}</div></section>`;
};
/* Die nächsten sieben Tage als Liste: jeder Termin steht einmal da, die Farbe zeigt, für wen */
const kachel=o=>`<button class="kachel${vorbei(o)?' vorbei':''}" style="${farbe(o.e.p)}" data-a="term" data-id="${o.id}" data-s="${o.s}">${zeit(o)?`<b>${esc(zeit(o))}</b>`:''}<span>${esc(titel(o))}${zeichen(o)}</span>${punkte(o.e.p)}</button>`;
const kachelA=([id,a,s])=>{const an=erledigt(a,s);return`<div class="kachel auf${an?' an':''}" style="${farbe(a.p)}"><button class="haken" data-a="haken" data-id="${id}" data-s="${s}" aria-pressed="${an}" aria-label="${esc(a.t)} erledigt">${ic('ok')}</button><button class="txt" data-a="aufg" data-id="${id}">${a.von?`<b>${esc(a.von)}</b> `:''}${esc(a.t)}</button>${punkte(a.p)}</div>`};
function wochenliste(s0){
  let r='';
  for(let i=0;i<7;i++){
    const s=plus(s0,i),w=wtag(s),ft=feiertag(s),K=termine(s).map(kachel).join('')+aufgF(s).map(kachelA).join(''),fe=tag(s).filter(o=>o.e.art==='ferien'&&(!i||o.s===s)).map(o=>o.e.t+(o.e.bis?' bis '+kurzD(o.e.bis):''));
    r+=`<div class="wz${s===heute()?' heute':''}${!w||w===6||ft?' we':''}"><button class="wt2" data-a="neuT" data-s="${s}" aria-label="Termin am ${langD(s)} eintragen"><b>${KT[w]}</b><span>${tnr(s)}</span></button><div class="wk" data-a="neuT" data-s="${s}">${ft||fe.length?`<div class="frei2">${esc([ft,...fe].filter(Boolean).join(', '))}</div>`:''}${K}${filter?'':mKachel(s)}</div></div>`;
  }
  return`<div class="woche">${r}<div class="legende">${leute().map(p=>`<span><i style="--f:${stark(p.f)}"></i>${esc(p.n)}</span>`).join('')}<span><i style="--f:${stark('')}"></i>Alle</span></div></div>`;
}
/* Woche als Zeitraster: Tage nebeneinander, oben Ganztägiges und Aufgaben, darunter die Stunden */
const min=t=>+t.slice(0,2)*60+ +t.slice(3,5);
function raster(s0){
  const B={},T=[],Z=[];let h0=8,h1=19;
  for(let i=0;i<7;i++){
    const s=plus(s0,i);T[i]=[];
    for(const o of tag(s).filter(o=>passt(o.e.p))){
      if(o.e.von&&!o.l&&o.e.art!=='ferien'&&o.e.art!=='geb'){
        const v=min(o.e.von),e=o.e.ende?min(o.e.ende):0,b=e>v?e:o.e.ende?1440:Math.min(1440,v+60);
        T[i].push({o,v,b:Math.max(b,Math.min(1440,v+30))});h0=Math.min(h0,Math.floor(v/60));h1=Math.max(h1,Math.ceil(b/60));
      }else{const k=o.id+o.s;if(B[k])B[k].n++;else Z.push(B[k]={o,i,n:1})}
    }
    for(const a of aufgF(s))Z.push({a,i,n:1});
    if(!filter&&muellAm(s).length)Z.push({m:mKachel(s),i,n:1});
  }
  // Ganztägiges in möglichst wenige Zeilen legen, Langes zuerst
  const voll=[];Z.sort((x,y)=>(x.o?.e.art==='ferien'?0:x.m?3:x.a?2:1)-(y.o?.e.art==='ferien'?0:y.m?3:y.a?2:1)||x.i-y.i||y.n-x.n);
  const band=Z.map(z=>{let r=0;while(voll[r]?.slice(z.i,z.i+z.n).some(Boolean))r++;voll[r]=voll[r]||Array(7).fill(0);voll[r].fill(1,z.i,z.i+z.n);
    const w=`grid-column:${z.i+2}/span ${z.n};grid-row:${r+2}`;
    return z.m?z.m.replace('class=',`style="${w}" class=`):z.a?kachelA(z.a).replace('style="',`style="${w};`):z.o.e.art==='ferien'?`<button class="ferien2" style="${w}" data-a="term" data-id="${z.o.id}" data-s="${z.o.s}">${esc(z.o.e.t)}</button>`:kachel(z.o).replace('style="',`style="${w};`)}).join('');
  const N=h1-h0,pz=x=>((x-h0*60)/(N*60)*100).toFixed(3)+'%';
  const tage=T.map((L,i)=>{
    const s=plus(s0,i);L.sort((a,b)=>a.v-b.v||b.b-a.b);
    // Gleichzeitiges nebeneinander, höchstens drei Spalten
    let G=[],ende=-1,r='';const fertig=()=>{if(!G.length)return;const n=Math.max(...G.map(x=>x.sp))+1,m=Math.min(n,3);
      const zu=n>3?G.filter(x=>x.sp>1):[];
      for(const x of G){if(zu.includes(x))continue;const o=x.o;r+=`<button class="blk${m>1?' eng':''}${x.b-x.v<50?' kurz':''}${vorbei(o)?' vorbei':''}" style="${farbe(o.e.p)};top:${pz(x.v)};height:calc(${((x.b-x.v)/(N*60)*100).toFixed(3)}% - 2px);left:${x.sp*100/m}%;width:calc(${100/m}% - 3px)" data-a="term" data-id="${o.id}" data-s="${o.s}"><b>${esc(titel(o))}</b><small>${esc(o.e.von+(o.e.ende&&m<2&&x.b-x.v>=50?' bis '+o.e.ende:''))}</small>${o.e.fahrt&&m<2&&x.b-x.v>=100?`<small>Bringt: ${esc(pname(fahrer(o,'b'))||'offen')}</small><small>Holt: ${esc(pname(fahrer(o,'h'))||'offen')}</small>`:''}${wer(o.e.p).length===1?'':punkte(o.e.p)}</button>`}
      if(zu.length)r+=`<button class="blk mehr2" style="top:${pz(zu[0].v)};height:34px;left:66.7%;width:calc(33.300% - 3px)" data-a="tagAuf" data-s="${s}" aria-label="${zu.length} weitere Termine am ${langD(s)}">+${zu.length}</button>`;G=[]};
    for(const x of L){if(x.v>=ende){fertig();ende=-1}const bel=new Set(G.filter(y=>y.b>x.v).map(y=>y.sp));x.sp=0;while(bel.has(x.sp))x.sp++;G.push(x);ende=Math.max(ende,x.b)}fertig();
    let st='';for(let h=h0;h<h1;h++)st+=`<div data-a="neuT" data-s="${s}" data-v="${zz(h)}:00"></div>`;
    return`<div class="rt${s===heute()?' heute':''}">${st}${r}${s===heute()?`<div class="jetzt" data-h0="${h0}" data-n="${N}"></div>`:''}</div>`}).join('');
  let kopf='<div class="rl"></div>',std='';
  for(let i=0;i<7;i++){const s=plus(s0,i),w=wtag(s),ft=feiertag(s);kopf+=`<button class="rk2${s===heute()?' heute':''}${!w||w===6||ft?' we':''}" data-a="neuT" data-s="${s}" aria-label="Termin am ${langD(s)} eintragen"><span>${KT[w]}</span><b>${tnr(s)}</b>${ft?`<small>${esc(ft)}</small>`:''}</button>`}
  for(let h=h0;h<h1;h++)std+=`<div>${h}</div>`;
  return`<div class="raster" style="--n:${N}"><div class="rb">${kopf}${band}</div><div class="rs"><div class="rstd" aria-hidden="true">${std}</div>${tage}</div></div>`;
}
/* Solange die Einkaufsliste offen ist, bleibt das Display an. Der Browser gibt die Sperre selbst frei, wenn die App in den Hintergrund geht. */
let wachS=null,wachL=0;
async function wach(){
  const soll=sicht==='eink'&&eTeil==='liste'&&!!tok&&!document.hidden;
  if(!soll){const w=wachS;wachS=null;w?.release().catch(()=>{});return}
  if(wachS&&!wachS.released||wachL||!navigator.wakeLock)return;
  wachL=1;try{wachS=await navigator.wakeLock.request('screen')}catch{}wachL=0;
  if(sicht!=='eink'||document.hidden)wach();
}
document.addEventListener('visibilitychange',wach);document.addEventListener('click',()=>{if(sicht==='eink')wach()});
const jetztLinie=()=>{const j=$('.jetzt');if(!j)return;const p=(min(jetzt())/60-j.dataset.h0)/j.dataset.n*100;j.hidden=p<0||p>100;j.style.top=p+'%'};
const kalTitel=()=>kalArt==='monat'?MON[mnr(mAb)]+' '+mAb.slice(0,4):kalArt==='fahrt'?'Bringen und holen':kalArt==='tage'?'Tage bis …':tnr(ab)+'. '+(mnr(ab)!==mnr(plus(ab,6))?MON[mnr(ab)].slice(0,3)+'. ':'')+'bis '+tnr(plus(ab,6))+'. '+MON[mnr(plus(ab,6))];
const kalWeg=()=>kalArt==='monat'?mAb.slice(0,7)!==heute().slice(0,7):kalArt==='planer'&&ab!==heute();
S.kal=()=>{
  const reiter=`<div class="reiter">${[['planer','Woche'],['monat','Monat'],['fahrt','Fahrten'],['tage','Tage bis']].map(([k,t])=>`<button data-a="kalArt" data-k="${k}" aria-pressed="${kalArt===k}">${t}</button>`).join('')}</div>`;
  const dat=kalArt==='monat'?mTag:heute(),neu=breit?`<button class="kn haupt" data-a="neuT" data-s="${dat}">${ic('plus')}Termin</button>`:'',schweb=breit||kalArt==='tage'?'':`<button class="schweb" data-a="neuT" data-s="${dat}" aria-label="Neuer Termin">${ic('plus')}</button>`;
  const pf=kalArt==='fahrt'||kalArt==='tage'?'':`<span class="pf"><button class="rund" data-a="blatt" data-n="-1" aria-label="Zurück">${ic('rueck')}</button><button class="rund" data-a="blatt" data-n="1" aria-label="Weiter">${ic('vor')}</button></span>`;
  const leiste=`<div class="leiste kl">${breit?`<div class="kt"><h1>${kalTitel()}</h1>${pf}${kalWeg()?'<button class="kn klein" data-a="blatt" data-n="0">Heute</button>':''}</div>`:''}${reiter}${breit?neu:pf}</div>${kalArt==='tage'?'':filterL()}${schweb}`;
  if(kalArt==='tage')return leiste+tageAnsicht();
  if(kalArt==='fahrt'){
    let r='',n=0;
    for(let i=0;i<14;i++){const s=plus(heute(),i),f=fahrten(s);if(f.length){n++;r+=`<div class="tagtitel${i?'':' heute'}">${naheD(s)}<span>${kurzD(s)}</span></div><div class="liste">${f.map(zFahrt).join('')}</div>`}}
    return`${leiste}<div class="schmal">${r||`<div class="liste"><div class="leer">In den nächsten zwei Wochen muss niemand gebracht oder geholt werden. Schalte bei einem Termin „Bringen und holen“ ein, dann erscheint er hier.</div></div>`}</div>`;
  }
  if(kalArt==='monat'){
    const st=montag(mAb),z=diff(st,mAb)+monatstage(mAb)>35?42:35;let r=[1,2,3,4,5,6,0].map(x=>`<div class="wt">${KT[x]}</div>`).join('');
    for(let i=0;i<z;i++){
      const s=plus(st,i),T=[...termine(s),...aufgF(s).map(([,a])=>({e:{...a,art:''},auf:1,an:erledigt(a,s)}))];
      r+=`<button class="mt${s===heute()?' heute':''}${s.slice(0,7)!==mAb.slice(0,7)?' aus':''}${!wtag(s)||frei(s)?' frei':''}" data-a="mTag" data-s="${s}" aria-pressed="${s===mTag}" aria-label="${langD(s)}, ${T.length} ${T.length===1?'Eintrag':'Einträge'}${!filter&&muellAm(s).length?', Müllabfuhr '+esc(mNamen(muellAm(s))):''}"><i>${tnr(s)}</i>${filter||!muellAm(s).length?'':`<span class="tns">${muellAm(s).slice(0,3).map(([,m])=>tonne(m.f)).join('')}</span>`}<span class="pkt">${T.slice(0,4).map(o=>punkte(o.e.p,2)).join('')}${T.length>4?'<em>…</em>':''}</span>${T.slice(0,T.length>4?3:4).map(o=>`<span class="me${o.auf?' auf':''}${o.an?' weg':''}" style="${farbe(o.e.p)}">${(x=>x?`<small>${esc(x)}</small> `:'')(o.auf?o.e.von:zeit(o))}${esc(titel(o))}</span>`).join('')}${T.length>4?`<span class="me rest">+${T.length-3}</span>`:''}</button>`;
    }
    const T=termine(mTag).map(zTermin).join('')+aufgF(mTag).map(x=>zAufg(...x)).join('')+(filter?'':mKachel(mTag));
    return`${leiste}<div class="mon2"><div class="monat">${r}</div><div><div class="tagtitel">${langD(mTag)}<span>${esc(tagInfo(mTag))}</span></div><div class="liste karten">${T||`<button class="zeile leise" data-a="neuT" data-s="${mTag}">${ic('plus')}Noch frei</button>`}</div></div></div>`;
  }
  if(breit)return leiste+raster(ab);
  let r='';
  for(let i=0;i<7;i++){const s=plus(ab,i),T=termine(s).map(zTermin).join('')+aufgF(s).map(x=>zAufg(...x)).join('')+(filter?'':mKachel(s));r+=`<div class="tagtitel${s===heute()?' heute':''}">${naheD(s)}<span>${kurzD(s)}${tagInfo(s)?', '+esc(tagInfo(s)):''}</span></div><div class="liste karten">${T||`<button class="zeile leise" data-a="neuT" data-s="${s}">${ic('plus')}Noch frei</button>`}</div>`}
  return leiste+r;
};
const ABT=[['Obst und Gemüse',/apfel|äpfel|birne|banane|orange|mandarin|zitron|limette|traube|beere|kiwi|mango|ananas|melone|marille|pfirsich|zwetschke|kirsche|avocado|erdäpfel|erdapfel|kartoffel|karotte|möhre|zwiebel|knoblauch|paprika|paradeiser|tomate|gurke|salat|vogerl|rucola|spinat|zucchini|melanzani|aubergine|brokkoli|broccoli|karfiol|kraut|kohl|fisole|bohnschote|kürbis|lauch|porree|sellerie|radieschen|rote rübe|ingwer|champignon|schwammerl|pilz|petersil|schnittlauch|basilikum|kren|obst|gemüse|mais/],
 ['Brot und Gebäck',/brot|semmel|weckerl|kipferl|kornspitz|striezel|croissant|gebäck|toast|baguette|laugen|wrap|tortilla/],
 ['Fleisch und Wurst',/fleisch|faschiert|schnitzel|hendl|huhn|hühner|pute|schwein|rind|wurst|schinken|speck|salami|würstel|frankfurter|leberkäs|extra\b|lachs|fisch|forelle|thunfisch frisch|tofu/],
 ['Kühlregal',/milch(?!schoko|reis)|joghurt|topfen|butter(?!keks)|schlagobers|obers|rahm|käse|mozzarella|parmesan|feta|gouda|frischkäse|\beier?\b|kefir|germ\b|blätterteig|mascarpone|skyr|pudding|margarine|hummus/],
 ['Tiefkühl',/tiefkühl|\btk\b|eis\b|pommes|fischstäbchen|tiefgekühlt|pizza/],
 ['Vorrat',/nudel|spaghetti|penne|\bpasta|reis|mehl|zucker|salz|pfeffer|öl\b|essig|senf|ketchup|mayo|sauce|soße|sugo|dose|linsen|bohnen|kichererbsen|haferflocken|müsli|cornflakes|honig|marmelade|nutella|gewürz|suppe|brösel|grieß|polenta|backpulver|vanille|kakao|tee\b|kaffee|espresso|thunfisch|erdnuss/],
 ['Süßes und Knabberzeug',/schoko|keks|gummi|chips|soletti|popcorn|nüsse|zuckerl|manner|schnitten|riegel|kuchen/],
 ['Getränke',/wasser|saft|bier|wein|cola|limo|almdudler|sprudel|mineral|sirup|sekt|prosecco|eistee/],
 ['Drogerie und Haushalt',/papier|küchenrolle|taschentücher|zahn|shampoo|dusch|seife|windel|waschmittel|weichspül|spülmittel|tabs|müllsack|müllsäcke|schwamm|putz|reiniger|folie|deo|creme|pflaster|batterie|kerze|feuchttücher|rasier/],
 ['Haustier',/hunde|katzen|futter|leckerli|streu/],['Sonstiges',/$^/]];
const abtVon=t=>(ABT.find(([,r])=>r.test(' '+t.toLowerCase()+' '))||ABT.at(-1))[0];
/* Geschäfte ergeben sich aus den Artikeln. Was keines hat, gibt es überall. */
let eLaden='';
const LAEDEN=['Billa','Hofer','Spar','Lidl','dm'];
const laeden=()=>{const z={};for(const e of Object.values(D.eink))if(e.laden)z[e.laden]=(z[e.laden]||0)+(e.offen?1:0);return Object.entries(z).sort((a,b)=>a[0].localeCompare(b[0],'de'))};
/* Angebote: nur Links auf die Aktionsseiten der Geschäfte, gelesen wird dort nichts */
const HAENDLER={billa:'https://www.billa.at/unsere-aktionen/aktionen','billa-plus':'https://www.billa.at/unsere-aktionen/aktionen',bipa:'https://www.bipa.at/cp/aktionen',dm:'https://www.dm.at/dm-journal-447278',hofer:'https://www.hofer.at/flugblatt/tiefpreis-aktionen',lidl:'https://www.lidl.at/c/flugblatt/s10012330',penny:'https://www.penny.at/angebote',spar:'https://www.spar.at/aktionen'},HNAME={billa:'Billa','billa-plus':'Billa Plus',bipa:'Bipa',dm:'dm',hofer:'Hofer',lidl:'Lidl',penny:'Penny',spar:'Spar'};
const haendler=l=>{const k=slug(l||'').replace(/^dm-drogerie-?markt$/,'dm').replace(/^(billa-plus|billa|bipa|dm|hofer|lidl|penny|spar)-(markt|supermarkt|filiale)$/,'$1');return Object.hasOwn(HAENDLER,k)?k:''};
const wgwSuche=t=>'https://www.wogibtswas.at/ta/'+encodeURIComponent(t.toLowerCase().replace(/ä/g,'ae').replace(/ö/g,'oe').replace(/ü/g,'ue').replace(/ß/g,'ss').normalize('NFD').replace(/[^a-z0-9]+/g,' ').trim().replace(/ /g,'-'));
const link=(u,t,k='')=>`<a class="kn ${k}" href="${esc(u)}" target="_blank" rel="noopener noreferrer">${t}</a>`;
function angebote(){
  const eigene=laeden().map(x=>haendler(x[0])).filter(Boolean),L=[...new Set([...eigene,...Object.keys(HAENDLER)])].filter((k,i,A)=>A.findIndex(x=>HAENDLER[x]===HAENDLER[k])===i);
  fenster('Angebote',`<p class="leise" style="margin-bottom:14px">Öffnet die Aktionsseite des Geschäfts.</p><div class="angeb">${L.map(k=>link(HAENDLER[k],HNAME[k])).join('')}</div>`,'<button class="kn haupt">Fertig</button>',(a,f,b,d)=>d.close());
}
/* Automatische Preise für Billa und Spar: der Server holt sie einmal am Tag von heisse-preise.io und sucht passende Packungen */
const AUTO={billa:'Billa',spar:'Spar'};
let PR=LS.g('pr')||{e:{},stand:{}},prSig='',prT=0,prL=0;
function preisHolen(){
  if(sicht!=='eink'||eTeil!=='liste'||!tok||!geladen||offline)return;
  const bio=D.opt.bio?.aus?0:1,L=Object.entries(D.eink).filter(([,e])=>e.offen).slice(0,150).map(([id,e])=>[id,e.t,e.abt||'',e.prod||{}]),s=heute()+bio+JSON.stringify(L);
  if(!L.length||s===prSig)return;
  prSig=s;clearTimeout(prT);prT=setTimeout(async()=>{
    try{
      const x=await api('preise',{q:L,bio},30);PR=x;LS.s('pr',x);if(sicht==='eink')zeig();
      const h=$('#prh');if(h)h.innerHTML=prodZeilen(h.dataset.id);
      if(x.holen)preisNeu();
    }catch{setTimeout(()=>{prSig=''},60000)}
  },300);
}
async function preisNeu(jetzt){
  if(prL)return;prL=1;if(sicht==='eink')zeig();
  try{await api('preisholen',jetzt?{jetzt:1}:{},150)}catch{}
  prL=0;prSig='';if(sicht==='eink')zeig();
}
const zahl2=n=>String(+n.toFixed(2)).replace('.',','),groesse=x=>x.e==='g'?x.q>=1000?zahl2(x.q/1000)+' kg':zahl2(x.q)+' g':x.e==='ml'?x.q>=1000?zahl2(x.q/1000)+' l':zahl2(x.q)+' ml':x.e==='wg'?Math.round(x.q)+' Waschgänge':x.e==='cm'?zahl2(x.q/100)+' m':Math.round(x.q)+' Stk.';
const prodZeilen=id=>{const e=D.eink[id];return e?Object.entries(AUTO).filter(([k])=>PR.stand?.[k]).map(([k,n])=>{const x=PR.e?.[id]?.[k];return`<button type="button" class="zeile" data-d="prod" data-v="${k}"><span class="txt">${n}${x?` <b>${euro(x.p)}</b>${x.v?' statt '+euro(x.v):''} (${groesse(x)})`:''}<br><small>${x?(x.nb?'Kein Bio gefunden: ':'')+esc(x.n):e.prod?.[k]==='-'?'Hier wird kein Preis gezeigt':'Nichts Passendes gefunden, selbst suchen'}</small></span>${ic('vor')}</button>`}).join(''):''};
function prodWahl(id,k){
  const e=D.eink[id];if(!e)return;let nr=0,t;
  const d=fenster(e.t+' bei '+AUTO[k],`<input class="feld" name="q" value="${esc(e.t)}" maxlength="80" autocomplete="off" enterkeyhint="search" aria-label="Produkt suchen" style="margin-bottom:12px"><div class="liste"><button type="button" class="zeile" data-d="nimm" data-v=""><span class="txt">Automatisch<br><small>${D.opt.bio?.aus?'Die günstigste passende Packung':'Die günstigste passende Packung in Bio'}</small></span></button><button type="button" class="zeile" data-d="nimm" data-v="-"><span class="txt">Keinen Preis von ${AUTO[k]} zeigen</span></button></div><div class="liste" id="prl" style="margin-top:12px"></div>`,'',(a,f,b,d)=>{
    if(a==='ok')return such();
    if(a==='nimm'){d.close();tu({c:'eink',id,set:{['prod.'+k]:b.dataset.v||null}})}},'dlg2');
  const f=$('form',d),such=async()=>{
    const n=++nr,q=f.elements.q.value.trim(),z=$('#prl',d);if(!q)return z.innerHTML='';
    try{const x=await api('preissuche',{l:k,q,a:e.abt||'',bio:D.opt.bio?.aus?0:1},30);if(n!==nr||!z.isConnected)return;
      z.innerHTML=x.e.map(y=>`<button type="button" class="zeile" data-d="nimm" data-v="${esc(y.id)}"><span class="txt">${esc(y.n)}<br><small>${groesse(y)}${y.b?', bio':''}</small></span><b>${euro(y.p)}</b></button>`).join('')||'<div class="leer">Nichts gefunden. Probier ein anderes Wort.</div>';
    }catch(y){if(n===nr&&z.isConnected)z.innerHTML=`<div class="leer">${esc(y.message)}</div>`}
  };
  f.elements.q.oninput=()=>{clearTimeout(t);t=setTimeout(such,350)};such();
}
const prodStand=()=>{
  const S=Object.values(PR.stand||{}).sort(),q='<a href="https://heisse-preise.io/" target="_blank" rel="noopener noreferrer">heisse-preise.io</a>';
  if(prL)return`<p class="leise pq">Die Preise von Billa und Spar werden geholt …</p>`;
  if(S.length){const s=S[0].replace(/^(\d{4})(\d\d)(\d\d)$/,'$1-$2-$3');return`<p class="leise pq">Preise von Billa und Spar automatisch von ${q}, Stand ${kurzD(s)}. ${D.opt.bio?.aus?'Gezeigt wird die günstigste passende Packung':'Bio geht vor, gezeigt wird die günstigste passende Packung'}. Ein anderes Produkt wählst du beim Artikel über die Menge. <button class="kn klein" data-a="bio">${D.opt.bio?.aus?'Bio zuerst vorschlagen':'Nicht nur Bio vorschlagen'}</button></p>`}
  return PR.fehler?`<p class="leise pq">Automatische Preise gibt es gerade nicht: ${esc(PR.fehler)} <button class="kn klein" data-a="preisNeu">Nochmal versuchen</button></p>`:'';
};
/* Preise je Geschäft: selbst eingetragen, sie bleiben am Artikel. Ein Aktionspreis gilt bis zum letzten Tag, danach wieder der normale. */
const pk=l=>haendler(l)||slug(l),euro=n=>n.toFixed(2).replace('.',',')+' €',eTag=s=>zz(tnr(s)).replace(/^0/,'')+'.'+(+s.slice(5,7))+'.';
const pZahl=t=>{const m=String(t).replace(/€|eur|\s/gi,'').match(/^(\d{0,4})(?:[.,](\d{1,2}|-|–))?$/i);if(!m||!(m[1]||m[2]))return NaN;return+((m[1]||'0')+'.'+(/\d/.test(m[2]||'')?m[2]:'0'))};
const preise=(e,id)=>{const z={};if(id)for(const[k,x]of Object.entries(PR.e?.[id]||{}))if(PR.stand?.[k]&&e.prod?.[k]!=='-')z[k]={k,n:AUTO[k],p:x.p,q:x.q,e:x.e,v:x.v,b:x.b,nb:x.nb};if(id)for(const[k,x]of Object.entries(bonPreise(e,id)))if(!z[k]||x.d>=plus(heute(),-30))z[k]={k,n:x.n,p:x.p,q:x.q,e:x.e,rd:x.d};for(const[k,x]of Object.entries(e.preis||{}))if(x?.p>0&&!(z[k]?.rd>x.am))z[k]={k,n:x.n,p:x.p,am:x.am};for(const[k,x]of Object.entries(e.akt||{}))if(x?.p>0&&x.bis>=heute())z[k]={k,n:x.n,p:x.p,bis:x.bis};const L=Object.values(z),je=L.every(x=>x.q>0&&x.e===L[0].e);for(const x of L)x.w=je?x.p/x.q:x.p;return L.sort((a,b)=>(a.nb||0)-(b.nb||0)||a.w-b.w||a.n.localeCompare(b.n,'de'))};
const pZeile=(e,id)=>{
  const P=preise(e,id);if(!P.length)return'';
  const hier=eLaden&&P.find(x=>x.k===pk(eLaden)),L=hier?(P[0]!==hier&&P[0].w<hier.w?[hier,P[0]]:[hier]):P;
  return`<span class="prs">${L.map(x=>`<span class="${P.length>1&&x.w===P[0].w&&!x.nb===!P[0].nb?'best':''}${x.bis||x.v?' akt':''}">${esc(x.n)} ${euro(x.p)}${x.v?' statt '+euro(x.v):''}${(y=>y.length?` <span class="nw">(${y.join(', ')})</span>`:'')([x.q?groesse(x):'',x.b?'bio':x.nb?'nicht bio':'',x.rd?'am '+eTag(x.rd):''].filter(Boolean))}${x.bis?`, Aktion bis ${x.bis===heute()?'heute':eTag(x.bis)}`:''}</span>`).join('')}</span>`;
};
const pLaeden=e=>{const z={};for(const n of[...(e.laden?[e.laden]:[]),...laeden().map(x=>x[0]),...Object.values(e.preis||{}).map(x=>x.n),...Object.values(e.akt||{}).map(x=>x.n),...LAEDEN])z[pk(n)]??=n;return Object.entries(z)};
const pFelder=e=>{const P=preise(e);return`<details class="f"${P.length?' open':''}><summary>Preise selbst eintragen</summary><div class="preisl"><i></i><small>Preis</small><small>Aktion bis</small>${pLaeden(e).map(([k,n])=>{const x=P.find(y=>y.k===k);return`<b>${esc(n)}${x?.am?`<small>vom ${eTag(x.am)}</small>`:''}</b><input class="feld" data-p="${k}" data-n="${esc(n)}" inputmode="decimal" autocomplete="off" maxlength="9" placeholder="€" aria-label="Preis bei ${esc(n)}" value="${x?euro(x.p).slice(0,-2):''}"><input class="feld" type="date" data-b="${k}" min="${heute()}" aria-label="Aktion bei ${esc(n)} bis" value="${x?.bis||''}">`}).join('')}</div></details>`};
function pLesen(f,e){
  const s={},alt=preise(e);
  for(const i of $$('[data-p]',f)){
    const k=i.dataset.p,n=i.dataset.n,b=$(`[data-b="${k}"]`,f),x=alt.find(y=>y.k===k),t=i.value.trim(),p=t?pZahl(t):0,bis=b.value;
    i.setCustomValidity('');b.setCustomValidity('');
    if(t&&!(p>0)){i.setCustomValidity('Bitte einen Preis wie 2,99 eintragen.');i.reportValidity();return null}
    if(!p&&bis&&!x?.bis){i.setCustomValidity('Hier fehlt noch der Aktionspreis.');i.reportValidity();return null}
    if(p===(x?.p||0)&&bis===(x?.bis||''))continue;
    if(bis&&p&&bis<heute()){b.setCustomValidity('Dieser Tag ist schon vorbei.');b.reportValidity();return null}
    if(!p){s['akt.'+k]=null;if(!x?.bis)s['preis.'+k]=null}
    else if(bis)s['akt.'+k]={p,n,bis};
    else{s['akt.'+k]=null;if(!(x?.bis&&p===x.p&&e.preis?.[k]))s['preis.'+k]={p,n,am:heute()}}
  }
  return s;
}
/* Reihenfolge der Abteilungen, je Geschäft oder allgemein */
const abtId=l=>'abt'+(l?'-'+slug(l):'');
const abtFolge=l=>{const N=ABT.map(a=>a[0]),L=(D.opt[abtId(l)]?.l||D.opt[abtId('')]?.l||'').split('|').filter(x=>N.includes(x));return[...L,...N.filter(x=>!L.includes(x))]};
let eTeil='liste';
const eReiter=()=>`<div class="leiste"><div class="reiter">${[['liste','Liste'],['ausg','Ausgaben']].map(([k,t])=>`<button data-a="eTeil" data-k="${k}" aria-pressed="${eTeil===k}">${t}</button>`).join('')}</div></div>`;
S.eink=()=>{
  if(eTeil==='ausg')return eReiter()+ausgAnsicht();
  const E=Object.entries(D.eink),alle=E.filter(([,e])=>e.offen),offen=alle.filter(([,e])=>!eLaden||!e.laden||e.laden===eLaden),zu=E.filter(([,e])=>!e.offen).sort((a,b)=>(b[1].am||'')<(a[1].am||'')?-1:1).slice(0,30),G=laeden().filter(([l,n])=>n||l===eLaden);
  const g=abtFolge(eLaden).map(n=>[n,offen.filter(([,e])=>(e.abt||'Sonstiges')===n).sort((a,b)=>a[1].t.localeCompare(b[1].t,'de'))]).filter(x=>x[1].length);
  return eReiter()+`<div class="schmal"><form class="neu" data-f="eink"><input id="einkNeu" autocomplete="off" enterkeyhint="done" placeholder="${eLaden?'Was brauchst du bei '+esc(eLaden)+'?':'z. B. 2 l Milch, Semmeln'}" aria-label="Auf die Einkaufsliste schreiben"><button class="kn haupt" aria-label="Eintragen">${ic('plus')}</button></form></div>
  ${G.length?`<div class="filter laden" role="group" aria-label="Geschäft">${[['',alle.length],...G].map(([l,n])=>`<button data-a="laden2" data-v="${esc(l)}" aria-pressed="${eLaden===l}">${esc(l||'Alles')}<small>${n}</small></button>`).join('')}</div>`:''}
  ${!eLaden?'<button class="kn klein" data-a="angebote" style="margin:0 6px 16px 0">Angebote der Geschäfte</button><button class="kn klein" data-a="bonScan" style="margin-bottom:16px">Rechnung scannen</button>':haendler(eLaden)?`<div style="margin-bottom:16px">${link(HAENDLER[haendler(eLaden)],'Angebote bei '+esc(eLaden),'klein')}</div>`:''}
  ${g.length?`<div class="spalten">${g.map(([n,l])=>`<section><h3 class="leise" style="margin-bottom:5px">${n}</h3><div class="liste">${l.map(([id,e])=>{const P=preise(e,id),u=[eLaden||e.laden&&P.length===1&&P[0].k===pk(e.laden)?'':e.laden,e.notiz].filter(Boolean).join(', ');return`<div class="zeile"><button class="haken" data-a="kauf" data-id="${id}" aria-label="${esc(e.t)} gekauft">${ic('ok')}</button><button class="txt" data-a="kauf" data-id="${id}">${esc(e.t)}${u?`<br><small>${esc(u)}</small>`:''}${pZeile(e,id)}</button><button class="menge${e.menge?'':' leer2'}" data-a="einkEdit" data-id="${id}" aria-label="${esc(e.t)}: ${e.menge?esc(mText(e.menge))+', ändern':'Menge eintragen'}">${e.menge?esc(mText(e.menge)):ic('plus')+'Menge'}</button></div>`}).join('')}</div></section>`).join('')}</div>${prodStand()}${g.length>1?`<button class="kn klein" data-a="abtFolge" style="margin-bottom:24px">Reihenfolge der Abteilungen${eLaden?' bei '+esc(eLaden):''}</button>`:''}`:`<div class="liste schmal" style="margin-bottom:24px"><div class="leer">${eLaden?'Bei '+esc(eLaden)+' ist nichts mehr zu holen.':'Die Einkaufsliste ist leer.'}</div></div>`}
  ${zu.length?`<section><h2 style="margin-bottom:9px">Wieder auf die Liste</h2><div class="wahl">${zu.map(([id,e])=>`<button data-a="wieder" data-id="${id}">${esc(e.t)}</button>`).join('')}</div></section>`:''}`;
};
S.essen=()=>{
  let r='';
  for(let i=0;i<7;i++){const s=plus(eAb,i);r+=`<section style="margin-bottom:14px"><div class="tagtitel${s===heute()?' heute':''}" style="margin-top:0">${naheD(s)}<span>${kurzD(s)}</span></div><div class="liste">${zEssen(s,'m','Mittag')}${zEssen(s,'a','Abend')}</div></section>`}
  return`<div class="leiste"><div class="blatt"><button class="rund" data-a="eBl" data-n="-7" aria-label="Eine Woche zurück">${ic('rueck')}</button><b>${tnr(eAb)}. bis ${kurzD(plus(eAb,6))}</b><button class="rund" data-a="eBl" data-n="7" aria-label="Eine Woche weiter">${ic('vor')}</button>${eAb!==heute()?'<button class="kn klein" data-a="eBl" data-n="0">Heute</button>':''}</div><button class="kn" data-a="zutaten">Zutaten der Woche einkaufen</button></div><div class="spalten">${r}</div>`;
};
let aufgArt=LS.g('aufgArt')||'liste',wAb=heute();
S.aufg=()=>{
  const h=heute(),off=ohneTag(),L=l=>l.map(x=>zAufg(...x)).join('');
  const kopf=`<div class="leiste"><div class="reiter">${[['liste','Liste'],['plan','Woche planen']].map(([k,t])=>`<button data-a="aufgArt" data-k="${k}" aria-pressed="${aufgArt===k}">${t}</button>`).join('')}</div>${aufgArt==='plan'?`<div class="blatt"><button class="rund" data-a="wBl" data-n="-7" aria-label="Eine Woche zurück">${ic('rueck')}</button><b>${tnr(wAb)}. ${mnr(wAb)!==mnr(plus(wAb,6))?MON[mnr(wAb)].slice(0,3)+' ':''}bis ${kurzD(plus(wAb,6))}</b><button class="rund" data-a="wBl" data-n="7" aria-label="Eine Woche weiter">${ic('vor')}</button>${wAb!==h?'<button class="kn klein" data-a="wBl" data-n="0">Heute</button>':''}</div>`:''}<button class="kn haupt" data-a="aufg" aria-label="Neue Aufgabe">${ic('plus')}<span class="gr">Aufgabe</span></button></div>${filterL()}`;
  const neu=`<form class="neu" data-f="aufg"><input id="aufgNeu" autocomplete="off" enterkeyhint="done" maxlength="120" placeholder="Was ist zu tun?" aria-label="Neue Aufgabe aufschreiben"><button class="kn haupt" aria-label="Eintragen">${ic('plus')}</button></form>`;
  if(aufgArt==='plan'){
    let r='';
    for(let i=0;i<7;i++){const s=plus(wAb,i),l=aufgF(s),t=termine(s).length;r+=`<section class="ptag" data-tag="${s}"><div class="tagtitel${s===h?' heute':''}">${naheD(s)}<span>${kurzD(s)}${t?', '+t+(t===1?' Termin':' Termine'):''}</span></div><div class="liste">${L(l)}<button class="zeile leise" data-a="aufg" data-s="${s}">${ic('plus')}Aufgabe</button></div></section>`}
    return kopf+`<div class="tafel"><div><h2 style="margin-bottom:9px">Noch nicht eingeplant</h2>${neu}<div class="liste ptag" data-tag="" style="margin-bottom:24px">${L(off)||'<div class="leer">Alles hat einen Tag.</div>'}</div></div><div class="spalten eng">${r}</div></div>`;
  }
  const spaeter=Object.entries(D.aufg).filter(([,a])=>!a.w&&a.d>h&&!a.fertig&&passt(a.p)).map(([id,a])=>[id,a,h]).sort((a,b)=>a[1].d<b[1].d?-1:a[1].d>b[1].d?1:aufgSort(a,b));
  const reg=Object.entries(D.aufg).filter(([,a])=>a.w&&!beginnt(a,h)&&passt(a.p)),G=[['Heute',aufgF(h)],['Noch nicht eingeplant',off],['Später',spaeter]];
  return kopf+`<div class="schmal">${neu}${G.filter(g=>g[1].length).map(([n,l])=>`<section><h2 style="margin-bottom:7px">${n}</h2><div class="liste">${L(l)}</div></section>`).join('')||'<div class="liste" style="margin-bottom:24px"><div class="leer">Alles erledigt. Schreib oben auf, was zu tun ist, und plan es danach ein.</div></div>'}
  ${reg.length?`<section><h2 style="margin-bottom:7px">Regelmäßig, heute nicht</h2><div class="liste">${reg.map(([id,a])=>`<button class="zeile" data-a="aufg" data-id="${id}"><span class="txt">${esc(a.t)}<br><small>${esc(wieOft(a)+(a.von?', '+a.von+' Uhr':''))}</small></span>${marken(a.p)}</button>`).join('')}</div></section>`:''}</div>`;
};
/* ---------- Urlaub und Packliste ---------- */
/* Kategorien: Kürzel, Name, Jahreszeit */
const RKAT={ski:['S','Ski','w'],rodeln:['R','Rodeln','w'],eis:['E','Eislaufen','w'],therme:['T','Therme','w'],baden:['B','Baden','s'],schwimmen:['W','Schwimmen','s'],see:['L','See','s'],meer:['M','Meer','s'],boot:['C','Bootfahren','s']};
const RZEIT=[['std','Ein paar Stunden'],[1,'1 Tag'],[2,'2 Tage'],[3,'3 Tage'],[4,'4 Tage'],[7,'1 Woche'],[14,'2 Wochen']];
const RGR=['Vorher erledigen','Papiere und Geld','Skiausrüstung','Ausrüstung','Skigewand','Warmes Gewand','Gewand','Zum Umziehen','Badesachen','Strand und Wasser','Rucksack','Bad und Apotheke','Für die Kinder','Technik','Selbst kochen','Auto','Handgepäck','Außerdem'];
/* Vorschläge: Kategorien (* = alle), Gruppe, Kennzeichen, Namen, nicht bei.
   p = jede Person, k = mit Kindern, a = Auto, f = Flug, z = Zug, b = selbst kochen, n = mit Übernachtung, t = ohne Übernachtung, h = ab einem ganzen Tag, 1/2/3 = Menge nach Tagen */
const RVOR=[
 ['S',0,'','Schneebericht und Wetter anschauen'],['RBLMC',0,'','Wetter anschauen','S'],['S',0,'','Skipässe online kaufen'],['S',0,'','Skischuhe und Helme anprobieren'],['S',0,'','Bindungen und Kanten prüfen lassen'],['S',0,'nk','Skikurs buchen'],
 ['R',0,'','Nachschauen, ob die Rodelbahn offen ist'],['E',0,'','Öffnungszeiten vom Eislaufplatz anschauen'],['E',0,'','Eislaufschuhe anprobieren'],['T',0,'','Eintritt für die Therme reservieren'],['W',0,'','Öffnungszeiten vom Bad anschauen'],['C',0,'','Boot reservieren'],['C',0,'','Wind- und Gewitterwarnung prüfen'],
 ['*',0,'n','Ausweise prüfen, ob sie noch gültig sind'],['*',0,'n','Unterkunft bestätigen und Adresse speichern'],['*',0,'n','Reiseversicherung prüfen','SRET'],['*',0,'f','Online einchecken'],['*',0,'f','Gepäckgrößen der Fluglinie nachschauen'],['*',0,'n','Blumen und Post versorgen lassen'],['*',0,'n','Müll raus und Kühlschrank leeren'],['*',0,'n','Heizung und Wasser zurückdrehen'],['*',0,'ah','Volltanken oder laden'],
 ['S',1,'p','Skipass oder KeyCard'],['*',1,'ph','e-card'],['*',1,'np','Reisepass oder Personalausweis'],['*',1,'a','Führerschein und Zulassungsschein'],['C',1,'','Bootsführerschein'],['*',1,'','Bargeld und Bankkarten'],['*',1,'n','Buchungsbestätigungen'],['*',1,'fz','Tickets und Bordkarten'],
 ['S',2,'p','Ski oder Snowboard'],['S',2,'p','Skistöcke'],['S',2,'p','Skischuhe'],['S',2,'p','Skihelm'],['S',2,'p','Skibrille'],['S',2,'n','Rodel oder Bob','R'],
 ['R',3,'','Rodel oder Bob'],['R',3,'p','Helm zum Rodeln','S'],['R',3,'','Stirnlampen'],['E',3,'p','Eislaufschuhe'],['E',3,'','Kufenschoner'],['E',3,'k','Helme und Knieschützer für die Kinder'],['C',3,'p','Schwimmweste'],['C',3,'','Wasserdichter Beutel für Handys und Geld'],['C',3,'','Leinen und Fender'],
 ['S',4,'p','Skijacke'],['S',4,'p','Skihose'],['S',4,'p3','Skiunterwäsche'],['S',4,'p3','Skisocken'],['S',4,'p','Fleece oder dünner Pullover'],['S',4,'p','Skihandschuhe'],['S',4,'p','Schlauchschal'],['S',4,'','Ersatzhandschuhe'],
 ['RE',5,'p','Winterjacke','S'],['R',5,'p','Schneehose','S'],['RE',5,'p','Warme Unterwäsche','S'],['RE',5,'p','Dicke Socken','S'],['RE',5,'p','Warme Handschuhe','S'],['RE',5,'p','Haube','S'],['RE',5,'p','Schal oder Schlauchschal','S'],['R',5,'p','Feste Winterschuhe','S'],
 ['*',6,'np1','Unterwäsche'],['*',6,'np1','Socken'],['BWLMC',6,'np2','T-Shirts'],['SRET',6,'np3','T-Shirts'],['SRET',6,'np3','Pullover'],['BWLMC',6,'np','Pullover oder Weste'],['*',6,'np','Lange Hose'],['BWLMC',6,'np3','Kurze Hosen oder Kleider'],['*',6,'np','Pyjama'],['SRET',6,'np','Haube und Handschuhe für abends'],['SRET',6,'np','Winterschuhe'],['SRET',6,'np','Hausschuhe'],['SRE',6,'np','Badesachen fürs Hallenbad','T'],['BWLMC',6,'np','Regenjacke'],['BWLMC',6,'np','Bequeme Schuhe'],['BWLMC',6,'np','Sandalen'],['C',6,'p','Windjacke'],['C',6,'p','Schuhe mit heller Sohle'],['*',6,'n','Sack für Schmutzwäsche'],
 ['S',7,'tp','Winterschuhe'],['SR',7,'tp','Trockene Socken'],['S',7,'tp','Haube'],['*',7,'tk','Wechselgewand für die Kinder'],['*',7,'t','Sackerl für nasse Sachen'],
 ['TW',8,'p3','Badeanzug oder Badehose'],['TW',8,'p','Badeschlapfen'],['TW',8,'p','Badetuch'],['T',8,'p','Bademantel'],['W',8,'p','Schwimmbrille'],['W',8,'p','Badehaube'],['TW',8,'','Duschgel und Shampoo'],['TW',8,'','Haarbürste und Haargummis'],['TW',8,'','Münze fürs Kästchen'],['TW',8,'k','Schwimmflügerl oder Schwimmhilfe'],
 ['BLMC',9,'p3','Badeanzug oder Badehose'],['BLMC',9,'p','Sonnenhut oder Kapperl'],['BLMC',9,'p','Sonnenbrille'],['BLM',9,'p','Badeschlapfen'],['BLMC',9,'p','Strandtuch'],['BLM',9,'','Strandtasche'],['BLMC',9,'k','Schwimmflügerl oder Schwimmhilfe'],['BLM',9,'k','Sandspielzeug'],['BLMC',9,'k','UV-Shirts für die Kinder'],['BLM',9,'','Taucherbrillen'],['LM',9,'p','Badeschuhe für steinige Ufer'],['BLM',9,'','Luftmatratze oder Schwimmreifen'],['BLM',9,'','Sonnenschirm oder Strandmuschel'],['BL',9,'','Picknickdecke'],
 ['SRBLMC',10,'','Sonnencreme mit hohem Schutzfaktor'],['SRE',10,'','Lippenpflege mit Sonnenschutz'],['*',10,'','Taschentücher'],['SE',10,'','Blasenpflaster'],['SRE',10,'','Thermoskanne mit Tee'],['TBWLMC',10,'','Trinkflaschen'],['S',10,'','Wasserflaschen'],['*',10,'t','Jause'],['SRE',10,'','Müsliriegel oder Traubenzucker'],['SRE',10,'','Handwärmer'],['SR',10,'k','Zettel mit eurer Handynummer für jede Kinderjacke'],
 ['*',11,'np','Zahnbürste'],['*',11,'n','Zahnpasta'],['*',11,'n','Duschgel und Shampoo'],['*',11,'n','Haarbürste und Haargummis'],['*',11,'n','Deo und Rasierer'],['*',11,'n','Nagelschere und Pinzette'],['*',11,'n','Eigene Medikamente'],['*',11,'n','Fieberthermometer und Schmerzmittel'],['*',11,'n','Pflaster und Wunddesinfektion'],['BLMC',11,'n','After-Sun-Lotion'],['BLMC',11,'h','Gelsenspray und Gel für Stiche'],
 ['*',12,'nk','Kuscheltiere'],['*',12,'nk','Spiele, Bücher und Stifte'],['*',12,'nk','Nachtlicht'],['*',12,'hk','Hörspiele für die Fahrt'],['*',12,'k','Feuchttücher'],
 ['*',13,'th','Handys voll laden'],['*',13,'n','Ladegeräte und Kabel'],['*',13,'h','Powerbank'],['*',13,'n','Kopfhörer'],['BWLMC',13,'n','Steckdosenadapter'],
 ['*',14,'nb','Kaffee und Tee'],['*',14,'nb','Salz, Öl und Gewürze'],['*',14,'nb','Nudeln und Sugo für den ersten Abend'],['*',14,'nb','Frühstück für den ersten Morgen'],['*',14,'nb','Geschirrtücher und Schwamm'],['*',14,'nb','Klopapier und Müllsäcke'],
 ['*',15,'ah','Vignette und Mautstrecken prüfen'],['SRET',15,'ah','Schneeketten'],['SRET',15,'a','Eiskratzer und Schneebesen'],['SRET',15,'ah','Frostschutz für die Scheiben'],['S',15,'a','Dachbox, Skiträger oder Skisack'],['SRET',15,'ah','Decke'],['*',15,'ah','Warnwesten, Pannendreieck und Verbandszeug'],['*',15,'ak','Kindersitze'],['BWLMC',15,'ah','Sonnenschutz für die Autofenster'],['BLMC',15,'a','Kühltasche mit Jause'],
 ['*',16,'f','Flüssigkeiten im durchsichtigen Beutel'],['*',16,'f','Kaugummi oder Zuckerl für Start und Landung'],['*',16,'fz','Jause für unterwegs'],['*',16,'f','Ein Wechselgewand im Handgepäck']];
/* Weitere Ideen, die man antippen kann: Kategorien, Gruppe, Kennzeichen (p, k, a), Namen */
const RIDEE=[
 ['SREBWLMC',13,'','GoPro oder Helmkamera'],['SR',13,'','Helmhalterung und Brustgurt'],['SREBWLMC',13,'','Ersatzakkus und Speicherkarte'],['SRELM',13,'','Selfie-Stick'],['S',13,'p','Helmlautsprecher oder Kopfhörer'],['SRC',13,'','Funkgeräte'],['S',13,'','App vom Skigebiet laden'],['SRE',13,'p','Handyhülle mit Band'],['SM',13,'','Ortungsanhänger für Rucksack und Gepäck'],['TBWLMC',13,'','Wasserdichte Handyhülle'],['RBLMC',13,'','Bluetooth-Lautsprecher'],
 ['S',2,'p','Rückenprotektor'],['S',2,'','Ersatzglas oder Brille für schlechte Sicht'],['S',2,'','Handgelenkschoner fürs Snowboard'],['S',2,'','Skischloss'],['S',2,'','Klettbänder für die Ski'],['S',2,'','Skiwachs'],['S',2,'','Kleines Multitool'],['S',2,'','Putztuch und Antibeschlagspray'],['S',2,'','LVS-Gerät, Schaufel und Sonde fürs Gelände'],
 ['SRE',4,'p','Sturmhaube'],['SRE',4,'p','Dünne Unterziehhandschuhe'],['SRE',4,'p','Stirnband'],['S',4,'','Beheizbare Handschuhe oder Socken'],['S',4,'','Zehenwärmer'],
 ['SR',10,'','Kleine Erste-Hilfe-Tasche'],['SR',10,'','Rettungsdecke'],['S',10,'','Pistenplan'],['SRE',10,'','Sitzkissen'],['SRE',10,'','Schokolade'],['SRE',10,'','Suppe in der Thermoskanne'],['SR',10,'','Pfeiferl für den Notfall'],['S',10,'','Kleingeld für Hütte und Skidepot'],['SRE',10,'p','Sonnenbrille'],
 ['S',12,'k','Skigurt oder Leine für die Kinder'],['SR',12,'k','Leuchtwesten für die Kinder'],['S',12,'k','Name und Telefonnummer in Helm und Ski'],['S',12,'k','Rutscherl für die Pause'],['SRE',12,'k','Gummibärli zur Motivation'],['E',12,'k','Eislaufhilfe für die Kinder'],
 ['S',7,'p','Skischuhtasche'],['S',7,'','Schuhtrockner'],['SRE',7,'p','Schlapfen fürs Auto'],['S',7,'','Altes Handtuch zum Abtrocknen der Ski'],['S',7,'','Schuhlöffel'],
 ['SRET',15,'a','Starthilfekabel'],['SRET',15,'a','Schneeschaufel'],['SRET',15,'a','Unterlage für nasse Schuhe'],['*',15,'a','Kleingeld fürs Parken'],
 ['R',3,'','Zugseil für die Rodel'],['R',3,'p','Alte Schuhe zum Bremsen'],['T',8,'','Buch oder Zeitschrift'],['T',8,'','Ohrstöpsel'],['T',8,'','Körpercreme'],['W',8,'','Tauchringe'],
 ['BLMC',9,'','Schnorchel und Flossen'],['BLM',9,'','Stand-up-Paddle mit Pumpe'],['BLM',9,'','Federball oder Beachball'],['BLM',9,'','Hängematte'],['BLM',9,'','Heringe und Sandsäcke für den Schirm'],['BLMC',9,'','Fernglas'],['LC',9,'','Angelzeug und Fischerkarte'],['BLMC',9,'','Spielkarten']];
/* Ältere Listen kannten nur Skitag, Skiurlaub und Sommerurlaub */
const rK=r=>r.k?.length?r.k.filter(x=>RKAT[x]):r.art==='sommer'?['meer']:['ski'];
const rTage=r=>r.z==='std'?0:+r.z||(r.art==='tag'?1:r.d&&r.bis?diff(r.d,r.bis)+1:r.art?7:1);
const rZeitT=r=>{const t=rTage(r);return RZEIT.find(x=>x[0]===(t||'std'))?.[1]||t+' Tage'};
const rKatT=r=>{const n=rK(r).map(x=>RKAT[x][1]);return n.length>1?n.slice(0,-1).join(', ')+' und '+n.at(-1):n[0]};
const rSaison=r=>RKAT[rK(r)[0]][2];
const rAltK=r=>rK(r).includes('ski')?['tag']:rK(r).some(x=>'baden,see,meer'.includes(x))?['sommer']:[];
const rName=r=>{const k=rK(r);return k.length===1&&k[0]==='ski'?rTage(r)>1?'Skiurlaub':'Skitag':rKatT(r)};
const slug=t=>{const s=t.toLowerCase().replace(/ä/g,'ae').replace(/ö/g,'oe').replace(/ü/g,'ue').replace(/ß/g,'ss').replace(/[^a-z0-9]+/g,'-').replace(/^-+|-+$/g,'').slice(0,24).replace(/-+$/,'');return/^[a-z]/.test(s)?s:('x'+s).slice(0,24)};
const vorl=k=>D.vorl['v'+k]||{};
function vorschlag(r,alles){
  const K=rK(r),L=K.map(x=>RKAT[x][0]),T=rTage(r),an=r.an||'auto',V={},M=[...K,...rAltK(r)].map(vorl);
  const hat={k:r.kind,a:an==='auto',f:an==='flug',z:an==='zug',b:r.koch,n:T>1,t:T<2,h:T>0};
  RVOR.forEach(([kat,g,f,t,ohne],i)=>{
    if(kat!=='*'&&!L.some(x=>kat.includes(x))||ohne&&L.some(x=>ohne.includes(x)))return;
    const an2=[...f].filter(x=>'afz'.includes(x));if(an2.length&&!an2.some(x=>hat[x]))return;
    if([...f].some(x=>'kbnth'.includes(x)&&!hat[x]))return;
    const s=slug(t);if(V[s]||M.some(m=>m.weg?.[s])&&!alles)return;
    const m=T<2?0:f.includes('1')?Math.min(T+1,8):f.includes('2')?Math.min(T,8):f.includes('3')?Math.min(Math.ceil(T/3)+1,4):0;
    V[s]={t,g:RGR[g],o:i,v:1,...(f.includes('p')?{je:1}:{}),...(m?{m:m+' Stück'}:{})};
  });
  for(const m of M)for(const[s,x]of Object.entries(m.dazu||{}))V[s]={t:x.t,g:x.g||'Außerdem',o:900,v:1,eigen:1,...(x.je?{je:1}:{})};
  return V;
}
/* Merken, was bei diesen Kategorien künftig vorgeschlagen wird */
const merken=(r,s,dazu,weg)=>[...rK(r).map(k=>({c:'vorl',id:'v'+k,neu:1,set:{['dazu.'+s]:dazu,['weg.'+s]:weg}})),...rAltK(r).filter(k=>D.vorl['v'+k]).map(k=>({c:'vorl',id:'v'+k,set:{['dazu.'+s]:null,['weg.'+s]:null}}))];
const sachen=rid=>Object.entries(D.pack).filter(([,x])=>x.r===rid).sort((a,b)=>(a[1].o||0)-(b[1].o||0)||(a[1].t||'').localeCompare(b[1].t||'','de'));
/* Packliste an geänderte Tage, Anreise usw. anpassen, ohne Abgehaktes oder Eigenes zu verlieren */
function packOps(rid,r){
  const neu=vorschlag(r),alle=vorschlag(r,1),ops=[],da=Object.fromEntries(sachen(rid));
  for(const[s,x]of Object.entries(neu)){
    const id=rid+'-'+s,e=da[id];
    if(!e)ops.push({c:'pack',id,neu:1,set:{r:rid,...x}});
    else if(!e.mm&&(e.m||'')!==(x.m||''))ops.push({c:'pack',id,set:{m:x.m||null}});
  }
  for(const[id,e]of Object.entries(da))if(e.v&&!e.eigen&&!e.ok&&!e.nein&&!alle[id.slice(rid.length+1)])ops.push({c:'pack',id,del:1});
  return ops;
}
const mit=r=>{const L=leute().map(p=>p.id);return r.p?.length?L.filter(x=>r.p.includes(x)):L};
const fuer=(x,r)=>x.je?(x.p?.length?mit(r).filter(p=>x.p.includes(p)):mit(r)):['alle'];
const drin=(x,k)=>!!x.ok?.[k];
function packStand(rid,nur){
  const r=D.reise[rid];let n=0,v=0;
  for(const[,x]of sachen(rid))if(!x.nein)for(const k of fuer(x,r))if(!nur||k===nur){n++;if(drin(x,k))v++}
  return{n,v};
}
const rTitel=r=>r.t||rName(r);
const rEnde=r=>r.bis||r.d;
const rVorbei=r=>!!r.d&&rEnde(r)<heute();
function rWann(r){
  if(!r.d)return'Noch kein Datum';
  const n=diff(heute(),r.d),a=r.bis?kurzD(r.d)+' bis '+kurzD(r.bis):langD(r.d);
  return a+(r.von?', '+r.von+(r.ende?' bis '+r.ende:'')+' Uhr':'')+(rVorbei(r)?'':n>1?', in '+n+' Tagen':n===1?', morgen':n===0?', heute':', ihr seid unterwegs');
}
const balken=s=>`<span class="balken" role="img" aria-label="${s.v} von ${s.n} eingepackt"><i style="width:${s.n?Math.round(s.v/s.n*100):0}%"></i></span>`;
const zReise=([id,r])=>{const s=packStand(id);return`<button class="zeile" data-a="reise" data-id="${id}"><span class="txt">${esc(rTitel(r))}<br><small>${esc(rWann(r))}</small>${rVorbei(r)?'':balken(s)}</span><small>${rVorbei(r)?'':s.v===s.n&&s.n?'Alles dabei':s.v+' von '+s.n}</small>${ic('vor')}</button>`};
const reisen=()=>Object.entries(D.reise).sort((a,b)=>(a[1].d||'0')<(b[1].d||'0')?-1:1);
const baldReisen=()=>reisen().filter(([,r])=>!rVorbei(r)&&(!r.d||diff(heute(),r.d)<=14));
let rOffen='',packF='',packAus=false;
const kurzN=x=>{const n=pname(x).slice(0,3);return leute().filter(p=>p.n.slice(0,3)===n).length>1?pname(x):n};
function zPack(id,x,r){
  const F=fuer(x,r),nur=packF&&packF!=='alle'?packF:'',an=nur?drin(x,nur):F.length&&F.every(k=>drin(x,k));
  return`<div class="zeile pack ${an?'an':''}"><button class="haken" data-a="pack" data-id="${id}" data-k="${nur||(x.je?'jede':'alle')}" aria-pressed="${!!an}" aria-label="${esc(x.t)} ${x.je&&!nur?'für alle ':''}eingepackt">${ic('ok')}</button><div class="txt"><button class="pt2" data-a="pack" data-id="${id}" data-k="${nur||(x.je?'jede':'alle')}">${esc(x.t)}${x.m?` <span class="leise">${esc(x.m)}</span>`:''}</button>${x.je&&!nur?`<div class="pms">${F.map(p=>`<button data-a="pack" data-id="${id}" data-k="${p}" aria-pressed="${drin(x,p)}" aria-label="${esc(x.t)} für ${esc(pname(p))}" style="--f:${esc(pfarbe(p))}">${esc(kurzN(p))}</button>`).join('')}</div>`:''}</div><button class="rund leise neben" data-a="packEdit" data-id="${id}" aria-label="${esc(x.t)} bearbeiten">${ic('punkte')}</button></div>`;
}
S.reise=()=>{
  const r=D.reise[rOffen];
  if(!r){
    rOffen='';const A=reisen();
    const alt=A.filter(([,x])=>rVorbei(x)).reverse();
    const jz=+heute().slice(5,7),J=[['w','Winter'],['s','Sommer']];if(jz>3&&jz<10)J.reverse();
    return`<div class="schmal"><div class="leiste"><span></span><button class="kn haupt" data-a="reiseNeu">${ic('plus')}Packliste</button></div>${J.map(([j,n])=>{const l=A.filter(([,x])=>rSaison(x)===j&&!rVorbei(x));return`<section><h2 style="margin-bottom:9px">${n}</h2><div class="liste">${l.map(zReise).join('')||'<div class="leer">Nichts geplant.</div>'}</div></section>`}).join('')}
    ${alt.length?`<section><h2 style="margin-bottom:9px">Vorbei</h2><div class="liste">${alt.map(zReise).join('')}</div></section>`:''}</div>`;
  }
  const alle=sachen(rOffen),L=alle.filter(([,x])=>!x.nein&&(!packF||fuer(x,r).includes(packF))),aus=alle.filter(([,x])=>x.nein),M=mit(r);
  if(packF&&packF!=='alle'&&!M.includes(packF))packF='';
  const s=packStand(rOffen,packF),fertig=([,x])=>packF?drin(x,packF):fuer(x,r).every(k=>drin(x,k));
  const zeigL=packAus?L.filter(x=>!fertig(x)):L,G=[...new Set([...RGR,...L.map(([,x])=>x.g)])].map(g=>[g,zeigL.filter(([,x])=>x.g===g)]).filter(g=>g[1].length);
  const ch=(k,n,f)=>`<button data-a="packF" data-k="${k}" aria-pressed="${packF===k}" ${f?`style="--f:${esc(f)}"`:'style="--f:#b9c6d2"'}>${esc(n)}</button>`;
  return`<div class="rk"><button class="rund" data-a="reise" data-id="" aria-label="Zurück zu allen Urlauben">${ic('rueck')}</button><div><h2>${esc(rTitel(r))}</h2><div class="leise">${esc(rWann(r))}</div></div><button class="kn klein" data-a="reiseEdit" data-id="${rOffen}">${r.d?'Ändern':'Datum wählen'}</button></div>
  <div class="rst">${balken(s)}<b>${s.v===s.n&&s.n?'Alles dabei':s.v+' von '+s.n}</b></div>
  <div class="wahl filter" role="group" aria-label="Packliste von">${M.length>1?M.map(p=>ch(p,pname(p),pfarbe(p))).join(''):''}${ch('alle','Gemeinsames')}</div>
  <div class="schmal"><form class="neu" data-f="pack"><input id="packNeu" autocomplete="off" enterkeyhint="done" maxlength="80" placeholder="${packF&&packF!=='alle'?'Was braucht '+esc(pname(packF))+' noch?':'Was fehlt noch?'}" aria-label="Auf die Packliste schreiben"><button class="kn haupt" aria-label="Eintragen">${ic('plus')}</button></form></div>
  ${!rVorbei(r)&&ideen(r,rOffen).length?`<button class="kn" data-a="ideen" style="margin-bottom:10px">${ic('plus')}Weitere Vorschläge</button>`:''}
  <label class="schalter schmal"><span>Eingepacktes ausblenden</span><input type="checkbox" data-c="packAus" ${packAus?'checked':''}></label>
  <div class="spalten">${G.map(([n,l])=>`<section><h3 class="leise" style="margin-bottom:5px">${esc(n)}</h3><div class="liste">${l.map(([id,x])=>zPack(id,x,r)).join('')}</div></section>`).join('')||`<div class="liste"><div class="leer">${L.length?'Alles eingepackt. Gute Fahrt!':'Hier steht noch nichts.'}</div></div>`}</div>
  ${aus.length?`<section style="margin-top:8px"><h2 style="margin-bottom:9px">Diesmal ausgelassen</h2><div class="wahl">${aus.map(([id,x])=>`<button data-a="packZurueck" data-id="${id}">${esc(x.t)}</button>`).join('')}</div></section>`:''}
  ${rVorbei(r)?`<button class="kn" data-a="reiseNochmal" data-id="${rOffen}">Noch einmal so planen</button>`:''}`;
};
/* Urlaub anlegen oder ändern */
function reiseSichern(id,n){
  const da=D.reise[id],r={...da,...n},alle=leute().every(p=>mit(r).includes(p.id)),tid='t'+id,ops=[{c:'reise',id,...(da?{}:{neu:1}),set:setzen(da,n)},...packOps(id,r)];
  if(r.d)ops.push({c:'term',id:tid,neu:1,set:setzen(D.term[tid],{art:'reise',r:id,t:rTitel(r),d:r.d,bis:r.bis||'',von:r.von||'',ende:r.ende||'',p:alle?'':mit(r),ort:r.ort||''})});
  else if(D.term[tid])ops.push({c:'term',id:tid,del:1});
  tu(ops);
}
/* Urlaub anlegen oder ändern: 1. was, 2. wie lange, 3. wann, wohin, wer */
function reiseForm(id,vor){
  const da=id&&D.reise[id];if(id&&!da)return;
  const e={an:'auto',kind:1,...da,...vor};if(da||vor?.k){e.k=rK(e);e.z=rTage(e)||'std'}else{e.k=[];e.z=''}
  e.p=mit(e);const kopf=id?rTitel(da)+' ändern':'Neue Packliste';
  const was=()=>fenster(id?kopf:'Was habt ihr vor?',`${[['w','Winter'],['s','Sommer']].map(([j,n])=>`<div class="f"><span>${n}</span><div class="wahl neutral kat">${Object.entries(RKAT).filter(([,x])=>x[2]===j).map(([k,x])=>`<button type="button" data-d="kat" data-v="${k}" aria-pressed="${e.k.includes(k)}">${x[1]}</button>`).join('')}</div></div>`).join('')}<p class="leise">Du kannst auch mehrere wählen, zum Beispiel See und Bootfahren.</p>`,'<button class="kn haupt">Weiter</button>',(a,f,b)=>{
    if(a==='kat'){const k=b.dataset.v;e.k=e.k.includes(k)?e.k.filter(x=>x!==k):[...e.k.filter(x=>RKAT[x][2]===RKAT[k][2]),k];$$('[data-d=kat]',f).forEach(x=>x.setAttribute('aria-pressed',e.k.includes(x.dataset.v)))}
    if(a==='ok')e.k.length?id?wann():lang():fehl(f,'Bitte wähl mindestens eine Kategorie.');
  });
  const lang=()=>fenster('Wie lange?',`<div class="wahl neutral kat">${RZEIT.map(([z,t])=>`<button type="button" data-d="zeit" data-v="${z}" aria-pressed="${e.z===z}">${t}</button>`).join('')}</div><label class="f" style="margin-top:18px"><span>Andere Anzahl Tage</span><input class="feld" type="number" inputmode="numeric" name="n" min="1" max="60" value="${e.z&&!RZEIT.some(x=>x[0]===e.z)?e.z:''}"></label>`,`<button type="button" class="kn" data-d="was">Zurück</button><button class="kn haupt">Weiter</button>`,(a,f,b)=>{
    if(a==='was')was();
    if(a==='zeit'){e.z=b.dataset.v==='std'?'std':+b.dataset.v;wann()}
    if(a==='ok'){const n=+f.elements.n.value;if(n>0&&n<=60)e.z=Math.round(n);if(!e.z||n<0||n>60)return fehl(f,'Bitte wähl aus, wie lange ihr weg seid.');wann()}
  });
  const wann=()=>{
    const T=rTage(e),sch=(n,t,k)=>`<label class="schalter"><span>${t}${k?`<small>${k}</small>`:''}</span><input type="checkbox" name="${n}" ${e[n]?'checked':''}></label>`;
    const zeile=(d,n,t)=>`<button type="button" class="zeile" data-d="${d}"><span class="leise" style="width:82px;flex:none">${n}</span><span class="txt">${esc(t)}</span>${ic('vor')}</button>`;
    const d=fenster(kopf,`<div class="liste rand">${zeile('was','Was',rKatT(e))}${zeile('lang','Wie lange',rZeitT(e))}</div>
    <div class="zwei"><label class="f"><span>${T>1?'Erster Tag':'Datum'}</span><input class="feld" type="date" name="d" value="${esc(e.d)}"></label><label class="f"><span>Wohin</span><input class="feld" name="ort" maxlength="60" autocomplete="off" value="${esc(e.ort)}"></label></div>
    ${T>1?'<p class="leise" id="bisT" style="margin:-6px 0 14px"></p>':''}${T?'':`<div class="zwei"><label class="f"><span>Von</span><input class="feld" type="time" name="von" value="${esc(e.von)}"></label><label class="f"><span>Bis</span><input class="feld" type="time" name="ende" value="${esc(e.ende)}"></label></div>`}
    <div class="f"><span>Wer fährt mit</span>${personenWahl(e.p)}</div>
    <label class="f"><span>Anreise</span><select class="feld" name="an">${opt([['auto','Mit dem Auto'],['zug','Mit dem Zug'],['flug','Mit dem Flugzeug'],['fuss','Zu Fuß oder mit dem Rad']],e.an)}</select></label>
    ${sch('kind','Kinder fahren mit','')}${T>1?sch('koch','Wir kochen selbst','z. B. in einer Ferienwohnung'):''}
    <p class="leise">${id?'Die Packliste passt sich an. Was abgehakt oder selbst eingetragen ist, bleibt.':'Die Packliste füllt sich danach von selbst mit Vorschlägen.'}</p>`,
    `${id?'<button type="button" class="kn rot" data-d="weg">Löschen</button>':''}<button class="kn haupt">${id?'Speichern':'Packliste anlegen'}</button>`,(a,f,b,dlg)=>{
      const v=n=>f.elements[n]?.value.trim()||'',merk=()=>Object.assign(e,{d:v('d'),ort:v('ort'),an:v('an'),p:gewaehlt(f,'p'),kind:f.elements.kind.checked?1:'',...(T>1?{koch:f.elements.koch.checked?1:''}:{}),...(T?{}:{von:v('von'),ende:v('ende')})});
      if(a==='wahl')b.setAttribute('aria-pressed',b.getAttribute('aria-pressed')!=='true');
      if(a==='was'){merk();was()}
      if(a==='lang'){merk();lang()}
      if(a==='weg'){dlg.close();const x=D.reise[id],Z=D.term['t'+id],P=sachen(id);rOffen='';tu({c:'reise',id,del:1},{c:'term',id:'t'+id,del:1},P.map(([i])=>({c:'pack',id:i,del:1})));
        toast(rTitel(x)+' gelöscht',()=>tu({c:'reise',id,neu:1,set:x},Z?[{c:'term',id:'t'+id,neu:1,set:Z}]:[],P.map(([i,s])=>({c:'pack',id:i,neu:1,set:s}))))}
      if(a==='ok'){
        merk();if(!e.p.length)return fehl(f,'Bitte wähl aus, wer mitfährt.');
        if(!T&&e.ende&&!e.von)return fehl(f,'Bitte trag auch ein, wann es losgeht.');
        const n={art:'',k:e.k,z:e.z,t:rName(e)+(e.ort?' '+e.ort:''),ort:e.ort,d:e.d,bis:T>1&&e.d?plus(e.d,T-1):'',von:T?'':e.von,ende:T?'':e.ende,p:e.p.length===leute().length?'':e.p,an:e.an,kind:e.kind,koch:T>1?e.koch:''};
        dlg.close();const i=id||neuId('r');sicht='reise';rOffen=i;if(!id){packF='';packAus=false}
        reiseSichern(i,n);scrollTo(0,0);if(!id)toast('Packliste mit '+sachen(i).length+' Vorschlägen angelegt');
      }
    });
    if(T>1){const f=$('form',d),z=()=>{const x=f.elements.d.value;$('#bisT').textContent=x?'Bis '+langD(plus(x,T-1)):''};f.addEventListener('change',z);z()}
  };
  id||vor?.k?wann():was();
}
const ideen=(r,rid)=>{const L=rK(r).map(x=>RKAT[x][0]),da=new Set(sachen(rid).filter(([,x])=>!x.nein).map(([i])=>i.slice(rid.length+1)));
  return RIDEE.filter(([k,,f])=>(k==='*'||L.some(x=>k.includes(x)))&&(!f.includes('k')||r.kind)&&(!f.includes('a')||(r.an||'auto')==='auto')).map(([,g,f,t])=>({t,g:RGR[g],je:f.includes('p'),s:slug(t)})).filter(x=>!da.has(x.s))};
/* Fenster zum Antippen: einmal tippen nimmt es auf die Liste, noch einmal wieder herunter */
function ideenForm(){
  const rid=rOffen,r=D.reise[rid];if(!r)return;const I=ideen(r,rid);
  fenster('Weitere Vorschläge',`<p class="leise" style="margin-bottom:14px">Tipp an, was mit soll. Es wird auch beim nächsten Mal bei ${esc(rKatT(r))} vorgeschlagen.</p>${[...new Set(I.map(x=>x.g))].map(g=>`<div class="f"><span>${esc(g)}</span><div class="wahl neutral">${I.map((x,i)=>x.g===g?`<button type="button" data-d="idee" data-v="${i}" aria-pressed="false">${esc(x.t)}</button>`:'').join('')}</div></div>`).join('')||'<p>Ihr habt schon alles auf der Liste.</p>'}`,'<button class="kn haupt">Fertig</button>',(a,f,b,d)=>{
    if(a==='ok')return d.close();
    if(a!=='idee')return;const x=I[b.dataset.v],id=rid+'-'+x.s,an=b.getAttribute('aria-pressed')!=='true';b.setAttribute('aria-pressed',an);
    if(an)tu({c:'pack',id,neu:1,set:{r:rid,t:x.t,g:x.g,o:900,v:1,eigen:1,nein:null,...(x.je?{je:1}:{})}},merken(r,x.s,{t:x.t,g:x.g,...(x.je?{je:1}:{})},null));
    else tu({c:'pack',id,del:1},merken(r,x.s,null,null));
  });
}
function packDazu(text){
  const r=D.reise[rOffen];if(!r)return;const t=text[0].toUpperCase()+text.slice(1),s=slug(t),id=rOffen+'-'+s,x=D.pack[id],P=packF&&packF!=='alle'?packF:'';
  if(x&&!x.nein&&(!P||!x.je||!x.p||x.p.includes(P)))return toast(x.t+' steht schon auf der Liste');
  if(x)return tu({c:'pack',id,set:{nein:null,...(P&&x.p?{p:[...x.p,P]}:{})}});
  tu({c:'pack',id,neu:1,set:{r:rOffen,t,g:'Außerdem',o:900,v:1,eigen:1,...(P?{je:1,p:[P]}:{})}},merken(r,s,{t,g:'Außerdem',...(P?{je:1}:{})},null));
}
function packEdit(id){
  const x=D.pack[id],r=D.reise[x?.r];if(!r)return;const s=id.slice(x.r.length+1),M=mit(r);
  fenster(x.t,`<div class="zwei"><label class="f"><span>Was</span><input class="feld" name="t" maxlength="80" autocomplete="off" value="${esc(x.t)}"></label><label class="f"><span>Menge</span><input class="feld" name="m" maxlength="30" autocomplete="off" value="${esc(x.m)}"></label></div><label class="f"><span>Bereich</span><select class="feld" name="g">${opt([...new Set([...RGR,x.g])].map(g=>[esc(g),esc(g)]),esc(x.g))}</select></label>
  <label class="schalter"><span>Jede Person braucht ihr eigenes</span><input type="checkbox" name="je" ${x.je?'checked':''}></label><div class="f" data-y="je"><span>Wer</span><div class="wahl" data-w="p">${M.map(p=>`<button type="button" data-d="wahl" data-v="${p}" aria-pressed="${!x.je||fuer(x,r).includes(p)}" style="--f:${esc(pfarbe(p))}">${esc(pname(p))}</button>`).join('')}</div></div>
  <div class="knr"><button type="button" class="kn klein" data-d="eink">Auf die Einkaufsliste</button><button type="button" class="kn klein" data-d="nein">Diesmal nicht</button><button type="button" class="kn klein rot" data-d="nie">Nie mehr vorschlagen</button></div>`,'<button class="kn haupt">Speichern</button>',(a,f,b,d)=>{
    if(a==='wahl')b.setAttribute('aria-pressed',b.getAttribute('aria-pressed')!=='true');
    if(a==='eink'){d.close();einkaufen(x.t.replace(/,/g,' '));toast(x.t+' steht auf der Einkaufsliste')}
    if(a==='nein'){d.close();tu({c:'pack',id,set:{nein:1}});toast(x.t+' bleibt diesmal daheim',()=>tu({c:'pack',id,set:{nein:null}}))}
    if(a==='nie'){d.close();const alt=[...rK(r),...rAltK(r)].map(k=>vorl(k).dazu?.[s]).find(Boolean)||null;tu({c:'pack',id,set:{nein:1}},merken(r,s,null,1));toast(x.t+' wird bei '+rKatT(r)+' nicht mehr vorgeschlagen',()=>tu({c:'pack',id,set:{nein:null}},merken(r,s,alt,null)))}
    if(a==='ok'){const t=f.elements.t.value.trim(),je=f.elements.je.checked,p=gewaehlt(f,'p'),m=f.elements.m.value.trim();if(!t)return fehl(f,'Bitte gib der Sache einen Namen.');if(je&&!p.length)return fehl(f,'Bitte wähl aus, wer das braucht.');
      d.close();const n={t,g:f.elements.g.value,m,je:je?1:'',p:je&&p.length<M.length?p:''},set=setzen(x,n);if('m'in set)set.mm=1;if('je'in set)set.ok=null;
      tu({c:'pack',id,set},x.eigen?merken(r,s,{t,g:n.g,...(je?{je:1}:{})},null):[])}
  });
  const f=$('#dlg form'),lage=()=>{$('[data-y=je]',f).hidden=!f.elements.je.checked};f.addEventListener('change',lage);lage();
}
const reiseKlicks={ideen:()=>ideenForm(),
  reise:b=>{sicht='reise';rOffen=b.id;packF='';packAus=false;zeig();scrollTo(0,0)},
  reiseNeu:()=>reiseForm(),reiseEdit:b=>reiseForm(b.id),reiseNochmal:b=>{const x=D.reise[b.id];reiseForm(null,{k:rK(x),z:rTage(x)||'std',an:x.an,kind:x.kind,koch:x.koch,p:x.p,ort:x.ort})},
  packF:b=>{packF=packF===b.k?'':b.k;zeig()},packEdit:b=>packEdit(b.id),packZurueck:b=>tu({c:'pack',id:b.id,set:{nein:null}}),
  pack:b=>{const x=D.pack[b.id],r=D.reise[x?.r];if(!r)return;const F=b.k==='jede'?fuer(x,r):[b.k],an=!F.every(k=>drin(x,k));tu({c:'pack',id:b.id,set:Object.fromEntries(F.map(k=>['ok.'+k,an?1:null]))})}
};
/* Beim ersten Start dieser Version liegt der Skitag schon bereit */
function ersterSkitag(){if(!D.reise.rskitag)reiseSichern('rskitag',{k:['ski'],z:1,t:'Skitag',an:'auto',kind:1})}

let links=null;
S.mehr=()=>{
  const th=LS.g('thema')||'auto',adr=(id,u)=>`<div class="adr"><input class="feld" id="${id}" readonly value="${esc(u)}" aria-label="Adresse"><button class="kn haupt" data-a="kopie" data-id="${id}">Kopieren</button></div>`;
  return`<div class="mehr"><section><h2>Familie</h2><p>Wer selbst fährt, wird beim Bringen und Holen vorgeschlagen.</p><div class="liste">${leute().map(p=>`<button class="zeile" data-a="pers" data-id="${p.id}">${marke(p.id)}<span class="txt"></span><small>${p.fahr?'fährt':''}</small>${ic('vor')}</button>`).join('')}</div><button class="kn" data-a="pers">${ic('plus')}Person</button></section>
  <section><h2>Müllabfuhr</h2><p>Am Vortag ab Mittag steht auf der Startseite, was hinausgehört.</p>${Object.keys(D.muell).length?`<div class="liste">${Object.entries(D.muell).sort((a,b)=>a[1].t.localeCompare(b[1].t,'de')).map(([id,m])=>{const n=mTage(m,1)[0];return`<button class="zeile" data-a="muell" data-id="${id}">${tonne(m.f)}<span class="txt">${esc(m.t)}<br><small class="${n?'':'spaet'}">${n?'nächste Abholung '+(diff(heute(),n)<2?naheD(n).toLowerCase():langD(n)):'keine weiteren Abholtage eingetragen'}</small></span>${ic('vor')}</button>`}).join('')}</div>`:''}<div class="knr"><button class="kn" data-a="muell">${ic('plus')}Tonne</button><button class="kn" data-a="muellDatei">Kalenderdatei einlesen</button></div><input type="file" id="mdatei" accept=".ics,text/calendar" hidden></section>
  <section><h2 style="margin-bottom:9px">Aussehen</h2><div class="reiter">${[['auto','Automatisch'],['hell','Hell'],['dunkel','Dunkel']].map(([k,t])=>`<button data-a="thema" data-k="${k}" aria-pressed="${th===k}">${t}</button>`).join('')}</div></section>
  ${TAFEL?'<section><p>Passwort, Links und Sicherung findest du, wenn du die Familienzentrale direkt im Browser öffnest.</p></section>':`<section><h2>Home Assistant</h2><p>Diese Adresse als Dashboard vom Typ „Webseite“ eintragen. Sie braucht kein Passwort, also bitte nicht weitergeben.</p>${links?adr('lt',ORT+'#tafel='+links.tafel):'<p>Wird geladen …</p>'}<button class="kn klein" data-a="linkneu" data-k="tafel">Neue Adresse erzeugen</button></section>
  <section><h2>Google Kalender</h2><p>${gListe?.some(g=>g.w)?'Termine laufen in beide Richtungen. Was du hier einträgst, steht gleich in Google. Was du in Google änderst, ist nach etwa zehn bis zwanzig Sekunden hier.':'Verbinde die Kalender der Familie. Termine können in beide Richtungen laufen oder nur aus Google gelesen werden.'}</p>${gListe?.length?`<div class="liste">${gListe.map(g=>`<div class="zeile">${g.p?marke(g.p):'<span class="marke alle">Alle</span>'}<span class="txt">${esc(g.n||'Google Kalender')}<br><small class="${g.fehler?'spaet':''}">${esc(g.fehler||(g.w?'liest und schreibt':'nur lesen')+', '+(g.anz+(g.eigen||0))+' Termine')}</small></span>${g.w?'':`<button class="kn klein" data-a="gNeu" data-p="${esc(g.p)}" data-v="${esc(g.c)}">Auch schreiben</button>`}<button class="rund leise" data-a="gWeg" data-id="${esc(g.id)}" aria-label="Verbindung trennen" style="margin:-6px -8px -6px 0">${ic('zu')}</button></div>`).join('')}</div>`:''}<div class="knr"><button class="kn" data-a="gNeu">${ic('plus')}Google Kalender verbinden</button>${gKonto?'<button class="kn" data-a="gKonto">Schlüssel ersetzen</button>':''}</div></section>
  <section><h2>Kalender-Abo</h2><p>Damit erscheinen eure Termine auch in Home Assistant oder im Handykalender. Das Abo kann nur lesen.</p><label class="f"><span>Termine von</span><select class="feld" data-c="icalWer"><option value="">allen</option>${leute().map(p=>`<option value="${p.id}" ${icalWer===p.id?'selected':''}>${esc(p.n)}</option>`).join('')}</select></label>${links?adr('li',ORT+'?ical='+links.ical+(icalWer?'&wer='+icalWer:'')):''}<button class="kn klein" data-a="linkneu" data-k="ical">Neue Adresse erzeugen</button></section>
  <section><h2>Sicherung</h2><p>Der Server hebt die Stände der letzten 14 Tage auf, an denen sich etwas geändert hat. Zusätzlich kannst du alles als Datei speichern.</p><div class="knr"><button class="kn" data-a="sichern">Als Datei speichern</button><button class="kn" data-a="laden">Aus Datei wiederherstellen</button></div><input type="file" id="datei" accept=".json,application/json" hidden></section>
  <section><h2>Update</h2>${!upd?'<p>Wird geprüft …</p>':upd.fehler?`<p>${esc(upd.fehler)}</p>`:upd.da?`<p>Version ${esc(upd.version)} ist da. Eure Einträge bleiben erhalten.</p>${upd.neu.length?`<ul style="padding-left:20px;margin:0 0 14px">${upd.neu.map(x=>`<li>${esc(x)}</li>`).join('')}</ul>`:''}`:`<p>Ihr habt die neueste Version (${V}).</p>`}<div class="knr">${upd?.da?'<button class="kn haupt" data-a="updHolen">Update holen</button>':'<button class="kn" data-a="updSehen">Nach Updates sehen</button>'}${upd?.vorige?`<button class="kn" data-a="updZurueck">Zurück zu Version ${esc(upd.vorige)}</button>`:''}${links?`<button class="kn" data-a="ghNeu">${links.gh?'GitHub-Schlüssel ändern':'GitHub-Schlüssel eintragen'}</button>`:''}</div></section>
  <section><h2>Zugang</h2><p>${links?(links.geraete===1?'Ein Gerät ist':links.geraete+' Geräte sind')+' angemeldet.':''} Ein neues Passwort meldet alle anderen Geräte ab.</p><div class="knr"><button class="kn" data-a="pwneu">Passwort ändern</button><button class="kn rot" data-a="abmelden">Dieses Gerät abmelden</button></div></section>`}<p class="leise">Version ${V}</p></div>`;
};
let icalWer='',gListe=null,gKonto='',upd=null;
const updSehen=()=>api('update',{}).then(r=>upd=r).catch(e=>upd={fehler:e.message}).then(()=>{if(sicht==='mehr')zeig()});
async function updTun(was,b){
  b.disabled=true;b.textContent='Einen Moment …';
  try{await api('update',{was});LS.s('neu',Date.now());toast(was==='holen'?'Update ist eingespielt':'Vorige Version ist wieder da');setTimeout(()=>location.reload(),1200)}catch(e){toast(e.message);zeig()}
}
function zeig(){
  if(!geladen&&!srv.rev)return;
  document.body.classList.add('da');
  if(!$('#main'))document.body.insertAdjacentHTML('afterbegin','<header id="kopf"></header><main id="main"></main>');
  const m=$('#main'),k=$('#kopf'),akt=document.activeElement,fid=akt&&m.contains(akt)&&akt.id,val=fid&&'value'in akt?akt.value:null,sel=fid&&akt.selectionStart,y=scrollY;
  const zahl={eink:Object.values(D.eink).filter(e=>e.offen).length,aufg:aufgAm(heute()).filter(x=>!erledigt(x[1],x[2])).length};
  const nav=`<nav id="nav" aria-label="Bereiche">${NAV.map(([s,t,i])=>`<button data-a="geh" data-k="${s}" ${sicht===s?'aria-current="page"':''}>${ic(i)}<span>${t}</span>${zahl[s]?`<span class="zahl">${zahl[s]}</span>`:''}</button>`).join('')}</nav>`;
  k.innerHTML=`<h1>${sicht==='kal'&&!breit?kalTitel():sicht==='mehr'?'Einstellungen':NAV.find(n=>n[0]===sicht)[1]}</h1>${breit?nav:''}<span id="stand" role="status"></span>${sicht==='kal'&&!breit&&kalWeg()?'<button class="kn klein" data-a="blatt" data-n="0">Heute</button>':''}<button class="rund" data-a="geh" data-k="mehr" aria-label="Einstellungen">${ic('mehr')}</button>`;
  $('body>#nav')?.remove();if(!breit)document.body.insertAdjacentHTML('beforeend',nav);
  m.innerHTML=S[sicht]();stand();jetztLinie();wach();preisHolen();
  if(fid){const e=document.getElementById(fid);if(e){if(val!==null&&!e.readOnly)e.value=val;e.focus({preventScroll:true});try{e.setSelectionRange(sel,sel)}catch{}}}
  if(scrollY!==y)scrollTo(0,y);
}
function geh(s){sicht=s;filter='';eLaden='';rOffen='';packF='';if(s==='mehr'&&!TAFEL){links=null;api('links').then(r=>{links=r;if(sicht==='mehr')zeig()}).catch(e=>toast(e.message));upd=null;updSehen();api('google').then(r=>{gListe=r.liste;gKonto=r.konto;if(sicht==='mehr')zeig()}).catch(()=>{})}zeig();scrollTo(0,0)}

/* ---------- Meldungen und Fenster ---------- */
let tt;
function toast(t,zurueck){
  $('#toast')?.remove();clearTimeout(tt);
  document.body.insertAdjacentHTML('beforeend',`<div id="toast" role="status"><span>${esc(t)}</span>${zurueck?'<button>Rückgängig</button>':'<span></span>'}</div>`);
  if(zurueck)$('#toast button').onclick=()=>{$('#toast')?.remove();zurueck()};
  tt=setTimeout(()=>$('#toast')?.remove(),zurueck?7000:4500);
}
function fenster(kopf,inhalt,fuss,klick,id='dlg'){
  let d=document.getElementById(id);
  if(!d){d=document.createElement('dialog');d.id=id;document.body.append(d);d.addEventListener('close',()=>{if(!d.open)d.innerHTML=''})}
  d.innerHTML=`<form novalidate><div class="dk"><h2>${esc(kopf)}</h2><button type="button" class="rund" data-d="zu" aria-label="Schließen">${ic('zu')}</button></div><div class="di">${inhalt}</div>${fuss?`<div class="df">${fuss}</div>`:''}</form>`;
  const f=$('form',d);
  d.onclick=e=>{if(e.target===d)return d.close();const b=e.target.closest('[data-d]');if(!b)return;if(b.dataset.d==='zu')return d.close();if(b.type!=='submit'){klick?.(b.dataset.d,f,b,d);alleWahl(f,b.dataset.d)}};
  f.onsubmit=e=>{e.preventDefault();klick?.('ok',f,e.submitter,d)};
  if(!d.open)d.showModal();
  d.scrollTop=0;
  return d;
}
const frage=(t,txt,ja,rot)=>new Promise(r=>{let ok=false;const d=fenster(t,`<p>${esc(txt)}</p>`,`<button type="button" class="kn" data-d="zu">Abbrechen</button><button class="kn ${rot?'rot':''} haupt">${esc(ja)}</button>`,()=>{ok=true;d.close()},'dlg2');d.addEventListener('close',()=>r(ok),{once:true})});
const personenWahl=(p,alle)=>{const L=alle?wer(p):p;return`<div class="wahl" data-w="p" role="group">${alle?`<button type="button" data-d="alle" aria-pressed="${!L.length}" class="wa">Alle</button>`:''}${leute().map(x=>`<button type="button" data-d="wahl" data-v="${x.id}" aria-pressed="${L.includes(x.id)}" style="--f:${esc(x.f)}">${esc(x.n)}</button>`).join('')}</div>`};
/* „Alle“ und einzelne Personen schließen sich aus */
const alleWahl=(f,a)=>{const k=$('[data-d=alle]',f);if(!k)return;const P=$$('[data-d=wahl]',k.parentNode);if(a==='alle'||P.length>1&&P.every(x=>x.getAttribute('aria-pressed')==='true'))P.forEach(x=>x.setAttribute('aria-pressed',false));k.setAttribute('aria-pressed',!P.some(x=>x.getAttribute('aria-pressed')==='true'))};
const tageWahl=t=>`<div class="wahl neutral sieben" data-w="wt" role="group" aria-label="Wochentage">${[1,2,3,4,5,6,0].map(x=>`<button type="button" data-d="wahl" data-v="${x}" aria-pressed="${t.includes(x)}" aria-label="${TAGE[x]}">${KT[x]}</button>`).join('')}</div>`;
const gewaehlt=(f,w)=>$$(`[data-w=${w}] [data-v][aria-pressed=true]`,f).map(b=>b.dataset.v);
const opt=(l,v)=>l.map(([k,t])=>`<option value="${k}" ${k===v?'selected':''}>${t}</option>`).join('');
const WDH=[['','Nie'],['tag','Jeden Tag'],['woche','Jede Woche'],['woche2','Alle zwei Wochen'],['monat','Jeden Monat'],['jahr','Jedes Jahr']];
const fehl=(f,t)=>{$('.fehler',f)?.remove();$('.di',f).insertAdjacentHTML('afterbegin',`<div class="fehler" role="alert">${esc(t)}</div>`);f.closest('dialog').scrollTop=0};
const setzen=(alt,neu)=>{const s={};for(const k of Object.keys(neu)){const v=neu[k]===''||neu[k]===false||neu[k]===undefined?null:neu[k];if(JSON.stringify(v)!==JSON.stringify(alt?.[k]??null))s[k]=v}return s};

/* Termine, die in Google entstanden sind, werden direkt dort geändert */
async function gTun(x,g,alles,text){
  try{extNimm(await api('gtermin',{...x,k:g.g.k,i:g.g.i,...(g.g.r&&!alles?{o:g.g.o}:{}),rev:ext.rev||''},90));toast(text);return true}
  catch(e){toast(e.netz?'Keine Verbindung. Termine aus Google lassen sich nur online ändern.':e.message);return false}
}
function gTerminForm(g,alles){
  fenster(alles?'Ganze Serie ändern':g.g.r?'Nur diesen Tag ändern':'Termin ändern',`<label class="f"><span>Was</span><input class="feld" name="t" maxlength="200" autocomplete="off" value="${esc(g.t)}"></label>
  ${alles?'':`<div class="zwei"><label class="f"><span>Datum</span><input class="feld" type="date" name="d" value="${esc(g.d)}"></label><label class="f"><span>Bis Datum</span><input class="feld" type="date" name="bis" value="${esc(g.bis)}"></label></div>`}
  ${alles&&!g.von?'':`<div class="zwei"><label class="f"><span>Von</span><input class="feld" type="time" name="von" value="${esc(g.von)}"></label><label class="f"><span>Bis</span><input class="feld" type="time" name="ende" value="${esc(g.ende)}"></label></div>`}
  <label class="f"><span>Ort</span><input class="feld" name="ort" maxlength="200" autocomplete="off" value="${esc(g.ort)}"></label><label class="f"><span>Notiz</span><textarea class="feld" name="notiz" maxlength="2000" rows="2">${esc(g.notiz)}</textarea></label>`,'<button class="kn haupt">Speichern</button>',async(a,f,b,d)=>{
    if(a!=='ok')return;
    const n={};for(const k of['t','d','bis','von','ende','ort','notiz'])if(f.elements[k])n[k]=f.elements[k].value.trim();
    if(!n.t)return fehl(f,'Bitte gib dem Termin einen Namen.');if('d'in n&&!n.d)return fehl(f,'Bitte wähle ein Datum.');
    if(n.bis&&n.bis<n.d)return fehl(f,'Das Bis-Datum liegt vor dem Beginn.');if(n.bis===n.d)n.bis='';if(!n.von&&n.ende||alles&&g.von&&!n.von)return fehl(f,'Bitte trag auch ein, wann der Termin beginnt.');
    const set={},zeit=['d','bis','von','ende'];for(const k of['t','ort','notiz'])if(n[k]!==(g[k]||'').trim())set[k]=n[k];
    if(zeit.some(k=>k in n&&n[k]!==(g[k]||'')))for(const k of zeit)if(k in n)set[k]=n[k];
    if(!Object.keys(set).length)return d.close();
    const k=$('.df .haupt',f);k.disabled=true;k.textContent='Wird gespeichert …';
    if(await gTun({was:'aendern',set},g,alles,'Gespeichert: '+n.t))d.close();else{k.disabled=false;k.textContent='Speichern'}
  });
}
/* Termin ansehen */
function terminZeigen(id,s){
  const g=ext.e?.[id];
  if(g)return fenster(g.t,`<p><b>${langD(g.d)}</b>${g.bis?' bis '+langD(g.bis):''}${g.von?', '+esc(g.von)+(g.ende?' bis '+esc(g.ende):''):''}</p>${g.ort?`<p style="margin-top:4px">${esc(g.ort)}</p>`:''}<div style="margin:12px 0">${marken(g.p).replace('class="marken"','class="marken links"')}</div><p class="leise">${g.g?'Dieser Termin steht in Google Kalender. Änderungen werden dort gespeichert.':'Dieser Termin kommt aus Google Kalender. Ändern oder löschen kannst du ihn nur dort.'}</p>`,!g.g?'':g.g.r?`<div class="serie"><span>Nur diesen Tag</span><button type="button" class="kn" data-d="einzel">Ändern</button><button type="button" class="kn rot" data-d="einzelWeg">Löschen</button><span>Ganze Serie</span><button type="button" class="kn" data-d="serie">Ändern</button><button type="button" class="kn rot" data-d="serieWeg">Löschen</button></div>`:'<button type="button" class="kn rot" data-d="einzelWeg">Löschen</button><button type="button" class="kn haupt" data-d="einzel">Ändern</button>',async(a,f,b,d)=>{
    if(a==='einzel'||a==='serie')gTerminForm(g,a==='serie');
    if(a==='einzelWeg'||a==='serieWeg'){const alles=a==='serieWeg';if(!await frage(alles?'Ganze Serie löschen?':'Termin löschen?',g.t+(alles?' wird mit allen Tagen':' am '+kurzD(g.d)+' wird')+' auch in Google Kalender gelöscht.','Löschen',1))return;d.close();await gTun({was:'weg'},g,alles,'Termin gelöscht')}
  });
  const e=D.term[id];if(!e)return;
  if(e.r&&D.reise[e.r]){sicht='reise';rOffen=e.r;packF='';zeig();return scrollTo(0,0)}
  const o={id,e,s,t:s,k:0,l:e.bis?diff(e.d,e.bis):0};
  if(!e.w)return terminForm(id,{...e});
  const bis=o.l?plus(s,o.l):'';
  fenster(titel(o),`<p><b>${langD(s)}</b>${bis?' bis '+langD(bis):''}${e.von?', '+esc(e.von)+(e.ende?' bis '+esc(e.ende):''):''}</p><p class="leise" style="margin:4px 0 14px">${esc([wieOft(e)+(e.wbis?' bis '+kurzD(e.wbis):''),e.ort,e.notiz].filter(Boolean).join('\n')).replace(/\n/g,'<br>')}</p>${e.art==='geb'?'':marken(e.p).replace('class="marken"','class="marken" style="justify-content:flex-start;max-width:none"')}${e.fahrt?`<div style="margin:14px -14px 0">${zFahrt(o).replace(/data-a="fahrer"/g,'data-d="fahrer"').replace(/<div class="oben">.*?<\/div>(?=<div class="fahrer">)/s,'')}</div>`:''}`,
  e.art==='geb'?`<button type="button" class="kn rot" data-d="serieWeg">Löschen</button><button type="button" class="kn haupt" data-d="serie">Ändern</button>`:
  `<div class="serie"><span>Nur diesen Tag</span><button type="button" class="kn" data-d="einzel">Ändern</button><button type="button" class="kn rot" data-d="einzelWeg">Löschen</button><span>Ganze Serie</span><button type="button" class="kn" data-d="serie">Ändern</button><button type="button" class="kn rot" data-d="serieWeg">Löschen</button></div>`,
  (a,f,b,d)=>{
    if(a==='fahrer'){d.close();fahrerWahl(id,s,b.dataset.k)}
    if(a==='serie')terminForm(id,{...e});
    if(a==='einzel'){const k={...e,d:s,bis:bis||'',b:fahrer(o,'b'),h:fahrer(o,'h')};for(const x of['w','wt','wbis','ex','f','ff'])delete k[x];terminForm(null,k,{id,s})}
    if(a==='einzelWeg'){d.close();tu({c:'term',id,set:{['ex.'+s]:1}});toast('Termin am '+kurzD(s)+' gelöscht',()=>tu({c:'term',id,set:{['ex.'+s]:null}}))}
    if(a==='serieWeg'){d.close();loeschen('term',id,'Termin gelöscht')}
  });
}
function loeschen(c,id,t){const alt=D[c][id];tu({c,id,del:1});toast(t,()=>tu({c,id,neu:1,set:alt}))}
/* Termin eintragen */
const ARTEN=[['termin','Termin'],['aufg','Aufgabe'],['geb','Geburtstag'],['ferien','Ferien']];
function terminForm(id,e,ausSerie){
  const art=e.art||'termin',fw=k=>{const F=leute().filter(p=>p.fahr),v=e[k]||'';return`<select class="feld" name="${k}">${opt([['','Noch offen'],...F.map(p=>[p.id,esc(p.n)]),...(v&&!F.some(p=>p.id===v)?[[esc(v),esc(pname(v))]]:[]),...(v==='geht allein'?[]:[['geht allein','Geht allein']])],esc(v))}</select>`};
  const d=fenster(id?'Termin ändern':ausSerie?'Nur diesen Tag ändern':'Neuer Termin',`
  ${ausSerie?'':`<div class="f"><div class="reiter" data-w="art">${ARTEN.filter(a=>!id||a[0]!=='aufg').map(([k,t])=>`<button type="button" data-d="art" data-v="${k}" aria-pressed="${art===k}">${t}</button>`).join('')}</div></div>`}
  <label class="f"><span data-l="t">Was</span><input class="feld" name="t" maxlength="120" autocomplete="off" value="${esc(e.t)}"></label>
  <div class="f" data-z="termin"><span>Wer</span>${personenWahl(e.p||[],1)}</div>
  <div class="zwei"><label class="f"><span data-l="d">Datum</span><input class="feld" type="date" name="d" value="${esc(e.d)}"></label><label class="f" data-z="termin ferien"><span>Bis Datum</span><input class="feld" type="date" name="bis" value="${esc(e.bis)}"></label><label class="f" data-z="geb"><span>Geburtsjahr</span><input class="feld" type="number" inputmode="numeric" name="gj" min="1900" max="2100" placeholder="wenn bekannt" value="${esc(e.gj)}"></label></div>
  <div class="zwei" data-z="termin"><label class="f"><span>Von</span><input class="feld" type="time" name="von" value="${esc(e.von)}"></label><label class="f"><span>Bis</span><input class="feld" type="time" name="ende" value="${esc(e.ende)}"></label></div>
  <div data-z="termin" ${ausSerie?'hidden data-fest':''}><label class="f"><span>Wiederholen</span><select class="feld" name="w">${opt(WDH,e.w||'')}</select></label>
   <div class="f" data-y="woche">${tageWahl(e.wt?.length?e.wt:e.d?[wtag(e.d)]:[])}</div>
   <div data-y="w"><label class="f"><span>Letzter Tag der Serie</span><input class="feld" type="date" name="wbis" value="${esc(e.wbis)}"></label>
   <label class="schalter"><span>Entfällt an freien Tagen<small>an Feiertagen und in den Ferien, z. B. bei Schule oder Kindergarten</small></span><input type="checkbox" name="ff" ${e.ff?'checked':''}></label></div></div>
  <div data-z="termin"><label class="schalter"><span>Bringen und holen<small>Jemand muss hinfahren oder abholen</small></span><input type="checkbox" name="fahrt" ${e.fahrt?'checked':''}></label>
   <div class="zwei" data-y="fahrt"><label class="f"><span>Bringt</span>${fw('b')}</label><label class="f"><span>Holt ab</span>${fw('h')}</label></div>
  <label class="f" style="margin-top:8px"><span>Ort</span><input class="feld" name="ort" maxlength="120" autocomplete="off" value="${esc(e.ort)}"></label>
  <label class="f"><span>Notiz</span><textarea class="feld" name="notiz" maxlength="2000" rows="2">${esc(e.notiz)}</textarea></label></div>
  <div data-z="termin geb ferien"><label class="schalter"><span>Countdown auf der Startseite<small>Zeigt, wie viele Tage es noch sind</small></span><input type="checkbox" name="cd" ${e.cd?'checked':''}></label></div>`,
  `${id?'<button type="button" class="kn rot" data-d="weg">Löschen</button>':''}<button class="kn haupt">Speichern</button>`,
  (a,f,b,dlg)=>{
    if(a==='wahl')b.setAttribute('aria-pressed',b.getAttribute('aria-pressed')!=='true');
    if(a==='art'&&b.dataset.v==='aufg')return aufgForm(null,{t:f.elements.t.value,d:f.elements.d.value,von:f.elements.von.value,p:gewaehlt(f,'p'),kal:1});
    if(a==='art'){$$('[data-w=art] button',f).forEach(x=>x.setAttribute('aria-pressed',x===b));lage()}
    if(a==='weg'){dlg.close();loeschen('term',id,'Termin gelöscht')}
    if(a==='ok'){
      const v=n=>f.elements[n].value.trim(),A=ausSerie?'termin':gewaehlt(f,'art')[0],T=A==='termin',n={t:v('t'),d:v('d')};
      if(!n.t)return fehl(f,A==='geb'?'Bitte trag ein, wer Geburtstag hat.':'Bitte gib dem Termin einen Namen.');
      if(!n.d)return fehl(f,'Bitte wähle ein Datum.');
      n.art=T?'':A;n.p=T?gewaehlt(f,'p'):[];if(!n.p.length)n.p='';
      n.bis=A!=='geb'&&v('bis')>n.d?v('bis'):'';
      if(A!=='geb'&&v('bis')&&v('bis')<n.d)return fehl(f,'Das Bis-Datum liegt vor dem Beginn.');
      n.von=T?v('von'):'';n.ende=T&&n.von?v('ende'):'';
      if(T&&!n.von&&v('ende'))return fehl(f,'Bitte trag auch ein, wann der Termin beginnt.');
      n.w=A==='geb'?'jahr':T?v('w'):'';
      const wt=gewaehlt(f,'wt').map(Number);
      n.wt=T&&/^woche/.test(n.w)?wt:'';if(n.wt&&!n.wt.length)return fehl(f,'Bitte wähle mindestens einen Wochentag.');
      n.wbis=T&&n.w?v('wbis'):'';if(n.wbis&&n.wbis<n.d)return fehl(f,'Der letzte Tag der Serie liegt vor dem Beginn.');
      n.ff=T&&n.w&&f.elements.ff.checked?1:'';n.fahrt=T&&f.elements.fahrt.checked?1:'';n.b=n.fahrt?v('b'):'';n.h=n.fahrt?v('h'):'';
      n.cd=f.elements.cd.checked?1:'';n.ort=T?v('ort'):'';n.notiz=T?v('notiz'):'';n.gj=A!=='geb'?'':+v('gj')>1800?+v('gj'):n.d.slice(0,4)<heute().slice(0,4)?+n.d.slice(0,4):'';
      dlg.close();
      if(id)tu({c:'term',id,set:setzen(D.term[id],n)});
      else tu(...(ausSerie?[{c:'term',id:ausSerie.id,set:{['ex.'+ausSerie.s]:1}}]:[]),{c:'term',id:neuId('t'),neu:1,set:setzen(null,n)});
      const naechst=n.w&&n.w!=='jahr'?'':', '+kurzD(n.d);
      toast('Gespeichert: '+n.t+(A==='geb'?'':naechst));
    }
  });
  const f=$('form',d),lage=()=>{
    const A=ausSerie?'termin':gewaehlt(f,'art')[0],w=f.elements.w.value;
    $$('[data-z]',f).forEach(x=>{if(!x.hasAttribute('data-fest'))x.hidden=!x.dataset.z.split(' ').includes(A)});
    $('[data-y=w]',f).hidden=!w;$('[data-y=woche]',f).hidden=!/^woche/.test(w);$('[data-y=fahrt]',f).hidden=!f.elements.fahrt.checked;
    $('[data-l=t]',f).textContent=A==='geb'?'Wer hat Geburtstag':'Was';$('[data-l=d]',f).textContent=A==='geb'?'Geburtstag':w?'Erster Tag':A==='ferien'?'Von':'Datum';
  };
  f.addEventListener('change',x=>{if(x.target.name==='d'&&x.target.value&&f.elements.w.value.startsWith('woche')&&gewaehlt(f,'wt').length<2)$$('[data-w=wt] button',f).forEach(b=>b.setAttribute('aria-pressed',+b.dataset.v===wtag(x.target.value)));
    if(x.target.name==='w'&&f.elements.d.value&&!gewaehlt(f,'wt').length)$(`[data-w=wt] [data-v="${wtag(f.elements.d.value)}"]`,f).setAttribute('aria-pressed',true);lage()});
  lage();if(!e.t&&!TAFEL)f.elements.t.focus();
}
/* Wer bringt, wer holt */
function fahrerWahl(id,s,k){
  const e=D.term[id];if(!e)return;const o={id,e,s,t:s,k:0,l:0},v=fahrer(o,k),F=leute().filter(p=>p.fahr);
  fenster((k==='b'?'Wer bringt':'Wer holt')+(e.p?.length?' '+e.p.map(pname).join(' und '):'')+'?',`<p class="leise" style="margin-bottom:14px">${esc(e.t)}, ${langD(s)}</p><div class="wahl" style="margin-bottom:16px">${F.map(p=>`<button type="button" data-d="nimm" data-v="${p.id}" aria-pressed="${v===p.id}" style="--f:${esc(p.f)}">${esc(p.n)}</button>`).join('')}<button type="button" data-d="nimm" data-v="geht allein" aria-pressed="${v==='geht allein'}" style="--f:#b9c6d2">Geht allein</button><button type="button" data-d="nimm" data-v="" aria-pressed="${!v}" style="--f:#b9c6d2">Noch offen</button></div>
  <label class="f"><span>Jemand anderer</span><div class="neu" style="margin:0"><input name="x" maxlength="40" autocomplete="off" placeholder="z. B. Oma" value="${esc(v&&!D.pers[v]&&v!=='geht allein'?v:'')}"><button class="kn haupt">Eintragen</button></div></label>
  ${e.w?'<label class="schalter"><span>Gilt für die ganze Serie<small>sonst nur an diesem Tag</small></span><input type="checkbox" name="immer"></label>':''}${F.length?'':'<p class="leise">Wer selbst fährt, legst du in den Einstellungen bei „Familie“ fest.</p>'}`,'',
  (a,f,b,d)=>{
    const x=a==='nimm'?b.dataset.v:a==='ok'?f.elements.x.value.trim():null;if(x===null||a==='ok'&&!x)return;
    d.close();const set={};
    if(!e.w)set[k]=x||null;
    else if(f.elements.immer.checked){set[k]=x||null;for(const[t,w]of Object.entries(e.f||{}))if(t>=s&&k in w){const r={...w};delete r[k];set['f.'+t]=Object.keys(r).length?r:null}}
    else set['f.'+s]={...(e.f?.[s]||{}),[k]:x};
    tu({c:'term',id,set});
  });
}
/* Aufgabe */
function tagWahl(d,n){
  const h=heute(),st=montag(h);let r=[1,2,3,4,5,6,0].map(x=>`<span class="leise">${KT[x]}</span>`).join('');
  for(let i=0;i<n;i++){const s=plus(st,i),z=s<h?0:tag(s).filter(o=>o.e.art!=='ferien').length+aufgAm(s).length;r+=`<button type="button" data-d="tag" data-v="${s}" aria-pressed="${s===d}" ${s<h?'disabled':''} aria-label="${langD(s)}, ${z} Einträge" class="${s===h?'h':''}">${tnr(s)}<small>${'•'.repeat(Math.min(z,4))}</small></button>`}
  return`<div class="tage">${r}</div>`;
}
/* Aufgabe auf einen Tag legen */
function planen(id){
  const e=D.aufg[id];if(!e)return;
  fenster('Einplanen: '+e.t,`<div class="f"><span>Wer</span>${personenWahl(e.p||[],1)}</div><label class="f"><span>Uhrzeit, wenn sie wichtig ist</span><input class="feld" type="time" name="von" value="${esc(e.von)}"></label><div class="f"><span>An welchem Tag</span>${tagWahl(e.d,21)}</div><p class="leise">Punkte zeigen, wie viel an dem Tag schon los ist. Ein Tipp auf den Tag plant ein.</p>`,'',(a,f,b,d)=>{
    if(a==='wahl')b.setAttribute('aria-pressed',b.getAttribute('aria-pressed')!=='true');
    if(a==='tag'){const p=gewaehlt(f,'p');d.close();legen(id,b.dataset.v,{von:f.elements.von.value,p:p.length?p:''})}
  });
}
function legen(id,s,mehr={}){
  const e=D.aufg[id];if(!e||e.w)return;
  const set=setzen(e,{d:s,...mehr}),alt=Object.fromEntries(Object.keys(set).map(k=>[k,e[k]??null]));if(!Object.keys(set).length)return;
  tu({c:'aufg',id,set});toast(s?'Eingeplant: '+(diff(heute(),s)<2?naheD(s).toLowerCase():langD(s)):'Nicht mehr eingeplant',()=>tu({c:'aufg',id,set:alt}));
}
function aufgForm(id,vor){
  const e=id?D.aufg[id]:{p:filter?[filter]:[],...vor};if(!e)return;
  const d=fenster(id?'Aufgabe ändern':'Neue Aufgabe',`${e.kal?`<div class="f"><div class="reiter">${ARTEN.map(([k,t])=>`<button type="button" data-d="art" data-v="${k}" aria-pressed="${k==='aufg'}">${t}</button>`).join('')}</div></div>`:''}<label class="f"><span>Was</span><input class="feld" name="t" maxlength="120" autocomplete="off" value="${esc(e.t)}"></label><div class="f"><span>Wer</span>${personenWahl(e.p||[],1)}</div>
  <div class="f" data-y="tage"><span>Wann</span>${tagWahl(e.d,14)}</div>
  <div class="zwei"><label class="f"><span data-l="d">Datum</span><input class="feld" type="date" name="d" value="${esc(e.d)}"></label><label class="f"><span>Uhrzeit</span><input class="feld" type="time" name="von" value="${esc(e.von)}"></label></div>
  <label class="f"><span>Wiederholen</span><select class="feld" name="w">${opt(WDH,e.w||'')}</select></label><div class="f" data-y="woche">${tageWahl(e.wt?.length?e.wt:e.d?[wtag(e.d)]:[wtag(heute())])}</div><label class="schalter" data-y="w"><span>Entfällt an freien Tagen<small>an Feiertagen und in den Ferien</small></span><input type="checkbox" name="ff" ${e.ff?'checked':''}></label>
  <label class="f"><span>Notiz</span><input class="feld" name="notiz" maxlength="300" autocomplete="off" value="${esc(e.notiz)}"></label>`,
  `${id?'<button type="button" class="kn rot" data-d="weg">Löschen</button>':''}<button class="kn haupt">Speichern</button>`,(a,f,b,dlg)=>{
    if(a==='art'&&b.dataset.v!=='aufg')return terminForm(null,{art:b.dataset.v,t:f.elements.t.value,d:f.elements.d.value||heute(),von:f.elements.von.value,p:gewaehlt(f,'p')});
    if(a==='wahl')b.setAttribute('aria-pressed',b.getAttribute('aria-pressed')!=='true');
    if(a==='tag'){f.elements.d.value=f.elements.d.value===b.dataset.v?'':b.dataset.v;lage({target:f.elements.d})}
    if(a==='weg'){dlg.close();loeschen('aufg',id,'Aufgabe gelöscht')}
    if(a==='ok'){const v=n=>f.elements[n].value.trim(),n={t:v('t'),d:v('d'),von:v('von'),w:v('w'),notiz:v('notiz'),p:gewaehlt(f,'p')};if(!n.t)return fehl(f,'Bitte schreib, was zu tun ist.');
      if(!n.p.length)n.p='';if((n.w||n.von)&&!n.d)n.d=heute();n.wt=/^woche/.test(n.w)?gewaehlt(f,'wt').map(Number):'';if(n.wt&&!n.wt.length)return fehl(f,'Bitte wähle mindestens einen Wochentag.');n.ff=n.w&&f.elements.ff.checked?1:'';
      dlg.close();const i=id||neuId('a');tu({c:'aufg',id:i,...(id?{}:{neu:1}),set:setzen(D.aufg[id],n)})}
  });
  const f=$('form',d),lage=x=>{const w=f.elements.w.value,t=f.elements.d.value;$('[data-y=woche]',f).hidden=!/^woche/.test(w);$('[data-y=w]',f).hidden=!w;$('[data-y=tage]',f).hidden=!!w;$('[data-l=d]',f).textContent=w?'Erster Tag':'Datum';
    $$('[data-d=tag]',f).forEach(b=>b.setAttribute('aria-pressed',b.dataset.v===t));
    if(x?.target?.name==='d'&&t&&gewaehlt(f,'wt').length<2)$$('[data-w=wt] button',f).forEach(b=>b.setAttribute('aria-pressed',+b.dataset.v===wtag(t)))};
  f.addEventListener('change',lage);lage();if(!e.t&&!TAFEL)f.elements.t.focus();
}
/* Einkauf. Mengen: Kürzel, Mehrzahl, Schritt für Plus und Minus, andere Schreibweisen */
const EINH=[['Stk.','Stk.',1,'stk stück x st'],['kg','kg',.5,''],['dag','dag',5,'dkg'],['g','g',50,''],['l','l',.5,'liter'],['ml','ml',100,''],['Packung','Packungen',1,'pkg pkg. packungen'],['Dose','Dosen',1,'dosen'],['Flasche','Flaschen',1,'flaschen'],['Becher','Becher',1,''],['Glas','Gläser',1,'gläser'],['Bund','Bund',1,''],['Sackerl','Sackerl',1,'']];
const einh=u=>{u=u.trim().toLowerCase();return!u?EINH[0]:EINH.find(e=>e[0].toLowerCase()===u||e[3].split(' ').includes(u))};
/* „1,5 kg“ zerlegen; Freies wie „2 l + 1 Dose“ bleibt, wie es ist */
const mTeile=t=>{const m=String(t||'').trim().match(/^(\d+(?:[.,]\d+)?|\d+\/[1-9]\d*)\s*([a-zäöüß]*\.?)$/i);if(!m)return null;const[a,b]=m[1].split('/');return{n:b?a/b:+a.replace(',','.'),u:m[2],e:einh(m[2])}};
const mBau=(n,e,u)=>(Math.round(n*100)/100+'').replace('.',',')+' '+(e?e[n>1?1:0]:u);
const mText=t=>{const m=mTeile(t);return m?mBau(m.n,m.e,m.u):t};
const mPlus=(a,b)=>{const x=mTeile(a),y=mTeile(b);return x&&y&&(x.e?x.e===y.e:x.u.toLowerCase()===y.u.toLowerCase())?mBau(x.n+y.n,x.e,x.u):a+' + '+b};
function einkaufen(text){
  const ops=[],akt={};let n=0;
  for(let t of text.split(/\n|,(?!\d)/)){
    t=t.replace(/^[\s\-•*]+/,'').trim();if(!t)continue;
    const m=t.match(/^(\d+(?:[.,/]\d+)?\s*(?:kg|dag|dkg|g|l|ml|cl|x|stk\.?|stück|pkg\.?|packung(?:en)?|packerl|dosen?|flaschen?|becher|bund|el|tl|zehen?|glas|gläser|sackerl)?)\s+(\D.*)$/i),menge=m?m[1]:'',name=(m?m[2]:t).slice(0,80),k=name.toLowerCase();
    if(akt[k])continue;akt[k]=1;n++;
    const da=Object.entries(D.eink).find(([,e])=>e.t.toLowerCase()===k),am=new Date().toISOString();
    if(da){const alt=da[1].offen?da[1].menge:'';ops.push({c:'eink',id:da[0],set:{offen:1,am,menge:alt&&menge?mPlus(alt,menge):menge||alt||null,...(eLaden&&da[1].laden&&da[1].laden!==eLaden?{laden:eLaden}:{})}})}
    else ops.push({c:'eink',id:neuId('i')+n,neu:1,set:{t:name[0].toUpperCase()+name.slice(1),abt:abtVon(name),offen:1,am,...(menge?{menge}:{}),...(eLaden?{laden:eLaden}:{})}});
  }
  tu(ops);return n;
}
function einkEdit(id){
  const e=D.eink[id];if(!e)return;
  const zeigE=f=>{const v=f.elements.menge.value.trim(),m=v&&mTeile(v);$$('[data-d=einheit]',f).forEach(x=>x.setAttribute('aria-pressed',!!m&&m.e===EINH[x.dataset.v]));$('[data-d=minus]',f).disabled=!m;$('[data-d=plus]',f).disabled=!!v&&!m};
  const d=fenster(e.t,`<div class="f"><span>Menge</span><div class="stufe"><button type="button" class="kn" data-d="minus" aria-label="Weniger">−</button><input class="feld" name="menge" maxlength="40" autocomplete="off" aria-label="Menge" placeholder="keine" value="${esc(e.menge?mText(e.menge):'')}"><button type="button" class="kn" data-d="plus" aria-label="Mehr">+</button></div><div class="wahl neutral">${EINH.map((x,i)=>`<button type="button" data-d="einheit" data-v="${i}" aria-pressed="false">${x[0]==='Stk.'?'Stück':x[0]}</button>`).join('')}</div></div><div class="zwei"><label class="f"><span>Was</span><input class="feld" name="t" maxlength="80" value="${esc(e.t)}"></label><label class="f"><span>Abteilung</span><select class="feld" name="abt">${opt(ABT.map(a=>[a[0],a[0]]),e.abt)}</select></label></div><div class="f"><span>Geschäft</span><div class="wahl neutral" data-w="laden">${['',...new Set([...laeden().map(x=>x[0]),...LAEDEN])].map(l=>`<button type="button" data-d="laden" data-v="${esc(l)}" aria-pressed="${(e.laden||'')===l}">${esc(l||'Egal')}</button>`).join('')}</div><input class="feld" name="laden" maxlength="30" autocomplete="off" aria-label="Anderes Geschäft" placeholder="Anderes Geschäft" style="margin-top:8px"></div>${PR.stand&&Object.keys(PR.stand).length?`<div class="f"><span>Preise heute</span><div class="liste rahmen" id="prh" data-id="${id}">${prodZeilen(id)}</div></div>`:''}${pFelder(e)}<label class="f"><span>Notiz</span><input class="feld" name="notiz" maxlength="120" autocomplete="off" placeholder="z. B. die im blauen Packerl" value="${esc(e.notiz)}"></label>${link(wgwSuche(e.t),'Auf wogibtswas.at nach Angeboten suchen','klein')}`,'<button type="button" class="kn rot" data-d="weg">Löschen</button><button class="kn haupt">Speichern</button>',(a,f,b,d)=>{
    const i=f.elements.menge,m=mTeile(i.value);
    if(a==='plus'||a==='minus'){
      if(!m){if(a==='plus'&&!i.value.trim())i.value=mBau(1,EINH[0]);return zeigE(f)}
      const st=m.e?.[2]||1,n=a==='plus'?(Math.floor(m.n/st+1e-9)+1)*st:(Math.ceil(m.n/st-1e-9)-1)*st;i.value=n>0?mBau(n,m.e,m.u):'';return zeigE(f)}
    if(a==='einheit'){const x=EINH[b.dataset.v],alt=m?.e,gr=y=>y[2]>=5;i.value=mBau(m&&!!alt&&gr(alt)===gr(x)?m.n:m&&!gr(x)&&!(alt&&gr(alt))?m.n:gr(x)?({dag:10,g:250,ml:250})[x[0]]:1,x);return zeigE(f)}
    if(a==='prod')return prodWahl(id,b.dataset.v);
    if(a==='laden'){$$('[data-d=laden]',f).forEach(x=>x.setAttribute('aria-pressed',x===b));f.elements.laden.value=''}
    if(a==='weg'){d.close();loeschen('eink',id,e.t+' gelöscht')}
    if(a==='ok'){const t=f.elements.t.value.trim();if(!t)return;const pr=pLesen(f,e);if(!pr)return;d.close();tu({c:'eink',id,set:{...pr,...setzen(e,{t,menge:mText(i.value.trim()),abt:f.elements.abt.value,laden:f.elements.laden.value.trim()||gewaehlt(f,'laden')[0]||'',notiz:f.elements.notiz.value.trim()})}})}});
  const f=$('form',d);f.addEventListener('input',x=>{if(x.target.setCustomValidity)$$('[data-p],[data-b]',f).forEach(y=>y.setCustomValidity(''))});f.elements.menge.oninput=()=>zeigE(f);zeigE(f);
}
function abtForm(l=eLaden){
  let L=abtFolge(l);
  const male=()=>L.map((n,i)=>`<div class="zeile"><span class="txt">${n}</span><button type="button" class="rund" data-d="hoch" data-v="${i}" aria-label="${n} weiter nach oben" ${i?'':'disabled'} style="transform:rotate(90deg)">${ic('rueck')}</button><button type="button" class="rund" data-d="runter" data-v="${i}" aria-label="${n} weiter nach unten" ${i<L.length-1?'':'disabled'} style="transform:rotate(90deg)">${ic('vor')}</button></div>`).join('');
  fenster(l?'Reihenfolge bei '+l:'Reihenfolge der Abteilungen',`<p class="leise" style="margin-bottom:12px">So, wie ihr durch das Geschäft geht.${l?' Gilt nur für '+esc(l)+'.':' Gilt überall, wo nichts Eigenes eingestellt ist.'}</p><div class="liste" id="abtl">${male()}</div>`,`${D.opt[abtId(l)]?'<button type="button" class="kn" data-d="weg">Zurücksetzen</button>':''}<button class="kn haupt">Speichern</button>`,(a,f,b,d)=>{
    if(a==='hoch'||a==='runter'){const i=+b.dataset.v,j=i+(a==='hoch'?-1:1);[L[i],L[j]]=[L[j],L[i]];$('#abtl').innerHTML=male();const x=$(`[data-d=${a}][data-v="${j}"]`,f);(x.disabled?$(`[data-d=${a==='hoch'?'runter':'hoch'}][data-v="${j}"]`,f):x).focus()}
    if(a==='weg'){d.close();tu({c:'opt',id:abtId(l),del:1})}
    if(a==='ok'){d.close();tu({c:'opt',id:abtId(l),neu:1,set:{l:L.join('|')}});toast('Reihenfolge gespeichert')}
  });
}
/* Müllabfuhr */
const mDatum=s=>tnr(s)+'.'+(mnr(s)+1)+'.'+s.slice(0,4);
/* „5.1.“, „5.1.2027“ oder „2027-01-05“ aus freiem Text holen. Ohne Jahr ist der nächste solche Tag gemeint. */
function mLesen(t){
  const r=new Set(),gut=(j,m,d)=>{const s=j+'-'+zz(m)+'-'+zz(d);return m>=1&&m<=12&&d>=1&&iso(dt(j+'-'+zz(m)+'-01')).slice(0,7)===s.slice(0,7)&&d<=monatstage(s)?s:''};
  t=t.replace(/(\d{4})-(\d\d)-(\d\d)/g,(_,j,m,d)=>{const s=gut(+j,+m,+d);if(s)r.add(s);return' '});
  for(const[,d,m,j]of t.matchAll(/(\d{1,2})\.\s*(\d{1,2})\.?(?:\s*(\d{4}|\d{2})(?!\d|\.))?/g)){let s=gut(j?+(j.length===2?'20'+j:j):+heute().slice(0,4),+m,+d);if(s&&!j&&s<heute())s=gut(+heute().slice(0,4)+1,+m,+d);if(s)r.add(s)}
  return[...r].sort();
}
function muellForm(id){
  const m=D.muell[id]||{},h=heute(),x=Object.keys(m.x||{}).filter(s=>s>=h).sort(),nae=m.iv?mTage({...m,x:null},6):[];
  const d=fenster(id?m.t:'Tonne hinzufügen',`${id?'':`<div class="f"><div class="wahl neutral">${MART.map(([t])=>`<button type="button" data-d="art" data-v="${t}">${t}</button>`).join('')}</div></div>`}<label class="f"><span>Was wird abgeholt</span><input class="feld" name="t" maxlength="60" autocomplete="off" value="${esc(m.t)}"></label>
  <div class="f"><span>Farbe</span><div class="wahl" data-w="f">${MART.map(([t,f])=>`<button type="button" data-d="farbe" data-v="${f}" aria-pressed="${(m.f||MART[0][1])===f}" aria-label="Farbe wie ${t}" class="tf">${tonne(f)}</button>`).join('')}</div></div>
  <div class="zwei"><label class="f"><span>Wie oft</span><select class="feld" name="iv">${opt([['','Nur einzelne Tage'],['1','Jede Woche'],['2','Alle 2 Wochen'],['3','Alle 3 Wochen'],['4','Alle 4 Wochen'],['6','Alle 6 Wochen'],['8','Alle 8 Wochen']],String(m.iv||(id?'':'2')))}</select></label><label class="f" data-y="iv"><span>Nächste Abholung</span><input class="feld" type="date" name="d" value="${esc(nae[0]||m.d)}"></label></div>
  ${nae.length?`<div class="f" data-y="iv"><span>Verschoben, zum Beispiel wegen eines Feiertags?</span><div class="liste">${nae.map(s=>`<label class="zeile"><span class="txt">${langD(s)}${feiertag(s)?`<br><small class="spaet">${esc(feiertag(s))}, bitte prüfen</small>`:''}</span><input class="feld mv" type="date" data-alt="${s}" value="${s}" aria-label="Abholung vom ${langD(s)} verschieben"></label>`).join('')}</div></div>`:''}
  <label class="f"><span data-l="x">Einzelne Tage</span><textarea class="feld" name="x" rows="3" maxlength="4000" placeholder="12.1.2027, 9.2.2027">${x.map(mDatum).join(', ')}</textarea></label>`,`${id?'<button type="button" class="kn rot" data-d="weg">Löschen</button>':''}<button class="kn haupt">Speichern</button>`,(a,f,b,d)=>{
    const E=f.elements,farbe=c=>$$('[data-d=farbe]',f).forEach(x=>x.setAttribute('aria-pressed',x.dataset.v===c));
    if(a==='art'){E.t.value=b.dataset.v;farbe(mFarbe(b.dataset.v))}
    if(a==='farbe')farbe(b.dataset.v);
    if(a==='weg'){d.close();loeschen('muell',id,m.t+' gelöscht')}
    if(a==='ok'){
      const t=E.t.value.trim(),iv=+E.iv.value||'',neu=mLesen(E.x.value);if(!t)return fehl(f,'Bitte trag ein, was abgeholt wird.');
      if(iv&&!E.d.value)return fehl(f,'Bitte trag ein, wann das nächste Mal abgeholt wird.');
      if(E.x.value.trim()&&!neu.length)return fehl(f,'Ich erkenne kein Datum. Schreib die Tage so: 12.1.2027, 9.2.2027');
      if(!iv&&!neu.length)return fehl(f,'Bitte trag mindestens einen Tag ein.');
      const gleich=id&&iv===(m.iv||'')&&E.d.value===(nae[0]||m.d),set=setzen(m,{t,f:gewaehlt(f,'f')[0],iv,...(gleich?{}:{d:iv?E.d.value:'',ex:''})});
      const soll=new Set(neu);
      if(gleich)for(const i of $$('.mv',f))if(i.value!==i.dataset.alt){set['ex.'+i.dataset.alt]=1;if(i.value)soll.add(i.value)}
      for(const s of x)if(!soll.has(s))set['x.'+s]=null;
      for(const s of soll)if(!m.x?.[s])set['x.'+s]=1;
      d.close();tu({c:'muell',id:id||neuId('m'),neu:1,set});toast('Gespeichert: '+t);
    }
  });
  const f=$('form',d),lage=()=>{const w=!!f.elements.iv.value;$$('[data-y=iv]',f).forEach(e=>e.hidden=!w);$('[data-l=x]',f).textContent=w?'Zusätzliche Tage':'Abholtage'};
  f.elements.iv.onchange=lage;lage();
}
async function muellDatei(datei){
  let r;if(datei.size>1500000)return toast('Die Datei ist zu groß.');
  try{r=await api('kalenderdatei',{ics:await datei.text()},30)}catch(e){return toast(e.message)}
  if(!r.arten.length)return toast('In der Datei stehen keine Termine ab heute.');
  fenster('Abholtage übernehmen',`<p class="leise" style="margin-bottom:12px">Das steht in der Datei. Nimm weg, was ihr nicht braucht. Gibt es eine Tonne mit diesem Namen schon, werden ihre Tage ersetzt.</p><div class="liste">${r.arten.map(([t,L],i)=>`<label class="zeile">${tonne(mFarbe(t))}<span class="txt">${esc(t)}<br><small>${L.length===1?'1 Abholung':L.length+' Abholungen'}, nächste ${kurzD(L[0])}</small></span><input type="checkbox" name="m${i}" checked></label>`).join('')}</div>`,'<button class="kn haupt">Übernehmen</button>',(a,f,b,d)=>{
    if(a!=='ok')return;const W=r.arten.filter((_,i)=>f.elements['m'+i].checked);if(!W.length)return fehl(f,'Bitte wähl mindestens eine Tonne aus.');
    d.close();tu(W.map(([t,L],i)=>{const da=Object.entries(D.muell).find(([,m])=>m.t.toLowerCase()===t.toLowerCase());return{c:'muell',id:da?da[0]:neuId('m')+i,neu:1,set:{t,f:da?.[1].f||mFarbe(t),iv:null,d:null,ex:null,x:Object.fromEntries(L.map(s=>[s,1]))}}}));
    toast(W.length===1?'1 Tonne übernommen':W.length+' Tonnen übernommen');
  });
}
/* Essen */
function essenForm(s,k){
  const id='e'+s+'-'+k,e=D.essen[id]||{},alt={};
  for(const[i,x]of Object.entries(D.essen).sort((a,b)=>a[0]<b[0]?1:-1))if(i!==id&&x.t&&!alt[x.t.toLowerCase()])alt[x.t.toLowerCase()]=x;
  const V=Object.values(alt).slice(0,14);
  const d=fenster((k==='m'?'Mittagessen':'Abendessen')+' am '+TAGE[wtag(s)],`<label class="f"><span>Was gibt es</span><input class="feld" name="t" maxlength="120" autocomplete="off" value="${esc(e.t)}"></label>${V.length?`<div class="f"><span>Gab es schon</span><div class="wahl">${V.map((x,i)=>`<button type="button" data-d="alt" data-v="${i}">${esc(x.t)}</button>`).join('')}</div></div>`:''}<label class="f"><span>Zutaten, eine pro Zeile</span><textarea class="feld" name="z" rows="4" maxlength="2000" placeholder="500 g Faschiertes&#10;Spaghetti">${esc(e.z)}</textarea></label><label class="schalter"><span>Zutaten auf die Einkaufsliste</span><input type="checkbox" name="ek"></label>`,
  `${e.t?'<button type="button" class="kn rot" data-d="weg">Löschen</button>':''}<button class="kn haupt">Speichern</button>`,(a,f,b,dlg)=>{
    if(a==='alt'){const x=V[b.dataset.v];f.elements.t.value=x.t;f.elements.z.value=x.z||''}
    if(a==='weg'){dlg.close();loeschen('essen',id,'Gelöscht')}
    if(a==='ok'){const t=f.elements.t.value.trim(),z=f.elements.z.value.trim();if(!t)return fehl(f,'Bitte trag ein, was es gibt.');dlg.close();tu({c:'essen',id,neu:1,set:setzen(D.essen[id],{t,z})});if(f.elements.ek.checked&&z){const n=einkaufen(z);toast(n+(n===1?' Zutat steht':' Zutaten stehen')+' auf der Einkaufsliste')}}
  });
  if(!e.t&&!TAFEL)$('[name=t]',d).focus();
}
/* Google Kalender verbinden */
/* Schlüssel für eine private GitHub-Ablage; er wird nur gespeichert, wenn GitHub ihn annimmt */
function ghForm(){
  fenster('GitHub-Schlüssel',`<p class="leise" style="margin-bottom:14px">Damit holt die Familienzentrale Updates auch aus einer privaten Ablage. Der Schlüssel bleibt auf eurem Server und wird hier nicht mehr angezeigt.</p><div class="f"><span>So bekommst du ihn</span><ol style="padding-left:22px;line-height:1.5"><li>github.com/settings/personal-access-tokens öffnen und „Generate new token“ wählen.</li><li>Einen Namen vergeben und die Laufzeit festlegen.</li><li>„Only select repositories“ wählen, dann nur „Familienzentrale“.</li><li>Bei den Berechtigungen „Contents“ auf „Read-only“ stellen.</li><li>„Generate token“ tippen und den Schlüssel kopieren.</li></ol></div><label class="f"><span>Schlüssel</span><input class="feld" type="password" name="s" maxlength="260" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="github_pat_…"></label>`,`${links?.gh?'<button type="button" class="kn rot" data-d="weg">Entfernen</button>':''}<button class="kn haupt">Prüfen und speichern</button>`,async(a,f,b,d)=>{
    if(a!=='ok'&&a!=='weg')return;const s=f.elements.s.value.trim(),k=$('.haupt',f);
    if(a==='ok'&&!s)return fehl(f,'Bitte füg den Schlüssel von GitHub ein.');
    k.disabled=true;
    try{await api('update',{was:'schluessel',s:a==='weg'?'':s});links.gh=a==='ok';d.close();toast(a==='ok'?'Schlüssel ist gespeichert':'Schlüssel ist entfernt');upd=null;zeig();updSehen()}catch(e){k.disabled=false;fehl(f,e.message)}
  });
}
const gWer=p=>`<div class="f"><span>Für wen</span><div class="wahl" data-w="p">${[...leute(),{id:'',n:'Alle',f:'#b9c6d2'}].map(x=>`<button type="button" data-d="wer" data-v="${x.id}" aria-pressed="${x.id===p}" style="--f:${esc(x.f)}">${esc(x.n)}</button>`).join('')}</div></div>`;
const gListen=(...x)=>`<ol style="padding-left:22px;line-height:1.5">${x.map(t=>`<li>${t}</li>`).join('')}</ol>`;
/* Schlüssel des Dienstkontos: einmalig, danach reicht das Freigeben der Kalender */
function gKontoForm(p,c){
  fenster('Google-Schlüssel einrichten',`<p class="leise" style="margin-bottom:14px">Damit die Familienzentrale in Google schreiben darf, braucht sie einen eigenen Zugang. Das ist einmal am Computer zu machen und kostet nichts.</p><div class="f"><span>So geht es</span>${gListen('console.cloud.google.com öffnen, anmelden und ein neues Projekt anlegen, z. B. „Familienzentrale“.','Oben nach „Google Calendar API“ suchen und „Aktivieren“ wählen.','Im Menü „IAM und Verwaltung“, dann „Dienstkonten“, „Dienstkonto erstellen“. Ein Name reicht, Rollen sind nicht nötig.','Das neue Dienstkonto anklicken, „Schlüssel“, „Schlüssel hinzufügen“, „Neuen Schlüssel erstellen“, „JSON“. Eine Datei wird heruntergeladen.')}</div><label class="f"><span>Diese Datei auswählen</span><input class="feld" type="file" name="s" accept=".json,application/json"></label><p class="leise">Der Schlüssel bleibt auf eurem Server und wird nicht mehr angezeigt. Lösch die Datei danach und schick sie niemandem.</p>`,'<button class="kn haupt">Prüfen und speichern</button>',async(a,f,b,d)=>{
    if(a!=='ok')return;const x=f.elements.s.files[0],k=$('.df .haupt',f);if(!x)return fehl(f,'Bitte wähl die JSON-Datei aus.');if(x.size>20000)return fehl(f,'Das ist nicht die richtige Datei.');
    k.disabled=true;k.textContent='Wird geprüft …';
    try{const r=await api('google',{was:'konto',s:await x.text()},40);gListe=r.liste;gKonto=r.konto;zeig();toast('Der Schlüssel funktioniert');gForm(p,c)}catch(e){k.disabled=false;k.textContent='Prüfen und speichern';fehl(f,e.message)}
  });
}
function gForm(p='',c='',nur=0){
  if(!nur&&!gKonto&&gListe===null)return api('google').then(r=>{gListe=r.liste;gKonto=r.konto;gForm(p,c)}).catch(e=>toast(e.message));
  const art=`<div class="f"><div class="reiter"><button type="button" data-d="art" data-v="" aria-pressed="${!nur}">Lesen und schreiben</button><button type="button" data-d="art" data-v="1" aria-pressed="${!!nur}">Nur lesen</button></div></div>`;
  fenster('Google Kalender verbinden',art+gWer(p)+(nur?`<div class="f"><span>So findest du die Adresse</span>${gListen('Am Computer calendar.google.com öffnen. In der App geht es nicht.','Zahnrad, dann Einstellungen.','Links den Kalender anklicken, dann „Kalender integrieren“.','„Privatadresse im iCal-Format“ kopieren. Sie heißt manchmal auch „Geheime Adresse“.')}</div>
  <label class="f"><span>Adresse einfügen</span><input class="feld" name="a" autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="https://calendar.google.com/calendar/ical/…"></label><p class="leise">Die Adresse bleibt am Server und wird nirgends angezeigt. Gib sie sonst niemandem.</p>`:!gKonto?'<p>Dafür fehlt noch der Google-Schlüssel. Er wird einmal für die ganze Familie eingerichtet.</p>':`<div class="f"><span>Kalender freigeben</span>${gListen('Am Computer calendar.google.com öffnen, mit dem Konto, dem der Kalender gehört.','Zahnrad, Einstellungen, links den Kalender anklicken.','Bei „Für bestimmte Personen freigeben“ diese Adresse hinzufügen und „Änderungen an Terminen vornehmen“ wählen:')}<div class="adr" style="margin:8px 0"><input class="feld" id="gk" readonly value="${esc(gKonto)}" aria-label="Adresse der Familienzentrale"><button type="button" class="kn" data-d="kopie">Kopieren</button></div></div>
  <label class="f"><span>Kalender-ID</span><input class="feld" name="c" autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="name@gmail.com" value="${esc(c)}"></label><p class="leise">Beim Hauptkalender ist das die Gmail-Adresse. Bei anderen steht sie unter „Kalender integrieren“. Eure kommenden Termine werden nach dem Verbinden in den Kalender eingetragen.</p>`),`<button class="kn haupt">${!nur&&!gKonto?'Schlüssel einrichten':'Verbinden'}</button>`,async(a,f,b,d)=>{
    if(a==='wer')$$('[data-d=wer]',f).forEach(x=>x.setAttribute('aria-pressed',x===b));
    const w=$('[data-d=wer][aria-pressed=true]',f);
    if(a==='kopie')return A.kopie({id:'gk'});
    if(a==='art')return gForm(w?w.dataset.v:null,f.elements.c?.value||c,b.dataset.v?1:0);
    if(a==='ok'){
      if(!nur&&!gKonto)return gKontoForm(w?w.dataset.v:null,c);
      const u=f.elements[nur?'a':'c'].value.trim(),k=$('.df .haupt',f);if(!w)return fehl(f,'Bitte wähl aus, zu wem der Kalender gehört.');if(!u)return fehl(f,nur?'Bitte füg die Adresse ein.':'Bitte trag die Kalender-ID ein.');
      k.disabled=true;k.textContent='Wird verbunden …';
      try{gListe=(await api('google',nur?{was:'neu',p:w.dataset.v,a:u}:{was:'schreib',p:w.dataset.v,c:u},40)).liste;d.close();zeig();
        if(nur){toast(gListe.at(-1).anz+' Termine aus Google übernommen');extern()}else{toast('Verbunden. Die Termine werden abgeglichen.');await extern(1);gListe=(await api('google')).liste;if(sicht==='mehr')zeig()}}
      catch(e){if(!$('.df .haupt',f))return toast(e.message);k.disabled=false;k.textContent='Verbinden';fehl(f,e.message)}
    }
  });
}
/* Person */
function persForm(id){
  const e=id?D.pers[id]:{f:FARBEN.find(f=>!leute().some(p=>p.f===f))||FARBEN[0]};
  fenster(id?e.n:'Neue Person',`<label class="f"><span>Name</span><input class="feld" name="n" maxlength="30" autocomplete="off" value="${esc(e.n)}"></label><div class="f"><span>Farbe</span><div class="farben" data-w="f">${FARBEN.map((f,i)=>`<button type="button" data-d="farbe" data-v="${f}" aria-label="Farbe ${i+1}" aria-pressed="${f===e.f}" style="--f:${f}"></button>`).join('')}</div></div><label class="schalter"><span>Fährt selbst<small>wird beim Bringen und Holen vorgeschlagen</small></span><input type="checkbox" name="fahr" ${e.fahr?'checked':''}></label>${id&&!TAFEL?'<button type="button" class="kn klein" data-d="google">Google Kalender verbinden</button>':''}`,
  `${id&&leute().length>1?'<button type="button" class="kn rot" data-d="weg">Entfernen</button>':''}<button class="kn haupt">Speichern</button>`,(a,f,b,d)=>{
    if(a==='google')return gForm(id);
    if(a==='farbe')$$('[data-w=f] button',f).forEach(x=>x.setAttribute('aria-pressed',x===b));
    if(a==='weg'){d.close();tu({c:'pers',id,set:{weg:1}});toast(e.n+' entfernt',()=>tu({c:'pers',id,set:{weg:null}}))}
    if(a==='ok'){const n=f.elements.n.value.trim();if(!n)return fehl(f,'Bitte trag einen Namen ein.');d.close();const set=setzen(id?e:null,{n,f:gewaehlt(f,'f')[0],fahr:f.elements.fahr.checked?1:''});if(!id)set.o=Math.max(0,...alleP().map(p=>p.o||0))+1;tu({c:'pers',id:id||neuId('p'),...(id?{}:{neu:1}),set})}});
}

/* ---------- Klicks ---------- */
/*@@MODULE@@*/
const A={...reiseKlicks,updSehen:()=>{upd=null;zeig();updSehen()},updHolen:(b,k)=>updTun('holen',k),
  updZurueck:async(b,k)=>{if(await frage('Vorige Version zurückholen?','Eure Einträge bleiben erhalten. Neue Funktionen sind dann vorerst weg.','Zurückholen'))updTun('zurueck',$('[data-a=updZurueck]')||k)},gNeu:b=>gForm(b.p??null,b.v||''),gKonto:()=>gKontoForm(null,''),ghNeu:()=>ghForm(),
  gWeg:async b=>{const g=gListe.find(x=>x.id===b.id);if(!await frage('Verbindung trennen?','Die Termine aus '+(g?.n||'diesem Kalender')+' verschwinden aus der Familienzentrale. In Google bleibt alles, wie es ist.'+(g?.w?' Auch eure Termine, die schon dort stehen.':''),'Trennen',1))return;try{gListe=(await api('google',{was:'weg',id:b.id})).liste;zeig();extern()}catch(e){toast(e.message)}},
  geh:b=>geh(b.k),filter:b=>{filter=filter===b.id?'':b.id;zeig()},
  term:b=>terminZeigen(b.id,b.s),neuT:b=>terminForm(null,{d:b.s,von:b.v||'',p:filter?[filter]:[]}),tagAuf:b=>{kalArt='monat';mTag=b.s;mAb=b.s.slice(0,7)+'-01';zeig()},
  fahrer:b=>fahrerWahl(b.id,b.s,b.k),aufg:b=>aufgForm(b.id,b.s?{d:b.s}:{}),planen:b=>planen(b.id),aufgArt:b=>{aufgArt=b.k;LS.s('aufgArt',b.k);zeig()},wBl:b=>{wAb=+b.n?plus(wAb,+b.n):heute();zeig()},essen:b=>essenForm(b.s,b.k),pers:b=>persForm(b.id),
  haken:b=>{const a=D.aufg[b.id];if(!a)return;tu({c:'aufg',id:b.id,set:a.w?{['e.'+b.s]:a.e?.[b.s]?null:1}:{fertig:a.fertig?null:heute()}})},
  kauf:b=>{const e=D.eink[b.id];if(!e)return;const m=e.menge||null;tu({c:'eink',id:b.id,set:{offen:null,menge:null,am:new Date().toISOString()}});toast(e.t+' gekauft',()=>tu({c:'eink',id:b.id,set:{offen:1,menge:m}}))},
  laden2:b=>{eLaden=b.v;zeig()},abtFolge:()=>abtForm(),angebote:()=>angebote(),preisNeu:()=>preisNeu(1),bio:()=>tu({c:'opt',id:'bio',neu:1,set:{aus:D.opt.bio?.aus?null:1}}),eTeil:b=>{eTeil=b.k;zeig();scrollTo(0,0)},bonScan:()=>bonScan(),ausgNeu:()=>ausgForm(),ausg:b=>ausgForm(b.id),ausgWer:b=>{aWer=b.v;zeig()},ausgMon:b=>{const m=b.s||monPlus(aMon,+b.n);if(m.slice(0,7)<=heute().slice(0,7))aMon=m;zeig()},muell:b=>muellForm(b.id),
  raus:b=>{const L=muellAm(b.s).filter(([,m])=>!m.raus?.[b.s]),o=v=>L.map(([id])=>({c:'muell',id,set:{['raus.'+b.s]:v}}));tu(o(1));toast(mNamen(L)+(L.length===1?' ist draußen':' sind draußen'),()=>tu(o(null)))},
  muellDatei:()=>{const i=$('#mdatei');i.onchange=()=>{const f=i.files[0];i.value='';if(f)muellDatei(f)};i.click()},
  wieder:b=>tu({c:'eink',id:b.id,set:{offen:1,am:new Date().toISOString()}}),einkEdit:b=>einkEdit(b.id),
  tageAuf:()=>{kalArt='tage';geh('kal');scrollTo(0,0)},gebNeu:b=>terminForm(null,{d:'',von:'',p:[b.id],art:'geb',t:pname(b.id)}),cdNeu:()=>terminForm(null,{d:'',von:'',p:[],cd:1}),
  kalArt:b=>{kalArt=b.k;LS.s('kalArt',kalArt);zeig()},mTag:b=>{mTag=b.s;if(b.s.slice(0,7)!==mAb.slice(0,7))mAb=b.s.slice(0,7)+'-01';zeig()},
  blatt:b=>{const n=+b.n;if(kalArt==='monat'){if(!n){mAb=heute().slice(0,7)+'-01';mTag=heute()}else{const d=dt(mAb);d.setUTCMonth(d.getUTCMonth()+n);mAb=iso(d);mTag=mAb.slice(0,7)===heute().slice(0,7)?heute():mAb}}else ab=n?plus(ab,7*n):heute();zeig()},
  eBl:b=>{eAb=+b.n?plus(eAb,+b.n):heute();zeig()},
  zutaten:()=>{const z=[];for(let i=0;i<7;i++)for(const k of'ma'){const m=slot(plus(eAb,i),k);if(m?.z)z.push(m.z)}if(!z.length)return toast('In dieser Woche sind noch keine Zutaten eingetragen.');const n=einkaufen(z.join('\n'));toast(n+(n===1?' Zutat steht':' Zutaten stehen')+' auf der Einkaufsliste')},
  thema:b=>{LS.s('thema',b.k);thema();zeig()},
  kopie:async b=>{const i=document.getElementById(b.id);i.focus();i.select();let ok=false;try{await navigator.clipboard.writeText(i.value);ok=true}catch{try{ok=document.execCommand('copy')}catch{}}toast(ok?'Kopiert':'Bitte die markierte Adresse selbst kopieren')},
  linkneu:async b=>{if(!await frage('Neue Adresse erzeugen?',b.k==='tafel'?'Die alte Adresse funktioniert dann nicht mehr. Du musst die neue in Home Assistant eintragen.':'Das alte Abo wird nicht mehr aktualisiert. Du musst die neue Adresse überall neu eintragen.','Neu erzeugen'))return;try{links=await api('linkneu',{was:b.k});zeig();toast('Neue Adresse ist fertig')}catch(e){toast(e.message)}},
  sichern:()=>{const a=document.createElement('a');a.href=URL.createObjectURL(new Blob([JSON.stringify(D)],{type:'application/json'}));a.download='familienzentrale-'+heute()+'.json';a.click();setTimeout(()=>URL.revokeObjectURL(a.href),5000)},
  laden:()=>{const i=$('#datei');i.onchange=async()=>{const f=i.files[0];if(!f)return;let d;try{d=JSON.parse(await f.text())}catch{return toast('Das ist keine Sicherung der Familienzentrale.')}if(!await frage('Sicherung einspielen?','Alles, was jetzt eingetragen ist, wird durch den Stand aus der Datei ersetzt.','Ersetzen',1))return;try{const r=await api('import',{d});q=[];LS.s('q',q);srv=norm(r.d);LS.s('d',srv);bauen();zeig();toast('Sicherung eingespielt')}catch(e){toast(e.message)}};i.click()},
  pwneu:()=>fenster('Passwort ändern','<label class="f"><span>Altes Passwort</span><input class="feld" type="password" name="alt" autocomplete="current-password"></label><label class="f"><span>Neues Passwort, mindestens 8 Zeichen</span><input class="feld" type="password" name="pw" autocomplete="new-password"></label>','<button class="kn haupt">Passwort ändern</button>',async(a,f,b,d)=>{try{await api('passwort',{alt:f.elements.alt.value,pw:f.elements.pw.value});d.close();toast('Passwort geändert');geh('mehr')}catch(e){fehl(f,e.message)}}),
  abmelden:async()=>{if(!await frage('Dieses Gerät abmelden?',q.length?'Achtung: Einige Änderungen sind noch nicht am Server gespeichert und gehen verloren.':'Zum Anmelden brauchst du wieder das Passwort.','Abmelden'))return;try{await api('ab')}catch{}for(const k of['tok','d','q','ext'])LS.d(k);location.reload()}
};
document.addEventListener('click',e=>{const b=e.target.closest('[data-a]');if(b&&!b.closest('dialog'))A[b.dataset.a]?.(b.dataset,b)});
document.addEventListener('submit',e=>{const f=e.target;if(f.dataset.f==='eink'){e.preventDefault();const i=$('#einkNeu'),t=i.value;i.value='';if(t.trim())einkaufen(t);$('#einkNeu').focus()}
  if(f.dataset.f==='pack'){e.preventDefault();const i=$('#packNeu'),t=i.value.trim();i.value='';if(t)packDazu(t);$('#packNeu').focus()}
  if(f.dataset.f==='aufg'){e.preventDefault();const i=$('#aufgNeu'),t=i.value.trim();i.value='';if(t)tu({c:'aufg',id:neuId('a'),neu:1,set:{t,...(filter?{p:[filter]}:{})}});$('#aufgNeu').focus()}});
// Am PC: Aufgabe mit der Maus auf einen Tag ziehen
let zieh='';
document.addEventListener('dragstart',e=>{const z=e.target.closest?.('[data-zieh]');if(z){zieh=z.dataset.zieh;e.dataTransfer.effectAllowed='move';e.dataTransfer.setData('text/plain',D.aufg[zieh]?.t||'')}});
document.addEventListener('dragover',e=>{const t=zieh&&e.target.closest?.('[data-tag]');$$('.ziel').forEach(x=>x!==t&&x.classList.remove('ziel'));if(t){e.preventDefault();t.classList.add('ziel')}});
document.addEventListener('drop',e=>{const t=zieh&&e.target.closest?.('[data-tag]');if(t){e.preventDefault();const s=t.dataset.tag;if(s&&s<heute())toast('Dieser Tag ist schon vorbei.');else legen(zieh,s)}});
document.addEventListener('dragend',()=>{zieh='';$$('.ziel').forEach(x=>x.classList.remove('ziel'))});
document.addEventListener('change',e=>{if(e.target.dataset.c==='packAus'){packAus=e.target.checked;zeig()}if(e.target.dataset.c==='icalWer'){icalWer=e.target.value;zeig()}});

/* ---------- Tür ---------- */
const schild='<div class="schild"><b>Familie</b></div>';
async function tuer(){
  document.body.classList.remove('da');$$('#kopf,#main,body>#nav,dialog').forEach(x=>x.remove());
  let da=true;try{da=(await api('status')).da}catch(e){document.body.innerHTML=`<div class="tuer">${schild}<div class="fehler">${esc(e.message)}</div><button class="kn haupt" onclick="location.reload()">Noch einmal versuchen</button></div>`;return}
  document.body.innerHTML=`<form class="tuer" novalidate>${schild}<h1>${da?'Anmelden':'Familienzentrale einrichten'}</h1><p>${da?'Mit eurem Familienpasswort. Dieses Gerät bleibt danach angemeldet.':'Leg ein gemeinsames Passwort für die ganze Familie fest.'}</p><div class="fehler" role="alert" hidden></div>${da?'':'<label class="f"><span>Einrichtungscode, steht am Server in daten/einrichtungscode.php</span><input class="feld" name="code" autocomplete="off" autocapitalize="none"></label>'}<label class="f"><span>${da?'Passwort':'Neues Passwort, mindestens 8 Zeichen'}</span><input class="feld" type="password" name="pw" autocomplete="${da?'current':'new'}-password"></label><button class="kn haupt">${da?'Anmelden':'Einrichten'}</button></form>`;
  const f=$('form');
  f.onsubmit=async e=>{e.preventDefault();e.stopPropagation();const b=$('button',f);b.disabled=true;
    try{const u=navigator.userAgent,r=await api(da?'login':'start',{pw:f.elements.pw.value,code:f.elements.code?.value,g:/iPad|iPhone|Android|Windows|Mac|Linux/.exec(u)?.[0]||'Gerät'});tok=r.token;LS.s('tok',tok);document.body.innerHTML='';srv=norm({});geladen=false;laeuft=false;await sync();if(!da){geh('mehr');toast('Fertig. Prüf bitte gleich, wer selbst fährt.')}else geh('heute');extern()}
    catch(x){b.disabled=false;const y=$('.fehler',f);if(!y)throw x;y.hidden=false;y.textContent=x.message}};
}
function tuerTafel(){document.body.innerHTML=`<div class="tuer">${schild}<h1>Diese Adresse gilt nicht mehr</h1><p>Öffne ${esc(ORT)} im Browser, melde dich an und kopiere in den Einstellungen die neue Adresse für Home Assistant.</p></div>`}

/* ---------- Start ---------- */
const dunkelMQ=matchMedia('(prefers-color-scheme:dark)');
function thema(){const t=LS.g('thema')||'auto';document.documentElement.dataset.t=t==='auto'?(dunkelMQ.matches?'dunkel':'hell'):t;$('meta[name=theme-color]').content=getComputedStyle(document.documentElement).getPropertyValue('--grund')}
dunkelMQ.addEventListener?.('change',thema);thema();
let letzt=Date.now(),tagJetzt=heute(),minJetzt=jetzt();
for(const e of['pointerdown','keydown','scroll'])addEventListener(e,()=>letzt=Date.now(),{passive:true});
// In einem eingebetteten Fenster steht die Breite beim Start manchmal noch nicht fest
const masz=()=>{const b=innerWidth>=900;if(innerWidth&&b!==breit){breit=b;if($('#main'))zeig()}};
addEventListener('resize',masz);if(window.ResizeObserver)new ResizeObserver(masz).observe(document.documentElement);
setInterval(()=>{
  if(document.hidden||!tok)return;
  masz();
  const u=$('#uhr');if(u)u.textContent=jetzt();jetztLinie();
  if(heute()!==tagJetzt){const a=tagJetzt;tagJetzt=heute();if(ab===a)ab=tagJetzt;if(eAb===a)eAb=tagJetzt;if(wAb===a)wAb=tagJetzt;if(mTag===a){mTag=tagJetzt;mAb=mTag.slice(0,7)+'-01'}memo={};zeig()}
  else if(jetzt()!==minJetzt&&sicht==='heute'&&!$('dialog[open]')){minJetzt=jetzt();zeig()}
  if(TAFEL&&Date.now()-letzt>18e4&&(sicht!=='heute'||scrollY>0||$('dialog[open]'))){$$('dialog[open]').forEach(d=>d.close());letzt=Date.now();geh('heute')}
},5000);
setInterval(()=>{if(!document.hidden)sync().then(()=>{if(Date.now()-extAm>(ext.w?9e3:12e4))extern()})},10000);
addEventListener('visibilitychange',()=>{if(!document.hidden)sync().then(()=>{if(ext.w)extern()})});addEventListener('online',()=>sync());
if('serviceWorker'in navigator&&!TAFEL)navigator.serviceWorker.register('./?sw=1').catch(()=>{});
if(tok){bauen();zeig();sync().then(()=>{extern();if(!geladen&&tok&&!$('#main'))document.body.innerHTML=`<div class="tuer">${schild}<div class="fehler">Keine Verbindung zum Server.</div><button class="kn haupt" onclick="location.reload()">Noch einmal versuchen</button></div>`})}else tuer();
