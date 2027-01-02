/* ---------- Rechnungen lesen: Papier suchen, Text erkennen (PP-OCRv6, läuft im Gerät), Positionen heraussuchen ---------- */
function bonBild(src){
  const W0=src.width,H0=src.height,cv=(w,h)=>{const c=Object.assign(document.createElement('canvas'),{width:Math.max(1,w|0),height:Math.max(1,h|0)}),x=c.getContext('2d',{willReadFrequently:true});x.imageSmoothingQuality='high';return[c,x]};
  /* Papier suchen: helle Fläche im verkleinerten Bild */
  const k=240/Math.max(W0,H0),[a,ax]=cv(W0*k,H0*k);ax.drawImage(src,0,0,a.width,a.height);
  const d=ax.getImageData(0,0,a.width,a.height).data,g=new Float32Array(a.width*a.height);for(let i=0;i<g.length;i++)g[i]=.3*d[4*i]+.59*d[4*i+1]+.11*d[4*i+2];
  const hist=new Float64Array(256);for(const x of g)hist[x|0]++;
  let sum=0;hist.forEach((n,i)=>sum+=i*n);let wb=0,sb=0,best=0,t=0;for(let i=0;i<256;i++){wb+=hist[i];if(!wb||wb===g.length)continue;sb+=i*hist[i];const mb=sb/wb,mf=(sum-sb)/(g.length-wb),v=wb*(g.length-wb)*(mb-mf)**2;if(v>best){best=v;t=i}}
  const rand=(n,m,f)=>{let u=n,o=-1;for(let i=0;i<n;i++){let z=0;for(let j=0;j<m;j++)if(f(i,j)>t)z++;if(z>m*.1){u=Math.min(u,i);o=i}}return[u,o]};
  let[x0,x1]=rand(a.width,a.height,(i,j)=>g[j*a.width+i]),[y0,y1]=rand(a.height,a.width,(i,j)=>g[i*a.width+j]);
  if(x1-x0<a.width*.2||y1-y0<a.height*.15){x0=y0=0;x1=a.width-1;y1=a.height-1}
  const X=Math.max(0,(x0-2)/k),Y=Math.max(0,(y0-2)/k),B=Math.min(W0-X,(x1-x0+5)/k),H=Math.min(H0-Y,(y1-y0+5)/k);
  /* Groß zum Lesen, klein zum Finden der Textstücke */
  const s=Math.min(1,1500/B,5200/H),[b,bx]=cv(B*s,H*s);bx.drawImage(src,X,Y,B,H,0,0,b.width,b.height);
  const f=Math.min(1.5,BONFEIN/b.width,2400/b.height),w=Math.ceil(b.width*f/32)*32,h=Math.ceil(b.height*f/32)*32,[c,cx]=cv(w,h);cx.fillStyle='#888';cx.fillRect(0,0,w,h);cx.drawImage(b,0,0,b.width*f,b.height*f);
  const p=(c,x,w,h)=>({p:x.getImageData(0,0,w,h).data,w,h});
  return{gross:p(b,bx,b.width,b.height),klein:{...p(c,cx,w,h),f}};
}
let BONFEIN=736;
/* Schräg liegende, perspektivisch verzerrte Zettel: Aus der Neigung der langen Textstücke wird die Neigung an jeder Stelle geschätzt
   und jedes Stück entlang dieser Neigung auf die Höhe in der Bildmitte zurückgeführt. So kommen Name und Preis in dieselbe Zeile. */
function bonEben(E,breite){
  const L=E.filter(e=>e.b>e.h*4),mx=breite/2,M=[[1e-6,0,0],[0,1e-6,0],[0,0,1e-6]],R=[0,0,0];let my=0,n=0;for(const e of L){my+=e.y*e.b;n+=e.b}my=n?my/n:0;
  const q=e=>[1,(e.x-mx)/1e3,(e.y-my)/1e3],lg=()=>{const A=M.map((z,i)=>[...z,R[i]]);for(let i=0;i<3;i++){for(let j=0;j<3;j++)if(j!==i){const f=A[j][i]/A[i][i];for(let k=i;k<4;k++)A[j][k]-=f*A[i][k]}}return A.map((z,i)=>z[3]/z[i])};
  const med=L.map(e=>e.t).sort((a,b)=>a-b)[L.length>>1]||0;
  for(const e of L){if(Math.abs(e.t-med)>.12)continue;const v=q(e),w=(e.b/1e3)**2;for(let i=0;i<3;i++){R[i]+=w*v[i]*Math.tan(e.t);for(let j=0;j<3;j++)M[i][j]+=w*v[i]*v[j]}}
  for(let i=1;i<3;i++)M[i][i]+=.004*M[0][0];
  const[a,b,c]=L.length>3?lg():[Math.tan(med),0,0];
  return E.map(e=>{let x=e.x,y=e.y;const s=(mx-x)/12;for(let i=0;i<12;i++){y+=s*(a+b*(x+s/2-mx)/1e3+c*(y-my)/1e3);x+=s}return{text:e.text,xm:e.x-mx,m0:y,bbox:{x0:e.x-e.b/2+e.h*.25,x1:e.x+e.b/2-e.h*.25,y0:y-e.h*.36,y1:y+e.h*.36}}});
}
/* Erkannte Stücke nach ihrer Höhe im Bild zu Zeilen ordnen, damit Name und Preis zusammenbleiben */
function bonZeilen(W,neig=0){
  if(!W.length)return[];
  const hs=W.map(w=>w.bbox.y1-w.bbox.y0).sort((a,b)=>a-b),h=hs[hs.length>>1],Z=[];
  for(const w of [...W].sort((a,b)=>a.bbox.x0-b.bbox.x0)){
    const m=w.m0-neig*w.xm;let b=null,bd=h*.7;
    for(const z of Z){const l=z[z.length-1],d=Math.abs(l.m-m);if(l.bbox.x1<=w.bbox.x0+h*.6&&d<bd){bd=d;b=z}}
    (b||(Z.push([]),Z.at(-1))).push({...w,m});
  }
  Z.sort((a,b)=>a[0].m-b[0].m);
  /* Gewelltes Papier: ein Preis ohne Namen gehört zur Zeile knapp darüber oder darunter, der ein Preis fehlt */
  const np=z=>z.every(w=>/^[-–—\dOolI|.,€A-E*]+$/.test(w.text))&&/\d[.,]\s?\d\d/.test(z.map(w=>w.text).join(' ')),op=z=>!/\d[.,]\d\d\s*\S{0,2}$/.test(z.map(w=>w.text).join(' '))&&z.some(w=>/[a-zäöü]{3}/i.test(w.text));
  for(let i=0;i<Z.length;i++)if(np(Z[i])){const c=[Z[i-1],Z[i+1]].filter(z=>z&&op(z)&&z.at(-1).bbox.x1<=Z[i][0].bbox.x0).map(z=>[Math.abs(z.at(-1).m-Z[i][0].m),z]).sort((a,b)=>a[0]-b[0])[0];if(c&&c[0]<h*1.5){c[1].push(...Z[i]);Z.splice(i--,1)}}
  return Z.map(z=>{let t='';z.forEach((w,i)=>{t+=(i?' '.repeat(Math.max(1,Math.min(6,Math.round((w.bbox.x0-z[i-1].bbox.x1)/h)))):'')+w.text});return t});
}
const BONLAEDEN=[[/billa\s*plus/,'Billa Plus','lebensmittel'],[/b\s?i\s?l\s?l\s?a\b/,'Billa','lebensmittel'],[/h\s?o\s?f\s?e\s?r\b(?!\w)/,'Hofer','lebensmittel'],[/\blidl\b/,'Lidl','lebensmittel'],[/interspar/,'Interspar','lebensmittel'],[/eurospar/,'Eurospar','lebensmittel'],[/\bspar\b/,'Spar','lebensmittel'],[/penny/,'Penny','lebensmittel'],[/mpreis/,'MPreis','lebensmittel'],[/unimarkt/,'Unimarkt','lebensmittel'],[/denn.?s\b/,'denns','lebensmittel'],[/\bdm\b.{0,4}(drogerie|markt)|\bdm-?drogerie/,'dm','drogerie'],[/\bbipa\b/,'Bipa','drogerie'],[/apotheke/,'Apotheke','gesundheit'],[/\bomv\b/,'OMV','auto'],[/\bshell\b/,'Shell','auto'],[/\bjet\b.{0,12}(tank|austria)/,'JET','auto'],[/\beni\b/,'Eni','auto'],[/turm[oö]l/,'Turmöl','auto'],[/\bobi\b/,'OBI','wohnen'],[/bauhaus/,'Bauhaus','wohnen'],[/hornbach/,'Hornbach','wohnen'],[/\bikea\b/,'IKEA','wohnen'],[/fressnapf/,'Fressnapf','tier'],[/müller.{0,12}(drogerie|handel|gmbh)/,'Müller','drogerie'],[/\baction\b/,'Action','wohnen']];
const bonZahl=t=>{const m=t.replace(/[–—−]/g,'-').replace(/\s/g,'').replace(/[Oo]/g,'0').replace(/[lI|]/g,'1').replace(/S/g,'5').replace(/B/g,'8').match(/^(-?)(\d{1,4})[.,](\d\d)(-?)$/);return m?(m[1]||m[4]?-1:1)*Math.round(+m[2]*100+ +m[3])/100:NaN};
const BP='[-–—−]?\\s?[\\dOolI|]{1,4}\\s?[.,]\\s?[\\dOolISB|]{2}',rund=n=>Math.round(n*100)/100;
function bonLesen(Z){
  const alles=Z.join('\n').toLowerCase(),L=BONLAEDEN.find(([r])=>r.test(alles)),r={laden:L?.[1]||'',kat:L?.[2]||'',d:'',s:0,pos:[]},ohne=[];let treffer=0,fehlt=0;
  /* Datum: das jüngste, das nicht in der Zukunft liegt */
  for(const m of alles.matchAll(/(?<![\d.,])(\d{1,2})\s?[.,]\s?(\d{1,2})\s?[.,]\s?((?:20)?\d\d)(?!\d|[.,]\d)/g)){const j=m[3].length===2?'20'+m[3]:m[3],d=j+'-'+zz(m[2])+'-'+zz(m[1]);if(+m[2]<13&&+m[2]&&+m[1]&&+m[1]<32&&d<=plus(heute(),1)&&d>plus(heute(),-800)&&d>r.d)r.d=d}
  if(r.d>heute())r.d=heute();
  const SU=/\b(?:s\s?u\s?m\s?m\s?e|gesamt(?:summe|betrag)?|zu\s?zahlen|total|zahlbetrag|rechnungsbetrag|endbetrag|betrag)\b/i,NEIN=/zwischen|mwst|netto|brutto|ust|steuer|punkte|erspar|gespart|rabatt/i,ZAHL=/\b(?:bar|gegeben|bankomat|maestro|master\s?card|visa|debit|karte|kartenzahlung|rückgeld|retour|wechselgeld)\b/i;
  const pe=new RegExp('^(.*?)('+BP+')\\s*[-–]?\\s*(?:€|eur)?\\s*[.\'’]?\\s*([A-Z0-9*]{1,2})?[\\s.,|\'’:_-]*$','i'),mx=/^\W*(\d{1,3})\s*(?:stk\.?|st\.?)?\s*[x×*]\s*([\dOolI]{1,4}\s?[.,]\s?[\dOolISB]{2})\b/i,kg=/(\d{1,3}\s?[.,]\s?\d{2,3})\s?kg\s*[x×*]?\s*(\d{1,3}\s?[.,]\s?\d{2})/i;
  let start=0,offen='',vor=null,ende=false;const AB=/rabatt|gutschein|nachlass|ersparnis|coupo|bonus|preisvorteil|^-\s?\d+\s?%/i;
  const nach=(n,p,x)=>{const o={t:n,p,...x};r.pos.push(o);return o};
  const name=t=>t.replace(/ı/g,'i').trim().replace(/^(?:eur|€)\s+(?=\S)/i,'').replace(/\s+eur$/i,'').replace(/^[\s\W_]+(?=[\wäöüÄÖÜ])/,m=>/\d%/.test(t.slice(0,6))&&m.includes('-')?'-':'').replace(/\s+[A-E*]$/,'').replace(/[\s.:;,|_~*=-]+$/,'').replace(/\s+/g,' ').replace(/(?<=[a-zäöüß])1(?=[a-zäöüß])/g,'l').replace(/(?<=[a-zäöüß])0(?=[a-zäöüß])/g,'o').replace(/(\s(?:[1-6]|10|20|30|40|0[.,]\d{1,2}|1[.,]5))[1I|]$/,'$1l').trim();
  const betraege=[],ziffer=(a,b)=>{a=a.toFixed(2);b=b.toFixed(2);return a.length===b.length&&[...a].filter((c,i)=>c!==b[i]).length===1};
  for(const zeile of Z){
    const t=zeile.replace(/\s+$/,'');if(!t.trim())continue;const m=t.match(pe),p=m?bonZahl(m[2]):NaN;
    if(SU.test(t)&&!NEIN.test(t)){if(!isNaN(p)&&p>0){betraege.push([0,p]);treffer+=2}else fehlt++;if(r.pos.length)ende=true;continue}
    if(ZAHL.test(t)&&!/karten?(?:spiel|etui)/i.test(t)){if(!isNaN(p)&&p>0&&!/rück|retour|wechsel|gegeben|\bbar\b/i.test(t))betraege.push([1,p]);if(r.pos.length)ende=true;continue}
    if(/^\W*(?:eur|€)\W*$/i.test(m?.[1]||'-')&&p>0){betraege.push([2,p]);continue}
    if(ende)continue;
    if(/^\W*art\.?\s?\/\s?ean|^\W*(?:ean|art\.?[- ]?nr)\b|^\W*\d{8,14}\W*$/i.test(t)){offen='';if(!isNaN(p)&&/\s{2,}\S*\s?\d\d(?:\s?\S)?$/.test(t))fehlt++;continue}
    if(/^\W*(?:eur|€|rechnung|kassa?bon|beleg)\W*$/i.test(t)||/mwst|ust|uid|atu\d|tel\b|fax|filiale|www\.|\.at\b|uhr|kassa|bon[- ]?nr|zwischensumme/i.test(t)){offen='';continue}
    const k=t.match(kg);
    if(k){const q=+k[1].replace(/\s/g,'').replace(',','.'),e=bonZahl(k[2]),z=rund(q*e);
      if(vor&&(Math.abs(vor.p-z)<.03||ziffer(vor.p,z))){if(Math.abs(vor.p-z)>=.03)vor.p=z;vor.kg=q;treffer+=2}
      else if(offen){vor=nach(name(offen),!isNaN(p)&&Math.abs(p-z)<.03?p:z,{kg:q});offen=''}
      else vor=null;continue}
    const x=t.match(mx);
    if(x){const n=+x[1],e=bonZahl(x[2]),z=rund(n*e);
      if(vor&&Math.abs(vor.p-z)<.015&&n>1){vor.m=n;treffer+=2}else if(offen){vor=nach(name(offen),z,n>1?{m:n}:{});offen=''}else start=[n,e,z];continue}
    if(/^\W*[x×*]\s*\d/i.test(t))continue;
    if(isNaN(p)){if(/[a-zäöü]{3}/i.test(t)){offen=t;ohne.push([r.pos.length,name(t)])}continue}
    let n=name(m[1]),y={};
    const im=m[1].match(new RegExp('('+BP+')\\s*[x×]\\s*(\\d{1,2})\\s*$','i'));if(im&&Math.abs(bonZahl(im[1])*im[2]-p)<.015){n=name(m[1].slice(0,im.index));y.m=+im[2]}
    if(!/[a-zäöü]{2}/i.test(n)){if(offen)n=name(offen)+(n&&/%/.test(n)?' '+n:'');else if(vor&&p<0)n='Rabatt';else{fehlt++;continue}}
    if(start&&Math.abs(start[2]-p)<.015){if(start[0]>1)y.m=start[0];treffer+=2}start=0;offen='';
    vor=nach(n.slice(0,80),AB.test(n)?-Math.abs(p):p,y);
  }
  const A=betraege.map(x=>x[1]),zs0=rund(r.pos.reduce((a,x)=>a+x.p,0)),S0=A.find((a,i)=>A.indexOf(a)!==i)||(betraege.find(x=>x[0]!==1)||[])[1],lu=ohne.filter(x=>x[0]>0&&x[0]<=r.pos.length&&!r.pos.some(y=>y.t===x[1]));
  /* Genau ein Name ohne Preis: Der Preis ergibt sich aus der Summe */
  if(S0&&lu.length===1&&Math.abs(rund(S0-zs0))>.005&&rund(S0-zs0)<200&&(S0<zs0)===AB.test(lu[0][1]))r.pos.splice(lu[0][0],0,{t:lu[0][1].slice(0,80),p:rund(S0-zs0),neu:1});
  /* Ein übersehenes oder falsch gelesenes Minus fällt an der Summe auf */
  else if(S0&&Math.abs(S0-zs0)>.005){const f=r.pos.filter(x=>Math.abs(zs0-2*x.p-S0)<.005);if(f.length===1)f[0].p=rund(-f[0].p)}
  const zs=rund(r.pos.reduce((a,x)=>a+x.p,0));
  r.s=A.find(a=>Math.abs(a-zs)<.005)||A.find((a,i)=>A.indexOf(a)!==i)||(betraege.find(x=>!x[0])||betraege[0]||[])[1]||0;r.passt=r.pos.length>0&&A.length>0&&Math.abs(r.s-zs)<.005;r.diff=r.s?rund(r.s-zs):0;if(!r.s)r.ohne=1;r.g=(r.passt?6:0)+treffer*2+(r.s?2:0)+r.pos.length-ohne.length-fehlt*3-Math.min(6,Math.abs(r.diff));
  return r;
}
let bonW=null,bonNr=0;const bonOffen={};
function bonWerk(melde){
  return bonW??=(async()=>{
    if(!window.DecompressionStream||!window.Worker)throw new Error('Dieser Browser ist zu alt für die Texterkennung. Bitte aktualisieren.');
    await api('lesen',{},170);
    const w=new Worker(location.pathname+'?lesen=arbeiter.js&v='+V);
    w.onmessage=({data:x})=>{if(x.laden!=null)return bonLaden?.(x.laden);const o=bonOffen[x.nr];if(!o)return;if(x.wie!=null)return o.wie?.(x.wie);delete bonOffen[x.nr];x.fehler?o.f(new Error(x.fehler)):o.g(x.erg||[])};
    const aus=()=>{for(const k in bonOffen){bonOffen[k].f(new Error('aus'));delete bonOffen[k]}w.terminate();bonW=null};w.onerror=aus;w.aus=aus;
    await bonFrag(w,{});return w;
  })().catch(e=>{bonW?.then?.(w=>w.terminate(),()=>{});bonW=null;throw /^(Dieser|Die |Der |Auf |Bitte)/.test(e?.message||'')?e:new Error('Die Texterkennung konnte nicht gestartet werden. Bitte noch einmal probieren.')});
}
let bonLaden=null;
const bonFrag=(w,x,wie)=>new Promise((g,f)=>{const nr=++bonNr;bonOffen[nr]={g,f,wie};w.postMessage({nr,...x},x.gross?[x.gross.p.buffer,x.klein.p.buffer]:[])});
const BONNEIG=[0,.006,-.006,.012,-.012,.02,-.02,.03,-.03];
/* Mehrere Fotos eines langen Zettels: Was unten auf dem einen und oben auf dem nächsten steht, zählt nur einmal */
const bonGleich=(a,b)=>{const n=t=>t.toLowerCase().replace(/[^a-zäöü0-9]/g,'').slice(0,40);a=n(a);b=n(b);if(a.length<3||b.length<3)return a===b?.5:0;let v=Array.from({length:b.length+1},(_,i)=>i);for(let i=1;i<=a.length;i++){const w=[i];for(let j=1;j<=b.length;j++)w[j]=Math.min(v[j]+1,w[j-1]+1,v[j-1]+(a[i-1]!==b[j-1]));v=w}return 1-v[b.length]/Math.max(a.length,b.length)>.7?1:0};
function bonNaht(A,B){let b=0,o=0;for(let k=2;k<=Math.min(A.length,B.length,60);k++){let g=0;for(let i=0;i<k;i++)g+=bonGleich(A[A.length-k+i],B[i]);if(g>=2&&g/k>=.55&&g/k*Math.sqrt(k)>b){b=g/k*Math.sqrt(k);o=k}}return[...A.slice(0,A.length-(o>>1)),...B.slice(o-(o>>1))]}
function bonBestes(WL){let b=null;for(const n of BONNEIG){const Z=WL.map(w=>bonZeilen(w,n)).reduce(bonNaht),r=bonLesen(Z);r.zeilen=Z;if(!b||r.g>b.g+.5)b=r}return b}
async function bonErkennen(bilder,melde,laden){
  bonLaden=laden;const w=await bonWerk(),n=bilder.length,Z=[];
  for(const[i,b]of bilder.entries()){const c=bonBild(b),br=c.gross.w;melde?.(i/n);let E;try{E=await bonFrag(w,c,x=>melde?.((i+x)/n))}catch(e){w.aus();throw new Error('Das Foto konnte nicht gelesen werden. Bitte noch einmal probieren.')}Z.push(bonEben(E,br))}
  return bonBestes(Z);
}
