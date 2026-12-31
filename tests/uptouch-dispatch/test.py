"""End-to-end checks. Start them with run.sh, which sets up WordPress and the stand-in Resend API (mock.py)."""
import sys
import requests,re,json,html,subprocess,datetime,concurrent.futures as cf
W='http://127.0.0.1:9000';M='http://127.0.0.1:9100';A=W+'/wp-admin/'
st=lambda:requests.get(M+'/_state').json()
def F(d):requests.post(M+'/_fault',json=d)
bad=0
def ok(n,c,x=''):
    global bad;bad+=not c;print('PASS' if c else 'FAIL',n,'' if c else x)
def php(c):
    r=subprocess.run(['php','-r',"$_SERVER['HTTP_HOST']='127.0.0.1:9000';require 'wp/wp-load.php';"+c],capture_output=True,text=True);return r.stdout+r.stderr
a=requests.Session();a.get(W+'/wp-login.php');a.post(W+'/wp-login.php',data=dict(log='admin',pwd='testpass123',testcookie=1))
SP=A+'edit.php?post_type=updp_newsletter&page=updp-settings'
def nonce(t):return re.search(r'name="_wpnonce" value="(\w+)"',t)[1]
def save(**k):
    r=a.get(SP);d=dict(action='updp_save_settings',_wpnonce=nonce(r.text),brand='FluideMinds',from_email='hi@example.com',reply_to='',logo='',accent='#0b5cff',address='1 Test Road\nAbuja');d.update(k);return a.post(A+'admin-post.php',data=d)
su=lambda e,**k:requests.post(W+'/index.php?rest_route=/uptouch-dispatch/v1/signup',json=dict(email=e,**k))
reset=lambda:php("global $wpdb;$wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '%updp_rl_%'\");")
ok('signup closed before setup',su('x@example.com').status_code==400)
r=save(api_key='re_bad',connect=1);ok('bad key explained','API key is invalid' in r.text)
r=save(api_key='re_test',connect=1);s=st();ok('connect',len(s['segments'])==1 and len(s['topics'])==1,r.text[:500])
ok('key never printed','re_test' not in a.get(SP).text)
seg=list(s['segments'])[0];top=list(s['topics'])[0];t=s['topics'][top];ok('topic opt_out private',t['default_subscription']=='opt_out' and t['visibility']=='private')
ids=dict(segment_id=seg,topic_id=top)
# signup
r=su('Ada@Example.com',first_name='Ada {{{x}}}',source=W+'/p');ok('signup',r.status_code==200,r.text)
ok('not in resend before confirm',not st()['contacts'])
def link():return html.unescape(re.search(r'href="([^"]*updp_confirm[^"]*)"',st()['emails'][-1]['html'])[1])
l=link();r=requests.get(l);ok('GET only asks','Yes, subscribe me' in r.text and not st()['contacts'],r.text[:300])
r=requests.post(l);c=st()['contacts'].get('ada@example.com');ok('confirmed',c and c['segments']==[seg] and c['topics']=={top:'opt_in'} and '{' not in c['first_name'],c)
ok('link single use',requests.post(l).status_code==410)
ok('bad email',su('nope').status_code==400);n=len(st()['emails']);ok('honeypot',su('bot@example.com',website='x').status_code==200 and len(st()['emails'])==n)
for i in range(4):r=su('ada@example.com')
ok('mail flood capped',len(st()['emails'])-n==2 and r.status_code==200,len(st()['emails'])-n)
# global unsubscribe then rejoin: other site's topic must be opted out
reset();ot=requests.post(M+'/topics',json=dict(name='Other',default_subscription='opt_out'),headers={'Authorization':'Bearer re_test'}).json()['id']
H={'Authorization':'Bearer re_test'};requests.patch(M+'/contacts/ada@example.com/topics',json=[dict(id=ot,subscription='opt_in')],headers=H);requests.patch(M+'/contacts/ada@example.com',json=dict(unsubscribed=True),headers=H)
su('ada@example.com');requests.post(link());c=st()['contacts']['ada@example.com'];ok('rejoin leaves other site off',c['unsubscribed'] is False and c['topics']=={top:'opt_in',ot:'opt_out'},c)
# existing contact on another site only
requests.post(M+'/contacts',json=dict(email='o+1@example.com',first_name='Old',unsubscribed=False,segments=[{'id':'S2'}],topics=[dict(id=ot,subscription='opt_in')]),headers=H)
su('o+1@example.com',first_name='New');requests.post(link());c=st()['contacts']['o+1@example.com'];ok('existing contact keeps other site',c['topics'][ot]=='opt_in' and c['topics'][top]=='opt_in' and set(c['segments'])=={'S2',seg},c)
# sync failure + retry; 429 retry
F({'GET contacts':dict(code=500)});su('late@example.com');l=link();r=requests.post(l);ok('confirm ok despite outage','You are subscribed' in r.text and 'late@example.com' not in st()['contacts'])
ok('admin shows unsynced','not in Resend yet' in a.get(A+'edit.php?post_type=updp_newsletter&page=updp-subscribers').text)
php("updp_run_hourly();");ok('hourly retry',"late@example.com" in st()['contacts'])
F({'GET contacts':dict(code=429,name='rate_limit_exceeded')});su('rate@example.com');requests.post(link());ok('429 retried','rate@example.com' in st()['contacts'])
# no-JS
r=requests.post(A+'admin-post.php',data=dict(action='updp_signup',email='nojs@example.com'),headers={'Referer':W+'/'},allow_redirects=False);ok('no-JS fallback','updp=ok' in r.headers.get('Location',''),r.headers)
# newsletters
body='<!-- wp:heading --><h2 class="wp-block-heading">Hi {{{contact.first_name|there}}}</h2><!-- /wp:heading --><!-- wp:paragraph --><p class="has-text-align-center">Text <a href="https://example.com/?a=1&amp;b=2">link</a></p><!-- /wp:paragraph --><script>alert(1)</script><!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link" href="https://example.com">Go</a></div><!-- /wp:button --></div><!-- /wp:buttons -->'
open('body.txt','w').write(body)
def new(t):return int(php("wp_set_current_user(1);echo wp_insert_post(wp_slash(['post_type'=>'updp_newsletter','post_status'=>'draft','post_title'=>'%s','post_content'=>file_get_contents('body.txt')]));"%t))
def form(i):
    r=a.get(A+'admin.php?page=updp-review&post=%d'%i);v=re.search(r'name="version" value="(\w+)"',r.text);return r.text,dict(action='updp_send',post=i,version=v and v[1],_wpnonce=nonce(r.text))
def do(i,d,**k):return a.post(A+'admin-post.php',data={**d,**k}).text
i=new('Tom & Jerry <3');_,d=form(i)
r=do(i,d,do='test',test_to='me@example.com');e=st()['emails'][-1];ok('test email','Hi there' in e['html'] and '{{{' not in e['html'] and e['subject'].startswith('[Test] Tom & Jerry'),e['subject'])
ok('needs tick','Tick the box' in do(i,d,do='send') and not st()['broadcasts'])
php("wp_update_post(['ID'=>%d,'post_content'=>'<p>changed</p>']);"%i);ok('stale preview blocked','changed since' in do(i,d,do='send',confirm=1) and not st()['broadcasts'])
php("wp_update_post(wp_slash(['ID'=>%d,'post_content'=>file_get_contents('body.txt')]));"%i);_,d=form(i)
with cf.ThreadPoolExecutor(6) as ex:rs=list(ex.map(lambda _:do(i,d,do='send',confirm=1),range(6)))
b=st()['broadcasts'];ok('6 parallel clicks = 1 send',len(b)==1 and list(b.values())[0]['sends']==1,[ (x['status'],x['sends']) for x in b.values()])
x=list(b.values())[0];h=x['html'];ok('broadcast',x['segment_id']==seg and x['topic_id']==top and x['from']=='FluideMinds <hi@example.com>' and x['subject'].startswith('Tom & Jerry'),x['subject'])
ok('email html','{{{RESEND_UNSUBSCRIBE_URL}}}' in h and '{{{contact.first_name|there}}}' in h and '<script' not in h and 'class=' not in h and 'text-align:center' in h and '1 Test Road' in h);0
do(i,d,do='send',confirm=1);ok('cannot resend',len(st()['broadcasts'])==1)
# server error AFTER send happened
i=new('Unclear');_,d=form(i);F({'POST broadcasts/send':dict(code=500,after=1)});r=do(i,d,do='send',confirm=1);z=[x for x in st()['broadcasts'].values() if x['subject']=='Unclear'];ok('unclear -> resolved as sent, one send',len(z)==1 and z[0]['sends']==1 and 'Sent ' in r and 'value="send"' not in r)
# error, not sent, and status check down
i=new('Down');_,d=form(i);F({'POST broadcasts/send':dict(code=500),'GET broadcasts':dict(code=500,n=2)});r=do(i,d,do='send',confirm=1);ok('state kept while unknown','Could not check' in r)
r=do(i,d,do='send',confirm=1);ok('blocked while unknown','Nothing was sent now' in r,re.findall('notice.*?</p>',r))
_,d=form(i);r=do(i,d,do='send',confirm=1);z=[x['sends'] for x in st()['broadcasts'].values() if x['subject']=='Down'];ok('then sends once',sum(z)==1,z)
i=new('Refused');_,d=form(i);F({'POST broadcasts/send':dict(code=422)});r=do(i,d,do='send',confirm=1);ok('refusal can retry','injected' in r and 'value="send"' in r)
# schedule
i=new('Later');_,d=form(i);ok('past refused','in the future' in do(i,d,do='schedule',when='2020-01-01T10:00'))
r=do(i,d,do='schedule',when='2030-01-02T10:00');z=[x for x in st()['broadcasts'].values() if x['subject']=='Later'];ok('schedule in Lagos time',z and z[0]['scheduled_at']=='2030-01-02T09:00:00.000Z' and 'Scheduled for' in r,z)
r=php("wp_trash_post(%d);"%i);ok('cannot trash scheduled',php("echo get_post_status(%d);"%i)=='updp_scheduled')
do(i,d,do='cancel');ok('cancel',not [x for x in st()['broadcasts'].values() if x['subject']=='Later'])
# access
php("wp_insert_user(['user_login'=>'au','user_pass'=>'pw12345678','user_email'=>'au@example.com','role'=>'author']);")
u=requests.Session();u.get(W+'/wp-login.php');u.post(W+'/wp-login.php',data=dict(log='au',pwd='pw12345678',testcookie=1))
ok('author cannot review/send',u.get(A+'admin.php?page=updp-review&post=%d'%i).status_code==403 and u.get(SP).status_code==403)
ok('newsletters not public',requests.get(W+'/index.php?rest_route=/wp/v2/updp_newsletter/%d'%i).status_code in(401,403,404) and requests.get(W+'/index.php?rest_route=/wp/v2/updp_newsletter').json()==[])
ok('csrf',a.post(A+'admin-post.php',data=dict(action='updp_send',post=i,do='send',confirm=1)).status_code==403)
pid=int(php("echo wp_insert_post(['post_type'=>'post','post_status'=>'publish','post_title'=>'My post','post_content'=>'Hello [x] world <b>bold</b>']);"));t=a.get(A+'edit.php').text;u=re.search(r'href="([^"]*updp_from_post&#038;post=%d[^"]*|[^"]*updp_from_post&amp;post=%d[^"]*)"'%(pid,pid),t);r=a.get(html.unescape(u[1]));ok('from post','action=edit' in r.url,r.url)
# hardening
opt=lambda n:php("echo json_encode(get_option('%s'));"%n)
reset();n=len(st()['emails']);su('twice@example.com');l1=link();su('twice@example.com');l2=link();ok('either email works',l1==l2 and 'You are subscribed' in requests.post(l1).text)
reset();n=len(st()['emails']);
with cf.ThreadPoolExecutor(5) as ex:rs=list(ex.map(lambda _:su('race@example.com').status_code,range(5)))
ok('same address at once',set(rs)=={200} and php("global $wpdb;echo $wpdb->get_var('SELECT COUNT(*) FROM '.updp_table().\" WHERE email='race@example.com'\");")=='1',rs)
reset();F({'POST emails':dict(code=429,name='daily_quota_exceeded')});n=len(st()['emails']);r=su('quota@example.com');ok('quota: visitor not turned away',r.status_code==200 and len(st()['emails'])==n,r.text)
ok('admin told of problem','had a problem' in a.get(A+'index.php').text)
php("updp_run_hourly();");ok('confirmation sent later',len(st()['emails'])==n+1 and st()['emails'][-1]['to']==['quota@example.com'] and opt('updp_problem')=='false')
ok('late link works','You are subscribed' in requests.post(link()).text)
F({'POST emails':dict(code=422)});ok('refused address is reported',su('refused@example.com').status_code==400);n=len(st()['emails']);php("updp_run_hourly();");ok('refused address not retried',len(st()['emails'])==n)
r=save(from_email='not an email',**ids);ok('typo keeps old address','old value was kept' in r.text and 'hi@example.com' in opt('updp_settings'))
ok('connection check ok','connection to Resend works' in save(**ids).text)
ok('unverified domain','not verified yet' in save(from_email='a@new.example',**ids).text);ok('unknown domain','not one of your domains' in save(from_email='a@nope.example',**ids).text)
ok('wrong segment','could not find' in save(segment_id='zzz',topic_id=top).text);save(**ids)
open('body2.txt','w').write('<!-- wp:paragraph --><p>Hi {{first_name}}</p><!-- /wp:paragraph --><!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link">Go</a></div><!-- /wp:button --></div><!-- /wp:buttons -->'+'<!-- wp:paragraph --><p>'+'long '*21000+'</p><!-- /wp:paragraph -->')
i=new('Warn');ok('clean one has no warnings','will not be filled in' not in form(i)[0]);php("wp_update_post(wp_slash(['ID'=>%d,'post_content'=>file_get_contents('body2.txt')]));"%i);t=form(i)[0];ok('content warnings','{{first_name}} will not be filled in' in t and 'over 100 KB' in t and 'does not go anywhere' in t)
# scheduled one goes out, then the hourly job notices
i=new('Due');_,d=form(i);do(i,d,do='schedule',when='2030-01-02T10:00');bid=php("echo get_post_meta(%d,'_updp_broadcast',true);"%i)
php("wp_delete_post(%d,true);"%i);ok('cannot delete scheduled',php("echo get_post_status(%d);"%i)=='updp_scheduled')
requests.post(M+'/_set',json=dict(id=bid,status='sent',sent_at='2026-01-01 10:00:00+00'));php("update_post_meta(%d,'_updp_when',time()-60);updp_run_hourly();"%i);ok('hourly marks it sent',php("echo get_post_meta(%d,'_updp_state',true);"%i)=='sent')
# a copy of the site
i=new('OnCopy');j=new('SchedCopy');_,d=form(j);do(j,d,do='schedule',when='2030-01-02T10:00');_,d=form(i);php("update_option('updp_live_site','live.example');");n=len(st()['log']);c=len(st()['broadcasts'])
r=do(i,d,do='send',confirm=1);ok('copy cannot send',len(st()['broadcasts'])==c and 'live site' in r)
r=do(j,form(j)[1],do='cancel');ok('copy cannot cancel',len(st()['broadcasts'])==c)
reset();ok('copy takes no signups',su('copy@example.com').status_code==400);php("updp_run_hourly();");ok('copy never calls Resend',len(st()['log'])==n,st()['log'][n:])
ok('copy says why','looks like a copy' in a.get(A+'index.php').text);save(**ids);ok('plain save keeps it paused','live.example' in opt('updp_live_site'))
save(is_live=1,**ids);r=do(i,form(i)[1],do='send',confirm=1);ok('confirmed as live, sends','on its way' in r)
php("update_option('home','https://www.127.0.0.1:9000');");ok('https and www are not a move',php("var_export(updp_is_copy());")=='false');php("update_option('home','http://127.0.0.1:9000');")
# Cloudflare
C="$_SERVER['REMOTE_ADDR']='%s';$_SERVER['HTTP_CF_CONNECTING_IP']='%s';echo updp_client_ip();"
ok('Cloudflare visitor',php(C%('172.70.1.2','203.0.113.9'))=='203.0.113.9' and php(C%('2606:4700::1','203.0.113.9'))=='203.0.113.9')
ok('forged header ignored',php(C%('198.51.100.7','203.0.113.9'))=='198.51.100.7' and php(C%('172.72.0.1','203.0.113.9'))=='172.72.0.1')
# update or migration without activation
php("global $wpdb;$wpdb->query('DROP TABLE '.updp_table());delete_option('updp_version');delete_option('updp_live_site');wp_clear_scheduled_hook('updp_hourly');");a.get(A+'index.php')
ok('repairs itself',php("global $wpdb;echo $wpdb->get_var('SELECT COUNT(*) FROM '.updp_table()).'|'.(int)(bool)wp_next_scheduled('updp_hourly').'|'.updp_live_site_check();".replace("updp_live_site_check()","get_option('updp_live_site')"))=='0|1|127.0.0.1:9000')
# signup limits, request checks and pending details
import time
S=W+'/index.php?rest_route=/uptouch-dispatch/v1/signup'
N=lambda:len(st()['emails'])
clear=lambda:(reset(),php("delete_option('updp_limit_hit');delete_option('test_site_limit');"))
def sql(q):return php("global $wpdb;echo json_encode($wpdb->get_results(str_replace('{t}',updp_table(),base64_decode('%s')),ARRAY_A));echo $wpdb->last_error;"%__import__('base64').b64encode(q.encode()).decode())
def row(e):
    r=json.loads(sql("SELECT * FROM {t} WHERE email='%s'"%e));return r[0] if r else None
main=lambda r:{k:r[k] for k in('first_name','source','requested_at','confirmed_at','status','synced')}
def ipsu(e,ip,**h):return requests.post(S,json=dict(email=e),headers={'X-Test-IP':ip,**h})
clear();n=N()
with cf.ThreadPoolExecutor(8) as ex:rs=list(ex.map(lambda k:ipsu('v6-%d@example.com'%k,'2001:db8:1:2:%x::%x'%(k,k)).status_code,range(80)))
ok('80 from one /64 = 60 emails, in parallel',N()-n==60 and rs.count(200)==60,(N()-n,rs))
ok('another /64 is another visitor',ipsu('v6-b@example.com','2001:db8:1:3::1').status_code==200)
ok('visitor keys',php("echo updp_visitor_key('::ffff:203.0.113.9').'|'.updp_visitor_key('203.0.113.9').'|'.updp_visitor_key('2001:DB8:1:2::5').'|'.updp_visitor_key('');")=='203.0.113.9|203.0.113.9|20010db800010002/64|')
clear();php("update_option('test_site_limit',7);");n=N()
for k in range(4):ipsu('s%d@example.com'%k,'198.51.100.1')
for k in range(5):ipsu('s0@example.com','198.51.100.1')
x=[ipsu('s%d@example.com'%k,'198.51.100.2').status_code for k in(4,5)];ok('refusals by the limit per address do not use the site limit',N()-n==7 and x==[200,400],(N()-n,x))
clear();php("update_option('test_site_limit',5);");n=N()
with cf.ThreadPoolExecutor(8) as ex:rs=list(ex.map(lambda k:ipsu('t%d@example.com'%k,'198.51.100.%d'%k),range(12)))
ok('site limit stops emails',N()-n==5 and [x.status_code for x in rs].count(400)==7,(N()-n))
a1=[ipsu(e,'198.51.100.99').text for e in('brandnew@example.com','t0@example.com','ada@example.com')];ok('same answer when full','try again later' in a1[0] and len(set(a1))==1,a1)
t=a.get(A+'index.php').text;ok('admin told about the limit','reached its limit of 5' in t and 'retries every hour' not in t)
php("delete_option('test_site_limit');");su('after@example.com');ok('notice stays after a later success','reached its limit of 5' in a.get(A+'index.php').text)
clear();t0=time.time();php("updp_within_limit('w',2,12);");time.sleep(4);php("updp_within_limit('w',2,12);");x=php("var_export(updp_within_limit('w',2,12));");time.sleep(max(0,t0+13.5-time.time()));y=php("var_export(updp_within_limit('w',2,12));");ok('window ends even when busy',(x,y)==('false','true'),(x,y))
# who may post
clear();P=A+'admin-post.php'
def both(tag,h):
    n=N();u='%s-%d@example.com'
    r=requests.post(S,json=dict(email=u%(tag,1)),headers=h);q=requests.post(P,data=dict(action='updp_signup',email=u%(tag,2)),headers=h,allow_redirects=False);return r,q,N()-n
for tag,h in dict(cross={'Sec-Fetch-Site':'cross-site'},origin={'Origin':'https://evil.example'},sub={'Sec-Fetch-Site':'same-site','Origin':'http://evil.127.0.0.1.example'},null={'Origin':'null'},nullcross={'Origin':'null','Sec-Fetch-Site':'cross-site'}).items():
    r,q,k=both(tag,h);ok('refused: '+tag,r.status_code==403 and r.json().get('subscribed') is False and q.status_code==403 and k==0,(r.status_code,q.status_code,k))
for tag,h in dict(own={'Sec-Fetch-Site':'same-origin','Origin':W},bare={},nullown={'Origin':'null','Sec-Fetch-Site':'same-origin'}).items():
    r,q,k=both(tag,h);ok('accepted: '+tag,r.status_code==200 and 'updp=ok' in q.headers.get('Location','') and k==2,(r.status_code,q.status_code,k))
n=N();r=requests.get(S+'&_method=POST&email=get@example.com');ok('a link cannot sign anyone up',r.status_code==403 and N()==n,r.text)
su('btn@example.com');r=requests.post(link(),headers={'Origin':'null','Sec-Fetch-Site':'same-origin'});ok('confirm button with Origin null','You are subscribed' in r.text)
# names
def names(e,*l):
    clear()
    for x in l:su(e,first_name=x)
    p=requests.get(link()).text;requests.post(link());return st()['contacts'][e].get('first_name'),p
for k,l in enumerate([('Ann','Rude'),('Rude','Ann'),('','Rude'),('Ann',''),('Ann','ann'),('Ann','Rude','Rude')]):
    e='names%d@example.com'%k;g,p=names(e,*l);ok('no name after %s'%(l,),not g and 'first name' not in p and not row(e)['first_name'],(g,row(e)))
g,p=names('one@example.com','Ann O\'Neil & "Co"');ok('one name kept, shown escaped',g=='Ann O\'Neil & "Co"' and 'first name: Ann O&#039;Neil &amp; &quot;Co&quot;' in p,(g,p[-300:]))
g,p=names('same@example.com','Zoë','Zoë');ok('same name twice kept',g=='Zoë',g)
# confirmed details
clear();su('keep@example.com',first_name='Kay',source=W+'/join/?utm_source=x&email=y#top');w=row('keep@example.com');ok('pending kept apart',w['first_name']=='' and w['pending_name']=='Kay' and w['pending_source']==W+'/join/',w)
requests.post(link());b=row('keep@example.com');ok('confirmed copies it over',b['first_name']=='Kay' and b['source']==W+'/join/' and b['pending_at'] is None and b['pending_name']=='' and b['token_hash']=='',b)
time.sleep(1.1);su('keep@example.com',first_name='Mallory',source=W+'/other/');ok('signing up again changes nothing yet',main(row('keep@example.com'))==main(b),row('keep@example.com'))
t=a.get(A+'edit.php?post_type=updp_newsletter&page=updp-subscribers').text;ok('admin list shows confirmed details','Mallory' not in t and 'Kay' in t)
sql("UPDATE {t} SET pending_at='2020-01-01 00:00:00' WHERE email='keep@example.com'");l=link();ok('expiry uses the pending date',requests.get(l).status_code==410)
php("updp_run_hourly();");w=row('keep@example.com');ok('clean-up keeps the subscriber, drops the request',w and main(w)==main(b) and w['pending_at'] is None and w['token_hash']=='',w)
su('keep@example.com',source=W+'/new/');requests.post(link());w=row('keep@example.com');ok('confirmed again',w['source']==W+'/new/' and w['first_name']=='Kay' and w['confirmed_at']>b['confirmed_at'],w)
su('old@example.com');sql("UPDATE {t} SET pending_at='2020-01-01 00:00:00' WHERE email='old@example.com'");php("updp_run_hourly();");ok('clean-up deletes the unconfirmed',row('old@example.com') is None)
for k,(x,y) in enumerate([('https://evil.example/p',''),('javascript:alert(1)',''),('http://127.0.0.1.evil.example/',''),(W+'@evil.example/',''),('',''),(W+'/a?b=c#d',W+'/a')]):
    clear();su('src%d@example.com'%k,source=x);ok('source %r'%x,row('src%d@example.com'%k)['pending_source']==y,row('src%d@example.com'%k)['pending_source'])
# a list problem at Resend must not turn an open request into an email every hour
clear();sql("UPDATE {t} SET synced=0 WHERE email='keep@example.com'");su('keep@example.com');n=N()
for k in range(3):F({'GET contacts':dict(code=500,n=9)});php("updp_run_hourly();")
F({});ok('no repeated emails while syncing fails',N()==n,N()-n);php("updp_run_hourly();")
# update from 0.1.1, with no administrator around
from hashlib import sha256
T='f'*64
def old():
    clear();sql('DROP TABLE {t}')
    sql("CREATE TABLE {t} (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, email varchar(191) NOT NULL, first_name varchar(100) NOT NULL DEFAULT '', status varchar(20) NOT NULL DEFAULT 'pending', token_hash varchar(64) NOT NULL DEFAULT '', source varchar(500) NOT NULL DEFAULT '', requested_at datetime NOT NULL, confirmed_at datetime NULL, synced tinyint(1) NOT NULL DEFAULT 0, sync_error varchar(255) NOT NULL DEFAULT '', PRIMARY KEY  (id), UNIQUE KEY email (email), KEY token_hash (token_hash))")
    sql("INSERT INTO {t} (email,first_name,status,token_hash,source,requested_at,confirmed_at,synced) VALUES ('was@example.com','Was','confirmed','','%s/p?x=1','2026-01-01 10:00:00','2026-01-01 11:00:00',1)"%W)
    sql("INSERT INTO {t} (email,first_name,status,token_hash,source,requested_at) VALUES ('wait@example.com','Wait','pending','%s','%s/q',UTC_TIMESTAMP())"%(sha256(T.encode()).hexdigest(),W))
    php("update_option('updp_version','0.1.1');")
WAS=dict(first_name='Was',source=W+'/p?x=1',requested_at='2026-01-01 10:00:00',confirmed_at='2026-01-01 11:00:00',status='confirmed')
def same(w):return w and all(w[k]==v for k,v in WAS.items()) and str(w['synced'])=='1' and w['pending_at'] is None
UL=W+'/?updp_confirm='+T
old();ok('old table has no new columns','pending_at' not in row('was@example.com'));r=su('first@example.com',first_name='Fay');ok('update: signup first',r.status_code==200 and row('first@example.com')['pending_name']=='Fay' and same(row('was@example.com')) and row('wait@example.com')['pending_name']=='Wait',(r.text,row('was@example.com')))
requests.post(UL);w=row('wait@example.com');ok('update: old link works',w['status']=='confirmed' and w['first_name']=='Wait' and w['source']==W+'/q' and st()['contacts']['wait@example.com']['first_name']=='Wait',w)
old();r=requests.get(UL);r2=requests.post(UL);ok('update: confirmation first','first name: Wait' in r.text and 'You are subscribed' in r2.text and same(row('was@example.com')))
old();php("updp_run_hourly();");ok('update: hourly job first',same(row('was@example.com')) and row('wait@example.com')['pending_name']=='Wait' and opt('updp_version')!='"0.1.1"')
old();
with cf.ThreadPoolExecutor(6) as ex:rs=list(ex.map(lambda k:su('up%d@example.com'%k).status_code,range(6)))
ok('update: several at once',rs==[200]*6 and same(row('was@example.com')) and 'You are subscribed' in requests.post(UL).text,rs)
requests.get(W+'/');ok('page views leave the table alone',(old(),requests.get(W+'/?pagename=x'))[1] is not None and 'pending_at' not in row('was@example.com'));su('z@example.com')
# import
clear();IP=A+'edit.php?post_type=updp_newsletter&page=updp-import'
def nn():return re.search(r'data-nonce="(\w+)"',a.get(IP).text)[1]
def imp(do,**k):return a.post(P,data=dict(action='updp_import',do=do,_wpnonce=nn(),**k)).text
def up(content,**k):
    if isinstance(content,str):content=content.encode()
    if info()['state']:imp('forget')
    return html.unescape(a.post(P,data=dict(action='updp_import',do='upload',_wpnonce=nn(),**k),files=dict(csv=('list.csv',content))).text)
info=lambda:json.loads(php("echo json_encode(updp_import_info());"))
q=lambda:json.loads(php("global $wpdb;echo json_encode($wpdb->get_results('SELECT email,first_name,state,note FROM '.updp_import_table().' ORDER BY id',ARRAY_A));"))
who=lambda:{x['email']:x['first_name'] for x in q()}
how=lambda:{x['email']:x['state'] for x in q()}
run=lambda s=20:php("updp_import_step(%s);"%s)
con=lambda e:st()['contacts'].get(e)
API={'Authorization':'Bearer re_test'}
def contact(e,uns=False,segs=(),**tp):requests.post(M+'/contacts',headers=API,json=dict(email=e,unsubscribed=uns,segments=[{'id':x} for x in segs],topics=[dict(id=x,subscription=y) for x,y in tp.items()]))
save(**ids);n=N()
t=up('Email Address,First Name,Last Name\nImp1@Example.com,Ada,X\nimp2@example.com,"Bo, Jr {{{x}}}",Y\nimp1@example.com,Again,Z\nnot-an-email,N,N\n,E,E\n')
ok('import: summary','2 people ready to import' in t and 'used once: 1' in t and 'valid address: 2 (not-an-email, (empty))' in t,re.findall('<li>.*?</li>',t));ok('import: columns found',who()=={'imp1@example.com':'Ada','imp2@example.com':'Bo, Jr x'},who())
ok('import: nothing added before start',(run(),con('imp1@example.com'))[1] is None)
imp('start');ok('import: consent is required',info()['state']=='ready')
imp('start',agreed=1);ok('import: started and booked in the background',info()['state']=='running' and php("echo (int)(bool)wp_next_scheduled('updp_import_run');")=='1');run()
c=con('imp1@example.com');ok('import: added to segment and topic',info()['state']=='done' and c['segments']==[seg] and c['topics']=={top:'opt_in'} and c['first_name']=='Ada',(info(),c))
ok('import: sends no email',N()==n);w=row('imp1@example.com');ok('import: recorded',w['status']=='imported' and w['confirmed_at'] is None and '2 imported' in a.get(A+'edit.php?post_type=updp_newsletter&page=updp-subscribers').text,w)
# who must not be touched
contact('gone@example.com',True);contact('left@example.com',False,[seg],**{top:'opt_out'});contact('other@example.com',False,['S9'],**{ot:'opt_in'});contact('onlist@example.com',False,[seg],**{top:'opt_in'})
su('waiting@example.com',first_name='Wai');l=link();su('member@example.com',first_name='Mem');requests.post(link());mb=main(row('member@example.com'))
requests.patch(M+'/contacts/member@example.com/topics',json=[dict(id=top,subscription='opt_out')],headers=API)
up('email,name\n'+'\n'.join('%s@example.com,New Name'%x for x in('gone','left','other','onlist','member','waiting')));imp('start',agreed=1);run()
ok('import: outcomes',how()=={'gone@example.com':'unsubscribed','left@example.com':'unsubscribed','other@example.com':'added','onlist@example.com':'already','member@example.com':'unsubscribed','waiting@example.com':'added'},how())
ok('import: unsubscribed stay unsubscribed',con('gone@example.com')['unsubscribed'] and not con('gone@example.com')['segments'] and con('left@example.com')['topics'][top]=='opt_out' and con('member@example.com')['topics'][top]=='opt_out' and row('gone@example.com') is None)
c=con('other@example.com');ok('import: other site kept',c['topics']=={ot:'opt_in',top:'opt_in'} and set(c['segments'])=={'S9',seg},c);ok('import: member record unchanged',main(row('member@example.com'))==mb)
ok('import: full name gives first word',who()['other@example.com']=='New')
ok('import: open signup still confirms','You are subscribed' in requests.post(l).text and row('waiting@example.com')['status']=='confirmed' and row('waiting@example.com')['first_name']=='Wai',row('waiting@example.com'))
su('imp1@example.com');requests.post(link());ok('import: later signup keeps the name',row('imp1@example.com')['first_name']=='Ada' and row('imp1@example.com')['status']=='confirmed')
sql("UPDATE {t} SET pending_at='2020-01-01 00:00:00' WHERE email='imp2@example.com'");php("updp_run_hourly();");w=row('imp2@example.com');ok('import: clean-up keeps imported people',w and w['pending_at'] is None,w)
# files
F1={'semicolon':'E-Mail;Vorname\nf1@example.com;Jo\n','tab':'name\temail\nJo\tf1@example.com\n','bom':b'\xef\xbb\xbfemail,first name\r\nf1@example.com,Jo\r\n','utf16':'\ufeffemail\tfirst name\r\nf1@example.com\tJo\r\n'.encode('utf-16-le'),'mac':'email,fname\rf1@example.com,Jo\r','sep':'sep=;\nemail;first_name\nf1@example.com;Jo\n','blank lines':'\n\nemail,first name\n\n,\nf1@example.com,Jo\n','angle':'name,email\nJo,"Jo B <f1@example.com>"\n'}
for k,v in F1.items():
    t=up(v);z=who();ok('file: '+k,list(z)==['f1@example.com'] and (z['f1@example.com']=='Jo' or k=='semicolon'),(z,re.findall(r'notice-error"><p>(.*?)<',t)))
up('email,first name\nz@example.com,Zoë\n'.encode('cp1252'));ok('file: Windows encoding',who()=={'z@example.com':'Zoë'},who())
up('h1@example.com\nh2@example.com\n');ok('file: no header',list(who())==['h1@example.com','h2@example.com'],who())
up('state,email,x\nLagos,s1@example.com,1\n',);ok('file: postal state is not a status',list(who())==['s1@example.com'])
for t,x in((b'PK\x03\x04abc','not a CSV file'),(b'','file is empty'),(b'a\0b','does not look like'),('name\nAda\n','No email addresses were found')):ok('file refused: '+x,x in up(t) and info()['state']=='')
for k,(h,off,on) in {'status':('Status',['Unsubscribed','cleaned','Bounced'],['subscribed','Active','']),'flag':('unsubscribed',['true','1','yes','2024-01-02'],['false','0','']),'subscribed':('Subscribed',['no','false','0'],['yes','true'])}.items():
    v=off+on;t=up('email,%s\n'%h+''.join('o%d@example.com,%s\n'%(j,x) for j,x in enumerate(v)));ok('file: unsubscribed left out (%s)'%k,len(who())==len(on) and 'or similar: %d'%len(off) in t,who())
up('email,status\nd@example.com,subscribed\nd@example.com,unsubscribed\nk@example.com,subscribed\n');ok('file: one unsubscribed row is enough',list(who())==['k@example.com'])
up('a,b,c\nx1@example.com,Al,y1@example.com\n',email=2,name=1,status=-1);ok('file: chosen columns win',who()=={'y1@example.com':'Al'},who())
r=a.post(A+'admin-ajax.php',data=dict(action='updp_import_preview',_ajax_nonce=nn(),partial=1),files=dict(part=('p','Name,Email\nAda B,p@example.com\nCut,cu')));d=r.json()['data'];ok('preview',(d['email'],d['name'],d['status'],d['first_word'],len(d['rows']))==(1,0,-1,True,1),r.text)
# trouble at Resend
def go(k,pre):up('email\n'+'\n'.join('%s%d@example.com'%(pre,j) for j in range(k)));imp('start',agreed=1)
go(3,'t');F({'POST contacts':dict(code=500)});run();ok('import: outage leaves people waiting',info()['state']=='running' and info()['error'] and list(how().values()).count('waiting')==3,(info(),how()));run();ok('import: then carries on',set(how().values())=={'added'} and info()['error']=='')
go(3,'k');F({'GET contacts':dict(code=401)});run();ok('import: key problem pauses',info()['state']=='paused' and 'import stopped' in a.get(A+'index.php').text);imp('start');run();ok('import: continues after pause',info()['state']=='done')
go(3,'r');F({'POST contacts':dict(code=422)});run();z=how();ok('import: one refusal is reported',info()['state']=='done' and list(z.values())==['failed','added','added'],z);t=a.get(P,params=dict(action='updp_import_report',_wpnonce=nn())).text;ok('import: report','r0@example.com,,failed,injected' in t,t);imp('retry');run();ok('import: retry failed ones',set(how().values())=={'added'})
go(40,'p')
with cf.ThreadPoolExecutor(4) as ex:list(ex.map(lambda _:run(1.5),range(4)))
run();ok('import: overlapping runs add each person once',[x for x in(sum(1 for m,p,b in st()['log'] if m=='POST' and p=='contacts' and b['email']=='p%d@example.com'%j) for j in range(40)) if x!=1]==[])
go(2,'z');imp('pause');run();ok('import: pause holds',set(how().values())=={'waiting'});
imp('start');r=a.post(P,data=dict(action='updp_import',do='upload',_wpnonce=nn()),files=dict(csv=('n.csv','email\nnew@example.com')));ok('import: no new file while running','not finished' in r.text and 'new@example.com' not in who());php("do_action('updp_import_run');");ok('import: background run finishes it',info()['state']=='done')
up('email,first name\nf@example.com,=1+1\n');t=a.get(P,params=dict(action='updp_import_report',_wpnonce=nn())).text;ok('report cannot run formulas',"'=1+1" in t,t)
php("update_option('updp_live_site','live.example');");imp('start',agreed=1);n=len(st()['log']);php("updp_import_set(['state'=>'running']);");run(3);ok('import: paused on a copy',len(st()['log'])==n and set(how().values())=={'waiting'});php("updp_set_live_site();updp_import_set(['state'=>'done','finished_at'=>1,'agreed_at'=>1,'loaded_at'=>1]);updp_run_hourly();");ok('import: old list is deleted',q()==[] and info()['state']=='')
ub=requests.Session();ub.get(W+'/wp-login.php');ub.post(W+'/wp-login.php',data=dict(log='au',pwd='pw12345678',testcookie=1))
ok('import: administrators only',ub.get(IP).status_code==403 and ub.post(P,data=dict(action='updp_import',do='upload')).status_code==403 and ub.post(A+'admin-ajax.php',data=dict(action='updp_import_step')).status_code==403 and a.post(P,data=dict(action='updp_import',do='forget')).status_code==403)
t0=time.time();t=up('email,first name\n'+''.join('big%d@example.com,N%d\n'%(j,j) for j in range(50000)));ok('file: 50,000 rows','50,000 people ready' in t,t[-300:]);print('     50,000 rows took %.1fs'%(time.time()-t0));t=up('email\n'+''.join('big%d@example.com\n'%j for j in range(50001)));ok('file: too many rows','more than 50,000 rows' in t)
# import: review
save(**ids);clear()
def drop(e):requests.post(M+'/_drop',json=dict(email=e))
up('email\nback@example.com\n');imp('start',agreed=1);run();drop('back@example.com');up('email,name\nback@example.com,Bea\n');imp('start',agreed=1);run();ok('import: someone deleted at Resend is really added again',how()=={'back@example.com':'added'} and con('back@example.com'),how())
go(8,'bad');F({'POST contacts':dict(code=422,n=5)});run();ok('import: five refusals pause it',info()['state']=='paused' and sorted(how().values())==['failed']*5+['waiting']*3,(info(),how()))
F({});requests.post(M+'/_refuse',json=['bad%d@example.com'%j for j in range(5)]);imp('start');run();ok('import: bad addresses at the top do not block the rest',info()['state']=='done' and list(how().values()).count('added')==3,(info(),how()));requests.post(M+'/_refuse',json=[])
imp('retry');run();ok('import: refused ones can be tried again',set(how().values())=={'added'},how())
go(7,'slow');F({'POST contacts':dict(code=422,n=9)});[run(0.001) for _ in range(6)];ok('import: refusals count across slow runs',info()['state']=='paused' and list(how().values()).count('failed')==5,(info(),how()));F({})
go(1,'one');n=len(st()['log']);run();z=[x[:2] for x in st()['log'][n:]];ok('import: two calls for a new person',[x[0] for x in z]==['GET','POST'],z)
def left(h,v):up('email,%s\n'%h+''.join('v%d@example.com,%s\n'%(j,x) for j,x in enumerate(v)));return sorted(who())
ok('file: never subscribed',left('Email subscriber status',['Never subscribed','NEVER_SUBSCRIBED','cancelled','Subscribed'])==['v3@example.com'],who())
ok('file: accepts marketing',left('Accepts Email Marketing',['no','yes'])==['v1@example.com'],who())
ok('file: unsubscribe link is not a status',len(left('Unsubscribe URL',['https://x.example/u/1','https://x.example/u/2']))==2,who())
up('email,first name\na@example.com,Zoë\nb@example.com,'.encode()+b'Ren\xe9\n');ok('file: one odd byte does not spoil other names',who()=={'a@example.com':'Zoë','b@example.com':'René'},who())
up('Owner email,Email\n'+''.join('boss@example.com,%s\n'%x for x in('','c1@example.com','c2@example.com')));ok('file: column called Email wins',sorted(who())==['c1@example.com','c2@example.com'],who())
up('name,email\n'+'X,\n'*30+'Y,late@example.com\n');ok('file: addresses that start late',sorted(who())==['late@example.com'],who())
up('email,name\nn@example.com,n@example.com\n');ok('file: an address is not a name',who()=={'n@example.com':''},who())
imp('forget');r=a.post(P+'?action=updp_import',data=dict(action='updp_import',do='upload',_wpnonce=nn()),files=dict(csv=('big.csv',b'email\n'+b'x'*9500000)));ok('file: larger than the server accepts',r.status_code==200 and 'too large' in r.text and 'action=updp_import"' in a.get(IP).text,(r.status_code,r.text[:200]))
go(2,'w');i=new('During');ok('review warns while importing','import is not finished' in form(i)[0]);imp('pause');imp('forget');ok('and not after','import is not finished' not in form(i)[0])
i=new('Moved');_,d=form(i);do(i,d,do='schedule',when='2030-01-02T10:00');requests.post(M+'/_drop',json=dict(broadcast=php("echo get_post_meta(%d,'_updp_broadcast',true);"%i)));php("update_post_meta(%d,'_updp_when',time()-7200);updp_run_hourly();"%i)
r=form(i)[0];ok('unknown at Resend after its time: cannot be sent again','value="send"' not in r and php("echo get_post_meta(%d,'_updp_state',true);"%i)=='scheduled',re.findall('Status:</strong> (.*?)</p>',r))
i=new('Undone');_,d=form(i);do(i,d,do='schedule',when='2030-01-02T10:00');requests.post(M+'/_drop',json=dict(broadcast=php("echo get_post_meta(%d,'_updp_broadcast',true);"%i)));ok('deleted at Resend before its time: a draft again','value="send"' in form(i)[0])
up('"email","first_name","status"\n'+''.join('"fc%d@example.com","%s","%s"\n'%(j,'NULL' if j==0 else 'Ife',x) for j,x in enumerate(['subscribed','subscribed','pending','unsubscribed','bounced','complained','spammed','transactional'])));ok('file: FluentCRM statuses and NULL names',who()=={'fc0@example.com':'','fc1@example.com':'Ife'},who())
# pasted addresses
def paste(t):
    if info()['state']:imp('forget')
    return html.unescape(imp('paste',people=t))
for k,(t,want) in {
 'commas':('p1@example.com, P2@Example.com,p3@example.com,',{'p1@example.com':'','p2@example.com':'','p3@example.com':''}),
 'mixed separators':('p1@example.com;p2@example.com p3@example.com\r\n\r\np4@example.com\tp5@example.com',{'p%d@example.com'%j:'' for j in range(1,6)}),
 'names in brackets':('Ada Obi <a@example.com>, "Tunde Ade" <t@example.com>; <n@example.com>',{'a@example.com':'Ada','t@example.com':'Tunde','n@example.com':''}),
 'name beside address':("a@example.com, Zoë\nChidi Obi, c@example.com\nO'Neil o@example.com",{'a@example.com':'Zoë','c@example.com':'Chidi','o@example.com':"O'Neil"}),
 'Outlook style':('Obi, Ada <a@example.com>',{'a@example.com':'Ada'}),
 'heading':('Email, First name\na@example.com, Ada',{'a@example.com':'Ada'}),
 'repeat gives the name':('a@example.com, a@example.com\nAda <a@example.com>',{'a@example.com':'Ada'}),
}.items():paste(t);ok('paste: '+k,who()==want,who())
t=paste('a@example.com, tunde.example.com, b@@example, Ada <broken>, c@example.com, <script>alert(1)</script>');ok('paste: mistakes are listed',sorted(who())==['a@example.com','c@example.com'] and 'not a valid address: 4 (' in t and all(x in t for x in('b@@example','Ada broken','tunde.example.com','script alert(1)')) and '<script>alert(1)' not in t,re.findall('<li>.*?</li>',t))
t=paste('hello there');ok('paste: nothing valid','No valid email addresses' in t and info()['state']=='')
t=paste('a@example.com, typo-example.com');ok('paste: a typo is not a name',who()=={'a@example.com':''} and 'typo-example.com' in t,who())
contact('pgone@example.com',True);n=N();paste('New Ada <pnew@example.com>, pgone@example.com');run();ok('paste: nothing before consent',con('pnew@example.com') is None);imp('start');ok('paste: consent required',info()['state']=='ready');imp('start',agreed=1);run()
ok('paste: added, unsubscribed left alone, no email',how()=={'pnew@example.com':'added','pgone@example.com':'unsubscribed'} and con('pnew@example.com')['first_name']=='New' and N()==n,how())
paste('x1@example.com');imp('start',agreed=1);r=imp('paste',people='x2@example.com');ok('paste: not while an import runs','not finished' in r and list(who())==['x1@example.com']);run()
ok('paste: administrators only',ub.post(P,data=dict(action='updp_import',do='paste',people='h@example.com')).status_code==403 and a.post(P,data=dict(action='updp_import',do='paste',people='h@example.com')).status_code==403)
t0=time.time();paste(', '.join('m%d@example.com'%j for j in range(20000)));ok('paste: 20,000 addresses',len(who())==20000);print('     20,000 pasted took %.1fs'%(time.time()-t0));imp('forget')
# pasted addresses: review
t=paste('ada@example.com, Ada, subscribed\nbo@example.com, Bo, unsubscribed\ncy@example.com, bounced\nBo <bo@example.com>');ok('paste: status next to an address counts',who()=={'ada@example.com':'Ada'} and 'unsubscribed or similar: 2' in t,(who(),re.findall('Left out[^<]*',t)))
paste('dee@example.com, subscribed\neve@example.com, active, Eve');ok('paste: a status is not a name',who()=={'dee@example.com':'','eve@example.com':'Eve'},who())
paste('ada@example.com, NULL\n"bo@example.com","Bo"');ok('paste: NULL is not a name',who()=={'ada@example.com':'','bo@example.com':'Bo'},who())
paste('Ada <ada@example.com> Tunde Ade <tunde@example.com> <cy@example.com>');ok('paste: nobody lost without commas',who()=={'ada@example.com':'Ada','tunde@example.com':'Tunde','cy@example.com':''},who())
t=paste('\n\nEmail, First name\nada@example.com, Ada');ok('paste: heading after empty lines',who()=={'ada@example.com':'Ada'} and 'Left out' not in t,re.findall('Left out[^<]*',t))
up('h1@example.com,Ada,subscribed\nh2@example.com,Bo,unsubscribed\nh3@example.com,Cy,subscribed\n');ok('file: status column without a heading',sorted(who())==['h1@example.com','h3@example.com'],who())
up('h1@example.com,Ada\nh2@example.com,Active\n');ok('file: names are not taken for a status',len(who())==2,who())
go(3,'keepme');imp('pause');z=how()
r=imp('paste',people='other@example.com');ok('paste: does not replace a paused import',how()==z and 'not finished' in r,how())
r=a.post(P,data=dict(action='updp_import',do='upload',_wpnonce=nn()),files=dict(csv=('n.csv','email\nnew@example.com'))).text;ok('file: does not replace a paused import',how()==z and 'not finished' in r,how());imp('forget')
# header and status
clear();save(**ids);i=new('Plain top');_,d=form(i);do(i,d,do='test',test_to='me@example.com');e=st()['emails'][-1]['html'];ok('no brand name at the top',e.count('FluideMinds')==1 and e.index('FluideMinds')>e.index('example.com'),e.count('FluideMinds'))
save(logo='https://example.com/logo.png',**ids);do(i,form(i)[1],do='test',test_to='me@example.com');ok('a logo is still shown','https://example.com/logo.png' in st()['emails'][-1]['html']);save(**ids)
ps=lambda i:php("echo get_post_status(%d);"%i)
L=A+'edit.php?post_type=updp_newsletter'
def lrow(i):return re.search(r'<tr id="post-%d".*?</tr>'%i,a.get(L+'&s=Plain').text,re.S)[0]
ok('draft before sending',ps(i)=='draft' and "post-state'>Draft" in lrow(i).replace('"',"'"));c0=php("echo get_post_field('post_content',%d);"%i)
do(i,form(i)[1],do='send',confirm=1);r=lrow(i);ok('sent is not a draft',ps(i)=='updp_sent' and 'post-state' not in r and 'Sent ' in r,(ps(i),r[:900]))
t=a.get(L).text;ok('list has a Sent filter','post_status=updp_sent' in t);t=a.get(L+'&post_status=draft').text;ok('not among the drafts','id="post-%d"'%i not in t);ok('content untouched',php("echo get_post_field('post_content',%d);"%i)==c0)
for how_,c in {'saving':"wp_update_post(['ID'=>%d,'post_status'=>'draft','post_title'=>'Plain top']);",'quick edit':"wp_update_post(['ID'=>%d,'post_status'=>'pending']);",'bin and back':"wp_trash_post(%d);wp_untrash_post(get_posts(['post_type'=>'updp_newsletter','post_status'=>'trash','numberposts'=>1])[0]->ID);"}.items():php("wp_set_current_user(1);"+c%i);ok('still sent after '+how_,ps(i)=='updp_sent',ps(i))
i=new('Plain later');_,d=form(i);do(i,d,do='schedule',when='2030-01-02T10:00');ok('scheduled status',ps(i)=='updp_scheduled');r=php("wp_trash_post(%d);"%i);ok('scheduled still cannot be trashed',ps(i)=='updp_scheduled');do(i,form(i)[1],do='cancel');ok('cancelled is a draft again',ps(i)=='draft' and 'value="send"' in form(i)[0])
do(i,form(i)[1],do='schedule',when='2030-01-02T10:00');requests.post(M+'/_set',json=dict(id=php("echo get_post_meta(%d,'_updp_broadcast',true);"%i),status='sent',sent_at='2026-01-01 10:00:00+00'));php("update_post_meta(%d,'_updp_when',time()-60);updp_run_hourly();"%i);ok('hourly job moves scheduled to sent',ps(i)=='updp_sent')
php("global $wpdb;$wpdb->update($wpdb->posts,['post_status'=>'draft'],['ID'=>%d]);update_option('updp_version','0.2.0');"%i);a.get(A+'index.php');ok('older sent newsletters are corrected',ps(i)=='updp_sent')
ok('sent newsletters are not public',requests.get(W+'/index.php?rest_route=/wp/v2/upnl_newsletter/%d'%i).status_code==404 and requests.get(W+'/index.php?rest_route=/wp/v2/updp_newsletter/%d'%i).status_code in(401,403) and requests.get(W+'/index.php?rest_route=/wp/v2/updp_newsletter').json()==[] and 'link</a>' not in requests.get(W+'/?p=%d&post_type=updp_newsletter'%i).text)
print('failures',bad)
sys.exit(1 if bad else 0)
