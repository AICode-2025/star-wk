'use strict';

/* ============================================================
   星辰微库 · v2「效率索引」原型
   纯前端模拟数据 + 交互，无外部依赖。原型演示，非真实支付。
   ============================================================ */

const CATEGORIES = ['全部', '信息差', '项目拆解', '源码', '电子资料', '会员专区'];

const ITEMS = [
  {
    id: 'd01', title: '小红书家居号 0→1 冷启动：7 个被忽略的信息差',
    cat: '信息差', tier: 'free', author: '林见野', source: '微库策展',
    updated: '2026-12-14', tags: ['冷启动', '选题', '小红书'],
    summary: '同一个赛道，为什么有人三条笔记起号，有人发满 30 条仍没有推荐？拆解选题来源、发布时间、评论区截流与图文混排的 7 个细节，附 3 个可直接复用的选题模板。',
    outline: ['7 个信息差的完整拆解与验证方式', '3 个可直接套用的选题模板', '发布时间与评论区运营的对照表'],
    reads: 18420
  },
  {
    id: 'd02', title: '抖音本地生活团购达人 SOP（2026 实操版）',
    cat: '项目拆解', tier: 'member', author: '陈屿', source: '项目组',
    updated: '2026-12-12', tags: ['本地生活', 'SOP', '佣金'],
    summary: '从选城市、选品、探店拍摄到团购佣金结算，全流程 12 步 SOP，含商家谈判话术与避坑清单，适合 0 基础想切入本地生活的人。',
    outline: ['12 步本地生活 SOP 全流程', '商家谈判话术与报价区间', '常见限流与违规避坑清单'],
    reads: 12680
  },
  {
    id: 'd03', title: 'AI 简历筛选器：uni-app x 前端完整源码包',
    cat: '源码', tier: 'single', price: 39, author: 'ZWXC 开源组', source: '开源组',
    updated: '2026-12-11', tags: ['uni-app x', 'Vue', '源码'],
    summary: '一套可直接跑通的 uni-app x 简历筛选前端工程，含表单、标签匹配、结果排序与本地缓存，注释完整，适合二次改造做垂直招聘工具。',
    outline: ['完整前端源码与目录说明', '表单校验与标签匹配逻辑注释', '本地缓存与结果排序实现'],
    reads: 9640
  },
  {
    id: 'd04', title: '私域运营资料合集：128 份 SOP 与话术模板',
    cat: '电子资料', tier: 'member', author: '微库资料组', source: '资料组',
    updated: '2026-12-10', tags: ['私域', 'SOP', '模板'],
    summary: '覆盖企微加粉、社群分层、朋友圈剧本、复购召回四大模块，共 128 份可直接套用的文档，按行业标注了适用场景。',
    outline: ['128 份文档的目录索引', '四大模块的 SOP 与话术', '按行业标注的适用场景'],
    reads: 15210
  },
  {
    id: 'd05', title: '独立站选品信息差：30 个低竞争类目清单',
    cat: '信息差', tier: 'member', author: '周恺', source: '跨境小组',
    updated: '2026-12-09', tags: ['独立站', '选品', '跨境'],
    summary: '基于 2026 年平台搜索与广告数据整理的低竞争类目清单，标注毛利区间、物流难度与侵权风险，适合小团队快速试品。',
    outline: ['30 个低竞争类目清单', '毛利区间与物流难度标注', '侵权风险提示与规避建议'],
    reads: 8870
  },
  {
    id: 'd06', title: '从 0 拆解一个知识付费小程序：成本、链路与踩坑',
    cat: '项目拆解', tier: 'free', author: '苏木', source: '项目组',
    updated: '2026-12-08', tags: ['知识付费', '复盘', '成本'],
    summary: '真实项目复盘：开发成本 1.8 万、上线 3 个月回本，完整拆解课程上架、分销、支付与售后链路，附成本明细表。',
    outline: ['完整成本明细表', '课程上架到分销的链路图', '3 个真实踩坑与解决方案'],
    reads: 20130
  },
  {
    id: 'd07', title: 'ThinkPHP 6 + uni-app 后台管理模板',
    cat: '源码', tier: 'single', price: 59, author: 'ZWXC 开源组', source: '开源组',
    updated: '2026-12-07', tags: ['ThinkPHP', 'JWT', '模板'],
    summary: '前后端一体的后台管理模板，含 RBAC 权限、JWT 登录、文件上传与数据看板，接口文档齐全，可快速改造成自己的项目底座。',
    outline: ['RBAC 权限与 JWT 登录实现', '文件上传与数据看板示例', '接口文档与部署说明'],
    reads: 7330
  },
  {
    id: 'd08', title: 'Midjourney 商业级提示词手册',
    cat: '电子资料', tier: 'free', author: '阿澈', source: '微库策展',
    updated: '2026-12-06', tags: ['AI 绘图', '提示词', '电商'],
    summary: '按电商主图、人像、场景三类整理的提示词结构与参数组合，附 40 组可直接复制的示例，说明常见翻车原因。',
    outline: ['三类场景的提示词结构', '40 组可复制示例', '常见翻车原因与修正'],
    reads: 16890
  },
  {
    id: 'd09', title: '会员专区：每月 30+ 份实操资料持续更新',
    cat: '会员专区', tier: 'member', author: '微库会员组', source: '会员组',
    updated: '2026-12-05', tags: ['会员', '持续更新', '合集'],
    summary: '会员专区每月更新不少于 30 份经过筛选的实操资料，覆盖副业项目、工具源码与行业信息差，支持按主题检索与打包下载。',
    outline: ['每月不少于 30 份新资料', '按主题检索与打包下载', '会员专属答疑与需求提交'],
    reads: 11020
  },
  {
    id: 'd10', title: '探店账号投放报价与议价话术',
    cat: '信息差', tier: 'single', price: 19, author: '陈屿', source: '项目组',
    updated: '2026-12-04', tags: ['探店', '报价', '话术'],
    summary: '不同粉丝量级的探店账号报价区间、常见压价套路与应对话术，附一份可直接发给商家的报价单模板。',
    outline: ['各粉丝量级报价区间', '压价套路与应对话术', '可直接使用的报价单模板'],
    reads: 6410
  },
  {
    id: 'd11', title: '闲鱼无货源店群：从起盘到稳定出单全流程',
    cat: '项目拆解', tier: 'member', author: '何一', source: '项目组',
    updated: '2026-12-03', tags: ['闲鱼', '无货源', '店群'],
    summary: '选品、上架、客服话术、发货与售后处理全流程拆解，标注了平台风控边界与实测有效的降权应对方式。',
    outline: ['从选品到出单的完整流程', '客服与售后话术模板', '风控边界与降权应对'],
    reads: 13480
  },
  {
    id: 'd12', title: '微信小程序流量主变现源码示例',
    cat: '源码', tier: 'free', author: 'ZWXC 开源组', source: '开源组',
    updated: '2026-12-02', tags: ['小程序', '流量主', '示例'],
    summary: '一个演示激励视频与插屏广告接入的最小示例工程，含广告位配置、频次控制与收益埋点，适合学习变现链路。',
    outline: ['激励视频与插屏接入示例', '广告位配置与频次控制', '收益埋点与数据查看'],
    reads: 9120
  },
  {
    id: 'd13', title: '副业项目立项评估表（Excel 模板）',
    cat: '电子资料', tier: 'free', author: '微库资料组', source: '资料组',
    updated: '2026-12-01', tags: ['副业', '评估', '模板'],
    summary: '用 12 个维度给副业项目打分：启动成本、回本周期、可复制性、政策风险等，附评分说明与两个填写示例。',
    outline: ['12 个评估维度与权重', '评分说明与填写示例', '可直接编辑的 Excel 模板'],
    reads: 10530
  },
  {
    id: 'd14', title: '会员专区：一手信息差快报',
    cat: '会员专区', tier: 'member', author: '微库会员组', source: '会员组',
    updated: '2026-11-30', tags: ['会员', '信息差', '快报'],
    summary: '只对会员开放的信息差快报，每周三次更新平台规则变化、流量红利与工具动态，每条都标注来源与验证方式。',
    outline: ['每周三次信息差更新', '平台规则变化与红利提示', '每条标注来源与验证方式'],
    reads: 7880
  }
];

const PLANS = [
  { id: 'monthly', name: '月度会员', price: 29, unit: '月', avg: '¥29 / 月', note: '先试一个月，到期不自动续', tag: '' },
  { id: 'quarterly', name: '季度会员', price: 69, unit: '季', avg: '约 ¥23 / 月', note: '多数人选择的档位', tag: '推荐' },
  { id: 'yearly', name: '年度会员', price: 199, unit: '年', avg: '约 ¥16.6 / 月', note: '长期看资料更划算', tag: '最省' }
];

const BENEFITS = [
  '全站资料无限次查看，含会员专区',
  '每月新增 30+ 份实操资料',
  '单篇付费内容会员期内免费',
  '资料打包下载与更新提醒',
  '会员专属提问与需求提交',
  '新资料上线优先推送'
];

const FEATURE_MATRIX = [
  { name: '免费资料', values: ['✓', '✓', '✓'] },
  { name: '会员专区', values: ['✓', '✓', '✓'] },
  { name: '单篇资料', values: ['✓', '✓', '✓'] },
  { name: '打包下载', values: ['—', '✓', '✓'] },
  { name: '更新提醒', values: ['—', '✓', '✓'] },
  { name: '需求提交', values: ['—', '—', '✓'] }
];

const CAT_TEXT = {
  '信息差': '信息差类资料的价值不在结论，而在验证路径。文中的每个判断都给出了可核对的来源与时间点，建议先小成本试一次，再决定是否加码。',
  '项目拆解': '拆解类资料按「立项判断—执行步骤—成本与风险—复盘指标」组织，你可以直接对照自己的资源情况，删掉不适用的步骤后再落地。',
  '源码': '源码类资料附带目录说明与关键逻辑注释，建议先跑通示例，再按自己的业务字段做替换；涉及第三方服务的位置已标注需要自行申请。',
  '电子资料': '资料包内的文档按主题分文件夹存放，文件名带版本号，便于对照更新；表格类模板保留公式，可直接改字段使用。',
  '会员专区': '会员专区的内容会持续追加，同一主题下的旧版本不会被删除，方便你对照规则变化前后的差异。'
};

const TIER_LABEL = { all: '全部权限', free: '免费', member: '会员', single: '单篇' };
const SORTS = [{ id: 'latest', label: '最新更新' }, { id: 'hot', label: '热度优先' }];

const state = {
  route: 'home', detailId: null,
  cat: '全部', q: '', tier: 'all', sort: 'latest',
  favorites: new Set(), purchases: new Set(),
  member: null, user: null,
  planId: 'quarterly',
  pay: null,
  filterOpen: false
};

const ICONS = {
  search: '<circle cx="11" cy="11" r="7"/><path d="M20.5 20.5 16 16"/>',
  heart: '<path d="M12 20.3S4.8 15.8 4.8 10.6A4.2 4.2 0 0 1 12 7.5a4.2 4.2 0 0 1 7.2 3.1c0 5.2-7.2 9.7-7.2 9.7Z"/>',
  home: '<path d="M4 10.6 12 4l8 6.6"/><path d="M6.2 9.4V20h11.6V9.4"/>',
  grid: '<rect x="4" y="4" width="7" height="7" rx="1.4"/><rect x="13" y="4" width="7" height="7" rx="1.4"/><rect x="4" y="13" width="7" height="7" rx="1.4"/><rect x="13" y="13" width="7" height="7" rx="1.4"/>',
  crown: '<path d="M3.8 18h16.4"/><path d="M4.6 16 3 7.6l5 3.2L12 4.6l4 6.2 5-3.2L19.4 16Z"/>',
  user: '<circle cx="12" cy="8" r="3.6"/><path d="M5 20c.8-4 3.6-5.7 7-5.7s6.2 1.7 7 5.7"/>',
  back: '<path d="M15 5l-7 7 7 7"/>',
  lock: '<rect x="5" y="10" width="14" height="10" rx="2"/><path d="M8.2 10V7.8a3.8 3.8 0 0 1 7.6 0V10"/>',
  check: '<path d="M5 12.6 10 17.5 19 7"/>',
  clock: '<circle cx="12" cy="12" r="8"/><path d="M12 8v4.4l3 1.8"/>',
  x: '<path d="M6 6l12 12M18 6 6 18"/>',
  spark: '<path d="M12 3v4.5M12 16.5V21M3 12h4.5M16.5 12H21"/><path d="m6.4 6.4 2.8 2.8M14.8 14.8l2.8 2.8M17.6 6.4l-2.8 2.8M9.2 14.8l-2.8 2.8"/>',
  layers: '<path d="m12 4 8 4.2-8 4.2-8-4.2Z"/><path d="m4.6 12.4 7.4 3.9 7.4-3.9"/><path d="m4.6 16.2 7.4 3.9 7.4-3.9"/>',
  code: '<path d="m9 7-5 5 5 5"/><path d="m15 7 5 5-5 5"/>',
  doc: '<path d="M6 3.5h8l4 4V20.5H6Z"/><path d="M14 3.5v4h4"/><path d="M9 12h6M9 15.5h6"/>',
  arrow: '<path d="M4.5 12h14"/><path d="m13.5 6 6 6-6 6"/>',
  filter: '<path d="M4 6h16M7 12h10M10 18h4"/>',
  download: '<path d="M12 4v10"/><path d="m7.5 10 4.5 4.5L16.5 10"/><path d="M5 19.5h14"/>',
  chart: '<path d="M4 20h16"/><path d="M7 16V9M12 16V5M17 16v-4"/>'
};

const $ = (s) => document.querySelector(s);
const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const num = (n) => n.toLocaleString('en-US');

function icon(name, size = 20, cls = '') {
  return `<svg class="ico ${cls}" width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${ICONS[name] || ''}</svg>`;
}

function catKey(cat) {
  return { '信息差': 'info', '项目拆解': 'project', '源码': 'code', '电子资料': 'doc', '会员专区': 'vip' }[cat] || 'info';
}
function catIcon(cat) {
  return { '信息差': 'spark', '项目拆解': 'layers', '源码': 'code', '电子资料': 'doc', '会员专区': 'crown' }[cat] || 'doc';
}
function formatOf(it) {
  if (it.cat === '源码') return 'ZIP 源码包';
  if (it.cat === '电子资料') return 'PDF / 表格附件';
  return '在线图文 + 附件';
}
function readMinutes(it) { return Math.max(5, it.outline.length * 3 + 2); }
function docCode(it) { return 'WK-' + it.id.slice(1) + '0'; }

function tierBadge(it) {
  if (it.tier === 'free') return '<span class="tier tier-free">免费</span>';
  if (it.tier === 'member') return '<span class="tier tier-member">会员</span>';
  return `<span class="tier tier-single">单篇 ¥${it.price}</span>`;
}

function thumbHTML(it) {
  return `<span class="thumb thumb-${catKey(it.cat)}" aria-hidden="true">${icon(catIcon(it.cat), 18)}</span>`;
}

function visibleItems() {
  const q = state.q.trim().toLowerCase();
  let list = ITEMS.filter((it) => {
    if (state.cat !== '全部' && it.cat !== state.cat) return false;
    if (state.tier !== 'all' && it.tier !== state.tier) return false;
    if (!q) return true;
    return (it.title + it.summary + it.author + it.cat + ' ' + it.tags.join(' ')).toLowerCase().includes(q);
  });
  list = list.slice().sort((a, b) => state.sort === 'hot' ? b.reads - a.reads : (a.updated < b.updated ? 1 : -1));
  return list;
}

function counts() {
  return {
    total: ITEMS.length,
    free: ITEMS.filter((i) => i.tier === 'free').length,
    member: ITEMS.filter((i) => i.tier === 'member').length,
    single: ITEMS.filter((i) => i.tier === 'single').length
  };
}

function canAccess(it) {
  if (it.tier === 'free') return true;
  if (state.member) return true;
  if (it.tier === 'single' && state.purchases.has(it.id)) return true;
  return false;
}

function chipsHTML() {
  return CATEGORIES.map((c) => {
    const n = c === '全部' ? ITEMS.length : ITEMS.filter((i) => i.cat === c).length;
    return `<button type="button" class="chip ${state.cat === c ? 'is-active' : ''}" data-action="chip" data-cat="${c}" aria-pressed="${state.cat === c}">${c}<span class="chip-n">${n}</span></button>`;
  }).join('');
}

function statHTML() {
  const c = counts();
  return `<span class="mono">${visibleItems().length}</span> 条结果<span class="stat-sep">·</span><span class="mono">共 ${c.total}</span> 条<span class="stat-sep">·</span>免费 ${c.free} / 会员 ${c.member} / 单篇 ${c.single}`;
}

function rowHTML(it, idx) {
  const fav = state.favorites.has(it.id);
  return `<article class="row" data-action="open-item" data-id="${it.id}" tabindex="0" role="button" aria-label="查看《${esc(it.title)}》">
    <span class="row-idx mono">${String(idx + 1).padStart(2, '0')}</span>
    ${thumbHTML(it)}
    <span class="row-main">
      <span class="row-title">${it.title}</span>
      <span class="row-meta"><span>${it.author}</span><span class="sep">/</span><span class="mono">${it.updated}</span><span class="sep">/</span><span class="row-tag">#${it.tags[0]}</span></span>
    </span>
    <span class="row-side">
      ${tierBadge(it)}
      <span class="row-reads mono">${num(it.reads)} 次</span>
    </span>
    <button type="button" class="row-fav ${fav ? 'is-on' : ''}" data-action="fav" data-id="${it.id}" aria-label="收藏" aria-pressed="${fav}">${icon('heart', 15)}</button>
  </article>`;
}

function listHTML() {
  const list = visibleItems();
  if (!list.length) {
    return `<div class="empty">
      <div class="empty-ic">${icon('search', 20)}</div>
      <h3>没有匹配的资料</h3>
      <p>当前条件：分类「${state.cat}」/ 权限「${TIER_LABEL[state.tier]}」${state.q ? ` / 关键词「${esc(state.q)}」` : ''}。可重置后再试。</p>
      <button type="button" class="btn btn-ghost btn-sm" data-action="reset-filter">重置筛选</button>
    </div>`;
  }
  return `<div class="list-head mono"><span>编号</span><span>资料</span><span>权限 / 热度</span><span></span></div>
    <div class="rows">${list.map((it, i) => rowHTML(it, i)).join('')}</div>
    <div class="list-foot mono">显示 ${list.length} / ${ITEMS.length} 条 · 模拟数据</div>`;
}

function filterGroupsHTML() {
  const c = counts();
  const tierCounts = { all: ITEMS.length, free: c.free, member: c.member, single: c.single };
  return `<div class="filter-groups">
    <section class="filter-group">
      <h3 class="filter-title mono">分类</h3>
      ${CATEGORIES.map((cat) => `<button type="button" class="filter-item ${state.cat === cat ? 'is-active' : ''}" data-action="filter-cat" data-cat="${cat}">
        <span>${cat}</span><span class="mono">${cat === '全部' ? ITEMS.length : ITEMS.filter((i) => i.cat === cat).length}</span>
      </button>`).join('')}
    </section>
    <section class="filter-group">
      <h3 class="filter-title mono">权限</h3>
      ${Object.keys(TIER_LABEL).map((t) => `<button type="button" class="filter-item ${state.tier === t ? 'is-active' : ''}" data-action="filter-tier" data-tier="${t}">
        <span>${TIER_LABEL[t]}</span><span class="mono">${tierCounts[t]}</span>
      </button>`).join('')}
    </section>
    <section class="filter-group">
      <h3 class="filter-title mono">排序</h3>
      ${SORTS.map((s) => `<button type="button" class="filter-item ${state.sort === s.id ? 'is-active' : ''}" data-action="filter-sort" data-sort="${s.id}">
        <span>${s.label}</span><span class="mono">${s.id === 'latest' ? '↓' : '↑'}</span>
      </button>`).join('')}
    </section>
  </div>`;
}

function appbarHTML() {
  return `<header class="topbar">
    <div class="topbar-inner">
      <div class="brand">
        <span class="brand-mark">${icon('grid', 17)}</span>
        <span class="brand-text">星辰微库</span>
        <span class="brand-sub mono">资料索引</span>
      </div>
      <button type="button" class="icon-btn" data-action="nav" data-route="mine" aria-label="我的">${icon('user', 19)}</button>
    </div>
    <div class="search-row">
      <div class="searchbar">
        ${icon('search', 17)}
        <input class="search-input" id="search" type="search" value="${esc(state.q)}" placeholder="搜索标题、作者或标签，例如：源码" aria-label="搜索资料" autocomplete="off">
        <button type="button" class="search-clear" data-action="clear-search" aria-label="清空">${icon('x', 14)}</button>
      </div>
      <button type="button" class="filter-toggle" data-action="open-filter" aria-label="筛选">${icon('filter', 16)}<span>筛选</span><span class="mono filter-count">${state.cat !== '全部' || state.tier !== 'all' ? '·' + (state.cat !== '全部' ? 1 : 0) + (state.tier !== 'all' ? 1 : 0) : ''}</span></button>
    </div>
  </header>`;
}

function tabbarHTML() {
  const r = state.route;
  const tab = (route, label, ic) => `<button type="button" class="tab ${r === route ? 'is-active' : ''}" data-action="nav" data-route="${route}" aria-current="${r === route ? 'page' : 'false'}">${icon(ic, 20)}<span>${label}</span></button>`;
  return `<nav class="tabbar" aria-label="主导航"><div class="tabbar-inner">
    ${tab('home', '首页', 'home')}${tab('category', '分类', 'grid')}${tab('membership', '会员', 'crown')}${tab('mine', '我的', 'user')}
  </div></nav>`;
}

/* ---------------- 列表页 ---------------- */
function listPageHTML(title, kicker) {
  return `${appbarHTML()}
  <main class="wrap">
    <div class="layout">
      <aside class="sidebar" aria-label="筛选">
        <div class="sidebar-head mono">FILTER <span>/ 筛选</span></div>
        ${filterGroupsHTML()}
        <button type="button" class="btn btn-ghost btn-sm sidebar-reset" data-action="reset-filter">重置全部条件</button>
      </aside>
      <section class="content">
        <div class="page-title-row">
          <div>
            <span class="kicker mono">${kicker}</span>
            <h1 class="page-title">${title}</h1>
          </div>
          <div class="sort-seg" role="group" aria-label="排序">
            ${SORTS.map((s) => `<button type="button" class="seg ${state.sort === s.id ? 'is-active' : ''}" data-action="filter-sort" data-sort="${s.id}" aria-pressed="${state.sort === s.id}">${s.label}</button>`).join('')}
          </div>
        </div>
        <div class="chips" data-region="chips">${chipsHTML()}</div>
        <div class="toolbar">
          <span class="toolbar-stat" data-region="count">${statHTML()}</span>
          <button type="button" class="text-btn" data-action="reset-filter">重置</button>
        </div>
        <div class="list-panel" data-region="list">${listHTML()}</div>
      </section>
    </div>
  </main>
  ${tabbarHTML()}`;
}

function homeHTML() { return listPageHTML('资料索引', 'INDEX / 全部资料'); }
function categoryHTML() { return listPageHTML(state.cat === '全部' ? '全部分类' : state.cat, 'INDEX / 按分类检索'); }

/* ---------------- 详情 ---------------- */
function paragraphs(it) {
  return [
    `这份资料围绕「${it.title}」整理，作者 ${it.author}，最近一次更新在 ${it.updated}。内容来自实际执行过程中的记录，删掉了无法复现的偶然因素。`,
    `涉及 ${it.tags.join('、')} 的部分都配了具体场景；如果平台规则有变化，请以官方最新说明为准，并在实操前自行复核一遍。`,
    CAT_TEXT[it.cat]
  ];
}

function fullContentHTML(it) {
  return `<section class="block">
    <div class="block-head"><span class="mono block-idx">03</span><h2>正文</h2></div>
    ${paragraphs(it).map((p) => `<p class="body-p">${p}</p>`).join('')}
    <p class="body-p">执行时建议先按最小可行路径跑一遍，把资料里的步骤压缩成 3 天内能完成的任务，记录耗时与卡点；第二遍再补工具和模板，避免一开始就陷入准备。</p>
    <div class="file-strip">
      <span class="file-ic">${icon('doc', 18)}</span>
      <span class="file-main"><strong>${it.cat === '源码' ? '资料源码包' : '资料文档包'}</strong><em class="mono">${formatOf(it)} · 原型演示不提供真实下载</em></span>
      <button type="button" class="btn btn-ghost btn-sm" data-action="fake-download">获取</button>
    </div>
  </section>`;
}

function paywallHTML(it) {
  const isSingle = it.tier === 'single';
  return `<section class="restricted">
    <div class="restricted-head">${icon('lock', 16)}<span>正文受权限保护 · ${isSingle ? `单篇 ¥${it.price}` : '会员专属'}</span></div>
    <div class="restricted-lines" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i></div>
    <div class="unlock-box">
      <div class="unlock-price">
        <span class="mono">${isSingle ? 'SINGLE' : 'MEMBER'}</span>
        <strong>${isSingle ? `¥${it.price}` : '会员免费'}</strong>
        <em>${isSingle ? '单篇永久查看' : '开通后全站可看'}</em>
      </div>
      <div class="unlock-actions">
        <button type="button" class="btn btn-primary" data-action="open-pay" data-id="${it.id}" data-mode="plan">${isSingle ? '开通会员' : '开通会员解锁'}</button>
        ${isSingle ? `<button type="button" class="btn btn-ghost" data-action="open-pay" data-id="${it.id}" data-mode="single">单篇购买 ¥${it.price}</button>` : ''}
      </div>
    </div>
    <p class="proto-note">${icon('spark', 12)} 原型演示，非真实支付</p>
  </section>`;
}

function detailHTML() {
  const it = ITEMS.find((i) => i.id === state.detailId) || ITEMS[0];
  const unlocked = canAccess(it);
  const fav = state.favorites.has(it.id);
  return `<header class="detail-bar">
    <button type="button" class="icon-btn" data-action="back" aria-label="返回">${icon('back', 19)}</button>
    <span class="detail-bar-title mono">DOC / ${docCode(it)}</span>
    <button type="button" class="icon-btn ${fav ? 'is-on' : ''}" data-action="fav" data-id="${it.id}" aria-label="收藏" aria-pressed="${fav}">${icon('heart', 19)}</button>
  </header>
  <main class="wrap detail-wrap">
    <div class="doc-head">
      <div class="doc-badges">${tierBadge(it)}<span class="doc-cat">${it.cat}</span><span class="doc-read mono">${num(it.reads)} 次查看</span></div>
      <h1>${it.title}</h1>
      <div class="doc-sub"><span>${it.author}</span><span class="sep">/</span><span>${it.source}</span><span class="sep">/</span><span class="mono">更新 ${it.updated}</span></div>
    </div>

    <dl class="meta-table">
      <div><dt>作者</dt><dd>${it.author}</dd></div>
      <div><dt>来源</dt><dd>${it.source}</dd></div>
      <div><dt>更新时间</dt><dd class="mono">${it.updated}</dd></div>
      <div><dt>权限</dt><dd>${it.tier === 'free' ? '免费' : it.tier === 'member' ? '会员' : `单篇 ¥${it.price}`}</dd></div>
      <div><dt>格式</dt><dd>${formatOf(it)}</dd></div>
      <div><dt>阅读时长</dt><dd class="mono">${readMinutes(it)} min</dd></div>
    </dl>

    <p class="summary-box">${it.summary}</p>
    <div class="tags">${it.tags.map((t) => `<span class="tag mono">#${t}</span>`).join('')}</div>

    <section class="block">
      <div class="block-head"><span class="mono block-idx">01</span><h2>你将获得</h2></div>
      <ul class="takeaways">${it.outline.map((o) => `<li>${icon('check', 13)}<span>${o}</span></li>`).join('')}</ul>
    </section>

    <section class="block">
      <div class="block-head"><span class="mono block-idx">02</span><h2>摘要</h2></div>
      ${paragraphs(it).slice(0, 2).map((p) => `<p class="body-p">${p}</p>`).join('')}
    </section>

    ${unlocked ? fullContentHTML(it) : paywallHTML(it)}
    <p class="detail-foot mono">星辰微库 · 资料由作者授权整理 · 原型演示</p>
  </main>`;
}

/* ---------------- 会员 ---------------- */
function membershipHTML() {
  const plan = PLANS.find((p) => p.id === state.planId) || PLANS[1];
  return `${appbarHTML()}
  <main class="wrap">
    <div class="page-title-row page-title-row-tight">
      <div><span class="kicker mono">MEMBERSHIP / 会员</span><h1 class="page-title">会员方案与权益</h1></div>
      <span class="mono plan-code">PLAN-03</span>
    </div>
    <p class="page-desc">免费资料直接读；会员专区和单篇资料靠会员权益解锁。三个档位权益一致，仅计费周期不同。</p>

    ${state.member ? `<div class="status-strip">
      <span class="status-dot" aria-hidden="true"></span>
      <div><strong>${state.member.name}</strong><em>有效期至 ${state.member.expiry} · 全站资料可看</em></div>
      <span class="mono status-badge">ACTIVE</span>
    </div>` : ''}

    <div class="plan-grid">
      ${PLANS.map((p) => `<button type="button" class="plan-card ${state.planId === p.id ? 'is-active' : ''}" data-action="pick-plan" data-plan="${p.id}" role="radio" aria-checked="${state.planId === p.id}">
        <span class="plan-top"><span class="plan-name">${p.name}</span>${p.tag ? `<span class="plan-tag mono">${p.tag}</span>` : ''}</span>
        <span class="plan-price mono">¥${p.price}<em>/${p.unit}</em></span>
        <span class="plan-avg">${p.avg}</span>
        <span class="plan-note">${p.note}</span>
        <span class="plan-check" aria-hidden="true">${icon('check', 12)}</span>
      </button>`).join('')}
    </div>

    <div class="member-cta">
      <div class="cta-left"><span class="mono">应付</span><strong class="mono">¥${plan.price}</strong><em>${plan.name} · 到期不自动续费</em></div>
      <button type="button" class="btn btn-primary" data-action="member-cta">${state.member ? '续费' : '开通'} · 模拟支付</button>
    </div>
    <p class="proto-note">${icon('spark', 12)} 原型演示，非真实支付 · 不会产生任何扣款</p>

    <section class="block">
      <div class="block-head"><span class="mono block-idx">01</span><h2>权益对照</h2></div>
      <div class="matrix-wrap">
        <table class="matrix">
          <thead><tr><th>权益</th>${PLANS.map((p) => `<th class="mono">${p.unit}</th>`).join('')}</tr></thead>
          <tbody>
            <tr><td>价格</td>${PLANS.map((p) => `<td class="mono">¥${p.price}</td>`).join('')}</tr>
            <tr><td>月均</td>${PLANS.map((p) => `<td class="mono">${p.avg.replace('约 ', '')}</td>`).join('')}</tr>
            ${FEATURE_MATRIX.map((f) => `<tr><td>${f.name}</td>${f.values.map((v) => `<td class="mono ${v === '✓' ? 'yes' : 'no'}">${v}</td>`).join('')}</tr>`).join('')}
          </tbody>
        </table>
      </div>
      <ul class="benefit-list">${BENEFITS.map((b) => `<li>${icon('check', 12)}${b}</li>`).join('')}</ul>
    </section>

    <section class="block">
      <div class="block-head"><span class="mono block-idx">02</span><h2>说明</h2></div>
      <div class="notes">
        <p><b>开通后立即生效</b>：会员期内全站资料（含会员专区）均可查看，单篇内容不再单独计费。</p>
        <p><b>到期处理</b>：到期后恢复为免费用户，已单独购买的单篇资料仍可查看，收藏不受影响。</p>
        <p><b>关于本页</b>：所有价格与支付均为原型模拟，不涉及真实交易。</p>
      </div>
    </section>
  </main>
  ${tabbarHTML()}`;
}

/* ---------------- 我的 ---------------- */
function compactRow(it) {
  return `<button type="button" class="compact-row" data-action="open-item" data-id="${it.id}">
    ${thumbHTML(it)}
    <span class="compact-main"><strong>${it.title}</strong><em>${it.cat} · ${it.author} · <span class="mono">${it.updated}</span></em></span>
    ${tierBadge(it)}
    ${icon('arrow', 14)}
  </button>`;
}

function mineHTML() {
  const favs = ITEMS.filter((i) => state.favorites.has(i.id));
  const buys = ITEMS.filter((i) => state.purchases.has(i.id));
  return `${appbarHTML()}
  <main class="wrap">
    <div class="page-title-row page-title-row-tight">
      <div><span class="kicker mono">ACCOUNT / 账户</span><h1 class="page-title">我的</h1></div>
      <span class="mono plan-code">ID-2049</span>
    </div>

    <div class="account-card">
      <span class="account-avatar">${state.user ? state.user.name.slice(0, 1) : icon('user', 20)}</span>
      <div class="account-main">
        <strong>${state.user ? state.user.name : '未登录'}</strong>
        <em class="mono">${state.user ? 'SIMULATED ACCOUNT · 加入 ' + state.user.joined : '登录后可同步收藏与已购'}</em>
      </div>
      ${state.user
        ? `<button type="button" class="btn btn-ghost btn-sm" data-action="logout">退出</button>`
        : `<button type="button" class="btn btn-primary btn-sm" data-action="login">模拟登录</button>`}
    </div>

    <div class="status-card">
      <div class="status-card-main">
        <span class="mono status-card-kicker">MEMBERSHIP</span>
        <strong>${state.member ? state.member.name : '未开通会员'}</strong>
        <em>${state.member ? `有效期至 ${state.member.expiry}，全站资料可看` : '会员专区和单篇资料需开通后查看'}</em>
      </div>
      <button type="button" class="btn btn-ghost btn-sm" data-action="nav" data-route="membership">${state.member ? '查看权益' : '去开通'}</button>
    </div>

    <div class="stat-grid">
      <div><strong class="mono">${favs.length}</strong><span>收藏</span></div>
      <div><strong class="mono">${buys.length}</strong><span>已购单篇</span></div>
      <div><strong class="mono">${state.member ? 'ACTIVE' : '—'}</strong><span>会员状态</span></div>
    </div>

    <section class="block">
      <div class="block-head"><span class="mono block-idx">01</span><h2>我的收藏</h2><span class="block-count mono">${favs.length} 条</span></div>
      ${favs.length ? `<div class="compact-list">${favs.map(compactRow).join('')}</div>` : `<div class="empty empty-sm"><p>还没有收藏。点击列表右侧的心形即可加入。</p></div>`}
    </section>

    <section class="block">
      <div class="block-head"><span class="mono block-idx">02</span><h2>已购单篇</h2><span class="block-count mono">${buys.length} 条</span></div>
      ${buys.length ? `<div class="compact-list">${buys.map(compactRow).join('')}</div>` : `<div class="empty empty-sm"><p>暂无单独购买记录。会员可直接查看全站资料。</p></div>`}
    </section>
    <p class="detail-foot mono">星辰微库 · 原型演示 · 数据均为模拟</p>
  </main>
  ${tabbarHTML()}`;
}

/* ---------------- 弹窗 ---------------- */
function planOptionsHTML(selectedId) {
  return `<div class="plan-options" role="radiogroup" aria-label="会员计划">
    ${PLANS.map((p) => `<button type="button" class="plan-opt ${p.id === selectedId ? 'is-active' : ''}" data-action="pick-plan" data-plan="${p.id}" role="radio" aria-checked="${p.id === selectedId}">
      <span class="radio" aria-hidden="true"></span>
      <span class="opt-main"><span class="opt-name">${p.name}${p.tag ? `<em class="mono">${p.tag}</em>` : ''}</span><span class="opt-note">${p.note} · ${p.avg}</span></span>
      <span class="opt-price mono">¥${p.price}<em>/${p.unit}</em></span>
    </button>`).join('')}
  </div>`;
}

function filterSheetHTML() {
  return `<div class="modal-backdrop" data-action="close-filter"></div>
  <div class="sheet filter-sheet" role="dialog" aria-modal="true" aria-label="筛选与排序">
    <div class="sheet-head">
      <div><span class="kicker mono">FILTER</span><h2>筛选与排序</h2></div>
      <button type="button" class="icon-btn" data-action="close-filter" aria-label="关闭">${icon('x', 18)}</button>
    </div>
    ${filterGroupsHTML()}
    <div class="sheet-foot">
      <button type="button" class="btn btn-primary btn-block" data-action="close-filter">查看 ${visibleItems().length} 条结果</button>
    </div>
  </div>`;
}

function renderOverlay() {
  const ov = $('#overlay');
  if (state.pay) {
    const p = state.pay;
    const it = p.itemId ? ITEMS.find((i) => i.id === p.itemId) : null;
    const plan = PLANS.find((x) => x.id === p.planId) || PLANS[1];
    const single = p.mode === 'single' && it;
    ov.classList.add('is-open');
    document.body.classList.add('no-scroll');
    if (p.phase === 'done') {
      ov.innerHTML = `<div class="modal-backdrop"></div>
        <div class="sheet sheet-done" role="dialog" aria-modal="true" aria-label="解锁成功">
          <div class="done-ic">${icon('check', 24)}</div>
          <h2>${single ? '单篇已解锁' : '会员已开通'}</h2>
          <p>${single ? `《${esc(it.title)}》现在可以完整阅读。` : `已模拟开通${esc(plan.name)}，全站资料已解锁，有效期至 ${state.member ? state.member.expiry : '—'}。`}</p>
          <button type="button" class="btn btn-primary btn-block" data-action="close-pay">开始阅读</button>
          <p class="proto-note">原型演示，未发生真实扣款</p>
        </div>`;
      return;
    }
    ov.innerHTML = `<div class="modal-backdrop" data-action="close-pay"></div>
      <div class="sheet" role="dialog" aria-modal="true" aria-labelledby="sheet-title">
        <div class="sheet-grab" aria-hidden="true"></div>
        <div class="sheet-head">
          <div><span class="kicker mono">${single ? 'SINGLE PURCHASE' : 'MEMBERSHIP'}</span>
            <h2 id="sheet-title">${it ? esc(it.title) : '选择会员计划'}</h2></div>
          <button type="button" class="icon-btn" data-action="close-pay" aria-label="关闭">${icon('x', 18)}</button>
        </div>
        ${single ? `<div class="buy-box">
          <div class="buy-row"><span>单篇价格</span><strong class="mono buy-price">¥${it.price}</strong></div>
          <div class="buy-row"><span>权限</span><span>永久查看 · 含附件</span></div>
          <div class="buy-row"><span>资料编号</span><span class="mono">${docCode(it)}</span></div>
          <button type="button" class="link-btn" data-action="pay-switch-plan">改用会员解锁全站 ${icon('arrow', 12)}</button>
        </div>` : `${it ? `<p class="sheet-desc">开通会员后，这份资料与全站其他资料都可直接查看。</p>` : ''}
          ${planOptionsHTML(p.planId)}
          <div class="buy-row total-row"><span>应付金额</span><strong class="mono">¥${plan.price}</strong></div>`}
        <div class="sheet-foot">
          <button type="button" class="btn btn-primary btn-block ${p.phase === 'paying' ? 'is-loading' : ''}" data-action="confirm-pay" ${p.phase === 'paying' ? 'disabled' : ''}>
            ${p.phase === 'paying' ? '支付处理中…' : (single ? `模拟支付 ¥${it.price}` : `模拟支付 ¥${plan.price}`)}
          </button>
          <p class="proto-note">${icon('spark', 12)} 原型演示，非真实支付 · 不会产生任何扣款</p>
        </div>
      </div>`;
    return;
  }

  if (state.filterOpen) {
    ov.classList.add('is-open');
    document.body.classList.add('no-scroll');
    ov.innerHTML = filterSheetHTML();
    return;
  }

  ov.innerHTML = '';
  ov.classList.remove('is-open');
  document.body.classList.remove('no-scroll');
}

/* ---------------- 交互 ---------------- */
let toastTimer;
function toast(msg) {
  const el = $('#toast');
  el.textContent = msg;
  el.classList.add('show');
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => el.classList.remove('show'), 2000);
}

function fmtDate(d) {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}
function addMonths(n) {
  const d = new Date();
  const day = d.getDate();
  d.setMonth(d.getMonth() + n);
  if (d.getDate() < day) d.setDate(0);
  return d;
}
function ensureLogin() {
  if (state.user) return;
  state.user = { name: '星友 2049', joined: '2026-11-02' };
  toast('已模拟登录');
}
function openPay(itemId, mode) {
  ensureLogin();
  state.pay = { itemId: itemId || null, mode: mode || 'plan', planId: state.planId, phase: 'form' };
  render();
}
function closePay() {
  state.pay = null;
  render();
}
function confirmPay() {
  if (!state.pay || state.pay.phase === 'paying') return;
  state.pay.phase = 'paying';
  renderOverlay();
  setTimeout(() => {
    if (!state.pay) return;
    const p = state.pay;
    if (p.mode === 'single' && p.itemId) {
      state.purchases.add(p.itemId);
    } else {
      const plan = PLANS.find((x) => x.id === p.planId) || PLANS[1];
      const months = { monthly: 1, quarterly: 3, yearly: 12 }[plan.id] || 1;
      state.member = { name: plan.name, expiry: fmtDate(addMonths(months)) };
      state.planId = plan.id;
    }
    p.phase = 'done';
    render();
    toast(p.mode === 'single' ? '支付成功，已解锁该资料' : '支付成功，会员已开通');
  }, 800);
}
function toggleFav(id) {
  if (state.favorites.has(id)) { state.favorites.delete(id); toast('已取消收藏'); }
  else { state.favorites.add(id); toast('已加入收藏'); }
  render();
}
function updateListRegions() {
  document.querySelectorAll('[data-region="chips"]').forEach((n) => { n.innerHTML = chipsHTML(); });
  document.querySelectorAll('[data-region="list"]').forEach((n) => { n.innerHTML = listHTML(); });
  document.querySelectorAll('[data-region="count"]').forEach((n) => { n.innerHTML = statHTML(); });
}

function syncRoute() {
  const hash = (location.hash || '#/home').slice(1);
  const parts = hash.replace(/^\//, '').split('/');
  const view = parts[0] || 'home';
  if (view === 'detail') {
    state.route = 'detail';
    state.detailId = parts[1] || ITEMS[0].id;
  } else if (['home', 'category', 'membership', 'mine'].includes(view)) {
    state.route = view; state.detailId = null;
  } else {
    state.route = 'home'; state.detailId = null;
  }
}

let lastKey = '';
function render() {
  syncRoute();
  let html = '';
  if (state.route === 'detail') html = detailHTML();
  else if (state.route === 'membership') html = membershipHTML();
  else if (state.route === 'mine') html = mineHTML();
  else if (state.route === 'category') html = categoryHTML();
  else html = homeHTML();
  $('#app').innerHTML = html;
  renderOverlay();

  const key = state.route + ':' + (state.detailId || '');
  if (key !== lastKey) {
    lastKey = key;
    window.scrollTo(0, 0);
  }
}

document.addEventListener('click', (e) => {
  const el = e.target.closest('[data-action]');
  if (!el) return;
  const a = el.dataset.action;
  if (a === 'nav') location.hash = '#/' + el.dataset.route;
  else if (a === 'open-item') location.hash = '#/detail/' + el.dataset.id;
  else if (a === 'back') { if (history.length > 1) history.back(); else location.hash = '#/home'; }
  else if (a === 'fav') toggleFav(el.dataset.id);
  else if (a === 'chip') { state.cat = el.dataset.cat; render(); }
  else if (a === 'filter-cat') { state.cat = el.dataset.cat; render(); }
  else if (a === 'filter-tier') { state.tier = el.dataset.tier; render(); }
  else if (a === 'filter-sort') { state.sort = el.dataset.sort; render(); }
  else if (a === 'open-filter') { state.filterOpen = true; render(); }
  else if (a === 'close-filter') { state.filterOpen = false; render(); }
  else if (a === 'reset-filter') {
    state.q = ''; state.cat = '全部'; state.tier = 'all'; state.sort = 'latest';
    render(); toast('已重置筛选条件');
  }
  else if (a === 'clear-search') { state.q = ''; render(); }
  else if (a === 'open-pay') openPay(el.dataset.id, el.dataset.mode);
  else if (a === 'close-pay') closePay();
  else if (a === 'confirm-pay') confirmPay();
  else if (a === 'pick-plan') {
    state.planId = el.dataset.plan;
    if (state.pay) { state.pay.planId = el.dataset.plan; renderOverlay(); }
    else render();
  }
  else if (a === 'pay-switch-plan') {
    if (state.pay) { state.pay.mode = 'plan'; state.pay.itemId = null; renderOverlay(); }
  }
  else if (a === 'member-cta') openPay(null, 'plan');
  else if (a === 'login') { ensureLogin(); render(); }
  else if (a === 'logout') { state.user = null; toast('已退出登录'); render(); }
  else if (a === 'fake-download') toast('原型演示：不提供真实下载');
});

document.addEventListener('input', (e) => {
  const input = e.target.closest('.search-input');
  if (!input) return;
  state.q = input.value;
  updateListRegions();
});

document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape') {
    if (state.pay) closePay();
    else if (state.filterOpen) { state.filterOpen = false; render(); }
  }
  if ((e.key === 'Enter' || e.key === ' ') && e.target.matches('[data-action="open-item"], [data-action="open-item"] *')) {
    e.preventDefault();
    e.target.closest('[data-action="open-item"]').click();
  }
});

window.addEventListener('hashchange', render);
if (!location.hash) history.replaceState(null, '', '#/home');
render();
