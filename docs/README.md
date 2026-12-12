# 文档索引

本目录只保留四类长期维护的文档，不再存放规划稿、临时方案或过期路线图。项目完整说明以根目录的 [README](https://github.com/kute0213/dsw/blob/main/README.md) 为准。

## 项目说明

- [English README](README.en.md)：功能、部署、使用与目录结构的英文版本。
- 根目录 `README.md`：中文项目说明、安装、部署、管理与安全配置。

## 开发标准

- [开发规范](开发规范.md)：架构、目录、接口、视觉、安全与提交规则。
- [Development standard](开发规范.en.md)：英文版本。

## 变更记录

- [更新日志](CHANGELOG.md)：按日期倒序记录用户可见变更。
- [Changelog](CHANGELOG.en.md)：英文版本。

## 法律条款

- [用户协议](用户协议.md) / [Terms of Service](用户协议.en.md)
- [隐私政策](隐私政策.md) / [Privacy Policy](隐私政策.en.md)

## 部署文件

`deploy/` 存放部署与运维文件，不参与运行，Web 层禁止访问，任何 PHP 代码都不得引用：

- [nginx-vhost.conf](deploy/nginx-vhost.conf)：Nginx 站点示例（伪静态、PHP 转发、缓存与安全规则）。
- [user.ini](deploy/user.ini)：PHP 上传 / 超时限制示例，需要时复制为站点根目录的 `.user.ini`。
- [cleanup-legacy.sh](deploy/cleanup-legacy.sh)：清理旧版本遗留在根目录的 `database/`、`admin/`、`install/`、`config/`、`frontend/`、`scripts/`。
- [offline.html](deploy/offline.html)：客户端连不上服务端时展示的静态页。

## 维护规则

1. 文档按「项目说明 / 开发标准 / 变更记录 / 法律条款 / 部署文件」分类，新增文件前先更新分类表。
2. 功能变化必须同步更新根目录 `README.md`、对应语言的 `README` 与 `CHANGELOG`。
3. 规则或架构调整必须同步 `开发规范` 的中英文版本。
4. 已完成的规划内容并入 `README` 或 `CHANGELOG`，原始规划稿不保留。
