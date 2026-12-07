<?php

declare(strict_types=1);

namespace XPayEG\Payment\Service\Connect;

use Magento\Backend\Model\UrlInterface as BackendUrlInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Message\ManagerInterface as MessageManagerInterface;
use Magento\Framework\Phrase;
use Magento\Framework\View\Page\FaviconInterface;
use Magento\Store\Model\Information;
use XPayEG\Payment\Model\Config;
use XPayEG\Payment\Model\Flags;
use XPayEG\Payment\XPay\ApiException;
use XPayEG\Payment\XPay\Connect\ConnectDecisions;
use XPayEG\Payment\XPay\EventSinkInterface;
use XPayEG\Payment\XPay\Registry\ErrorCodes;

/**
 * The OAuth handshake that signs this store into a merchant's XPay account: begin() sends the
 * browser to XPay, complete() is the callback's return leg. Provisioning the delivered keys is a
 * separate concern ({@see Provisioner}); this class owns only the handshake itself and the gates
 * that decide whether a returning callback can be trusted at all. Every refusal is one page
 * message after the redirect and nothing else: no record is kept of it.
 */
class ConnectFlow
{
    private const LOCK_NAME = 'xpayeg_connect';

    private const CLAIM_LOCK_TIMEOUT_SECONDS = 5;

    /**
     * How long a started flow stays redeemable. The authorization code itself is single-use and
     * expires far sooner; this only bounds how long a merchant may dawdle on XPay's own sign-in
     * before the flow must be started again.
     */
    private const FLOW_TTL_SECONDS = 3600;

    private BackendUrlInterface $backendUrl;

    private Flags $flags;

    private EventSinkInterface $eventSink;

    private MessageManagerInterface $messageManager;

    private LockManagerInterface $lockManager;

    private ApiClientBuilder $apiClientBuilder;

    private Provisioner $provisioner;

    private ScopeConfigInterface $scopeConfig;

    private FaviconInterface $favicon;

    public function __construct(
        BackendUrlInterface $backendUrl,
        Flags $flags,
        EventSinkInterface $eventSink,
        MessageManagerInterface $messageManager,
        LockManagerInterface $lockManager,
        ApiClientBuilder $apiClientBuilder,
        Provisioner $provisioner,
        ScopeConfigInterface $scopeConfig,
        FaviconInterface $favicon
    ) {
        $this->backendUrl = $backendUrl;
        $this->flags = $flags;
        $this->eventSink = $eventSink;
        $this->messageManager = $messageManager;
        $this->lockManager = $lockManager;
        $this->apiClientBuilder = $apiClientBuilder;
        $this->provisioner = $provisioner;
        $this->scopeConfig = $scopeConfig;
        $this->favicon = $favicon;
    }

    /**
     * Start one connect: ensure the OAuth client is registered, mint state and a PKCE verifier,
     * store the flow, and answer the authorize URL for the browser to visit. Null means the click
     * was refused; the reason is already on the messenger.
     *
     * @param string $mode          One of {@see Config::PLANE_TEST} or {@see Config::PLANE_LIVE}.
     * @param int    $adminUserId   The admin user starting the flow.
     */
    public function begin(string $mode, int $adminUserId): ?string
    {
        $callbackUrl = $this->callbackUrl();
        if (!ConnectDecisions::isHttpsReady($callbackUrl)) {
            $this->messageManager->addErrorMessage(__('Connecting needs your site served over HTTPS.'));
            return null;
        }

        $clientId = $this->ensureClient($callbackUrl);
        if (null === $clientId) {
            return null;
        }

        try {
            $state = self::base64Url(random_bytes(32));
            $verifier = self::base64Url(random_bytes(48));
        } catch (\Throwable $exception) {
            $this->messageManager->addErrorMessage($this->couldNotStartMessage());
            return null;
        }

        $this->flags->set(Flags::CONNECT_FLOW, [
            'state' => $state,
            'verifier' => $verifier,
            'mode' => $mode,
            'admin_user_id' => $adminUserId,
            'created_at' => time(),
        ]);

        $this->eventSink->event('connect.begin', ['mode' => $mode]);

        $url = $this->apiClientBuilder->oauthBase() . '/oauth2/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $callbackUrl,
            'scope' => 'merchant.connect.' . $mode,
            'state' => $state,
            'code_challenge' => ConnectDecisions::challenge($verifier),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);

        return $url;
    }

    /**
     * Process the callback's return leg: every gate in a fixed order, changing nothing on any
     * refusal beyond showing it once. A duplicate delivery -- a request that finds no flow left
     * to claim -- is not a refusal at all; it is logged and left silently. An error return is
     * acted on only after the flow's state is proved, so a forged one shows nothing the platform
     * did not send.
     *
     * @param array<string,mixed> $query       The callback's own GET parameters.
     * @param int                 $adminUserId The admin user at the callback.
     */
    public function complete(array $query, int $adminUserId): void
    {
        $flow = $this->claimFlow();
        if (null === $flow) {
            $this->eventSink->event('connect.duplicate_callback', []);
            return;
        }

        $flowError = $this->flowError($flow, $this->stringParam($query, 'state'), $adminUserId, time());
        if (null !== $flowError) {
            $this->eventSink->error('connect.flow_rejected', ['reason' => $flowError]);
            $this->messageManager->addErrorMessage(__(
                'XPay: this connection link is stale or was already used. Nothing changed. '
                . 'Start again from the Connect button.'
            ));
            return;
        }

        $error = $this->stringParam($query, 'error');
        if ('' !== $error) {
            $description = $this->stringParam($query, 'error_description');
            $this->eventSink->event('connect.refused', ['code' => $error, 'description' => $description]);
            $this->messageManager->addErrorMessage($this->refusalMessage($error, $description));
            return;
        }

        $iss = $this->stringParam($query, 'iss');
        if ('' !== $iss && !hash_equals($this->apiClientBuilder->oauthBase(), $iss)) {
            $this->eventSink->error('connect.issuer_mismatch', []);
            $this->messageManager->addErrorMessage($this->genericFailureMessage());
            return;
        }

        $client = $this->flags->get(Flags::OAUTH_CLIENT_ID);
        $clientId = is_array($client) ? ($client['client_id'] ?? null) : null;
        $redirectUri = is_array($client) ? ($client['redirect_uri'] ?? null) : null;
        if (!is_string($clientId) || '' === $clientId || !is_string($redirectUri) || '' === $redirectUri) {
            $this->eventSink->error('connect.client_missing', []);
            $this->messageManager->addErrorMessage($this->genericFailureMessage());
            return;
        }

        try {
            $tokens = $this->apiClientBuilder->connectClient()->exchange(
                $clientId,
                $redirectUri,
                $this->stringParam($query, 'code'),
                (string) $flow['verifier']
            );
        } catch (ApiException $exception) {
            $this->eventSink->error('connect.exchange_failed', ['code' => $exception->getErrorCode()]);
            $this->messageManager->addErrorMessage($this->genericFailureMessage());
            return;
        }

        $live = Config::PLANE_LIVE === $flow['mode'];
        $keys = ConnectDecisions::keysFromTokenResponse($tokens, $live);
        if (null === $keys) {
            $this->eventSink->error('connect.response_invalid', []);
            $this->messageManager->addErrorMessage($this->genericFailureMessage());
            return;
        }

        $this->flags->set(Flags::OAUTH_CLIENT_CONSENTED, time());
        $this->provisioner->provision($keys, $live);
    }

    private function callbackUrl(): string
    {
        return $this->backendUrl->getUrl('xpayeg/connect/callback', ['_nosecret' => true]);
    }

    /**
     * The stored OAuth client registration, registering first when it is missing, stale, or
     * points at a redirect URI that no longer matches. Null means registration was refused; the
     * reason is already on the messenger.
     */
    private function ensureClient(string $callbackUrl): ?string
    {
        $stored = $this->flags->get(Flags::OAUTH_CLIENT_ID);
        $stored = is_array($stored) ? $stored : null;
        $registeredAt = $this->flags->get(Flags::OAUTH_CLIENT_REGISTERED_AT);
        $consentedAt = $this->flags->get(Flags::OAUTH_CLIENT_CONSENTED);

        $record = null !== $stored ? [
            'client_id' => $stored['client_id'] ?? null,
            'redirect_uri' => $stored['redirect_uri'] ?? null,
            'created_at' => is_numeric($registeredAt) ? (int) $registeredAt : 0,
            'completed_at' => is_numeric($consentedAt) ? (int) $consentedAt : 0,
        ] : null;

        if (!ConnectDecisions::clientNeedsRegistration($record, $callbackUrl, time())) {
            return (string) $record['client_id'];
        }

        $storeBaseUrl = $this->apiClientBuilder->defaultStoreSecureBaseUrl();
        $body = [
            'client_name' => ConnectDecisions::registrationName(
                (string) $this->scopeConfig->getValue(Information::XML_PATH_STORE_INFO_NAME),
                (string) parse_url($storeBaseUrl, PHP_URL_HOST)
            ),
            'client_uri' => $storeBaseUrl . '/',
            'redirect_uris' => [$callbackUrl],
            'token_endpoint_auth_method' => 'none',
        ];
        $logo = $this->favicon->getFaviconFile();
        if (is_string($logo) && '' !== $logo) {
            $body['logo_uri'] = $logo;
        }

        try {
            $registered = $this->apiClientBuilder->connectClient()->registerClient($body);
        } catch (ApiException $exception) {
            $this->eventSink->error('connect.registration_failed', ['code' => $exception->getErrorCode()]);
            $this->messageManager->addErrorMessage($this->couldNotStartMessage());
            return null;
        }

        $clientId = (string) $registered['client_id'];
        $this->flags->set(Flags::OAUTH_CLIENT_ID, ['client_id' => $clientId, 'redirect_uri' => $callbackUrl]);
        $this->flags->set(Flags::OAUTH_CLIENT_REGISTERED_AT, time());
        $this->flags->clear(Flags::OAUTH_CLIENT_CONSENTED);

        $this->eventSink->event('connect.client_registered', ['client_id' => $clientId]);

        return $clientId;
    }

    /**
     * Claim the flow under this installation's one Connect lock: reading and deleting it must be
     * one uninterruptible step, or two deliveries of the same redirect could both see it still
     * there. Null means either lock contention or nothing left to claim -- both are treated as a
     * duplicate delivery.
     *
     * @return array<string,mixed>|null
     */
    private function claimFlow(): ?array
    {
        if (!$this->lockManager->lock(self::LOCK_NAME, self::CLAIM_LOCK_TIMEOUT_SECONDS)) {
            return null;
        }
        try {
            $flow = $this->flags->get(Flags::CONNECT_FLOW);
            if (!is_array($flow)) {
                return null;
            }
            $this->flags->clear(Flags::CONNECT_FLOW);
            return $flow;
        } finally {
            $this->lockManager->unlock(self::LOCK_NAME);
        }
    }

    /**
     * @param array<string,mixed> $flow
     */
    private function flowError(array $flow, string $state, int $adminUserId, int $now): ?string
    {
        if (
            !isset($flow['state'], $flow['verifier'], $flow['admin_user_id'], $flow['created_at'])
            || !is_string($flow['state'])
            || !is_string($flow['verifier'])
        ) {
            return 'missing';
        }
        if ('' === $state || !hash_equals($flow['state'], $state)) {
            return 'state_mismatch';
        }
        if ((int) $flow['admin_user_id'] !== $adminUserId) {
            return 'user_mismatch';
        }
        if (($now - (int) $flow['created_at']) > self::FLOW_TTL_SECONDS) {
            return 'expired';
        }
        return null;
    }

    private function refusalMessage(string $error, string $description): Phrase
    {
        if (ErrorCodes::OAUTH_ACCESS_DENIED === $error) {
            return '' !== $description
                ? __('XPay: the connection was not completed. %1', $description)
                : __(
                    'XPay: the connection was canceled before it finished. Nothing changed. '
                    . 'To try again, click Connect.'
                );
        }
        return $this->genericFailureMessage();
    }

    private function genericFailureMessage(): Phrase
    {
        return __(
            'XPay: the connection could not be completed. Nothing changed. Try again in a moment. '
            . 'If it keeps failing, the XPay log files in var/log carry the details.'
        );
    }

    private function couldNotStartMessage(): Phrase
    {
        return __(
            'The connection could not be started. Check that your store can reach XPay and try again.'
        );
    }

    /**
     * @param array<string,mixed> $query
     */
    private function stringParam(array $query, string $key): string
    {
        $value = $query[$key] ?? null;
        return is_string($value) ? trim($value) : '';
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
