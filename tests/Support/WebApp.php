<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\User\Actor;
use App\Domain\User\BcryptHasher;
use App\Http\HttpServices;

/** A teljes webalkalmazás webkiszolgáló nélkül. */
final class WebApp
{
    public const string PASSWORD = 'Hosszu-proba-jelszo-7';

    public readonly string $root;
    public readonly ManualClock $clock;
    public readonly CountingHasher $hasher;
    public readonly HttpServices $http;

    public function __construct(private readonly World $world)
    {
        $this->root = self::newRoot();
        $this->clock = new ManualClock();
        $this->hasher = new CountingHasher($world->environment->app);
        $this->http = $this->services();
    }

    /** @param array<string, mixed> $settings eltérő beállítások */
    public function services(array $settings = []): HttpServices
    {
        return HttpServices::create(
            $this->world->environment->app,
            array_replace_recursive(Environment::config(), ['storage_root' => $this->root], $settings),
            $this->clock,
            $this->hasher,
        );
    }

    public static function newRoot(): string
    {
        $root = sys_get_temp_dir() . '/ga_app_web_' . bin2hex(random_bytes(6));
        array_map(mkdir(...), [$root, "{$root}/logs", "{$root}/sessions"], [0700, 0700, 0700]);

        return $root;
    }

    /** Beállításfájl külön folyamathoz: a tesztbeállítás saját tárolóval. A titkokat nem másolja, csak hivatkozza. */
    public static function configFile(string $root): string
    {
        $original = var_export(realpath((string) getenv('GA_APP_LOCAL_CONFIG')), true);
        $changes = var_export(['storage_root' => $root, 'security' => ['password_cost' => 4]], true);
        file_put_contents("{$root}/config.php", "<?php return array_replace_recursive(require {$original}, {$changes});");

        return "{$root}/config.php";
    }

    public static function removeRoot(string $root): void
    {
        foreach (['logs/*', 'sessions/*', 'config.php'] as $pattern) {
            array_map(unlink(...), glob("{$root}/{$pattern}") ?: []);
        }
        array_map(rmdir(...), ["{$root}/logs", "{$root}/sessions", $root]);
    }

    public function browser(string $address = '192.0.2.1'): Browser
    {
        return new Browser($this->http->kernel, $address);
    }

    /** Fiók saját jelszóval. @param list<string> $roles @param list<int> $ownerIds */
    public function account(string $username, array $roles, array $ownerIds = [], string $status = 'ACTIVE'): int
    {
        $this->world->sql(
            'INSERT INTO users (username, display_name, password_hash, status) VALUES (?, ?, ?, ?)',
            [$username, "{$username} neve", (new BcryptHasher(4))->hash(self::PASSWORD), $status],
        );
        $id = $this->world->column('SELECT id FROM users WHERE username = ?', [$username])[0];
        foreach ($roles as $role) {
            $this->world->sql('INSERT INTO user_roles SELECT ?, id FROM roles WHERE code = ?', [$id, $role]);
        }
        foreach ($ownerIds as $ownerId) {
            $this->world->sql('INSERT INTO user_owners VALUES (?, ?)', [$id, $ownerId]);
        }

        return $id;
    }

    /** Belépett böngésző. */
    public function loggedIn(string $username, string $surface = 'desktop'): Browser
    {
        $browser = $this->browser();
        Browser::data($browser->login($username, self::PASSWORD, $surface));

        return $browser;
    }

    /**
     * Az oldal a megengedett, külső modulhivatkozás nélkül. Ami ezután script marad, az beágyazott vagy idegen.
     */
    public static function withoutModule(string $html): string
    {
        return (string) preg_replace(
            '~<script type="module" src="/index\.php/assets/[0-9a-f]{16}/js/(desktop|mobile)/[a-z-]+\.js"></script>~',
            '',
            $html,
            1,
        );
    }

    /** A fiók jogai úgy, ahogy egy kérés az adatbázisból felépíti. */
    public function actor(int $userId): Actor
    {
        $version = $this->world->column('SELECT security_version FROM users WHERE id = ?', [$userId])[0];

        return $this->http->users->auth->currentUser($userId, $version)->actor;
    }

    /** @return list<string> */
    public function sessionFiles(): array
    {
        return glob("{$this->root}/sessions/*") ?: [];
    }

    public function log(): string
    {
        return implode('', array_map(file_get_contents(...), glob("{$this->root}/logs/*") ?: []));
    }

    public function remove(): void
    {
        self::removeRoot($this->root);
    }
}
