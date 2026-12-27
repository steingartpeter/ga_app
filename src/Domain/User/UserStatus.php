<?php

declare(strict_types=1);

namespace App\Domain\User;

enum UserStatus: string
{
    case Active = 'ACTIVE';
    case Inactive = 'INACTIVE';
}
