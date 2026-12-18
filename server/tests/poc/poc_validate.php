<?php
declare(strict_types=1);

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/lib.php';

use think\facade\Validate;

$rules = [
    'title' => 'require|length:2,50',
    'type'  => 'require|in:info_gap,project_teardown,source_code',
    'price' => 'require|integer|between:0,1000000',
];

$valid = ['title' => '项目拆解', 'type' => 'project_teardown', 'price' => 9900];
$validator = Validate::rule($rules);
$ok = $validator->check($valid);
pocAssert($ok === true, '合法数据通过校验');

$bad = ['title' => 'x', 'type' => 'unknown', 'price' => -1];
$validator = Validate::rule($rules);
$ok2 = $validator->check($bad);
$error = (string) $validator->getError();
pocAssert($ok2 === false && $error !== '', '非法数据被拒绝', $error);

$validator = Validate::rule($rules);
$missing = $validator->check([]);
$error2 = (string) $validator->getError();
pocAssert($missing === false && $error2 !== '', '必填缺失被拒绝', $error2);

pocSummary('验证器 POC');
