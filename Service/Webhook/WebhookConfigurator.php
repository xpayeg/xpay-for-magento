<?php

declare(strict_types=1);

namespace XPayEG\Payment\Service\Webhook;

use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Phrase;
use XPayEG\Payment\Model\Config;
use XPayEG\Payment\Model\CredentialWriter;
use XPayEG\Payment\Model\Flags;
use XPayEG\Payment\Model\WebhookState;
use XPayEG\Payment\Service\Connect\ApiClientBuilder;
use XPayEG\Payment\XPay\ApiClient;
use XPayEG\Payment\XPay\ApiException;
use XPayEG\Payment\XPay\EventSinkInterface;
use XPayEG\Payment\XPay\IdempotencyKey;
use XPayEG\Payment\XPay\Registry\EventNames;
use XPayEG\Payment\XPay\Registry\ErrorCodes;

/**
 * Creates and retires this installation's one webhook endpoint. This module keeps exactly one
 * credential set connected at a time, so there is exactly one endpoint's bookkeeping to keep: its
 * id, its URL and the key that created it live together in one flag, the secret through the
 * credential writer.
 *
 * The sequence a create runs is fixed: create at XPay first, delete every other endpoint aimed
 * at this same URL, only then store the new endpoint's secret and record. A cleanup that fails
 * leaves a harmless duplicate rather than a broken installation, and a create that fails leaves
 * whatever was stored untouched. Retiring the endpoint a replaced key created never throws -- an
 * endpoint left behind at XPay is recoverable from the dashboard, a Connect that cannot finish is
 * not.
 */
class WebhookConfigurator
{
    /**
     * The permission a key needs to create and delete this installation's endpoint.
     */
    public const REQUIRED_PERMISSION = 'WEBHOOK_ENDPOINTS_WRITE';

    private const ENDPOINT_PATH = 'xpayeg/webhook/index';

    private Flags $flags;

    private EncryptorInterface $encryptor;

    private CredentialWriter $credentialWriter;

    private WebhookState $webhookState;

    private EventSinkInterface $eventSink;

    private ApiClientBuilder $apiClientBuilder;

    public function __construct(
        Flags $flags,
        EncryptorInterface $encryptor,
        CredentialWriter $credentialWriter,
        WebhookState $webhookState,
        EventSinkInterface $eventSink,
        ApiClientBuilder $apiClientBuilder
    ) {
        $this->flags = $flags;
        $this->encryptor = $encryptor;
        $this->credentialWriter = $credentialWriter;
        $this->webhookState = $webhookState;
        $this->eventSink = $eventSink;
        $this->apiClientBuilder = $apiClientBuilder;
    }

    /**
     * Create this store's endpoint with the given key and store its secret. Replaces whatever
     * endpoint record was stored before, whether or not that endpoint has been retired yet -- the
     * caller decides when the old one is safe to delete.
     *
     * @param string $apiKey The key to create and own the new endpoint.
     *
     * @return array<string,mixed> The endpoint object the API returned.
     *
     * @throws ApiException When the endpoint cannot be created at all.
     */
    public function configure(string $apiKey): array
    {
        $client = $this->apiClientBuilder->forKey($apiKey);
        $url = $this->endpointUrl();

        // Keyed on the second the call is made: every configure means a fresh endpoint, while a
        // transport retry of this same call replays the same key and body.
        $endpoint = $client->createWebhookEndpoint(
            [
                'url' => $url,
                'enabledEvents' => EventNames::SUBSCRIBED,
                'description' => 'Magento (' . $this->apiClientBuilder->defaultStoreSecureBaseUrl() . ')',
                'apiVersion' => ApiClient::API_VERSION,
            ],
            IdempotencyKey::webhook((string) time())
        );

        $id = $endpoint['id'] ?? null;
        $secret = $endpoint['secret'] ?? null;
        if (!is_string($id) || '' === $id || !is_string($secret) || '' === $secret) {
            throw ApiException::fromApiResponse(
                [
                    'code' => ErrorCodes::API_ERROR,
                    'message' => 'Webhook endpoint response missing id or secret',
                ],
                502
            );
        }
        $endpointUrl = is_string($endpoint['url'] ?? null) ? $endpoint['url'] : $url;

        $this->deleteOtherEndpointsForThisStore($client, $id, $url);

        $this->credentialWriter->save([Config::XML_PATH_WEBHOOK_SECRET => $secret]);
        $this->flags->set(Flags::WEBHOOK_ENDPOINT, [
            'id' => $id,
            'url' => $endpointUrl,
            'creating_key' => $this->encryptor->encrypt($apiKey),
        ]);
        $this->webhookState->clearState();

        $this->eventSink->event('webhook.configured', ['endpoint_id' => $id]);

        return $endpoint;
    }

    /**
     * Create this connection's endpoint when the key can, and say exactly where things stand when
     * it cannot. Creates only when something needs creating: no endpoint is recorded, or the
     * recorded one was created by a different key. Never fails the connect.
     *
     * @param string              $apiKey  The key that was just validated.
     * @param array<string,mixed> $account The account read made with that key.
     *
     * @return Phrase|null The notice to show the merchant, or null when nothing needed doing.
     */
    public function maybeConfigure(string $apiKey, array $account): ?Phrase
    {
        $recorded = $this->previousEndpointRecord();
        if (null !== $recorded && hash_equals($recorded['creatingKey'], $apiKey)) {
            return null;
        }

        $permissions = $account['apiKey']['permissions'] ?? [];
        $permissions = is_array($permissions) ? $permissions : [];
        if (!in_array(self::REQUIRED_PERMISSION, $permissions, true)) {
            return __(
                'XPay: this key cannot manage webhooks, so order confirmations are not connected. '
                . 'Use Connect with XPay on the settings screen to get a key that can, or allow '
                . 'Webhook Endpoints (write) on this key in your XPay dashboard and connect again.'
            );
        }

        try {
            $this->configure($apiKey);
        } catch (ApiException $exception) {
            $this->eventSink->error('webhook.configure_failed', ['code' => $exception->getErrorCode()]);
            return __(
                'XPay: the webhook could not be set up automatically just now. '
                . 'Use Reconfigure webhook under Connection to retry.'
            );
        }

        return __(
            'XPay: webhook set up automatically. Order confirmations are connected, with nothing to paste.'
        );
    }

    /**
     * Best-effort: retire an endpoint with the key that created it. Never throws -- an endpoint
     * left behind at XPay is recoverable from the dashboard, a Connect or Disconnect that cannot
     * complete is not.
     *
     * @param string $apiKey     The key that created the endpoint being retired.
     * @param string $endpointId The endpoint to delete.
     *
     * @return bool Whether the endpoint was deleted at XPay.
     */
    public function decommission(string $apiKey, string $endpointId): bool
    {
        if ('' === $endpointId) {
            return false;
        }
        try {
            $this->apiClientBuilder->forKey($apiKey)->deleteWebhookEndpoint($endpointId);
            $this->eventSink->event('webhook.decommissioned', ['endpoint_id' => $endpointId]);

            return true;
        } catch (ApiException $exception) {
            $this->eventSink->event('webhook.decommission_failed', [
                'endpoint_id' => $endpointId,
                'code' => $exception->getErrorCode(),
            ]);

            return false;
        }
    }

    /**
     * Forget the endpoint this installation has recorded: delete it at XPay with the key that
     * created it, then clear its record, its signing secret and its health. Used when a key of
     * the other plane replaces this one, whose endpoint the new key's listing would never show,
     * and by Disconnect.
     */
    public function retire(): void
    {
        $endpoint = $this->previousEndpointRecord();
        if (null !== $endpoint) {
            $this->decommission($endpoint['creatingKey'], $endpoint['id']);
        }

        $this->forgetEndpoint();
    }

    /**
     * Before a reconnect on the same plane goes on: when the recorded endpoint was created by a
     * different key than the one just delivered, delete it with that key. Its record, signing
     * secret and health are forgotten only when the delete went through; a refused
     * delete (the platform has usually revoked the old key by now) is only logged and leaves them
     * until the new key's endpoint replaces them. Nothing happens when no endpoint is recorded or
     * the same key created it.
     *
     * @param string $newKey The key just delivered.
     */
    public function retireWhenKeyChanged(string $newKey): void
    {
        $endpoint = $this->previousEndpointRecord();
        if (null === $endpoint || hash_equals($endpoint['creatingKey'], $newKey)) {
            return;
        }

        if ($this->decommission($endpoint['creatingKey'], $endpoint['id'])) {
            $this->forgetEndpoint();
        }
    }

    /**
     * Best-effort: bring the stored endpoint's subscribed events and API version back in step
     * with this version's, recreating the endpoint only when the platform's own copy actually
     * differs. Runs once per module version, after an administrator signs in.
     *
     * @param string $apiKey The currently configured key.
     */
    public function reconcile(string $apiKey): void
    {
        $stored = $this->flags->get(Flags::WEBHOOK_ENDPOINT);
        $endpointId = is_array($stored) && isset($stored['id']) ? (string) $stored['id'] : '';
        if ('' === $endpointId) {
            return;
        }

        $client = $this->apiClientBuilder->forKey($apiKey);
        try {
            $listing = $client->listWebhookEndpoints();
        } catch (ApiException $exception) {
            $this->eventSink->event('webhook.list_failed', ['code' => $exception->getErrorCode()]);
            return;
        }

        $existing = null;
        foreach ($this->listData($listing) as $endpoint) {
            if (is_array($endpoint) && ($endpoint['id'] ?? null) === $endpointId) {
                $existing = $endpoint;
                break;
            }
        }
        if (null === $existing) {
            return;
        }

        $current = $this->sortedStrings(is_array($existing['enabledEvents'] ?? null) ? $existing['enabledEvents'] : []);
        $desired = $this->sortedStrings(EventNames::SUBSCRIBED);
        // An endpoint without this version (null: it follows the account's) would change shape
        // when the merchant upgrades.
        $version = $existing['apiVersion'] ?? null;
        if ($current === $desired && ApiClient::API_VERSION === $version) {
            return;
        }

        $this->configure($apiKey);
        $this->eventSink->event('webhook.reconciled', ['endpoint_id' => $endpointId]);
    }

    /**
     * The endpoint this installation currently has recorded, with its creating key decrypted --
     * or null when nothing is recorded.
     *
     * @return array{id:string,url:string,creatingKey:string}|null
     */
    public function previousEndpointRecord(): ?array
    {
        $stored = $this->flags->get(Flags::WEBHOOK_ENDPOINT);
        if (!is_array($stored) || empty($stored['id']) || empty($stored['creating_key'])) {
            return null;
        }
        $decrypted = $this->encryptor->decrypt((string) $stored['creating_key']);
        if ('' === $decrypted) {
            return null;
        }
        return [
            'id' => (string) $stored['id'],
            'url' => isset($stored['url']) ? (string) $stored['url'] : '',
            'creatingKey' => $decrypted,
        ];
    }

    /**
     * This store's one webhook receiver URL, the one every endpoint this module registers points
     * at.
     */
    public function endpointUrl(): string
    {
        return $this->apiClientBuilder->defaultStoreSecureBaseUrl() . '/' . self::ENDPOINT_PATH;
    }

    private function forgetEndpoint(): void
    {
        $this->flags->clear(Flags::WEBHOOK_ENDPOINT);
        $this->credentialWriter->clearWebhookSecret();
        $this->webhookState->clearState();
    }

    /**
     * Deletes every other endpoint aimed at this store's URL. Best-effort: a reinstall must not
     * leave the platform delivering to one store twice, but a failed cleanup must never block a
     * connect.
     */
    private function deleteOtherEndpointsForThisStore(ApiClient $client, string $keepId, string $url): void
    {
        foreach ($this->listOwnEndpoints($client, $url) as $endpoint) {
            $endpointId = $endpoint['id'] ?? null;
            if (!is_string($endpointId) || '' === $endpointId || $endpointId === $keepId) {
                continue;
            }
            try {
                $client->deleteWebhookEndpoint($endpointId);
                $this->eventSink->event('webhook.duplicate_deleted', ['endpoint_id' => $endpointId]);
            } catch (ApiException $exception) {
                $this->eventSink->event('webhook.duplicate_delete_failed', ['code' => $exception->getErrorCode()]);
            }
        }
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function listOwnEndpoints(ApiClient $client, string $url): array
    {
        try {
            $listing = $client->listWebhookEndpoints();
        } catch (ApiException $exception) {
            $this->eventSink->event('webhook.list_failed', ['code' => $exception->getErrorCode()]);
            return [];
        }
        $own = [];
        foreach ($this->listData($listing) as $endpoint) {
            if (is_array($endpoint) && isset($endpoint['url']) && $this->urlsMatch((string) $endpoint['url'], $url)) {
                $own[] = $endpoint;
            }
        }
        return $own;
    }

    /**
     * @param array<string,mixed> $listing
     *
     * @return array<int,mixed>
     */
    private function listData(array $listing): array
    {
        return isset($listing['data']) && is_array($listing['data']) ? $listing['data'] : [];
    }

    /**
     * Endpoint URLs match scheme-blind and trailing-slash-blind: this module always registers its
     * own URL over HTTPS, but a store that moved from HTTP must still recognise the endpoint it
     * registered before the move.
     */
    private function urlsMatch(string $a, string $b): bool
    {
        return $this->strippedUrl($a) === $this->strippedUrl($b);
    }

    private function strippedUrl(string $value): string
    {
        $stripped = (string) preg_replace('#^https?://#i', '', trim($value));
        return strtolower(rtrim($stripped, '/'));
    }

    /**
     * @param mixed $values
     *
     * @return string[]
     */
    private function sortedStrings($values): array
    {
        $strings = array_values(array_filter(is_array($values) ? $values : [], 'is_string'));
        sort($strings);
        return $strings;
    }
}
