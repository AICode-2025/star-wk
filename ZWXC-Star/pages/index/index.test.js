/**
 * pages/index/index 首页自动化测试（H5 Chrome）
 *
 * 覆盖范围（交互优先）：
 * 1. 页头 / hero 文案渲染与主题类挂载
 * 2. 排序分段按钮切换选中态（最新 / 更新）
 * 3. 筛选弹层打开与关闭
 * 4. 搜索条跳转搜索页、头像切换「我的」tab
 * 5. 素材卡渲染、点击进入详情、列表底部加载状态
 */
describe('pages/index/index 首页', () => {
	let page

	// 每个用例前重新进入首页，用例之间不共享状态
	beforeEach(async () => {
		page = await program.reLaunch('/pages/index/index')
		await page.waitFor(2000)
	})

	// 页头标题、kicker 与统计副标题按设计文案渲染
	it('渲染页头标题与统计副标题', async () => {
		const h1 = await page.$('.v3-h1')
		expect(await h1.text()).toBe('今日推荐')

		const kicker = await page.$('.v3-kicker')
		expect(await kicker.text()).toBe('STAR LIBRARY · HOME')

		const sub = await page.$('.v3-sub')
		const subText = await sub.text()
		expect(subText).toContain('素材')
		expect(subText).toContain('资讯')
	})

	// hero 主视觉区文案渲染
	it('渲染 hero 主视觉文案', async () => {
		const heroTitle = await page.$('.v3-hero-title')
		expect(await heroTitle.text()).toBe('精选素材，一站配齐')

		const heroKicker = await page.$('.v3-hero-kicker')
		expect(await heroKicker.text()).toContain('本周上新')
	})

	// 页面根节点必须挂上 theme-light / theme-dark，验证 themeClass 计算属性有效
	it('页面根节点挂载主题类', async () => {
		const root = await page.$('.v3-page')
		expect(root).toBeTruthy()
		const cls = await root.attribute('class')
		expect(cls).toMatch(/theme-(light|dark)/)
	})

	// 默认「最新」选中，点击「更新」后选中态转移
	it('点击「更新」排序切换选中态', async () => {
		let segTxt = await page.$$('.v3-seg-txt')
		expect(await segTxt[0].text()).toBe('最新')
		expect(await segTxt[1].text()).toBe('更新')
		expect(await segTxt[0].attribute('class')).toContain('v3-seg-txt--on')

		await segTxt[1].tap()
		await page.waitFor(1500)

		segTxt = await page.$$('.v3-seg-txt')
		expect(await segTxt[1].attribute('class')).toContain('v3-seg-txt--on')
		expect(await segTxt[0].attribute('class')).not.toContain('v3-seg-txt--on')
	})

	// 点击「筛选」打开底部弹层，点「完成」关闭
	it('打开并关闭筛选弹层', async () => {
		expect(await page.$('.v3-sheet')).toBeNull()

		const filterBtn = await page.$('.v3-filter-btn')
		await filterBtn.tap()
		await page.waitFor(800)

		const sheetTitle = await page.$('.v3-sheet-title')
		expect(await sheetTitle.text()).toBe('筛选条件')

		const done = await page.$('.v3-sheet-done')
		await done.tap()
		await page.waitFor(800)

		expect(await page.$('.v3-sheet')).toBeNull()
	})

	// 点击搜索条跳转到搜索页
	it('点击搜索条跳转搜索页', async () => {
		const searchbar = await page.$('.v3-searchbar')
		await searchbar.tap()
		await page.waitFor(1500)

		const current = await program.currentPage()
		expect(current.path).toBe('pages/search/index')
	})

	// 点击页头头像切换到「我的」tab
	it('点击头像切换到我的 tab', async () => {
		const avatar = await page.$('.v3-head-avatar')
		await avatar.tap()
		await page.waitFor(1500)

		const current = await program.currentPage()
		expect(current.path).toBe('pages/mine/index')
	})

	// 素材卡片按接口数据渲染，首卡标题非空且序号从 NO.01 开始
	it('渲染素材卡片', async () => {
		const cards = await page.$$('.v3-card')
		expect(cards.length).toBeGreaterThan(0)

		const firstTitle = await (await cards[0].$('.v3-title')).text()
		expect(firstTitle.length).toBeGreaterThan(0)

		const firstIdx = await (await cards[0].$('.v3-meta-idx')).text()
		expect(firstIdx).toBe('NO.01')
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

	// 列表底部展示加载状态文案（数据不足一页时为「没有更多了」）
	it('列表底部展示加载状态', async () => {
		const loadmore = await page.$('.v3-loadmore')
		expect(loadmore).toBeTruthy()
		const text = await loadmore.text()
		expect(text.length).toBeGreaterThan(0)
	})
})
