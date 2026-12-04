import assert from 'node:assert/strict';
import { join } from 'node:path';
import { chromium } from 'playwright';

export async function journey(base, password, state, evidence) {
  const browser = await chromium.launch({ executablePath: process.env.R1_BROWSER_EXECUTABLE });
  const stages = [];
  const pdf = Buffer.from('%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF');
  const pages = {};
  async function page(role) {
    if (pages[role]) return pages[role];
    const p = await browser.newPage();
    p.setDefaultTimeout(30000);
    await p.route('**/*', r => r.request().url().startsWith(base+'/') ? r.continue() : r.abort());
    await p.goto(base+'/login');
    await p.locator('[name=email]').fill(role+'@example.test');
    await p.locator('[name=password]').fill(password);
    await Promise.all([p.waitForURL('**/dashboard'), p.locator('form button[type=submit]').click()]);
    return pages[role] = p;
  }
  async function inbox(role) {
    const p = await page(role);
    const response = await p.goto(base+'/payment-plan',{waitUntil:'domcontentloaded'});
    assert.equal(response.status(),200,`Bank page for ${role}`);
    assert.equal(p.url(),base+'/payment-plan');
    await p.waitForFunction(() => document.querySelector('#bankInboxCount')?.textContent?.trim() && document.querySelector('#bankWorkspace')?.getAttribute('aria-busy') === 'false');
    return p;
  }
  async function mutation(p, path, button, expected) {
    const [r] = await Promise.all([p.waitForResponse(r=>r.url()===base+'/payment-plan/api/'+path && r.request().method()==='POST'),button.click()]);
    const json = await r.json();
    assert.equal(r.status(),expected,`${path}: ${JSON.stringify(json)}`);
    return {json, request:r.request()};
  }
  async function detail(role,id) {
    const p = await inbox(role);
    await p.locator(`#bankRequests [data-bank-request-id="${id}"]`).click();
    return p;
  }
  try {
    const baseline = state();
    const date = new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Jakarta',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date());
    for (const ap of [false,true]) {
      const label=ap?'partial-ap':'direct-idr';
      const p=await inbox(ap?'finance_staff':'requester');
      await p.locator('#openBankCreate').click();
      const form=p.locator('#newBankRequest');
      if(ap) {
        const opt=form.locator('[name=purchaseBillId] option').filter({hasText:'AC05-HTTP-AP'});
        await opt.waitFor({state:'attached'});
        await form.locator('[name=purchaseBillId]').selectOption(await opt.getAttribute('value'));
      }
      const amount=ap?'100.25':'50.00';
      for(const [key,value] of Object.entries({payee:'Synthetic '+label,amount,recipientBank:'TEST',recipientAccount:'TEST',due:date})) await form.locator(`[name=${key}]`).fill(value);
      for(const key of ['subject','purpose']) for(const lang of ['id','en','zh']) await form.locator(`[name=${key}_${lang}]`).fill('TEST '+label);
      const {json:created}=await mutation(p,'request',form.locator('button').last(),201);
      const id=created.request.id;
      stages.push(`${label}:draft`);
      async function action(role,name,status) {
        const view=await detail(role,id), f=view.locator('#bankAction');
        await f.locator('[name=action]').selectOption(name);
        for(const [key,value] of Object.entries({reference:`TEST-${label}-${name}`,reason:'Synthetic test',base:amount,coa:'610001',paidDate:date})) {
          const x=f.locator(`[name=${key}]`); if(await x.isVisible()) await x.fill(value);
        }
        if(await f.locator('[name=checked]').isVisible()) await f.locator('[name=checked]').check();
        const result=await mutation(view,'action',f.locator('button[type=submit]'),200);
        assert.equal(result.json.request.status,status);
        stages.push(`${label}:${status}`);
        return {view,...result};
      }
      async function upload(kind) {
        const view=await detail('finance_staff',id);
        await view.locator('#bankAction [name=kind]').selectOption(kind);
        await view.locator('#bankAction [name=file]').setInputFiles({name:`test-${kind}.pdf`,mimeType:'application/pdf',buffer:pdf});
        await mutation(view,'attachment',view.locator('#uploadBank'),200);
        stages.push(`${label}:evidence-${kind}`);
      }
      await action(ap?'finance_staff':'requester','submit','submitted');
      await action('director','approve_request','request_approved');
      await upload('settlement');
      await action('finance_staff','prepare_settlement','settlement_review');
      await action('settlement_director','approve_settlement','settlement_approved');
      await action('maker','mark_maker','bank_prepared');
      assert.equal(state().reservations.find(r=>r.request_id===id)?.status,'active');
      await action('general_manager','release_gm','bank_released');
      await upload('payment');
      await action('finance_staff','confirm_paid','paid');
      assert.equal(state().reservations.find(r=>r.request_id===id)?.status,'consumed');
      const view=await inbox('accountant');
      await view.locator('#bankInbox').selectOption('accounting');
      await view.locator(`[data-bank-request-id="${id}"]`).click();
      const before=state().journals;
      const preview=await mutation(view,'accounting/payment',view.locator('#previewBankJournal'),200);
      assert.equal(preview.json.lines.length,2);
      assert.equal(state().journals,before);
      const posted={...await mutation(view,'accounting/payment',view.locator('#postBankJournal'),200),view};
      assert.equal(posted.json.request.status,'posted');
      stages.push(`${label}:posted`);
      const replay=await posted.view.request.post(base+'/payment-plan/api/accounting/payment',{data:posted.request.postDataJSON(),headers:{Accept:'application/json','X-CSRF-TOKEN':posted.request.headers()['x-csrf-token']}});
      assert.equal(replay.status(),200);
      assert.equal((await replay.json()).request.journal.journalId,posted.json.request.journal.journalId);
      const print=await posted.view.goto(base+'/payment-plan/bank/'+id+'/print');
      assert.equal(print.status(),200);
      await posted.view.screenshot({path:join(evidence,label+'-print.png'),fullPage:true});
      await posted.view.pdf({path:join(evidence,label+'-print.pdf'),preferCSSPageSize:true,printBackground:true});
    }
    const last=state();
    assert.equal(last.requests.length,2);
    assert.equal(last.events.length,2);
    assert.equal(last.journals,baseline.journals+2);
    assert.equal(last.intents,2);
    assert.equal(last.attachments,4);
    assert.equal(last.residual,'100.25');
    assert.equal(last.bank.available,'349.75');
    assert.equal(last.bank.unposted_actual_debits,'0.00');
    return {stages,baseline,final:last};
  } catch (error) {
    console.error('Completed stages:', stages.join(', '));
    throw error;
  } finally {
    await browser.close();
  }
}