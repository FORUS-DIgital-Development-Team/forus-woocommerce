const {chromium, webkit, devices} = require('playwright');
const jsQR = require('jsqr');
const {PNG} = require('pngjs');
const assert = require('node:assert/strict');
const shop = 'https://shop.test';
const checkout = process.env.CHECKOUT;
const fs = require('node:fs');
fs.mkdirSync('/tmp/evidence',{recursive:true});
const mobileOptions = {...devices['iPhone 13'], ignoreHTTPSErrors:true};
const api = shop + '/?rest_route=/wc/store/v1/cart';

async function snapshot(context, apply = false) {
  let response = await context.request.get(api);
  assert.equal(response.status(), 200);
  if (apply) {
    response = await context.request.post(api + '/apply-coupon', {
      headers:{Nonce:response.headers().nonce}, data:{code:'PILOT10'}
    });
    assert.equal(response.status(), 200, (await response.text()).slice(0,180));
  }
  const data = await response.json();
  return {items:data.items.map(i => [i.id,i.quantity,i.name]), coupons:data.coupons.map(c => c.code), total:data.totals.total_price};
}
async function cart(context) {
  const page = await context.newPage();
  await page.goto(shop + '/?add-to-cart=' + process.env.PRODUCT + '&quantity=2');
  const before = await snapshot(context,true);
  assert.deepEqual(before.items,[[Number(process.env.PRODUCT),2,'Pilot coffee']]);
  assert.deepEqual(before.coupons,['pilot10']);
  await page.goto(checkout);
  await page.getByRole('link',{name:'Use my FORUS password'}).waitFor({timeout:8000}).catch(async()=>{
    throw Error('Checkout did not show sign-in. '+page.url()+' '+(await page.locator('body').innerText()).slice(0,450));
  });
  return {page,before};
}
async function sign(page, account) {
  await page.locator('#username').fill(account);
  await page.locator('#password').fill(process.env.PW);
  await page.locator('#kc-login').click();
}
async function verify(page, before, account) {
  await page.waitForURL(url => url.href === checkout);
  const who = await page.context().request.get(shop + '/?pilot_whoami=1');
  assert.deepEqual(await who.json(),{email:account+'@example.test',roles:['customer']});
  assert.deepEqual(await snapshot(page.context()),before);
  console.log('PASS authenticated checkout, coffee × 2, PILOT10 and total preserved:',before.total);
}
async function desktop(browser) {
  const desktop = await browser.newContext({ignoreHTTPSErrors:true});
  const phone = await browser.newContext({...devices['Pixel 7'],ignoreHTTPSErrors:true});
  try {
    const {page,before} = await cart(desktop);
    await page.getByText('Scan a QR code',{exact:true}).click();
    const area = page.locator('.forus-shop-signin').first();
    const img = area.locator('[data-qr] img');
    await img.waitFor({timeout:15000}).catch(async e=>{throw Error('QR not displayed: '+await area.innerText());});
    const bmp = PNG.sync.read(await img.screenshot());
    const merchant = await area.locator('.forus-merchant').boundingBox();
    const choices = await area.locator('.forus-choices').boundingBox();
    assert.ok(merchant.x + merchant.width <= choices.x + 1);
    assert.ok((await area.locator('.forus-merchant').innerText()).includes('shop.test'));
    await area.screenshot({path:'/tmp/evidence/desktop-qr.png'});
    const qr = jsQR(new Uint8ClampedArray(bmp.data),bmp.width,bmp.height);
    assert.ok(qr,'QR must decode from rendered pixels');
    const link = new URL(qr.data);
    assert.equal(link.origin,shop);
    const approval = await phone.newPage();
    await approval.goto(qr.data);
    const review = await approval.locator('main').innerText();
    assert.ok(review.includes('shop.test'));
    const code = await approval.locator('.forus-choices strong').innerText();
    assert.ok(code.length >= 6 && (await area.innerText()).includes(code));
    await approval.getByRole('link',{name:'Codes match. Continue to FORUS'}).click();
    assert.equal(new URL(approval.url()).origin,'https://identity.test:8443');
    if (await approval.locator('#username').count() === 0) {
      const confirm = approval.locator('input[type=submit],button[type=submit]').first();
      await confirm.click();
    }
    await sign(approval,'desktop');
    const details = await approval.locator('body').innerText();
    console.log('Phone approval page:',details.replace(/[A-Z0-9]{4}-[A-Z0-9]{4}/g,'[matching code]').slice(0,450));
    const accept = approval.getByRole('button',{name:/yes|allow|confirm|accept|approve/i}).first();
    await accept.waitFor();
    assert.equal((await (await desktop.request.get(shop+'/?pilot_whoami=1')).json()).email,'');
    await accept.click();
    await area.getByRole('button',{name:'Continue to shop'}).waitFor({timeout:35000}).catch(async ()=>{throw Error('Desktop after approval: '+await area.innerText());});
    assert.ok((await area.innerText()).includes('d•••@example.test'));
    const completed = page.waitForResponse(r => {
      if (!r.url().includes('forus_device=1') || r.request().method() !== 'POST') return false;
      return r.request().postDataJSON()?.action === 'finish';
    });
    await area.getByRole('button',{name:'Continue to shop'}).click();
    const response = await completed;
    if (response.status() !== 200) throw Error((await response.json()).error || 'Shopper sign-in failed');
    await area.waitFor({state:'detached'});
    await verify(page,before,'desktop');
    const phoneShopUser = await (await phone.request.get(shop+'/?pilot_whoami=1')).json();
    assert.equal(phoneShopUser.email,'','approval must leave the phone signed out of the shop');
    console.log('PASS desktop QR decoded, separate Android browser approved, desktop confirmed, phone stayed signed out of shop');
  } finally {await desktop.close(); await phone.close();}
}
async function password(browser,options,device) {
  const ctx = await browser.newContext(options);
  try {
    const {page,before} = await cart(ctx);
    const area = page.locator('.forus-shop-signin').first();
    await page.setViewportSize({width:320,height:740});
    await area.evaluate(el=>{el.style.fontSize='200%';});
    const mobileMerchant = await area.locator('.forus-merchant').boundingBox();
    const mobileChoices = await area.locator('.forus-choices').boundingBox();
    assert.ok(mobileMerchant.y + mobileMerchant.height <= mobileChoices.y + 1);
    assert.ok(await area.evaluate(el => el.scrollWidth <= el.clientWidth + 1));
    await area.screenshot({path:'/tmp/evidence/'+device.split(' ')[0]+'-320.png'});
    await page.getByRole('link',{name:'Use my FORUS password'}).click();
    assert.equal(new URL(page.url()).origin,'https://identity.test:8443');
    await sign(page,'mobile');
    await verify(page,before,'mobile');
    console.log('PASS password sign-in in same '+device+' browser context');
  } finally {await ctx.close();}
}
async function appApproval(browser, samePhone) {
  const shopper = await browser.newContext(samePhone
    ? {...devices['Pixel 7'],ignoreHTTPSErrors:true} : {ignoreHTTPSErrors:true});
  const app = await browser.newContext({ignoreHTTPSErrors:true});
  try {
    const {page,before} = await cart(shopper);
    await page.getByRole('button',{name:'Sign in with the FORUS app'}).click();
    const panel = page.locator('.forus-shop-signin');
    const launch = panel.getByRole('link',{name:'Open FORUS Staging'});
    await launch.waitFor();
    let captured;
    if (samePhone) {
      captured = await launch.getAttribute('href');
    } else {
      const bmp = PNG.sync.read(await panel.locator('[data-qr] img').screenshot());
      captured = jsQR(new Uint8ClampedArray(bmp.data),bmp.width,bmp.height)?.data;
    }
    const link = new URL(captured);
    assert.equal(link.origin,'https://pilot.test');
    assert.equal(link.pathname,'/shop-sign-in');
    const request = link.searchParams.get('request');
    const send = (action, account) => app.request.post(link.origin+'/api/shop-sign-in/pilot',{
      headers:{Authorization:'Bearer '+process.env.SYNTHETIC_MEMBER},
      data:{action,request,account}
    });
    const review = await (await send('review')).json();
    assert.equal(review.merchant,'shop.test');
    assert.ok((await panel.innerText()).includes(review.code));
    assert.equal((await (await shopper.request.get(shop+'/?pilot_whoami=1')).json()).email,'');
    assert.equal((await send('approve',review.account)).status(),204);
    const finish = panel.getByRole('button',{name:'Continue to shop'});
    await finish.waitFor();
    const finished = page.waitForResponse(r => r.url().includes('forus_device=1') &&
      r.request().method() === 'POST' && r.request().postDataJSON()?.action === 'finish');
    await finish.click();
    const response = await finished;
    if (response.status() !== 200) throw Error((await response.json()).error || 'App approval did not finish');
    await panel.waitFor({state:'detached',timeout:8000}).catch(async () => {
      throw Error('Checkout still shows sign-in. '+(await panel.innerText()).slice(0,260));
    });
    await verify(page,before,'desktop');
    console.log('PASS ' + (samePhone ? 'same-phone app link' : 'desktop app QR') + ' with simulated authenticated app request');
  } finally {
    await app.close();
    await shopper.close();
  }
}
(async()=>{
  let failed=0;
  for (const [name,engine,test] of [
    ...(process.env.SYNTHETIC_MEMBER ? [
      ['Desktop app QR',chromium,b=>appApproval(b,false)],
      ['Same-phone app link',chromium,b=>appApproval(b,true)]
    ] : [['Desktop QR',chromium,desktop]]),
    ['Android password',chromium,b=>password(b,{...devices['Pixel 7'],ignoreHTTPSErrors:true},'Android Chrome emulation')],
    ['iPhone password',webkit,b=>password(b,mobileOptions,'iPhone WebKit emulation')]
  ]) {
    let browser;
    try {browser=await engine.launch(); await test(browser);}
    catch(e) {failed++; console.error('FAIL',name,String(e.message).replace(/([?&](?:state|code|session_code|nonce|user_code)=)[^&\s]+/gi,'$1[redacted]').slice(0,750));}
    finally {await browser?.close();}
  }
  process.exitCode=failed?1:0;
})().catch(()=>{process.exitCode=1;});
