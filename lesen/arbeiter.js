/* Liest Text auf Fotos. Läuft als eigener Arbeiter im Gerät, damit die Seite bedienbar bleibt.
   Zwei Schritte mit den Modellen von PP-OCRv6: Textstücke finden, dann jedes Stück lesen. */
const ZEICHEN=["","!","\"","#","$","%","&","'","(",")","*","+",",","-",".","/",":",";","<","=",">","?","@","[","\\","]","^","_","`","{","|","}","~","0","1","2","3","4","5","6","7","8","9","A","B","C","D","E","F","G","H","I","J","K","L","M","N","O","P","Q","R","S","T","U","V","W","X","Y","Z","a","b","c","d","e","f","g","h","i","j","k","l","m","n","o","p","q","r","s","t","u","v","w","x","y","z","¢","£","¤","¥","¦","§","¨","©","ª","«","¬","®","¯","°","±","²","³","´","µ","¶","·","¸","¹","º","»","¼","½","¾","¿","À","Á","Â","Ã","Ä","Å","Æ","Ç","È","É","Ê","Ë","Ì","Í","Î","Ï","Ð","Ñ","Ò","Ó","Ô","Õ","Ö","×","Ø","Ù","Ú","Û","Ü","Ý","Þ","ß","à","á","â","ã","ä","å","æ","ç","è","é","ê","ë","ì","í","î","ï","ð","ñ","ò","ó","ô","õ","ö","÷","ø","ù","ú","û","ü","ý","þ","ÿ","Ā","ā","Ă","ă","Ą","ą","Ć","ć","Ĉ","ĉ","Ċ","ċ","Č","č","Ď","ď","Đ","đ","Ē","ē","Ĕ","ĕ","Ė","ė","Ę","ę","Ě","ě","Ĝ","ĝ","Ğ","ğ","Ġ","ġ","Ģ","ģ","Ĥ","ĥ","Ħ","ħ","Ĩ","ĩ","Ī","ī","Ĭ","ĭ","Į","į","İ","ı","Ĳ","ĳ","Ĵ","ĵ","Ķ","ķ","ĸ","Ĺ","ĺ","Ļ","ļ","Ľ","ľ","Ŀ","ŀ","Ł","ł","Ń","ń","Ņ","ņ","Ň","ň","ŉ","Ŋ","ŋ","Ō","ō","Ŏ","ŏ","Ő","ő","Œ","œ","Ŕ","ŕ","Ŗ","ŗ","Ř","ř","Ś","ś","Ŝ","ŝ","Ş","ş","Š","š","Ţ","ţ","Ť","ť","Ŧ","ŧ","Ũ","ũ","Ū","ū","Ŭ","ŭ","Ů","ů","Ű","ű","Ų","ų","Ŵ","ŵ","Ŷ","ŷ","Ÿ","Ź","ź","Ż","ż","Ž","ž","ſ","Ω","–","—","‘","’","“","”","•","…","€"," "];
const V=new URL(location.href).searchParams.get('v')||'',U=n=>location.origin+location.pathname+'?lesen='+n+'&v='+V;
const hole=async(n,wie)=>{
  const r=await fetch(U(n));if(!r.ok)throw new Error('fehlt');const g=+r.headers.get('Content-Length')||0,T=[];let da=0;
  for(const l=r.body.getReader();;){const{done,value}=await l.read();if(done)break;T.push(value);da+=value.length;wie(da,g)}
  return new Uint8Array(await new Response(new Blob(T).stream().pipeThrough(new DecompressionStream('gzip'))).arrayBuffer());
};
let werk=null;
const start=()=>werk??=(async()=>{
  importScripts(U('ort.js'));
  const N=['kern.wasm.gz','finden.onnx.gz','lesen.onnx.gz'],S=[3.8,3.6,5.7],st=[0,0,0],[k,f,l]=await Promise.all(N.map((n,i)=>hole(n,(a,b)=>{st[i]=S[i]*Math.min(1,a/(b||S[i]*1e6));postMessage({laden:(st[0]+st[1]+st[2])/13.1})})));
  ort.env.wasm.numThreads=1;ort.env.wasm.proxy=false;ort.env.wasm.wasmPaths={mjs:U('kern.mjs')};ort.env.wasm.wasmBinary=k;ort.env.logLevel='error';
  const o={executionProviders:['wasm'],graphOptimizationLevel:'all'};
  return{f:await ort.InferenceSession.create(f,o),l:await ort.InferenceSession.create(l,o)};
})().catch(e=>{werk=null;throw e});
const zahlen=(p,n)=>{const o=new Float32Array(3*n);for(let i=0;i<n;i++){o[i]=p[4*i+2]/127.5-1;o[n+i]=p[4*i+1]/127.5-1;o[2*n+i]=p[4*i]/127.5-1}return o};
/* Zusammenhängende Flächen der Karte werden zu schrägen Rechtecken [Mitte, Breite, Höhe, Steigung] */
function stuecke(k,w,h){
  const m=new Uint8Array(w*h),A=[],st=new Int32Array(w*h);
  for(let s=0;s<w*h;s++)if(!m[s]&&k[s]>.3){
    let n=0,e=0;st[e++]=s;m[s]=1;const P=[];let sx=0,sy=0,sk=0;
    while(n<e){const i=st[n++],x=i%w,y=i/w|0;P.push(x,y);sx+=x;sy+=y;sk+=k[i];
      for(let dy=-1;dy<2;dy++)for(let dx=-1;dx<2;dx++){const X=x+dx,Y=y+dy,j=Y*w+X;if(X>=0&&Y>=0&&X<w&&Y<h&&!m[j]&&k[j]>.3){m[j]=1;st[e++]=j}}}
    if(n<12||sk/n<.5)continue;
    const mx=sx/n,my=sy/n;let xx=0,xy=0,yy=0;for(let i=0;i<P.length;i+=2){const a=P[i]-mx,b=P[i+1]-my;xx+=a*a;xy+=a*b;yy+=b*b}
    let t=.5*Math.atan2(2*xy,xx-yy);if(xx<yy*3)t=0;if(Math.abs(t)>.6)continue;
    const c=Math.cos(t),q=Math.sin(t);let u0=1e9,u1=-1e9,v0=1e9,v1=-1e9;for(let i=0;i<P.length;i+=2){const a=P[i]-mx,b=P[i+1]-my,u=a*c+b*q,v=b*c-a*q;u0=Math.min(u0,u);u1=Math.max(u1,u);v0=Math.min(v0,v);v1=Math.max(v1,v)}
    const B=u1-u0+1,H=v1-v0+1,d=B*H*1.6/(2*(B+H)),u=(u0+u1)/2,v=(v0+v1)/2;if(B<3||H<3)continue;
    A.push({x:mx+u*c-v*q+.5,y:my+u*q+v*c+.5,b:B+2*d,h:H+2*d,t});
  }
  return A;
}
/* Ein schräges Rechteck gerade gezogen und auf 48 Punkte Höhe gebracht */
function schnitt(p,W,H,r,w){
  const o=new Float32Array(3*48*w),n=48*w,c=Math.cos(r.t),s=Math.sin(r.t),ab=Math.max(1,Math.round(r.h/48));
  for(let y=0;y<48;y++)for(let x=0;x<w;x++){let R=0,G=0,B=0;
    for(let a=0;a<ab;a++)for(let b=0;b<ab;b++){
      const u=((x+(b+.5)/ab)/w-.5)*r.b,v=((y+(a+.5)/ab)/48-.5)*r.h,X=Math.max(0,Math.min(W-1.001,r.x+u*c-v*s-.5)),Y=Math.max(0,Math.min(H-1.001,r.y+u*s+v*c-.5)),x0=X|0,y0=Y|0,fx=X-x0,fy=Y-y0,i=4*(y0*W+x0),j=i+4*W,g=(1-fx)*(1-fy),h=fx*(1-fy),k=(1-fx)*fy,l=fx*fy;
      R+=p[i]*g+p[i+4]*h+p[j]*k+p[j+4]*l;G+=p[i+1]*g+p[i+5]*h+p[j+1]*k+p[j+5]*l;B+=p[i+2]*g+p[i+6]*h+p[j+2]*k+p[j+6]*l}
    const i=y*w+x,d=ab*ab*127.5;o[i]=B/d-1;o[n+i]=G/d-1;o[2*n+i]=R/d-1}
  return o;
}
onmessage=async({data:{nr,gross,klein}})=>{
  try{
    const S=await start();if(!gross)return postMessage({nr,ok:1});
    const K=new ort.Tensor('float32',zahlen(klein.p,klein.w*klein.h),[1,3,klein.h,klein.w]),k=Object.values(await S.f.run({x:K}))[0],q=1/klein.f,A=stuecke(k.data,klein.w,klein.h).map(r=>({x:r.x*q,y:r.y*q,b:r.b*q,h:r.h*q,t:r.t})).filter(r=>r.b>8&&r.h>8).sort((a,b)=>a.y-b.y).slice(0,400),E=[];
    postMessage({nr,wie:.3});
    for(const[i,r]of A.entries()){
      const w=Math.max(32,Math.min(2000,Math.ceil(48*r.b/r.h/16)*16)),d=Object.values(await S.l.run({x:new ort.Tensor('float32',schnitt(gross.p,gross.w,gross.h,r,w),[1,3,48,w])}))[0],[,T,C]=d.dims;
      let t='',vor=0,g=0,n=0;for(let z=0;z<T;z++){let b=0,m=-1;for(let c=0;c<C;c++){const v=d.data[z*C+c];if(v>m){m=v;b=c}}if(b&&b!==vor){t+=ZEICHEN[b];g+=m;n++}vor=b}
      if(n&&g/n>.5&&t.trim())E.push({text:t.trim(),g:g/n,x:r.x,y:r.y,b:r.b,h:r.h,t:r.t});
      if(i%4===3)postMessage({nr,wie:.3+.7*i/A.length});
    }
    postMessage({nr,erg:E});
  }catch(e){postMessage({nr,fehler:String(e?.message||e)})}
};
