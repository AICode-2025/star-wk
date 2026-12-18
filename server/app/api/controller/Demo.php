<?php
declare(strict_types=1);

namespace app\api\controller;

use app\support\ApiResponse;
use think\exception\ValidateException;
use think\Request;
use think\Response;
use think\facade\Validate;

class Demo
{
    public function validate(Request $request): Response
    {
        $data = json_decode($request->getInput(), true);
        if (!is_array($data)) {
            $data = $request->post();
        }

        $validator = Validate::rule([
            'name' => 'require|length:2,20',
            'age'  => 'require|integer|between:1,120',
        ]);
        if (!$validator->check($data)) {
            throw new ValidateException((string) $validator->getError());
        }

        return ApiResponse::success([
            'name' => $data['name'],
            'age'  => (int) $data['age'],
        ]);
    }

    public function boom(): Response
    {
        throw new \RuntimeException('poc-boom-sensitive-detail');
    }
}
