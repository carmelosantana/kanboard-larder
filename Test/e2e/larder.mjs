import { createRequire } from 'node:module'
import { execFileSync } from 'node:child_process'
import { mkdirSync } from 'node:fs'
import assert from 'node:assert/strict'

const { chromium } = createRequire(import.meta.url)(process.env.PLAYWRIGHT || 'playwright')
const url = 'http://127.0.0.1:8186/'
const stock = process.env.STOCK === '1'
const out = process.env.SHOTS || '/tmp/larder-shots'
mkdirSync(out, { recursive: true })
const rpc = async (method, params = {}) => {
  const res = await fetch(url + 'jsonrpc.php', {
    method: 'POST', headers: { Authorization: 'Basic ' + Buffer.from('admin:admin').toString('base64') },
    body: JSON.stringify({ jsonrpc: '2.0', method, params, id: 1 })
  })
  const json = await res.json()
  assert(!json.error, JSON.stringify(json.error))
  return json.result
}
if (Object.keys(await rpc('getAllProjects')).length) {
  console.error('Use the empty local fixture stack')
  process.exit(3)
}
const browser = await chromium.launch()
const errors = []
try {
  for (const mode of ['light', 'dark']) {
    for (const width of [1280, 375]) {
      const project_id = await rpc('createProject', { name: ['Kitchen', 'Family meals', 'Home', 'Cook together'][(mode === 'dark' ? 2 : 0) + Number(width === 375)] })
      assert(project_id)
      execFileSync('docker', ['exec','-w','/var/www/app','kb-larder-check','php','-r',
        `(new PDO("sqlite:data/db.sqlite"))->exec("UPDATE users SET theme = '${mode}' WHERE id = 1");`])
      const page = await browser.newPage({ viewport: { width, height: width === 375 ? 812 : 800 }, colorScheme: mode })
      page.setDefaultTimeout(5000)
      page.on("response", r => { if (r.status() >= 400) console.error(r.status(), r.url()) })
      page.on('pageerror', e => errors.push(e.message))
      page.on('console', msg => { if (msg.type() === 'error') errors.push(msg.text()) })
      const click = async selector => page.locator(selector).first().click()
      const snap = async name => {
        if (!stock) assert(await page.locator('html.theme-' + mode).count())
        assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'overflow: ' + name)
        const dest = out + '/' + name + '-' + width + '-' + mode + '.webp'
        execFileSync('convert', ['png:-','-strip','-quality','78',dest], { input: await page.screenshot({ fullPage: true }) })
      }
      await page.goto(url)
      await page.fill('[name=username]', 'admin')
      await page.fill('[name=password]', 'admin')
      await page.press('[name=password]', 'Enter')
      await page.waitForSelector('[name=password]', { state: 'detached' })
      if (stock) {
        assert.equal(await page.locator('a[href*="Larder"]').count(), 1)
      } else {
        await click('[data-slot=launcher-trigger]')
        assert.equal(await page.locator('#harbor-launcher a[href*="Larder"]').count(), 1)
        await click('[data-app="larder.meals"]')
        await page.waitForSelector('.larder')
        await page.keyboard.press('Control+k')
        await page.fill('[data-slot=switchboard] [role=combobox]', 'Larder')
        const command = page.locator('#switchboard-options [role=option]').filter({hasText: 'Larder'})
        await command.first().waitFor()
        assert.equal(await command.count(), 1)
        await command.click()
        await page.waitForSelector('.larder')
      }
      await page.goto(url + '?controller=BoardViewController&action=show&project_id=' + project_id)
      const tab = page.locator('a[href*="Larder"][href*="project_id"]')
      if (!stock && await page.locator('[data-slot=tabs-more] button').isVisible() && !await tab.first().isVisible()) {
        await click('[data-slot=tabs-more] button')
        console.log('Opened More for project tools')
      }
      await page.locator('a[href*="Larder"][href*="project_id"]:visible').first().click()
      await click('[data-new]')
      for (const [title, ingredients, steps] of [
        ['Golden lentil soup', '2 onions\n1 cup red lentils\n0.5 kg carrots', 'Soften the sliced onions.\nAdd the lentils, carrots and water.\nSimmer for 25 minutes, then blend.'],
        ['Garden flatbreads', '1 onions\n1 cup onions\n4 flatbreads', 'Slice the onions.\nTop the flatbreads and bake.']
      ]) {
        await page.fill('[name=title]', title)
        await page.fill('[name=ingredients]', ingredients)
        await page.fill('[name=steps]', steps)
        await click('[data-save]')
        await page.waitForSelector('.lr-days')
        if (title.startsWith('Golden')) await click('[data-new]')
      }
      await click('[data-panel=recipes]')
      await click('.lr-book a[href*="panel=edit"]')
      await page.fill('[name=ingredients]', '0 onions')
      await click('[data-save]')
      await page.getByText(/Ingredient line 1/).waitFor()
      assert.equal(await page.inputValue('[name=ingredients]'), '0 onions')
      await page.fill('[name=ingredients]', '2 onions\n1 cup red lentils\n0.5 kg carrots')
      await click('[data-save]')
      await page.waitForSelector('.lr-book')
      await snap('recipes')
      await click('[data-panel=plan]')
      for (const [day, index] of [[0, 0], [1, 1]]) {
        await click(`[data-day="${day}"] summary`)
        await click(`[data-day="${day}"] button[name=recipe]:nth-of-type(${index+1})`)
        await page.locator(`[data-day="${day}"] [data-cook]`).waitFor()
      }
      await click('[aria-label="Next week"]')
      await page.waitForSelector('.lr-week a:last-child:not([aria-label])')
      assert.equal(await page.locator('[data-cook]').count(), 0)
      await page.getByText('This week', { exact: true }).click()
      await page.waitForSelector('[data-cook]')
      await snap('plan')
      await click('[data-cook]')
      await click('.larder a[href*="panel=edit"]')
      await page.getByText('Cancel', { exact: true }).click()
      await click('[data-step]')
      await snap('cook')
      await click('[data-panel=shop]')
      await click('[data-generate]')
      await page.waitForSelector('[data-item]')
      assert.equal(await page.locator('.larder [role=alert]').count(), 0)
      await page.getByText('3 onions', { exact: true }).waitFor()
      await page.getByText('1 cup onions', { exact: true }).waitFor()
      await click('[data-item]')
      await page.waitForSelector('[data-item][aria-pressed=true]')
      await click('[data-generate]')
      await page.waitForSelector('[data-item][aria-pressed=true]')
      await snap('shop')
      const result = await rpc('getMealPlan', { project_id })
      assert.equal(result.items.length, 5)
      assert.equal(result.items[0].status, 2)
      assert.equal((await rpc('getAllSubtasks', { task_id: result.task })).length, 5)
      await click('[data-panel=plan]')
      await click('[data-day="0"] summary')
      assert.equal(await page.inputValue('[data-day="0"] select'), '0-breakfast')
      assert.match(await page.textContent('[data-day="0"] select'), /Replace Golden lentil soup/)
      await click('[data-day="0"] button[name=recipe]')
      await page.getByText('3 meals planned').waitFor()
      await click('[data-panel=shop]')
      await page.waitForSelector('[data-action=review]')
      await page.waitForSelector('[data-action=refresh]')
      await click('[data-generate]')
      await page.getByText('2 cup red lentils', { exact: true }).waitFor()
      assert.equal(await page.locator('[data-refresh], [data-action=refresh]').count(), 0)
      await page.waitForSelector('[data-action=review]')
      await snap('review')
      assert(await rpc('closeTask', {task_id: result.task}))
      await page.reload()
      await page.waitForSelector('[data-closed]')
      assert.equal(await page.locator('[data-generate], [data-item]:enabled').count(), 0)
      await snap('closed')
      await click('.larder a[href*="TaskViewController"]')
      await page.getByText('3 onions', {exact: true}).first().waitFor()
      console.log(mode, width, 'PASS', errors)
      await page.close()
    }
  }
  assert.deepEqual(errors, [])
} finally {
  await browser.close()
}
