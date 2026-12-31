<?php

/*
 * This file is part of flectar/flarum-turnstile.
 *
 * Copyright (c) 2026 Flectar.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Flectar\Turnstile\Middleware;

use Flarum\Http\UrlGenerator;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\View\Factory;
use Laminas\Diactoros\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Adds the challenge to the maintenance login page. Extensions can replace that page
 * (ianm/twofactor does), so this works on the finished HTML instead of overriding the view.
 */
class AddLogInWidget implements MiddlewareInterface
{
    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected UrlGenerator $url,
        protected Factory $view
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);

        if (
            $request->getAttribute('routeName') !== 'maintenance.login'
            || $response->getStatusCode() !== 200
            || ! $this->settings->get('flectar-turnstile.signin')
        ) {
            return $response;
        }

        $body = new Stream('php://temp', 'wb+');
        $body->write($this->addWidget((string) $response->getBody()));
        $body->rewind();

        return $response->withBody($body)->withoutHeader('Content-Length');
    }

    protected function addWidget(string $html): string
    {
        $action = preg_quote(e($this->url->to('forum')->route('login')), '~');

        if (! preg_match('~<form\b[^>]*\baction=(["\'])'.$action.'\1.*?</form>~is', $html, $matches, PREG_OFFSET_CAPTURE)) {
            return $html;
        }

        [$form, $formOffset] = $matches[0];

        // The page already has its own challenge.
        if (str_contains($form, 'turnstileToken')) {
            return $html;
        }

        // Go above the submit button and the paragraph around it, which can't contain the widget's <div>.
        $submitButton = '~(?:<(?:p|div)\b[^>]*>\s*)?<(?:button|input)\b[^>]*\btype=["\']?submit\b~i';
        $offset = preg_match_all($submitButton, $form, $matches, PREG_OFFSET_CAPTURE)
            ? end($matches[0])[1]
            : (int) strripos($form, '</form>');

        return substr_replace($html, $this->view->make('flectar-turnstile::log-in-widget')->render(), $formOffset + $offset, 0);
    }
}
