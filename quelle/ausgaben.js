/* ---------- Ausgaben: Einkäufe mit Zahler, Statistik je Monat, Preise aus Rechnungen ---------- */
const AKAT=[['lebensmittel','Lebensmittel'],['drogerie','Drogerie und Haushalt'],['essen','Essen gehen'],['auto','Auto und Tanken'],['wohnen','Wohnen und Garten'],['kinder','Kinder'],['freizeit','Freizeit'],['gesundheit','Gesundheit'],['kleidung','Kleidung'],['tier','Haustier'],['sonst','Sonstiges']],akat=k=>AKAT.find(x=>x[0]===k)?.[1]||'Sonstiges';
let aMon=heute().slice(0,7)+'-01',aWer='';
const monPlus=(s,n)=>{const d=dt(s);d.setUTCMonth(d.getUTCMonth()+n);return iso(d)};
const geld=n=>(n<0?'−':'')+Math.abs(n).toFixed(2).replace('.',',').replace(/\B(?=(\d{3})+(?!\d))/g,'.')+' €',geldK=n=>n>=1000?Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g,'.'):String(Math.round(n));
/* Wörter vergleichbar machen, gleiche Dinge unter einem Namen */
const pnorm=t=>t.toLowerCase().replace(/ä/g,'ae').replace(/ö/g,'oe').replace(/ü/g,'ue').replace(/ß/g,'ss').normalize('NFD').replace(/[^a-z0-9]+/g,' ').replace(/toiletten ?papier|wc papier/g,'klopapier').replace(/tomaten?\b/g,'paradeiser').replace(/kartoffeln?/g,'erdaepfel').replace(/\bsahne/g,'obers').replace(/jogurt/g,'joghurt').replace(/\baepfel/g,'apfel').replace(/zahncreme/g,'zahnpasta').replace(/haushaltsrolle/g,'kuechenrolle').trim();
const pstamm=w=>w.length>4?w.replace(/(?:en|n|e)$/,''):w,FUELL=/^(?:bio|frische?[rs]?|und|mit|fuer|vom|von|der|die|das|\d+\w{0,3})$/;
function bonPasst(it,abt,po){
  const q=pnorm(it).split(' ').filter(w=>w.length>1&&!FUELL.test(w)).map(pstamm),W=pnorm(po).split(' ').map(pstamm);if(!q.length)return false;
  if(!q.every(s=>W.some(w=>w===s||s.length>3&&w.endsWith(s)||w.length>4&&s.startsWith(w))))return false;
  const a=abtVon(po);return!abt||abt==='Sonstiges'||a==='Sonstiges'||a===abt;
}
const bonMasse=t=>{const m=t.match(/(\d+(?:[.,]\d+)?)\s?(kg|dag|dkg|g|ml|cl|l)\b/i);if(!m)return{};const n=+m[1].replace(',','.'),[e,f]={kg:['g',1000],dag:['g',10],dkg:['g',10],g:['g',1],ml:['ml',1],cl:['ml',10],l:['ml',1000]}[m[2].toLowerCase()];return n>0?{e,q:n*f}:{}};
/* Alle bezahlten Artikel, die neuesten zuerst */
const bonAlle=()=>memo.bon??=Object.values(D.ausg).filter(a=>a.l&&a.pos&&a.d>plus(heute(),-365)).sort((a,b)=>a.d<b.d?1:-1).flatMap(a=>Object.values(a.pos).filter(x=>x?.p>0&&x.t&&x.z!=='-').map(x=>({k:pk(a.l),n:a.l,d:a.d,t:x.t,z:x.z,...(x.kg?{p:rund(x.p/x.kg),e:'g',q:1000}:{p:rund(x.p/(x.m||1)),...bonMasse(x.t)})})));
const bonPreise=(e,id)=>{const M=memo.bonp??={};if(M[id])return M[id];const r={},n=e.t.toLowerCase();for(const x of bonAlle())if(!r[x.k]&&(x.z?x.z===n:bonPasst(e.t,e.abt,x.t)))r[x.k]=x;return M[id]=r};
/* Zu welchem Artikel gehört eine Zeile der Rechnung: wie beim letzten Mal, sonst nach dem Namen */
function bonZu(t){
  const n=pnorm(t),f=Object.values(D.ausg).sort((a,b)=>a.d<b.d?1:-1).flatMap(a=>Object.values(a.pos||{})).find(x=>x?.z&&pnorm(x.t||'')===n);if(f)return f.z;
  return Object.values(D.eink).filter(e=>bonPasst(e.t,e.abt,t)).sort((a,b)=>b.t.length-a.t.length||(b.offen||0)-(a.offen||0))[0]?.t.toLowerCase()||'';
}
function ausgAnsicht(){
  const alle=Object.entries(D.ausg).filter(([,a])=>a.d&&isFinite(a.s)),zahler=[...leute().map(p=>p.id),''].filter(x=>alle.some(([,a])=>(a.w&&D.pers[a.w]?a.w:'')===x)),von=a=>a.w&&D.pers[a.w]?a.w:'';
  if(aWer&&!zahler.includes(aWer))aWer='';
  const F=alle.filter(([,a])=>!aWer||von(a)===aWer),je={};for(const[,a]of F)je[a.d.slice(0,7)]=rund((je[a.d.slice(0,7)]||0)+a.s);
  const m=aMon.slice(0,7),M=F.filter(([,a])=>a.d.slice(0,7)===m).sort((a,b)=>a[1].d<b[1].d?1:a[1].d>b[1].d?-1:(b[1].am||'')<(a[1].am||'')?-1:1),ges=je[m]||0,vm=monPlus(aMon,-1),vor=je[vm.slice(0,7)]||0;
  const gruppe=(f,name)=>{const z={};for(const[,a]of M){const k=f(a);z[k]=rund((z[k]||0)+a.s)}return Object.entries(z).sort((a,b)=>b[1]-a[1]).map(([k,v])=>[name(k),v])};
  const balken=(t,L,rest=7)=>{if(!L.length)return'';if(L.length>rest+1)L=[...L.slice(0,rest),['Übrige',rund(L.slice(rest).reduce((a,x)=>a+x[1],0))]];const mx=Math.max(...L.map(x=>x[1]),.01);return`<section class="stat"><h3>${t}</h3><dl>${L.map(([n,v])=>`<div><dt>${esc(n)}</dt><dd><b>${geld(v)}</b><small>${ges>0?Math.round(v/ges*100)+' %':''}</small></dd><i style="width:${Math.max(0,v/mx*100).toFixed(1)}%"></i></div>`).join('')}</dl></section>`};
  const MO=Array.from({length:12},(_,i)=>monPlus(heute().slice(0,7)+'-01',i-11)),mx=Math.max(...MO.map(x=>je[x.slice(0,7)]||0),1);
  return`<div class="knr" style="margin-bottom:14px"><button class="kn haupt" data-a="bonScan">${ic('bon')}Rechnung scannen</button><button class="kn" data-a="ausgNeu">Eintragen</button></div>
  ${!alle.length?'<div class="liste schmal"><div class="leer">Noch keine Ausgaben. Fotografiere eine Rechnung, dann stehen Summe, Geschäft und Artikel gleich da.</div></div>':`${zahler.length>1?`<div class="filter" role="group" aria-label="Wer gezahlt hat">${['*',...zahler].map(x=>x==='*'?`<button data-a="ausgWer" data-v="" aria-pressed="${!aWer}" style="--k:var(--tinte);--b:var(--druck)"><i></i>Alle</button>`:x?`<button data-a="ausgWer" data-v="${x}" aria-pressed="${aWer===x}" style="--k:${stark(pfarbe(x))};--b:${blass(pfarbe(x))}"><i></i>${esc(pname(x))}</button>`:'').join('')}</div>`:''}
  <div class="akopf"><button class="rund" data-a="ausgMon" data-n="-1" aria-label="Monat davor">${ic('rueck')}</button><div><h2>${MON[mnr(aMon)]} ${aMon.slice(0,4)}</h2><p class="asum">${geld(ges)}</p><p class="leise">${MON[mnr(vm)]}: ${geld(vor)}</p></div><button class="rund" data-a="ausgMon" data-n="1" aria-label="Monat danach" ${m>=heute().slice(0,7)?'disabled':''}>${ic('vor')}</button></div>
  <div class="amon" role="group" aria-label="Ausgaben der letzten zwölf Monate">${MO.map(x=>{const v=je[x.slice(0,7)]||0;return`<button data-a="ausgMon" data-s="${x}" aria-pressed="${x===aMon}" aria-label="${MON[mnr(x)]} ${x.slice(0,4)}: ${geld(v)}" title="${MON[mnr(x)]} ${x.slice(0,4)}: ${geld(v)}"><span><em>${v>0?geldK(v):''}</em><i style="height:${Math.max(v>0?2:0,v/mx*100).toFixed(1)}%"></i></span><small>${MON[mnr(x)].slice(0,3)}</small></button>`}).join('')}</div>
  ${M.length?`<div class="stats">${aWer?'':balken('Wer hat gezahlt',gruppe(von,k=>k?pname(k):'Nicht angegeben'))}${balken('Wofür',gruppe(a=>a.k||'sonst',akat))}${balken('Wo',gruppe(a=>a.l||'',k=>k||'Ohne Geschäft'))}</div>
  <h3 style="margin-bottom:8px">Einkäufe</h3><div class="liste">${M.map(([id,a])=>`<button class="zeile" data-a="ausg" data-id="${id}"><span class="txt">${esc(a.l||akat(a.k))}<br><small>${kurzD(a.d)}${von(a)?', '+esc(pname(a.w)):''}${a.n?', '+esc(a.n):''}</small></span><b class="betrag">${geld(a.s)}</b>${ic('vor')}</button>`).join('')}</div>`:`<div class="liste schmal"><div class="leer">In diesem Monat ist ${aWer?'von '+esc(pname(aWer))+' ':''}nichts eingetragen.</div></div>`}`}`;
}
function bonScan(){
  let aus=false;
  const d=fenster('Rechnung scannen',`<p class="leise" style="margin-bottom:14px">Der ganze Zettel soll auf dem Foto sein, auch Summe und Datum. Ist er lang, mach mehrere Fotos von oben nach unten und wähl sie zusammen aus.</p><div class="bonk"><label class="kn haupt">${ic('bon')}Foto machen<input type="file" accept="image/*" capture="environment" hidden></label><label class="kn">Fotos auswählen<input type="file" accept="image/*" multiple hidden></label></div><div id="bonst" role="status" hidden><p></p><progress max="1" value="0"></progress></div><p class="leise" style="margin-top:14px;font-size:14.5px">Das Foto wird auf deinem Gerät gelesen und danach nicht gespeichert.</p>`,'');
  d.addEventListener('close',()=>{aus=true},{once:true});
  for(const i of $$('input[type=file]',d))i.onchange=async()=>{
    const L=[...i.files].sort((a,b)=>a.lastModified-b.lastModified||a.name.localeCompare(b.name)).slice(0,6);if(!L.length)return;
    const st=$('#bonst',d),p=$('p',st),b=$('progress',st);$('.bonk',d).hidden=true;st.hidden=false;p.textContent='Die Texterkennung wird geladen. Beim ersten Mal sind das rund 13 MB.';b.removeAttribute('value');
    try{
      const B=[];for(const f of L)B.push(await createImageBitmap(f,{imageOrientation:'from-image'}).catch(()=>{throw new Error('Dieses Bild lässt sich nicht öffnen. Bitte ein Foto als JPG oder PNG nehmen.')}));
      const r=await bonErkennen(B,x=>{p.textContent='Die Rechnung wird gelesen …';b.value=x},x=>{b.value=x});B.forEach(x=>x.close?.());if(aus)return;
      if(!r.pos.length&&!r.s)throw new Error('Auf dem Foto war keine Rechnung zu erkennen. Mit mehr Licht und etwas näher geht es meistens.');
      d.close();ausgForm(null,r);
    }catch(x){if(aus)return;st.hidden=true;$('.bonk',d).hidden=false;i.value='';toast(x.message)}
  };
}
function ausgForm(id,r){
  const e=id?D.ausg[id]:{d:r?.d||heute(),l:r?.laden||'',s:r?.s||'',k:r?.kat||(r?.laden?'sonst':'lebensmittel'),w:LS.g('zahler')||'',pos:r?.pos.map(x=>x.p<0?x:{...x,z:bonZu(x.t)})};if(!e)return;
  const P=Object.values(e.pos||{}).filter(Boolean),A=Object.values(D.eink).map(x=>x.t).sort((a,b)=>a.localeCompare(b,'de')),eur=n=>n===''||n==null?'':String((+n).toFixed(2)).replace('.',',');
  const zeile=x=>{const z=x.z&&x.z!=='-'?x.z:'',da=!z||A.some(a=>a.toLowerCase()===z);return`<div class="pos${x.neu?' neu':''}${x.p<0?' ab':''}" data-m="${x.m||''}" data-kg="${x.kg||''}" data-z0="${esc(x.z||'')}"><input class="feld" data-t maxlength="80" autocomplete="off" aria-label="Was" value="${esc(x.t||'')}"><input class="feld" data-b inputmode="decimal" autocomplete="off" maxlength="9" aria-label="Preis" value="${eur(x.p)}"><button type="button" class="rund" data-d="posweg" aria-label="Zeile entfernen">${ic('zu')}</button><label><small>${x.kg?String(x.kg).replace('.',',')+' kg, ':x.m>1?x.m+' Stück, ':''}Preis merken für</small><select data-z><option value="">keinen Artikel</option>${da?'':`<option value="${esc(z)}" selected>${esc(z[0].toUpperCase()+z.slice(1))}</option>`}${A.map(a=>`<option value="${esc(a.toLowerCase())}" ${a.toLowerCase()===z?'selected':''}>${esc(a)}</option>`).join('')}</select></label></div>`};
  const d=fenster(id?'Ausgabe':r?'Rechnung prüfen':'Ausgabe eintragen',`<div class="zwei"><label class="f"><span>Geschäft</span><input class="feld" name="l" maxlength="40" autocomplete="off" list="aladen" value="${esc(e.l||'')}"><datalist id="aladen">${[...new Set([...Object.values(D.ausg).map(a=>a.l),...LAEDEN])].filter(Boolean).map(x=>`<option value="${esc(x)}">`).join('')}</datalist></label><label class="f"><span>Summe</span><input class="feld" name="s" inputmode="decimal" autocomplete="off" maxlength="10" placeholder="€" value="${eur(e.s)}"></label></div>
  <div class="f"><span>Wer hat gezahlt</span><div class="wahl" data-w="wer">${leute().map(p=>`<button type="button" data-d="wer" data-v="${p.id}" aria-pressed="${e.w===p.id}" style="--f:${esc(p.f)}">${esc(p.n)}</button>`).join('')}</div></div>
  <div class="zwei"><label class="f"><span>Datum</span><input${r&&!r.d?' aria-describedby="bondt"':''} class="feld" type="date" name="d" max="${heute()}" value="${e.d}">${r&&!r.d?'<small id="bondt">Auf dem Foto war keines zu sehen. Stimmt heute?</small>':''}</label><label class="f"><span>Wofür</span><select class="feld" name="k">${opt(AKAT,e.k||'sonst')}</select></label></div>
  <label class="f"><span>Notiz</span><input class="feld" name="n" maxlength="120" autocomplete="off" value="${esc(e.n||'')}"></label>
  <details class="f"${r||P.length?' open':''}><summary>Artikel auf der Rechnung</summary><p id="bonpr" role="status"></p><div id="posl">${P.map(zeile).join('')}</div><button type="button" class="kn klein" data-d="posneu">Zeile hinzufügen</button></details><label class="schalter" id="abh" hidden><span></span><input type="checkbox" name="ab" checked></label>`,`${id?'<button type="button" class="kn rot" data-d="weg">Löschen</button>':''}<button class="kn haupt">Speichern</button>`,async(a,f,b,d)=>{
    if(a==='wer')$$('[data-d=wer]',f).forEach(x=>x.setAttribute('aria-pressed',x===b&&x.getAttribute('aria-pressed')!=='true'));
    if(a==='posweg'){b.closest('.pos').remove();pruef()}
    if(a==='posneu'){$('#posl',f).insertAdjacentHTML('beforeend',zeile({}));$('#posl .pos:last-child [data-t]',f).focus()}
    if(a==='weg'){d.close();loeschen('ausg',id,'Ausgabe gelöscht')}
    if(a==='ok'){
      const s=zahlE(f.elements.s.value),L=lies();
      if(isNaN(s)||!s){f.elements.s.setCustomValidity('Bitte die Summe eintragen, zum Beispiel 23,40.');return f.elements.s.reportValidity()}
      const x=$$('.pos [data-b]',f).find(i=>i.value.trim()&&isNaN(zahlE(i.value)));if(x){x.setCustomValidity('Bitte einen Preis wie 2,99 eintragen.');return x.reportValidity()}
      if(!f.elements.d.value){f.elements.d.setCustomValidity('Bitte ein Datum wählen.');return f.elements.d.reportValidity()}
      const neu={d:f.elements.d.value,l:f.elements.l.value.trim(),s,k:f.elements.k.value,w:gewaehlt(f,'wer')[0]||'',n:f.elements.n.value.trim(),pos:L.length?L:''};
      if(!id&&Object.values(D.ausg).some(y=>y.d===neu.d&&y.s===neu.s&&(y.l||'')===neu.l)&&!await frage('Schon eingetragen?',`${neu.l||'Diese Ausgabe'} am ${kurzD(neu.d)} über ${geld(s)} gibt es schon.`,'Trotzdem speichern'))return;
      const ab=!$('#abh',f).hidden&&f.elements.ab.checked?offene(L):[];LS.s('zahler',neu.w);d.close();
      const i=id||neuId('a');aMon=neu.d.slice(0,7)+'-01';if(aWer&&aWer!==neu.w)aWer='';
      tu([{c:'ausg',id:i,...(id?{}:{neu:1}),set:id?setzen(e,neu):{...Object.fromEntries(Object.entries(neu).filter(([,v])=>v!=='')),am:new Date().toISOString()}},...ab.map(([q])=>({c:'eink',id:q,set:{offen:null,menge:null,am:new Date().toISOString()}}))]);
      toast(geld(s)+' gespeichert'+(ab.length?`, ${ab.length} ${ab.length===1?'Artikel':'Artikel'} abgehakt`:''));
    }
  }),f=$('form',d),zahlE=t=>{t=t.replace(/€|eur|\s/gi,'').replace(/[−–]/g,'-').replace(/\.(?=\d{3}(?:\D|$))/g,'');return/^-?\d{1,6}(?:[.,]\d{1,2})?$/.test(t)?+t.replace(',','.'):NaN},
  lies=()=>$$('.pos',f).map(z=>({t:$('[data-t]',z).value.trim(),p:zahlE($('[data-b]',z).value),z:$('[data-z]',z).value||(z.dataset.z0?'-':''),m:+z.dataset.m||0,kg:+z.dataset.kg||0})).filter(x=>x.t&&!isNaN(x.p)).map(x=>{if(!x.m)delete x.m;if(!x.kg)delete x.kg;if(!x.z)delete x.z;if(x.p<0)x.z='-';return x}),
  offene=L=>Object.entries(D.eink).filter(([,y])=>y.offen&&L.some(x=>x.z===y.t.toLowerCase())),
  pruef=()=>{
    const L=lies(),s=zahlE(f.elements.s.value),z=rund(L.reduce((a,x)=>a+x.p,0)),p=$('#bonpr',f),n=rund(s-z),o=id?[]:offene(L);
    p.className=!L.length?'':isNaN(s)?r?'falsch':'':n?'falsch':'gut';p.textContent=!L.length?'':isNaN(s)?r?`Die Summe war nicht lesbar. Die Artikel ergeben ${geld(z)}. Bitte vergleich das mit dem Zettel und trag die Summe oben ein.`:'':n?`Die Artikel ergeben ${geld(z)}. Auf die Summe ${n>0?'fehlen':'sind es um'} ${geld(Math.abs(n))}${n>0?'':' zu viel'}.`:'Die Artikel ergeben genau die Summe.';
    $$('.pos',f).forEach(y=>y.classList.toggle('ab',zahlE($('[data-b]',y).value)<0));$('#abh',f).hidden=!o.length;$('#abh span',f).textContent=o.length===1?o[0][1].t+' von der Einkaufsliste abhaken':o.length+' Artikel von der Einkaufsliste abhaken';
  };
  f.addEventListener('input',x=>{x.target.setCustomValidity?.('');pruef()});f.addEventListener('change',pruef);pruef();
}
