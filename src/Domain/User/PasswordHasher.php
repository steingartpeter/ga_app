<?php

declare(strict_types=1);

namespace App\Domain\User;

use SensitiveParameter;

interface PasswordHasher
{
    public function hash(#[SensitiveParameter] string $password): string;

    /** NULL lenyomatnál is lefut egy ugyanolyan költségű ellenőrzés, hogy a válaszidő ne árulja el, létezik-e a fiók. */
    public function verify(#[SensitiveParameter] string $password, #[SensitiveParameter] ?string $hash): bool;

    /** A lenyomat a mostani beállításnál gyengébb, ezért a következő sikeres belépéskor cserélendő. */
    public function needsRehash(#[SensitiveParameter] string $hash): bool;
}
