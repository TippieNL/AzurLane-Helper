<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Exceptions\HttpException;
use App\Core\Request;
use App\Models\ApiToken;

abstract class BaseController
{
    protected function id(Request $request, string $param = 'id'): int
    {
        $value = $request->routeParam($param);
        if ($value === null || !ctype_digit($value) || (int) $value < 1 || strlen($value) > 10) {
            throw new HttpException(400, 'invalid_id', sprintf('"%s" must be a positive integer.', $param));
        }
        return (int) $value;
    }

    protected function tokenId(Request $request): ?int
    {
        $token = $request->attribute('token');
        return $token instanceof ApiToken ? $token->id : null;
    }

    /**
     * JSON body that must be an object (not a list).
     *
     * @return array<string, mixed>
     */
    protected function jsonObject(Request $request): array
    {
        $data = $request->json();
        if ($data !== [] && array_keys($data) === range(0, count($data) - 1)) {
            throw new HttpException(400, 'invalid_json', 'Request body must be a JSON object.');
        }
        return $data;
    }
}
