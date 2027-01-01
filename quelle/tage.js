/* ---------- Tage bis: Geburtstage, Feste, Ferien und eigene Countdowns auf einen Blick ---------- */
const montagNach=s=>plus(s,(8-wtag(s))%7);
/* Ferien in Wien und Niederösterreich nach den festen Regeln, für Jahre, zu denen noch nichts im Kalender steht */
function ferienRegel(j){
  const o=Object.entries(feiertage(j)).find(x=>x[1]==='Ostermontag')[0],sep=montagNach(j+'-09-01'),sa=plus(j+'-06-28',(6-wtag(j+'-06-28')+7)%7);
  return[['Semesterferien',montagNach(j+'-02-01'),plus(montagNach(j+'-02-01'),5)],['Osterferien',plus(o,-9),o],['Pfingstferien',plus(o,47),plus(o,49)],['Sommerferien',sa,plus(sep,-1)],['Herbstferien',j+'-10-27',j+'-10-31'],['Weihnachtsferien',wtag(j+'-12-23')===1?j+'-12-23':j+'-12-24',(j+1)+'-01-06']];
}
function tageBis(){
  const h=heute(),J=+h.slice(0,4),T=Object.entries(D.term),naechster=e=>{for(let i=0;i<=400;i++){const s=plus(h,i);if(beginnt(e,s))return s;if(!e.w&&s>e.d)return''}return''},nah=L=>L.sort((a,b)=>a.s<b.s?-1:a.s>b.s?1:0);
  const geb=[];for(const[id,e]of T)if(e.art==='geb'){const s=naechster(e);if(s)geb.push({s,t:titel({e,s}).replace(/ hat Geburtstag$/,''),a:'term',id,f:wer(e.p)[0]||leute().find(p=>p.n.toLowerCase()===(e.t||'').trim().toLowerCase())?.id,n0:(e.t||'').toLowerCase()})}
  /* Geburtstage, die nur im Google Kalender stehen */
  for(const[id,e]of Object.entries(ext.e||{}).sort((a,b)=>a[1].d<b[1].d?-1:1))if(e.d>=h&&!e.von&&/geburtstag/i.test(e.t||'')&&!/party|feier|einladung|geschenk/i.test(e.t)&&!geb.some(g=>g.n0===e.t.toLowerCase()||g.n0&&e.t.toLowerCase().includes(g.n0)))geb.push({s:e.d,t:e.t,a:'term',id,n0:e.t.toLowerCase(),f:wer(e.p)[0]});
  const jahr=f=>f(J)>=h?f(J):f(J+1),ostern=j=>plus(Object.entries(feiertage(j)).find(x=>x[1]==='Ostermontag')[0],-1);
  const feste=[{t:'Ostern',s:jahr(ostern)},{t:'Halloween',s:jahr(j=>j+'-10-31')},{t:'Weihnachten',s:jahr(j=>j+'-12-24')},{t:'Silvester',s:jahr(j=>j+'-12-31')}];
  const F=T.filter(([,e])=>e.art==='ferien'&&(e.bis||e.d)>=h).sort((a,b)=>a[1].d<b[1].d?-1:1),ferien=[],da=new Set;
  for(const[id,e]of F){const k=(e.t||'').toLowerCase();if(da.has(k))continue;da.add(k);ferien.push({t:e.t,s:e.d,bis:e.bis||e.d,a:'term',id})}
  for(const[t,s,bis]of[...ferienRegel(J-1),...ferienRegel(J),...ferienRegel(J+1)]){const k=t.slice(0,5).toLowerCase();if(bis<h||[...da].some(x=>x.includes(k)))continue;da.add(t.toLowerCase());ferien.push({t,s,bis,vor:1})}
  const mehr=reisen().filter(([,x])=>x.d&&x.d>=h).map(([id,x])=>({t:rTitel(x),s:x.d,a:'reise',id}));
  for(const[id,e]of T)if(e.cd&&e.art!=='geb'&&e.art!=='ferien'){const s=naechster(e);if(s)mehr.push({t:titel({e,s}),s,a:'term',id})}
  return{geb:nah(geb),feste:nah(feste),ferien:nah(ferien),mehr:nah(mehr)};
}
function tageAnsicht(){
  const h=heute(),L=tageBis(),ohne=L.geb.length>=4?[]:leute().filter(p=>!L.geb.some(g=>g.f===p.id||g.n0.includes(p.n.toLowerCase())));
  const karte=(x,gross)=>{
    const jetzt=x.bis&&x.s<=h,n=diff(h,jetzt?x.bis:x.s),dat=x.bis?kurzD(x.s)+' bis '+kurzD(x.bis):langD(x.s),z=jetzt?n+1:n;
    const i=`<span class="tbn">${!jetzt&&!n?'<b class="w">Heute</b>':`<b>${z}</b><small>${z===1?'Tag':'Tage'}</small>`}</span><span class="tbt"><b>${esc(x.t)}</b><small>${jetzt?'Läuft gerade, noch '+(n?'bis '+kurzD(x.bis):'heute'):dat}${x.vor?', voraussichtlich':''}</small></span>`,k=`class="tb${gross?' gross':''}"${x.f?` style="--k:${stark(pfarbe(x.f))}"`:''}`;
    return x.a?`<button ${k} data-a="${x.a}" data-id="${x.id}" data-s="${x.s}">${i}</button>`:`<div ${k}>${i}</div>`};
  const teil=(t,A,leer='')=>A.length||leer?`<section><h2>${t}</h2>${A.length?`<div class="tbs">${A.map(x=>karte(x)).join('')}</div>`:''}${leer}</section>`:'',erst=[...L.geb,...L.feste,...L.ferien,...L.mehr].filter(x=>x.s>=h).sort((a,b)=>a.s<b.s?-1:1)[0];
  return`<div class="tbseite">${erst?`<section><h2>Als Nächstes</h2>${karte(erst,1)}</section>`:''}
  ${teil('Geburtstage',L.geb,ohne.length?`<p class="leise" style="margin:${L.geb.length?12:0}px 0 8px">${L.geb.length?'Hier fehlt noch das Datum. Tipp auf den Namen:':'Tipp auf einen Namen und trag den Geburtstag ein:'}</p><div class="knr">${ohne.map(p=>`<button class="kn klein" data-a="gebNeu" data-id="${p.id}">${ic('plus')}${esc(p.n)}</button>`).join('')}</div>`:'')}
  ${teil('Feste',L.feste)}${teil('Ferien',L.ferien)}${teil('Außerdem',L.mehr)}
  <button class="kn" data-a="cdNeu">${ic('plus')}Eigenen Countdown anlegen</button></div>`;
}
