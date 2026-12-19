/**
 * pages/mine/index 我的页自动化测试（H5 Chrome）
 *
 * 覆盖范围（交互优先）：
 * 1. 身份卡 / 数据概览 / 菜单渲染与主题类挂载
 * 2. 未登录时点击头像、会员按钮、数据概览统一唤起登录弹层
 * 3. 登录弹层遮罩关闭
 * 4. 设置入口跳转
 *
 * 前提：本地环境未登录（本地开发默认态，无 token）。已登录时登录弹层相关用例不成立。
 */
describe('pages/mine/index 我的页', () => {
	let page

	// 每个用例前重新进入我的页
	beforeEach(async () => {
		page = await program.reLaunch('/pages/mine/index')
		await page.waitFor(2000)
	})

	// 页面根节点挂载 page-my 与 theme-light / theme-dark
	it('页面根节点挂载主题类', async () => {
		const root = await page.$('.page-my')
		expect(root).toBeTruthy()
		expect(await root.attribute('class')).toMatch(/theme-(light|dark)/)
	})

	// 未登录身份区单行：昵称位直接显示「点击登录」，不再有副标题与会员行
	it('渲染未登录身份卡', async () => {
		const name = await page.$('.who-name')
		expect(await name.text()).toBe('点击登录')
		expect(await page.$('.who-hint')).toBeNull()
		expect(await page.$('.m-row')).toBeNull()
	})

	// 数据概览三项标签与初始数值渲染
	it('渲染数据概览三项', async () => {
		const labels = await page.$$('.figure-label')
		expect(labels.length).toBe(3)
		expect(await labels[0].text()).toBe('积分')
		expect(await labels[1].text()).toBe('累计推广')
		expect(await labels[2].text()).toBe('业绩收入')

		const nums = await page.$$('.figure-num')
		expect(nums.length).toBe(3)
	})

	// 功能菜单末尾固定保留「设置」「平台简介」两个免登录入口
	it('菜单保留设置与平台简介入口', async () => {
		const rows = await page.$$('.row-label')
		expect(rows.length).toBeGreaterThanOrEqual(2)

		const texts = []
		for (let i = 0; i < rows.length; i++) texts.push((await rows[i].text()).trim())
		expect(texts).toContain('设置')
		expect(texts).toContain('平台简介')
	})

	// 点击头像唤起登录弹层（未登录守卫）
	it('点击头像唤起登录弹层', async () => {
		expect(await page.$('.userlogin')).toBeNull()

		await (await page.$('.id-top')).tap()
		await page.waitFor(1000)

		const modal = await page.$('.userlogin')
		expect(modal).toBeTruthy()
		expect(await (await modal.$('.ul-content-txt')).text()).toContain('您尚未登录')
	})

	// 未登录无会员行/续费按钮；点身份卡「点击登录」唤起弹层，点遮罩可关闭
	it('点击「点击登录」唤起弹层并可关闭', async () => {
		expect(await page.$('.m-row')).toBeNull()
		expect(await page.$('.cta-hit')).toBeNull()

		await (await page.$('.id-top')).tap()
		await page.waitFor(1000)
		expect(await page.$('.userlogin')).toBeTruthy()

		const btns = await page.$$('.ul-btn-txt')
		const btnTexts = []
		for (let i = 0; i < btns.length; i++) btnTexts.push((await btns[i].text()).trim())
		expect(btnTexts).toContain('随便逛逛')
		expect(btnTexts).toContain('立即登录')

		await (await page.$('.ul-mask')).tap()
		await page.waitFor(1000)
		expect(await page.$('.userlogin')).toBeNull()
	})

	// 未登录点击数据概览不跳转，改为唤起登录弹层
	it('未登录点击数据概览唤起登录弹层', async () => {
		const figures = await page.$$('.figure')
		expect(figures.length).toBe(3)

		await figures[0].tap()
		await page.waitFor(1000)

		expect(await page.$('.userlogin')).toBeTruthy()
		const current = await program.currentPage()
		expect(current.path).toBe('pages/mine/index')
	})

	// 点击「设置」行进入设置页（该入口不要求登录）
	it('点击设置进入设置页', async () => {
		const rows = await page.$$('.row')
		let target = null
		for (let i = 0; i < rows.length; i++) {
			if ((await rows[i].text()).indexOf('设置') >= 0) {
				target = rows[i]
				break
			}
		}
		expect(target).not.toBeNull()

		await target.tap()
		await page.waitFor(2000)
		const current = await program.currentPage()
		expect(current.path).toBe('pagesSub/user/setting')
	})
})
