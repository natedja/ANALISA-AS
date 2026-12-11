/* ===== EXPORT PROJECT (PDF / PowerPoint) =====
   Laporan dibuat di browser dari data project (subjek, grup, dan periode terpilih). Semua bagian ikut dilaporkan meski panelnya tidak sedang dibuka:
   Tracking Isu (semua isu), Jaringan komentar (semua platform), rangkuman tiap Top isu, hashtag/wordcloud versi "Semua", peta mode dominan. Grafik diambil dari SVG dashboard
   (warna tema diselesaikan lalu dijadikan PNG). Pustaka jsPDF / PptxGenJS dimuat dari CDN hanya saat tombol Export dipakai. */
const EXP_C={ink:'0F172A',mut:'64748B',soft:'94A3B8',line:'E2E8F0',bg:'F8FAFC',card:'FFFFFF',navy:'0B1220',navy2:'1B2742',cy:'22D3EE',vi:'8B5CF6',s:['EF4444','3B82F6','10B981']};
const EXP_PL=['06B6D4','E0489A','3D6CF0','475569','111827','14B8C4','8B5CF6'],EXP_W=13.333,EXP_H=7.5;
const EXP_LIB={pdf:['https://cdn.jsdelivr.net/npm/jspdf@2.5.1/dist/jspdf.umd.min.js','jspdf'],pptx:['https://cdn.jsdelivr.net/npm/pptxgenjs@3.12.0/dist/pptxgen.bundle.js','PptxGenJS']};
function expLib(f){const [src,g]=EXP_LIB[f];return window[g]?Promise.resolve(window[g]):new Promise((ok,no)=>{const s=document.createElement('script');s.src=src;s.async=true;
 s.onload=()=>window[g]?ok(window[g]):no(new Error('Pustaka export gagal dimuat'));s.onerror=()=>{s.remove();no(new Error('Pustaka export tidak bisa diunduh. Periksa koneksi internet lalu coba lagi.'))};document.head.appendChild(s)})}
const expAscii=s=>String(s??'').replace(/[‘’]/g,"'").replace(/[“”]/g,'"').replace(/[–—]/g,'-').replace(/…/g,'...').replace(/[•●]/g,'·').replace(/▲/g,'+').replace(/▼/g,'-').replace(/\s+/g,' ').normalize('NFC').replace(/[^\x20-\x7E -ÿ]/g,'');
const expCut=(s,n)=>{s=String(s??'').replace(/\s+/g,' ').trim();return s.length>n?s.slice(0,n-1).trimEnd()+'…':s};
const expN=n=>(+n||0).toLocaleString('id-ID'),expPct=(a,b)=>b?Math.round(a/b*100):0,expUrl=u=>/^https?:\/\//i.test(String(u||''))?String(u):'';
function expDelta(c,p){if(!p&&!c)return '0%';if(!p)return 'baru';const v=(c-p)/p*100;return (v>0?'+':'')+v.toLocaleString('id-ID',{maximumFractionDigits:1})+'%'}

/* --- grafik dashboard -> PNG --- */
let expCv;function expRgb(c){if(!expCv){expCv=document.createElement('canvas');expCv.width=expCv.height=1}const x=expCv.getContext('2d',{willReadFrequently:true});
 x.clearRect(0,0,1,1);x.fillStyle='#000';x.fillStyle=c;x.fillRect(0,0,1,1);const d=x.getImageData(0,0,1,1).data;return d[3]===255?`rgb(${d[0]},${d[1]},${d[2]})`:`rgba(${d[0]},${d[1]},${d[2]},${(d[3]/255).toFixed(3)})`}
function expBg(){const t=document.createElement('div');t.style.cssText='position:absolute;left:-9999px;top:0;width:1px;height:1px;background:var(--bg1)';document.body.appendChild(t);
 const c=expRgb(getComputedStyle(t).backgroundColor);t.remove();return /^rgba/.test(c)?(document.documentElement.getAttribute('data-theme')==='dark'?'#141114':'#ffffff'):c}
const EXP_PROPS=['fill','stroke','fill-opacity','stroke-opacity','stroke-width','stroke-dasharray','stroke-linecap','stroke-linejoin','opacity','font-size','font-weight','font-family','font-style','display','visibility','stop-color','stop-opacity','text-anchor','dominant-baseline','letter-spacing'];
async function expSvg(id,bg){const el=document.getElementById(id);if(!el||el.childElementCount<2)return null;
 const vb=(el.getAttribute('viewBox')||'').trim().split(/[\s,]+/).map(Number);if(vb.length<4||!(vb[2]>0)||!(vb[3]>0))return null;
 const cl=el.cloneNode(true),src=[el,...el.querySelectorAll('*')],dst=[cl,...cl.querySelectorAll('*')],cache=new Map();
 const col=v=>{v=v.replace(/url\((["']?)[^#"')]*#/,'url($1#');if(!/^(rgb|hsl|color|lab|lch|oklab|oklch|hwb|#)/i.test(v))return v;if(!cache.has(v))cache.set(v,expRgb(v));return cache.get(v)};
 src.forEach((e,i)=>{const cs=getComputedStyle(e),d=dst[i];let st='';EXP_PROPS.forEach(p=>{let v=cs.getPropertyValue(p);if(!v)return;if(p==='fill'||p==='stroke'||p==='stop-color')v=col(v);st+=p+':'+v+';'});d.setAttribute('style',st);d.removeAttribute('class');d.removeAttribute('tabindex')});
 const W=vb[2],H=vb[3],S=2;cl.setAttribute('xmlns','http://www.w3.org/2000/svg');cl.setAttribute('width',W);cl.setAttribute('height',H);
 const img=new Image();await new Promise((ok,no)=>{img.onload=ok;img.onerror=()=>no(new Error('Grafik '+id+' gagal diolah'));img.src='data:image/svg+xml;charset=utf-8,'+encodeURIComponent(new XMLSerializer().serializeToString(cl))});
 const pad=Math.round(Math.min(W,H)*.035),cv=document.createElement('canvas');cv.width=Math.round((W+pad*2)*S);cv.height=Math.round((H+pad*2)*S);const x=cv.getContext('2d');
 x.fillStyle=bg;x.beginPath();if(x.roundRect)x.roundRect(0,0,cv.width,cv.height,16*S);else x.rect(0,0,cv.width,cv.height);x.fill();x.drawImage(img,pad*S,pad*S,W*S,H*S);
 return{d:cv.toDataURL('image/png'),w:cv.width,h:cv.height}}

/* --- data per Top isu (sama dengan panel rangkuman isu di dashboard) --- */
function expTopics(R){return (PJ.tops||[]).slice(0,10).map(e=>{const L=R.filter(q=>pjTk(q)===e.k),T=pjSumStats(L),m=new Map();
 L.forEach(q=>{if(!(q.pl|0))return;const a=pjAcct(q);if(!a)return;let o=m.get(a.k);if(!o){o={...a,c:0,s:[0,0,0]};m.set(a.k,o)}o.c++;o.s[q.s]++});
 const so=[1,2,3,4,5,6],sS=[0,1,2].map(k=>so.reduce((a,i)=>a+(T.pl[i]?T.pl[i].s[k]:0),0));
 return{e,L,n:L.length,on:T.pl[0]?T.pl[0].n:0,so:so.reduce((a,i)=>a+(T.pl[i]?T.pl[i].n:0),0),sS,oS:T.pl[0]?T.pl[0].s:[0,0,0],pl:PJ_PORD.filter(i=>i>0&&T.pl[i]&&T.pl[i].n).map(i=>({i,n:T.pl[i].n,eg:T.pl[i].eg})),md:T.md.slice(0,5),acc:[...m.values()].sort((a,b)=>b.c-a.c).slice(0,5),sum:null}})}
/* rangkuman AI per isu (di-cache server; isu yang sudah pernah dibuka tidak memanggil AI lagi) */
async function expSums(X,prog){for(let i=0;i<X.topics.length;i++){const t=X.topics[i];if(!t.n)continue;prog(i+1,X.topics.length);
 try{t.sum=await Promise.race([api('/projects/'+encodeURIComponent(PJ.slug)+'/topic',{method:'POST',body:{topic:t.e.t,ids:t.L.map(q=>q.id),force:false}}),new Promise((_,no)=>setTimeout(()=>no(new Error('timeout')),45000))])}catch(e){t.sum={err:e.message}}}}
/* potret semua tampilan, lalu kembalikan tampilan pengguna seperti semula */
async function expShots(one){const V=PJ.or3,st={orV:PJ.orV,orT:PJ.orT,orSrc:PJ.orSrc,netPl:PJ.netPl,top:{...PJ.top},mode:PJ.mode,auto:V?V.auto:null},im={};
 try{if(V)V.auto=false;PJ.orV='or';PJ.orT=null;PJ.orSrc='so';PJ.netK=null;pjOrigin();im.or=await one('pjOrSvg');
  PJ.orV='net';PJ.netPl=new Set(PJ_NETP);PJ.netK=null;pjOrigin();im.net=await one('pjOrSvg');im.netI=PJ.netInfo||{nC:0};
  const cmA=st.top.cm!==0&&typeof pjCm==='function';PJ.top.wc=0;PJ.top.ht=0;PJ.top.cm=0;PJ.mode='dom';pjWc();pjHt();pjMap();if(cmA)pjCm();
  im.chart=await one('pjChart');im.map=await one('pjMap');im.ht=await one('pjHtSvg');im.wc=await one('pjWcSvg');im.cm=PJ.cmRows&&PJ.cmRows.length?await one('pjCmSvg'):null}
 finally{Object.assign(PJ,{orV:st.orV,orT:st.orT,orSrc:st.orSrc,netPl:st.netPl,top:st.top,mode:st.mode,netK:null});if(V&&st.auto!==null)V.auto=st.auto;
  pjOrigin();pjWc();pjHt();pjMap();if(st.top.cm!==0&&typeof pjCm==='function')pjCm();if(typeof pjTopSync==='function')pjTopSync()}
 return im}

/* --- data laporan --- */
function expData(){const g=PJ.g,A=PJ.A||pjAgg(),I=pjItems(),R=I.filter(pjInR),z=()=>({n:0,on:0,so:0,s:[0,0,0],lk:0,cm:0}),c=z(),p=z();
 I.forEach(q=>{const o=q.a>=0&&q.a<g.lim?c:q.a>=g.lim&&q.a<2*g.lim?p:null;if(!o)return;o.n++;(q.pl|0)===0?o.on++:o.so++;o.s[q.s]++;o.lk+=q.lk|0;o.cm+=q.cm|0});
 const P=pjPaths(),prov=A.prov.map((v,i)=>({n:P[i]?P[i][0]:'',s:v,t:v[0]+v[1]+v[2]})).filter(e=>e.t).sort((a,b)=>b.t-a.t);
 let pk=-1,pv=0;A.day.forEach((v,i)=>{const t=v[0]+v[1]+v[2];if(t>pv){pv=t;pk=i}});
 const ht=new Map();R.forEach(q=>(q.h||[]).forEach(w=>{let e=ht.get(w);if(!e){e={w,n:0,s:[0,0,0]};ht.set(w,e)}e.n++;e.s[q.s]++}));
 return{A,c,p,prov,peak:pk>=0?{l:pjBl(pk),n:pv}:null,ht:[...ht.values()].sort((a,b)=>b.n-a.n||a.w.localeCompare(b.w)).slice(0,12),
  posts:R.filter(q=>q.pl|0).sort((a,b)=>pjEg(b)-pjEg(a)||a.a-b.a).slice(0,8),or:pjOrData('so',null),orLab:'Semua isu subjek · media sosial',topics:expTopics(R),
  tops:(PJ.tops||[]).slice(0,10),hr:!!PJ.g.hr,proj:PJ.title||PJ.slug||'Project',subj:PJ.subj[PJ.cur]||PJ.cur||'',grp:PJ.groups.length&&PJ.grp!=='all'?pjGname():'',per:PJ.g.label,prev:PJ.g.t,
  now:new Date().toLocaleString('id-ID',{timeZone:'Asia/Jakarta',day:'numeric',month:'long',year:'numeric',hour:'2-digit',minute:'2-digit'})+' WIB'}}

/* --- dua "kanvas" dengan perintah yang sama (satuan inci, 13,333 x 7,5) --- */
function expPdfDoc(lib){const doc=new lib.jsPDF({orientation:'landscape',unit:'in',format:[EXP_W,EXP_H],compress:true});let first=true;const h=x=>'#'+x;
 const al=(a,fn)=>{if(a!=null&&a<1){doc.saveGraphicsState();doc.setGState(new doc.GState({opacity:a}));fn();doc.restoreGraphicsState()}else fn()};
 return{page(bg){if(!first)doc.addPage([EXP_W,EXP_H],'landscape');first=false;doc.setFillColor(h(bg));doc.rect(0,0,EXP_W,EXP_H,'F')},
  rect(x,y,w,hh,fill,o={}){al(o.alpha,()=>{doc.setFillColor(h(fill));let st='F';if(o.line){doc.setDrawColor(h(o.line));doc.setLineWidth(.012);st='FD'}const r=Math.min(o.r||0,w/2,hh/2);r?doc.roundedRect(x,y,w,hh,r,r,st):doc.rect(x,y,w,hh,st)})},
  ellipse(x,y,w,hh,fill,a){al(a,()=>{doc.setFillColor(h(fill));doc.ellipse(x+w/2,y+hh/2,w/2,hh/2,'F')})},
  text(t,x,y,w,hh,o={}){const sz=o.size||12;doc.setFont('helvetica',o.bold?'bold':o.italic?'italic':'normal');doc.setFontSize(sz);doc.setTextColor(h(o.color||EXP_C.ink));
   const lh=sz/72*1.2;let L=doc.splitTextToSize(expAscii(t),w);const mx=Math.max(1,Math.floor(hh/lh+.05));if(L.length>mx){L=L.slice(0,mx);L[mx-1]=L[mx-1].replace(/\s*\S*$/,'')+'...'}
   const th=L.length*lh,y0=(o.valign==='middle'?y+(hh-th)/2:o.valign==='bottom'?y+hh-th:y)+sz/72*.92,ax=o.align==='center'?x+w/2:o.align==='right'?x+w:x;
   L.forEach((ln,i)=>doc.text(ln,ax,y0+i*lh,{align:o.align||'left'}));if(o.link)doc.link(x,y,w,hh,{url:o.link})},
  img(d,x,y,w,hh){doc.addImage(d,'PNG',x,y,w,hh,undefined,'FAST')},
  save:n=>doc.save(n),raw:doc}}
function expPptDoc(Lib,X){const p=new Lib();p.layout='LAYOUT_WIDE';p.author='Analisaas';p.company='Analisaas';p.title=X.proj+' · '+X.per;let s;
 const tr=a=>a!=null&&a<1?Math.round((1-a)*100):0;
 return{page(bg){s=p.addSlide();s.background={color:bg}},
  rect(x,y,w,h,fill,o={}){const op={x,y,w,h,fill:{color:fill,transparency:tr(o.alpha)},line:o.line?{color:o.line,width:.75}:{color:fill,width:0,transparency:100}};if(o.r)op.rectRadius=Math.min(o.r,w/2,h/2);s.addShape(o.r?p.ShapeType.roundRect:p.ShapeType.rect,op)},
  ellipse(x,y,w,h,fill,a){s.addShape(p.ShapeType.ellipse,{x,y,w,h,fill:{color:fill,transparency:tr(a)},line:{color:fill,width:0,transparency:100}})},
  text(t,x,y,w,h,o={}){const run={color:o.color||EXP_C.ink};if(o.link)run.hyperlink={url:o.link};
   s.addText([{text:String(t??''),options:run}],{x,y,w,h,fontFace:'Calibri',fontSize:o.size||12,bold:!!o.bold,italic:!!o.italic,color:o.color||EXP_C.ink,align:o.align||'left',valign:o.valign||'top',margin:0,fit:'shrink',paraSpaceBefore:0,paraSpaceAfter:0})},
  img(d,x,y,w,h){s.addImage({data:d.replace(/^data:/,''),x,y,w,h})},
  save:n=>p.writeFile({fileName:n}),raw:p}}

function expFit(D,im,x,y,w,h){if(!im){D.rect(x,y,w,h,EXP_C.bg,{r:.1});D.text('Grafik tidak tersedia pada pilihan ini',x,y,w,h,{size:12,color:EXP_C.soft,align:'center',valign:'middle'});return}
 const k=Math.min(w/im.w,h/im.h),iw=im.w*k,ih=im.h*k;D.img(im.d,x+(w-iw)/2,y+(h-ih)/2,iw,ih)}

/* --- isi laporan (11 halaman + 1 halaman per Top isu) --- */
function expDeck(D,X,im){const C=EXP_C,W=EXP_W,LAB=['Negatif','Netral','Positif'];let n=0;
 const foot=X.proj+' · '+X.subj+(X.grp?' · '+X.grp:'')+' · '+X.per;
 const head=(t,sub)=>{n++;D.page(C.bg);D.rect(0,0,W,.08,C.cy);D.rect(0,0,4.6,.08,C.vi);D.text(t,.6,.36,10.6,.6,{size:26,bold:true});if(sub)D.text(sub,.6,.97,10.9,.32,{size:12,color:C.mut});
  D.text(String(n).padStart(2,'0'),11.5,.34,1.23,.62,{size:28,bold:true,color:'CBD5E1',align:'right'});D.rect(.6,6.98,W-1.2,.012,C.line);
  D.text('ANALISAAS  ·  '+expCut(foot,120),.6,7.06,10,.28,{size:9,color:C.soft});D.text('Halaman '+n,10.73,7.06,2,.28,{size:9,color:C.soft,align:'right'})};
 const card=(x,y,w,h)=>D.rect(x,y,w,h,C.card,{r:.1,line:C.line});
 const sbar=(x,y,w,h,s)=>{const t=s[0]+s[1]+s[2];if(!t){D.rect(x,y,w,h,C.line);return}let xx=x;[0,1,2].forEach(k=>{if(!s[k])return;const ww=w*s[k]/t;D.rect(xx,y,ww,h,C.s[k]);xx+=ww})};
 const tot=X.c.n;

 // 1. Sampul
 n++;D.page(C.navy);D.ellipse(8.1,-2.7,7.8,7.8,C.vi,.3);D.ellipse(10.5,3.1,5.4,5.4,C.cy,.2);D.ellipse(11.55,6.0,.9,.9,C.cy,.45);D.ellipse(12.15,.75,.5,.5,'FFFFFF',.35);D.ellipse(9.4,4.4,.22,.22,'FFFFFF',.5);
 D.rect(.8,1.2,.65,.06,C.cy);D.text('LAPORAN MONITORING ISU',.8,1.4,7,.34,{size:12,bold:true,color:C.cy});
 D.text(expCut(X.proj,70),.8,1.9,8.2,1.75,{size:40,bold:true,color:'FFFFFF'});
 D.text('Subjek: '+X.subj+(X.grp?'  ·  Grup: '+X.grp:''),.8,3.72,8.2,.42,{size:16,color:'CBD5E1'});
 D.rect(.8,4.35,5.2,.52,C.navy2,{r:.26});D.text('Periode  '+X.per,1.05,4.35,4.9,.52,{size:13,bold:true,color:'FFFFFF',valign:'middle'});
 [['Total sebaran',pjFmt(tot)],['Positif',expPct(X.c.s[2],tot)+'%'],['Negatif',expPct(X.c.s[0],tot)+'%'],['Interaksi sosmed',pjFmt(X.c.lk+X.c.cm)]].forEach((k,i)=>{const x=.8+i*2.1;
  D.rect(x,5.45,.04,.85,i===2?C.s[0]:i===1?C.s[2]:C.cy);D.text(k[1],x+.18,5.42,1.85,.55,{size:24,bold:true,color:'FFFFFF'});D.text(k[0],x+.18,5.98,1.85,.3,{size:10.5,color:C.soft})});
 D.text('Dibuat '+X.now+'  ·  Analisaas',.8,6.85,8,.3,{size:9.5,color:'64748B'});

 // 2. Ikhtisar
 head('Ikhtisar','Ringkasan '+X.per+', dibanding '+X.prev+' sebelumnya');
 [['Total sebaran',tot,X.p.n,`Online ${expN(X.c.on)} · Sosmed ${expN(X.c.so)}`,C.cy,0],['Positif',X.c.s[2],X.p.s[2],expPct(X.c.s[2],tot)+'% dari total sebaran',C.s[2],0],['Netral',X.c.s[1],X.p.s[1],expPct(X.c.s[1],tot)+'% dari total sebaran',C.s[1],0],
  ['Negatif',X.c.s[0],X.p.s[0],expPct(X.c.s[0],tot)+'% dari total sebaran',C.s[0],1],['Interaksi sosmed',X.c.lk+X.c.cm,X.p.lk+X.p.cm,`Suka ${pjFmt(X.c.lk)} · Komentar ${pjFmt(X.c.cm)}`,C.vi,0]].forEach((k,i)=>{
  const x=.6+i*2.45,y=1.55,w=2.3,h=1.8,up=k[1]>k[2],dn=k[1]<k[2];card(x,y,w,h);D.rect(x+.22,y+.22,.45,.07,k[4]);
  D.text(k[0],x+.22,y+.38,w-.44,.3,{size:11,bold:true,color:C.mut});D.text(pjFmt(k[1]),x+.22,y+.68,w-.44,.58,{size:28,bold:true});
  D.text(expDelta(k[1],k[2])+' vs sebelumnya',x+.22,y+1.25,w-.44,.24,{size:9.5,bold:true,color:!up&&!dn?C.mut:(up!==!!k[5])?'059669':'E11D48'});D.text(k[3],x+.22,y+1.49,w-.44,.24,{size:9,color:C.soft})});
 card(.6,3.6,7.5,3.2);D.text('Sebaran per platform',.85,3.78,5,.32,{size:13,bold:true});const mxp=Math.max(1,...X.A.pl.map(v=>v||0));
 PJ_PORD.forEach((pi,j)=>{const y=4.22+j*.36,v=X.A.pl[pi]||0;D.text(pjPN(pi),.85,y,1.9,.3,{size:10.5,valign:'middle'});D.rect(2.8,y+.08,4.3,.15,'EEF2F7',{r:.075});
  if(v)D.rect(2.8,y+.08,Math.max(.15,4.3*v/mxp),.15,EXP_PL[pi]||C.soft,{r:.075});D.text(expN(v),7.15,y,.75,.3,{size:10.5,bold:true,align:'right',valign:'middle'})});
 card(8.3,3.6,4.43,3.2);D.text('Komposisi sentimen',8.55,3.78,3.9,.32,{size:13,bold:true});sbar(8.55,4.28,3.93,.34,X.c.s);
 [2,1,0].forEach((k,j)=>{const y=4.88+j*.56;D.ellipse(8.55,y+.09,.17,.17,C.s[k]);D.text(LAB[k],8.88,y,1.8,.34,{size:12});D.text(expN(X.c.s[k]),10.5,y,1.05,.34,{size:12,bold:true,align:'right'});D.text(expPct(X.c.s[k],tot)+'%',11.6,y,.9,.34,{size:12,color:C.mut,align:'right'})});

 // 3. Tren sentimen
 head('Tren sentimen',(X.hr?'Per jam':'Per hari')+' · '+X.per);card(.6,1.5,8.7,5.3);expFit(D,im.chart,.8,1.65,8.3,4.6);
 [2,1,0].forEach((k,j)=>{const x=.85+j*1.4;D.ellipse(x,6.43,.15,.15,C.s[k]);D.text(LAB[k],x+.24,6.38,1.1,.26,{size:10,color:C.mut})});
 card(9.5,1.5,3.23,5.3);D.text('Total isu',9.75,1.7,2.8,.3,{size:11,bold:true,color:C.mut});D.text(expN(tot),9.75,2.0,2.8,.65,{size:34,bold:true});
 [0,1,2].forEach((k,j)=>{const y=2.95+j*.62;D.rect(9.75,y,.06,.46,C.s[k]);D.text(LAB[k],9.95,y-.02,1.5,.26,{size:10.5,color:C.mut});D.text(expN(X.c.s[k])+'  ('+expPct(X.c.s[k],tot)+'%)',9.95,y+.2,2.6,.3,{size:13,bold:true})});
 if(X.peak){D.rect(9.75,4.95,2.73,1.55,'F1F5F9',{r:.1});D.text(X.hr?'Jam puncak':'Hari puncak',9.95,5.08,2.4,.28,{size:10.5,bold:true,color:C.mut});D.text(X.peak.l,9.95,5.38,2.4,.5,{size:24,bold:true,color:C.vi});D.text(expN(X.peak.n)+' isu',9.95,5.95,2.4,.3,{size:11,color:C.mut})}

 // 4. Peta
 head('Peta sebaran wilayah','Warna = sentimen dominan per provinsi; makin pekat, makin banyak isu');card(.6,1.5,8.7,5.3);expFit(D,im.map,.75,1.7,8.4,4.9);
 card(9.5,1.5,3.23,5.3);D.text('Provinsi teratas',9.75,1.68,2.8,.32,{size:13,bold:true});
 if(!X.prov.length)D.text('Belum ada isu berwilayah.',9.75,2.2,2.8,.4,{size:11,color:C.mut});
 X.prov.slice(0,7).forEach((e,j)=>{const y=2.15+j*.56;D.text(expCut(e.n,22),9.75,y,2.1,.28,{size:10.5,bold:true});D.text(expN(e.t),11.85,y,.68,.28,{size:10.5,bold:true,align:'right'});sbar(9.75,y+.31,2.78,.1,e.s)});
 if(X.A.nat)D.text(expN(X.A.nat)+' isu nasional / lintas daerah tidak tampil di peta.',9.75,6.2,2.8,.45,{size:9,color:C.mut});

 // 5. Top isu
 head('Top isu','Topik dengan sebaran terbanyak · '+X.per);
 if(!X.tops.length)D.text('Belum ada topik isu pada periode ini.',.6,1.6,10,.4,{size:13,color:C.mut});
 X.tops.forEach((e,i)=>{const x=.6+(i<5?0:6.15),y=1.55+(i%5)*1.06,w=5.98;card(x,y,w,.92);D.ellipse(x+.2,y+.24,.44,.44,i<3?C.vi:'E2E8F0');
  D.text(String(i+1),x+.2,y+.24,.44,.44,{size:13,bold:true,color:i<3?'FFFFFF':C.ink,align:'center',valign:'middle'});D.text(expCut(e.t,82),x+.8,y+.1,w-1,.42,{size:12,bold:true});
  D.text(`${expN(e.n)} isu · Online ${expN(e.on)} · Sosmed ${expN(e.so)}`,x+.8,y+.56,w-3.2,.26,{size:9.5,color:C.mut});sbar(x+w-2.3,y+.62,2.1,.12,e.s)});

 // 5b. Rangkuman tiap Top isu
 X.topics.forEach((t,i)=>{if(!t.n)return;const sm=t.sum&&!t.sum.err?t.sum:null;
  head('Isu #'+(i+1)+' · '+expCut(t.e.t,58),`${expN(t.n)} berita & postingan · Online ${expN(t.on)} · Sosmed ${expN(t.so)}`+(sm&&sm.by?' · rangkuman oleh '+sm.by:sm?' · rangkuman sederhana tanpa AI':''));
  card(.6,1.5,6.3,5.3);const bl=(a,y,mx,col)=>{(a||[]).slice(0,mx).forEach((v,j)=>{const yy=y+j*.42;D.ellipse(.88,yy+.08,.09,.09,col);D.text(v,1.07,yy,5.6,.4,{size:9.5,color:'334155'})})};
  D.text('Apa yang terjadi',.85,1.64,5.8,.28,{size:12,bold:true});
  if(sm){D.text(sm.terjadi||'-',.85,1.95,5.85,1.2,{size:10});D.text('Dampak',.85,3.22,5.8,.28,{size:12,bold:true});bl(sm.dampak,3.52,3,C.s[0]);
   D.text('Rekomendasi penanganan / mitigasi',.85,4.84,5.8,.28,{size:12,bold:true});bl(sm.rekomendasi,5.14,4,C.s[2])}
  else D.text('Rangkuman belum tersedia'+(t.sum&&t.sum.err?' ('+expCut(t.sum.err,80)+')':'')+'. Buka isu ini di dashboard untuk membuatnya.',.85,1.95,5.85,.6,{size:10.5,color:C.mut});
  card(7.1,1.5,5.63,1.3);[['Sentimen media sosial',t.sS,t.so],['Sentimen media massa',t.oS,t.on]].forEach((z,j)=>{const y=1.64+j*.56;D.text(z[0],7.32,y,2.6,.26,{size:10,bold:true,color:C.mut});
   D.text(z[2]?`+${expPct(z[1][2],z[2])}%  ·  ${expPct(z[1][1],z[2])}%  ·  -${expPct(z[1][0],z[2])}%`:'-',9.9,y,2.6,.26,{size:9.5,color:C.mut,align:'right'});sbar(7.32,y+.3,5.18,.12,z[1])});
  card(7.1,2.95,5.63,1.75);D.text('Media sosial per platform',7.32,3.07,4,.28,{size:11,bold:true});const mp=Math.max(1,...t.pl.map(p=>p.n));
  if(!t.pl.length)D.text('Belum ada postingan media sosial.',7.32,3.45,5,.3,{size:10,color:C.mut});
  t.pl.slice(0,5).forEach((p,j)=>{const y=3.42+j*.25;D.text(pjPN(p.i),7.32,y,1.2,.22,{size:9.5,valign:'middle'});D.rect(8.55,y+.06,3.2,.11,'EEF2F7',{r:.05});D.rect(8.55,y+.06,Math.max(.1,3.2*p.n/mp),.11,EXP_PL[p.i]||C.soft,{r:.05});D.text(expN(p.n)+' · eng '+pjFmt(p.eg),11.8,y,.9,.22,{size:8.5,bold:true,align:'right',valign:'middle'})});
  [['Media massa teratas',t.md.map(m=>[m.name,m.n,EXP_PL[0]])],['Akun teratas',t.acc.map(a=>[a.n,a.c,EXP_PL[a.pl]])]].forEach((z,j)=>{const x=7.1+j*2.88;card(x,4.85,2.75,1.95);D.text(z[0],x+.2,4.97,2.4,.28,{size:11,bold:true});
   if(!z[1].length)D.text('-',x+.2,5.3,2.3,.26,{size:10,color:C.mut});z[1].forEach((r,k)=>{const y=5.3+k*.29;D.ellipse(x+.21,y+.07,.11,.11,r[2]||C.soft);D.text(expCut(r[0],22),x+.4,y,1.75,.26,{size:9.5});D.text(expN(r[1]),x+2.1,y,.5,.26,{size:9.5,bold:true,align:'right'})})})});

 // 6. Tracking isu
 const O=X.or,e0=O.A[0];head('Tracking Isu',X.orLab+' · visual 3D');card(.6,1.5,7.3,5.3);expFit(D,im.or,.75,1.65,7.0,5.0);
 if(!e0)D.text('Belum ada postingan dengan nama akun pada pilihan ini.',8.1,1.6,4.6,.6,{size:12,color:C.mut});
 else{D.rect(8.1,1.5,4.63,2.1,C.navy,{r:.1});D.text('AKUN PERTAMA UPLOAD',8.32,1.64,4.2,.26,{size:9.5,bold:true,color:C.cy});
  D.text(expCut(e0.n,30),8.32,1.93,4.2,.5,{size:20,bold:true,color:'FFFFFF'});D.text(pjPN(e0.pl)+' · '+pjWib(e0.t0),8.32,2.45,4.2,.28,{size:10,color:'CBD5E1'});
  D.text(expCut(e0.q0.t,120),8.32,2.78,4.2,.66,{size:10,color:'E2E8F0',link:expUrl(e0.q0.u)});
  D.text(expN(O.A.length)+' akun ikut mengunggah',8.1,3.75,4.6,.3,{size:11.5,bold:true});
  O.A.slice(1,9).forEach((e,j)=>{const y=4.1+j*.34;D.ellipse(8.12,y+.08,.14,.14,EXP_PL[e.pl]||C.soft);D.text((j+2)+'. '+expCut(e.n,28),8.34,y,2.95,.3,{size:10,link:expUrl(e.q0.u)});
   D.text(pjLag(e.t0-e0.t0),11.25,y,1.48,.3,{size:10,bold:true,color:C.mut,align:'right'})})}

 // 6b. Jaringan komentar
 const NI=im.netI||{nC:0};head('Jaringan komentar','Semua isu · semua platform · akun mana berkomentar di unggahan siapa (dari komentar yang sudah dicrawl)');card(.6,1.5,7.3,5.3);
 if(!NI.nC){D.text(NI.cm?'Belum ada komentar pada postingan di periode ini.':'Belum ada komentar yang dicrawl untuk project ini.',.8,1.65,6.9,5.0,{size:12,color:C.soft,align:'center',valign:'middle'})}
 else{expFit(D,im.net,.75,1.65,7.0,5.0);D.rect(8.1,1.5,4.63,1.75,C.navy,{r:.1});D.text('JARINGAN KOMENTAR',8.32,1.64,4.2,.26,{size:9.5,bold:true,color:C.cy});
  D.text(expN(NI.nC)+' komentar',8.32,1.93,4.2,.5,{size:20,bold:true,color:'FFFFFF'});D.text(`${expN(NI.nU)} akun komentator · ${expN(NI.nT)} akun pengunggah · ${expN(NI.BR.length)} penghubung`,8.32,2.45,4.2,.5,{size:10,color:'CBD5E1'});
  const LS=NI.BR.length?NI.BR:NI.TU;D.text(NI.BR.length?'Akun penghubung (komen di 2 akun atau lebih)':'Komentator teraktif',8.1,3.4,4.6,.3,{size:11.5,bold:true});
  LS.slice(0,8).forEach((u,j)=>{const y=3.75+j*.37;D.ellipse(8.12,y+.08,.14,.14,NI.BR.length?'F59E0B':(EXP_PL[u.pl]||C.soft));D.text('@'+expCut(u.h,22)+'  ·  '+pjPN(u.pl),8.34,y,3.1,.3,{size:10});
   D.text(u.to.length+' akun · '+u.c+' kom.',11.2,y,1.53,.3,{size:9.5,bold:true,color:C.mut,align:'right'})})}

 // 7. Hashtag
 head('Hashtag cloud isu','Ukuran = jumlah isu; warna = sentimen dominan');card(.6,1.5,7.9,5.3);expFit(D,im.ht,.75,1.65,7.6,5.0);
 card(8.7,1.5,4.03,5.3);D.text('Hashtag teratas',8.92,1.66,3.6,.32,{size:13,bold:true});if(!X.ht.length)D.text('Belum ada hashtag.',8.92,2.15,3.5,.3,{size:11,color:C.mut});
 X.ht.forEach((e,j)=>{const y=2.1+j*.37;D.ellipse(8.92,y+.08,.14,.14,C.s[pjDom(e.s)]);D.text('#'+expCut(e.w,28),9.16,y,2.7,.3,{size:10.5});D.text(expN(e.n),11.8,y,.75,.3,{size:10.5,bold:true,align:'right'})});

 // 8. Wordcloud
 head('Wordcloud',im.cm?'Kata terbanyak pada judul isu dan komentar media sosial':'Kata terbanyak pada judul isu');
 if(im.cm)[[im.wc,'Judul isu'],[im.cm,'Komentar media sosial']].forEach((z,i)=>{const x=.6+i*6.17;card(x,1.5,5.96,5.3);D.text(z[1],x+.25,1.64,5,.3,{size:12,bold:true});expFit(D,z[0],x+.15,2.02,5.66,4.62)});
 else{card(.6,1.5,12.13,5.3);expFit(D,im.wc,.75,1.65,11.83,5.0)}

 // 9. Postingan teratas
 head('Postingan media sosial teratas','Urut engagement (suka + komentar) · '+X.per);card(.6,1.5,12.13,5.3);
 [['#',.8,.35,'left'],['Postingan',1.2,6.4,'left'],['Platform · Akun',7.95,2.6,'left'],['Suka',10.6,.95,'right'],['Komentar',11.6,1.0,'right']].forEach(h=>D.text(h[0],h[1],1.64,h[2],.26,{size:9.5,bold:true,color:C.soft,align:h[3]}));
 if(!X.posts.length)D.text('Belum ada postingan media sosial pada periode ini.',1.2,2.1,10,.4,{size:12,color:C.mut});
 X.posts.forEach((q,j)=>{const y=2.0+j*.6,a=pjAcct(q);if(j)D.rect(.8,y-.07,11.73,.01,C.line);D.text(String(j+1),.8,y,.35,.5,{size:12,bold:true,color:C.soft,valign:'middle'});
  D.text(expCut(q.t,110),1.2,y,6.5,.5,{size:10.5,bold:true,link:expUrl(q.u),valign:'middle'});D.rect(7.78,y+.1,.07,.3,EXP_PL[q.pl|0]||C.soft);
  D.text(pjPN(q.pl|0)+(a?' · '+expCut(a.n,24):''),7.95,y,2.6,.5,{size:10,color:C.mut,valign:'middle'});D.text(pjFmt(q.lk|0),10.6,y,.95,.5,{size:11,bold:true,align:'right',valign:'middle'});D.text(pjFmt(q.cm|0),11.6,y,1.0,.5,{size:11,bold:true,align:'right',valign:'middle'})});

 // 10. Catatan metodologi
 n++;D.page(C.navy);D.ellipse(-2.2,3.6,6.2,6.2,C.vi,.25);D.ellipse(9.6,-1.6,5.2,5.2,C.cy,.16);D.rect(.8,.75,.65,.06,C.cy);D.text('Catatan metodologi',.8,.95,9,.65,{size:28,bold:true,color:'FFFFFF'});
 [`Data: hasil crawling Analisaas (media online, Instagram, Threads, Facebook, TikTok, X, YouTube) untuk project ${X.proj}, subjek ${X.subj}, periode ${X.per}.`,
  'Sentimen adalah hasil klasifikasi AI dan dapat dikoreksi manual di dashboard.',`Persentase naik/turun dibanding ${X.prev} sebelumnya dengan panjang yang sama.`,
  'Tracking isu: akun pertama upload = unggahan paling awal pada data yang sudah dicrawl, belum tentu sumber pertama di internet.','Interaksi media sosial = jumlah suka + komentar yang terbaca saat crawling. Jaringan komentar hanya memuat komentar yang sudah dicrawl.','Rangkuman tiap isu dibuat AI dari contoh berita & postingan pada isu itu; tanpa API key AI dipakai rangkuman sederhana.'].forEach((t,i)=>{const y=1.75+i*.72;D.ellipse(.82,y+.1,.17,.17,C.cy);D.text(t,1.25,y,10.8,.72,{size:13.5,color:'E2E8F0'})});
 D.text('Dibuat '+X.now+'  ·  Analisaas',.8,6.85,8,.3,{size:10,color:C.soft})}

/* --- tombol & menu di banner --- */
function expSync(){const e=document.getElementById('banExp');if(!e)return;e.hidden=!(S.page==='project'&&PJ.cur);if(e.hidden)expMenu(false)}
function expMenu(open){const m=document.getElementById('expMenu'),b=document.querySelector('#banExp .exp-btn');if(!m||!b)return;const o=open===undefined?m.hidden:open;m.hidden=!o;b.setAttribute('aria-expanded',String(o));
 if(o){const r=b.getBoundingClientRect();m.style.top=Math.round(r.bottom+8)+'px';m.style.right=Math.max(8,Math.round(innerWidth-r.right))+'px';const f=m.querySelector('button');if(f)f.focus()}}
async function expRun(f){if(!EXP_LIB[f])return;if(!PJ.cur||!PJ.A)throw new Error('Data project belum dimuat');const b=document.querySelector('#banExp .exp-btn');expMenu(false);if(!b||b.disabled)return;
 const old=b.innerHTML,lab=f==='pdf'?'PDF':'PowerPoint';b.disabled=true;b.innerHTML='<span class="exp-spin" aria-hidden="true"></span>Menyiapkan '+lab+'…';
 try{const lib=await expLib(f),X=expData(),bg=expBg(),one=id=>expSvg(id,bg).catch(()=>null);
  const im=await expShots(one);await expSums(X,(i,n)=>{b.innerHTML='<span class="exp-spin" aria-hidden="true"></span>Rangkuman isu '+i+'/'+n+'…'});b.innerHTML='<span class="exp-spin" aria-hidden="true"></span>Menyusun '+lab+'…';
  const D=f==='pdf'?expPdfDoc(lib):expPptDoc(lib,X);expDeck(D,X,im);
  const name=('Analisaas_'+(PJ.slug||'project')+'_'+X.subj+'_'+PJ.f+'_sd_'+PJ.t).replace(/[^A-Za-z0-9._-]+/g,'_').replace(/_+/g,'_').slice(0,120)+(f==='pdf'?'.pdf':'.pptx');
  await D.save(name);toast(lab+' siap diunduh: '+name)}
 finally{b.disabled=false;b.innerHTML=old}}
document.addEventListener('click',e=>{const m=document.getElementById('expMenu');if(m&&!m.hidden&&!e.target.closest('#banExp'))expMenu(false)});
document.addEventListener('keydown',e=>{if(e.key!=='Escape')return;const m=document.getElementById('expMenu');if(m&&!m.hidden){expMenu(false);const b=document.querySelector('#banExp .exp-btn');if(b)b.focus()}});
addEventListener('scroll',()=>expMenu(false),{passive:true});addEventListener('resize',()=>expMenu(false));
