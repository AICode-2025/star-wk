/**
 * pages/article/index 资讯页自动化测试（H5 Chrome）
 *
 * 覆盖范围（交互优先）：
 * 1. 页头文案与主题类挂载
 * 2. 周报固定入口渲染与跳转
 * 3. 资讯卡渲染、点击进详情
 * 4. 列表底部加载状态
 *
 * 前提：本地后端（127.0.0.1:8899）有已发布资讯数据。
 */
describe('pages/article/index 资讯页', () => {
	let page

	// 每个用例前重新进入资讯页
	beforeEach(async () => {
		page = await program.reLaunch('/pages/article/index')
		await page.waitFor(2000)
	})

	// 页头标题、kicker 与统计副标题按设计文案渲染
	it('渲染页头标题与统计副标题', async () => {
		const h1 = await page.$('.art-h1')
		expect(await h1.text()).toBe('资讯')

		const kicker = await page.$('.art-kicker')
		expect(await kicker.text()).toBe('STAR LIBRARY · NEWS')

		const sub = await page.$('.art-sub')
		expect(await sub.text()).toContain('篇')
	})

	// 页面根节点挂载 theme-light / theme-dark
	it('页面根节点挂载主题类', async () => {
		const root = await page.$('.art-page')
		expect(root).toBeTruthy()
		expect(await root.attribute('class')).toMatch(/theme-(light|dark)/)
	})

	// 顶部周报入口渲染
	it('渲染周报固定入口', async () => {
		const entry = await page.$('.art-weekly-entry')
		expect(entry).toBeTruthy()
		expect(await (await page.$('.art-weekly-title')).text()).toBe('周报聚合')
		expect(await (await page.$('.art-weekly-go-txt')).text()).toBe('全部周报')
	})

	// 点击周报入口跳转周报页
	it('点击周报入口跳转周报页', async () => {
		await (await page.$('.art-weekly-entry')).tap()
		await page.waitFor(2000)

		const current = await program.currentPage()
		expect(current.path).toBe('pages/weekly/index')
	})

	// 资讯卡按接口数据渲染，序号从 NO.01 开始
	it('渲染资讯卡片', async () => {
		const cards = await page.$$('.v3a-card')
		expect(cards.length).toBeGreaterThan(0)

		expect(await (await cards[0].$('.v3a-meta-idx')).text()).toBe('NO.01')
		expect((await (await cards[0].$('.v3a-title')).text()).length).toBeGreaterThan(0)
	})

	// 点击首张资讯卡进入资讯详情页
	it('点击资讯卡进入详情页', async () => {
		const cards = await page.$$('.v3a-card')
		expect(cards.length).toBeGreaterThan(0)

		await cards[0].tap()
		await page.waitFor(2000)
		const current = await program.currentPage()
		expect(current.path).toBe('pages/article/detail')
	})

	// 列表底部展示加载状态文案
	it('列表底部展示加载状态', async () => {
		const loadmore = await page.$('.art-loadmore')
		expect(loadmore).toBeTruthy()
		expect((await loadmore.text()).length).toBeGreaterThan(0)
	})
})
