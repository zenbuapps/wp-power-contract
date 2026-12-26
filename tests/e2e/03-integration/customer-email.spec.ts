/**
 * 03-integration / customer-email.spec.ts
 *
 * 客人通知信 E2E：設定頁儲存 → 訪客在合約頁簽名送出 → 管理員批次審核
 *
 * 需要把信件攔截成檔案（一封一個 JSON，pre_wp_mail 的參數），並以 E2E_MAIL_DIR 指定資料夾，
 * 沒有設定時跳過，避免在會真的寄信的環境執行。
 */
import * as fs from 'fs'
import * as path from 'path'
import { test, expect, type Browser, type Page } from '@playwright/test'
import { BASE_URL, EP } from '../fixtures/test-data.js'
import { getNonce } from '../helpers/admin-setup.js'

const MAIL_DIR = process.env.E2E_MAIL_DIR ?? ''
const SETTINGS_URL = `${BASE_URL}/wp-admin/edit.php?post_type=contract_template&page=contract_template_settings`

type Mail = { to: string | string[]; subject: string; message: string }

/** 只取寄給客人的信；管理員通知信的 to 是陣列 */
const customerMails = (): Mail[] =>
  fs
    .readdirSync(MAIL_DIR)
    .sort()
    .map((f) => JSON.parse(fs.readFileSync(path.join(MAIL_DIR, f), 'utf-8')) as Mail)
    .filter((m) => !Array.isArray(m.to))

/** 收集前後台的 console error */
function watchErrors(page: Page): string[] {
  const errors: string[] = []
  page.on('pageerror', (e) => errors.push(e.message))
  page.on('console', (m) => m.type() === 'error' && errors.push(m.text()))
  return errors
}

async function openEmailTab(page: Page) {
  await page.goto(SETTINGS_URL)
  // Shoelace 由 CDN 按需載入：分頁元件註冊並完成首次渲染後點擊才有作用，表單元件註冊後才有 value / checked
  await page.evaluate(async () => {
    const tags = ['sl-tab-group', 'sl-tab', 'sl-tab-panel', 'sl-checkbox', 'sl-input', 'sl-textarea']
    await Promise.all(tags.map((t) => customElements.whenDefined(t)))
    await (document.querySelector('sl-tab-group') as HTMLElement & { updateComplete: Promise<boolean> }).updateComplete
  })
  await page.locator('sl-tab[panel="email"]').click()
  await expect(page.locator('sl-checkbox[name*="customer_email_signed_enabled"]')).toBeVisible()
}

async function saveSettings(page: Page) {
  await page.locator('#submit').click()
  await page.waitForURL(/settings-updated=true/)
}

/** 以訪客身分走完整簽署流程 */
async function signAsGuest(browser: Browser, url: string, email: string) {
  const context = await browser.newContext({ storageState: { cookies: [], origins: [] } })
  const page = await context.newPage()
  const errors = watchErrors(page)
  await page.goto(url)
  await page.locator('#pct__continue-btn').click()
  await page.locator('input[name="user_name"]').fill('[E2E] 王小明')
  await page.locator('input[name="user_email"]').fill(email)
  await page.locator('.pct__signature').click()
  const box = (await page.locator('.pct__signature-canvas').boundingBox())!
  await page.mouse.move(box.x + 60, box.y + 60)
  await page.mouse.down()
  await page.mouse.move(box.x + 180, box.y + 120, { steps: 5 })
  await page.mouse.up()
  await page.locator('.pct__signature-confirm').click()
  await page.locator('#pct__submit-btn').click()
  await expect(page.locator('.pc-modal-box__success')).toBeVisible()
  expect(errors).toEqual([])
  await context.close()
}

// 共用設定會讓瀏覽器的每個請求都帶空的 X-WP-Nonce，後台 REST 會因此回 403，干擾 console error 檢查
test.use({ extraHTTPHeaders: {} })

test.describe('客人通知信', () => {
  test.skip(!MAIL_DIR, '需要 E2E_MAIL_DIR 指定攔截信件的資料夾')
  test.describe.configure({ mode: 'serial' })

  let templateUrl = ''
  const email = `e2e-${Date.now()}@example.com`

  test.beforeAll(async ({ request }) => {
    const res = await request.post(`${BASE_URL}/wp-json/${EP.WP_TEMPLATES}`, {
      headers: { 'X-WP-Nonce': getNonce() },
      data: {
        title: '[E2E] 通知信合約',
        status: 'publish',
        content:
          '<p>姓名 [pct_input name="user_name"]</p><p>Email [pct_input name="user_email" type="email"]</p>[pct_signature]',
      },
    })
    expect(res.ok()).toBeTruthy()
    templateUrl = ((await res.json()) as { link: string }).link
  })

  test('設定頁可分別開關並修改主旨，重新載入後保留', async ({ page }) => {
    const errors = watchErrors(page)
    await openEmailTab(page)
    for (const type of ['signed', 'approved', 'rejected']) {
      await page
        .locator(`sl-checkbox[name*="customer_email_${type}_enabled"]`)
        .evaluate((el: HTMLInputElement, on) => { el.checked = on }, type !== 'approved')
    }
    await page
      .locator('sl-input[name*="customer_email_signed_subject"]')
      .evaluate((el: HTMLInputElement) => { el.value = '[E2E] "已收到" {contract_name}' })
    await saveSettings(page)

    await openEmailTab(page)
    const checked = (type: string) =>
      page
        .locator(`sl-checkbox[name*="customer_email_${type}_enabled"]`)
        .evaluate((el: HTMLInputElement) => el.checked)
    expect(await checked('signed')).toBe(true)
    expect(await checked('approved')).toBe(false)
    expect(await checked('rejected')).toBe(true)
    expect(
      await page
        .locator('sl-input[name*="customer_email_signed_subject"]')
        .evaluate((el: HTMLInputElement) => el.value),
    ).toBe('[E2E] "已收到" {contract_name}')

    // 全部打開，主旨清空後回到預設文字
    await page
      .locator('sl-checkbox[name*="customer_email_approved_enabled"]')
      .evaluate((el: HTMLInputElement) => { el.checked = true })
    await page
      .locator('sl-input[name*="customer_email_signed_subject"]')
      .evaluate((el: HTMLInputElement) => { el.value = '' })
    await saveSettings(page)
    await openEmailTab(page)
    expect(
      await page
        .locator('sl-input[name*="customer_email_signed_subject"]')
        .evaluate((el: HTMLInputElement) => el.value),
    ).toContain('{contract_name}')
    expect(errors).toEqual([])
  })

  test('訪客簽署後收到一封，批次核准與拒絕各一封', async ({ browser, page }) => {
    const mine = () => customerMails().filter((m) => m.to === email)

    await signAsGuest(browser, templateUrl, email)
    expect(mine()).toHaveLength(1)

    for (const [index, action] of ['change-to-approved', 'change-to-approved', 'change-to-rejected'].entries()) {
      await page.goto(`${BASE_URL}/wp-admin/edit.php?post_type=contract`)
      await page.locator('#the-list tr').first().locator('input[type="checkbox"]').check()
      await page.locator('#bulk-action-selector-top').selectOption(action)
      await page.locator('#doaction').click()
      await page.waitForLoadState('load')
      // 第二次是重複核准，不會多寄
      expect(mine()).toHaveLength([2, 2, 3][index])
    }

    for (const mail of mine()) {
      expect(mail.message).toContain('[E2E] 通知信合約')
      expect(mail.message).not.toContain('王小明')
      expect(mail.message).not.toContain('data:image')
      expect(mail.message).not.toContain('/uploads/')
    }
  })
})
