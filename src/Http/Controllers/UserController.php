<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\UtcTime;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Page;
use App\Domain\Shared\ValidationException;
use App\Domain\User\Actor;
use App\Domain\User\IssuedPassword;
use App\Domain\User\UserOverview;
use App\Domain\User\UserService;
use App\Domain\User\UserStatus;
use App\Http\Context;

final readonly class UserController
{
    public function __construct(private UserService $users, private UserOverview $overview)
    {
    }

    public function index(Context $context): Response
    {
        return Response::data(self::listFrom($this->overview, $context->user()->actor, $context->request));
    }

    public function options(Context $context): Response
    {
        return Response::data($this->overview->options($context->user()->actor));
    }

    public function show(Context $context): Response
    {
        return $this->current($context);
    }

    public function create(Context $context): Response
    {
        $request = $context->request;

        return $this->issued($context, $this->users->createUser(
            $context->user()->actor,
            $request->string('username'),
            $request->string('display_name'),
            $request->strings('roles'),
            $request->ints('owner_ids'),
        ), 201);
    }

    public function update(Context $context): Response
    {
        $request = $context->request;
        $this->users->updateUser(
            $context->user()->actor,
            $context->parameters['id'],
            $request->int('version'),
            $request->string('display_name'),
            $request->strings('roles'),
            $request->ints('owner_ids'),
        );

        return $this->current($context);
    }

    public function deactivate(Context $context): Response
    {
        $this->users->deactivateUser(
            $context->user()->actor,
            $context->parameters['id'],
            $context->request->int('version'),
        );

        return $this->current($context);
    }

    public function reactivate(Context $context): Response
    {
        $this->users->reactivateUser(
            $context->user()->actor,
            $context->parameters['id'],
            $context->request->int('version'),
        );

        return $this->current($context);
    }

    public function issuePassword(Context $context): Response
    {
        return $this->issued($context, $this->users->issueTemporaryPassword(
            $context->user()->actor,
            $context->parameters['id'],
            $context->request->int('version'),
        ), 200);
    }

    public function unlock(Context $context): Response
    {
        $this->users->unlockUser($context->user()->actor, $context->parameters['id']);

        return $this->current($context);
    }

    /** @return array<string, mixed> a lista a lekérdezés szűrőivel; az oldal és a JSON-végpont közös része */
    public static function listFrom(UserOverview $overview, Actor $actor, Request $request): array
    {
        $status = $request->queryString('status');

        return $overview->users(
            $actor,
            $status === null ? null : (UserStatus::tryFrom($status)
                ?? throw new ValidationException(ErrorCode::InvalidInput, 'Ismeretlen állapot.', ['field' => 'status'])),
            $request->queryString('q'),
            new Page($request->queryInt('page', 1), $request->queryInt('size', 50)),
        );
    }

    /** A felhasználó a módosítás utáni állapotában, az új változatszámmal. */
    private function current(Context $context): Response
    {
        return Response::data($this->overview->user($context->user()->actor, $context->parameters['id']));
    }

    /** Az ideiglenes jelszó kizárólag ebben a válaszban szerepel. */
    private function issued(Context $context, IssuedPassword $issued, int $status): Response
    {
        return Response::data([
            'user' => $this->overview->user($context->user()->actor, $issued->userId),
            'temporary_password' => $issued->password,
            'expires_at' => UtcTime::toIso($issued->expiresAt),
        ], $status);
    }
}
