import base64,json,io,sys
from PIL import Image,ImageDraw
VER=sys.argv[1]
fp='familjen-grotesk-latin-wght-normal.woff2'
def icon(n):
    s=n*4;im=Image.new('RGB',(s,s),'#1b4a8a');d=ImageDraw.Draw(im)
    # Haus aus weißem Rand auf blauem Emailschild
    m=s*.13;d.rounded_rectangle([m,m,s-m,s-m],radius=s*.1,outline='#fff',width=int(s*.025))
    c=s/2
    d.polygon([(c,s*.25),(s*.76,s*.46),(s*.24,s*.46)],fill='#fff')
    cols=['#f4897b','#f7c948','#8fd3b6','#8ec5ee','#c3a6e8','#f5a9cb'];w=s*.44/3;x0=s*.28
    for i,k in enumerate(cols):
        x=x0+(i%3)*w;y=s*.485+(i//3)*w;d.rounded_rectangle([x+s*.006,y+s*.006,x+w-s*.006,y+w*.92],radius=s*.015,fill=k)
    im=im.resize((n,n),Image.LANCZOS);b=io.BytesIO();im.save(b,'PNG');return base64.b64encode(b.getvalue()).decode()
pers=json.load(open('personen.json'))
php='['+','.join("['%s','%s',%s]"%(n,c,'true' if x else 'false') for n,c,x in pers)+']'
s=open('server.php').read().replace('@@PERSONEN@@',php).replace('@@ICON512@@',icon(512)).replace('@@ICON192@@',icon(192))
css=open('stil.css').read().replace('@@FONT@@',base64.b64encode(open(fp,'rb').read()).decode())
js=open('app.js').read().replace('/*@@MODULE@@*/',open('bon.js').read()+open('ausgaben.js').read()+open('tage.js').read())
assert '<?' not in css+js and '</script' not in js
html=f'''<!DOCTYPE html>
<html lang="de-AT"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="theme-color" content="#eaf0f4"><meta name="robots" content="noindex"><meta name="apple-mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-title" content="Familie">
<title>Familienzentrale</title><link rel="manifest" href="./?manifest=1"><link rel="icon" href="./?symbol=192"><link rel="apple-touch-icon" href="./?symbol=192"><style>{css}</style></head><body><noscript>Bitte JavaScript einschalten.</noscript><script>{js}</script></body></html>
'''
o=(s+html).replace('@@VERSION@@',VER)
assert '@@' not in o,o[o.index('@@')-40:o.index('@@')+40]
import os;os.makedirs('../aus',exist_ok=True);open('../aus/index.php','w').write(o);print(len(o))
