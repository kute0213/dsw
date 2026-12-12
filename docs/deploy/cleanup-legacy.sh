#!/usr/bin/env sh
# 清理旧版本遗留在站点根目录的目录与文件。
# 最新版本的入口、后台、安装与建表脚本都在 app/ 内，前端源码在 static/frontend，
# 部署示例在 docs/deploy，根目录不应再有这些目录。
# 用法：在项目根目录执行 sh docs/deploy/cleanup-legacy.sh
set -eu
root=$(cd "$(dirname "$0")/../.." && pwd)

# frontend / scripts 是旧版本位置，升级后需要迁移到 static/frontend 与 docs/deploy
for name in database admin install config frontend scripts; do
  if [ -e "$root/$name" ]; then
    echo "remove  $name/"
    rm -rf "$root/$name"
  fi
done

if [ -f "$root/.user.ini" ]; then
  echo "remove  .user.ini（示例见 docs/deploy/user.ini）"
  rm -f "$root/.user.ini"
fi

echo "done: 根目录已清理，app / static / docs / uploads 未改动"
