<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Csrf;
use App\Core\Response;
use App\Core\SessionManager;
use App\Core\Surface;
use App\Core\View;
use App\Domain\User\UserOverview;
use App\Http\Context;
use App\Http\ReturnPath;

/** HTML-oldalak. A képernyők a views mappában készülnek; adatot a JSON-végpontok módosítanak. */
final readonly class PageController
{
    public function __construct(
        private View $view,
        private UserOverview $overview,
        private ReturnPath $returnPath,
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

    private function returnTo(Context $context): ?string
    {
        return $this->returnPath->accepted($context->request->queryString('return'));
    }
}
