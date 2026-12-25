<?php
/**
 * @var \App\View\AppView $this
 * @var mixed $statement
 * @var mixed $redirectUrl
 */

use Cake\Core\Configure;
use Cake\Routing\Router;
use CakeTezos\Domain\Network;

$selectedNetwork = $this->request->getSession()->read('CakeTezos.Network');
$networkName = is_string($selectedNetwork) && $selectedNetwork !== ''
    ? $selectedNetwork
    : (Configure::read('CakeTezos.defaultNetwork') ?? Network::Local->value);
$network = (is_string($networkName) ? Network::tryFrom($networkName) : null) ?? Network::Local;
$statement = (string)($statement ?? Configure::read('CakeTezos.siwt.statement') ?? '');
$redirectUrl = $redirectUrl ?? Configure::read('CakeTezos.redirect.afterLogin');
if (is_array($redirectUrl)) {
    $redirectUrl = Router::url($redirectUrl);
}
$redirectUrl = (string)($redirectUrl ?? '/');
$host = $this->request->getUri()->getHost();
$redirectParts = parse_url($redirectUrl);
$redirectScheme = strtolower((string)($redirectParts['scheme'] ?? ''));
$redirectHost = $redirectParts['host'] ?? null;
$isLocalRedirect = $redirectUrl !== ''
    && !str_starts_with($redirectUrl, '//')
    && !str_starts_with($redirectUrl, '\\')
    && (
        str_starts_with($redirectUrl, '/')
        || (
            in_array($redirectScheme, ['http', 'https'], true)
            && is_string($redirectHost)
            && strcasecmp($redirectHost, $host) === 0
        )
    );
if (!$isLocalRedirect) {
    $redirectUrl = '/';
}
$jsFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?>

<?php if ($this->Identity->isLoggedIn()) : ?>
    <div>
        Welcome, <span id="address-display">
            <?= h($this->Tz->shortenAddress((string)$this->Identity->get('address'))) ?>
        </span>
        <button id="copy-address" class="btn p-0" title="Copy address"
            data-address="<?= h($this->Identity->get('address')) ?>">
            <?= $this->Html->icon('files') ?>
        </button>
        (bal.
        <?= $this->cell('CakeTezos.Balance') ?>)
        <?= $this->Form->postLink(
            $this->Html->icon('arrow-repeat'),
            [
                'prefix' => false,
                'plugin' => 'CakeTezos',
                'controller' => 'Wallet',
                'action' => 'refreshBalance',
                '_method' => 'post',
            ],
            [
                'class' => 'btn',
                'escape' => false,
                'title' => 'Refresh balance',
            ],
        ) ?>
        <?= $this->Form->postLink(
            $this->Html->icon('power'),
            [
                'prefix' => false,
                'plugin' => 'CakeTezos',
                'controller' => 'Wallet',
                'action' => 'logout',
                '_method' => 'post',
            ],
            [
                'class' => 'btn',
                'escape' => false,
                'title' => 'Logout',
            ],
        ) ?>
    </div>
<?php else : ?>
    <div>
        <button id="connect" class="btn">
            <?= $this->Html->icon('key-fill') ?>
        </button>
    </div>
<?php endif; ?>

<script type="module">
    import {
        connect
    } from "CakeTezos";

    const copyBtn = document.getElementById("copy-address");
    copyBtn?.addEventListener("click", () => {
        navigator.clipboard.writeText(copyBtn.dataset.address).catch(() => {});
    });

    const connectBtn = document.getElementById("connect");
    connectBtn?.addEventListener(
        "click",
        () => connect(
            <?= json_encode($network->network(), $jsFlags) ?>,
            <?= json_encode(Router::fullBaseUrl() . '/cake-tezos', $jsFlags) ?>,
            <?= json_encode((string)($this->request->getAttribute('csrfToken') ?? ''), $jsFlags) ?>,
            <?= json_encode($network->networkId(), $jsFlags) ?>,
            <?= json_encode($statement, $jsFlags) ?>,
            <?= json_encode($redirectUrl, $jsFlags) ?>,
        )
    );
</script>
