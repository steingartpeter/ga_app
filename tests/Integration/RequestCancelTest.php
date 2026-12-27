<?php

declare(strict_types=1);

use App\Domain\Shared\ErrorCode;
use Tests\Support\Assert;
use Tests\Support\Browser;
use Tests\Support\Call;
use Tests\Support\CancelCall;
use Tests\Support\Environment;
use Tests\Support\Suite;
use Tests\Support\World;

/** Függő kérés végleges visszavonása: POST /api/requests/cancel. */
return static function (Suite $suite): void {
    /** Egy cikk átvett kollin; a visszaadott függvény új, 4 darabos készletre vételt készít. */
    $receipts = static function (World $w): callable {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->location('R', 'RECEIVING');
        $package = $w->package($owner, [[$item, 100]]);

        return static fn (): Call => $w->call('warehouse_worker', 'receive', $package, 'P-1', 'R', 4);
    };
    $cancel = static fn (Call $call): CancelCall => new CancelCall($call->actor, $call->requestId);
    $assertBooked = static function (World $w, int $receipts): void {
        Assert::same(
            [$receipts, $receipts, $receipts],
            [$w->count('stock_operations'), $w->count('stock_movements'), $w->count('inbound_receipts')],
            'Könyvelt átvételek',
        );
    };

    $suite->integration('Visszavonás után a késve érkező készletre vétel nem könyvel; a visszavonás ismételhető', static function (World $w) use ($receipts, $assertBooked): void {
        $web = $w->web();
        $call = $receipts($w)()->by($web->actor($web->account('bela', ['warehouse_worker'])));
        $b = $web->loggedIn('bela', 'mobile');
        $body = ['request_id' => $call->requestId->value];
        Assert::same(['recorded' => false], Browser::data($b->post('/api/requests/cancel', $body)));
        $w->refused(ErrorCode::RequestIdReused, $call);
        $before = $w->snapshot();
        // Nagybetűs azonosító is ugyanaz.
        foreach ([$body, ['request_id' => strtoupper($body['request_id'])]] as $again) {
            Assert::same(['recorded' => false], Browser::data($b->post('/api/requests/cancel', $again)));
        }
        $w->assertUnchanged($before, 'Az ismételt visszavonás változást hagyott');
        $assertBooked($w, 0);
        // A művelet új azonosítóval elölről kezdhető.
        $w->run($call->withNewRequestId());
        $assertBooked($w, 1);
    });

    $suite->integration('Már rögzített művelet visszavonása jelzi a rögzítést, és semmit nem változtat', static function (World $w) use ($receipts, $assertBooked): void {
        $web = $w->web();
        $call = $receipts($w)()->by($web->actor($web->account('bela', ['warehouse_worker'])));
        $first = $w->run($call);
        $b = $web->loggedIn('bela');
        $before = $w->snapshot();
        for ($i = 0; $i < 2; $i++) {
            Assert::same(['recorded' => true], Browser::data($b->post('/api/requests/cancel', ['request_id' => $call->requestId->value])));
        }
        Assert::same($first->receiptId, $w->run($call)->receiptId, 'Az eredeti kérés ismétlése az eredeti eredményt adja');
        $w->assertUnchanged($before, 'A visszavonás változást hagyott');
        $assertBooked($w, 1);
    });

    $suite->integration('Más felhasználó művelete és visszavonása is 409, további adat nélkül', static function (World $w) use ($receipts, $cancel): void {
        $web = $w->web();
        $web->account('anna', ['admin']);
        $new = $receipts($w);
        [$booked, $cancelled] = [$new(), $new()];
        $w->run($booked);
        Assert::same(false, $cancel($cancelled)->run($w->environment->app));
        $b = $web->loggedIn('anna');
        $before = $w->snapshot();
        foreach ([$booked, $cancelled] as $call) {
            $error = Browser::error($b->post('/api/requests/cancel', ['request_id' => $call->requestId->value]), 409, 'REQUEST_ID_REUSED');
            Assert::same(['code', 'message'], array_keys($error));
        }
        $w->assertUnchanged($before, 'Az idegen visszavonás változást hagyott');
    });

    $suite->integration('Hibás kérés 422; jogosultság nélküli bejelentkezett felhasználó is visszavonhat', static function (World $w): void {
        $web = $w->web();
        $web->account('nincs.joga', []);
        $b = $web->loggedIn('nincs.joga');
        foreach ([[], ['request_id' => null], ['request_id' => 5], ['request_id' => 'x']] as $body) {
            $error = Browser::error($b->post('/api/requests/cancel', $body), 422, 'INVALID_INPUT');
            Assert::same('request_id', $error['details']['field']);
        }
        Assert::same(0, $w->count('processed_requests'));
        Assert::same(['recorded' => false], Browser::data($b->post('/api/requests/cancel', ['request_id' => Call::newRequestId()->value])));
        Assert::same(1, $w->count('processed_requests', "action = 'request.cancel' AND response IS NOT NULL"));
    });

    foreach (['véglegesül' => false, 'visszagördül' => true] as $label => $fails) {
        $suite->integration("Futó készletre vétel közben érkező visszavonás megvárja, amíg az {$label}", static function (World $w) use ($receipts, $cancel, $assertBooked, $fails): void {
            $call = $receipts($w)();
            [$original, $cancellation] = $w->race($call, $cancel($call), firstFails: $fails);
            Assert::same($fails, $original->error !== null, 'Az eredeti kérés kimenetele');
            $cancellation->assertSuccess();
            Assert::same($fails ? [] : [1062], $cancellation->databaseErrors, 'A visszavonás szerverhibái');
            Assert::same(!$fails, $cancellation->result, 'recorded');
            $assertBooked($w, $fails ? 0 : 1);
            if ($fails) {
                $w->refused(ErrorCode::RequestIdReused, $call);
            } else {
                $w->run($call);
            }
            $assertBooked($w, $fails ? 0 : 1);
        });
    }

    $suite->integration('A visszavonás közben érkező eredeti kérés megvárja, és nem könyvel', static function (World $w) use ($receipts, $cancel, $assertBooked): void {
        $call = $receipts($w)();
        [$cancellation, $original] = $w->race($cancel($call), $call, 'UPDATE processed_requests');
        Assert::same(false, $cancellation->result);
        $original->assertRefused(ErrorCode::RequestIdReused);
        $assertBooked($w, 0);
    });

    $suite->integration('Ha a futó kérés nem fejeződik be időben, a visszavonás BUSY_TRY_AGAIN, és nem foglal azonosítót', static function (World $w) use ($receipts, $assertBooked): void {
        $call = $receipts($w)();
        $worker = $w->worker($call, 'UPDATE processed_requests');
        $worker->go();
        $worker->waitUntilPaused();
        $short = new CancelCall($call->actor, $call->requestId, 1);
        Assert::fails(ErrorCode::Busy, static fn (): bool => $short->run(Environment::connect('app')));
        Assert::same(0, $w->count('processed_requests'));
        $worker->go();
        $worker->outcome()->assertSuccess();
        Assert::same(true, $short->run(Environment::connect('app')));
        $assertBooked($w, 1);
    });
};
