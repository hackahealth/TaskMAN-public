"""2.1 proposal numbers: workspace format (gregorian | jalali_yymm) and prefix, Jalali year+month with a per-month sequence
(2 digits, 3 after 99), month rollover through an injected date, defaults for new and existing workspaces, global
uniqueness (reserved file codes skipped, parallel creates) and canonical-file linking with a custom prefix.
Run: B=http://127.0.0.1:8080 python3 tests/v21_proposals_test.py"""
import os, re, subprocess, tempfile
from pathlib import Path
exec(Path(__file__).with_name('collaboration_test.py').read_text().split('USER=ok(')[0])
import concurrent.futures as futures

SERVER = Path(__file__).resolve().parent.parent
request('POST','/api/setup',{'setup_key':'setupkey123','username':'yaghoob','password':'secret123'})
USER=ok(request('POST','/api/login',{'username':'yaghoob','password':'secret123'}))['token']
OWNER=ok(request('GET','/api/me',token=USER))['user_id']
sfx=uuid.uuid4().hex[:8]

def php(code, arg=None):
    """Run PHP with the server classes loaded (pure functions and the allocator with an injected date)."""
    boot = ("<?php chdir(" + repr(str(SERVER)) + "); spl_autoload_register(function($c){ if (str_starts_with($c,'TaskMan\\\\')) { $f=" + repr(str(SERVER / 'src')) +
            ".'/'.str_replace('\\\\','/',substr($c,8)).'.php'; if (is_file($f)) require $f; } });\n"
            "use TaskMan\\{Jalali, ProposalHub, Settings, Atomic, Auth, Db};\n$IN = json_decode($argv[1] ?? 'null', true);\n")
    with tempfile.NamedTemporaryFile('w', suffix='.php', delete=False) as f:
        f.write(boot + code)
    try:
        out = subprocess.run(['php', f.name, json.dumps(arg)], capture_output=True, text=True, timeout=60)
    finally:
        os.unlink(f.name)
    assert out.returncode == 0, out.stderr + out.stdout
    return json.loads(out.stdout)

# ---- pure formatting
f = php("""echo json_encode([
  'j' => ProposalHub::period('jalali_yymm','TAPIK','PF', Jalali::ms(Jalali::make(1405,9,9,12,0))),
  'jan' => ProposalHub::period('jalali_yymm','TAPIK','PR', Jalali::ms(Jalali::make(1406,1,1,0,30))),
  'g' => ProposalHub::period('gregorian','TAPIK','PF', 1767225600000 + 86400000),
  'gx' => ProposalHub::period('gregorian','ACME','PF', 1767225600000 + 86400000),
  'n1' => ProposalHub::format('jalali_yymm','TAPIK-PF-0509',1), 'n99' => ProposalHub::format('jalali_yymm','TAPIK-PF-0509',99),
  'n100' => ProposalHub::format('jalali_yymm','TAPIK-PF-0509',100), 'g1' => ProposalHub::format('gregorian','TAPIK-PF-2026',1),
  'prefix' => [ProposalHub::validPrefix('TAPIK'), ProposalHub::validPrefix('A1'), ProposalHub::validPrefix('1A'), ProposalHub::validPrefix('tapik'), ProposalHub::validPrefix('A-B')],
  'fresh' => ProposalHub::numbering(987654321),
]);""")
assert f['j'][1] == 'TAPIK-PF-0509' and f['jan'][1] == 'TAPIK-PR-0601', f
assert f['j'][0] != f['jan'][0]
assert f['g'] == ['proposal_sequence:PF:2026', 'TAPIK-PF-2026'], f['g']          # 2.0 key continues for the default prefix
assert f['gx'][1] == 'ACME-PF-2026' and f['gx'][0] != f['g'][0]
assert (f['n1'], f['n99'], f['n100'], f['g1']) == ('TAPIK-PF-0509-01', 'TAPIK-PF-0509-99', 'TAPIK-PF-0509-100', 'TAPIK-PF-2026-00001'), f
assert f['prefix'] == [True, True, False, False, False]
assert f['fresh']['format'] == 'jalali_yymm' and f['fresh']['explicit'] is False and f['fresh']['prefix'] == 'TAPIK'   # new install

p=ok(tool('create_project',{'name':'V21 proposals '+sfx}))['project_id']
q=ok(tool('create_project',{'name':'V21 proposals B '+sfx}))['project_id']
def save(pid=p,**fields): return ok(tool('save_proposal',{'project_id':pid,'title':'Offer '+sfx,'kind':'PF',**fields}))['proposal']

info=ok(tool('proposal_numbering'))
assert info['format'] in ('gregorian','jalali_yymm') and info['formats']==['gregorian','jalali_yymm'] and set(info['next_candidates'])=={'PF','PR'}
first=save()   # whatever the default was, the first allocation persists the choice
assert ok(tool('proposal_numbering'))['explicit'] is True
# a workspace that already has proposals defaults to gregorian when no format was ever chosen (upgrade from 2.0)
d=php("""$uid=(int)$IN; $q=Db::pdo()->prepare("SELECT v FROM settings WHERE user_id=? AND k='proposal_number_format'"); $q->execute([$uid]); $old=$q->fetchColumn();
Db::pdo()->prepare("DELETE FROM settings WHERE user_id=? AND k='proposal_number_format'")->execute([$uid]);
$n=ProposalHub::numbering($uid);
if ($old!==false) Db::pdo()->prepare("INSERT INTO settings (user_id,k,v) VALUES (?,'proposal_number_format',?)")->execute([$uid,$old]);
echo json_encode($n);""", OWNER)
assert d['format']=='gregorian' and d['explicit'] is False, d

# ---- validation and permissions
assert tool('save_proposal_numbering',{'format':'hijri'})[0]==422
assert tool('save_proposal_numbering',{'prefix':'x'})[0]==422
assert tool('save_proposal_numbering',{'prefix':'TA-PIK'})[0]==422
agent=ok(request('POST','/api/agents',{'name':'v21-prop-'+sfx,'kind':'gpt','scopes':['read','write'],'project_ids':[p]},USER))['token']
assert tool('save_proposal_numbering',{'format':'gregorian'},agent)[0]==403
assert ok(tool('proposal_numbering',{},agent))['format']

# ---- gregorian
g=ok(tool('save_proposal_numbering',{'format':'gregorian','prefix':'TAPIK'}))
assert g['format']=='gregorian' and g['prefix']=='TAPIK'
year=str(time.localtime().tm_year)
gn=save()['number']; assert re.fullmatch(r'TAPIK-PF-'+year+r'-\d{5}', gn), gn

# ---- jalali_yymm with a run-unique prefix (fresh sequence per prefix)
PFX='T'+''.join(c for c in sfx.upper() if c.isalpha())[:3]+'X'
j=ok(tool('save_proposal_numbering',{'format':'jalali_yymm','prefix':PFX.lower()}))
assert j['prefix']==PFX and j['format']=='jalali_yymm', j
yymm=php("[$jy,$jm]=Jalali::ofMs(Auth::now()); echo json_encode(sprintf('%02d%02d',$jy%100,$jm));")
assert j['next_candidates']['PF']==f'{PFX}-PF-{yymm}-01', j
a1=save()['number']; assert a1==f'{PFX}-PF-{yymm}-01', a1
assert save(kind='PR')['number']==f'{PFX}-PR-{yymm}-01'
# a file already holding the next number is skipped (numbers are unique across files and proposals)
fx=ok(tool('write_file',{'project_id':q,'path':'reserved-'+sfx+'.txt','content':'reserved '+sfx}))['file_id']
ok(tool('set_file_info',{'file_id':fx,'doc_code':f'{PFX}-PF-{yymm}-02'}))
a3=save()['number']; assert a3==f'{PFX}-PF-{yymm}-03', a3
# two (and more) quick creates: distinct, consecutive numbers
with futures.ThreadPoolExecutor(max_workers=4) as pool:
    par=list(pool.map(lambda n: save(p if n%2 else q)['number'], range(4)))
assert len(set(par))==4 and sorted(par)==[f'{PFX}-PF-{yymm}-{n:02d}' for n in range(4,8)], par
nums=[r['number'] for r in ok(tool('list_proposals',{'limit':100}))['proposals']]
assert len(nums)==len(set(nums))
# canonical document with a custom prefix links to its proposal and stays unique
r=save(); rid=r['id']
canon=ok(tool('write_file',{'project_id':p,'path':'canon-'+sfx+'.txt','content':'canonical '+sfx}))['file_id']
assert tool('set_file_info',{'file_id':canon,'doc_code':r['number']})[0]==409
ok(tool('set_file_info',{'file_id':canon,'doc_code':r['number'],'proposal_id':rid}))
other=ok(tool('write_file',{'project_id':p,'path':'other-'+sfx+'.txt','content':'other '+sfx}))['file_id']
assert tool('set_file_info',{'file_id':other,'doc_code':r['number'],'proposal_id':rid})[0]==409

# ---- month rollover and 3-digit growth through the allocator with an injected date
roll=php("""$a=Auth::forPerson((int)$IN);
$at=fn($jy,$jm,$jd)=>Jalali::ms(Jalali::make($jy,$jm,$jd,12,0));
$out=[];
$out[]=Atomic::run($a->userId, fn()=>ProposalHub::allocate($a,'PF',$at(1420,12,29)));
$out[]=Atomic::run($a->userId, fn()=>ProposalHub::allocate($a,'PF',$at(1420,12,29)));
$out[]=Atomic::run($a->userId, fn()=>ProposalHub::allocate($a,'PF',$at(1421,1,1)));
[$key]=ProposalHub::period('jalali_yymm',ProposalHub::numbering($a->userId)['prefix'],'PF',$at(1421,1,2));
Settings::set($a->userId,$key,99);
$out[]=Atomic::run($a->userId, fn()=>ProposalHub::allocate($a,'PF',$at(1421,1,2)));
echo json_encode($out);""", OWNER)
assert roll==[f'{PFX}-PF-2012-01', f'{PFX}-PF-2012-02', f'{PFX}-PF-2101-01', f'{PFX}-PF-2101-100'], roll

# existing numbers never change when the format changes
ok(tool('save_proposal_numbering',{'format':'gregorian','prefix':'TAPIK'}))
assert any(x['number']==a1 for x in ok(tool('list_proposals',{'limit':100}))['proposals'])
ok(tool('save_proposal_numbering',{'format':'jalali_yymm'}))
print('V21 PROPOSALS OK')
