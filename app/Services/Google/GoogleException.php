<?php

namespace App\Services\Google;

/** Lỗi khi gọi Google. Message là tiếng Việt, hiển thị được cho người dùng. */
class GoogleException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $needsReconnect = false, public readonly int $status = 0)
    {
        parent::__construct($message);
    }
}
