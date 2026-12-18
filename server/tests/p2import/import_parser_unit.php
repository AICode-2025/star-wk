<?php
declare(strict_types=1);

/**
 * 阶段 2 · p2_import 解析器单测（无需数据库；需要 PHP 8.2 + ext-zip + ext-mbstring）。
 * 覆盖：CSV（BOM/CRLF/固定表头/必填表头/未知表头/非法 UTF-8/超行数）、
 *       ZIP（manifest.csv/条目文件/路径穿越/缺失 manifest/缺失引用文件/清单路径穿越）、
 *       batch（1..200 条/非数组/非法条目）。
 * 用法：cd server && php tests/p2import/import_parser_unit.php
 */

$serverDir = dirname(__DIR__, 2);
if (is_file($serverDir . '/vendor/autoload.php')) {
    require $serverDir . '/bootstrap.php';
}

use app\exception\BusinessException;
use app\support\ImportFileParser;

$passed = 0;
$failed = 0;

function pAssert(bool $cond, string $name, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    }
}

function pExpectBiz(callable $fn, int $http, int $code, string $name): void
{
    try {
        $fn();
        pAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        pAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        pAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

$parser = new ImportFileParser();
$tmpFiles = [];

try {
    // 1. 合法 CSV：BOM + CRLF + 固定模板 + 类型转换
    $csv = "\xEF\xBB\xBF" . implode("\r\n", [
        'title,type,storage_kind,access_mode,price_cents,summary,category_ids,tag_ids,license_type,extra',
        '资源A,book,hosted,free,990,摘要A,1|2,"3,4",original,"{""subtype"":""info_gap""}"',
        '资源B,course,link_only,membership,0,摘要B,,,authorized,',
    ]);
    $entries = $parser->parseCsv($csv);
    pAssert(count($entries) === 2, 'CSV 解析 2 行数据');
    $first = $entries[0];
    pAssert(($first['row_no'] ?? 0) === 1 && ($first['data']['title'] ?? '') === '资源A', 'CSV 首行 row_no=1/title 正确');
    pAssert(($first['data']['price_cents'] ?? null) === 990, 'CSV price_cents 转整数');
    pAssert(($first['data']['category_ids'] ?? []) === [1, 2], 'CSV category_ids 支持 | 分隔');
    pAssert(($first['data']['tag_ids'] ?? []) === [3, 4], 'CSV tag_ids 支持逗号分隔');
    pAssert(($first['data']['extra']['subtype'] ?? '') === 'info_gap', 'CSV extra JSON 解析');
    pAssert(($entries[1]['row_no'] ?? 0) === 2 && !isset($entries[1]['data']['extra']), 'CSV 空 extra 省略');
    pAssert($parser->computeTargetKey('csv', 1, null) === 'row:1', 'CSV target_key=row:<n>');
    $zipKey = $parser->computeTargetKey('zip', 1, 'docs/a.txt');
    pAssert($zipKey === 'zip:' . sha1('docs/a.txt'), 'ZIP target_key=zip:<sha1(relative path)>');
    pAssert($parser->computeTargetKey('batch', 3, null) === 'row:3', 'batch target_key=row:<n>');

    // 2. CSV 失败用例
    pExpectBiz(fn () => $parser->parseCsv("title,type\nA,book\n"), 422, 42210, 'CSV 缺少必填表头 -> 422/42210');
    pExpectBiz(fn () => $parser->parseCsv("title,type,storage_kind,access_mode,unknown\nA,book,hosted,free,x\n"), 422, 42210, 'CSV 未知表头 -> 422/42210');
    pExpectBiz(fn () => $parser->parseCsv("\xFF\xFEbad-utf8"), 422, 42210, 'CSV 非 UTF-8 -> 422/42210');
    pExpectBiz(fn () => $parser->parseCsv("title,type,storage_kind,access_mode\n"), 422, 42210, 'CSV 无数据行 -> 422/42210');
    pExpectBiz(fn () => $parser->parseCsv("title,type,storage_kind,access_mode\nA,book\n"), 422, 42210, 'CSV 列数与表头不一致 -> 422/42210');
    $tooMany = "title,type,storage_kind,access_mode\n";
    $tooMany .= str_repeat("A,book,hosted,free\n", 5001);
    pExpectBiz(fn () => $parser->parseCsv($tooMany), 422, 42210, 'CSV 超过 5000 行 -> 422/42210');

    // 3. batch 校验
    $batchEntries = $parser->parseBatch([
        ['title' => '批量A', 'type' => 'book', 'storage_kind' => 'hosted', 'access_mode' => 'free'],
        ['title' => '批量B', 'type' => 'book', 'storage_kind' => 'hosted', 'access_mode' => 'free'],
    ]);
    pAssert(count($batchEntries) === 2 && $batchEntries[1]['row_no'] === 2, 'batch 解析 2 条并编号');
    pExpectBiz(fn () => $parser->parseBatch([]), 422, 40001, 'batch items 为空 -> 422/40001');
    pExpectBiz(fn () => $parser->parseBatch('not-array'), 422, 40001, 'batch items 非数组 -> 422/40001');
    pExpectBiz(fn () => $parser->parseBatch(array_fill(0, 201, ['title' => 'x'])), 422, 40001, 'batch items 超过 200 -> 422/40001');
    pExpectBiz(fn () => $parser->parseBatch(['not-object']), 422, 40001, 'batch 条目非对象 -> 422/40001');

    // 4. ZIP 合法解析
    $tmp = sys_get_temp_dir() . '/xcwk_p2import_' . bin2hex(random_bytes(4));
    mkdir($tmp, 0775, true);
    $zipPath = $tmp . '/ok.zip';
    $zip = new ZipArchive();
    $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('manifest.csv', "title,type,storage_kind,access_mode,price_cents,file\n压缩包资源,book,hosted,free,100,docs/a.txt\n");
    $zip->addFromString('docs/a.txt', 'hello-zip');
    $zip->close();
    $tmpFiles[] = $zipPath;

    $zipEntries = $parser->parseZip($zipPath, 'manifest.csv');
    pAssert(count($zipEntries) === 1 && ($zipEntries[0]['file'] ?? '') === 'docs/a.txt', 'ZIP 解析 manifest 并记录 file');
    $content = $parser->readZipEntry($zipPath, 'docs/a.txt');
    pAssert($content === 'hello-zip', 'ZIP 按相对路径读取条目内容');

    // 5. ZIP 失败用例：路径穿越条目 / 缺失 manifest / manifest_path 穿越 / 缺失引用文件
    $travZip = $tmp . '/traversal.zip';
    $zip = new ZipArchive();
    $zip->open($travZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('manifest.csv', "title,type,storage_kind,access_mode\nA,book,hosted,free\n");
    $zip->addFromString('../evil.txt', 'bad');
    $zip->close();
    $tmpFiles[] = $travZip;
    pExpectBiz(fn () => $parser->parseZip($travZip, 'manifest.csv'), 422, 42210, 'ZIP 含路径穿越条目 -> 422/42210');

    $noManifestZip = $tmp . '/nomanifest.zip';
    $zip = new ZipArchive();
    $zip->open($noManifestZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('docs/a.txt', 'x');
    $zip->close();
    $tmpFiles[] = $noManifestZip;
    pExpectBiz(fn () => $parser->parseZip($noManifestZip, 'manifest.csv'), 422, 42210, 'ZIP 缺少 manifest -> 422/42210');
    pExpectBiz(fn () => $parser->parseZip($zipPath, '../manifest.csv'), 422, 42210, 'manifest_path 路径穿越 -> 422/42210');

    $missingRefZip = $tmp . '/missing-ref.zip';
    $zip = new ZipArchive();
    $zip->open($missingRefZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('manifest.csv', "title,type,storage_kind,access_mode,file\nA,book,hosted,free,docs/missing.txt\n");
    $zip->close();
    $tmpFiles[] = $missingRefZip;
    pExpectBiz(fn () => $parser->parseZip($missingRefZip, 'manifest.csv'), 422, 42210, 'ZIP 清单引用不存在文件 -> 422/42210');
} catch (Throwable $e) {
    pAssert(false, '未捕获异常', get_class($e) . ': ' . $e->getMessage());
} finally {
    foreach ($tmpFiles as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

echo PHP_EOL . "p2import 解析器单测: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
