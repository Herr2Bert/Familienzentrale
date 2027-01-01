/* ---------- Rechnungen lesen: Bild aufbereiten, Text erkennen (Tesseract, läuft im Gerät), Positionen heraussuchen ---------- */
function bonBild(src,breite=1250){
  const W0=src.width,H0=src.height,cv=(w,h)=>Object.assign(document.createElement('canvas'),{width:Math.max(1,w|0),height:Math.max(1,h|0)}),grau=c=>{const d=c.getContext('2d',{willReadFrequently:true}).getImageData(0,0,c.width,c.height).data,g=new Float32Array(c.width*c.height);for(let i=0;i<g.length;i++)g[i]=.3*d[4*i]+.59*d[4*i+1]+.11*d[4*i+2];return g};
  /* Papier suchen: helle Fläche im verkleinerten Bild */
  const k=240/Math.max(W0,H0),a=cv(W0*k,H0*k);a.getContext('2d').drawImage(src,0,0,a.width,a.height);
  const g=grau(a),hist=new Float64Array(256);for(const x of g)hist[x|0]++;
  let sum=0;hist.forEach((n,i)=>sum+=i*n);let wb=0,sb=0,best=0,t=0;for(let i=0;i<256;i++){wb+=hist[i];if(!wb||wb===g.length)continue;sb+=i*hist[i];const mb=sb/wb,mf=(sum-sb)/(g.length-wb),v=wb*(g.length-wb)*(mb-mf)**2;if(v>best){best=v;t=i}}
  const rand=(n,m,f)=>{let u=n,o=-1;for(let i=0;i<n;i++){let z=0;for(let j=0;j<m;j++)if(f(i,j)>t)z++;if(z>m*.22){u=Math.min(u,i);o=i}}return[u,o]};
  let[x0,x1]=rand(a.width,a.height,(i,j)=>g[j*a.width+i]),[y0,y1]=rand(a.height,a.width,(i,j)=>g[i*a.width+j]);
  if(x1-x0<a.width*.2||y1-y0<a.height*.15){x0=y0=0;x1=a.width-1;y1=a.height-1}
  const X=Math.max(0,(x0-1)/k),Y=Math.max(0,(y0-1)/k),B=Math.min(W0-X,(x1-x0+3)/k),H=Math.min(H0-Y,(y1-y0+3)/k);
  /* Schräge: bei welchem Winkel sind die Zeilen am schärfsten getrennt */
  const s=Math.min(3,breite/B,5200/H),b=cv(B*s,H*s),q=b.getContext('2d');q.imageSmoothingQuality='high';q.drawImage(src,X,Y,B,H,0,0,b.width,b.height);
  const eben=c=>{ /* Schatten heraus: durch die Helligkeit der Umgebung teilen */
    const w=c.width,h=c.height,G=grau(c),I=new Float64Array((w+1)*(h+1)),r=Math.max(12,w/28|0),o=new Float32Array(w*h);
    for(let y=0;y<h;y++){let z=0;for(let x=0;x<w;x++){z+=G[y*w+x];I[(y+1)*(w+1)+x+1]=I[y*(w+1)+x+1]+z}}
    for(let y=0;y<h;y++){const ya=Math.max(0,y-r),yb=Math.min(h,y+r+1);for(let x=0;x<w;x++){const xa=Math.max(0,x-r),xb=Math.min(w,x+r+1),m=(I[yb*(w+1)+xb]-I[ya*(w+1)+xb]-I[yb*(w+1)+xa]+I[ya*(w+1)+xa])/((xb-xa)*(yb-ya));o[y*w+x]=Math.max(0,Math.min(1,(G[y*w+x]/Math.max(m,1)-.5)/.45))}}return o};
  const kl=cv(420,b.height*420/b.width);kl.getContext('2d').drawImage(b,0,0,kl.width,kl.height);const E=eben(kl);let wi=0,ws=-1;
  for(let d=-5;d<=5;d+=.25){const tg=Math.tan(d*Math.PI/180),P=new Float64Array(kl.height+80);for(let y=0;y<kl.height;y++)for(let x=20;x<400;x++){const v=1-E[y*420+x];if(v>.35)P[Math.round(y-(x-210)*tg)+40]+=v}let v=0;for(let i=1;i<P.length;i++)v+=(P[i]-P[i-1])**2;if(v>ws){ws=v;wi=d}}
  const c=cv(b.width,b.height),z=c.getContext('2d');z.fillStyle='#bbb';z.fillRect(0,0,c.width,c.height);z.translate(c.width/2,c.height/2);z.rotate(-wi*Math.PI/180);z.drawImage(b,-b.width/2,-b.height/2);
  const o=eben(c),e=z.createImageData(c.width,c.height);for(let i=0;i<o.length;i++){e.data[4*i]=e.data[4*i+1]=e.data[4*i+2]=o[i]*255;e.data[4*i+3]=255}z.putImageData(e,0,0);
  return c;
}
/* Erkannte Wörter nach ihrer Höhe im Bild zu Zeilen ordnen, damit Name und Preis zusammenbleiben */
function bonZeilen(W,neig=0){
  W=W.filter(w=>w.text.trim()&&w.bbox.y1-w.bbox.y0>5&&!(w.confidence<25&&w.text.length<4));if(!W.length)return[];
  const hs=W.map(w=>w.bbox.y1-w.bbox.y0).sort((a,b)=>a-b),h=hs[hs.length>>1],Z=[];
  for(const w of [...W].sort((a,b)=>a.bbox.x0-b.bbox.x0)){
    const m=(w.bbox.y0+w.bbox.y1)/2-neig*w.bbox.x0;let b=null,bd=h*.8;
    for(const z of Z){const l=z[z.length-1],d=Math.abs(l.m-m);if(l.bbox.x1<=w.bbox.x0+h*.4&&d<bd){bd=d;b=z}}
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
  const pe=new RegExp('^(.*?)('+BP+')\\s*[-–]?\\s*(?:€|eur)?\\s*[.\'’]?\\s*([A-Z0-9*]{1,2})?[\\s.,|\'’:_-]*$','i'),mx=/^\W*(\d{1,3})\s?[x×*]\s*([\dOolI]{1,4}\s?[.,]\s?[\dOolISB]{2})\b/i,kg=/(\d{1,3}\s?[.,]\s?\d{2,3})\s?kg\s*[x×*]?\s*(\d{1,3}\s?[.,]\s?\d{2})/i;
  let start=0,offen='',vor=null,ende=false;
  const nach=(n,p,x)=>{const o={t:n,p,...x};r.pos.push(o);return o};
  const name=t=>t.replace(/ı/g,'i').trim().replace(/^(?:eur|€)\s+(?=\S)/i,'').replace(/\s+eur$/i,'').replace(/^[\s\W_]+(?=[\wäöüÄÖÜ])/,m=>/\d%/.test(t.slice(0,6))&&m.includes('-')?'-':'').replace(/\s+[A-E*]$/,'').replace(/[\s.:;,|_~*=-]+$/,'').replace(/\s+/g,' ').trim();
  const betraege=[],ziffer=(a,b)=>{a=a.toFixed(2);b=b.toFixed(2);return a.length===b.length&&[...a].filter((c,i)=>c!==b[i]).length===1};
  for(const zeile of Z){
    const t=zeile.replace(/\s+$/,'');if(!t.trim())continue;const m=t.match(pe),p=m?bonZahl(m[2]):NaN;
    if(SU.test(t)&&!NEIN.test(t)){if(!isNaN(p)&&p>0){betraege.push([0,p]);treffer+=2}else fehlt++;if(r.pos.length)ende=true;continue}
    if(ZAHL.test(t)&&!/karten?(?:spiel|etui)/i.test(t)){if(!isNaN(p)&&p>0&&!/rück|retour|wechsel|gegeben|\bbar\b/i.test(t))betraege.push([1,p]);if(r.pos.length)ende=true;continue}
    if(ende)continue;
    if(/^\W*(?:eur|€|rechnung|kassa?bon|beleg)\W*$/i.test(t)||/mwst|ust|uid|atu\d|tel\b|fax|filiale|www\.|\.at\b|uhr|kassa|bon[- ]?nr|zwischensumme/i.test(t)){offen='';continue}
    const k=t.match(kg);
    if(k){const q=+k[1].replace(/\s/g,'').replace(',','.'),e=bonZahl(k[2]),z=rund(q*e);
      if(vor&&(Math.abs(vor.p-z)<.03||ziffer(vor.p,z))){if(Math.abs(vor.p-z)>=.03)vor.p=z;vor.kg=q;treffer+=2}
      else if(offen){vor=nach(name(offen),!isNaN(p)&&Math.abs(p-z)<.03?p:z,{kg:q});offen=''}
      else vor=null;continue}
    const x=t.match(mx);
    if(x){const n=+x[1],e=bonZahl(x[2]),z=rund(n*e);
      if(vor&&Math.abs(vor.p-z)<.015&&n>1){vor.m=n;treffer+=2}else if(offen){vor=nach(name(offen),z,n>1?{m:n}:{});offen=''}else start=[n,e,z];continue}
    if(isNaN(p)){if(/[a-zäöü]{3}/i.test(t)){offen=t;ohne.push([r.pos.length,name(t)])}continue}
    let n=name(m[1]),y={};
    const im=m[1].match(new RegExp('('+BP+')\\s*[x×]\\s*(\\d{1,2})\\s*$','i'));if(im&&Math.abs(bonZahl(im[1])*im[2]-p)<.015){n=name(m[1].slice(0,im.index));y.m=+im[2]}
    if(!/[a-zäöü]{2}/i.test(n)){if(offen)n=name(offen)+(n&&/%/.test(n)?' '+n:'');else if(vor&&p<0)n='Rabatt';else{fehlt++;continue}}
    if(start&&Math.abs(start[2]-p)<.015){if(start[0]>1)y.m=start[0];treffer+=2}start=0;offen='';
    vor=nach(n.slice(0,80),/rabatt|gutschein|nachlass|ersparnis|^-\s?\d+\s?%/i.test(n)?-Math.abs(p):p,y);
  }
  const A=betraege.map(x=>x[1]),zs0=rund(r.pos.reduce((a,x)=>a+x.p,0)),S0=A.find((a,i)=>A.indexOf(a)!==i)||(betraege.find(x=>!x[0])||[])[1],lu=ohne.filter(x=>x[0]>0&&x[0]<=r.pos.length&&!r.pos.some(y=>y.t===x[1]));
  /* Genau ein Name ohne Preis: Der Preis ergibt sich aus der Summe */
  if(S0&&lu.length===1&&rund(S0-zs0)>0&&rund(S0-zs0)<200)r.pos.splice(lu[0][0],0,{t:lu[0][1].slice(0,80),p:rund(S0-zs0),neu:1});
  const zs=rund(r.pos.reduce((a,x)=>a+x.p,0));
  r.s=A.find(a=>Math.abs(a-zs)<.005)||A.find((a,i)=>A.indexOf(a)!==i)||(betraege.find(x=>!x[0])||betraege[0]||[])[1]||Math.max(0,zs);r.passt=r.pos.length>0&&A.length>0&&Math.abs(r.s-zs)<.005;r.diff=rund(r.s-zs);r.g=(r.passt?6:0)+treffer*2+r.pos.length-ohne.length-fehlt*3-Math.min(6,Math.abs(r.diff));
  return r;
}
let bonW=null;
function bonWerk(melde){
  return bonW??=(async()=>{
    await api('lesen',{},170);
    if(!window.Tesseract)await new Promise((g,f)=>{const s=document.createElement('script');s.src='./?lesen=tesseract.js';s.onload=g;s.onerror=()=>f(new Error('Die Texterkennung konnte nicht geladen werden.'));document.head.append(s)});
    const u=location.origin+location.pathname;
    return Tesseract.createWorker('deu',1,{workerPath:u+'?lesen=worker.js',corePath:u+'?lesen=kern.js',langPath:u+'?lesen=s',workerBlobURL:false,logger:m=>m.status==='recognizing text'&&bonMelde?.(m.progress)});
  })().catch(e=>{bonW=null;throw e instanceof Error?e:new Error('Die Texterkennung konnte nicht gestartet werden.')});
}
let bonMelde=null;
const BONNEIG=[0,.012,-.012,.024,-.024,.038,-.038,.052,-.052];
function bonBestes(WL){let b=null;for(const n of BONNEIG){const Z=WL.flatMap(w=>bonZeilen(w,n)),r=bonLesen(Z);r.zeilen=Z;if(!b||r.g>b.g+.5)b=r}return b}
const bonWorte=d=>(d.blocks||[]).flatMap(b=>b.paragraphs.flatMap(p=>p.lines.flatMap(l=>l.words)));
/* Zwei Leseweisen: Passt bei der ersten die Summe nicht, wird mit der zweiten verglichen und die bessere genommen */
async function bonErkennen(bilder,melde){
  const w=await bonWerk(),L=[],n=bilder.length;let Z=[];
  for(const[i,b]of bilder.entries()){bonMelde=x=>melde?.((i+x/2)/n);const c=bonBild(b);L.push(c);await w.setParameters({tessedit_pageseg_mode:'6',preserve_interword_spaces:'1',user_defined_dpi:'200'});Z.push(bonWorte((await w.recognize(c,{},{blocks:true,text:false})).data))}
  const r=bonBestes(Z);if(r.passt&&!r.pos.some(x=>x.neu))return r;
  Z=[];for(const[i,c]of L.entries()){bonMelde=x=>melde?.(.5+(i+x)/2/n);await w.setParameters({tessedit_pageseg_mode:'11'});Z.push(bonWorte((await w.recognize(c,{},{blocks:true,text:false})).data))}
  const q=bonBestes(Z),[a,b]=q.g>r.g+.5?[q,r]:[r,q];a.d||=b.d;a.laden||=b.laden;a.kat||=b.kat;return a;
}
