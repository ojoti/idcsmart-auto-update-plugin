# IDCsmart 自动更新插件

适用于 IDCsmart 10.7.4 的自动更新插件，支持系统版本与补丁检测、定时任务、更新历史和后台管理。

## 仓库内容

- `public/plugins/addon/auto_update/`：插件主体
- `app/common/logic/UpgradeSystemLogic.php`：自动安装补丁所需的核心改动
- `public/upgrade/upgrade.php`：命令行整版升级入口改动
- `tests/auto_update.php`：离线回归测试
- `AutoUpdate-1.0.0-IDCsmart-10.7.4.zip`：可部署插件包
- `install.md`：IDCsmart 站点安装说明

## 安全策略

- 默认只检测，不自动修改系统。
- 自动安装需要管理员显式开启，并建议先安排可验证的备份。
- 更新包只接受官方 `idcsmart.com` HTTPS 更新源。
- 自动安装失败后会暂停，避免重复破坏性操作。

## 验证

在 IDCsmart 源码根目录运行：

```bash
php tests/auto_update.php
```

测试使用临时目录和模拟清单，不连接官方服务或业务数据库，也不会执行真实迁移。

## 说明

本仓库只包含插件及其必要的核心改动，不包含站点配置、数据库凭据、运行时文件和第三方依赖目录。部署前请先备份站点与数据库，并在测试站验证。

`public/upgrade/upgrade.php` 会从宿主站点的 `config('idcsmart.jwt_key_admin')` 读取后台 JWT 密钥，仓库不保存实际密钥。

## 许可证

本项目采用 Apache License 2.0，详见 [`LICENSE`](LICENSE)。
