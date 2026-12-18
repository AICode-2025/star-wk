#!/usr/bin/env bash
set -u
cd "$(dirname "$0")/../.."

echo "== 应用迁移 SQL（幂等）=="
if ! php think db:migrate; then
  echo "db:migrate 失败" >&2
  exit 1
fi

status=0
for f in poc_validate.php poc_jwt.php poc_orm_transaction.php poc_cache_queue.php poc_cos.php; do
  echo
  echo "==================== $f ===================="
  php "tests/poc/$f" || status=1
done
exit $status
