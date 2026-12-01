<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Penolakan karena aturan bisnis pada manajemen pengguna (status tidak sesuai,
 * tindakan pada akun sendiri, dst.). Turunan HttpException sehingga tidak
 * dicatat sebagai error di log aplikasi.
 */
class UserActionException extends HttpException
{
    public function __construct(
        string $message,
        private readonly string $errorCode,
        int $status = 409
    ) {
        parent::__construct($status, $message);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(
            ['message' => $this->getMessage(), 'code' => $this->errorCode],
            $this->getStatusCode()
        );
    }
}
