<?php
declare(strict_types=1);

namespace CakeTezos\Test\Service;

use CakeTezos\Domain\Network;
use CakeTezos\Service\TokenOwnership;

class TokenOwnershipTestStub extends TokenOwnership
{
    /**
     * @param bool $allowed Whether access is allowed.
     */
    public function __construct(private bool $allowed)
    {
        parent::__construct();
    }

    /**
     * @var \CakeTezos\Domain\Network|null
     */
    public ?Network $lastNetwork = null;

    /**
     * @param string $gate Gate name.
     * @param string $address Address.
     * @param \CakeTezos\Domain\Network|null $network Network.
     * @return bool
     */
    public function canAccess(string $gate, string $address, ?Network $network = null): bool
    {
        $this->lastNetwork = $network;

        return $this->allowed;
    }
}
