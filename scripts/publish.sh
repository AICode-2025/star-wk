#!/usr/bin/env bash
# 星辰微库 · 手动多端发布脚本（阶段 3 p3_publish）
#
# 默认 --mode check：只做本地静态/前置检查。
# --mode dry-run：检查并打印将执行的命令、产物路径与回滚提示，不执行构建。
# --mode build：仅执行本地构建/打包（admin 构建打包、C 端本地编译）；仍不部署、不上传、不推送、不云打包。
# 本脚本不执行任何线上操作，不读取/输出任何密钥值。

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=lib/common.sh
source "$SCRIPT_DIR/lib/common.sh"
# shellcheck source=lib/admin.sh
source "$SCRIPT_DIR/lib/admin.sh"
# shellcheck source=lib/server.sh
source "$SCRIPT_DIR/lib/server.sh"
# shellcheck source=lib/cend.sh
source "$SCRIPT_DIR/lib/cend.sh"
# shellcheck source=lib/app.sh
source "$SCRIPT_DIR/lib/app.sh"

usage() {
  cat <<'EOF'
用法:
  scripts/publish.sh [--platform <all|admin|server|c-h5|c-mp-weixin|android|harmony>]
                     [--mode <check|dry-run|build>]
                     [--out-dir <DIR>]
                     [--server-env-file <FILE>]
                     [--admin-env-file <FILE>]

快捷开关:
  --check      等价于 --mode check（默认）
  --dry-run    等价于 --mode dry-run
  --build      等价于 --mode build（仅本地构建/打包）
  -h, --help   显示帮助

说明:
  - 缺依赖或缺少必需环境变量时明确打印 [FAIL] 并以非 0 退出。
  - 默认输出目录: .tmp/p3-publish/out（已被 .gitignore 忽略）。
  - 不执行部署、数据库迁移、上传、提审、云打包、git push 等任何线上/外部操作。
EOF
}

PLATFORM="all"
RELEASE_MODE="check"
OUT_DIR="$REPO_ROOT/.tmp/p3-publish/out"
SERVER_ENV_FILE=""
ADMIN_ENV_FILE=""

while [ $# -gt 0 ]; do
  case "$1" in
    --platform)
      [ $# -ge 2 ] || { echo "错误: --platform 缺少参数" >&2; exit 2; }
      PLATFORM="$2"
      shift 2
      ;;
    --platform=*)
      PLATFORM="${1#*=}"
      shift
      ;;
    --mode)
      [ $# -ge 2 ] || { echo "错误: --mode 缺少参数" >&2; exit 2; }
      RELEASE_MODE="$2"
      shift 2
      ;;
    --mode=*)
      RELEASE_MODE="${1#*=}"
      shift
      ;;
    --check)
      RELEASE_MODE="check"
      shift
      ;;
    --dry-run)
      RELEASE_MODE="dry-run"
      shift
      ;;
    --build)
      RELEASE_MODE="build"
      shift
      ;;
    --out-dir)
      [ $# -ge 2 ] || { echo "错误: --out-dir 缺少参数" >&2; exit 2; }
      OUT_DIR="$2"
      shift 2
      ;;
    --out-dir=*)
      OUT_DIR="${1#*=}"
      shift
      ;;
    --server-env-file)
      [ $# -ge 2 ] || { echo "错误: --server-env-file 缺少参数" >&2; exit 2; }
      SERVER_ENV_FILE="$2"
      shift 2
      ;;
    --server-env-file=*)
      SERVER_ENV_FILE="${1#*=}"
      shift
      ;;
    --admin-env-file)
      [ $# -ge 2 ] || { echo "错误: --admin-env-file 缺少参数" >&2; exit 2; }
      ADMIN_ENV_FILE="$2"
      shift 2
      ;;
    --admin-env-file=*)
      ADMIN_ENV_FILE="${1#*=}"
      shift
      ;;
    -h|--help)
      usage
      exit 0
      ;;
    *)
      echo "错误: 未知参数 $1" >&2
      usage >&2
      exit 2
      ;;
  esac
done

case "$RELEASE_MODE" in
  check|dry-run|build) ;;
  *)
    echo "错误: 未知模式 $RELEASE_MODE（可选 check|dry-run|build）" >&2
    exit 2
    ;;
esac

case "$PLATFORM" in
  all)
    PLATFORMS=(admin server c-h5 c-mp-weixin android harmony)
    ;;
  admin|server|c-h5|c-mp-weixin|android|harmony)
    PLATFORMS=("$PLATFORM")
    ;;
  *)
    echo "错误: 未知平台 $PLATFORM（可选 all|admin|server|c-h5|c-mp-weixin|android|harmony）" >&2
    exit 2
    ;;
esac

export RELEASE_MODE OUT_DIR SERVER_ENV_FILE ADMIN_ENV_FILE

run_platform() {
  local p="$1"
  local before="$FAIL_COUNT"
  case "$p" in
    admin) check_admin ;;
    server) check_server ;;
    c-h5) check_cend h5 ;;
    c-mp-weixin) check_cend mp-weixin ;;
    android) check_android ;;
    harmony) check_harmony ;;
  esac
  if [ "$FAIL_COUNT" -gt "$before" ]; then
    return 1
  fi
  return 0
}

echo "== 星辰微库 · 手动多端发布脚本 =="
echo "仓库: $REPO_ROOT"
echo "提交: $(git -C "$REPO_ROOT" rev-parse --short=12 HEAD 2>/dev/null || echo unknown)"
echo "模式: $RELEASE_MODE  平台: $PLATFORM"
echo "输出目录: $OUT_DIR"
echo "约束: 本脚本不执行部署/迁移/上传/提审/云打包/推送等线上或外部操作。"
if [ "$RELEASE_MODE" = "build" ]; then
  echo "提示: build 模式仅本地构建/打包；Android/鸿蒙云打包需按清单人工执行。"
fi
if [ -n "$(git -C "$REPO_ROOT" status --porcelain --untracked-files=no 2>/dev/null || true)" ]; then
  echo "警告: 工作区存在未提交改动，发布前应使用已提交的 tag/commit。"
fi
echo

FAILED_PLATFORMS=()
for platform in "${PLATFORMS[@]}"; do
  if ! run_platform "$platform"; then
    FAILED_PLATFORMS+=("$platform")
  fi
  echo
done

echo "== 汇总 =="
echo "通过检查项: $PASS_COUNT"
echo "失败检查项: $FAIL_COUNT"
if [ "${#FAILED_PLATFORMS[@]}" -gt 0 ]; then
  echo "失败平台: ${FAILED_PLATFORMS[*]}"
  echo "结论: 发布前检查未通过，已以非 0 退出。"
  exit 1
fi
echo "结论: 所选平台发布前检查全部通过（${PLATFORMS[*]}）。"
exit 0
