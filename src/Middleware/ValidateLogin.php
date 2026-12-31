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

use Flectar\Turnstile\Validator\TurnstileValidator;
use Flarum\Http\RequestUtil;
use Flarum\Http\UrlGenerator;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Arr;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\ValidationException;
use Laminas\Diactoros\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class ValidateLogin implements MiddlewareInterface
{
    protected const SESSION_KEY = 'flectar-turnstile.pending_login';

    protected const TOKEN_LIFETIME = 300;

    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected TurnstileValidator $validator,
        protected UrlGenerator $url,
        protected Repository $cache
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (
            $request->getAttribute('routeName') !== 'login'
            || ! $this->settings->get('flectar-turnstile.signin')
        ) {
            return $handler->handle($request);
        }

        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $session = $request->getAttribute('session');

        if ($this->isSecondStep($session, $body)) {
            return $handler->handle($request);
        }

        // Login extensions can replace the controller and skip Flarum's LogInValidator.
        try {
            $this->validator->assertValid(['turnstileToken' => Arr::get($body, 'turnstileToken')]);
        } catch (ValidationException $exception) {
            if (! RequestUtil::isHtmlRequest($request)) {
                throw $exception;
            }

            // Match Flarum's HTML login flow so the visitor can retry with a fresh challenge.
            $session->put('errors', new MessageBag($exception->errors()));

            return new RedirectResponse($this->url->to('forum')->route('maintenance.login'));
        }

        $response = $handler->handle($request);

        // A wrong password is a 401. This login needs something more, such as a 2FA code.
        if ($response->getStatusCode() === 422) {
            $session->put(self::SESSION_KEY, [
                'fingerprint' => $this->fingerprint($body),
                'expiresAt' => time() + self::TOKEN_LIFETIME,
            ]);
        }

        return $response;
    }

    /**
     * A two-step login can send the same form twice (ianm/twofactor does for security keys on
     * the maintenance page), but Cloudflare verifies a token only once. Accept the token one
     * more time, from the same session and for the same user. Sessions aren't locked, so the
     * cache is what stops simultaneous requests from all using that one time.
     *
     * @param array<string, mixed> $body
     */
    protected function isSecondStep(Session $session, array $body): bool
    {
        $pending = $session->pull(self::SESSION_KEY);
        $fingerprint = $this->fingerprint($body);

        return is_array($pending)
            && $pending['expiresAt'] > time()
            && hash_equals($pending['fingerprint'], $fingerprint)
            && $this->cache->add(self::SESSION_KEY.'.'.$fingerprint, true, self::TOKEN_LIFETIME);
    }

    /**
     * @param array<string, mixed> $body
     */
    protected function fingerprint(array $body): string
    {
        return hash('sha256', serialize([Arr::get($body, 'identification'), Arr::get($body, 'turnstileToken')]));
    }
}
