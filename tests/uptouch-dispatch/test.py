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
r=php("wp_trash_post(%d);"%i);ok('cannot trash scheduled',php("echo get_post_status(%d);"%i)=='draft')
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
php("wp_delete_post(%d,true);"%i);ok('cannot delete scheduled',php("echo get_post_status(%d);"%i)=='draft')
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
print('failures',bad)
sys.exit(1 if bad else 0)
