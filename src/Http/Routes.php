<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Access;
use App\Core\Router;
use App\Core\Surface;
use App\Domain\User\Permission;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\RequestController;
use App\Http\Controllers\UserController;

/** Az alkalmazás összes útvonala a hozzáférési szabályával. A leírásuk: docs/api.md. */
final class Routes
{
    public static function register(
        Router $router,
        AuthController $auth,
        UserController $users,
        PageController $pages,
        RequestController $requests,
    ): void {
        $manage = Access::permission(Permission::UserManage);
        $anyone = Access::authenticated();
        $evenTemporary = Access::authenticated(withTemporaryPassword: true);

        foreach (Surface::cases() as $surface) {
            $router->add('GET', $surface->loginPath(), Access::public(), static fn (Context $c) => $pages->login($c, $surface));
            $router->add('GET', $surface->passwordPath(), $evenTemporary, static fn (Context $c) => $pages->password($c, $surface));
            $router->add('GET', $surface->home(), $anyone, static fn (Context $c) => $pages->home($c, $surface));
        }
        $router->add('GET', '/users', $manage, $pages->users(...));
        $router->add('GET', '/users/{id}', $manage, $pages->user(...));

        $router->add('POST', '/api/login', Access::public(), $auth->login(...));
        $router->add('POST', '/api/logout', $evenTemporary, $auth->logout(...));
        $router->add('POST', '/api/password', $evenTemporary, $auth->changePassword(...));
        $router->add('GET', '/api/session', Access::authenticated(withoutExpectedUser: true), $auth->session(...));

        $router->add('POST', '/api/requests/cancel', $anyone, $requests->cancel(...));

        $router->add('GET', '/api/users', $manage, $users->index(...));
        $router->add('POST', '/api/users', $manage, $users->create(...));
        $router->add('GET', '/api/users/options', $manage, $users->options(...));
        $router->add('GET', '/api/users/{id}', $manage, $users->show(...));
        $router->add('PUT', '/api/users/{id}', $manage, $users->update(...));
        $router->add('POST', '/api/users/{id}/deactivate', $manage, $users->deactivate(...));
        $router->add('POST', '/api/users/{id}/reactivate', $manage, $users->reactivate(...));
        $router->add('POST', '/api/users/{id}/temporary-password', $manage, $users->issuePassword(...));
        $router->add('POST', '/api/users/{id}/unlock', $manage, $users->unlock(...));
    }
}
