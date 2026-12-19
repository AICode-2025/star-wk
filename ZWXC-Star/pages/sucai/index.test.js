/**
 * pages/sucai/index 素材页自动化测试（H5 Chrome）
 *
 * 覆盖范围（交互优先）：
 * 1. 页头文案与主题类挂载
 * 2. 排序按钮「按最新 / 按更新」切换
 * 3. 类型筛选 chip 点击后选中态转移
 * 4. 搜索条跳转、素材卡渲染与点击进详情
 * 5. 列表底部加载状态
 *
 * 前提：本地后端（127.0.0.1:8899）有已发布素材数据，且当前未登录（分类/类型筛选不依赖登录）。
 */
describe('pages/sucai/index 素材页', () => {
	let page

	// 每个用例前重新进入素材页
	beforeEach(async () => {
		page = await program.reLaunch('/pages/sucai/index')
		await page.waitFor(2000)
	})

	// 页头标题、kicker 与统计副标题按设计文案渲染
	it('渲染页头标题与统计副标题', async () => {
		const h1 = await page.$('.su-h1')
		expect(await h1.text()).toBe('素材库')

		const kicker = await page.$('.su-kicker')
		expect(await kicker.text()).toBe('STAR LIBRARY · COLLECTION')

		const sub = await page.$('.su-sub')
		expect(await sub.text()).toContain('份资源')
	})

	// 页面根节点挂载 theme-light / theme-dark
	it('页面根节点挂载主题类', async () => {
		const root = await page.$('.su-page')
		expect(root).toBeTruthy()
		expect(await root.attribute('class')).toMatch(/theme-(light|dark)/)
	})

	// 排序按钮在「按最新」与「按更新」之间切换
	it('点击排序按钮切换排序文案', async () => {
		const sortTxt = await page.$('.su-sort-txt')
		expect(await sortTxt.text()).toBe('按最新')

		await (await page.$('.su-sort')).tap()
		await page.waitFor(1500)
		expect(await (await page.$('.su-sort-txt')).text()).toBe('按更新')

		await (await page.$('.su-sort')).tap()
		await page.waitFor(1500)
		expect(await (await page.$('.su-sort-txt')).text()).toBe('按最新')
	})

	// 点击类型 chip「文档」后，选中态从「全部」转移到「文档」
	it('点击类型 chip 切换选中态', async () => {
		const chips = await page.$$('.su-chip')
		let docIndex = -1
		for (let i = 0; i < chips.length; i++) {
			if ((await chips[i].text()).trim() === '文档') {
				docIndex = i
				break
			}
		}
		expect(docIndex).toBeGreaterThan(-1)

		await chips[docIndex].tap()
		await page.waitFor(1500)

		const chipCls = await (await page.$$('.su-chip'))[docIndex].attribute('class')
		expect(chipCls).toContain('su-chip--on')
	})

	// 点击搜索条跳转到搜索页
	it('点击搜索条跳转搜索页', async () => {
		const searchbar = await page.$('.su-searchbar')
		expect(await (await searchbar.$('.su-search-ph')).text()).toBe('搜索素材标题、关键词')

		await searchbar.tap()
		await page.waitFor(1500)
		const current = await program.currentPage()
		expect(current.path).toBe('pages/search/index')
	})

	// 素材卡按接口数据渲染，序号从 NO.01 开始
	it('渲染素材卡片', async () => {
		const cards = await page.$$('.v3-card')
		expect(cards.length).toBeGreaterThan(0)

		expect(await (await cards[0].$('.v3-meta-idx')).text()).toBe('NO.01')
		expect((await (await cards[0].$('.v3-title')).text()).length).toBeGreaterThan(0)
	})

	// 点击首张素材卡进入素材详情页
	it('点击素材卡进入详情页', async () => {
		const cards = await page.$$('.v3-card')
		expect(cards.length).toBeGreaterThan(0)

		await cards[0].tap()
		await page.waitFor(2000)
		const current = await program.currentPage()
		expect(current.path).toBe('pages/sucai/detail')
	})

	// 列表底部展示加载状态文案
	it('列表底部展示加载状态', async () => {
		const loadmore = await page.$('.su-loadmore')
		expect(loadmore).toBeTruthy()
		expect((await loadmore.text()).length).toBeGreaterThan(0)
	})
})
