<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Service\AuditLogService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Makes sure the audit log's context never outlives its request.
 *
 * AppController::beforeFilter() sets the context (who is signed in, IP, page);
 * this clears it before and after every request, so a request that does not go
 * through AppController (the API) never writes under somebody else's name.
 */
class AuditContextMiddleware implements MiddlewareInterface
{
    /**
     * @param \Psr\Http\Message\ServerRequestInterface $request The request.
     * @param \Psr\Http\Server\RequestHandlerInterface $handler The handler.
     * @return \Psr\Http\Message\ResponseInterface
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        AuditLogService::clearContext();
        try {
            return $handler->handle($request);
        } finally {
            AuditLogService::clearContext();
        }
    }
}
