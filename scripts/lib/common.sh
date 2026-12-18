#!/usr/bin/env bash
# 发布脚本公共函数：只做本地检查/打包辅助，不执行任何线上操作，不输出敏感值。

_COMMON_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$_COMMON_DIR/../.." && pwd)"
export REPO_ROOT

RELEASE_MODE="${RELEASE_MODE:-check}"
OUT_DIR="${OUT_DIR:-$REPO_ROOT/.tmp/p3-publish/out}"
SERVER_ENV_FILE="${SERVER_ENV_FILE:-}"
ADMIN_ENV_FILE="${ADMIN_ENV_FILE:-}"

PASS_COUNT=0
FAIL_COUNT=0

pass() {
  PASS_COUNT=$((PASS_COUNT + 1))
  printf '  [PASS] %s\n' "$*"
}

fail_check() {
  FAIL_COUNT=$((FAIL_COUNT + 1))
  printf '  [FAIL] %s\n' "$*"
}

manual_note() {
  printf '  [MANUAL] %s\n' "$*"
}

plan_note() {
  printf '  [PLAN] %s\n' "$*"
}

need_cmd() {
  local cmd="$1" label="$2"
  if ! command -v "$cmd" >/dev/null 2>&1; then
    fail_check "$label: 缺少依赖命令 $cmd"
    return 1
  fi
  return 0
}

# 安全读取 KEY=VALUE 文件中的单个键（不 source、不执行文件内容）
env_file_get() {
  local file="$1" key="$2" line k v
  [ -f "$file" ] || return 1
  while IFS= read -r line || [ -n "$line" ]; do
    line="${line%$'\r'}"
    case "$line" in
      ''|\#*) continue ;;
    esac
    if [[ "$line" =~ ^[[:space:]]*(export[[:space:]]+)?([A-Za-z_][A-Za-z0-9_]*)=(.*)$ ]]; then
      k="${BASH_REMATCH[2]}"
      v="${BASH_REMATCH[3]}"
      if [ "$k" = "$key" ]; then
        if [[ "$v" =~ ^\"(.*)\"$ ]]; then
          v="${BASH_REMATCH[1]}"
        elif [[ "$v" =~ ^\'(.*)\'$ ]]; then
          v="${BASH_REMATCH[1]}"
        fi
        printf '%s' "$v"
        return 0
      fi
    fi
  done <"$file"
  return 1
}

# 优先取进程环境变量，其次取指定 env 文件
config_get() {
  local key="$1" file="${2:-}" v
  if [ -n "${!key+x}" ]; then
    printf '%s' "${!key}"
    return 0
  fi
  if [ -n "$file" ] && [ -f "$file" ]; then
    v="$(env_file_get "$file" "$key" 2>/dev/null || true)"
    printf '%s' "$v"
    return 0
  fi
  return 1
}

is_placeholder_value() {
  local v="$1"
  [ -z "$v" ] && return 0
  if printf '%s' "$v" | grep -Eqi 'replace-with|change-?me|CHANGE_ME|placeholder|example-secret|^your[-_]|^<.+>$|^x{4,}$|^__UNI__'; then
    return 0
  fi
  return 1
}

is_prod_https_url() {
  local v="$1"
  if [[ ! "$v" =~ ^https://[^[:space:]/]+ ]]; then
    return 1
  fi
  if printf '%s' "$v" | grep -Eqi '(^|//)(localhost|127\.0\.0\.1|0\.0\.0\.0)([:/]|$)'; then
    return 1
  fi
  return 0
}

require_config() {
  local key="$1" file="$2" label="$3" v
  v="$(config_get "$key" "$file" 2>/dev/null || true)"
  if [ -z "$v" ]; then
    fail_check "$label: 缺少必需变量 $key"
    return 1
  fi
  if is_placeholder_value "$v"; then
    fail_check "$label: $key 仍为占位值"
    return 1
  fi
  return 0
}

require_config_https() {
  local key="$1" file="$2" label="$3" v
  require_config "$key" "$file" "$label" || return 1
  v="$(config_get "$key" "$file" 2>/dev/null || true)"
  if ! is_prod_https_url "$v"; then
    fail_check "$label: $key 必须为生产 https 地址（不可为 localhost/127.0.0.1）"
    return 1
  fi
  return 0
}

require_config_true() {
  local key="$1" file="$2" label="$3" v
  v="$(config_get "$key" "$file" 2>/dev/null || true)"
  if [ "${v,,}" != "true" ]; then
    fail_check "$label: $key 必须为 true"
    return 1
  fi
  return 0
}

require_config_false() {
  local key="$1" file="$2" label="$3" v
  v="$(config_get "$key" "$file" 2>/dev/null || true)"
  if [ "${v,,}" == "true" ]; then
    fail_check "$label: $key 必须为 false（生产禁止 mock）"
    return 1
  fi
  return 0
}

require_config_any() {
  local file="$1" label="$2"
  shift 2
  local key v
  for key in "$@"; do
    v="$(config_get "$key" "$file" 2>/dev/null || true)"
    if [ -n "$v" ] && ! is_placeholder_value "$v"; then
      return 0
    fi
  done
  fail_check "$label: 至少需要配置以下一项：$*"
  return 1
}

require_config_min_len() {
  local key="$1" file="$2" label="$3" min="$4" v len
  require_config "$key" "$file" "$label" || return 1
  v="$(config_get "$key" "$file" 2>/dev/null || true)"
  len="$(printf '%s' "$v" | LC_ALL=C wc -c | tr -d ' ')"
  if [ "$len" -lt "$min" ]; then
    fail_check "$label: $key 长度不足（至少 $min 字节，当前 $len）"
    return 1
  fi
  return 0
}

check_env_file_perms() {
  local file="$1" label="$2" mode
  mode="$(stat -c '%a' "$file" 2>/dev/null || true)"
  if [ -n "$mode" ] && [ "${mode: -2}" != "00" ]; then
    fail_check "$label: 文件权限过宽（$mode，应为 600 或更严格）"
    return 1
  fi
  return 0
}

git_tracked() {
  local rel="$1"
  git -C "$REPO_ROOT" ls-files --error-unmatch -- "$rel" >/dev/null 2>&1
}

path_outside_repo() {
  local file="$1" dir base repo_real
  dir="$(cd "$(dirname "$file")" 2>/dev/null && pwd -P)" || return 1
  base="$(basename "$file")"
  repo_real="$(cd "$REPO_ROOT" && pwd -P)"
  case "$dir/$base" in
    "$repo_real"/*) return 1 ;;
    *) return 0 ;;
  esac
}

resolve_hbuilderx_cli() {
  local cand
  if [ -n "${HBUILDERX_CLI:-}" ]; then
    if [ -x "$HBUILDERX_CLI" ]; then
      printf '%s' "$HBUILDERX_CLI"
      return 0
    fi
    return 1
  fi
  for cand in \
    "/Applications/HBuilderX.app/Contents/MacOS/cli" \
    "$HOME/HBuilderX/cli" \
    "/opt/HBuilderX/cli" \
    "/usr/local/HBuilderX/cli"; do
    if [ -x "$cand" ]; then
      printf '%s' "$cand"
      return 0
    fi
  done
  return 1
}

check_hbuilderx() {
  local label="$1" cli ver_out
  if ! cli="$(resolve_hbuilderx_cli)"; then
    fail_check "$label: 未找到 HBuilderX 5.39 CLI（设置 HBUILDERX_CLI 或安装到标准路径）"
    return 1
  fi
  if ! ver_out="$("$cli" ver 2>&1)"; then
    fail_check "$label: HBuilderX CLI 执行 'cli ver' 失败"
    return 1
  fi
  if ! printf '%s' "$ver_out" | grep -q '5\.39'; then
    fail_check "$label: HBuilderX 版本不是 5.39（详见 docs/android-harmony-build.md）"
    return 1
  fi
  pass "$label: HBuilderX CLI 5.39 可用"
  return 0
}

manifest_get() {
  local manifest="$1" path="$2" script="$REPO_ROOT/scripts/lib/read-manifest.mjs"
  node "$script" "$manifest" "$path" 2>/dev/null
}

git_short_sha() {
  git -C "$REPO_ROOT" rev-parse --short=12 HEAD 2>/dev/null || printf 'unknown'
}
