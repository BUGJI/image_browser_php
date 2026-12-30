> 此项目同样有同类型桌面端软件，针对本地体验进行全面优化：[image_browser](https://github.com/BUGJI/image_browser)

> QQ交流群 [1064353699](https://qm.qq.com/q/bI7nX30tFK)

# PHP 快速图片浏览器

一个基于 **PHP + 原生 JavaScript** 的高性能 Web 图片浏览器,面向**数万张图片**的大型素材库。

瀑布流/正方形虚拟滚动、递归目录树、全局搜索、灯箱预览

<img width="750" height="400" alt="image" src="https://github.com/user-attachments/assets/ac71437f-a161-4585-b2a2-7ddac47d6da6" />

---

## ✨ 核心功能

### 🖼️ 高性能图片浏览
- **虚拟化瀑布流布局** —— 仅渲染可视区域图片,轻松应对数万张图片
- **懒加载 + 骨架屏** —— 缩略图按需加载,加载中显示占位动画
- **自动高度修正** —— 图片加载完成后自动校正卡片高度,防止布局跳动
- **双视图模式** —— **瀑布流**(按原始比例) / **正方形**(固定方格,图片 `object-fit: cover` 等比裁剪填满),工具栏一键切换并记忆
- **可调缩放 (0.5x ~ 7x)** —— 滑块实时调整缩略图大小,布局自动重排
- **文件夹 README 预览** —— 自动识别并渲染**子文件夹**下的 `README.md/txt`,支持 Markdown 渲染

### 📁 智能目录树
- **递归文件夹树** —— 递归扫描 `webp_cache` 目录,显示层级结构
- **图片计数** —— 每个文件夹显示包含图片数量(含子文件夹)
- **折叠/展开持久化** —— 折叠状态保存到 `localStorage`,刷新保持
- **文件夹筛选** —— 实时搜索过滤文件夹名称
- **一键刷新/清除缓存** —— 强制重新扫描目录,清理本地缓存

### 🔍 图片搜索
- **全局模糊搜索** —— 按文件名搜索所有文件夹图片
- **实时防抖** —— 300ms 防抖,输入即搜
- **结果计数** —— 显示搜索结果数量

### 🔍 灯箱预览
- **全屏查看** —— ESC/关闭按钮关闭;未缩放时点击图片外的空白区域也可返回主界面
- **键盘导航** ←/→ 切换(自动跳过 README 等非图片项),双击重置缩放
- **鼠标滚轮缩放** —— 以鼠标为中心缩放 (0.25x ~ 10x)
- **拖拽平移** —— 缩放后按住鼠标拖动查看大图
- **原图加载** —— 点击「原图模式」加载高清原图(本地原图模式直接读取本地文件;WebDAV 同步模式由服务器代理远程原图)
- **图片信息** —— 显示文件名、尺寸、格式、大小、修改时间

### 🎨 交互体验
- **亮/暗主题切换** —— 一键切换,状态持久化
- **响应式布局** —— 侧边栏移动端抽屉式打开,桌面端固定
- **Toast 提示** —— 操作反馈(成功/错误/信息),自动消失
- **键盘快捷键** —— ESC 关灯箱,←/→ 切图

---

## 💾 两种存储模式

程序把**所有图片都放在网站内的 `webp_cache/` 目录**里。图片从哪来,由 `.env` 中的 `STORAGE_MODE` 决定,二选一:

| 模式 | 值 | 图片来自哪里 | 适合场景 |
|------|----|--------------|----------|
| **本地原图模式** | `local` | 你手动放进 `webp_cache/` 的原图 | 图片已经在本机 / 服务器上,不想连接任何远程服务 |
| **WebDAV 同步模式** | `webdav` | 从远程 WebDAV(NAS / 网盘等)拉取并压缩进 `webp_cache/` | 图片存放在远程 WebDAV 上 |

```bash
# .env
STORAGE_MODE=local    # 本地原图模式
# 或者
STORAGE_MODE=webdav   # WebDAV 同步模式
```

**本地原图模式(local)—— 最简单的上手方式**

1. 在 `webp_cache/` 下**新建一个子文件夹**(例如 `webp_cache/我的素材/`)
2. 把图片(png / jpg / jpeg / webp / gif)和可选的 `README.md` 放进去
3. 打开网站即可浏览;若没有更新,到 `admin.php` 点「🔄 强制重建目录树」

**WebDAV 同步模式(webdav)**

1. 在 `.env` 中填写远程地址与账号:`WEBDAV_BASE_URL`、`WEBDAV_USERNAME`、`WEBDAV_PASSWORD`
2. 打开 `admin.php`,在「🔄 WebDAV 同步任务」卡片点「▶ 增量同步」,等待完成
3. 远程图片会被压缩后写入 `webp_cache/`,并自动显示在网站上

> ⚠️ 无论选哪种模式,图片和 README 都必须放在 `webp_cache/` 的**子文件夹**里;直接放在根目录的文件不会被目录树列出、也不会显示。需要分类就建多个子文件夹(支持多层嵌套)。

---

## 🔄 WebDAV 同步

> 仅在 `STORAGE_MODE=webdav` 时可用。

把远程 WebDAV 上的图片下载到服务器并压缩为 webp,存入 `webp_cache/`。

### 同步配置(admin 面板)
白名单扩展名、黑名单、压缩质量、最大宽度都在 `admin.php` 的「WebDAV 同步任务」卡片里设置,点「💾 保存配置」后立即生效(无需手动改 `.env`)。
- **黑名单**:按目录 / 文件名匹配(任意层级同名,如 `.seekMeta`、`Thumbs.db`),逗号分隔。

### 增量 / 全量
| 模式 | 行为 | 使用场景 |
|------|------|----------|
| **增量** | 只下载新增或变化的文件 | 日常更新 |
| **全量** | 忽略已有记录,重新下载并压缩全部文件 | 第一次同步 / 想全部重新压缩 |

> 受服务器禁用后台进程限制,Web 面板同步采用前端分批轮询,**转换期间请勿关闭页面**;中途关闭可重开页面点「增量同步」断点续传。

### 压缩策略
- 图片(png/jpg/jpeg/webp):下载 → 等比缩放(宽 > max_width 时)→ 压缩 webp → 命名 `xxx.原扩展.webp`
- gif:直接复制保留动画(转 webp 会丢动画)
- md/txt 等:原样复制

### 远端删除对账
- 每次同步扫描都会记录观察到的远端文件;只有「完整扫描且无失败目录」的同步完成后才会生成对账报告:
  新增 / 变化 / 远端缺失 / 未变。
- 默认策略 **`report`(仅报告)**:不会删除本地图片，也不会自动改 manifest;可在 admin 面板查看远端缺失列表。
- 可配置策略:
  - `prune_manifest`:完整扫描后自动从 manifest 移除远端已不存在的条目(保留本地图片)
  - `delete_local`:完整扫描后自动移除 manifest 条目并删除对应本地图片(危险，保存配置时需二次确认)
- 也可在 admin 面板点击「🧹 清理孤立 manifest 条目」:仅按最近一次完整扫描报告清理 manifest 条目，**不会删除本地图片**;同步任务运行中不允许清理。
- 中断/取消/存在扫描失败目录的任务不会进行删除判定，避免把未扫描到的文件误判为远端删除。

---

## 🏗️ 技术架构

### 后端
| 文件 | 功能 |
|------|------|
| `api.php` | **统一接口**:目录树 / 图片列表 / 搜索 / README / 缩略图 / 原图(路径校验、并发缓存锁、流式代理) |
| `admin.php` | Admin 管理面板(会话/CSRF、缓存状态与管理、WebDAV 同步任务、删除对账报告) |
| `sync_webdav.php` | WebDAV 同步引擎(原子任务锁、原子写入、增量/全量、远端删除对账) |
| `lib/fs.php` | 原子文件写入 / JSON 读写 / flock 文件锁 |
| `lib/paths.php` | 统一相对路径校验、realpath 根目录约束、符号链接防护 |
| `lib/webdav.php` | WebDAV 客户端(TLS 校验、安全重定向、PROPFIND/下载、流式原图代理) |
| `lib/security.php` | 安全会话 Cookie、CSRF、登录限流 |
| `lib/sync.php` | 同步对账纯函数与孤立 manifest 清理 |
| `env.php` | 轻量 .env 加载器 |
| `.env` / `.env.example` | 环境配置(WebDAV 凭据、ADMIN_TOKEN、STORAGE_MODE),复制 example 为 .env 填写 |
| `.htaccess` | 拒绝所有点文件与私有运行时文件直接访问(仅放行 `.well-known/`),兼容 Apache |
| `.gitignore` | 忽略 .env、运行时缓存/锁等,防止误提交 |

`api.php` 动作一览:

| 请求 | 返回 | 说明 |
|------|------|------|
| `api.php?action=getTree` | JSON | 目录树(可加 `&refresh=true` 强制重建) |
| `api.php?action=getImages&path=目录` | JSON | 文件夹图片列表 |
| `api.php?action=search&keyword=词` | JSON | 文件名搜索(支持 `*` `?`) |
| `api.php?action=readme&path=目录` | JSON | 文件夹 README(md/txt) |
| `api.php?action=thumb&path=文件` | 图片 | 缩略图,读取本地 `webp_cache` |
| `api.php?action=original&path=文件` | 图片 | 原图,按 `STORAGE_MODE` 本地读取或远程代理 |

### 前端
```
js/
├── main.js                 # 入口
├── app.js                  # App 主控制器
├── core/
│   ├── Config.js           # 配置常量
│   ├── EventBus.js         # 事件总线
│   ├── Store.js            # 状态管理
│   └── Storage.js          # localStorage 封装(TTL/LRU)
├── services/
│   ├── ApiService.js       # 统一 API 调用
│   └── ImageService.js     # 原图预加载
├── components/
│   ├── Sidebar.js          # 侧边栏目录树
│   ├── MasonryGrid.js      # 瀑布流网格
│   ├── Lightbox.js         # 灯箱预览
│   └── ReadmeDisplay.js    # README 渲染
└── utils/helpers.js        # 工具函数
```

---

## 🚀 快速开始

### 环境要求
- **PHP 7.4+**(需开启 `curl`、`gd` 扩展;WebDAV 同步需 `simplexml`)
- 现代浏览器(支持 ES Modules、IntersectionObserver、AbortController)

### 部署(以「本地原图模式」为例)
```bash
# 1. 复制配置模板
cp .env.example .env
# 2. 编辑 .env:
#    - 设置 ADMIN_TOKEN(后台管理口令,请改成随机字符串)
#    - 设置 STORAGE_MODE=local(本地原图模式)
#    - 若用 WebDAV 同步模式,再填 WEBDAV_BASE_URL / WEBDAV_USERNAME / WEBDAV_PASSWORD
# 3. 把项目放到 PHP 服务器目录(Apache / Nginx 均可;PHP 内置服务器仅用于本地开发)
# 4. 在 webp_cache/ 下新建子文件夹,放入图片 / README(根目录文件不会显示,结构见下)
# 5. 启动服务(仅本地开发示例)
php -S localhost:8080 -t .
# 6. 浏览器打开 http://localhost:8080
# 7. 管理面板 http://localhost:8080/admin.php(登录口令即 .env 中的 ADMIN_TOKEN)
```

### Web 服务器安全配置(必读)

项目会在站点根目录产生私有运行时文件:`.env`、`.folder_tree_cache.json`、`.images_meta_cache.json`、`.name_index_cache.json`、`.sync_config.json`、`.sync_state.json`、`.sync_manifest.json`、`.sync_reconcile.json`、`.sync_cancel.json`、`.login_throttle.json` 以及各类 `.lock` / 临时文件。

- **Apache**:项目自带 `.htaccess` 已拒绝所有点文件与点目录(仅放行 `.well-known/`)并显式拒绝 `env.php`;需确认 Apache 允许 `.htaccess` 生效(`AllowOverride All` 或至少 `FileInfo Options`)。
- **Nginx**:不会读取 `.htaccess`,请务必在站点配置中添加等价规则:

```nginx
# 拒绝所有点文件/点目录,仅放行 .well-known
location ~ /\.(?!well-known/) {
    deny all;
    return 404;
}
# 拒绝环境加载器
location = /env.php {
    deny all;
    return 404;
}
```

- **PHP 内置服务器(`php -S`)**:仅用于本地开发/调试,不读取 `.htaccess`,会直接暴露 `.env` 和同步状态文件,**切勿用于生产或公网环境**。
- 建议生产环境通过 HTTPS 访问(安全 Cookie 会仅在 HTTPS 下启用 `Secure` 属性)。

### 部署后验证

```bash
# 以下请求都应返回 403/404,而不是文件内容
curl -i https://your.site/.env
curl -i https://your.site/.sync_state.json
curl -i https://your.site/env.php
```

### 自动化测试

```bash
# 单元测试：路径校验、原子写入/锁、对账与 manifest 清理、WebDAV 工具、CSRF/限流
php tests/run_tests.php
# HTTP 集成测试（需 curl / gd 扩展）：路径穿越、流式原图代理、会话/CSRF、同步/对账/清理
php tests/http_integration.php
```

### 目录结构要求

```
image_browser/
├── webp_cache/                    # 图片根目录(缺失会自动创建)
│   ├── 分类A/                     # ← 必须新建子文件夹,图片/README 放这里
│   │   ├── image1.webp
│   │   ├── image2.png
│   │   └── README.md              # 可选:该文件夹的说明(md/txt)
│   └── 分类B/
│       └── 子分类/                # 支持多层嵌套
│           └── image3.jpg
├── api.php
├── index.html
├── js/
└── css/
```

> ❌ 错误:`webp_cache/封面.png`、`webp_cache/README.md` —— 根目录文件不会被目录树列出,也不会显示
> ✅ 正确:先建一个子文件夹(如 `webp_cache/我的素材/`),再把图片与 README 放进去

## ⌨️ 快捷键

| 按键 | 功能 |
|------|------|
| `ESC` | 关闭灯箱 / 关闭移动端侧边栏 |
| `←` / `→` | 灯箱切换上/下一张 |
| `滚轮` | 灯箱缩放(以鼠标为中心) |
| `双击图片` | 重置灯箱缩放/位置 |

---

## ⚙️ 配置说明

`js/core/Config.js` 中可调整:
```js
export const CONFIG = {
  API_BASE: '',                    // API 基础路径(同源留空)
  ORIGINAL_IMAGE_ENDPOINT: 'api.php?action=original',
  ENDPOINTS: {
    TREE: 'api.php?action=getTree',
    IMAGES: 'api.php?action=getImages',
    SEARCH: 'api.php?action=search',
  },
  CACHE_TTL: {
    TREE: 30 * 24 * 60 * 60 * 1000,  // 目录树缓存 30 天
    IMAGES: 30 * 24 * 60 * 60 * 1000, // 图片列表缓存 30 天
  },
};
```

`.env` 关键项:

| 变量 | 说明 |
|------|------|
| `STORAGE_MODE` | 存储模式:`local`(本地原图,直接展示) / `webdav`(从远程 WebDAV 同步) |
| `WEBDAV_BASE_URL` | 原图代理的远程 WebDAV 根目录(含空格/中文会自动编码,仅 webdav 模式) |
| `WEBDAV_USERNAME` / `WEBDAV_PASSWORD` | WebDAV 凭据 |
| `WEBDAV_CA_BUNDLE` | 可选:自定义 CA 证书 bundle 路径(默认使用系统 CA,所有 WebDAV 请求默认校验证书与主机名) |
| `WEBDAV_INSECURE_TLS` | 仅开发/自签证书环境:设为 `1` 可跳过 TLS 校验(默认 `0`,开启后 Admin 面板会显示警告) |
| `ADMIN_TOKEN` | Admin 面板管理口令(强随机值) |
| `SYNC_BATCH_SIZE` | 同步每批处理文件数(白名单/黑名单/质量/最大宽度/删除策略请在 admin 面板设置) |

### 同步与安全行为说明

- 同步状态修改接口(`list` / `run` / `cancel` / 保存配置)仅接受 `POST`,并校验会话绑定 CSRF Token;`status` 与配置读取保持 `GET`。
- 同步任务使用原子锁:同一时间只允许一个同步任务/worker(Web 与 CLI 共用锁),重复启动返回冲突,不会覆盖正在运行的任务。
- state / manifest / config / 对账报告与转换后的图片均通过临时文件 + 原子替换写入,中断不会留下截断 JSON 或损坏图片。
- Admin 登录成功后轮换 Session ID,Cookie 使用 `HttpOnly` / `SameSite=Lax`,HTTPS 下自动加 `Secure`;支持空闲/绝对超时、退出销毁会话与失败登录渐进延迟。
- 所有文件路径通过 `realpath` + 目录边界校验并拒绝符号链接逃逸;原图代理流式转发、支持 `Range`/`HEAD` 与 `416`。

---

## 📦 缓存机制

| 缓存项 | Key 前缀 | TTL | 存储位置 | 备注 |
|--------|----------|-----|----------|------|
| 目录树 | `folder_tree` | 30 天 | localStorage | 超 500KB 不缓存 |
| 文件夹图片 | `folder_images_{path}` | 30 天 | localStorage | 超 500KB 不缓存 |
| 后端目录树缓存 | `.folder_tree_cache.json` | 30 天 | 服务器文件 | 单次遍历、仅文件夹节点 |
| 后端图片元数据缓存 | `.images_meta_cache.json` | 30 天 | 服务器文件 | 避免重复 getimagesize |
| 折叠状态 | `collapsed_folders` | 永久 | localStorage | Set 序列化(首次默认全折叠) |
| 主题 | `theme` | 永久 | localStorage | 'light'/'dark' |
| 视图模式 | `view_mode` | 永久 | localStorage | 'masonry'(瀑布流)/'grid'(正方形) |
| 缓存更新时间 | `cache_updated_at` | 30 天 | localStorage | 底部「清除缓存」旁显示 |
| 原图预加载 | - | 会话期 | Memory (Map) | LRU 最大 50 张 |

> 存储配额接近时自动清理过期项(`Storage.cleanExpired()`),不做 LRU 淘汰以保护折叠状态。

---

## 🐛 常见问题

**Q: 放进 `webp_cache` 的图片 / README 不显示?**  
A: 大概率是放在了**根目录**。请先在 `webp_cache/` 下新建一个**子文件夹**,把图片和 `README.md` 放进去,再到 admin 面板点「强制重建目录树」。根目录下的文件不会被目录树列出。

**Q: 图片不显示/404?**  
A: 检查 `webp_cache` 目录权限、`api.php?action=thumb` 路径解析、`open_basedir` 限制。

**Q: 缩略图模糊?**  
A: 缩略图由 `api.php?action=thumb` 直接读取本地 `webp_cache` 文件,非临时压缩。如需压缩可先跑 WebDAV 同步(admin 面板)生成 webp 缩略图。

**Q: 原图加载失败?**  
A: 确认 `.env` 的 WebDAV 凭据正确;路径含空格/中文时脚本会自动百分号编码,无需手动转义。

**Q: WebDAV 同步偶发失败?**  
A: 同步采用前端分批轮询,单请求需在 300s 内完成;请只保留一个 admin 页面,转换期间勿关闭页面。

**Q: 想换端口/域名?**  
A: 修改 `Config.js` 中 `API_BASE`;跨域需配置 PHP `Access-Control-Allow-Origin`。

---

## 📄 许可证
MIT License — 仅供学习交流。
