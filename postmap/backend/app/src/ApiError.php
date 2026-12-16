<?php
declare(strict_types=1);

namespace PostMap;

/** Ошибка, которую можно показать пользователю. code — ключ перевода во фронтенде. */
final class ApiError extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $errorCode, string $message = '')
    {
        parent::__construct($message ?: $errorCode);
    }
}
