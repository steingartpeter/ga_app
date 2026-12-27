<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;
use SensitiveParameter;
use TypeError;
use ValueError;

/**
 * Munkamenetek fájlban, a storage/sessions mappában.
 *
 * - Azonosítót csak a kiszolgáló ad: az ismeretlen azonosító soha nem válik érvényessé.
 * - A fájl neve az azonosító lenyomata, így a mappa tartalmából nem lehet belépni.
 * - A fájl csak az olvasás, illetve az írás pillanatára zárolt, ezért a párhuzamos kérések nem várnak egymásra.
 * - A bejelentkezés előtti látogatónak nincs fájlja, csak egy véletlen azonosítója a CSRF-tokenhez.
 */
final readonly class SessionManager
{
    public const string COOKIE = '__Host-ga_session';
    private const string COOKIE_ATTRIBUTES = '; Path=/; Secure; HttpOnly; SameSite=Lax';
    private const int ABSOLUTE_SECONDS = 12 * 3600;

    public function __construct(private string $directory, private Clock $clock)
    {
    }

    public static function newId(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** A süti értéke, ha a formája megfelelő; az érvényességet a load() dönti el. */
    public static function idFrom(Request $request): ?string
    {
        $id = $request->cookie(self::COOKIE);

        return preg_match('/\A[0-9a-f]{64}\z/', $id) === 1 ? $id : null;
    }

    /** @return array<string, string> */
    public static function cookie(#[SensitiveParameter] string $id): array
    {
        return ['Set-Cookie' => self::COOKIE . "={$id}" . self::COOKIE_ATTRIBUTES];
    }

    /** @return array<string, string> */
    public static function expiredCookie(): array
    {
        return ['Set-Cookie' => self::COOKIE . '=; Max-Age=0' . self::COOKIE_ATTRIBUTES];
    }

    /** Új munkamenet új azonosítóval; a böngésző korábbi munkamenete megszűnik. */
    public function start(
        int $userId,
        int $securityVersion,
        Surface $surface,
        #[SensitiveParameter] ?string $previousId,
    ): Session {
        $now = $this->now();
        $session = $this->create(new Session(self::newId(), $userId, $securityVersion, $surface, $now, $now));
        if ($previousId !== null) {
            $this->destroy($previousId);
        }
        $this->removeExpired();

        return $session;
    }

    /** Saját jelszócsere után: új azonosító és változatszám, de a 12 óra továbbra is a belépéstől számít. */
    public function renew(Session $session, int $securityVersion): Session
    {
        $renewed = $this->create(new Session(
            self::newId(),
            $session->userId,
            $securityVersion,
            $session->surface,
            $session->loggedInAt,
            $this->now(),
        ));
        $this->destroy($session->id);

        return $renewed;
    }

    /** NULL: nem létező vagy lejárt; a lejárt munkamenet törlődik. */
    public function load(#[SensitiveParameter] string $id): ?Session
    {
        $handle = $this->open($id, 'rb');
        if ($handle === null) {
            return null;
        }
        flock($handle, LOCK_SH);
        $session = self::decode($id, (string) stream_get_contents($handle));
        fclose($handle);

        $now = $this->now();
        if ($session === null
            || $now - $session->lastActivityAt >= $session->surface->idleSeconds()
            || $now - $session->loggedInAt >= self::ABSOLUTE_SECONDS
        ) {
            $this->destroy($id);

            return null;
        }

        return $session;
    }

    /** A felhasználó tevékenységének feljegyzése. Közben törölt munkamenetet nem hoz vissza. */
    public function touch(Session $session): void
    {
        $handle = $this->open($session->id, 'r+b');
        if ($handle === null) {
            return;
        }
        flock($handle, LOCK_EX);
        // Csak a tízjegyű időpont változik, ezért az új tartalom azonos hosszú, és a fájlt nem kell csonkolni.
        $current = self::decode($session->id, (string) stream_get_contents($handle));
        if ($current !== null && $current->lastActivityAt < $this->now()) {
            rewind($handle);
            self::write($handle, new Session(
                $current->id,
                $current->userId,
                $current->securityVersion,
                $current->surface,
                $current->loggedInAt,
                $this->now(),
            ));
        }
        fclose($handle);
    }

    public function destroy(#[SensitiveParameter] string $id): void
    {
        @unlink($this->file($id));
    }

    private function create(Session $session): Session
    {
        // A jog már a létrehozáskor 0600, nem utólag szűkül.
        $umask = umask(0177);
        try {
            $handle = @fopen($this->file($session->id), 'xb');
        } finally {
            umask($umask);
        }
        if ($handle === false) {
            throw new RuntimeException('A munkamenet nem menthető: ellenőrizze a storage/sessions mappát.');
        }
        flock($handle, LOCK_EX);
        self::write($handle, $session);
        fclose($handle);

        return $session;
    }

    /** A 12 óránál régebbi belépések fájljai; a korábban lejártat a következő kérése törli. */
    private function removeExpired(): void
    {
        foreach (glob("{$this->directory}/*.json") ?: [] as $file) {
            $handle = @fopen($file, 'rb');
            if ($handle === false) {
                continue;
            }
            flock($handle, LOCK_SH);
            $data = json_decode((string) stream_get_contents($handle), true);
            fclose($handle);
            // Az üres fájl éppen most jön létre egy másik kérésben.
            if (is_int($data['logged_in_at'] ?? null) && $this->now() - $data['logged_in_at'] >= self::ABSOLUTE_SECONDS) {
                @unlink($file);
            }
        }
    }

    /** @return resource|null */
    private function open(#[SensitiveParameter] string $id, string $mode)
    {
        $handle = @fopen($this->file($id), $mode);

        return $handle === false ? null : $handle;
    }

    private function file(#[SensitiveParameter] string $id): string
    {
        return "{$this->directory}/" . hash('sha256', $id) . '.json';
    }

    /** @param resource $handle */
    private static function write($handle, Session $session): void
    {
        $json = json_encode([
            'user_id' => $session->userId,
            'security_version' => $session->securityVersion,
            'surface' => $session->surface->value,
            'logged_in_at' => $session->loggedInAt,
            'last_activity_at' => $session->lastActivityAt,
        ], JSON_THROW_ON_ERROR);
        if (fwrite($handle, $json) !== strlen($json) || !fflush($handle)) {
            throw new RuntimeException('A munkamenet nem menthető: ellenőrizze a szabad helyet.');
        }
    }

    private static function decode(#[SensitiveParameter] string $id, string $json): ?Session
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return null;
        }
        try {
            return new Session(
                $id,
                $data['user_id'] ?? null,
                $data['security_version'] ?? null,
                Surface::from($data['surface'] ?? ''),
                $data['logged_in_at'] ?? null,
                $data['last_activity_at'] ?? null,
            );
        } catch (TypeError | ValueError) {
            return null;
        }
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
