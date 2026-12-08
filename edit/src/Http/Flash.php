<?php
declare(strict_types=1);

namespace WYSite\Http;

final class Flash
{
    private const KEY = '_wysite_flashes';

    public static function add(string $type, string $message): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        if (!isset($_SESSION[self::KEY]) || !is_array($_SESSION[self::KEY])) {
            $_SESSION[self::KEY] = [];
        }
        $_SESSION[self::KEY][] = ['type' => $type, 'message' => $message];
    }

    public static function success(string $message): void
    {
        self::add('success', $message);
    }

    public static function error(string $message): void
    {
        self::add('error', $message);
    }

    public static function warning(string $message): void
    {
        self::add('warning', $message);
    }

    public static function info(string $message): void
    {
        self::add('info', $message);
    }

    /** @return list<array{type: string, message: string}> */
    public static function consume(): array
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return [];
        }
        $list = $_SESSION[self::KEY] ?? [];
        $_SESSION[self::KEY] = [];
        return is_array($list) ? array_values($list) : [];
    }
}
