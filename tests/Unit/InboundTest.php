<?php

declare(strict_types=1);

use App\Domain\Inbound\NoticeLine;
use App\Domain\Inbound\NoticeStatus;
use App\Domain\Inbound\ReceiptAllocation;
use App\Interface\Export\CsvWriter;
use App\Interface\Outbox\OutboxStatus;
use App\Interface\Transport\LocalTransport;
use App\Interface\Transport\RemoteFileException;
use Tests\Support\Assert;
use Tests\Support\Suite;

return static function (Suite $suite): void {
    $transitions = static function (array $cases): array {
        $allowed = [];
        foreach ($cases as $from) {
            foreach ($cases as $to) {
                if ($from->canChangeTo($to)) {
                    $allowed[] = "{$from->value}>{$to->value}";
                }
            }
        }

        return $allowed;
    };

    $suite->unit('Az avizó és a kimenő sor csak a specifikáció átmeneteit engedi (4.2, 4.3)', static function () use ($transitions): void {
        Assert::same([
            'ANNOUNCED>RECEIVING', 'ANNOUNCED>CLOSED', 'ANNOUNCED>CANCELLED', 'RECEIVING>ANNOUNCED',
            'RECEIVING>DISCREPANCY', 'RECEIVING>CLOSED', 'RECEIVING>CANCELLED', 'DISCREPANCY>RECEIVING', 'DISCREPANCY>CLOSED',
        ], $transitions(NoticeStatus::cases()));
        Assert::same(
            ['PENDING>SENDING', 'SENDING>PENDING', 'SENDING>SENT', 'SENDING>FAILED', 'FAILED>PENDING'],
            $transitions(OutboxStatus::cases()),
        );
    });

    $suite->unit('AC-52 Elosztás: sorrendben tölt, a többlet az utolsóé, a leltárra váró darab nem számít átvettnek', static function (): void {
        $line = static fn (int $id, int $expected, int $received, int $pending = 0): NoticeLine => NoticeLine::fromRow([
            'id' => $id, 'origin' => 'ADVISED', 'expected_quantity' => $expected, 'received_quantity' => $received,
            'count_pending_quantity' => $pending,
        ]);
        Assert::same([1 => 4, 2 => 2], ReceiptAllocation::distribute([$line(1, 4, 0), $line(2, 3, 0)], 6));
        Assert::same([1 => 4, 2 => 13], ReceiptAllocation::distribute([$line(1, 4, 0), $line(2, 3, 0)], 17));
        Assert::same([2 => 1], ReceiptAllocation::distribute([$line(1, 4, 4), $line(2, 3, 1)], 1));
        Assert::same([1 => 2, 2 => 1], ReceiptAllocation::distribute([$line(1, 4, 4, 2), $line(2, 3, 0)], 3));
        Assert::same([2 => 5], ReceiptAllocation::distribute([$line(1, 4, 9), $line(2, 3, 3)], 5));
    });

    $suite->unit('CSV: elválasztó, idézőjel, sorvég és képletinjektálás', static function (): void {
        Assert::same(
            "1;0;\"a;b\";\"a\"\"b\"\r\n'=x;'+x;'-x;'@x;ő\r\n",
            CsvWriter::write([[1, 0, 'a;b', 'a"b'], ['=x', '+x', '-x', '@x', 'ő']]),
        );
        foreach (["\t=x", "\r=x", "\n=x"] as $value) {
            Assert::true(!preg_match('/^"?[=\t\r\n]/', CsvWriter::write([[$value]])), json_encode($value));
        }
    });

    $suite->unit('Helyi feltöltés: felülírás, félkész maradék, hivatkozás követése nélkül', static function (): void {
        $base = sys_get_temp_dir() . '/ga_app_upload_' . bin2hex(random_bytes(6));
        array_map(mkdir(...), [$base, "{$base}/root", "{$base}/root/ki"]);
        file_put_contents("{$base}/titkos", 'kívül');
        try {
            $transport = new LocalTransport("{$base}/root", 'ki', null);
            $transport->upload('a.csv', '12345');
            $transport->upload('a.csv', 'új');
            Assert::same('új', file_get_contents("{$base}/root/ki/a.csv"));
            Assert::same(0640, fileperms("{$base}/root/ki/a.csv") & 0777);
            symlink("{$base}/titkos", "{$base}/root/ki/b.csv.part");
            symlink("{$base}/titkos", "{$base}/root/ki/b.csv");
            $transport->upload('b.csv', 'tartalom');
            Assert::same(['kívül', 'tartalom', false], [
                file_get_contents("{$base}/titkos"), file_get_contents("{$base}/root/ki/b.csv"), is_link("{$base}/root/ki/b.csv"),
            ]);
            foreach (['../a.csv', "a\r\nDELE x.csv", '', str_repeat('a', 252)] as $name) {
                Assert::throws(RemoteFileException::class, static fn () => $transport->upload($name, 'x'));
            }
            Assert::same(['a.csv', 'b.csv'], array_values(array_diff(scandir("{$base}/root/ki"), ['.', '..'])));
        } finally {
            array_map(unlink(...), [...glob("{$base}/root/ki/*"), "{$base}/titkos"]);
            array_map(rmdir(...), ["{$base}/root/ki", "{$base}/root", $base]);
        }
    });
};
