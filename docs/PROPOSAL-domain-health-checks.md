# 提案：域名长期健康检查制度

> 状态：**讨论中（RFC）**  
> 本 PR 只增加设计文档，不修改运行代码，也不执行数据库变更。确认方案后再拆实现 PR。

## 1. 目标

为 FreeDns 上长期使用的域名建立持续的健康检查机制，持续回答三个问题：

1. 这个域名现在还能正常访问吗？
2. 解析、证书、浏览器安全状态是否正常？
3. 出现问题时，应该通知谁、什么时候通知、是否需要人工处理？

检查维度：

| 维度 | 检查内容 |
|---|---|
| **状态** | 综合健康状态：`healthy` / `warning` / `critical` / `unknown` / `pending` |
| **HTTP** | 是否能连接、HTTP 状态码、重定向、响应时间、最终 URL |
| **DNS** | 解析结果是否存在、与 FreeDns 记录/授权 NS 是否一致、是否 NXDOMAIN、是否被外部 NS 接管 |
| **SSL** | 证书是否有效、是否匹配域名、签发者、证书剩余天数、TLS 握手是否成功 |
| **Safe Browsing** | 是否被 Google Safe Browsing 标记为恶意/欺诈/不受欢迎软件 |
| **VirusTotal** | 域名在 VirusTotal 的检测结果、恶意引擎数量、最近分析时间 |

整体体验应接近成熟域名管理平台的“域名健康”面板：用户打开控制台能看到每个域名的健康状态、最近一次检查结果和历史趋势；管理员能看到全局异常和需要人工介入的域名。

## 2. 与现有 abuse_scan 的关系

当前已有 `inc/abuse-scan.php`，它负责：

- 抓取注册域名首页内容；
- 用关键词规则判断色情、赌博、诈骗、违禁等滥用风险；
- 把结果写入 `abuse_scan`，由管理员决定是否处理。

**健康检查不是滥用扫描。** 两者应分开存储、分开调度、分开解释：

| | 滥用扫描 | 健康检查 |
|---|---|---|
| 目的 | 发现违规内容 | 发现可用性/配置/安全问题 |
| 结果 | `clean` / `suspect` / `error` | `healthy` / `warning` / `critical` / `unknown` |
| 处理 | 管理员审核、封禁 | 提醒用户、记录趋势、人工判断 |
| 自动化 | 已有自动封禁开关 | 本期建议**只预警，不自动停用** |

可以复用现有基础设施：

- `alert-cron.php` / `renewal-cron.php` 的 cron 鉴权和汇总模式；
- `abuse_scan_host_ok()` 这类私网/回环地址拦截逻辑（建议抽成公共的 `safe_url_host()`）；
- `site_messages` 站内消息和邮件偏好设置；
- 后台健康页的表格/筛选风格。

但健康检查要做自己的表，避免和滥用扫描的 `abuse_scan` 混在一起导致误判。

## 3. 检查项定义

### 3.1 状态

综合状态由各子检查聚合，默认规则：

| 综合状态 | 示例条件 |
|---|---|
| `healthy` | HTTP 2xx/3xx，DNS 正常，SSL 正常，Safe Browsing 干净，VirusTotal 正常（若启用） |
| `warning` | HTTP 4xx、证书 14 天内到期、DNS 与登记记录不一致、Safe Browsing 未启用 |
| `critical` | HTTP 5xx/连接失败、DNS NXDOMAIN、证书已过期/域名不匹配、Safe Browsing 命中、VirusTotal 多引擎报毒 |
| `unknown` | 外部 API 配额耗尽、网络超时、尚未检查 |
| `pending` | 新域名还没做第一次检查 |

阈值必须允许管理员配置，不能写死在代码里。

### 3.2 HTTP

- 默认检查 `https://域名/`，失败时再试 `http://域名/`；
- 记录：HTTP 状态码、重定向链（最多 3 跳）、最终 URL、连接耗时/总耗时、错误原因；
- 超时建议 5–8 秒，响应体上限 200 KB（健康检查只需状态，不需要抓整页）；
- 不跟随到私网地址，不跟随到非 http/https 协议；
- 遇到 Cloudflare/WAF 的 403/503 时，不应直接判死：需要连续失败或人工复核。

需要讨论：是否允许用户关闭 HTTP 检查（例如纯 DNS 记录、内网用途、只做 MX/TXT 的域名）。

### 3.3 DNS

- 检查域名是否可解析，A/AAAA/CNAME 是否存在；
- 对比 FreeDns 当前记录和公共解析结果；
- 检查 NS 委派是否正常；
- 对外部 NS 接管、CNAME 指向失效、NXDOMAIN、解析到私网地址等情况给出说明；
- 不把“只有 TXT/MX、没有 A 记录”简单判为失败，应按域名用途区分。

需要讨论：期望值以 FreeDns 表里的记录为准，还是以实际权威解析为准？外部 NS 域名是否跳过 DNS 对比？

### 3.4 SSL

- 证书有效期、剩余天数、主机名匹配、链是否完整、TLS 握手结果；
- 建议阈值：剩余 ≤ 14 天 `warning`，≤ 7 天 `critical`，已过期 `critical`；
- 对没有 HTTPS 的域名，记录为 `not_applicable` 或 `warning`，由管理员/用户决定是否视为异常；
- 不绕过证书校验（健康检查本身不能使用 `CURLOPT_SSL_VERIFYPEER=false`）。

### 3.5 Safe Browsing

- 可选功能，默认关闭，由管理员配置 Google Safe Browsing API Key；
- 只把域名发送给 Safe Browsing Lookup API，不上传页面内容；
- 结果缓存至少 12–24 小时，避免重复请求；
- API Key 只保存在服务端，不进入浏览器、不进入 Git；
- 外部 API 超时/配额不足时返回 `unknown`，不得当成“安全”或“恶意”。

### 3.6 VirusTotal

- 可选功能，默认关闭，由管理员配置 VirusTotal API Key；
- 使用域名报告接口（按实际可用 API 版本实现），缓存 24 小时；
- 记录：检测引擎总数、恶意引擎数、可疑数、最近分析时间、报告链接；
- 免费 API 有严格请求配额，必须做队列、缓存和每日预算控制；
- VirusTotal 结果只作为风险信号，不能单独触发自动封禁。

## 4. 数据模型（建议）

只新增表，不修改现有业务表字段。

```sql
-- 每个域名当前健康摘要，一行
CREATE TABLE IF NOT EXISTS domain_health (
  domain_id             INT UNSIGNED NOT NULL,
  status                ENUM('healthy','warning','critical','unknown','pending') NOT NULL DEFAULT 'pending',
  http_state            ENUM('ok','redirect','client_error','server_error','failed','skipped','unknown') NOT NULL DEFAULT 'unknown',
  http_code             INT NOT NULL DEFAULT 0,
  http_ms               INT NOT NULL DEFAULT 0,
  http_final_url        VARCHAR(255) NOT NULL DEFAULT '',
  dns_state             ENUM('ok','mismatch','nxdomain','failed','skipped','unknown') NOT NULL DEFAULT 'unknown',
  ssl_state             ENUM('ok','expiring','expired','mismatch','failed','skipped','unknown') NOT NULL DEFAULT 'unknown',
  ssl_expires_at        DATETIME DEFAULT NULL,
  safe_browsing_state   ENUM('clean','flagged','unknown','disabled') NOT NULL DEFAULT 'disabled',
  virustotal_state      ENUM('clean','flagged','unknown','disabled') NOT NULL DEFAULT 'disabled',
  virustotal_malicious  INT NOT NULL DEFAULT 0,
  detail                TEXT,
  checked_at            DATETIME DEFAULT NULL,
  changed_at            DATETIME DEFAULT NULL,
  next_check_at         DATETIME DEFAULT NULL,
  consecutive_failures  INT NOT NULL DEFAULT 0,
  PRIMARY KEY (domain_id),
  KEY idx_health_status (status),
  KEY idx_health_next (next_check_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 历史记录，用于趋势和排查；按保留期清理
CREATE TABLE IF NOT EXISTS domain_health_history (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  domain_id   INT UNSIGNED NOT NULL,
  status      VARCHAR(16) NOT NULL,
  checks_json TEXT,
  created_at  DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_health_history_domain (domain_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 状态变化的通知去重/记录
CREATE TABLE IF NOT EXISTS domain_health_events (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  domain_id   INT UNSIGNED NOT NULL,
  from_status VARCHAR(16) NOT NULL,
  to_status   VARCHAR(16) NOT NULL,
  reason      VARCHAR(255) NOT NULL DEFAULT '',
  notified_at DATETIME DEFAULT NULL,
  created_at  DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_health_event_domain (domain_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

> 上表是提案，不是可直接执行的迁移；实际实现前需要评估字段长度、索引、历史表增长和清理策略。

## 5. 调度制度

不能每分钟把所有域名扫描一遍。建议分层调度：

| 状态 | 检查间隔 |
|---|---|
| `healthy` | 6–24 小时 |
| `warning` | 1–2 小时 |
| `critical` | 15–30 分钟，并设置退避上限 |
| `unknown`（外部 API 失败） | 1–6 小时，受配额限制 |
| 新注册域名 | 注册后 10 分钟做第一次检查，随后进入正常周期 |

其他约束：

- 单次 cron 限制检查数量，例如每轮 25–100 个域名；
- 用 `next_check_at` 队列，不按 ID 顺序全表扫；
- 增加运行锁，避免多个 cron 重叠；
- 对同一域名设置最小间隔，防止手动“立即检查”被刷；
- 外部 API（Safe Browsing/VirusTotal）单独预算，优先保证本地 HTTP/DNS/SSL 检查；
- 保留期建议：摘要永久，历史 30–90 天，事件 90 天；可由管理员配置。

## 6. 用户与后台界面

### 用户控制台

- “我的域名”列表增加健康状态点；
- 域名详情页显示 6 个检查项（状态、HTTP、DNS、SSL、Safe Browsing、VirusTotal）以及最近检查时间；
- 对异常项显示可操作建议，例如：
  - `SSL 剩余 6 天` → 提醒续签证书；
  - `DNS 无 A/AAAA` → 检查解析记录；
  - `HTTP 522` → 检查源站/代理；
  - `Safe Browsing 命中` → 提示用户检查页面并申诉；
- “立即检查”按钮需限频，且只入队，不阻塞当前请求。

### 管理后台

- 健康总览：健康/警告/严重/未知数量；
- 筛选：按后缀、用户、状态、最近检查时间；
- 查看单域名历史；
- 设置开关、间隔、阈值、API Key、通知策略；
- 外部检查的配额使用情况；
- 不提供“根据健康状态一键批量封禁”的默认按钮；如需处置，沿用现有 abuse/hold 流程并记录原因。

## 7. 通知制度

只做**状态变化通知**，不做每次检查都发邮件：

- `healthy → warning/critical`：通知持有人；
- `critical → healthy`：恢复通知；
- `critical` 连续多次：只在状态或原因变化时再次通知，避免刷屏；
- 管理员每日/每周摘要；
- 通知渠道复用站内消息 + 邮件偏好；
- 通知去重记录在 `domain_health_events`；
- 新注册域名第一次检查失败时，先观察 2–3 次再通知，避免部署过程误报。

## 8. 与处置制度的关系

建议初期采取 **“只报告、不自动处罚”**：

- HTTP 5xx、证书过期、DNS 失败：提醒 + 记录，不直接停用；
- Safe Browsing / VirusTotal 命中：进入管理员复核队列，不自动停用；
- 连续严重异常：由管理员决定是否暂停、等待整改或转 abuse 流程；
- 任何停用操作必须保留审计日志、原因和恢复方式。

原因：外部检测、DNS 传播、CDN/WAF 和源站维护都会产生误报，自动停用成本高，且会伤害正常用户。

## 9. 隐私、安全与成本

### 隐私

- 启用 Safe Browsing / VirusTotal 意味着把域名发送给第三方服务；
- 在隐私政策和后台设置中明确说明，默认关闭或至少显式同意；
- 不上传页面内容、不发送用户邮箱，只发送被检查域名；
- 结果缓存并限制保留时间。

### 安全

- HTTP/SSL 检查必须阻止私网、回环、链路本地、保留地址，防止 SSRF；
- 限制重定向跳数、响应大小、超时和并发；
- 不允许管理员/用户填写任意 URL 让服务器请求；
- Safe Browsing / VirusTotal 的 API Key 只放服务端，绝不能进入仓库或前端；
- 后台配置页面只显示掩码，操作写审计日志。

### 成本与配额

- HTTP/DNS/SSL 由本站执行，主要成本是带宽、CPU 和日志；
- 外部 API 有免费配额和速率限制，需要：
  - 缓存（Safe Browsing ≥12h，VirusTotal ≥24h）；
  - 每日预算；
  - 只有开启对应功能且配置 Key 时才调用；
  - 配额耗尽时降级为本地检查，状态显示 `unknown`，不影响主流程。

## 10. 分阶段落地建议

**Phase 0：讨论（本 PR）**

- 确认是否要做、检查项范围、隐私策略、通知策略和自动化边界。

**Phase 1：本地检查 + 只读界面**

- 新增领域健康模块、cron、CLI、数据库表；
- 先实现 HTTP/DNS/SSL 三项；
- 后台/用户控制台只读展示；默认关闭或灰度开启；
- 不调用第三方 API，不发通知。

**Phase 2：通知与历史**

- 状态变化事件、站内消息/邮件通知；
- 历史趋势、管理员筛选、配额统计。

**Phase 3：外部安全数据**

- Safe Browsing、VirusTotal 可选接入；
- 配额预算、缓存、隐私确认；
- 结果进入管理员复核队列。

**Phase 4：处置联动（另议）**

- 只有在积累足够运行数据、误报率可控后，才讨论是否自动暂停；不应默认开启。

## 11. 需要讨论的问题

1. **范围**：所有 active 域名都检查，还是从新注册/即将到期/被举报的域名开始灰度？
2. **频率**：healthy 域名多久检查一次？6 小时、24 小时还是更长？9,000+ 域名的扫描负载能否接受？
3. **状态是否公开**：健康状态只给持有人和管理员，还是允许公开展示？
4. **自动处置**：是否接受本期只通知不自动停用？以后是否要基于 health 自动暂停？
5. **Safe Browsing / VirusTotal 的启用方式**：全局管理员开关，还是用户自己选择开启？API Key 由站点出还是用户自带？
6. **外部结果的价值**：Safe Browsing 命中/ VirusTotal 报毒是仅进健康页，还是同时进入现有 abuse 复核队列？
7. **DNS 判定**：外部 NS 托管、纯 TXT/MX 用途、CDN 代理、DNS 传播延迟如何处理，避免误报？
8. **通知对象与频率**：只通知持有人，还是同时通知管理员？恢复通知是否发送？是否合并日报？
9. **历史保留**：保留 30、90 还是 365 天？是否需要导出？
10. **与滥用扫描的关系**：是否把健康检查作为 abuse_scan 的补充信号？两者结果如何展示给管理员？

## 12. 预期收益

- 用户更早发现证书/解析/HTTP 问题，减少“域名打不开但不知道原因”的工单；
- 管理员能看到哪些域名长期不可用、证书快过期或被外部安全服务标记；
- 为续期提醒、滥用处置和域名质量评估提供长期数据；
- 把“一次性注册”升级为“长期可观测的域名服务”。

## 13. 不做什么

- 本 PR 不实现代码、不新增数据库表、不改 cron；
- 不自动暂停、不自动删除、不自动封禁；
- 不把 Safe Browsing/VirusTotal 结果当作唯一依据；
- 不上传页面内容、不采集用户隐私数据；
- 不引入新的前端框架或外部资源。
