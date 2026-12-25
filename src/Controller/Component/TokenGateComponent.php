<?php
declare(strict_types=1);

namespace CakeTezos\Controller\Component;

use ArrayAccess;
use Authentication\IdentityInterface;
use Cake\Controller\Component;
use Cake\Core\Configure;
use Cake\Http\Exception\ForbiddenException;
use CakeTezos\Domain\Network;
use CakeTezos\Service\TokenOwnership;

/**
 * Controller component for token/NFT gated authorization.
 *
 * @method \Cake\Controller\Controller getController()
 */
class TokenGateComponent extends Component
{
    /**
     * @var array<string, mixed>
     */
    protected array $_defaultConfig = [
        'identityAddressField' => 'address',
    ];

    /**
     * @var \CakeTezos\Service\TokenOwnership|null
     */
    protected ?TokenOwnership $ownership = null;

    /**
     * @param \CakeTezos\Service\TokenOwnership $ownership Ownership service.
     * @return void
     */
    public function setOwnership(TokenOwnership $ownership): void
    {
        $this->ownership = $ownership;
    }

    /**
     * Check whether the current identity (or an explicit address) can access a gate.
     *
     * @param string $gate Gate name configured under `CakeTezos.tokenGates`.
     * @param string|null $address Explicit address override.
     * @return bool
     */
    public function canAccess(string $gate, ?string $address = null): bool
    {
        $address ??= $this->identityAddress();
        if ($address === null) {
            return false;
        }

        $configuredNetwork = Configure::read('CakeTezos.tokenGates.' . $gate . '.network');
        $network = null;
        if (!is_string($configuredNetwork) || $configuredNetwork === '') {
            $networkName = $this->getController()->getRequest()->getSession()->read('CakeTezos.Network');
            $network = is_string($networkName) ? Network::tryFrom($networkName) : null;
        }

        return $this->ownership()->canAccess($gate, $address, $network);
    }

    /**
     * Throw a 403 unless the current identity can access the gate.
     *
     * @param string $gate Gate name configured under `CakeTezos.tokenGates`.
     * @param string|null $address Explicit address override.
     * @return void
     * @throws \Cake\Http\Exception\ForbiddenException
     */
    public function assertAccess(string $gate, ?string $address = null): void
    {
        if (!$this->canAccess($gate, $address)) {
            throw new ForbiddenException('Token gate access denied.');
        }
    }

    /**
     * @return \CakeTezos\Service\TokenOwnership
     */
    protected function ownership(): TokenOwnership
    {
        return $this->ownership ??= new TokenOwnership();
    }

    /**
     * Read the Tezos address from the current authentication identity.
     *
     * @return string|null
     */
    protected function identityAddress(): ?string
    {
        $identity = $this->getController()->getRequest()->getAttribute('identity');
        if ($identity === null) {
            return null;
        }

        $data = $identity instanceof IdentityInterface
            ? $identity->getOriginalData()
            : $identity;

        if (!is_array($data) && !$data instanceof ArrayAccess) {
            return null;
        }

        $field = (string)$this->getConfig('identityAddressField');
        $address = $data[$field] ?? null;

        return is_string($address) && $address !== '' ? $address : null;
    }
}
