<?php

declare(strict_types=1);

namespace MonkeysLegion\Session\Middleware;

use MonkeysLegion\Http\Middleware\SessionCsrfMiddleware;
use MonkeysLegion\Session\SessionManager;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Adapts the active SessionManager to the HTTP session CSRF middleware.
 *
 * Subclasses can override `$except` for routes that do not use session
 * authentication. Use exact paths or subtree prefixes ending in `/`.
 */
class VerifyCsrfToken implements MiddlewareInterface
{
    /** @var list<string> Exact paths or subtree prefixes ending in `/`. */
    protected array $except = [];

    /** @param ?string $origin Trusted application origin, e.g. https://app.example.com. */
    public function __construct(
        protected readonly SessionManager $manager,
        private readonly ?string $origin = null,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // Read the current exclusions so subclasses can configure them after construction.
        return (new SessionCsrfMiddleware(
            sessionToken: fn (): ?string => $this->manager->isStarted() ? $this->manager->token() : null,
            origin: $this->origin,
            except: $this->except,
        ))->process($request, $handler);
    }
}
