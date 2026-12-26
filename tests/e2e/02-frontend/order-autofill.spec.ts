/**
 * 02-frontend / order-autofill.spec.ts
 *
 * 簽署頁自動填入訂單資料：只有本人、正確訂單 key 或管理者才會填入，其他人仍可正常簽約。
 * 需要 WooCommerce；過程會暫時開啟「自動顯示訂單資訊」，結束後還原。
 */
import { test, expect, type Browser, type Page } from '@playwright/test'
import { BASE_URL, EP } from '../fixtures/test-data.js'
import { getNonce } from '../helpers/admin-setup.js'

const SETTINGS_URL = `${BASE_URL}/wp-admin/edit.php?post_type=contract_template&page=contract_template_settings`
const SWITCH = 'sl-checkbox[name*="display_order_info"]'

// 共用設定的空白 X-WP-Nonce 會讓瀏覽器請求出現不相干的 403
test.use({ extraHTTPHeaders: {} })

/** 切換設定，回傳原本的值 */
async function setAutofill(page: Page, on: boolean): Promise<boolean> {
  await page.goto(SETTINGS_URL)
  await page.evaluate(() =>
    Promise.all(['sl-checkbox', 'sl-input', 'sl-textarea'].map((t) => customElements.whenDefined(t))),
  )
  const before = await page.locator(SWITCH).evaluate((el: HTMLInputElement) => el.checked)
  await page.locator(SWITCH).evaluate((el: HTMLInputElement, v) => { el.checked = v }, on)
  await page.locator('#submit').click()
  await page.waitForURL(/settings-updated=true/)
  return before
}

/** 以訪客開啟頁面 */
async function asGuest(browser: Browser, url: string, run: (page: Page) => Promise<void>) {
  const context = await browser.newContext({ storageState: { cookies: [], origins: [] } })
  const page = await context.newPage()
  const errors: string[] = []
  page.on('pageerror', (e) => errors.push(e.message))
  page.on('console', (m) => m.type() === 'error' && errors.push(m.text()))
  await page.goto(url)
  await run(page)
  expect(errors).toEqual([])
  await context.close()
}

/** 簽名並送出，回傳導向後的網址 */
async function signAndSubmit(page: Page): Promise<string> {
  await page.locator('.pct__signature').click()
  const box = (await page.locator('.pct__signature-canvas').boundingBox())!
  await page.mouse.move(box.x + 60, box.y + 60)
  await page.mouse.down()
  await page.mouse.move(box.x + 180, box.y + 120, { steps: 5 })
  await page.mouse.up()
  await page.locator('.pct__signature-confirm').click()
  await page.locator('#pct__submit-btn').click()
  await expect(page.locator('.pc-modal-box__success')).toBeVisible()
  await page.waitForURL(/order-received/)
  return page.url()
}

test.describe('簽署頁自動填入訂單資料', () => {
  test.describe.configure({ mode: 'serial' })

  let before = false
  let link = ''
  let order: { id: number; order_key: string }

  test.beforeAll(async ({ browser, request }) => {
    const headers = { 'X-WP-Nonce': getNonce() }
    const orderRes = await request.post(`${BASE_URL}/wp-json/${EP.WC_ORDERS}`, {
      headers,
      data: { status: 'processing', billing: { first_name: '小明', last_name: '[E2E]' } },
    })
    test.skip(!orderRes.ok(), '需要 WooCommerce')
    order = await orderRes.json()
    const templateRes = await request.post(`${BASE_URL}/wp-json/${EP.WP_TEMPLATES}`, {
      headers,
      data: { title: '[E2E] 自動填入', status: 'publish', content: '<p>[pct_input name="user_name"]</p>[pct_signature]' },
    })
    link = ((await templateRes.json()) as { link: string }).link
    const page = await browser.newPage()
    before = await setAutofill(page, true)
    await page.close()
  })

  test.afterAll(async ({ browser }) => {
    if (!order) return
    const page = await browser.newPage()
    await setAutofill(page, before)
    await page.close()
  })

  test('帶正確 key 的連結會自動填入，簽完導回訂單感謝頁', async ({ browser }) => {
    await asGuest(browser, `${link}?redirect=thankyou&order_id=${order.id}&key=${order.order_key}`, async (page) => {
      await expect(page.locator('input[name="user_name"]')).toHaveValue('[E2E]小明')
      await page.locator('#pct__continue-btn').click()
      expect(await signAndSubmit(page)).toContain(order.order_key)
    })
  })

  test('只有訂單編號的連結不自動填入，但仍可簽約', async ({ browser }) => {
    await asGuest(browser, `${link}?redirect=thankyou&order_id=${order.id}`, async (page) => {
      await expect(page.locator('input[name="user_name"]')).toHaveValue('')
      await page.locator('#pct__continue-btn').click()
      await page.locator('input[name="user_name"]').fill('[E2E] 訪客')
      expect(await signAndSubmit(page)).not.toContain('wc_order_')
    })
  })
})
