# DSW（DeepSeekWebAPIChat，PHP + MySQL）

基于官方 [deepseek-ai/deepseek-demo](https://github.com/deepseek-ai/deepseek-demo) 前端实现的自建网页版。网站正式名称为 **DSW**，全称 **DeepSeekWebAPIChat**。前端保持官方交互与视觉，后端使用 PHP + MySQL 提供账号、会话、附件存储，并代理 DeepSeek API，浏览器不接触 API Key。

## 功能

- 自建账号系统：注册、登录、退出、修改密码、修改用户名；用户、会话、消息、附件、分享口令 ID 全部使用同一套雪花算法。
- 统一 ID 与消息序：会话消息使用全局雪花 ID，并额外带一个「会话内递增序列」（`messages.seq`），负责排序与分页；撤销、翻页、导入都以它为准，不依赖时间戳先后。
- 附件存储：磁盘物理文件名就是雪花 ID 且**不带任何扩展名**（`uploads/attachments/{用户ID}/{文件ID}`），原始文件名、大小、MIME 只存在数据库里，下载 / 预览时按记录还原成用户上传时的名字与扩展名。
- 并发一致性：雪花 ID 由数据库行锁一次预留一批（遇到死锁 / 锁等待自动重试，时钟回拨也不重复），同一会话的保存按会话行锁严格串行，附件上传写随机临时文件后原子改名，历史导入按账号加锁，撤销与统计重算在同一个事务里完成；AI 请求与流式返回各自独立连接，互不共享状态。
- 图形验证码：注册与登录在提交表单后弹出统一验证码弹窗，管理后台登录保留内嵌验证码；统一由 `Captcha` 服务生成 / 校验 / 销毁，一次性消费、5 分钟过期。
- 服务协议：统一由 `/docs` 文档页承载（`/terms`、`/terms.html` 会自动跳转到 `用户协议.md`），登录 / 注册时必须勾选「已阅读并同意服务协议」。
- 未登录也可以直接进入聊天页面；发送消息、上传附件或使用语音时提示登录，并在设置中打开登录 / 注册页，登录后草稿保留。
- API Key 由用户在设置中填写，**明文保存在服务器数据库**，由服务端代理聊天、附件、语音等全部 DeepSeek 请求；「数据管理」中 API Key 输入框下方提供「DeepSeek 开放平台」跳转入口，方便管理 Key、充值与查看用量。
- 与官方一致的聊天体验：流式回复、深度思考、智能搜索、分支切换、消息编辑/重试、附件上传（显示实时百分比进度）、图片预览、语音输入与朗读；触屏设备上回车为换行（不再误触发送），桌面端保持回车发送；点开会话立即进入该会话并显示输入框，消息继续在后台加载。
- 会话与附件保存在服务器：支持多设备登录，历史会话列表按游标分页，支持重命名、删除、清空。会话条目在移动客户端（APP 的 `DSWAppClient` UA）不显示三个点按钮，长按会话名称约 450ms 打开菜单，菜单固定从手指位置展开，避免受滚动或布局变化影响；网页端与桌面客户端保留三个点按钮，悬停或选中会话时显示。对话区左上角的会话名称可直接点击改名（悬停浅色底、回车或失焦保存、Esc 取消），与官方原版交互一致。
- 删除会话时自动删除不再被引用的附件文件，并清理空目录。
- 消息分段加载：打开会话先加载最近 10 条消息（5 轮）；向上滚动到距离顶部不足 5 轮提问时就提前加载更早的 10 条，不必等贴到最顶端，并保持当前阅读位置；从搜索结果或右侧导航跳转到中间窗口后，只有用户主动向下滚动到底部（含内容不足一屏、无法滚动的情况）才会加载更晚的 10 条，跳转本身不会把后面所有对话一次性拉下来；列表顶部会显示「正在加载更早的对话」，没有更早记录时自动隐藏。
- 会话地址：选中会话后地址栏显示「域名/会话ID」（如 `/3846415473`），全程不整页刷新；刷新页面、粘贴地址或浏览器前进/后退都能直接打开对应会话，新建对话、删除当前会话或导入历史时地址栏自动回到首页。
- 客户端识别：APP 使用固定 User-Agent `DSWAppClient/1.0 (DeepSeekWebAPIChat)`，桌面客户端使用同风格的 `DSWDesktopClient/1.0 (DeepSeekWebAPIChat)`（均可直接作为完整 UA，或追加在标准 UA 末尾）。服务端按固定字符串识别，并通过 `/api/site` 返回 `platform` / `isApp` / `isDesktop` 及对应版本号；网页端在侧边栏显示「下载 APP」入口，APP 与桌面客户端自动隐藏该入口。桌面端目前仅提供识别框架，后续按端开放能力时复用同一套判断。
- 右侧会话导航：桌面端在消息区右缘（距边缘 12px）显示 7 条短横线（一次显示 7 轮对话），间距随屏幕高度自动缩放（常规 32px，过矮时最小 22px）；收起与展开是同一个面板、同一个滚动位置（收起时卡片背景与文字淡出，只留右侧短横），因此每条短横与预览逐行一一对齐，收起后高亮与位置不会重置。鼠标悬浮时卡片与文字渐入，移出时渐隐回短横。每次从精简大纲接口读取 20 条，滚轮直接滚动预览列表（不切换选中会话），滚到距顶部还剩 5 轮提问时自动前插更早的 20 条且不跳动；点击跳转且无高亮动画；跳转后自动加载目标提问所在的消息窗口，并把紧随其后的 AI 回答一并纳入，不会再只看到提问。大纲接口只返回提问 ID、序号与预览，不加载完整聊天记录。
- 回到底部：离开消息底部（向上翻阅历史、跳转到更早的消息）时，输入框右上方出现圆形回底按钮（实色背景 + 细边框 + 轻阴影，与官方一致），点击后直接回到底部并恢复自动跟随；到底后按钮淡出隐藏。
- 品牌展示：左侧边栏顶部在站点名称（如 DSW）左侧显示项目图标（`static/site/favicon.png`），随名称一起省略、随主题自适应。
- 字体自托管：内置 Inter 拉丁字体（`static/site/fonts/inter-latin.woff2`，前端构建时输出为 `static/media/inter-latin.*.woff2`），聊天页与管理后台共用，中文仍回落到系统字体；数字、字母与常用符号统一由该字体按真实字重渲染，不再被系统表情字体接管而显得变粗。项目不引用任何外部 CDN，所有资源随项目一起部署。
- Markdown 加粗兼容：解析器接入 `micromark-extension-cjk-friendly`，在词法层放宽中文/日文/韩文与引号、括号等标点相邻时的强调定界符规则，修复 `**加粗**` 紧邻中文标点时偶尔原样显示的问题（不改动渲染器，适用于流式与历史消息）。
- 会话分享：会话标题栏或会话菜单点击分享后直接进入选择模式，所有消息左侧出现圆形复选框，点击消息任意位置即可选中，用户名与 AI 回复成对勾选，聊天输入框隐藏；选择条左侧提供「全选 / 取消全选」，并固定在消息区底部不随内容滚动；勾选后生成只读快照链接（`/?share={token}`，同时兼容 `/share/{token}`，口令与消息、会话共用统一雪花 ID）；公开分享页可查看所选对话（快照同时保留提问与对应的 AI 回复），消息按段加载（默认每段 20 条，滚到底部自动续载，也可点「加载更多消息」）；页面顶部只显示分享者（不显示会话标题），右上角提供「继续聊」按钮，登录后把快照复制成自己的新会话继续使用，新会话标题固定为「来自分享的会话」；「设置 → 数据管理 → 我的分享链接」可进入二级面板查看与撤销，撤销后记录直接删除，管理后台保留分享管理。
- 对话搜索：侧边栏搜索按钮支持按标题与消息正文检索全部会话；弹窗顶部输入，输入关键词后才展开结果框，点击结果直接打开命中消息所在的 10 条窗口并定位高亮；会话尚未出现在侧边栏分页中时会自动补入列表，目标消息未加载时直接拉取它所在的消息集。
- 会话批量管理：侧边栏「最近」标题右侧的滑块图标进入多选模式，会话前出现圆形复选框，新建对话变为「选择对话 + 关闭」，底部设置替换为置顶与删除，支持全选 / 取消全选与批量置顶 / 删除。
- 会话置顶：会话菜单支持置顶（空心图钉图标）/ 取消置顶、分享与多选，置顶会话固定排在列表最前。
- 撤销某轮对话：只在用户发送的消息操作区提供横向大回旋箭头图标按钮，与复制、编辑等操作并排且不再显示文字，也不再重复出现在 AI 回答上；确认后由服务端在单个事务内删除该轮提问、回答及其后的所有消息（含其他分支），并重新计算会话统计，前端不再需要先补齐全部分页，因此不会出现聊天记录反复滚动或撤销失败。
- Token 用量浮层：AI 回答操作区新增空心数据库图标，点击展示「本轮消耗额度」——按缓存命中、缓存未命中、输出三档列出单价、用量与金额（单价由后台站点设置维护），底部提示「截止到本轮，上下文已占用 X%」；无用量记录时不显示入口。
- 上下文查看：输入框下方「内容由 AI 生成」小字旁的数据库图标入口，浮层中展示整个会话的累计 Token 明细（缓存命中 / 未命中 / 输出与合计费用）以及当前上下文占用比例；会话累计值统计全部分支，切换回答分支或继续生成时只增不减，当前上下文仍按可见分支计算；该行固定高度，按钮出现或消失时页面不再上下跳动。
- 文档路由：`/docs` 左侧文档列表复刻会话列表的结构、悬停过渡、移动端抽屉与响应式行为；列表通过 `GET /api/docs` 只加载元数据，选中文档后再用 `GET /api/docs/{name}` 按需加载正文并缓存，不再一次性下发全部 Markdown；入口统一由 `index.php` 分发，中英文文档采用 `名称.md` / `名称.en.md` 命名，按当前界面语言自动选择对应版本。
- 联网搜索来源图标：搜索结果里的站点图标统一经 `GET /api/site-icon?url=&page=` 由服务端解析、下载并缓存到 `uploads/cache/site-icons`（相对路径先按来源站点、再按 API 基址解析），30 天服务端缓存 + 浏览器长缓存；缺失时返回占位图，不再出现 `/api/files/{uuid}` 的 404。
- 站点图标：可爱的浅紫蓝鲸图标（奶油色肚皮、黑眼白高光、粉色腮红）位于 `static/site/favicon.png` / `favicon.ico`，`index.html` 显式声明；Nginx / Apache / PHP 入口三层都做一年 `immutable` 服务端缓存，`/favicon.ico` 缺失时自动回落到静态图标，AI 或浏览器再次访问不会产生 404。
- 设置中心：新增「用户协议」标签页（用户协议 / 隐私政策入口）；账号页将修改用户名、修改密码改为两个按钮并进入二级面板，退出登录下方新增注销账号；数据管理新增 Token 用量入口（仅保留「查看」入口，不再内嵌预览进度条）、「查看」进入用量二级面板，以及「我的分享链接 → 去管理」；用量面板在总量、输入、输出、会话数、消息数之外新增「预计消费金额」，按站点设置中的缓存未命中输入单价与输出单价估算，并注明实际费用以服务商账单为准。
- 软件下载中心：侧边栏「系统设置」上方保留「下载 APP」入口，弹窗沿用设置弹窗的桌面居中 / 移动端底部弹层风格；左侧为平台分类（后台可增删改），右侧列出该分类下的版本（标准版、自带内核版等），并显示版本号、大小、下载次数、中英文说明与下载文件名。管理后台拆分为「软件下载」与「下载分类」两个页面：分类独立配置中英文名称、标识与排序，分类下仍有版本时禁止删除；版本按平台分组管理，支持上传、编辑、替换安装包与删除。安装包在磁盘上的物理文件名固定为雪花 ID 且**不带后缀**（旧数据首次连接数据库时自动改名迁移），下载时展示的文件名与扩展名由 `download_name` / `original_name` 决定；下载文件名可手动填写，也可由 AI 按「产品名-版本-平台.后缀」标准生成，下载走 `GET /api/downloads/{id}/file`。超过 1MB 的安装包会由后台自动切成 1MB 分片上传再合并，不再受服务器 `post_max_size` / `upload_max_filesize` 限制。下载弹窗新增「下载 / 扫码下载」两个标签页，扫码标签页展示独立下载页 `GET /download` 的二维码，手机扫码即可打开；独立下载页与弹窗复用同一套组件与样式（包括分类、版本列表和标签页），主页仍然使用弹窗下载。后台可用当前管理员账号的 API Key 一键生成英文软件名、英文版本类型、英文说明与规范文件名（Key 可在下载页直接保存并校验）。
- Token 计量：只增不减。会话 Token 采用历史最大值累加，撤销消息、切换分支、删除会话、删除用户都不会让总量回退；已删除会话与已删除用户的用量会先归档再移除。
- 交互动画与官方保持一致：侧边栏展开 / 收起宽度过渡、弹窗淡入上浮、菜单缩放、会话项悬浮过渡、批量操作栏滑入、搜索结果与分享页逐条淡入、搜索跳转短暂高亮，并完整适配 `prefers-reduced-motion`。
- 支持官方格式聊天记录 ZIP 导入（导入即彻底覆盖服务器上的全部会话与附件），导入过程带进度条，并兼容不带索引的旧版归档；导出时始终向服务端读取完整会话（不复用只含分页窗口的本地缓存），再在本地生成 ZIP，避免长会话导出时分支校验失败；导出全程使用同一条连续进度条（读取会话 0-60%，写入 ZIP 60-100%，只增不减，不会走满后重新开始），不上传任何数据到第三方。
- 完整管理后台：用户管理、用户详情（全部字段含明文 API Key、密码哈希、会话与附件统计）、角色 / 状态权限调整、会话查看、分享管理、站点设置、软件下载（平台分类、版本、AI 英文与文件名生成）、CSV 导出；页面切换与详情查看全部局部渲染，不刷新整页，同时把地址栏同步为当前页面。后台页面统一使用路径路由（`/admin/sessions/{id}`、`/admin/users/{id}`、`/admin/downloads`、`/admin/download-platforms` 等），不再依赖 `?page=` 参数；侧边栏在点击时立即切换高亮，不等接口返回。左侧导航复用聊天页侧边栏的品牌区与宽度收放动画（可收起、状态记忆），整栏固定在视口内，页面内容滚动时不会跟着滚走；移动端自动变为带遮罩、铺满整屏的覆盖式抽屉，从抽屉进入子页面后自动收起。所有写操作统一提交到 `/admin/api/action`，成功 / 失败提示由 JSON 结果驱动 toast，不再回写页面参数；安装包上传与替换走 multipart `/admin/api/downloads`，并用 XHR 实时显示上传百分比进度条（大文件自动分片）。用户、会话、分享、下载版本、下载分类以及用户详情中的会话与附件列表全部支持分段加载，翻页只刷新内容片段。会话详情使用与公开分享页一致的只读排版，并按段加载消息（默认每段 20 条，滚动到底部自动续载，也可点「加载更多消息」）。设置页把同类配置归入同一张卡片并用小标题分组，新增「分页与加载」分组，可分别调整会话消息、分享消息、会话列表与右侧导航每次加载的条数。后台与文档页会跟随站点设置的语言与明暗主题。
- 安装向导、404 页与文档页共用 `static/site/ui.css` 的设计令牌与基础组件；管理后台在此基础上单独加载 `static/site/admin.css`，后台布局、导航、表格与表单样式集中在后台模块内，交互集中在 `static/site/admin.js`，不再内联到页面模板。
- 站点名称集中维护：服务端页面通过语言文件 `app/lang/zh-CN.php` + `app/Support/Lang.php` 读取 **DSW / DeepSeekWebAPIChat**，前端默认名称与数据库默认值同步。

## 目录结构

顶层只有「入口文件 + 四个职责单一的目录」：`app/`（后端）、`static/`（前端源码 + 静态资源与构建产物）、`docs/`（文档 + 部署示例）、`uploads/`（运行期数据）。配置在 `uploads/config`（安装生成）、数据库结构在 `app/Install/schema.sql`、前端工程在 `static/frontend`，不再有独立的 `config/`、`database/`、`admin/`、`install/`、`frontend/`、`scripts/` 目录。

```text
.
├── index.php              # 唯一 PHP 入口：首页输出 + API 路由 + 安装/文档/后台/404 分发
├── index.html             # 前端构建产物（由 static/frontend 构建生成，勿手改）
├── .htaccess              # Apache 重写与安全规则（唯一保留在根目录的运行期文件）
├── .gitignore             # 运行期数据、依赖与临时归档的忽略规则
├── LICENSE                # MIT 许可
├── app/                   # 全部后端代码（PHP），Web 层禁止直接访问
│   ├── Admin/             # 管理后台：入口、视图辅助、写操作、JSON 接口、导出与 pages 模板
│   ├── Controllers/       # API 控制器（统一 JSON 通信）
│   ├── Services/          # 会话、附件、导入、验证码、首页渲染、后台数据
│   ├── Support/           # 配置读取、数据库连接、认证、雪花、请求响应、结构迁移
│   ├── Views/             # 服务端渲染的公共页面（404.html）
│   ├── Install/           # 安装向导 install.php + 建表脚本 schema.sql（数据库结构的唯一来源）
│   ├── lang/              # 站点文案（zh-CN.php / en-US.php）
│   └── Dev/               # PHP 内置服务器开发路由
├── static/                # 站点静态资源（对外）；frontend 子目录仅用于源码，Web 层禁止访问
│   ├── frontend/          # 前端工程：package.json、rspack.config.ts、tsconfig.json、src/
│   ├── css/ js/ media/    # 前端构建产物（由 static/frontend 构建输出）
│   └── site/              # 手写站点资源：ui.css（公共设计令牌）、admin.css / admin.js、图标、字体
├── docs/                  # 文档与部署文件
│   ├── README.md          # 文档索引
│   ├── 开发规范 / CHANGELOG / 用户协议 / 隐私政策（均含 .en.md）
│   └── deploy/            # 部署与运维（Web 层禁止访问，PHP 不得引用）
│       ├── nginx-vhost.conf   # Nginx 站点示例（伪静态、PHP 转发、缓存与安全规则）
│       ├── user.ini           # PHP 上传 / 超时限制示例（需要时复制到站点根目录）
│       ├── cleanup-legacy.sh  # 清理旧版本遗留在根目录的 database/ admin/ install/ config/ frontend/ scripts/
│       └── offline.html       # 客户端连不上服务端时展示的静态页（样式内联、无状态码）
└── uploads/               # 运行期数据（不入库，需整目录可写）
    ├── config/            # config.php、installed.lock、schema.version：安装与升级生成
    ├── logs/              # 应用日志
    ├── cache/site-icons/  # 联网搜索结果的站点图标服务端缓存
    ├── apps/              # 管理后台上传的 APP 安装包（雪花 ID 命名，无后缀）
    ├── attachments/{用户ID}/{附件ID}
    └── staging/{用户ID}/  # 历史导入暂存
```

### 关键位置速查

| 想找什么 | 位置 |
| --- | --- |
| 站点配置（数据库账号、站点名等） | `uploads/config/config.php`（安装向导生成，不入库） |
| 数据库表结构与升级迁移 | `app/Install/schema.sql` + `app/Support/Schema.php` |
| API 路由表 | 根目录 `index.php` |
| 后端业务逻辑 | `app/Controllers`（接口）、`app/Services`（领域）、`app/Support`（基础设施） |
| 管理后台 | `app/Admin`（逻辑）+ `static/site/admin.css` / `admin.js`（样式与交互） |
| 前端页面与组件 | `static/frontend/src` |
| 前端构建产物 | `static/css`、`static/js`、`static/media`、根目录 `index.html` |
| 部署配置与运维脚本 | `docs/deploy/` |
| 文档 | `docs/`（索引见 `docs/README.md`） |

> 结构与通信约定：前端只有一个 React 应用，所有动态数据统一通过 `/api/*` 的 JSON 接口读写；后端只有一个 `index.php` 主入口，管理后台作为 `app/Admin` 模块挂在 `/admin/`，页面间切换使用局部 HTML 片段（`X-Admin-Partial: 1`）。`static/frontend/`（前端源码）与 `docs/deploy/`（部署文件）都不对外提供访问，**任何 PHP 代码都不得引用**。

## 环境要求

- PHP 8.1+（需要 `pdo_mysql`、`curl`、`mbstring`、`zip`；无需 `fileinfo`）
- MySQL 5.7+ / MariaDB 10.4+
- Node.js 20+、pnpm 9+（仅构建前端需要）

## 安装

1. 将网站根目录指向本项目根目录（包含 `index.php` 的那一层，不是 `static/frontend/`）。
   - 若面板提供“运行目录”选项，留空或填 `/`，**不要**设为 `/public`、`/static/frontend` 等子目录。
   - 前端产物与接口都使用 `/static`、`/api` 等根路径，因此必须部署在域名根目录；如需部署到子目录，需同步修改前端 `publicPath` 与接口前缀。
2. 确保 `uploads/` 可写（安装向导会自动创建 `uploads/config/` 等子目录）。
3. 浏览器访问 `/install`（或 `/install/`），填写 MySQL 地址、库名、账号密码，创建管理员账号。
   - 安装程序会自动建库、建表、生成 `uploads/config/config.php` 与 `uploads/config/installed.lock`。
   - 若数据库已存在同名库，请确认使用空库或备份后继续。
4. 安装完成后访问 `/` 即可直接进入聊天；未登录时发送消息会引导在设置中登录 / 注册。管理员访问 `/admin/` 登录后台。
5. 导入历史、上传大附件需要更高的 PHP 限制：根目录已不放置 `.user.ini`，示例在 `docs/deploy/user.ini`（复制为站点根目录的 `.user.ini` 即生效）；使用 `docs/deploy/nginx-vhost.conf` 时已通过 `fastcgi_param PHP_VALUE` 设置 512M / 900s，面板站点请在「PHP 配置」中同步，Nginx 还需 `client_max_body_size 512m;`。管理后台上传软件安装包时，超过 1MB 的文件会自动切成 1MB 分片上传再合并，因此即使服务器仍保持默认的 `post_max_size` / `upload_max_filesize` 也能上传大安装包。
6. 从旧版本升级：先执行 `sh docs/deploy/cleanup-legacy.sh`，删除根目录遗留的 `database/`、`admin/`、`install/`、`config/` 与 `.user.ini`；最新版本的对应功能都已收进 `app/`。
7. 已安装站点升级：**只需在浏览器访问一次 `/install`（或 `/install.php`）**，页面会自动执行数据库结构升级并显示结果（当前结构版本写在 `uploads/config/schema.version`）。升级内容包括：
   - 新建 `messages` / `message_files` 表，把 `sessions.data` 里的会话 JSON 拆成行存储（消息 ID 由旧 UUID 重新分配为雪花 ID，并按会话内顺序写入 `seq`）；
   - 旧附件（UUID 命名的物理文件）改名为雪花 ID，并同步 `files` / `session_files` / `staging_files` 里的引用；
   - 下载记录、非 `utf8mb4` 表、历史新增列等历史迁移。

   升级全部成功后会自动删除废弃的 `sessions.data` 列；若数据库账号没有 `CREATE` / `ALTER` 权限，页面会提示失败并保留原数据，授权后刷新本页即可重试。首次数据库连接也会自动跑一遍同样的自愈流程，因此覆盖代码后即便忘记访问 `/install` 也不会因为缺列报 500。
8. 首页由 `index.php` 读取构建产物 `index.html` 后注入站点名称与 `window.__SITE__` 再输出，因此默认首页需优先 `index.php`。

## 前端构建

```bash
cd static/frontend
pnpm install
pnpm build
```

构建产物直接输出到项目根目录的 `index.html` 与 `static/`，与 PHP 接口同源部署，无需额外配置跨域。`pnpm build` 会先清理旧的 `static/css`、`static/js`、`static/media`，避免残留过期产物。

开发调试（可选）：

```bash
# 终端 1：后端（必须带开发路由，否则 /api 路由会 404）
php -S 127.0.0.1:8080 app/Dev/router.php

# 终端 2：前端热更新，/api 与 /admin 自动代理到 8080
cd static/frontend && pnpm dev
```

## API Key 与安全说明

- 用户填写的 API Key 会先调用 DeepSeek `/models` 校验，通过后**明文存入 `users.api_key`**，前端仅拿到 `sk-****后 4 位` 的掩码。
- 所有 DeepSeek 请求都由服务端 cURL 转发，Key 不会下发到浏览器。
- 登录态使用随机 32 字节 Token（Cookie `ds_token`，HttpOnly + SameSite=Lax），数据库只保存 SHA-256 摘要。
- 所有写接口校验 `Origin` 与 `X-CSRF-Token`；登录失败有频率限制。
- 登录 / 注册与后台登录均校验图形验证码：答案仅存 SHA-256，校验后立即销毁，5 分钟过期，错误一次即失效。
- 登录 / 注册必须勾选同意服务协议（文档页 `/docs` 中的「用户协议」），服务端仍会校验账号、密码与验证码。
- 建议生产环境只启用 HTTPS，并限制 `uploads/`、`app/` 的直接访问。Apache 由根目录 `.htaccess` 自动处理；Nginx 可直接使用下方完整配置（按实际域名、项目路径、PHP-FPM socket 和证书路径修改即可）。

### Nginx 完整生产配置

```nginx
# /etc/nginx/conf.d/deepseek.conf
# 使用前按实际环境替换：
#   example.com            域名
#   /var/www/deepseek      项目根目录（包含 index.php 的那一层）
#   /run/php/php8.2-fpm.sock  PHP-FPM socket
#   /etc/letsencrypt/...   SSL 证书路径
# 修改后执行：nginx -t && systemctl reload nginx

# ---------- HTTP：全部跳转 HTTPS ----------
server {
    listen 80;
    listen [::]:80;
    server_name example.com www.example.com;
    return 301 https://$host$request_uri;
}

# ---------- HTTPS：主站 ----------
server {
    listen 443 ssl;
    listen [::]:443 ssl;
    http2 on;                      # 旧版 Nginx 改为：listen 443 ssl http2;
    server_name example.com www.example.com;

    root /var/www/deepseek;
    index index.php index.html;

    # ---------- SSL ----------
    ssl_certificate     /etc/letsencrypt/live/example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/example.com/privkey.pem;
    ssl_protocols       TLSv1.2 TLSv1.3;
    ssl_ciphers         HIGH:!aNULL:!MD5;
    ssl_prefer_server_ciphers off;
    ssl_session_cache   shared:SSL:10m;
    ssl_session_timeout 1d;

    # ---------- 上传、请求体与超时（导入历史 / 大附件 / 安装包 / 长回复） ----------
    client_max_body_size   512m;
    client_body_timeout    900s;
    send_timeout           900s;
    fastcgi_read_timeout   900s;
    fastcgi_send_timeout   900s;

    # ---------- 安全响应头 ----------
    add_header X-Content-Type-Options nosniff always;
    add_header X-Frame-Options SAMEORIGIN always;
    add_header Referrer-Policy strict-origin-when-cross-origin always;
    add_header Permissions-Policy "geolocation=(), microphone=(self)" always;
    add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;

    # ---------- 内部目录与隐藏文件禁止访问 ----------
    location ~ ^/(app|uploads)(/|$) {
        deny all;
    }
    # 前端源码在 static/frontend，部署文件在 docs/deploy
    location ^~ /static/frontend/ {
        deny all;
    }
    location ^~ /docs/deploy/ {
        deny all;
    }
    location ~ /\.(?!well-known) {
        deny all;
    }

    # ---------- 统一入口：安装 / 文档 / 管理后台 / 分享 / 旧协议 / 404 ----------
    location = /install        { rewrite ^ /index.php last; }
    location = /install.php    { rewrite ^ /index.php last; }
    location = /terms          { rewrite ^ /index.php last; }
    location = /terms.html     { rewrite ^ /index.php last; }
    location = /404            { rewrite ^ /index.php last; }
    location = /404.html       { rewrite ^ /index.php last; }
    location = /docs           { rewrite ^ /index.php last; }
    location ^~ /docs/         { rewrite ^ /index.php last; }
    location = /admin          { rewrite ^ /index.php last; }
    location ^~ /admin/        { rewrite ^ /index.php last; }
    location = /share          { rewrite ^ /index.php last; }
    location ^~ /share/        { rewrite ^ /index.php last; }

    # ---------- 静态资源长缓存（构建产物带 hash，可放心 immutable） ----------
    location ^~ /static/ {
        expires 30d;
        add_header Cache-Control "public, max-age=2592000, immutable";
        try_files $uri =404;
    }
    # 网站图标一年缓存，避免 AI / 浏览器反复请求出现 /favicon.ico 404
    location = /favicon.ico {
        expires 365d;
        add_header Cache-Control "public, max-age=31536000, immutable";
        try_files /static/site/favicon.ico =404;
    }
    location = /static/site/favicon.ico {
        expires 365d;
        add_header Cache-Control "public, max-age=31536000, immutable";
        try_files $uri =404;
    }
    location = /static/site/favicon.png {
        expires 365d;
        add_header Cache-Control "public, max-age=31536000, immutable";
        try_files $uri =404;
    }
    location ^~ /static/site/ {
        expires 30d;
        add_header Cache-Control "public, max-age=2592000";
        try_files $uri =404;
    }
    location = /static/site/ui.css {
        expires 7d;
        add_header Cache-Control "public, max-age=604800";
        try_files $uri =404;
    }
    location = /index.html {
        add_header Cache-Control "no-store";
    }

    # ---------- PHP：仅执行真实存在的 PHP 文件 ----------
    location ~ \.php$ {
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param SCRIPT_NAME     $fastcgi_script_name;
        # 根目录不再放 .user.ini，由 Nginx 直接设置 PHP 上传与超时限制
        fastcgi_param PHP_VALUE "upload_max_filesize=512M\npost_max_size=512M\nmax_execution_time=900\nmax_input_time=900\nmemory_limit=256M";
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        fastcgi_buffering off;          # 流式回复必须关闭缓冲
        fastcgi_request_buffering off;  # 大文件上传边收边转发
    }

    # ---------- 其余请求交给唯一入口（SPA / API） ----------
    location / {
        try_files $uri /index.php$is_args$args;
    }

    # ---------- 错误页 ----------
    error_page 404 /404;

    access_log /var/log/nginx/deepseek.access.log;
    error_log  /var/log/nginx/deepseek.error.log;
}
```

> Nginx 环境无需 `.htaccess`；根目录不再放 `.user.ini`，上传与超时限制由上方 `fastcgi_param PHP_VALUE` 与 `client_max_body_size` 覆盖（其它环境可复制 `docs/deploy/user.ini` 到根目录）。若使用子目录部署，需要同步修改前端 `publicPath` 与接口前缀。

### Nginx 虚拟主机版（宝塔 / aaPanel / cPanel 等面板）

无法编辑完整 vhost、只能在面板里填写「伪静态」时，直接使用 [docs/deploy/nginx-vhost.conf](docs/deploy/nginx-vhost.conf)：

- **一、伪静态规则**：整段粘贴到面板「伪静态 / 重写」输入框，已包含路由回退、内部目录防护、静态缓存与上传超时；
- **二、完整 server 块**：适用于可自行编辑站点配置的环境，SSL 由面板接管时用 HTTP 版即可；
- 站点根目录必须是包含 `index.php` 的项目根，PHP 版本 8.1+，首次访问 `/install` 初始化；
- 保存后重启 / 重载 Nginx 生效；若面板提示某行不支持，删掉「上传体积与超时」那几行，改在面板的 PHP 配置中设置 512M 与 900s。

## 访问全站 404 排查

1. **站点根目录 / 运行目录**：根目录必须是含 `index.php` 的项目根；面板的“运行目录”留空或 `/`。指向 `static/frontend/`、`public/` 会导致所有页面 404。
2. **默认首页顺序**：`/` 必须由 `index.php` 输出（PHP 会注入站点信息）。Apache 已由 `.htaccess` 的 `DirectoryIndex index.php index.html` 处理；Nginx 必须配置 `index index.php index.html;`，否则 `/` 会直接返回未经注入的 `index.html`。
3. **Apache 重写**：启用 `mod_rewrite`，并允许 `.htaccess`（`AllowOverride All`）；否则 `/api/*`、无扩展名的前端路由会 404。
4. **Nginx 重写**：`location /` 必须有 `try_files $uri $uri/ /index.php$is_args$args;`。
5. **PHP 内置服务器**：必须使用 `php -S 127.0.0.1:8080 app/Dev/router.php` 启动，不能省略路由脚本。
6. 若只有安装页可访问：确认 `index.html` 与 `static/` 已上传，且没有把应用部署在子目录。
7. 前端不再做任何「查询串兜底」：所有请求固定走 `/api/*` 真实路径，服务端也只按 `REQUEST_URI` 的路径分发。若 `/api/*` 返回 404 或 HTML，说明伪静态没有生效，请按上文检查 `mod_rewrite` / `try_files`，不要再用旧的 `/index.php?_r=...` 形式访问。

## 403 排查

- `/docs` 或 `/admin` 返回 403：通常是服务器没有开启 URL 重写，真实目录被直接命中。管理后台、安装向导、文档页都已合并进 `app/`，统一由根目录唯一入口 `index.php` 按路径分发，**不存在任何目录兜底首页**；请按上文启用 `mod_rewrite`（Apache）或 `try_files`（Nginx）。
- Apache：确认虚拟主机 `AllowOverride All` 且已启用 `mod_rewrite`；修改后重启 Apache。`/docs`、`/admin`、`/install` 均由 `.htaccess` 转发到 `index.php`。
- Nginx：直接使用上方完整配置，`/docs`、`/admin`、`/share` 等前缀都已显式交给 `index.php`，不依赖目录索引。
- 仍然 403 时检查目录权限：Web 用户需要可读 `docs/`、`app/`，`uploads/` 需要可写。

## 错误页

服务端错误页（404 等）位于 `app/Views/404.html`，由 `index.php` 统一输出，与安装向导共用 `static/site/ui.css` 的设计令牌；管理后台在此之上加载 `static/site/admin.css`，配色、控件、圆角与动画保持一致。Apache 通过 `.htaccess` 的 `ErrorDocument 404 /404` 生效；Nginx 使用上文配置中的 `error_page 404 /404;`（`location = /404` 再交给 `index.php`）；开发用的 `app/Dev/router.php` 会把缺失路径交给 `index.php` 处理。

客户端「连不上服务端」时使用的静态页在 `docs/deploy/offline.html`：它不依赖任何外部资源（样式与脚本全部内联）、不设置任何状态码，只用于客户端网络异常 / 服务不可达时自行展示，服务端错误页仍以上述页面为准。

## 文档

文档按职责严格分类，`docs/` 不再存放规划稿或临时方案：

- 文档索引：[docs/README.md](docs/README.md)
- 项目说明：[English README](docs/README.en.md)
- 开发标准：[开发规范](docs/开发规范.md)、[Development standard](docs/开发规范.en.md)
- 变更记录：[更新日志](docs/CHANGELOG.md)、[Changelog](docs/CHANGELOG.en.md)
- 法律条款：[用户协议](docs/用户协议.md)、[隐私政策](docs/隐私政策.md)（均含英文版）

## 管理后台

访问 `/admin/`，使用管理员账号登录。默认管理员在安装向导中创建。

- 概览：用户、会话、消息、Token、附件统计。
- 用户：搜索、创建、角色调整、禁用/启用、重置密码、清除 API Key、删除用户及其数据、导出 CSV。
- 用户详情：查看全部账号字段（含明文 API Key、密码哈希）、会话 / 消息 / Token / 附件统计、会话与附件（均分段加载），并可调整角色、启用/禁用、重置密码、清除 Key 或删除用户。
- 会话：搜索、查看消息与原始 JSON、删除。
- 站点设置：站点名称、公告、是否开放注册、附件大小上限、单用户会话上限、DeepSeek API 地址、Token 单价（缓存命中 / 缓存未命中 / 输出，元 / 百万 tokens）与最大上下文；支持一键「自动获取最大上下文」（调用模型接口后写入，需至少一个用户已配置 API Key）。

## 常用命令

```bash
# PHP 语法检查
find app -name '*.php' -print0 | xargs -0 -n1 php -l

# 前端类型检查与构建
cd static/frontend && pnpm run type && pnpm run build
```

## 数据表

`users`（账号与明文 API Key）、`auth_tokens`（登录令牌）、`sessions`（会话元数据：标题、根消息、消息数、Token 累计、置顶）、`messages`（会话消息：雪花 ID + 会话内 `seq`、分支 `parent_id` / `selected_child_id`、角色与状态、Token 明细、正文 JSON）、`message_files`（消息引用的附件）、`usage_archives`（已删除会话的 Token / 消息 / 会话数归档，保证总用量不因删除而减少）、`files` / `session_files`（附件原件与引用）、`staging_sessions` / `staging_files`（导入暂存）、`download_platforms`（下载平台分类：标识、中英文名称、排序）、`download_versions`（软件版本：所属分类、中英文软件名、中英文版本类型、版本号、磁盘文件名、下载文件名、说明、下载量、排序）、`id_sequence`（雪花序列）、`login_attempts`（登录限流）、`captchas`（图形验证码，只存答案摘要）、`admin_logs`（审计）、`site_settings`（站点配置）。

消息不再整段塞进 `sessions.data`：每条消息一行，`(session_id, seq)` 是主键，`seq` 由服务端在保存时分配并只在会话内递增，翻页就是按 `seq` 取窗口，撤销就是按可见路径删除一段 `seq`。所有「文件」在磁盘上都只以雪花 ID 命名、不带后缀，原始文件名一律回到数据库里查（`files.name`、`download_versions.download_name` / `original_name`）。

`download_platforms` 与 `download_versions` 会在安装后首次连接数据库时由 `app/Support/Schema.php` 自动建表，并预置 Android / iOS / Windows / macOS / Linux / 其他 六个分类；旧版 `app_downloads` 中的记录会在升级时迁移到新表，安装包同步改名为纯雪花 ID；已有站点升级时 `app/Support/Schema.php` 会把 `uploads/apps/` 下「雪花 ID + 后缀」的文件改名为纯雪花 ID 并同步 `file_name`，旧表保留用于回滚。`download_versions.download_name` 用于下载时展示自定义文件名，旧记录会用原始文件名自动回填。安装包保存在 `uploads/apps/`，下载由 `/api/downloads/{id}/file` 输出；大文件分片暂存在 `uploads/apps/.chunks/`，合并成功后自动清理，超过 24 小时的残留分片也会被回收。
