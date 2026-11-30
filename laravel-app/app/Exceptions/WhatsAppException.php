<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** An error from Meta's API. `metaCode` is Meta's error code (e.g. 131026 = number not on WhatsApp). */
class WhatsAppException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $metaCode = null, public readonly ?int $httpStatus = null)
    {
        parent::__construct($message);
    }

    /** Shown to the user as-is: Meta's messages explain what went wrong. */
    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => $this->metaCode], $this->httpStatus === null ? 400 : 502);
    }
}
