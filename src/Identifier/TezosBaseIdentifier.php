<?php
declare(strict_types=1);

namespace CakeTezos\Identifier;

use ArrayAccess;
use ArrayObject;
use Authentication\Identifier\AbstractIdentifier;
use InvalidArgumentException;
use Pezos\Keys\PubKey;
use Throwable;

/**
 * An identifier that returns the address, given a message and its signature
 */
class TezosBaseIdentifier extends AbstractIdentifier
{
    /**
     * @var string
     */
    public const CREDENTIAL_PK = 'pk';

    /**
     * @var string
     */
    public const CREDENTIAL_PKH = 'pkh';

    /**
     * @var string
     */
    public const CREDENTIAL_MESSAGE = 'message';

    /**
     * @var string
     */
    public const CREDENTIAL_SIGNATURE = 'signature';

    /**
     * Default configuration.
     *
     * @var array<string, string>
     */
    protected array $_defaultConfig = [
        'addressField' => 'address',
    ];

    /**
     * @param array<string, string> $credentials
     * @return \ArrayAccess<string, string>|array<string, string>|null
     */
    public function identify(array $credentials): ArrayAccess|array|null
    {
        if (
            !isset($credentials[static::CREDENTIAL_PK])
            || !isset($credentials[static::CREDENTIAL_PKH])
            || !isset($credentials[static::CREDENTIAL_MESSAGE])
            || !isset($credentials[static::CREDENTIAL_SIGNATURE])
        ) {
            return null;
        }

        $address = $this->_verifiedAddress(
            $credentials[static::CREDENTIAL_PK],
            $credentials[static::CREDENTIAL_PKH],
            $credentials[static::CREDENTIAL_MESSAGE],
            $credentials[static::CREDENTIAL_SIGNATURE],
        );

        return $address !== null
            ? new ArrayObject([$this->getConfig('addressField') => $address])
            : null;
    }

    /**
     * Verify the signature and ensure the submitted address belongs to the public key.
     *
     * @param string $pk Public key.
     * @param string $pkh Claimed address.
     * @param string $message Signed message.
     * @param string $signature Signature.
     * @return string|null
     */
    protected function _verifiedAddress(string $pk, string $pkh, string $message, string $signature): ?string
    {
        try {
            $pubKey = PubKey::fromBase58($pk);
        } catch (InvalidArgumentException) {
            return null;
        }

        if (!hash_equals($pubKey->getAddress(), $pkh)) {
            return null;
        }

        try {
            if (!$pubKey->verifySignature($signature, $message)) {
                return null;
            }
        } catch (Throwable) {
            return null;
        }

        return $pubKey->getAddress();
    }
}
