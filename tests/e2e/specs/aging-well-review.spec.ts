import { test, expect, type Page } from '@playwright/test';
import { readFile } from 'node:fs/promises';
import { accounts } from '../helpers/auth';

const tool='/admin/tools/aging-well-review';
test.beforeEach(async({page})=>{
    await page.goto(tool);
    await expect(page).toHaveURL(/\/login$/);
    await page.getByLabel('Email').fill(accounts.admin.email);
    await page.getByLabel('Password').fill(accounts.admin.password);
    await page.getByRole('button',{name:'Log in'}).click();
    await expect(page).toHaveURL(new RegExp(tool+'$'),{timeout:20000});
    await expect(page.locator('#start')).toBeVisible();
    expect(await page.evaluate(()=>('gtag' in window)||('Livewire' in window))).toBe(false);
});
const button=(page:Page,name:string)=>page.getByRole('button',{name,exact:true});
const next=(page:Page)=>page.locator('#next').click();
const option=(page:Page,value:string)=>page.locator('input[name=answer][value="'+value+'"]').check();
const passphrase='cedar gardens yellow paper blues';
async function open(page:Page, index=0) {
    await page.goto(tool);
    await page.locator('#start').click();
    await page.locator('.path').nth(index).click();
}
async function download(page:Page) {
    await page.locator('#save-file').click();
    await expect(page.getByRole('dialog')).not.toContainText('false');
    await page.locator('#secret').fill(passphrase);
    await page.locator('#repeat').fill(passphrase);
    const pending=page.waitForEvent('download');
    await button(page,'Download protected file').click();
    const file=await pending;
    await button(page,'Done').click();
    expect(file.suggestedFilename()).toBe('LoLo-Review.agingwell');
    return await readFile(await file.path());
}
async function load(page:Page,bytes:Buffer,password=passphrase) {
    await page.locator('#open-file').click();
    await page.locator('#protected-file').setInputFiles({name:'review.agingwell',mimeType:'application/octet-stream',buffer:bytes});
    await page.locator('#secret').fill(password);
    await button(page,'Open my review').click();
}
test('all 42 areas, NC branches, costs, privacy, checklist and an editable return visit',async({page})=>{
    test.setTimeout(120000);
    // Login may already have set a visitor preference. The entire storage
    // contents must stay identical throughout a review and file download.
    const storage=()=>page.evaluate(()=>[{...localStorage},{...sessionStorage}]);
    const initialStorage=await storage();
    const external:string[]=[], faults:string[]=[];
    page.on('pageerror',e=>faults.push(e.message));
    page.on('request',req=>{
        if(req.method()!=='GET'||(!req.url().startsWith('blob:')&&new URL(req.url()).origin!==new URL(page.url()==='about:blank'?req.url():page.url()).origin)||req.url().includes('Secret')) external.push(req.url());
    });
    await open(page,2);
    await page.locator('#name').fill('Secret <b>name</b>');
    await page.locator('#birth').fill('1947-05-04');
    await page.locator('#state').selectOption({label:'North Carolina'});
    await page.locator('#county').fill('Wake County');
    await page.locator('#goal').fill('Secret weekly choir goal');
    await page.locator('#concern').fill('Secret separate caregiver view');
    await page.locator('#seen').selectOption({label:'Never visited'});
    await next(page);
    await page.locator('#tenure').selectOption('Rent');
    await page.locator('#permission').selectOption('Permission needed');
    await page.locator('#entry').selectOption('Three or more steps');
    await page.locator('#rail').selectOption('Missing or loose');
    await next(page);
    for(let n=1;n<=42;n++) {
        await expect(page.locator('#stage .eyebrow')).toContainText(n+' of 42');
        if(n===13) {
            await option(page,'hands');
            await page.getByLabel('Helper may be away',{exact:true}).check();
            await page.getByLabel('Yes, by choice').check();
        } else if(n===28) {
            await option(page,'barrier');
            await page.getByLabel('Bathroom',{exact:true}).check();
            await page.getByLabel('High tub edge').check();
            await page.getByLabel('Bathroom',{exact:true}).uncheck();
            await expect(page.getByLabel('High tub edge')).toHaveCount(0);
        } else if(n===32) {
            await option(page,'check');
            await page.getByLabel('Medicare Advantage',{exact:true}).check();
        } else await option(page,n===2?'unknown':'ok');
        await next(page);
    }
    await button(page,'+ Add a visit').click();
    await page.getByLabel('Visit or task').fill('Secret visit');
    for (const day of ['Monday','Thursday']) await page.getByLabel(day,{exact:true}).check();
    await page.getByLabel('Time of day').selectOption('morning');
    await page.getByLabel(/Minutes each time/).fill('45');
    await page.getByText('Compare costs for home and residential care').click();
    await page.getByLabel(/^Current monthly total/).fill('2100');
    await page.getByLabel(/^Hourly rate/).fill('30');
    await page.getByLabel(/^Minimum hours per visit/).fill('2');
    await next(page);
    const report=page.locator('#report');
    await expect(report.locator('.domain-result')).toHaveCount(42);
    await expect(report).toContainText('42 of 42 areas answered');
    await expect(report).toContainText('Secret <b>name</b>');
    await expect(report).not.toContainText('1947-05-04');
    await expect(report).toContainText('Wake County');
    await expect(report).toContainText('Next visit');
    await expect(report).toContainText('$2,620');
    await expect(report).not.toContainText('High tub edge');
    await expect(report).toContainText('Yes, by choice');
    await expect(report).toContainText('Medicare Advantage');
    await page.locator('#new-task').fill('Secret personal task');
    await button(page,'Add task').click();
    const own=report.locator('.task-row').filter({hasText:'Secret personal task'});
    await own.locator('summary').click();
    await own.getByLabel('Who agreed to help?').fill('Secret agent');
    await own.getByLabel('Target date').fill('2201-01-02');
    await expect(own.getByRole('alert')).toContainText('valid date');
    await own.getByLabel('Target date').fill('2030-07-14');
    await own.locator('textarea').fill('Secret follow-up');
    await own.locator('input[type=checkbox]').check();
    await button(page,'Record today for comparison').click();
    for(const mode of ['Family copy','Clinician copy']) {
        await button(page,mode).click();
        await expect(report).not.toContainText('Secret');
        await expect(report).not.toContainText('Medicare Advantage');
        await expect(report).not.toContainText('1947');
        await expect(report).not.toContainText('$2,620');
        await expect(report).not.toContainText('Wake County');
    }
    await button(page,'Full report').click();
    const bytes=await download(page);
    expect(bytes.includes('Secret')).toBeFalsy();
    expect(external).toEqual([]);
    expect(await storage()).toEqual(initialStorage);
    await page.reload();
    await load(page,bytes);
    await expect(own.locator('input[type=checkbox]')).toBeChecked();
    await expect(own).toContainText('Secret agent');
    await expect(own).toContainText('Secret follow-up');
    await expect(report).toContainText('$2,620');
    await button(page,'Review washing and dressing').click();
    await option(page,'ok');
    await button(page,'Update report').click();
    await expect(page.locator('#follow-up')).toContainText('Washing and dressing');
    await expect(report).not.toContainText('Yes, by choice');
    await page.locator('#clear').click();
    await button(page,'Clear now').click();
    await expect(report).toBeEmpty();
    await expect(page.locator('#stage')).toBeEmpty();
    expect(faults).toEqual([]);
});

test('rejects a wrong password, changed file and invalid birth year, resumes partial work',async({page})=>{
    await open(page,1);
    await page.locator('#birth').fill('2100-01-02');
    await next(page);
    await expect(page.locator('#birth')).toBeVisible();
    await page.locator('#birth').fill('1958-02-01');
    await next(page);
    await next(page);
    await option(page,'lost');
    const original=await download(page);
    await page.reload();
    await load(page,original,'another wrong password');
    await expect(page.getByRole('alert')).toContainText('Could not open');
    await page.keyboard.press('Escape');
    const modified=Buffer.from(original);
    modified[modified.length-1]^=1;
    await load(page,modified);
    await expect(page.getByRole('alert')).toContainText('Could not open');
    await page.keyboard.press('Escape');
    await load(page,original);
    await expect(page.locator('[name=answer][value=lost]')).toBeChecked();
    await button(page,'Skip this question').click();
    await button(page,'See report so far').click();
    await expect(page.locator('#summary')).toContainText('1 skipped');
});

test('mobile layout, immediate guidance, shared copies and sample isolation',async({page})=>{
    await page.setViewportSize({width:360,height:780});
    const noScroll=async()=>expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(360);
    await page.goto(tool);
    await button(page,'Larger text').click();
    await noScroll();
    await page.locator('#example').click();
    await expect(page.locator('#summary')).toContainText('June');
    await noScroll();
    await page.locator('#leave-example').click();
    await page.locator('#start').click();
    await page.locator('.path').first().click();
    await expect(page.locator('#name')).toHaveValue('');
    await next(page);
    await noScroll();
    await next(page);
    await page.locator('.nav-fold summary').click();
    await page.locator('.step-link').filter({hasText:'Memory & connection'}).click();
    await option(page,'sudden');
    await expect(page.getByRole('dialog')).toContainText('Call 911 now');
    await button(page,'Close and clear the review').click();
    await expect(page.locator('#welcome')).toBeVisible();
    await noScroll();
});

test('a follow-up keeps its place when an existing warning stays the same',async({page})=>{
    await page.setViewportSize({width:360,height:740});
    await open(page);
    await button(page,'Larger text').click();
    await next(page);
    await next(page);
    await page.locator('.nav-fold summary').click();
    await page.locator('.step-link').filter({hasText:'Health & care'}).click();
    await button(page,'Go to Hospital to home').click();
    await option(page,'soon');
    await expect(page.locator('.warning')).toBeInViewport();
    await page.getByLabel('First night of help').check();
    const helper=page.getByLabel('Agreed helper',{exact:true});
    await helper.evaluate(e=>e.scrollIntoView({block:'center'}));
    const before=(await helper.boundingBox())!.y;
    await helper.check();
    expect(Math.abs((await helper.boundingBox())!.y-before)).toBeLessThan(80);
    await expect(helper).toBeInViewport();
});

test('optional records survive a protected save and stay out of both short printouts',async({page})=>{
    test.setTimeout(100000);
    const errors:string[]=[];
    page.on('pageerror',e=>errors.push(e.message));
    await open(page,1);
    const area=async(chapter:number,index:number)=>{
        await page.locator('#section-nav .step-link').nth(chapter).click();
        await page.locator('.local-jump button').nth(index).click();
        await option(page,'ok');
    };
    await area(4,1);
    await page.locator('#awm-pcp').selectOption('yes');
    await page.locator('#awm-provider').fill('Dr. Private Test');
    await page.locator('#awm-primary-phone').fill('919-555-0182');
    await button(page,'Collapse optional details').click();
    await expect(page.locator('#awm-provider')).toBeHidden();
    await button(page,'Skip this question').click();
    await button(page,'Keep my answers').click();
    await button(page,'Show optional details').click();
    await expect(page.locator('#awm-provider')).toHaveValue('Dr. Private Test');
    await area(4,3);
    await page.locator('#awm-takes').selectOption('yes');
    await page.locator('#awm-medicine-0-name').fill('Private Vitamin');
    await page.locator('#awm-medicine-0-schedule').fill('With lunch');
    await area(8,1);
    await page.locator('#awr-insurer').fill('Private Plan');
    await page.locator('#awr-prescriptions').selectOption({label:'Cost is a barrier'});
    await area(8,2);
    await page.locator('#awr-policy').selectOption({label:'Long-term care policy'});
    await area(8,3);
    await page.locator('#awr-will').selectOption({label:'Yes, but it may need updating'});
    await page.locator('#awr-executor').selectOption({label:'Need to ask'});
    await page.locator('#awr-will').selectOption({label:'No will yet'});
    await expect(page.locator('#awr-executor')).toBeHidden();
    await expect(page.locator('#awr-executor')).toHaveValue('');
    await button(page,'See report so far').click();
    await expect(page.locator('.domain-result').filter({hasText:'Health insurance'}).first()).toContainText('Needs a plan');
    const file=await download(page);
    expect(file.includes('Private Vitamin')).toBeFalsy();
    await page.reload();
    await load(page,file);
    const secrets=['Dr. Private Test','919-555-0182','Private Vitamin','With lunch','Private Plan','Cost is a barrier','No will yet','Long-term care policy'];
    const book=page.locator('#aw-book');
    for (const name of ['Full report','Family copy','Clinician copy']) {
        await button(page,name).click();
        await page.evaluate(async()=>{ await document.fonts.ready; window.dispatchEvent(new Event('beforeprint')); });
        await expect(book.locator('.leaf').first()).toBeAttached();
        for (const value of secrets) {
            if(name==='Full report') await expect(book).toContainText(value);
            else {
                await expect(book).not.toContainText(value);
                await expect(page.locator('#report')).not.toContainText(value);
            }
        }
        if (name==='Full report') {
            await expect(book.locator('.bk-entry').first()).toHaveAttribute('href',/^#plan-page-\d+$/);
            await expect(book.locator('.domain-result')).toHaveCount(42);
        }
        await page.evaluate(()=>window.dispatchEvent(new Event('afterprint')));
        await expect(book).toHaveCount(0);
    }
    await button(page,'Full report').click();
    await button(page,'Edit medicines').click();
    await page.locator('#awm-takes').selectOption('none');
    await button(page,'Remove list').click();
    await button(page,'Update report').click();
    await expect(page.locator('#report')).not.toContainText('Private Vitamin');
    expect(errors).toEqual([]);
});
