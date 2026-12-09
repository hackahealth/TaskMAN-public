const {chromium}=require('playwright');
const assert=require('node:assert/strict');
const base=process.env.B||'http://127.0.0.1:8080';
assert.ok(['localhost','127.0.0.1'].includes(new URL(base).hostname),'Run only against isolated local test fixtures');
const output=process.env.OUT||'/tmp/taskman-browser-test';require('node:fs').mkdirSync(output,{recursive:true});
(async()=>{
 let browser;
 try {
  browser=await chromium.launch({executablePath:'/usr/bin/chromium',headless:true,args:['--no-sandbox']});
  const errors=[];const failures=[];
  const context=await browser.newContext({viewport:{width:1440,height:1000}});
  const page=await context.newPage();
  function watch(p){p.on('pageerror',e=>errors.push(e.message));p.on('response',r=>{if(r.url().includes('/api/')&&r.status()>=400)failures.push([new URL(r.url()).pathname,r.status()]);});}
  async function login(p,user,password){
    await p.goto(base+'/app/');await p.waitForTimeout(2000);
    await p.locator('flt-semantics-placeholder').evaluateAll(els=>els.forEach(el=>el.click()));await p.waitForTimeout(400);
    await p.mouse.click(700,500);await p.keyboard.press('Control+A');await p.keyboard.type(user);
    await p.mouse.click(700,550);await p.keyboard.type(password);await p.mouse.click(700,602);
    await p.getByRole('progressbar',{name:/Preview and semantic acceptance/}).first().waitFor({timeout:60000});
  }
  watch(page);await login(page,'yaghoob','secret123');
  await page.getByRole('progressbar',{name:/Preview and semantic acceptance/}).first().click({force:true});
  await page.getByRole('tab',{name:/فایل‌ها و نامه‌ها/}).click({force:true});
  for(const label of ['نیازمند دسته‌بندی','نامشخص']){
    const button=page.getByRole('button',{name:new RegExp('^'+label)});await button.waitFor();await button.click({force:true});await page.waitForTimeout(300);
  }
  await page.screenshot({path:output+'/files-explorer.png'});
  await page.getByRole('button',{name:/test\.docx/}).first().click({force:true});
  const frame=page.frameLocator('iframe[src*="/api/preview/"]');
  await frame.locator('article').waitFor();assert.match(await frame.locator('article').innerText(),/Shared team memory/);
  await page.screenshot({path:output+'/word-preview.png'});
  await page.keyboard.press('Escape');
  await page.getByRole('tab',{name:/حافظه/}).click({force:true});
  await page.getByText('تحویل کار و گزارش مدل‌ها',{exact:true}).waitFor();
  await page.screenshot({path:output+'/handoff.png'});
  const auth=await page.request.post(base+'/api/login',{data:{username:'yaghoob',password:'secret123'}});const token=(await auth.json()).token;
  async function tool(name,data){const r=await page.request.post(base+'/api/tools/'+name,{headers:{Authorization:'Bearer '+token},data});assert.equal(r.status(),200);return r.json();}
  const projects=await tool('list_projects',{});const project=projects.projects.find(p=>p.name==='Preview and semantic acceptance');
  const username='browser-docs-'+Date.now();await tool('save_user',{username,password:'docs-only-pass-123',permissions:{create_project:false,modules:['documents'],agents:[]},projects:[{project_id:project.id,level:'viewer'}]});
  const limited=await browser.newContext({viewport:{width:1440,height:1000}});const docPage=await limited.newPage();watch(docPage);await login(docPage,username,'docs-only-pass-123');
  assert.equal(await docPage.getByRole('button',{name:/تنظیمات برگه/}).count(),0);
  await docPage.getByRole('button',{name:'خروج از حساب'}).waitFor();
  await docPage.getByRole('progressbar',{name:/Preview and semantic acceptance/}).first().click({force:true});
  await docPage.getByRole('tab',{name:'فایل‌ها و نامه‌ها'}).waitFor();
  assert.equal(await docPage.getByRole('tab').count(),2);assert.equal(await docPage.getByRole('tab',{name:'MDL / MDR'}).count(),1);
  assert.equal(await docPage.getByRole('button',{name:'آپلود فایل (چندتایی)'}).count(),0);
  await docPage.screenshot({path:output+'/documents-only.png'});
  assert.deepEqual(errors,[]);assert.deepEqual(failures,[]);
  console.log('BROWSER OK: folder navigation, inline DOCX, handoff page, documents-only user, no JS/API errors');
 } finally {if(browser)await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
