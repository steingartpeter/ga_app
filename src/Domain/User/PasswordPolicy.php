<?php

declare(strict_types=1);

namespace App\Domain\User;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\ValidationException;
use Normalizer;
use RuntimeException;
use SensitiveParameter;

/** A saját jelszó szabályai (spec-03, 3.4). */
final readonly class PasswordPolicy
{
    public const int MIN_CHARACTERS = 12;
    public const int MAX_BYTES = 72;

    /** @param string $commonPasswordsFile soronként egy gyakori jelszó; a # kezdetű sor megjegyzés */
    public function __construct(private string $commonPasswordsFile)
    {
    }

    /** Az ékezetes betűk alakja eszközönként eltérhet; ugyanaz a jelszó mindenhol ugyanaz legyen. */
    public static function normalize(#[SensitiveParameter] string $password): string
    {
        $normalized = Normalizer::normalize($password, Normalizer::FORM_C);

        return $normalized === false ? '' : $normalized;
    }

    public function assertAllowed(
        #[SensitiveParameter] string $password,
        string $username,
        #[SensitiveParameter] string $currentPassword,
    ): void {
        $password = self::normalize($password);
        $reason = match (true) {
            mb_strlen($password, 'UTF-8') < self::MIN_CHARACTERS
                => 'Az új jelszó legalább ' . self::MIN_CHARACTERS . ' karakter legyen.',
            strlen($password) > self::MAX_BYTES
                => 'Az új jelszó túl hosszú: legfeljebb ' . self::MAX_BYTES . ' bájt lehet (egy ékezetes betű két bájt).',
            preg_match('/\p{Cc}/u', $password) === 1 => 'Az új jelszó nem megengedett vezérlőkaraktert tartalmaz.',
            mb_stripos($password, $username, encoding: 'UTF-8') !== false
                => 'Az új jelszó nem tartalmazhatja a felhasználónevet.',
            $this->isCommon($password) => 'Az új jelszó túl gyakori, könnyen kitalálható. Válasszon másikat.',
            $password === self::normalize($currentPassword) => 'Az új jelszó nem egyezhet a jelenlegivel.',
            default => null,
        };
        if ($reason !== null) {
            throw new ValidationException(ErrorCode::PasswordNotAllowed, $reason, ['field' => 'new_password']);
        }
    }

    private function isCommon(#[SensitiveParameter] string $password): bool
    {
        $lines = file($this->commonPasswordsFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            throw new RuntimeException('A gyakori jelszavak listája nem olvasható.');
        }
        $password = self::comparable($password);

        return array_any(
            $lines,
            static fn (string $line): bool => !str_starts_with($line, '#') && self::comparable($line) === $password,
        );
    }

    /** Kis- és nagybetűtől, ékezettől függetlenül: a „Jelszó…” és a „jelszo…” egyformán könnyen kitalálható. */
    private static function comparable(#[SensitiveParameter] string $password): string
    {
        $decomposed = (string) Normalizer::normalize($password, Normalizer::FORM_D);

        return mb_strtolower((string) preg_replace('/\p{Mn}/u', '', $decomposed), 'UTF-8');
    }
}
