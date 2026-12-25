"""A stand-in for the Resend API, built from its public docs. POST /_fault makes chosen calls fail."""
import json,uuid,time,threading
from http.server import *
from urllib.parse import unquote,urlparse
S=dict(contacts={},segments={},topics={},broadcasts={},emails=[],log=[],fault={})
class H(BaseHTTPRequestHandler):
    def log_message(s,*a):pass
    def out(s,c,b,h={}):
        d=json.dumps(b).encode();s.send_response(c);[s.send_header(*x) for x in h.items()];s.send_header('Content-Length',str(len(d)));s.end_headers();s.wfile.write(d)
    def go(s):
        n=int(s.headers.get('Content-Length')or 0);raw=s.rfile.read(n);b=json.loads(raw) if raw else None
        p=[unquote(x) for x in urlparse(s.path).path.strip('/').split('/')];m=s.command
        if p[0]=='_state':return s.out(200,S)
        if p[0]=='_fault':S['fault']=b;return s.out(200,{})
        if p[0]=='_set':S['broadcasts'][b.pop('id')].update(b);return s.out(200,{})
        if p[0]=='_drop':S['contacts'].pop(b.get('email'),0);S['broadcasts'].pop(b.get('broadcast'),0);return s.out(200,{})
        if p[0]=='_refuse':S['refuse']=b;return s.out(200,{})
        S['log'].append([m,'/'.join(p),b])
        if s.headers.get('Authorization')!='Bearer re_test':return s.out(401,dict(name='invalid_api_key',message='API key is invalid'))
        f=S['fault'];k=m+' '+p[0]+('/'+p[2] if len(p)>2 else '')
        after=None
        if f.get(k):
            v=f[k]; 
            if v.get('n',1)<=1:f.pop(k)
            else:v['n']-=1
            if v.get('after'):after=v
            else:return s.out(v['code'],dict(name=v.get('name','x'),message='injected'),{'retry-after':'1'})
        r=s.route(m,p,b)
        if after:r=(after['code'],dict(message='injected after'))
        s.out(*r)
    def route(s,m,p,b):
        i=str(uuid.uuid4())
        if p[0] in('segments','topics') and m=='POST':S[p[0]][i]=b;return 200,dict(id=i)
        if p[0] in('segments','topics') and m=='GET':
            x=S[p[0]].get(p[1]);return (200,dict(x,id=p[1])) if x else (404,dict(message='Not found'))
        if p[0]=='domains':return 200,dict(object='list',has_more=False,data=[dict(name='example.com',status='verified'),dict(name='new.example',status='pending')])
        if p[0]=='emails':S['emails'].append(b);return 200,dict(id=i)
        if p[0]=='contacts':
            if m=='POST' and len(p)==1 and b['email'] in S.get('refuse',[]):return 422,dict(message='refused')
            if m=='POST' and len(p)==1:
                S['contacts'][b['email']]=dict(id=i,email=b['email'],first_name=b.get('first_name'),unsubscribed=b['unsubscribed'],segments=[x['id'] for x in b['segments']],topics={x['id']:x['subscription'] for x in b['topics']});return 200,dict(id=i)
            c=S['contacts'].get(p[1])
            if not c:return 404,dict(name='not_found',message='Contact not found')
            if len(p)==2:
                if m=='PATCH':c.update(b)
                return 200,c
            if p[2]=='topics':
                if m=='PATCH':
                    assert isinstance(b,list)
                    for x in b:c['topics'][x['id']]=x['subscription']
                return 200,dict(object='list',has_more=False,data=[dict(id=t,name=v['name'],subscription=c['topics'].get(t,v['default_subscription'])) for t,v in S['topics'].items()])
            if p[2]=='segments' and m=='GET':return 200,dict(object='list',has_more=False,data=[dict(id=x) for x in c['segments']])
            if p[2]=='segments':
                if p[3] not in c['segments']:c['segments'].append(p[3])
                return 200,dict(id=p[3])
        if p[0]=='broadcasts':
            if len(p)==1:S['broadcasts'][i]=dict(b,id=i,status='draft',sends=0,scheduled_at=None,sent_at=None);return 200,dict(id=i)
            x=S['broadcasts'].get(p[1])
            if not x:return 404,dict(message='Not found')
            if m=='DELETE':S['broadcasts'].pop(p[1]);return 200,dict(deleted=True)
            if len(p)==3:
                time.sleep(.4);x['sends']+=1
                if b.get('scheduled_at'):x.update(status='scheduled',scheduled_at=b['scheduled_at'])
                else:x.update(status='sent',sent_at=time.strftime('%Y-%m-%d %H:%M:%S+00',time.gmtime()))
            return 200,x
        return 404,dict(message='no route')
    do_GET=do_POST=do_PATCH=do_DELETE=go
ThreadingHTTPServer(('127.0.0.1',9100),H).serve_forever()
