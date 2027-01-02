#!/usr/bin/env python3
"""CLI fixture test: real PHP-generated queries on an in-memory SQLite DB, never shared data."""
import json, os, pathlib, sqlite3, subprocess, sys
SERVICE = pathlib.Path(__file__).resolve().parent.parent / 'history' / 'history_service.php'
PHP = os.environ.get('PHP_BIN', 'php')

def plan(role, account, filters=None):
    code = r'''require $argv[1]; $f=\AaplaSarthi\Discounts\History\filters(json_decode($argv[4],true),new DateTimeImmutable('2026-12-14')); echo json_encode(\AaplaSarthi\Discounts\History\queryPlan($argv[2],$argv[3],$f), JSON_THROW_ON_ERROR);'''
    return json.loads(subprocess.check_output([PHP,'-r',code,str(SERVICE),role,str(account),json.dumps(filters or {})],text=True))

c = sqlite3.connect(':memory:'); c.row_factory=sqlite3.Row
c.executescript('''
CREATE TABLE users(id INTEGER PRIMARY KEY,status TEXT);
CREATE TABLE roles(id INTEGER PRIMARY KEY,name TEXT,is_active INTEGER);
CREATE TABLE user_roles(user_id INTEGER,role_id INTEGER,UNIQUE(user_id,role_id));
CREATE TABLE members(id INTEGER PRIMARY KEY,user_id INTEGER UNIQUE,member_code TEXT,full_name TEXT,status TEXT);
CREATE TABLE service_providers(id INTEGER PRIMARY KEY,user_id INTEGER UNIQUE,asp_code TEXT,business_name TEXT,approval_status TEXT,activation_status TEXT);
CREATE TABLE discount_purchases(purchase_id INTEGER PRIMARY KEY,purchase_reference TEXT UNIQUE,member_id INTEGER,asp_id INTEGER,created_at TEXT);
CREATE TABLE discount_transactions(id INTEGER PRIMARY KEY,purchase_id INTEGER,reference_id TEXT UNIQUE,form_token TEXT,invoice_number TEXT,entry_mode TEXT,entered_by INTEGER,member_id INTEGER,asp_id INTEGER,bill_amount NUMERIC,discount_amount NUMERIC,payable_amount NUMERIC,discount_percent NUMERIC,status TEXT,verified_by INTEGER,verified_at TEXT,created_at TEXT,UNIQUE(purchase_id,entry_mode));
INSERT INTO users VALUES(1,'active'),(2,'active'),(3,'active'),(4,'active'),(5,'blocked');
INSERT INTO roles VALUES(1,'member',1),(2,'asp',1);
INSERT INTO user_roles VALUES(1,1),(2,1),(3,2),(4,2),(5,1);
INSERT INTO members VALUES(11,1,'MEM11','PRIVATE MEMBER 11','active'),(12,2,'MEM12','PRIVATE MEMBER 12','active'),(15,5,'MEM15','PRIVATE MEMBER 15','active');
INSERT INTO service_providers VALUES(21,3,'ASP21','Clinic A','approved','active'),(22,4,'ASP22','Store B','approved','active');
INSERT INTO discount_purchases VALUES(1,'PUR-001',11,21,'2026-12-14 08:00:00'),(2,'PUR-002',11,21,'2026-12-13 08:00:00'),(3,'PUR-003',11,22,'2026-12-12 08:00:00'),(4,'PUR-004',12,21,'2026-12-11 08:00:00'),(5,'PUR-005',11,21,'2026-11-30 08:00:00'),(6,'PUR-006',11,21,'2026-12-10 08:00:00'),(7,'PUR-%_007',11,21,'2026-12-09 08:00:00'),(8,'PUR-008',15,21,'2026-12-14 08:00:00');
''')
USER_BY_PARTY = {'member': {11: 1, 12: 2, 15: 5}, 'ASP': {21: 3, 22: 4}}
def add(pid,mode,party,bill,disc,status='verified',percent=20):
    vby = 99 if status == 'verified' else None
    vat = '2026-12-14 11:00:00' if status == 'verified' else None
    c.execute('INSERT INTO discount_transactions VALUES(NULL,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',(pid,f'SUB-{pid}-{mode}','secret-token',None,mode,USER_BY_PARTY[mode][party],party if mode=='member' else None,party if mode=='ASP' else None,bill,disc,bill-disc,percent,status,vby,vat,'2026-12-14 10:00:00'))
for pid,mid,aid,b,d in [(1,11,21,1000,200),(4,12,21,500,100),(5,11,21,2000,400),(8,15,21,200,40)]:
    add(pid,'member',mid,b,d);add(pid,'ASP',aid,b,d)
add(2,'member',11,400,80,'pending'); add(3,'ASP',22,900,180,'pending'); add(6,'member',11,1000,200);add(6,'ASP',21,1000,250,percent=25);add(7,'member',11,100,20,'rejected'); add(7,'ASP',21,100,20)

def result(role,account,filters=None,limit=15,offset=0):
    p=plan(role,account,filters); profile=c.execute(p['profile'],p['profile_params']).fetchall()
    summary=dict(c.execute(p['summary'],p['params']).fetchone()); rows=[dict(r) for r in c.execute(p['page'],dict(p['params'],lim=limit,off=offset))]
    return profile,summary,rows
checks=[]
def check(name,condition):
    checks.append(bool(condition));print(('PASS ' if condition else 'FAIL ')+name)
m=result('member',1); a=result('asp',3); d={r['purchase_reference']:r for r in m[2]}; ad={r['purchase_reference']:r for r in a[2]}
check('member account resolves',len(m[0])==1);check('member account isolation',set(d)=={'PUR-001','PUR-002','PUR-003','PUR-005','PUR-006','PUR-%_007'});check('ASP isolation',set(ad)=={'PUR-001','PUR-002','PUR-004','PUR-005','PUR-006','PUR-%_007','PUR-008'});check('unique purchases not submissions',m[1]['purchases']==6);check('one total per verified matching purchase',m[1]['bill_total']==3000 and m[1]['discount_total']==600 and m[1]['payable_total']==2400);check('verified count',m[1]['verified_count']==2);check('member first pending',d['PUR-002']['progress']=='asp_pending');check('ASP first pending',d['PUR-003']['progress']=='member_pending');check('opposite side amounts concealed',d['PUR-003']['bill_amount'] is None and ad['PUR-002']['bill_amount'] is None);check('disputed excluded',d['PUR-006']['review']=='disputed');check('rejected excluded',d['PUR-%_007']['review']=='rejected');check('private token not returned',all('form_token' not in r for r in a[2]));check('ASP member name not disclosed',all(r['counterparty_name'] is None for r in a[2]));check('month filter',result('member',1,{'period':'month'})[1]['purchases']==5);check('today filter',result('member',1,{'period':'today'})[1]['purchases']==1);check('literal wildcard search',result('member',1,{'q':'%_'})[1]['purchases']==1);check('status filter',result('member',1,{'progress':'asp_pending'})[1]['purchases']==1);check('review filter',result('member',1,{'review':'disputed'})[1]['purchases']==1);check('summary independent of page',result('member',1,limit=2,offset=2)[1]==m[1]);check('stable pagination',len(result('member',1,limit=2,offset=2)[2])==2 and result('member',1,limit=2,offset=2)[2][0]['purchase_reference']=='PUR-003');check('disabled account denied',not result('member',5)[0] and not result('member',5)[2]);check('wrong role denied',not result('asp',1)[0] and not result('asp',1)[2]);check('missing account denied',not result('member',999)[0] and not result('member',999)[2]);
print(f'{sum(checks)} passed; {len(checks)-sum(checks)} failed');sys.exit(0 if all(checks) else 1)
