#!/usr/bin/env bash
# C 端 ZWXC-Star 构建前置检查（H5 / 微信小程序）。

cend_base_checks() {
  local label="$1"
  local start_fail="$FAIL_COUNT"
  local manifest="$REPO_ROOT/ZWXC-Star/manifest.json"
  local pages="$REPO_ROOT/ZWXC-Star/pages.json"
  local env_ts="$REPO_ROOT/ZWXC-Star/common/env.ts"

  need_cmd node "$label"
  if [ ! -f "$manifest" ]; then
    fail_check "$label: 缺少 ZWXC-Star/manifest.json"
    return 1
  fi
  if [ ! -f "$pages" ]; then
    fail_check "$label: 缺少 ZWXC-Star/pages.json"
  fi
  if [ ! -f "$env_ts" ]; then
    fail_check "$label: 缺少 ZWXC-Star/common/env.ts"
  fi

  if [ -f "$env_ts" ]; then
    if grep -Eq "^[[:space:]]*const[[:space:]]+ENV[[:space:]]*:[^=]*=[[:space:]]*['\"]prod['\"]" "$env_ts"; then
      pass "$label: common/env.ts ENV=prod"
    else
      fail_check "$label: ZWXC-Star/common/env.ts 的 ENV 不是 'prod'（正式构建前必须切为 prod）"
    fi
  fi

  local name title
  if command -v node >/dev/null 2>&1; then
    name="$(manifest_get "$manifest" name || true)"
    if [ "$name" = "星辰微库" ]; then
      pass "$label: manifest.json 品牌名=星辰微库"
    else
      fail_check "$label: manifest.json name 必须为 星辰微库"
    fi
    if [ -f "$pages" ]; then
      title="$(manifest_get "$pages" globalStyle.navigationBarTitleText || true)"
      if [ "$title" = "星辰微库" ]; then
        pass "$label: pages.json 导航品牌=星辰微库"
      else
        fail_check "$label: pages.json globalStyle.navigationBarTitleText 必须为 星辰微库"
      fi
    fi
  fi

  if git -C "$REPO_ROOT" grep -qE 'BEGIN (RSA |EC |OPENSSH )?PRIVATE KEY|(storePassword|certPassword|keyPassword)\s*[:=]' -- \
    "ZWXC-Star/manifest.json" 2>/dev/null; then
    fail_check "$label: manifest.json 疑似包含签名密钥字段"
  fi

  if [ "$FAIL_COUNT" -eq "$start_fail" ]; then
    pass "$label: 品牌/环境/清单基础检查通过"
  fi
}

check_cend() {
  local target="$1"
  local label="c-$target"
  local start_fail="$FAIL_COUNT"
  local manifest="$REPO_ROOT/ZWXC-Star/manifest.json"
  local project="$REPO_ROOT/ZWXC-Star"

  echo "[$label] 构建前置检查"
  cend_base_checks "$label"
  check_hbuilderx "$label"

  if [ "$target" = "h5" ]; then
    local mode h5_title
    if command -v node >/dev/null 2>&1 && [ -f "$manifest" ]; then
      mode="$(manifest_get "$manifest" h5.router.mode || true)"
      if [ "$mode" = "hash" ]; then
        pass "$label: manifest.json h5.router.mode=hash"
      elif [ -z "$mode" ]; then
        fail_check "$label: manifest.json 缺少 h5.router.mode（应为 hash，避免服务器 rewrite）"
      else
        fail_check "$label: manifest.json h5.router.mode 应为 hash"
      fi
      h5_title="$(manifest_get "$manifest" h5.title || true)"
      if [ "$h5_title" != "星辰微库" ]; then
        fail_check "$label: manifest.json h5.title 必须为 星辰微库"
      fi
    fi
    local artifact="$project/unpackage/dist/build/web"
    plan_note "$label: 构建命令 (\"\$HBUILDERX_CLI\" publish web --project \"$project\")"
    plan_note "$label: 产物路径 ZWXC-Star/unpackage/dist/build/web/（需存在 index.html）"
    plan_note "$label: 回滚：H5 静态目录切回上一版本并重载 Nginx；确认 hash 路由与接口域名一致（见 deploy/RELEASE_CHECKLIST.md）"
    manual_note "$label: 需人工确认接口域名（ZWXC-Star/common/env.ts DIST.host）与公众号授权域名/回调一致"
    if [ "$RELEASE_MODE" = "build" ] && [ "$FAIL_COUNT" -eq "$start_fail" ]; then
      local cli
      cli="$(resolve_hbuilderx_cli)"
      if ! "$cli" publish web --project "$project"; then
        fail_check "$label: HBuilderX publish web 失败（退出非 0）"
      elif [ ! -f "$artifact/index.html" ]; then
        fail_check "$label: 构建后缺少 $artifact/index.html"
      else
        pass "$label: H5 本地编译通过，产物位于 $artifact"
      fi
    fi
  elif [ "$target" = "mp-weixin" ]; then
    if command -v node >/dev/null 2>&1 && [ -f "$manifest" ]; then
      local appid url_check vname vcode
      appid="$(manifest_get "$manifest" mp-weixin.appid || true)"
      if [ -z "$appid" ] || [ "$appid" = "null" ]; then
        fail_check "$label: manifest.json mp-weixin.appid 未配置（1B 上线门禁）"
      elif [[ ! "$appid" =~ ^wx[0-9a-fA-F]{16}$ ]]; then
        fail_check "$label: manifest.json mp-weixin.appid 不是合法微信小程序 AppID（wx + 16 位十六进制）"
      else
        pass "$label: mp-weixin.appid 已配置"
      fi
      url_check="$(manifest_get "$manifest" mp-weixin.setting.urlCheck || true)"
      if [ "$url_check" != "true" ]; then
        fail_check "$label: manifest.json mp-weixin.setting.urlCheck 必须为 true"
      else
        pass "$label: mp-weixin urlCheck=true"
      fi
      vname="$(manifest_get "$manifest" versionName || true)"
      vcode="$(manifest_get "$manifest" versionCode || true)"
      if [ -z "$vname" ] || [[ ! "$vcode" =~ ^[0-9]+$ ]]; then
        fail_check "$label: manifest.json versionName/versionCode 非法（versionCode 必须为整数）"
      fi
    fi
    local artifact="$project/unpackage/dist/build/mp-weixin"
    plan_note "$label: 构建命令 (\"\$HBUILDERX_CLI\" publish mp-weixin --project \"$project\")"
    plan_note "$label: 产物路径 ZWXC-Star/unpackage/dist/build/mp-weixin/（需存在 project.config.json）"
    plan_note "$label: 上传提审为人工操作（微信开发者工具），本脚本不执行上传/提审"
    plan_note "$label: 回滚：微信后台回退到上一线上版本（见 deploy/RELEASE_CHECKLIST.md）"
    manual_note "$label: 需人工确认合法域名（request/uploadFile/downloadFile）、隐私政策、用户协议、类目材料及 iOS 隐藏购买入口"
    if [ "$RELEASE_MODE" = "build" ] && [ "$FAIL_COUNT" -eq "$start_fail" ]; then
      local cli
      cli="$(resolve_hbuilderx_cli)"
      if ! "$cli" publish mp-weixin --project "$project"; then
        fail_check "$label: HBuilderX publish mp-weixin 失败（退出非 0）"
      elif [ ! -f "$artifact/project.config.json" ]; then
        fail_check "$label: 构建后缺少 $artifact/project.config.json"
      else
        pass "$label: 小程序本地编译通过，产物位于 $artifact"
      fi
    fi
  else
    fail_check "$label: 未知 C 端目标 $target"
  fi
}
