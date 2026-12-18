/* 星辰微库 · 中性内容中台（原型）
   Vanilla JS，无外部依赖；数据均为演示用 mock。 */

const ICONS = {
  grid: '<rect x="3.5" y="3.5" width="7" height="7" rx="1"/><rect x="13.5" y="3.5" width="7" height="7" rx="1"/><rect x="3.5" y="13.5" width="7" height="7" rx="1"/><rect x="13.5" y="13.5" width="7" height="7" rx="1"/>',
  file: '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/><path d="M9 13h6M9 17h4"/>',
  folder: '<path d="M3 7.5A2.5 2.5 0 0 1 5.5 5H9l2 2.5h7.5A2.5 2.5 0 0 1 21 10v7.5a2.5 2.5 0 0 1-2.5 2.5h-13A2.5 2.5 0 0 1 3 17.5z"/>',
  send: '<path d="M21 3 10.5 13.5"/><path d="M21 3l-6.5 18-4-8-8-4z"/>',
  users: '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
  bag: '<path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/>',
  shield: '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 11.5 2 2 4-4"/>',
  sliders: '<path d="M4 6h8M18 6h2M4 12h2M12 12h8M4 18h10"/><circle cx="15" cy="6" r="2.2"/><circle cx="9" cy="12" r="2.2"/><circle cx="17" cy="18" r="2.2"/>',
  search: '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.6-3.6"/>',
  bell: '<path d="M18 8a6 6 0 1 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/>',
  plus: '<path d="M12 5v14M5 12h14"/>',
  check: '<path d="m20 6-11 11-5-5"/>',
  x: '<path d="M18 6 6 18M6 6l12 12"/>',
  eye: '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
  edit: '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>',
  clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
  download: '<path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M5 21h14"/>',
  chevronLeft: '<path d="m15 6-6 6 6 6"/>',
  chevronRight: '<path d="m9 6 6 6-6 6"/>',
  chevronDown: '<path d="m6 9 6 6 6-6"/>',
  alert: '<path d="M12 9v4"/><path d="M12 17h.01"/><path d="M10.3 3.9 2.5 17.4A2 2 0 0 0 4.2 20h15.6a2 2 0 0 0 1.7-2.6L13.7 3.9a2 2 0 0 0-3.4 0z"/>',
  upload: '<path d="M12 16V4"/><path d="m7 9 5-5 5 5"/><path d="M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"/>',
  trash: '<path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v5M14 11v5"/>',
  logout: '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>',
  help: '<circle cx="12" cy="12" r="9"/><path d="M9.6 9a2.5 2.5 0 1 1 3.4 2.3c-.7.3-1 .9-1 1.7"/><path d="M12 17h.01"/>',
  layers: '<path d="m12 3 9 5-9 5-9-5z"/><path d="m3 13 9 5 9-5"/>',
  tag: '<path d="M20.6 13.4 12 22l-9-9V3h10z"/><circle cx="7.5" cy="7.5" r="1.5"/>',
  activity: '<path d="M3 12h4l2.5-6 4 12 2.5-6h5"/>',
  credit: '<rect x="2.5" y="5" width="19" height="14" rx="2.5"/><path d="M2.5 10h19"/><path d="M6 15h4"/>',
  globe: '<circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3a14 14 0 0 1 0 18 14 14 0 0 1 0-18z"/>',
  sparkles: '<path d="m12 3 1.8 4.7L18.5 9.5l-4.7 1.8L12 16l-1.8-4.7L5.5 9.5l4.7-1.8z"/>',
  arrowRight: '<path d="M5 12h14M13 6l6 6-6 6"/>'
};
const icon = (n, s = 15) => `<svg width="${s}" height="${s}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${ICONS[n] || ''}</svg>`;

const NAV = [
  { group: '内容' },
  { id: 'dashboard', label: '仪表盘', icon: 'grid' },
  { id: 'resources', label: '资源 / 文章', icon: 'file', count: '24' },
  { id: 'categories', label: '分类', icon: 'folder' },
  { id: 'publish', label: '发布', icon: 'send', count: '2' },
  { group: '经营' },
  { id: 'members', label: '会员', icon: 'users' },
  { id: 'orders', label: '订单', icon: 'bag', count: '3' },
  { id: 'review', label: '审核', icon: 'shield', count: '7' },
  { group: '系统' },
  { id: 'audit', label: '审计日志', icon: 'activity' },
  { id: 'settings', label: '设置', icon: 'sliders' }
];
const TITLES = {
  dashboard: '仪表盘', resources: '资源 / 文章', categories: '分类', publish: '发布',
  members: '会员', orders: '订单', review: '审核', audit: '审计日志', settings: '设置'
};

const STATUS = { '已发布': 'green', '待审核': 'amber', '草稿': 'gray', '已下架': 'red', '定时发布': 'blue' };
const CHANNELS = ['站内', '小程序', 'APP', '公众号'];

const resources = [
  { id: 'WK-1042', title: '2026 年内容合规运营手册', summary: '覆盖选题、审核、版权与广告标识的完整操作规范，附 12 个自查清单。', cat: '政策法规', type: 'PDF', price: 0, member: false, channels: ['站内', '小程序', 'APP'], status: '已发布', updated: '12-16 09:20', author: '林知夏', views: '3,842' },
  { id: 'WK-1041', title: '企业知识库搭建实战（第 3 版）', summary: '从零搭建部门知识库：目录设计、权限分层与内容冷启动的 6 个阶段。', cat: '课程资料', type: '视频', price: 99, member: false, channels: ['站内', 'APP'], status: '已发布', updated: '12-16 08:55', author: '周砚', views: '2,196' },
  { id: 'WK-1040', title: '短视频选题库：12 月热点清单', summary: '按行业整理的 80 条可复用选题，标注热度、时效与合规风险。', cat: '运营模板', type: '图文', price: 29.9, member: false, channels: ['站内', '小程序'], status: '待审核', updated: '12-16 09:42', author: '周砚', views: '—' },
  { id: 'WK-1039', title: '会员增长复盘：从 0 到 5 万', summary: '拆解三个阶段的获客成本、转化路径与续费策略，含完整数据附录。', cat: '行业报告', type: 'PDF', price: 0, member: true, channels: ['站内', 'APP'], status: '已发布', updated: '12-15 18:30', author: '苏芮', views: '1,508' },
  { id: 'WK-1038', title: '内容审核标准作业指引', summary: '审核分级、驳回话术与申诉流程，适用于图文与短视频两类内容。', cat: '政策法规', type: '图文', price: 0, member: false, channels: ['站内'], status: '已下架', updated: '12-15 16:12', author: '陈默', views: '946' },
  { id: 'WK-1037', title: '私域社群运营 SOP 模板包', summary: '包含开群话术、周运营节奏表、活跃度诊断表与退群挽留模板。', cat: '运营模板', type: '合集', price: 59, member: false, channels: ['站内', '小程序', '公众号'], status: '草稿', updated: '12-15 15:40', author: '唐果', views: '—' },
  { id: 'WK-1036', title: '2026 Q4 消费趋势观察', summary: '四个行业的季度消费数据与内容偏好变化，含图表源文件。', cat: '行业报告', type: 'PDF', price: 199, member: false, channels: ['站内', 'APP', '公众号'], status: '定时发布', updated: '12-15 14:08', author: '苏芮', views: '—' },
  { id: 'WK-1035', title: '新人入职资料包（运营岗）', summary: '入职第一周的学习地图、工具账号清单与导师带教安排。', cat: '课程资料', type: '合集', price: 0, member: false, channels: ['站内'], status: '已发布', updated: '12-15 11:26', author: '顾清', views: '672' },
  { id: 'WK-1034', title: '直播间话术脚本 50 例', summary: '开场、留人、逼单、复盘的完整话术，按品类拆分可直接替换。', cat: '运营模板', type: '图文', price: 39.9, member: false, channels: ['站内', '小程序', 'APP'], status: '已发布', updated: '12-14 20:15', author: '何一鸣', views: '2,730' },
  { id: 'WK-1033', title: 'AI 辅助写作工具选型指南', summary: '对比 9 款写作工具的协作、版权与数据安全能力，给出选型建议。', cat: '工具指南', type: 'PDF', price: 0, member: true, channels: ['站内', 'APP'], status: '待审核', updated: '12-16 09:18', author: '林知夏', views: '—' },
  { id: 'WK-1032', title: '品牌视觉规范模板（可编辑）', summary: 'Logo 使用、色彩、字体与版式规范，附 Figma 与 PPT 双版本。', cat: '运营模板', type: '合集', price: 129, member: false, channels: ['站内', '小程序', 'APP', '公众号'], status: '已发布', updated: '12-14 17:02', author: '唐果', views: '1,284' },
  { id: 'WK-1031', title: '数据看板搭建：从指标到图表', summary: '用 5 个案例讲清指标体系设计与看板信息层级，含模板文件。', cat: '课程资料', type: '视频', price: 159, member: false, channels: ['站内', 'APP'], status: '草稿', updated: '12-14 15:36', author: '周砚', views: '—' },
  { id: 'WK-1030', title: '内容版权风险案例汇编', summary: '图片、字体、音乐与转载四类高频风险，附处理流程与话术。', cat: '政策法规', type: 'PDF', price: 0, member: false, channels: ['站内', '小程序'], status: '已发布', updated: '12-14 10:11', author: '陈默', views: '4,105' },
  { id: 'WK-1029', title: '电商大促活动排期表', summary: '覆盖预热、爆发、返场的 21 天排期，可直接复制到项目管理工具。', cat: '运营模板', type: '图文', price: 19.9, member: false, channels: ['站内', '小程序'], status: '已发布', updated: '12-13 19:44', author: '何一鸣', views: '1,933' },
  { id: 'WK-1028', title: '用户访谈问题库', summary: '按探索、验证、流失召回三类场景整理的 120 个问题。', cat: '工具指南', type: '图文', price: 0, member: false, channels: ['站内'], status: '已下架', updated: '12-13 16:25', author: '顾清', views: '803' },
  { id: 'WK-1027', title: '2025 年度内容运营白皮书', summary: '年度内容供给、消费与变现数据，附 2026 年策略建议。', cat: '行业报告', type: 'PDF', price: 0, member: true, channels: ['站内', 'APP', '公众号'], status: '已发布', updated: '12-13 11:03', author: '苏芮', views: '5,460' },
  { id: 'WK-1026', title: '小红书笔记模板 30 套', summary: '封面、标题与正文结构模板，适配美妆、家居与知识三类账号。', cat: '运营模板', type: '合集', price: 49, member: false, channels: ['站内', '小程序'], status: '待审核', updated: '12-15 18:05', author: '唐果', views: '—' },
  { id: 'WK-1025', title: '客服应答标准话术库', summary: '售前咨询、售后处理与投诉升级的 60 条标准应答。', cat: '工具指南', type: '图文', price: 0, member: false, channels: ['站内', '小程序'], status: '已发布', updated: '12-12 17:51', author: '顾清', views: '1,120' },
  { id: 'WK-1024', title: '短视频剪辑流程与规范', summary: '从素材命名到成片交付的 8 步流程，附检查清单。', cat: '课程资料', type: '视频', price: 89, member: false, channels: ['站内', 'APP'], status: '草稿', updated: '12-12 14:19', author: '何一鸣', views: '—' },
  { id: 'WK-1023', title: '行业政策周报（12 月第 2 周）', summary: '本周 6 条政策更新与 3 条行业信号，含影响判断。', cat: '政策法规', type: '图文', price: 0, member: false, channels: ['站内', '公众号'], status: '定时发布', updated: '12-12 09:30', author: '陈默', views: '—' },
  { id: 'WK-1022', title: '会员权益设计参考案例', summary: '12 个会员体系的权益结构、定价锚点与续费钩子。', cat: '行业报告', type: 'PDF', price: 79, member: false, channels: ['站内', 'APP'], status: '已发布', updated: '12-11 18:08', author: '苏芮', views: '2,041' },
  { id: 'WK-1021', title: '内容日历模板（Excel 版）', summary: '按周排期的内容日历，内置状态列与负责人字段。', cat: '运营模板', type: '合集', price: 29, member: false, channels: ['站内', '小程序', 'APP'], status: '已发布', updated: '12-11 15:22', author: '唐果', views: '3,310' },
  { id: 'WK-1020', title: '品牌合作报价测算表', summary: '按曝光、互动与转化三种口径测算报价，含议价区间。', cat: '工具指南', type: '合集', price: 69, member: false, channels: ['站内'], status: '待审核', updated: '12-15 16:32', author: '陈默', views: '—' },
  { id: 'WK-1019', title: '内容团队绩效指标说明', summary: '内容岗、审核岗与运营岗的 14 项指标口径与计算方式。', cat: '工具指南', type: '图文', price: 0, member: false, channels: ['站内'], status: '已发布', updated: '12-10 11:40', author: '顾清', views: '1,682' }
];

let reviewQueue = [
  { id: 'RV-208', title: '短视频选题库：12 月热点清单', submitter: '周砚', cat: '运营模板', type: '图文', time: '今天 09:42', risk: '中', reason: '含第三方平台数据截图，需确认授权', summary: '按行业整理的 80 条可复用选题，标注热度、时效与合规风险。', files: 2 },
  { id: 'RV-207', title: 'AI 辅助写作工具选型指南', submitter: '林知夏', cat: '工具指南', type: 'PDF', time: '今天 09:18', risk: '低', reason: '价格信息需与最新报价核对', summary: '对比 9 款写作工具的协作、版权与数据安全能力，给出选型建议。', files: 1 },
  { id: 'RV-206', title: '小红书笔记模板 30 套', submitter: '唐果', cat: '运营模板', type: '合集', time: '昨天 18:05', risk: '中', reason: '封面字体版权待确认', summary: '封面、标题与正文结构模板，适配美妆、家居与知识三类账号。', files: 3 },
  { id: 'RV-205', title: '品牌合作报价测算表', submitter: '陈默', cat: '工具指南', type: '合集', time: '昨天 16:32', risk: '高', reason: '含未授权第三方报价数据', summary: '按曝光、互动与转化三种口径测算报价，含议价区间。', files: 1 },
  { id: 'RV-204', title: '直播切片二次创作指引', submitter: '苏芮', cat: '政策法规', type: '图文', time: '昨天 14:20', risk: '高', reason: '涉及肖像权与平台规则，需法务复核', summary: '直播切片授权范围、署名要求与二次创作边界说明。', files: 2 },
  { id: 'RV-203', title: '会员专属直播回放（12 月场）', submitter: '顾清', cat: '课程资料', type: '视频', time: '昨天 11:47', risk: '低', reason: '回放音画已校对', summary: '12 月会员直播完整回放，时长 86 分钟，含字幕文件。', files: 2 },
  { id: 'RV-202', title: '年末促销活动页文案', submitter: '何一鸣', cat: '运营模板', type: '图文', time: '昨天 10:03', risk: '中', reason: '含“最低价”等绝对化表述', summary: '年末促销主会场文案与楼层结构，含 5 组备选标题。', files: 1 }
];

let auditLogs = [
  { time: '12-16 09:42', who: '周砚', action: '提交审核', target: '短视频选题库：12 月热点清单', before: '草稿', after: '待审核' },
  { time: '12-16 09:05', who: '林知夏', action: '修改', target: 'AI 辅助写作工具选型指南', before: '价格 ¥129', after: '价格 ¥0 · 会员专享' },
  { time: '12-15 18:30', who: '苏芮', action: '发布', target: '会员增长复盘：从 0 到 5 万', before: '待审核', after: '已发布' },
  { time: '12-15 16:12', who: '陈默', action: '下架', target: '内容审核标准作业指引', before: '已发布', after: '已下架' },
  { time: '12-15 15:40', who: '唐果', action: '新增', target: '私域社群运营 SOP 模板包', before: '—', after: '草稿 · 运营模板' },
  { time: '12-15 11:26', who: '顾清', action: '修改', target: '新人入职资料包（运营岗）', before: '通道：站内', after: '通道：站内、小程序' },
  { time: '12-14 20:15', who: '何一鸣', action: '发布', target: '直播间话术脚本 50 例', before: '草稿', after: '已发布' },
  { time: '12-14 15:36', who: '周砚', action: '新增', target: '数据看板搭建：从指标到图表', before: '—', after: '草稿 · 课程资料' },
  { time: '12-14 10:00', who: '林知夏', action: '导出', target: '订单对账报表（12 月上半月）', before: '—', after: '导出 128 行' }
];

const categories = [
  { name: '政策法规', count: 42, subs: [['内容合规', 18], ['版权指引', 14], ['平台规则', 10]], updated: '12-16 09:20' },
  { name: '行业报告', count: 68, subs: [['趋势观察', 26], ['用户研究', 22], ['年度白皮书', 20]], updated: '12-15 18:30' },
  { name: '运营模板', count: 126, subs: [['活动排期', 44], ['话术脚本', 38], ['内容日历', 44]], updated: '12-16 09:42' },
  { name: '课程资料', count: 54, subs: [['视频课', 28], ['训练营', 16], ['新人培训', 10]], updated: '12-15 11:26' },
  { name: '工具指南', count: 37, subs: [['选型对比', 15], ['SOP 模板', 12], ['数据看板', 10]], updated: '12-15 16:32' },
  { name: '案例库', count: 23, subs: [['品牌案例', 11], ['增长案例', 12]], updated: '12-12 10:12' }
];

const members = [
  { name: '周砚', phone: '138****6721', tier: '专业会员', expire: '2027-03-18', total: '¥1,196', status: '正常' },
  { name: '苏芮', phone: '139****2048', tier: '团队会员', expire: '2027-06-02', total: '¥3,997', status: '正常' },
  { name: '陈默', phone: '137****5516', tier: '基础会员', expire: '2026-12-28', total: '¥199', status: '即将到期' },
  { name: '何一鸣', phone: '186****9032', tier: '专业会员', expire: '2027-01-15', total: '¥796', status: '正常' },
  { name: '顾清', phone: '135****4471', tier: '专业会员', expire: '2026-12-22', total: '¥598', status: '即将到期' },
  { name: '唐果', phone: '188****1209', tier: '基础会员', expire: '2026-11-30', total: '¥199', status: '已过期' },
  { name: '沈屿', phone: '150****8834', tier: '团队会员', expire: '2027-08-09', total: '¥5,196', status: '正常' },
  { name: '许南', phone: '133****2276', tier: '基础会员', expire: '2027-02-11', total: '¥398', status: '正常' }
];

const orders = [
  { no: 'WK20261216001', item: '专业会员年卡', amount: '¥399', pay: '微信支付', status: '已支付', time: '12-16 09:12', user: '周砚' },
  { no: 'WK20261216002', item: '运营模板合集 · 私域 SOP', amount: '¥59', pay: '支付宝', status: '已支付', time: '12-16 08:47', user: '唐果' },
  { no: 'WK20261215031', item: '团队会员年卡（5 席）', amount: '¥1,299', pay: '对公转账', status: '待支付', time: '12-15 21:03', user: '沈屿' },
  { no: 'WK20261215028', item: '2026 Q4 消费趋势观察', amount: '¥199', pay: '微信支付', status: '已退款', time: '12-15 18:22', user: '陈默' },
  { no: 'WK20261215019', item: '基础会员季卡', amount: '¥69', pay: '微信支付', status: '已支付', time: '12-15 14:06', user: '许南' },
  { no: 'WK20261215008', item: '品牌视觉规范模板', amount: '¥129', pay: '支付宝', status: '已关闭', time: '12-15 10:41', user: '顾清' },
  { no: 'WK20261214027', item: '2025 年度内容运营白皮书', amount: '¥0', pay: '会员权益', status: '已支付', time: '12-14 19:55', user: '苏芮' },
  { no: 'WK20261214012', item: '直播间话术脚本 50 例', amount: '¥39.9', pay: '微信支付', status: '已支付', time: '12-14 11:28', user: '何一鸣' }
];

const trend = [
  { day: '12-10', pub: 18, rev: 32 }, { day: '12-11', pub: 24, rev: 28 }, { day: '12-12', pub: 21, rev: 36 },
  { day: '12-13', pub: 30, rev: 30 }, { day: '12-14', pub: 26, rev: 41 }, { day: '12-15', pub: 34, rev: 38 },
  { day: '12-16', pub: 29, rev: 45 }
];
const maxTrend = 50;

const state = {
  view: 'dashboard', q: '', status: '全部', category: '全部', page: 1, pageSize: 10,
  selected: new Set(), drawerId: null, inline: false, editingId: null,
  reviewId: reviewQueue[0].id, auditAction: '全部'
};
const $ = (s) => document.querySelector(s);
const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
const money = (n) => (n === 0 ? '免费' : '¥' + n);
const badge = (s) => `<span class="badge ${STATUS[s] || 'gray'}">${s}</span>`;

function toast(msg, type = 'ok') {
  const el = document.createElement('div');
  el.className = 'toast ' + (type === 'ok' ? '' : type);
  el.innerHTML = `<span class="t-ico">${icon(type === 'ok' ? 'check' : 'alert', 10)}</span><span>${esc(msg)}</span>`;
  $('#toasts').appendChild(el);
  setTimeout(() => { el.classList.add('out'); setTimeout(() => el.remove(), 180); }, 2400);
}

function renderNav() {
  const items = NAV.map((n) => {
    if (n.group) return `<div class="nav-label">${n.group}</div>`;
    return `<button class="nav-item ${state.view === n.id ? 'active' : ''}" data-action="nav" data-view="${n.id}" type="button">
      ${icon(n.icon, 14)}<span class="nav-text">${n.label}</span>${n.count ? `<span class="nav-count">${n.count}</span>` : ''}
    </button>`;
  }).join('');
  $('#sidebar').innerHTML = `
    <div class="brand"><span class="brand-mark">${icon('sparkles', 14)}</span><div><div class="brand-name">星辰微库</div><div class="brand-sub">CONTENT CONSOLE</div></div></div>
    <nav class="nav">${items}</nav>
    <div class="side-foot">
      <div class="side-note"><b>批量处理中</b><br>3 个队列任务，预计 2 分钟完成</div>
      <div class="side-user">
        <span class="avatar">林</span>
        <div class="nm"><b>林知夏</b><span>内容运营 · 管理员</span></div>
        <button class="icon-btn" style="margin-left:auto;width:24px;height:24px" data-action="logout" title="退出登录" type="button">${icon('logout', 14)}</button>
      </div>
    </div>`;
}

function pageHead(title, desc, actions = '') {
  return `<div class="page-head"><h1>${title}</h1><span class="sub">${desc}</span><div class="actions">${actions}</div></div>`;
}

function viewDashboard() {
  const kpis = [
    { label: '内容总量', num: '12,486', unit: '条', delta: '+8.2%', dir: 'up', spark: [10, 14, 12, 18, 16, 21, 20] },
    { label: '本月发布', num: '386', unit: '条', delta: '+12.4%', dir: 'up', spark: [8, 12, 10, 16, 14, 19, 18] },
    { label: '付费会员', num: '3,214', unit: '人', delta: '+5.1%', dir: 'up', spark: [12, 11, 14, 13, 17, 16, 19] },
    { label: '待处理审核', num: '7', unit: '条', delta: '-3', dir: 'down', spark: [20, 17, 18, 14, 15, 10, 8] }
  ].map((k) => `
    <div class="kpi-cell">
      <div class="lbl">${k.label}</div>
      <div class="num">${k.num}<small>${k.unit}</small></div>
      <div class="foot"><span class="delta ${k.dir}">${k.delta}</span><span>较上周</span></div>
      <div class="spark">${k.spark.map((h, i) => `<i class="${i === k.spark.length - 1 ? 'on' : ''}" style="height:${h + 6}px"></i>`).join('')}</div>
    </div>`).join('');

  const queue = [
    { dot: 'red', name: '内容审核待处理', meta: '7 条资源 · 最长等待 6 小时', count: '7 条', go: 'review' },
    { dot: 'amber', name: '定时发布任务', meta: '今天 18:00 自动上线', count: '2 条', go: 'publish' },
    { dot: 'blue', name: '待支付订单', meta: '12 月 15 日 21:03 起', count: '3 笔', go: 'orders' },
    { dot: '', name: '会员到期提醒', meta: '7 天内到期，可推送续费', count: '12 人', go: 'members' },
    { dot: 'red', name: '支付回调异常', meta: '需人工核对流水', count: '2 笔', go: 'orders' }
  ].map((q) => `
    <tr data-action="go" data-view="${q.go}">
      <td><div class="q-name"><span class="q-dot ${q.dot}"></span>${q.name}</div><div class="q-meta">${q.meta}</div></td>
      <td class="q-count">${q.count}</td>
    </tr>`).join('');

  const feed = [
    ['周砚', '提交审核《短视频选题库：12 月热点清单》', '12 分钟前'],
    ['苏芮', '发布《会员增长复盘：从 0 到 5 万》', '38 分钟前'],
    ['林知夏', '将《AI 辅助写作工具选型指南》改为会员专享', '2 小时前'],
    ['陈默', '驳回《品牌合作报价测算表》', '4 小时前'],
    ['唐果', '新建 3 条运营模板草稿', '昨天 18:05'],
    ['顾清', '更新《新人入职资料包》可见通道', '昨天 11:26']
  ].map(([who, text, time]) => `<div class="feed"><span class="who">${who}</span><span>${text}</span><time>${time}</time></div>`).join('');

  const trendRows = trend.map((t) => `
    <div class="trend-row">
      <span class="trend-day">${t.day}</span>
      <div class="trend-track">
        <span class="lane"><i class="pub" style="width:${Math.round(t.pub / maxTrend * 100)}%"></i></span>
        <span class="lane"><i class="rev" style="width:${Math.round(t.rev / maxTrend * 100)}%"></i></span>
      </div>
      <span class="trend-nums">${t.pub} / ${t.rev}</span>
    </div>`).join('');

  return `
    ${pageHead('运营概览', '2026-12-16 周三 · 数据快照 10:02', `
      <button class="btn" data-action="export" type="button">${icon('download', 13)} 导出日报</button>
      <button class="btn primary" data-action="go" data-view="review" type="button">${icon('shield', 13)} 处理审核</button>`)}
    <div class="kpi-strip">${kpis}</div>
    <div class="dash-top">
      <section class="card">
        <div class="card-head"><h2>待办队列</h2><span class="hint">按优先级</span><div class="right"><button class="btn link" data-action="go" data-view="review" type="button">全部</button></div></div>
        <table class="queue-table"><tbody>${queue}</tbody></table>
      </section>
      <section class="card">
        <div class="card-head"><h2>最近动态</h2><div class="right"><span class="badge green">实时</span></div></div>
        <div class="feed-list">${feed}</div>
      </section>
    </div>
    <section class="card">
      <div class="card-head"><h2>近 7 日发布 / 审核量</h2><span class="hint">单位：条 · 深色为发布量</span>
        <div class="right trend-legend"><span><i style="background:#4b6b9e"></i>发布</span><span><i style="background:#b7c2d1"></i>审核</span></div>
      </div>
      <div class="trend-rows">${trendRows}</div>
    </section>`;
}

function filtered() {
  const q = state.q.trim().toLowerCase();
  return resources.filter((r) => {
    const hitQ = !q || [r.title, r.summary, r.cat, r.author, r.id].join(' ').toLowerCase().includes(q);
    const hitS = state.status === '全部' || r.status === state.status;
    const hitC = state.category === '全部' || r.cat === state.category;
    return hitQ && hitS && hitC;
  });
}

function viewResources() {
  const catCounts = {};
  resources.forEach((r) => { catCounts[r.cat] = (catCounts[r.cat] || 0) + 1; });
  const catItems = ['全部', ...Object.keys(catCounts)].map((c) => `
    <button class="rail-item ${state.category === c ? 'active' : ''}" data-action="filter-category" data-category="${c}" type="button">
      ${c}<span class="n">${c === '全部' ? 24 : catCounts[c]}</span>
    </button>`).join('');

  const statusCounts = { '全部': resources.length };
  resources.forEach((r) => { statusCounts[r.status] = (statusCounts[r.status] || 0) + 1; });
  const statusRail = Object.keys(statusCounts).map((s) => `
    <button class="rail-item ${state.status === s ? 'active' : ''}" data-action="filter-status" data-status="${s}" type="button">
      ${s}<span class="n">${statusCounts[s]}</span>
    </button>`).join('');

  const tabs = Object.keys(statusCounts).map((s) => `
    <button class="tab ${state.status === s ? 'active' : ''}" data-action="filter-status" data-status="${s}" type="button">${s}<span class="n">${statusCounts[s]}</span></button>`).join('');

  return `
    ${pageHead('资源 / 文章', '共 12,486 条 · 当前工作集 24 条', `
      <label class="toggle-inline">行内编辑
        <span class="switch"><input type="checkbox" data-role="inlineToggle" ${state.inline ? 'checked' : ''}><i></i></span>
      </label>
      <button class="btn" data-action="export" type="button">${icon('download', 13)} 导出</button>
      <button class="btn primary" data-action="new-resource" type="button">${icon('plus', 13)} 新建</button>`)}
    <div class="workspace">
      <aside class="filter-rail">
        <div class="rail-title">筛选条件 <button data-action="clear-filters" type="button">重置</button></div>
        <div class="rail-group"><h3>分类</h3>${catItems}</div>
        <div class="rail-group"><h3>状态</h3>${statusRail}</div>
        <div class="rail-group"><h3>通道</h3>
          ${CHANNELS.map((c) => `<button class="rail-item" data-action="toast" data-message="通道筛选为原型占位" type="button">${c}<span class="n">—</span></button>`).join('')}
        </div>
        <div class="rail-foot">提示：按住 Shift 可连续多选。<br>当前选择会跨页保留。</div>
      </aside>
      <div class="panel-main">
        <div class="toolbar">
          <label class="tb-search">${icon('search', 13)}<input id="resSearch" type="search" placeholder="搜索标题 / 作者 / ID" value="${esc(state.q)}"></label>
          <div class="tabs">${tabs}</div>
          <span class="spacer"></span>
          <div class="tb-actions">
            <button class="btn sm" data-action="batch-unpublish" type="button" ${state.selected.size ? '' : 'disabled'}>批量下架</button>
            <button class="btn sm primary" data-action="batch-publish" type="button" ${state.selected.size ? '' : 'disabled'}>批量发布</button>
          </div>
        </div>
        <div class="selection-bar" id="selectionBar" ${state.selected.size ? '' : 'hidden'}>
          已选 <b id="selCount">${state.selected.size}</b> 项
          <button class="btn link" data-action="clear-selection" type="button">取消</button>
          <span class="spacer"></span>
          <span class="muted">批量操作计入审计日志</span>
        </div>
        <div class="table-scroll" id="tableWrap"></div>
        <div class="pager-bar" id="pagerBar"></div>
      </div>
    </div>`;
}

function renderRows() {
  const wrap = $('#tableWrap');
  if (!wrap) return;
  const list = filtered();
  const pages = Math.max(1, Math.ceil(list.length / state.pageSize));
  if (state.page > pages) state.page = pages;
  const rows = list.slice((state.page - 1) * state.pageSize, state.page * state.pageSize);

  const body = rows.length ? rows.map((r) => {
    const checked = state.selected.has(r.id);
    if (state.editingId === r.id) {
      return `<tr class="editing" data-id="${r.id}">
        <td class="cell-check"><input class="checkbox" type="checkbox" data-role="rowCheck" value="${r.id}" ${checked ? 'checked' : ''}></td>
        <td><input class="inline-input" id="ieTitle" value="${esc(r.title)}" aria-label="标题"></td>
        <td>${r.cat}</td>
        <td>${r.type}</td>
        <td><input class="inline-input mono" id="iePrice" type="number" min="0" step="0.1" value="${r.price}" style="width:74px" aria-label="价格"></td>
        <td>${badge(r.status)}</td>
        <td class="mono muted">${r.channels.join(',')}</td>
        <td class="mono muted">${r.updated}</td>
        <td class="cell-actions">
          <button class="btn sm primary" data-action="inline-save" data-id="${r.id}" type="button">保存</button>
          <button class="btn sm" data-action="inline-cancel" type="button">取消</button>
        </td>
      </tr>`;
    }
    return `<tr data-action="open-drawer" data-id="${r.id}" class="${checked ? 'selected' : ''}">
      <td class="cell-check"><input class="checkbox" type="checkbox" data-role="rowCheck" value="${r.id}" ${checked ? 'checked' : ''} aria-label="选择 ${esc(r.title)}"></td>
      <td>
        <span class="cell-title">${esc(r.title)}</span>
        <span class="cell-sub"><span class="mono">${r.id}</span><span>${r.author}</span><span>${r.views} 阅读</span></span>
      </td>
      <td>${r.cat}</td>
      <td>${r.type}</td>
      <td class="price ${r.price === 0 ? 'free' : ''}">${r.member && r.price === 0 ? '会员' : money(r.price)}</td>
      <td>${badge(r.status)}</td>
      <td class="mono muted">${r.channels.length === 4 ? '全通道' : r.channels.join(',')}</td>
      <td class="mono muted">${r.updated}</td>
      <td class="cell-actions">
        ${state.inline ? `<button class="btn link" data-action="inline-edit" data-id="${r.id}" type="button">编辑</button>` : `<button class="btn link" data-action="open-drawer" data-id="${r.id}" type="button">详情</button>`}
      </td>
    </tr>`;
  }).join('') : `<tr><td colspan="9"><div class="empty"><b>没有匹配的资源</b>调整关键词、分类或状态后再试</div></td></tr>`;

  wrap.innerHTML = `<table class="grid">
    <thead><tr>
      <th class="cell-check"><input class="checkbox" id="checkAll" type="checkbox" data-role="checkAll" aria-label="全选"></th>
      <th>标题</th><th>分类</th><th>类型</th><th>价格</th><th>状态</th><th>通道</th><th>更新</th><th class="cell-actions">操作</th>
    </tr></thead><tbody>${body}</tbody></table>`;

  const all = $('#checkAll');
  if (all) {
    const checkedCount = rows.filter((r) => state.selected.has(r.id)).length;
    all.checked = rows.length > 0 && checkedCount === rows.length;
    all.indeterminate = checkedCount > 0 && checkedCount < rows.length;
  }

  const pageBtns = [];
  for (let i = 1; i <= pages; i++) pageBtns.push(`<button type="button" data-action="page" data-page="${i}" class="${i === state.page ? 'active' : ''}">${i}</button>`);
  $('#pagerBar').innerHTML = `
    <span>共 ${list.length} 条 · 第 ${state.page} / ${pages} 页</span>
    <span class="pager">
      <button type="button" data-action="page" data-page="${state.page - 1}" ${state.page === 1 ? 'disabled' : ''}>${icon('chevronLeft', 11)}</button>
      ${pageBtns.join('')}
      <button type="button" data-action="page" data-page="${state.page + 1}" ${state.page === pages ? 'disabled' : ''}>${icon('chevronRight', 11)}</button>
    </span>`;
}

function updateSelectionUI() {
  const bar = $('#selectionBar');
  if (bar) {
    bar.hidden = state.selected.size === 0;
    const cnt = $('#selCount');
    if (cnt) cnt.textContent = state.selected.size;
  }
  document.querySelectorAll('[data-action="batch-publish"], [data-action="batch-unpublish"]').forEach((b) => { b.disabled = state.selected.size === 0; });
  document.querySelectorAll('tbody tr[data-id]').forEach((tr) => tr.classList.toggle('selected', state.selected.has(tr.dataset.id)));
}

function openDrawer(id) {
  const r = resources.find((x) => x.id === id);
  if (!r) return;
  state.drawerId = id;
  const drawer = $('#drawer');
  drawer.innerHTML = `
    <div class="drawer-head">
      <div class="dh-top"><span>${r.id}</span><span>·</span><span>${r.updated}</span>
        <span class="right"><button class="icon-btn" data-action="close-drawer" type="button" aria-label="关闭">${icon('x', 14)}</button></span>
      </div>
      <h2>${esc(r.title)}</h2>
    </div>
    <div class="drawer-body">
      <div class="field"><label>标题<span class="req">*</span></label><input id="dTitle" type="text" value="${esc(r.title)}"></div>
      <div class="grid2">
        <div class="field"><label>分类</label><select id="dCategory">
          ${['政策法规', '行业报告', '运营模板', '课程资料', '工具指南', '案例库'].map((c) => `<option ${c === r.cat ? 'selected' : ''}>${c}</option>`).join('')}
        </select></div>
        <div class="field"><label>类型</label><select id="dType">
          ${['图文', 'PDF', '视频', '音频', '合集'].map((t) => `<option ${t === r.type ? 'selected' : ''}>${t}</option>`).join('')}
        </select></div>
      </div>
      <div class="grid2">
        <div class="field"><label>价格（元）</label><input id="dPrice" type="number" min="0" step="0.1" value="${r.price}"></div>
        <div class="field"><label>状态</label><select id="dStatus">
          ${Object.keys(STATUS).map((s) => `<option ${s === r.status ? 'selected' : ''}>${s}</option>`).join('')}
        </select></div>
      </div>
      <div class="field">
        <label>会员专享</label>
        <div style="display:flex;align-items:center;gap:8px;font-size:11.5px;color:#4b5563">
          <span class="switch"><input id="dMember" type="checkbox" ${r.member ? 'checked' : ''}><i></i></span>
          开启后仅付费会员可查看全文与下载
        </div>
      </div>
      <div class="field"><label>通道可见性</label>
        <div class="chip-row">${CHANNELS.map((c) => `<label class="chip-check"><input class="checkbox" type="checkbox" value="${c}" data-role="channel" ${r.channels.includes(c) ? 'checked' : ''}>${c}</label>`).join('')}</div>
      </div>
      <div class="field"><label>摘要</label><textarea id="dSummary">${esc(r.summary)}</textarea></div>
      <div class="field"><label>最近变更</label>
        <div class="diff-box">
          <div class="diff-line"><span class="k">09:05</span><span>林知夏 将价格由 <span class="old">¥129</span><span class="new">¥${r.price}</span></span></div>
          <div class="diff-line"><span class="k">昨天</span><span>周砚 补充摘要与 2 个标签</span></div>
          <div class="diff-line"><span class="k">12-14</span><span>系统 完成版权扫描，未发现风险</span></div>
        </div>
      </div>
    </div>
    <div class="drawer-foot">
      <button class="btn sm danger" data-action="delete-resource" type="button">${icon('trash', 12)} 删除</button>
      <span class="spacer"></span>
      <button class="btn sm" data-action="close-drawer" type="button">取消</button>
      <button class="btn sm primary" data-action="save-resource" type="button">保存更改</button>
    </div>`;
  $('#drawerMask').hidden = false;
  requestAnimationFrame(() => {
    $('#drawerMask').classList.add('show');
    drawer.classList.add('open');
    drawer.setAttribute('aria-hidden', 'false');
  });
}

function closeDrawer() {
  $('#drawer').classList.remove('open');
  $('#drawer').setAttribute('aria-hidden', 'true');
  $('#drawerMask').classList.remove('show');
  setTimeout(() => { $('#drawerMask').hidden = true; }, 200);
  state.drawerId = null;
}

function openModal({ title, desc = '', body = '', confirmText = '确认', confirmTone = 'primary', onConfirm }) {
  const mask = $('#modalMask');
  $('#modal').innerHTML = `
    <div class="modal-head"><div><h3>${title}</h3>${desc ? `<p>${desc}</p>` : ''}</div>
      <button class="icon-btn close" data-action="close-modal" type="button">${icon('x', 14)}</button></div>
    <div class="modal-body">${body}</div>
    <div class="modal-foot"><button class="btn" data-action="close-modal" type="button">取消</button>
      <button class="btn ${confirmTone}" data-action="modal-confirm" type="button">${confirmText}</button></div>`;
  mask.hidden = false;
  mask.onclick = (e) => { if (e.target === mask) closeModal(); };
  $('#modal [data-action="modal-confirm"]').onclick = () => { if (onConfirm && onConfirm() === false) return; closeModal(); };
}
function closeModal() { $('#modalMask').hidden = true; $('#modal').innerHTML = ''; }

function addAudit(action, target, before, after) {
  auditLogs.unshift({
    time: '12-16 ' + new Date().toLocaleTimeString('zh-CN', { hour: '2-digit', minute: '2-digit', hour12: false }),
    who: '林知夏', action, target, before, after
  });
}

function viewReview() {
  if (!reviewQueue.some((r) => r.id === state.reviewId) && reviewQueue[0]) state.reviewId = reviewQueue[0].id;
  const list = reviewQueue.map((r) => {
    const risk = { 高: 'high', 中: 'mid', 低: 'low' }[r.risk];
    return `<button class="queue-item ${state.reviewId === r.id ? 'active' : ''}" data-action="select-review" data-id="${r.id}" type="button">
      <div class="qi-top"><span class="risk-dot ${risk}"></span><span class="qi-title">${r.title}</span></div>
      <div class="qi-meta"><span>${r.id}</span><span>${r.submitter}</span><span>${r.time}</span><span>${r.risk}风险</span></div>
    </button>`;
  }).join('');

  const cur = reviewQueue.find((r) => r.id === state.reviewId);
  const detail = cur ? `
    <div class="detail-head">
      <div class="kicker">${cur.id} · ${cur.cat} · ${cur.type}</div>
      <h2>${cur.title}</h2>
      <div class="detail-meta"><span>提交人 ${cur.submitter}</span><span>提交时间 ${cur.time}</span><span>${cur.files} 个附件</span><span class="badge ${cur.risk === '高' ? 'red' : cur.risk === '中' ? 'amber' : 'gray'}">${cur.risk}风险</span></div>
    </div>
    <div class="detail-body">
      <dl class="kv">
        <dt>风险说明</dt><dd>${cur.reason}</dd>
        <dt>内容摘要</dt><dd>${cur.summary}</dd>
        <dt>推荐分类</dt><dd>${cur.cat}</dd>
        <dt>附件清单</dt><dd>正文.docx · 封面.png${cur.files > 1 ? ' · 素材说明.pdf' : ''}</dd>
      </dl>
      <div class="preview-box">（正文预览）这里是内容的开头部分，用于快速判断标题与正文是否一致。原型中以占位文本代替富文本渲染，正式环境会接入内容编辑器。<br><br>审核建议：重点核对引用来源、价格表述与图片授权。</div>
      <div style="margin-top:14px">
        <div class="card-head" style="padding:0 0 6px;border:0"><h2 style="font-size:11px;color:#8a94a3">操作记录</h2></div>
        <div class="timeline">
          <div class="tl-row"><span class="tl-dot"></span><span>${cur.submitter} 提交审核</span><time>${cur.time}</time></div>
          <div class="tl-row"><span class="tl-dot ok"></span><span>系统自动检测通过（敏感词、图片清晰度）</span><time>${cur.time}</time></div>
          <div class="tl-row"><span class="tl-dot"></span><span>分配至内容运营组复核</span><time>5 分钟前</time></div>
        </div>
      </div>
    </div>
    <div class="detail-foot">
      <button class="btn sm" data-action="review-detail" data-id="${cur.id}" type="button">查看完整内容</button>
      <span class="spacer"></span>
      <button class="btn sm danger" data-action="review-reject" data-id="${cur.id}" type="button">驳回</button>
      <button class="btn sm primary" data-action="review-approve" data-id="${cur.id}" type="button">${icon('check', 12)} 通过并发布</button>
    </div>` : `<div class="empty"><b>队列已清空</b>新的提交会实时出现在左侧</div>`;

  return `
    ${pageHead('内容审核', `待审 ${reviewQueue.length} 条 · 高风险优先`, `
      <button class="btn" data-action="export" type="button">${icon('download', 13)} 导出队列</button>`)}
    <div class="review-split">
      <section class="queue-panel">
        <div class="queue-head"><b>待审队列</b><span>${reviewQueue.length} 条</span><span class="spacer"></span><span>按风险排序</span></div>
        ${list || '<div class="empty">暂无待审内容</div>'}
      </section>
      <section class="detail-panel">${detail}</section>
    </div>`;
}

function viewAudit() {
  const actions = ['全部', '发布', '修改', '驳回', '下架', '新增', '提交审核', '导出'];
  const chips = actions.map((a) => `<button class="tab ${state.auditAction === a ? 'active' : ''}" data-action="filter-audit" data-action-name="${a}" type="button">${a}</button>`).join('');
  const rows = auditLogs.filter((a) => state.auditAction === '全部' || a.action === state.auditAction).map((a) => {
    const tone = { '发布': 'green', '修改': 'blue', '驳回': 'red', '下架': 'red', '新增': 'violet', '提交审核': 'amber', '导出': 'gray' }[a.action] || 'gray';
    return `<tr>
      <td class="mono muted" style="white-space:nowrap">${a.time}</td>
      <td><span class="audit-who"><span class="avatar">${a.who.slice(0, 1)}</span>${a.who}</span></td>
      <td><span class="badge ${tone}">${a.action}</span></td>
      <td style="max-width:320px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">${a.target}</td>
      <td class="diff">${a.before === '—' ? '—' : `<span class="old">${a.before}</span>`}<span class="arrow">→</span><span class="new">${a.after}</span></td>
    </tr>`;
  }).join('') || `<tr><td colspan="5"><div class="empty">该动作类型暂无记录</div></td></tr>`;

  return `
    ${pageHead('审计日志', '保留 180 天 · 共 ' + auditLogs.length + ' 条操作', `
      <button class="btn" data-action="export" type="button">${icon('download', 13)} 导出 CSV</button>`)}
    <section class="card">
      <div class="audit-filters">
        ${chips}
        <span class="spacer"></span>
        <select aria-label="操作人"><option>全部操作人</option><option>林知夏</option><option>周砚</option><option>苏芮</option></select>
        <select aria-label="时间范围"><option>最近 7 天</option><option>最近 30 天</option><option>今天</option></select>
      </div>
      <table class="grid">
        <thead><tr><th style="width:110px">时间</th><th style="width:130px">操作人</th><th style="width:100px">动作</th><th>对象</th><th style="width:320px">变更（前 → 后）</th></tr></thead>
        <tbody>${rows}</tbody>
      </table>
      <div class="log-note">日志不可编辑或删除；导出操作本身也会被记录。当前为原型数据。</div>
    </section>`;
}

function viewCategories() {
  const rows = categories.map((c) => {
    const parent = `<tr>
      <td><div class="tree-name"><span class="caret">${icon('chevronDown', 12)}</span><b>${c.name}</b><span class="badge gray">一级</span></div></td>
      <td class="count">${c.count}</td>
      <td><span class="count">${c.count}</span><span class="bar-mini"><i style="width:${Math.min(100, c.count / 1.26)}%"></i></span></td>
      <td class="mono muted">${c.updated}</td>
      <td class="cell-actions"><button class="btn link" data-action="toast" data-message="分类编辑为原型占位" type="button">编辑</button></td>
    </tr>`;
    const subs = c.subs.map(([n, v]) => `<tr>
      <td><div class="tree-name child"><span class="caret">└</span>${n}</div></td>
      <td class="count">${v}</td>
      <td><span class="count">${v}</span><span class="bar-mini"><i style="width:${Math.min(100, v * 2.2)}%"></i></span></td>
      <td class="mono muted">—</td>
      <td class="cell-actions"><button class="btn link" data-action="toast" data-message="子分类编辑为原型占位" type="button">编辑</button></td>
    </tr>`).join('');
    return parent + subs;
  }).join('');

  return `
    ${pageHead('分类', '6 个一级分类 · 17 个子分类', `
      <button class="btn" data-action="toast" data-message="已导出分类结构（CSV）" type="button">${icon('download', 13)} 导出</button>
      <button class="btn primary" data-action="toast" data-message="新建分类为原型占位" type="button">${icon('plus', 13)} 新建分类</button>`)}
    <section class="card">
      <div class="card-head"><h2>分类结构</h2><span class="hint">拖动排序在正式版提供</span><div class="right"><span class="badge gray">17 个子分类</span></div></div>
      <table class="tree-table">
        <thead><tr><th>名称</th><th style="width:80px">资源数</th><th style="width:190px">占比</th><th style="width:120px">更新</th><th style="width:80px"></th></tr></thead>
        <tbody>${rows}</tbody>
      </table>
    </section>`;
}

function viewPublish() {
  const queue = [
    { title: '私域社群运营 SOP 模板包', meta: '唐果 · 草稿 · 4 项检查通过 3 项', status: '草稿' },
    { title: '行业政策周报（12 月第 2 周）', meta: '陈默 · 定时 今天 18:00 · 站内 / 公众号', status: '定时发布' },
    { title: '2026 Q4 消费趋势观察', meta: '苏芮 · 定时 12-18 09:00 · 3 个通道', status: '定时发布' },
    { title: '短视频选题库：12 月热点清单', meta: '周砚 · 审核通过后自动发布', status: '待审核' }
  ].map((q) => `<tr>
    <td><span class="cell-title">${q.title}</span><div class="cell-sub">${q.meta}</div></td>
    <td>${badge(q.status)}</td>
    <td class="cell-actions"><button class="btn link" data-action="toast" data-message="发布任务编辑为原型占位" type="button">编辑</button></td>
  </tr>`).join('');

  return `
    ${pageHead('发布', '创建发布任务 · 2 条定时任务待执行', `
      <button class="btn" data-action="toast" data-message="草稿已保存" type="button">保存草稿</button>`)}
    <div class="two-col">
      <section class="form-card">
        <div class="card-head"><h2>新建发布</h2><span class="hint">必填项 3 个</span></div>
        <div class="form-row"><label>资源标题 <span style="color:#b42318">*</span></label><div class="ctl"><input type="text" value="私域社群运营 SOP 模板包"><div class="form-hint">来自草稿 WK-1037，可继续修改</div></div></div>
        <div class="form-row"><label>发布通道 <span style="color:#b42318">*</span></label><div class="ctl"><div class="chip-row">
          ${CHANNELS.map((c, i) => `<label class="chip-check"><input class="checkbox" type="checkbox" ${i < 3 ? 'checked' : ''}>${c}</label>`).join('')}
        </div></div></div>
        <div class="form-row"><label>发布时间</label><div class="ctl"><select><option>立即发布</option><option>今天 18:00</option><option>明天 09:00</option><option>自定义</option></select></div></div>
        <div class="form-row"><label>会员专享</label><div class="ctl" style="display:flex;align-items:center;gap:8px;font-size:11.5px;color:#4b5563;padding-top:5px"><span class="switch"><input type="checkbox"><i></i></span>开启后仅会员可见</div></div>
        <div class="form-row"><label>发布说明</label><div class="ctl"><textarea placeholder="写入审计日志，例如：12 月运营模板专题">12 月运营模板专题，首批 3 条</textarea></div></div>
        <div class="form-actions">
          <button class="btn" data-action="toast" data-message="已保存为草稿" type="button">存草稿</button>
          <button class="btn primary" data-action="publish-confirm" type="button">确认发布</button>
        </div>
      </section>
      <section class="card">
        <div class="card-head"><h2>发布队列</h2><div class="right"><span class="badge blue">2 条定时</span></div></div>
        <table class="grid"><thead><tr><th>任务</th><th style="width:84px">状态</th><th style="width:56px"></th></tr></thead><tbody>${queue}</tbody></table>
        <div class="log-note">定时任务到点自动执行，失败会重试 3 次并通知运营。</div>
      </section>
    </div>`;
}

function viewMembers() {
  const tiers = [
    { name: '基础会员', price: '¥199 / 年', count: 1826, pct: 57, active: '1,621 活跃' },
    { name: '专业会员', price: '¥399 / 年', count: 1104, pct: 34, active: '1,012 活跃', hi: true },
    { name: '团队会员', price: '¥1,299 / 年', count: 284, pct: 9, active: '271 活跃' }
  ].map((t) => `<div class="tier-box ${t.hi ? 'hi' : ''}">
    <div class="top"><b>${t.name}</b><span>${t.active}</span></div>
    <div class="val">${t.count.toLocaleString()}<span style="font-size:11px;color:#8a94a3;font-weight:400"> 人</span></div>
    <div class="bar"><i style="width:${t.pct}%"></i></div>
    <div class="cap"><span>${t.price}</span><span>占比 ${t.pct}%</span></div>
  </div>`).join('');

  const rows = members.map((m) => {
    const tone = m.status === '正常' ? 'green' : m.status === '即将到期' ? 'amber' : 'red';
    return `<tr>
      <td><span class="audit-who"><span class="avatar">${m.name.slice(0, 1)}</span><b style="font-weight:600">${m.name}</b></span></td>
      <td class="mono muted">${m.phone}</td>
      <td><span class="badge ${m.tier === '团队会员' ? 'violet' : m.tier === '专业会员' ? 'blue' : 'gray'}">${m.tier}</span></td>
      <td class="mono">${m.expire}</td>
      <td class="mono">${m.total}</td>
      <td><span class="badge ${tone}">${m.status}</span></td>
      <td class="cell-actions"><button class="btn link" data-action="toast" data-message="会员详情为原型占位" type="button">详情</button></td>
    </tr>`;
  }).join('');

  return `
    ${pageHead('会员', '累计 3,214 人 · 本月新增 186 人 · 续费率 79.4%', `
      <button class="btn" data-action="export" type="button">${icon('download', 13)} 导出</button>
      <button class="btn primary" data-action="toast" data-message="新建会员权益为原型占位" type="button">${icon('plus', 13)} 新建权益</button>`)}
    <div class="tier-line">${tiers}</div>
    <section class="card">
      <div class="audit-filters">
        <label class="tb-search">${icon('search', 13)}<input type="search" placeholder="搜索姓名 / 手机号"></label>
        <select><option>全部等级</option><option>基础会员</option><option>专业会员</option><option>团队会员</option></select>
        <select><option>全部状态</option><option>正常</option><option>即将到期</option><option>已过期</option></select>
        <span class="spacer"></span><span class="muted" style="font-size:10.5px">仅展示前 8 位</span>
      </div>
      <table class="grid">
        <thead><tr><th>会员</th><th>手机号</th><th>等级</th><th>到期</th><th>累计消费</th><th>状态</th><th></th></tr></thead>
        <tbody>${rows}</tbody>
      </table>
    </section>`;
}

function viewOrders() {
  const rows = orders.map((o) => {
    const tone = { '已支付': 'green', '待支付': 'amber', '已退款': 'gray', '已关闭': 'red' }[o.status];
    return `<tr>
      <td class="mono" style="font-size:11px;color:#5b6675">${o.no}</td>
      <td><b style="font-weight:600">${o.item}</b><div class="cell-sub">${o.user}</div></td>
      <td class="mono" style="font-weight:600">${o.amount}</td>
      <td class="muted">${o.pay}</td>
      <td><span class="badge ${tone}">${o.status}</span></td>
      <td class="mono muted">${o.time}</td>
      <td class="cell-actions"><button class="btn link" data-action="toast" data-message="订单详情为原型占位" type="button">详情</button></td>
    </tr>`;
  }).join('');

  return `
    ${pageHead('订单', '12 月成交 ¥182,430 · 环比 +9.6%', `
      <button class="btn" data-action="export" type="button">${icon('download', 13)} 导出对账单</button>`)}
    <section class="card">
      <div class="audit-filters">
        <button class="tab active" type="button">全部 28</button>
        <button class="tab" data-action="toast" data-message="订单状态筛选为原型占位" type="button">待支付 3</button>
        <button class="tab" data-action="toast" data-message="订单状态筛选为原型占位" type="button">已支付 22</button>
        <button class="tab" data-action="toast" data-message="订单状态筛选为原型占位" type="button">退款 1</button>
        <span class="spacer"></span>
        <label class="tb-search">${icon('search', 13)}<input type="search" placeholder="订单号 / 商品"></label>
        <select><option>全部支付方式</option><option>微信支付</option><option>支付宝</option><option>对公转账</option></select>
      </div>
      <table class="grid">
        <thead><tr><th>订单号</th><th>商品</th><th>金额</th><th>支付方式</th><th>状态</th><th>下单时间</th><th></th></tr></thead>
        <tbody>${rows}</tbody>
      </table>
      <div class="log-note">金额单位：人民币元 · 数据为演示快照，不含真实用户信息。</div>
    </section>`;
}

function viewSettings() {
  return `
    ${pageHead('设置', '修改后立即对全部运营成员生效', `
      <button class="btn primary" data-action="save-settings" type="button">保存设置</button>`)}
    <div class="set-grid">
      <section class="card">
        <div class="card-head"><h2>基础信息</h2></div>
        <div class="form-row"><label>站点名称</label><div class="ctl"><input type="text" value="星辰微库"></div></div>
        <div class="form-row"><label>站内搜索</label><div class="ctl" style="display:flex;align-items:center;gap:8px;font-size:11.5px;color:#4b5563;padding-top:5px"><span class="switch"><input type="checkbox" checked><i></i></span>允许访客搜索免费资源</div></div>
        <div class="form-row"><label>默认资源类型</label><div class="ctl"><select><option>图文</option><option>PDF</option><option>合集</option></select></div></div>
        <div class="form-row"><label>备案信息</label><div class="ctl"><input type="text" value="演示环境，未配置备案号"></div></div>
      </section>
      <section class="card">
        <div class="card-head"><h2>内容与审核</h2></div>
        ${[
          ['发布前必须审核', '所有提交进入审核队列', true],
          ['默认会员专享', '新建资源默认勾选会员专享', false],
          ['自动生成摘要', '取正文前 120 字', true],
          ['允许定时发布', '最长可设置 30 天后', true]
        ].map(([t, d, on]) => `<div class="set-row"><div class="txt"><b>${t}</b><span>${d}</span></div><label class="switch"><input type="checkbox" ${on ? 'checked' : ''}><i></i></label></div>`).join('')}
      </section>
      <section class="card">
        <div class="card-head"><h2>通知</h2></div>
        ${[
          ['审核结果通知', '通知提交人', true],
          ['每日运营日报', '每天 09:00', true],
          ['会员到期提醒', '到期前 7 天', true],
          ['支付异常告警', '立即通知', false]
        ].map(([t, d, on]) => `<div class="set-row"><div class="txt"><b>${t}</b><span>${d}</span></div><label class="switch"><input type="checkbox" ${on ? 'checked' : ''}><i></i></label></div>`).join('')}
      </section>
      <section class="card">
        <div class="card-head"><h2>账号</h2></div>
        <div class="set-row"><div class="txt"><b>林知夏</b><span>linzhixia@example.com · 管理员</span></div><button class="btn sm" data-action="toast" data-message="账号修改为原型占位" type="button">修改</button></div>
        <div class="set-row"><div class="txt"><b>双因素验证</b><span>已绑定企业微信</span></div><span class="badge green">已开启</span></div>
        <div class="set-row"><div class="txt"><b>API 访问</b><span>用于对接内部数据看板</span></div><button class="btn sm" data-action="toast" data-message="API 管理为原型占位" type="button">管理</button></div>
      </section>
    </div>`;
}

function renderView() {
  const map = {
    dashboard: viewDashboard, resources: viewResources, review: viewReview, audit: viewAudit,
    categories: viewCategories, publish: viewPublish, members: viewMembers, orders: viewOrders, settings: viewSettings
  };
  $('#view').innerHTML = (map[state.view] || viewDashboard)();
  $('#crumbCurrent').textContent = TITLES[state.view];
  if (state.view === 'resources') renderRows();
}

function navigate(view) {
  state.view = TITLES[view] ? view : 'dashboard';
  state.page = 1;
  state.selected.clear();
  state.editingId = null;
  history.replaceState(null, '', '#' + state.view);
  renderNav();
  renderView();
}

function saveResource() {
  const r = resources.find((x) => x.id === state.drawerId);
  if (!r) return;
  const title = $('#dTitle').value.trim();
  if (!title) { toast('标题不能为空', 'err'); return; }
  const channels = [...document.querySelectorAll('[data-role="channel"]:checked')].map((i) => i.value);
  if (!channels.length) { toast('至少选择一个通道', 'warn'); return; }
  const before = `${r.status} / ${money(r.price)}`;
  r.title = title;
  r.cat = $('#dCategory').value;
  r.type = $('#dType').value;
  r.price = Number($('#dPrice').value) || 0;
  r.status = $('#dStatus').value;
  r.member = $('#dMember').checked;
  r.channels = channels;
  r.summary = $('#dSummary').value.trim();
  r.updated = '12-16 10:06';
  addAudit('修改', r.title, before, `${r.status} / ${money(r.price)}`);
  closeDrawer();
  renderView();
  toast(`已保存《${r.title}》`);
}

function confirmBatch(kind) {
  const ids = [...state.selected];
  if (!ids.length) return;
  const isPub = kind === 'publish';
  openModal({
    title: isPub ? '批量发布' : '批量下架',
    desc: `已选 ${ids.length} 条资源，操作立即影响前台。`,
    body: `<div class="modal-note">${isPub ? '发布后按各自通道可见性展示；未过审的资源会先进入审核队列。' : '下架后从所有通道隐藏，已购买用户的阅读权限不受影响。'}</div>
      <div class="field" style="margin-top:10px"><label>操作说明（写入审计日志）</label><input type="text" id="batchNote" placeholder="例如：12 月专题统一上线"></div>`,
    confirmText: isPub ? '确认发布' : '确认下架',
    confirmTone: isPub ? 'primary' : 'danger',
    onConfirm: () => {
      ids.forEach((id) => {
        const r = resources.find((x) => x.id === id);
        if (r) { r.status = isPub ? '已发布' : '已下架'; r.updated = '12-16 10:06'; }
      });
      addAudit(isPub ? '发布' : '下架', `${ids.length} 条资源批量操作`, '批量', isPub ? '已发布' : '已下架');
      state.selected.clear();
      renderView();
      toast(isPub ? `已发布 ${ids.length} 条资源` : `已下架 ${ids.length} 条资源`);
    }
  });
}

function approveReview(id) {
  const r = reviewQueue.find((x) => x.id === id);
  if (!r) return;
  reviewQueue = reviewQueue.filter((x) => x.id !== id);
  state.reviewId = reviewQueue[0]?.id || null;
  addAudit('发布', r.title, '待审核', '已发布');
  renderNav();
  renderView();
  toast(`已通过《${r.title}》`);
}

function rejectReview(id) {
  const r = reviewQueue.find((x) => x.id === id);
  if (!r) return;
  openModal({
    title: '驳回内容',
    desc: `《${r.title}》将退回给 ${r.submitter}。`,
    body: `<div class="field"><label>驳回原因<span style="color:#b42318">*</span></label>
        <select id="rejectReason"><option>版权或授权不清晰</option><option>含违规或绝对化表述</option><option>内容质量不达标</option><option>分类或标签错误</option><option>其他</option></select></div>
      <div class="field"><label>补充说明</label><textarea id="rejectNote" placeholder="指出需要修改的位置，便于作者处理"></textarea></div>`,
    confirmText: '确认驳回', confirmTone: 'danger',
    onConfirm: () => {
      const reason = $('#rejectReason').value;
      reviewQueue = reviewQueue.filter((x) => x.id !== id);
      state.reviewId = reviewQueue[0]?.id || null;
      addAudit('驳回', r.title, '待审核', `已驳回 · ${reason}`);
      renderNav();
      renderView();
      toast(`已驳回《${r.title}》`, 'warn');
    }
  });
}

function showReviewDetail(id) {
  const r = reviewQueue.find((x) => x.id === id);
  if (!r) return;
  openModal({
    title: '完整内容预览',
    desc: `${r.id} · ${r.submitter} · ${r.time}`,
    body: `<div style="font-size:14px;font-weight:650;color:#1b222c;margin-bottom:8px">${r.title}</div>
      <dl class="kv-list"><dt>分类 / 类型</dt><dd>${r.cat} · ${r.type}</dd><dt>风险</dt><dd>${r.risk}风险 · ${r.reason}</dd><dt>附件</dt><dd>${r.files} 个</dd></dl>
      <div class="modal-preview">${r.summary}<br><br>正文预览区域：正式环境接入富文本渲染，这里用于快速核对标题与内容是否一致。</div>`,
    confirmText: '通过并发布',
    onConfirm: () => approveReview(id)
  });
}

document.addEventListener('click', (e) => {
  const el = e.target.closest('[data-action]');
  if (!el) return;
  const a = el.dataset.action;
  const id = el.dataset.id;

  if (a === 'nav' || a === 'go') { navigate(el.dataset.view); return; }
  if (a === 'open-drawer') {
    if (el.tagName === 'TR' && e.target.closest('input,button,a,select')) return;
    openDrawer(id);
    return;
  }
  if (a === 'close-drawer') { closeDrawer(); return; }
  if (a === 'save-resource') { saveResource(); return; }
  if (a === 'delete-resource') {
    const r = resources.find((x) => x.id === state.drawerId);
    if (!r) return;
    openModal({
      title: '删除资源', desc: `《${r.title}》将移入回收站，30 天内可恢复。`,
      body: '<div class="modal-note">删除后资源从全部通道下线，已购买用户的下载记录保留。</div>',
      confirmText: '删除', confirmTone: 'danger',
      onConfirm: () => {
        resources.splice(resources.findIndex((x) => x.id === r.id), 1);
        addAudit('下架', r.title, '已发布', '已删除（回收站）');
        closeDrawer();
        renderView();
        toast('资源已移入回收站', 'warn');
      }
    });
    return;
  }
  if (a === 'filter-status') {
    state.status = el.dataset.status;
    state.page = 1;
    state.selected.clear();
    renderView();
    return;
  }
  if (a === 'filter-category') {
    state.category = el.dataset.category;
    state.page = 1;
    state.selected.clear();
    renderView();
    return;
  }
  if (a === 'clear-filters') {
    state.q = ''; state.status = '全部'; state.category = '全部'; state.page = 1; state.selected.clear();
    renderView();
    renderRows();
    return;
  }
  if (a === 'page') {
    const p = Number(el.dataset.page);
    const total = Math.max(1, Math.ceil(filtered().length / state.pageSize));
    if (p < 1 || p > total || p === state.page) return;
    state.page = p;
    renderRows();
    return;
  }
  if (a === 'clear-selection') { state.selected.clear(); renderRows(); updateSelectionUI(); return; }
  if (a === 'batch-publish') { confirmBatch('publish'); return; }
  if (a === 'batch-unpublish') { confirmBatch('unpublish'); return; }
  if (a === 'inline-edit') { state.editingId = id; renderRows(); document.querySelector('#ieTitle')?.focus(); return; }
  if (a === 'inline-cancel') { state.editingId = null; renderRows(); return; }
  if (a === 'inline-save') {
    const r = resources.find((x) => x.id === id);
    if (!r) return;
    const title = $('#ieTitle').value.trim();
    if (!title) { toast('标题不能为空', 'err'); return; }
    const before = `${r.title} / ${money(r.price)}`;
    r.title = title;
    r.price = Number($('#iePrice').value) || 0;
    r.updated = '12-16 10:06';
    addAudit('修改', r.title, before, `${r.title} / ${money(r.price)}`);
    state.editingId = null;
    renderRows();
    toast('行内修改已保存');
    return;
  }
  if (a === 'select-review') { state.reviewId = id; renderView(); return; }
  if (a === 'review-detail') { showReviewDetail(id); return; }
  if (a === 'review-approve') { approveReview(id); return; }
  if (a === 'review-reject') { rejectReview(id); return; }
  if (a === 'filter-audit') { state.auditAction = el.dataset.actionName; renderView(); return; }
  if (a === 'close-modal') { closeModal(); return; }
  if (a === 'toast') { toast(el.dataset.message || '原型占位操作'); return; }
  if (a === 'export') { toast('已生成导出文件（原型演示）'); return; }
  if (a === 'logout') { toast('原型环境不执行退出登录', 'warn'); return; }
  if (a === 'save-settings') { toast('设置已保存'); return; }
  if (a === 'publish-confirm') {
    openModal({
      title: '确认发布', desc: '《私域社群运营 SOP 模板包》将发布至 3 个通道。',
      body: '<div class="modal-note">发布任务已通过 3 / 4 项检查，仍有 1 项版权提示待确认。发布后 5 分钟内可撤回，操作会记录审计日志。</div>',
      confirmText: '立即发布',
      onConfirm: () => { toast('已发布，正在同步至 3 个通道'); addAudit('发布', '私域社群运营 SOP 模板包', '草稿', '已发布 · 3 个通道'); }
    });
    return;
  }
  if (a === 'new-resource') {
    openModal({
      title: '新建资源', desc: '仅创建草稿，后续可补充正文与附件。',
      body: '<div class="field"><label>资源标题<span style="color:#b42318">*</span></label><input type="text" id="newTitle" placeholder="例如：2027 年内容规划模板"></div>',
      confirmText: '创建草稿',
      onConfirm: () => {
        const title = $('#newTitle')?.value.trim();
        if (!title) { toast('请输入标题', 'warn'); return false; }
        const r = { id: 'WK-' + (1043 + resources.length), title, summary: '待补充摘要。', cat: '运营模板', type: '图文', price: 0, member: false, channels: ['站内'], status: '草稿', updated: '12-16 10:06', author: '林知夏', views: '—' };
        resources.unshift(r);
        addAudit('新增', title, '—', '草稿 · 运营模板');
        state.page = 1;
        renderView();
        openDrawer(r.id);
        toast('草稿已创建');
      }
    });
  }
});

document.addEventListener('change', (e) => {
  const t = e.target;
  if (t.matches('[data-role="rowCheck"]')) {
    if (t.checked) state.selected.add(t.value); else state.selected.delete(t.value);
    updateSelectionUI();
    const rows = [...document.querySelectorAll('[data-role="rowCheck"]')];
    const all = $('#checkAll');
    if (all) {
      all.checked = rows.length > 0 && rows.every((r) => r.checked);
      all.indeterminate = rows.some((r) => r.checked) && !all.checked;
    }
    return;
  }
  if (t.matches('[data-role="checkAll"]')) {
    document.querySelectorAll('[data-role="rowCheck"]').forEach((cb) => {
      cb.checked = t.checked;
      if (t.checked) state.selected.add(cb.value); else state.selected.delete(cb.value);
    });
    updateSelectionUI();
    return;
  }
  if (t.matches('[data-role="inlineToggle"]')) {
    state.inline = t.checked;
    state.editingId = null;
    renderRows();
    toast(t.checked ? '已开启行内编辑：点击行尾「编辑」' : '已关闭行内编辑');
  }
});

document.addEventListener('input', (e) => {
  if (e.target.id === 'resSearch') {
    state.q = e.target.value;
    state.page = 1;
    state.selected.clear();
    renderRows();
    updateSelectionUI();
  }
});

document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape') {
    if (!$('#modalMask').hidden) closeModal();
    else if (state.drawerId) closeDrawer();
  }
});

$('#cmdIcon').innerHTML = icon('search', 13);
$('#bellBtn').innerHTML = icon('bell', 14);
$('#helpBtn').innerHTML = icon('help', 14);
$('#bellBtn').addEventListener('click', () => toast('3 条通知：2 条审核提醒，1 条支付异常', 'warn'));
$('#helpBtn').addEventListener('click', () => toast('评审提示：点击行查看详情，开启行内编辑可直接改标题与价格', 'warn'));
$('#globalSearch').addEventListener('keydown', (e) => {
  if (e.key === 'Enter') {
    state.q = e.target.value.trim();
    state.status = '全部';
    state.category = '全部';
    navigate('resources');
    if (state.q) toast(`已按「${state.q}」筛选`);
  }
});

if (TITLES[location.hash.slice(1)]) state.view = location.hash.slice(1);
renderNav();
renderView();
renderRows();
window.addEventListener('hashchange', () => {
  const v = location.hash.slice(1);
  if (TITLES[v] && v !== state.view) {
    state.view = v; state.page = 1; state.selected.clear(); state.editingId = null;
    renderNav(); renderView();
  }
});
