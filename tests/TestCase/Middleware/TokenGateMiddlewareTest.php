<?php
declare(strict_types=1);

namespace CakeTezos\Test\TestCase\Middleware;

use Authentication\Identity;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Cake\TestSuite\TestCase;
use CakeTezos\Middleware\TokenGateMiddleware;
use CakeTezos\Test\Service\TokenOwnershipTestStub;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class TokenGateMiddlewareTest extends TestCase
{
    /**
     * @param bool $allowed Whether stub ownership allows access.
     * @param array<string, mixed> $config Middleware config.
     * @return \CakeTezos\Middleware\TokenGateMiddleware
     */
    private function middleware(bool $allowed, array $config = []): TokenGateMiddleware
    {
        $middleware = new TokenGateMiddleware($config + [
            'gate' => 'holders',
            'redirect' => '/gate',
        ]);
        $middleware->setOwnership(new TokenOwnershipTestStub($allowed));

        return $middleware;
    }

    /**
     * @param array<string, mixed> $params Route params.
     * @param string|null $address Identity address.
     * @return \Cake\Http\ServerRequest
     */
    private function request(array $params = [], ?string $address = null): ServerRequest
    {
        $request = new ServerRequest([
            'url' => '/notes',
            'params' => $params + [
                'plugin' => null,
                'controller' => 'Notes',
                'action' => 'index',
            ],
        ]);

        if ($address !== null) {
            $request = $request->withAttribute('identity', new Identity(['address' => $address]));
        }

        return $request;
    }

    /**
     * @return \Psr\Http\Server\RequestHandlerInterface
     */
    private function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            /**
             * @param \Psr\Http\Message\ServerRequestInterface $request Request.
             * @return \Psr\Http\Message\ResponseInterface
             */
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new Response())->withStatus(200);
            }
        };
    }

    /**
     * @return void
     */
    public function testHolderIsAllowed(): void
    {
        $response = $this->middleware(true)->process(
            $this->request([], 'tz1VSUr8wwNhLAzempoch5d6hLRiTh8Cjcjb'),
            $this->handler(),
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    /**
     * @return void
     */
    public function testUnauthenticatedUserIsRedirected(): void
    {
        $response = $this->middleware(true)->process($this->request(), $this->handler());

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/gate', $response->getHeaderLine('Location'));
    }

    /**
     * @return void
     */
    public function testNonHolderIsRedirected(): void
    {
        $response = $this->middleware(false)->process(
            $this->request([], 'tz1VSUr8wwNhLAzempoch5d6hLRiTh8Cjcjb'),
            $this->handler(),
        );

        $this->assertSame(302, $response->getStatusCode());
    }

    /**
     * @return void
     */
    public function testAllowedAuthRouteSkipsGate(): void
    {
        $request = $this->request([
            'plugin' => 'CakeTezos',
            'controller' => 'Wallet',
            'action' => 'login',
        ]);

        $response = $this->middleware(false)->process($request, $this->handler());

        $this->assertSame(200, $response->getStatusCode());
    }

    /**
     * @return void
     */
    public function testCustomAllowedRouteSkipsGate(): void
    {
        $request = $this->request([
            'controller' => 'Gate',
            'action' => 'index',
        ]);

        $response = $this->middleware(false, [
            'allow' => [
                ['controller' => 'Gate', 'action' => 'index'],
            ],
        ])->process($request, $this->handler());

        $this->assertSame(200, $response->getStatusCode());
    }

    /**
     * @return void
     */
    public function testOnlyNonMatchingRouteSkipsGate(): void
    {
        $request = $this->request([
            'controller' => 'Blog',
            'action' => 'index',
        ]);

        $response = $this->middleware(true, [
            'only' => [
                ['plugin' => 'LogReader', 'controller' => 'LogReader'],
            ],
        ])->process($request, $this->handler());

        $this->assertSame(200, $response->getStatusCode());
    }

    /**
     * @return void
     */
    public function testOnlyMatchingRouteRequiresHolder(): void
    {
        $request = $this->request([
            'plugin' => 'LogReader',
            'controller' => 'LogReader',
            'action' => 'index',
        ]);

        $response = $this->middleware(false, [
            'only' => [
                ['plugin' => 'LogReader', 'controller' => 'LogReader'],
            ],
        ])->process($request, $this->handler());

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/gate', $response->getHeaderLine('Location'));
    }

    /**
     * @return void
     */
    public function testOnlyPrefixMatchingRouteRequiresHolder(): void
    {
        $request = $this->request([
            'prefix' => 'Admin',
            'controller' => 'Users',
            'action' => 'index',
        ]);

        $response = $this->middleware(false, [
            'only' => [
                ['prefix' => 'Admin'],
            ],
        ])->process($request, $this->handler());

        $this->assertSame(302, $response->getStatusCode());
    }

    /**
     * @return void
     */
    public function testMissingRedirectReturnsForbidden(): void
    {
        $response = $this->middleware(true, ['redirect' => null])->process(
            $this->request(),
            $this->handler(),
        );

        $this->assertSame(403, $response->getStatusCode());
    }
}
