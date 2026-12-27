<?php

namespace App\Enums;

/**
 * Authorization roles available to VeyraLife accounts.
 */
enum UserRole: string
{
    case User = 'user';
    case SuperAdmin = 'super_admin';

    public function label(): string
    {
        return match ($this) {
            self::User => 'User',
            self::SuperAdmin => 'Super admin',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn (self $role): string => $role->value,
            self::cases(),
        );
    }
}
