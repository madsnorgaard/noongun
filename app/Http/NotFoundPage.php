<?php

namespace App\Http;

use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page for an address that leads nowhere, in place of the plain 404 of
 * the framework. A request that asks for JSON keeps the plain answer, and
 * so does a route outside the "web" middleware, such as an image.
 *
 * An address that matches no route never reached the "web" middleware, so
 * the theme and the security headers are applied here. It has no session
 * either: the page is the same for everyone and names nobody.
 */
final class NotFoundPage
{
    public function __construct(
        private readonly SecurityHeaders $headers,
        private readonly HandleAppearance $appearance,
    ) {}

    public function __invoke(Response $response, Request $request): Response
    {
        if ($response->getStatusCode() !== Response::HTTP_NOT_FOUND || $request->expectsJson()) {
            return $response;
        }

        $route = $request->route();

        if ($route === null) {
            return $this->headers->handle($request, fn (Request $request): Response => $this->appearance->handle($request, $this->page(...)));
        }

        return in_array('web', $route->gatherMiddleware(), true) ? $this->page($request) : $response;
    }

    private function page(Request $request): Response
    {
        return Inertia::render('errors/NotFound', ['name' => config('app.name')])
            ->toResponse($request)
            ->setStatusCode(Response::HTTP_NOT_FOUND);
    }
}
