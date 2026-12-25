<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Interface\Transport\TransportSettings;

/** Bejövő fájlcsatorna. */
final readonly class Channel
{
    public function __construct(
        public int $id,
        public string $code,
        public TransportSettings $transport,
        /** A kész fájl nevének mintája, például *.csv. */
        public string $filePattern,
        /** Stabil méret módszer: a fájl csak két egyező futás után kész. Különben az átnevezés jelzi. */
        public bool $requiresStableSize,
        /** Letöltés után a távoli archív mappába kerül; különben törlődik. */
        public bool $archivesRemotely,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            $row['code'],
            new TransportSettings(
                $row['transport'],
                $row['directory'],
                $row['remote_archive_directory'],
                $row['host'],
                $row['port'] === null ? null : (int) $row['port'],
                $row['username'],
                $row['secret_key'],
                $row['host_key_fingerprint'],
            ),
            $row['file_pattern'],
            $row['completeness'] === 'STABLE_SIZE',
            $row['after_download'] === 'ARCHIVE',
        );
    }

    /** A pont kezdetű név a szokás szerint félkész vagy rejtett fájl, ezért csak kifejezett mintával kész. */
    public function matches(string $name): bool
    {
        return fnmatch($this->filePattern, $name, FNM_NOESCAPE | FNM_PERIOD);
    }
}
