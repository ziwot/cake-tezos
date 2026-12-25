<?php
/**
 * @var \App\View\AppView $this
 * @var string $address
 * @var string $callBackUrl
 * @var string $csrfToken
 * @var string $successHandler
 * @var string $errorHandler
 */

use Cake\Core\Configure;
use CakeTezos\Domain\Network;

$selectedNetwork = $this->request->getSession()->read('CakeTezos.Network');
$networkName = is_string($selectedNetwork) && $selectedNetwork !== ''
    ? $selectedNetwork
    : (Configure::read('CakeTezos.defaultNetwork') ?? Network::Local->value);
$network = (is_string($networkName) ? Network::tryFrom($networkName) : null) ?? Network::Local;

$jsFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
$isHandler = static fn(mixed $handler): bool => is_string($handler)
    && preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*(\.[A-Za-z_$][A-Za-z0-9_$]*)*$/', $handler) === 1;
$successHandler = $isHandler($successHandler ?? null) ? $successHandler : 'console.log';
$errorHandler = $isHandler($errorHandler ?? null) ? $errorHandler : 'console.error';
?>

<?= $this->Form->button('Fetch metadata', [
    'id' => 'get_metadata',
    'class' => 'btn btn-primary',
]) ?>

<script type="module">
    import {
        getMetadata
    } from "CakeTezos";

    const fetchMetadataBtn = document.getElementById('get_metadata');
    fetchMetadataBtn?.addEventListener(
        "click",
        async () => {
            try {
                const response = await getMetadata(
                    <?= json_encode($network->rpcUrl(), $jsFlags) ?>,
                    <?= json_encode((string)($address ?? ''), $jsFlags) ?>,
                    <?= json_encode((string)($callBackUrl ?? ''), $jsFlags) ?>,
                    <?= json_encode((string)($csrfToken ?? ''), $jsFlags) ?>,
            )
                <?= $successHandler ?>(response);
            } catch (error) {
                <?= $errorHandler ?>(error);
            }
        }
    );
</script>
