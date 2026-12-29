<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Csrf;
use App\Core\Response;
use App\Core\SessionManager;
use App\Core\Surface;
use App\Core\View;
use App\Domain\Inbound\NoticeStatus;
use App\Domain\Shared\Page;
use App\Domain\User\UserOverview;
use App\Http\Context;
use App\Http\OfficeInboundJson;
use App\Http\ReceivingJson;
use App\Http\ReturnPath;
use App\Http\WarehouseServices;

/** HTML-oldalak. A képernyők a views mappában készülnek; adatot a JSON-végpontok módosítanak. */
final readonly class PageController
{
    public function __construct(
        private View $view,
        private UserOverview $overview,
        private ReturnPath $returnPath,
        private WarehouseServices $warehouse,
    ) {
    }

    /** A belépéshez is kell CSRF-token, ezért a süti nélküli látogató itt kap véletlen azonosítót. */
    public function login(Context $context, Surface $surface): Response
    {
        $id = $context->cookieId ?? SessionManager::newId();
        $html = $this->view->page("{$surface->value}/login", 'Belépés', [
            'returnTo' => $this->returnTo($context),
        ], Csrf::token($id));

        return Response::html($html)->with($context->cookieId === null ? SessionManager::cookie($id) : []);
    }

    public function password(Context $context, Surface $surface): Response
    {
        return $this->show($context, "{$surface->value}/password", 'Jelszócsere', [
            'returnTo' => $this->returnTo($context),
            'isTemporary' => $context->user()->user->hasTemporaryPassword(),
        ]);
    }

    public function home(Context $context, Surface $surface): Response
    {
        return $this->show($context, "{$surface->value}/home", 'Kezdőlap');
    }

    public function users(Context $context): Response
    {
        return $this->show($context, 'desktop/users', 'Felhasználók', [
            'list' => UserController::listFrom($this->overview, $context->user()->actor, $context->request),
            'filter' => [
                'q' => $context->request->queryString('q'),
                'status' => $context->request->queryString('status'),
            ],
            'options' => $this->overview->options($context->user()->actor),
        ]);
    }

    public function user(Context $context): Response
    {
        return $this->show($context, 'desktop/user', 'Felhasználó', [
            'account' => $this->overview->user($context->user()->actor, $context->parameters['id']),
            'options' => $this->overview->options($context->user()->actor),
        ]);
    }

    // ---------------------------------------------------------------- Irodai beérkeztetés

    public function inbound(Context $context): Response
    {
        return $this->show($context, 'desktop/inbound', 'Beérkezések', [
            'list' => ShipmentController::listFrom($this->warehouse, $context),
            'filter' => [
                'status' => array_map(
                    static fn (NoticeStatus $status): string => $status->value,
                    ShipmentController::statuses($context->request->queryString('status')),
                ),
                'q' => $context->request->queryString('q'),
            ],
        ]);
    }

    public function inboundPending(Context $context): Response
    {
        return $this->show($context, 'desktop/inbound-pending', 'Beérkezett, betárolásra vár', [
            'list' => PackageController::pendingItemsFrom($this->warehouse, $context),
        ]);
    }

    public function inboundShipment(Context $context): Response
    {
        $overview = $this->warehouse->inbound()->overview;
        [$actor, $id] = [$context->user()->actor, $context->parameters['id']];

        return $this->show($context, 'desktop/inbound-shipment', 'Szállítmány', [
            'shipment' => OfficeInboundJson::shipment($overview->shipment($actor, $id)),
            'differences' => OfficeInboundJson::differences($overview->differences($actor, $id, withResolvedGoods: true)),
        ]);
    }

    public function inboundPackage(Context $context): Response
    {
        $overview = $this->warehouse->inbound()->overview;
        [$actor, $id] = [$context->user()->actor, $context->parameters['id']];

        return $this->show($context, 'desktop/inbound-package', 'Kolli', [
            'package' => OfficeInboundJson::package($overview->package($actor, $id)),
            'receipts' => ReceivingJson::receipts($overview->receipts($actor, $id))['receipts'],
        ]);
    }

    public function inboundFiles(Context $context): Response
    {
        $status = InboundFileController::status($context->request);

        return $this->show($context, 'desktop/inbound-files', 'Importfájlok', [
            'list' => OfficeInboundJson::filePage($this->warehouse->inbound()->overview->filePage(
                $context->user()->actor,
                $status,
                self::pageOf($context),
            )),
            'filter' => ['status' => $status?->value],
        ]);
    }

    public function inboundFile(Context $context): Response
    {
        return $this->show($context, 'desktop/inbound-file', 'Importfájl', [
            'file' => OfficeInboundJson::file($this->warehouse->inbound()->overview->file(
                $context->user()->actor,
                $context->parameters['id'],
                self::pageOf($context),
            )),
        ]);
    }

    public function newItem(Context $context): Response
    {
        $owners = $this->warehouse->stock()->itemOwners->all($context->user()->actor);

        return $this->show($context, 'desktop/item-new', 'Új cikk felvétele', [
            'owners' => $owners,
            'prefill' => ItemController::prefill($this->warehouse, $context, $owners),
        ]);
    }

    // ---------------------------------------------------------------- Raktár

    /*
     * A raktári oldalak csak keretek: adatot nem kérdeznek le, ezért nem létező azonosítónál is megjelennek. A 404-et a
     * JSON-végpont adja, így a lejárt munkamenet mobilon helyben, az oldal elhagyása nélkül újítható meg.
     */

    public function receiving(Context $context): Response
    {
        return $this->show($context, 'mobile/receiving', 'Átvétel');
    }

    public function shipment(Context $context): Response
    {
        return $this->show($context, 'mobile/shipment', 'Szállítmány', ['shipmentId' => $context->parameters['id']]);
    }

    public function unpack(Context $context): Response
    {
        return $this->show($context, 'mobile/unpack', 'Kipakolás');
    }

    public function package(Context $context): Response
    {
        return $this->show($context, 'mobile/package', 'Kolli', ['packageId' => $context->parameters['id']]);
    }

    public function finish(Context $context): Response
    {
        return $this->show($context, 'mobile/finish', 'Átvétel befejezése', ['shipmentId' => $context->parameters['id']]);
    }

    public function putaway(Context $context): Response
    {
        return $this->show($context, 'mobile/putaway', 'Betárolás');
    }

    public function noFitReports(Context $context): Response
    {
        return $this->show($context, 'mobile/no-fit', '„Nem fér el” jelzések');
    }

    public function noFitReport(Context $context): Response
    {
        return $this->show($context, 'mobile/no-fit-report', '„Nem fér el” jelzés', ['reportId' => $context->parameters['id']]);
    }

    public function newParts(Context $context): Response
    {
        return $this->show($context, 'mobile/new-parts', 'Új cikkek');
    }

    public function newPart(Context $context): Response
    {
        return $this->show($context, 'mobile/new-part', 'Új cikk', ['itemId' => $context->parameters['id']]);
    }

    public function transfers(Context $context): Response
    {
        return $this->show($context, 'mobile/transfers', 'Áthelyezések');
    }

    public function transferStart(Context $context): Response
    {
        return $this->show($context, 'mobile/transfer-start', 'Áthelyezés indítása');
    }

    public function transfer(Context $context): Response
    {
        return $this->show($context, 'mobile/transfer', 'Áthelyezés', ['taskId' => $context->parameters['id']]);
    }

    public function blocks(Context $context): Response
    {
        return $this->show($context, 'mobile/blocks', 'Zárolás és feloldás');
    }

    public function blockStart(Context $context): Response
    {
        return $this->show($context, 'mobile/block-start', 'Zárolás vagy feloldás indítása');
    }

    public function block(Context $context): Response
    {
        return $this->show($context, 'mobile/block', 'Zárolás vagy feloldás', ['taskId' => $context->parameters['id']]);
    }

    /** @param array<string, mixed> $data */
    private function show(Context $context, string $template, string $title, array $data = []): Response
    {
        return Response::html($this->view->page(
            $template,
            $title,
            $data + ['currentUser' => $context->user()],
            $context->csrfToken(),
        ));
    }

    private static function pageOf(Context $context): Page
    {
        return new Page($context->request->queryInt('page', 1), $context->request->queryInt('size', 50));
    }

    private function returnTo(Context $context): ?string
    {
        return $this->returnPath->accepted($context->request->queryString('return'));
    }
}
