<?php
declare(strict_types=1);

namespace CakeTezos\Authenticator;

use Authentication\Authenticator\AbstractAuthenticator;
use Authentication\Authenticator\Result;
use Authentication\Authenticator\ResultInterface;
use Authentication\UrlChecker\UrlCheckerTrait;
use Cake\Core\Configure;
use Cake\Http\ServerRequest;
use CakeTezos\Domain\Network;
use CakeTezos\Identifier\TezosBaseIdentifier;
use CakeTezos\Service\ChallengeService;
use Psr\Http\Message\ServerRequestInterface;
use ValueError;
use function implode;
use function sprintf;

/**
 * SignedMessage Authenticator
 *
 * Authenticates an identity based on the POST data of the request.
 */
class SignedMessageAuthenticator extends AbstractAuthenticator
{
    use UrlCheckerTrait;

    /**
     * Default config for this object.
     * - `fields` The fields to use to identify a user by.
     * - `loginUrl` Login URL or an array of URLs.
     * - `urlChecker` Url checker config.
     * - `challenge` Server-issued challenge configuration.
     *
     * @var array<string, mixed>
     */
    protected array $_defaultConfig = [
        'loginUrl' => '/cake-tezos/signin',
        'urlChecker' => 'Authentication.Default',
        'fields' => [
            TezosBaseIdentifier::CREDENTIAL_PK => 'pk',
            TezosBaseIdentifier::CREDENTIAL_PKH => 'pkh',
            TezosBaseIdentifier::CREDENTIAL_MESSAGE => 'message',
            TezosBaseIdentifier::CREDENTIAL_SIGNATURE => 'signature',
        ],
        'challenge' => [
            'enabled' => true,
            'field' => 'nonce',
            'action' => 'login',
            'network' => null,
        ],
        'maxLength' => [
            TezosBaseIdentifier::CREDENTIAL_PK => 128,
            TezosBaseIdentifier::CREDENTIAL_PKH => 64,
            TezosBaseIdentifier::CREDENTIAL_MESSAGE => 16384,
            TezosBaseIdentifier::CREDENTIAL_SIGNATURE => 256,
        ],
    ];

    /**
     * @var \CakeTezos\Service\ChallengeService|null
     */
    protected ?ChallengeService $challengeService = null;

    /**
     * Inject a challenge service (useful for tests).
     *
     * @param \CakeTezos\Service\ChallengeService $challengeService Challenge service.
     * @return $this
     */
    public function setChallengeService(ChallengeService $challengeService)
    {
        $this->challengeService = $challengeService;

        return $this;
    }

    /**
     * Checks the fields to ensure they are supplied.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request The request that contains login information.
     * @return array<string, string>|null Username and password retrieved from a request body.
     */
    protected function _getData(ServerRequestInterface $request): ?array
    {
        $fields = $this->_config['fields'];
        /** @var array<string, string> $body */
        $body = $request->getParsedBody();

        $data = [];
        foreach ($fields as $key => $field) {
            if (!isset($body[$field])) {
                return null;
            }

            $value = $body[$field];
            if (!is_string($value) || !strlen($value)) {
                return null;
            }

            $maxLength = $this->_config['maxLength'][$key] ?? null;
            if (is_int($maxLength) && strlen($value) > $maxLength) {
                return null;
            }

            $data[$key] = $value;
        }

        return $data;
    }

    /**
     * Prepares the error object for a login URL error
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request The request that contains login information.
     * @return \Authentication\Authenticator\ResultInterface
     */
    protected function _buildLoginUrlErrorResult(ServerRequestInterface $request): ResultInterface
    {
        $uri = $request->getUri();
        $base = $request->getAttribute('base');
        if ($base !== null) {
            $uri = $uri->withPath((string)$base . $uri->getPath());
        }

        $checkFullUrl = $this->getConfig('urlChecker.checkFullUrl', false);
        if ($checkFullUrl) {
            $uri = (string)$uri;
        } else {
            $uri = $uri->getPath();
        }

        $errors = [
            sprintf(
                'Login URL `%s` did not match `%s`.',
                $uri,
                implode('` or `', (array)$this->getConfig('loginUrl')),
            ),
        ];

        return new Result(null, Result::FAILURE_OTHER, $errors);
    }

    /**
     * Authenticates the identity contained in a request. Will use the `config.userModel`, and `config.fields`
     * to find POST data that is used to find a matching record in the `config.userModel`. Will return false if
     * there is no post data, either username or password is missing, or if the scope conditions have not been met.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request The request that contains login information.
     * @return \Authentication\Authenticator\ResultInterface
     */
    public function authenticate(ServerRequestInterface $request): ResultInterface
    {
        if (!$this->_checkUrl($request)) {
            return $this->_buildLoginUrlErrorResult($request);
        }

        $data = $this->_getData($request);

        if ($data === null) {
            return new Result(
                null,
                Result::FAILURE_CREDENTIALS_MISSING,
                [
                    'Login credentials not found',
                ],
            );
        }

        $user = $this->getIdentifier()->identify($data);

        if (empty($user)) {
            return new Result(null, Result::FAILURE_IDENTITY_NOT_FOUND, $this->getIdentifier()->getErrors());
        }

        if ($this->getConfig('challenge.enabled')) {
            $error = $this->_validateChallenge($request, $data);
            if ($error !== null) {
                return new Result(null, Result::FAILURE_OTHER, [$error]);
            }
        }

        return new Result($user, Result::SUCCESS);
    }

    /**
     * Validate the server-issued challenge against the signed SIWT message.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request Request.
     * @param array<string, string> $data Extracted credentials.
     * @return string|null Error message, or null when valid.
     */
    protected function _validateChallenge(ServerRequestInterface $request, array $data): ?string
    {
        $body = $request->getParsedBody();
        $field = (string)$this->getConfig('challenge.field', 'nonce');
        $nonce = is_array($body) ? ($body[$field] ?? null) : null;
        if (!is_string($nonce) || $nonce === '' || strlen($nonce) > 128) {
            return 'Challenge nonce is missing';
        }

        $action = (string)$this->getConfig('challenge.action', 'login');
        if ($action === '') {
            $action = 'login';
        }

        $configuredNetwork = $this->getConfig('challenge.network');
        if ($configuredNetwork instanceof Network) {
            $network = $configuredNetwork->value;
        } elseif (is_string($configuredNetwork) && $configuredNetwork !== '') {
            $network = $configuredNetwork;
        } else {
            $sessionNetwork = $request instanceof ServerRequest
                ? $request->getSession()->read('CakeTezos.Network')
                : null;
            $network = $sessionNetwork
                ?? Configure::read('CakeTezos.defaultNetwork')
                ?? Network::Local->value;
            $network = (string)$network;
        }

        $domain = $request->getUri()->getHost();
        $configuredDomain = Configure::read('CakeTezos.siwt.domain');
        if (is_string($configuredDomain) && $configuredDomain !== '') {
            $domain = strtolower($configuredDomain);
        } else {
            $domain = strtolower($domain);
        }
        $statement = Configure::read('CakeTezos.siwt.statement');
        $statement = is_string($statement) ? $statement : '';
        $expectedContext = [
            'action' => $action,
            'domain' => $domain,
            'network' => $network,
            'statement' => $statement,
        ];
        if ($request instanceof ServerRequest) {
            $session = $request->getSession();
            // Ensure the session is started so both challenge steps see the same id.
            $session->read('CakeTezos.Network');
            $expectedContext['session'] = hash('sha256', (string)$session->id());
        }

        $challenge = $this->_challengeService()->consume($nonce, $expectedContext);
        if ($challenge === null) {
            return 'Challenge is invalid or expired';
        }

        $message = $data[TezosBaseIdentifier::CREDENTIAL_MESSAGE] ?? '';
        if (strlen($message) % 2 !== 0 || !ctype_xdigit($message)) {
            return 'Signed message is invalid';
        }
        try {
            $decoded = hex2bin($message);
        } catch (ValueError) {
            return 'Signed message is invalid';
        }
        if ($decoded === false) {
            return 'Signed message is invalid';
        }

        if (!$this->_messageHasExactLine($decoded, $domain . ' wants you to sign in with your Tezos account:')) {
            return 'Signed message domain mismatch';
        }

        if ($statement !== '' && !$this->_messageHasExactLine($decoded, $statement)) {
            return 'Signed message statement mismatch';
        }

        $pkh = $data[TezosBaseIdentifier::CREDENTIAL_PKH] ?? '';
        if (!$this->_messageHasExactLine($decoded, $pkh)) {
            return 'Signed message account mismatch';
        }

        $uris = $this->_messageLineValues($decoded, 'Uri');
        if (count($uris) !== 1) {
            return 'Signed message URI is invalid';
        }
        $uriHost = parse_url($uris[0], PHP_URL_HOST);
        if (!is_string($uriHost) || strcasecmp($uriHost, $domain) !== 0) {
            return 'Signed message URI is invalid';
        }

        $versions = $this->_messageLineValues($decoded, 'Version');
        if ($versions !== ['1']) {
            return 'Signed message version is invalid';
        }

        $networkEnum = Network::tryFrom($network);
        if ($networkEnum !== null && !$this->_messageHasLine($decoded, 'Chain ID', $networkEnum->networkId())) {
            return 'Signed message network mismatch';
        }

        if (
            !$this->_messageHasLine($decoded, 'Nonce', $challenge['nonce'])
            || !$this->_messageHasLine($decoded, 'Issued At', $challenge['issuedAt'])
            || !$this->_messageHasLine($decoded, 'Expiration Time', $challenge['expirationTime'])
        ) {
            return 'Signed message does not match the challenge';
        }

        return null;
    }

    /**
     * @param string $message Decoded SIWT message.
     * @param string $label Field label.
     * @param string $value Field value.
     * @return bool
     */
    protected function _messageHasLine(string $message, string $label, string $value): bool
    {
        return $this->_messageLineValues($message, $label) === [$value];
    }

    /**
     * @param string $message Decoded SIWT message.
     * @param string $label Field label.
     * @return list<string>
     */
    protected function _messageLineValues(string $message, string $label): array
    {
        $pattern = '/(?:^|\n)' . preg_quote($label, '/') . ': ([^\r\n]*)(?=\r?\n|$)/';
        if (preg_match_all($pattern, $message, $matches) === false) {
            return [];
        }

        return array_values($matches[1]);
    }

    /**
     * @param string $message Decoded SIWT message.
     * @param string $line Exact line.
     * @return bool
     */
    protected function _messageHasExactLine(string $message, string $line): bool
    {
        $pattern = '/(?:^|\n)' . preg_quote($line, '/') . '(?=\r?\n|$)/';

        return preg_match($pattern, $message) === 1;
    }

    /**
     * @return \CakeTezos\Service\ChallengeService
     */
    protected function _challengeService(): ChallengeService
    {
        return $this->challengeService ??= new ChallengeService();
    }
}
