<?php
declare(strict_types=1);

namespace CakeTezos\Middleware;

use ArrayAccess;
use Authentication\IdentityInterface;
use Cake\Core\InstanceConfigTrait;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Cake\Routing\Router;
use CakeTezos\Domain\Network;
use CakeTezos\Service\TokenOwnership;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Middleware enforcing a named token gate globally.
 */
class TokenGateMiddleware implements MiddlewareInterface
{
    use InstanceConfigTrait;

    /**
     * @var array<string, mixed>
     */
    protected array $_defaultConfig = [
        'gate' => null,
        'identityAddressField' => 'address',
        'network' => null,
        'redirect' => null,
        'only' => [],
        'allow' => [
            ['plugin' => 'CakeTezos', 'controller' => 'Challenge', 'action' => 'index'],
            ['plugin' => 'CakeTezos', 'controller' => 'Wallet', 'action' => 'login'],
            ['plugin' => 'CakeTezos', 'controller' => 'Wallet', 'action' => 'logout'],
        ],
    ];

    /**
     * @var \CakeTezos\Service\TokenOwnership|null
     */
    protected ?TokenOwnership $ownership = null;

    /**
     * @param array<string, mixed> $config Middleware configuration.
     */
    public function __construct(array $config = [])
    {
        $allow = $config['allow'] ?? [];
        unset($config['allow']);

        $this->setConfig($config);
        $this->setConfig('allow', array_values(array_merge(
            (array)$this->getConfig('allow', []),
            is_array($allow) ? $allow : [],
        )));
    }

    /**
     * @param \CakeTezos\Service\TokenOwnership $ownership Ownership service.
     * @return void
     */
    public function setOwnership(TokenOwnership $ownership): void
    {
        $this->ownership = $ownership;
    }

    /**
     * @param \Psr\Http\Message\ServerRequestInterface $request Request.
     * @param \Psr\Http\Server\RequestHandlerInterface $handler Handler.
     * @return \Psr\Http\Message\ResponseInterface
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$request instanceof ServerRequest) {
            return $handler->handle($request);
        }

        $only = (array)$this->getConfig('only', []);
        if ($only !== [] && !$this->matchesAnyRoute($request, $only)) {
            return $handler->handle($request);
        }

        if ($this->isAllowedRoute($request)) {
            return $handler->handle($request);
        }

        $address = $this->identityAddress($request);
        if ($address !== null && $this->isHolder($address)) {
            return $handler->handle($request);
        }

        return $this->deny($request);
    }

    /**
     * @param string $address Tezos address.
     * @return bool
     */
    protected function isHolder(string $address): bool
    {
        $gate = $this->getConfig('gate');
        if (!is_string($gate) || $gate === '') {
            throw new InvalidArgumentException('A token gate name is required.');
        }

        $network = null;
        $configuredNetwork = $this->getConfig('network');
        if ($configuredNetwork instanceof Network) {
            $network = $configuredNetwork;
        } elseif (is_string($configuredNetwork) && $configuredNetwork !== '') {
            $network = Network::tryFrom($configuredNetwork);
            if ($network === null) {
                throw new InvalidArgumentException(
                    sprintf('Unknown token gate network `%s`.', $configuredNetwork),
                );
            }
        }

        return $this->ownership()->canAccess($gate, $address, $network);
    }

    /**
     * @param \Cake\Http\ServerRequest $request Request.
     * @return bool
     */
    protected function isAllowedRoute(ServerRequest $request): bool
    {
        return $this->matchesAnyRoute($request, (array)$this->getConfig('allow', []));
    }

    /**
     * @param \Cake\Http\ServerRequest $request Request.
     * @param array<mixed> $patterns Route patterns.
     * @return bool
     */
    protected function matchesAnyRoute(ServerRequest $request, array $patterns): bool
    {
        $route = [
            'plugin' => $request->getParam('plugin'),
            'prefix' => $request->getParam('prefix'),
            'controller' => $request->getParam('controller'),
            'action' => $request->getParam('action'),
        ];

        foreach ($patterns as $pattern) {
            if (!is_array($pattern)) {
                continue;
            }

            $matches = true;
            foreach (['plugin', 'prefix', 'controller', 'action'] as $key) {
                if (!array_key_exists($key, $pattern)) {
                    continue;
                }

                $expected = $pattern[$key];
                if ($expected !== '*' && $expected !== $route[$key]) {
                    $matches = false;
                    break;
                }
            }

            if ($matches) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \Cake\Http\ServerRequest $request Request.
     * @return string|null
     */
    protected function identityAddress(ServerRequest $request): ?string
    {
        $identity = $request->getAttribute('identity');
        if ($identity === null) {
            return null;
        }

        $data = $identity instanceof IdentityInterface
            ? $identity->getOriginalData()
            : $identity;

        if (!is_array($data) && !$data instanceof ArrayAccess) {
            return null;
        }

        $field = (string)$this->getConfig('identityAddressField', 'address');
        $address = $data[$field] ?? null;

        return is_string($address) && $address !== '' ? $address : null;
    }

    /**
     * @param \Cake\Http\ServerRequest $request Request.
     * @return \Psr\Http\Message\ResponseInterface
     */
    protected function deny(ServerRequest $request): ResponseInterface
    {
        $redirect = $this->getConfig('redirect');
        if (is_array($redirect)) {
            $redirect = Router::url($redirect);
        }

        if (!is_string($redirect) || $redirect === '') {
            $response = new Response();

            return $response->withStatus(403);
        }

        return (new Response())->withStatus(302)->withLocation($redirect);
    }

    /**
     * @return \CakeTezos\Service\TokenOwnership
     */
    protected function ownership(): TokenOwnership
    {
        return $this->ownership ??= new TokenOwnership();
    }
}
