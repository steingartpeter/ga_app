<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Inbound\ImportReport;
use App\Domain\Inbound\InboundServices;
use App\Interface\Outbox\OutboxServices;

/** A beérkeztetési tesztek saját ideiglenes tárolója és helyi csatornái. */
final class Inbox
{
    public readonly string $root;

    /** @var array<string, int> a config interface szakaszának eltérő értékei */
    public array $settings = [];

    /** @var array<string, int> */
    private array $channels = [];

    public function __construct(private readonly World $world)
    {
        $this->root = sys_get_temp_dir() . '/ga_app_inbox_' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        foreach (['storage', 'storage/inbound', 'storage/processing', 'storage/archive', 'storage/error', 'storage/logs', 'remote'] as $folder) {
            mkdir("{$this->root}/{$folder}");
        }
    }

    /** @return array<string, mixed> a tesztbeállítás a megadott mappákkal */
    public static function config(string $root): array
    {
        return array_replace_recursive(Environment::config(), [
            'storage_root' => "{$root}/storage",
            'interface' => ['local_root' => "{$root}/remote"],
        ]);
    }

    /** T1 (10001) és T2 (10002) cikkekkel, és egy közös csatorna. @return array{int, int, int, int} T1, T2, DEMO100, DEMO200 */
    public function example(): array
    {
        [$t1, $t2] = [$this->world->owner('T1'), $this->world->owner('T2')];
        $item = $this->world->item($t1, 'DEMO100');
        $second = $this->world->item($t1, 'DEMO200');
        $this->world->item($t2, 'DEMO100');
        $this->channel('minta', [$t1 => ['10001', '20001'], $t2 => ['10002', '20002']]);

        return [$t1, $t2, $item, $second];
    }

    /**
     * @param array<int, array{string, string|null}> $owners tulajdonos → beszállító- és vevőazonosító
     * @param array<string, int|string|null> $settings eltérő oszlopértékek
     */
    public function channel(string $code, array $owners, array $settings = []): int
    {
        $row = $settings + [
            'code' => $code, 'name' => $code, 'direction' => 'INBOUND', 'format' => 'COLLI_LIST',
            'transport' => 'LOCAL', 'directory' => $code, 'file_pattern' => '*.csv',
            'completeness' => 'RENAME', 'after_download' => 'DELETE',
        ];
        is_dir("{$this->root}/remote/{$code}") || mkdir("{$this->root}/remote/{$code}");
        $this->world->sql(
            'INSERT INTO interface_channels (' . implode(', ', array_keys($row)) . ') VALUES ('
            . implode(', ', array_fill(0, count($row), '?')) . ')',
            array_values($row),
        );
        $id = $this->channels[$code] = (int) $this->world->environment->admin->lastInsertId();
        foreach ($owners as $ownerId => [$external, $customer]) {
            $this->world->sql(
                'INSERT INTO interface_channel_owners (channel_id, owner_id, external_code, customer_number) VALUES (?, ?, ?, ?)',
                [$id, $ownerId, $external, $customer],
            );
        }

        return $id;
    }

    /** @param array<string, string> $replace */
    public static function fixture(string $name = 'colli_list', array $replace = []): string
    {
        return strtr((string) file_get_contents(__DIR__ . "/../fixtures/{$name}.csv"), $replace);
    }

    public function put(string $name, string $content, string $channel = 'minta'): string
    {
        $path = $this->remote($name, $channel);
        file_put_contents($path, $content);

        return $path;
    }

    public function remote(string $name, string $channel = 'minta'): string
    {
        return "{$this->root}/remote/{$channel}/{$name}";
    }

    public function services(): InboundServices
    {
        return InboundServices::create(
            $this->world->environment->app,
            $this->currentConfig(),
        );
    }

    /** @return array<string, mixed> */
    private function currentConfig(): array
    {
        return array_replace_recursive(self::config($this->root), ['interface' => $this->settings]);
    }

    public function run(): ImportReport
    {
        return $this->services()->import->run();
    }

    /** Nyilvántartásba vett, feldolgozásra váró fájl, a letöltés kihagyásával. */
    public function received(string $content, string $channel = 'minta'): int
    {
        $name = gmdate('Ymd\THis') . '-' . bin2hex(random_bytes(8)) . '.csv';
        file_put_contents("{$this->root}/storage/inbound/{$name}", $content);
        $this->world->sql(
            'INSERT INTO inbound_files (channel_id, original_name, stored_name, size_bytes, sha256) VALUES (?, ?, ?, ?, ?)',
            [$this->channels[$channel], 'minta.csv', $name, strlen($content), hash('sha256', $content)],
        );

        return (int) $this->world->environment->admin->lastInsertId();
    }

    public function call(int $fileId): ImportCall
    {
        return new ImportCall($this->root, $fileId);
    }

    /** Helyi kimenő csatorna a visszajelzésekhez. @return int a csatorna */
    public function outboundChannel(string $code, int ...$ownerIds): int
    {
        $owners = [];
        foreach ($ownerIds as $ownerId) {
            $owners[$ownerId] = ["KI-{$ownerId}", null];
        }

        return $this->channel($code, $owners, [
            'direction' => 'OUTBOUND', 'format' => 'RECEIPT_FEEDBACK', 'file_pattern' => null, 'completeness' => null,
            'after_download' => null,
        ]);
    }

    public function outbox(): OutboxServices
    {
        return OutboxServices::create($this->world->environment->app, $this->currentConfig());
    }

    /** A bin/import.php futtatása a teszt mappáival. @param list<string> $php a PHP kapcsolói @return array{int, string} */
    public function command(array $php = [], string ...$arguments): array
    {
        return $this->script('import.php', $php, ...$arguments);
    }

    /** @param list<string> $php a PHP kapcsolói @return array{int, string} kilépési kód és kimenet */
    public function script(string $name, array $php = [], string ...$arguments): array
    {
        $config = "{$this->root}/config.php";
        file_put_contents($config, '<?php return array_replace_recursive(require '
            . var_export(realpath((string) getenv('GA_APP_LOCAL_CONFIG')), true) . ', ' . var_export([
                'storage_root' => "{$this->root}/storage",
                'interface' => ['local_root' => "{$this->root}/remote"],
            ], true) . ');');
        $process = proc_open(
            [PHP_BINARY, ...$php, __DIR__ . "/../../bin/{$name}", ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            env_vars: ['GA_APP_LOCAL_CONFIG' => $config] + getenv(),
        );
        $output = stream_get_contents($pipes[1]);

        return [proc_close($process), $output];
    }

    /** @return list<string> a tároló egyik mappájának fájljai */
    public function stored(string $folder): array
    {
        return array_values(array_diff(scandir("{$this->root}/storage/{$folder}"), ['.', '..']));
    }

    /** @return array<string, mixed> */
    public function file(?int $id = null): array
    {
        return $this->world->rows(
            'SELECT * FROM inbound_files' . ($id === null ? ' ORDER BY id DESC LIMIT 1' : ' WHERE id = ' . $id),
        )[0];
    }

    /** @return list<string> sor:mező:kód */
    public function errors(?int $fileId = null): array
    {
        return $this->world->column(
            "SELECT CONCAT_WS(':', COALESCE(line_number, '-'), COALESCE(field, '-'), code) FROM inbound_file_errors
             WHERE inbound_file_id = ? ORDER BY id",
            [$fileId ?? $this->file()['id']],
        );
    }

    public function log(): string
    {
        return implode('', array_map(file_get_contents(...), glob("{$this->root}/storage/logs/*.log") ?: []));
    }

    public function remove(): void
    {
        self::delete($this->root);
    }

    private static function delete(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            unlink($path);

            return;
        }
        chmod($path, 0700);
        foreach (array_diff(scandir($path), ['.', '..']) as $entry) {
            self::delete("{$path}/{$entry}");
        }
        rmdir($path);
    }
}
