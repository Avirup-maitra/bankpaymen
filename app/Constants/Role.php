<?php

namespace App\Constants;

class Role
{
    public const ADMIN = 'ADMIN';
    public const SUPERUSER = 'SUPERUSER';
    public const CORPORATE = 'CORPORATE';
    public const UPLOADER = 'UPLOADER';
    public const VIEWER = 'VIEWER';

    public static function all(): array
    {
        return [
            self::ADMIN,
            self::SUPERUSER,
            self::CORPORATE,
            self::UPLOADER,
            self::VIEWER,
        ];
    }
}
