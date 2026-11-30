<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Penolakan karena aturan bisnis (karcis sudah dipakai, biaya berubah, dst.).
 * Turunan HttpException sehingga tidak dicatat sebagai error di log aplikasi.
 */
class PaymentException extends HttpException
{
    /** @param array<string, mixed> $extra */
    public function __construct(
        string $message,
        private readonly string $errorCode,
        int $status = 409,
        private readonly array $extra = []
    ) {
        parent::__construct($status, $message);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    /** @return array<string, mixed> */
    public function extra(): array
    {
        return $this->extra;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(
            ['message' => $this->getMessage(), 'code' => $this->errorCode] + $this->extra,
            $this->getStatusCode()
        );
    }
}
