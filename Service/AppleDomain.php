<?php

declare(strict_types=1);

namespace XPayEG\Payment\Service;

use Magento\Framework\Phrase;
use XPayEG\Payment\Model\Flags;
use XPayEG\Payment\Service\Connect\ApiClientBuilder;
use XPayEG\Payment\XPay\AccountCurrencies;
use XPayEG\Payment\XPay\AppleDomainFile;
use XPayEG\Payment\XPay\Http\HttpTransportInterface;
use XPayEG\Payment\XPay\Registry\PaymentMethods;
use XPayEG\Payment\XPay\WalletFacts;

/**
 * The Apple Pay domain verification file the merchant uploaded, and the check that this store
 * serves it at the address Apple verifies. Both are kept in flag storage, never in configuration.
 */
class AppleDomain
{
    private Flags $flags;

    private ApiClientBuilder $apiClientBuilder;

    private HttpTransportInterface $transport;

    public function __construct(
        Flags $flags,
        ApiClientBuilder $apiClientBuilder,
        HttpTransportInterface $transport
    ) {
        $this->flags = $flags;
        $this->apiClientBuilder = $apiClientBuilder;
        $this->transport = $transport;
    }

    /**
     * The uploaded file, byte for byte, or an empty string when none was uploaded.
     */
    public function file(): string
    {
        $file = $this->flags->get(Flags::APPLE_PAY_DOMAIN_FILE);
        return is_string($file) ? $file : '';
    }

    /**
     * The store's host, the domain Apple verifies: the host name of the default store view's
     * secure base URL. The stored check is read against the same function.
     */
    public function host(): string
    {
        return WalletFacts::hostOf($this->apiClientBuilder->defaultStoreSecureBaseUrl());
    }

    /**
     * The address Apple verifies: shown to the merchant and checked.
     */
    public function url(): string
    {
        return AppleDomainFile::url($this->host());
    }

    /**
     * Keep an uploaded file from the settings form, if one was posted, byte for byte: Apple
     * compares the served file with its own copy.
     *
     * @param array<string,mixed> $upload One entry of the posted files: error, size, tmp_name.
     *
     * @return Phrase|null An error for the merchant, or null when nothing was posted or the file
     *                     was kept. A refused file leaves the previous one in place.
     */
    public function saveUpload(array $upload): ?Phrase
    {
        if (!isset($upload['error']) || UPLOAD_ERR_NO_FILE === (int) $upload['error']) {
            return null;
        }

        $invalid = __(
            'XPay: that file is not an Apple Pay domain verification file. '
            . 'Download it again from your Apple Developer account and upload it unchanged.'
        );
        $tmpName = (string) ($upload['tmp_name'] ?? '');
        if (UPLOAD_ERR_OK !== (int) $upload['error']
            || '' === $tmpName
            || !$this->isUploadedFile($tmpName)
            || (int) ($upload['size'] ?? 0) > AppleDomainFile::MAX_BYTES
        ) {
            return $invalid;
        }

        $contents = file_get_contents($tmpName);
        if (!is_string($contents) || !AppleDomainFile::isAssociationText($contents)) {
            return $invalid;
        }

        $this->flags->set(Flags::APPLE_PAY_DOMAIN_FILE, $contents);
        return null;
    }

    /**
     * Fetch the file from the address Apple verifies and record the result with the host it was
     * fetched from.
     */
    public function check(): bool
    {
        $host = $this->host();
        $found = AppleDomainFile::isServedAt($this->transport, $host, $this->file());

        $this->flags->set(Flags::APPLE_PAY_DOMAIN_CHECK, [
            'host' => $host,
            'found' => $found,
            'at' => time(),
        ]);
        return $found;
    }

    /**
     * Check, but only while the account lists Apple Pay for some currency: the check requests
     * this store's own address, so it is an administrator's action and never a shopper's.
     *
     * @param array<string,mixed>|null $account The stored account snapshot, or null when none.
     */
    public function checkWhenOffered(?array $account): void
    {
        if (null !== $account && $this->offersApplePay($account)) {
            $this->check();
        }
    }

    /**
     * Whether a path is a file the web server received in this request. Kept apart so a test can
     * stand in for a real upload, which a command-line process cannot make.
     */
    protected function isUploadedFile(string $path): bool
    {
        return is_uploaded_file($path);
    }

    /**
     * @param array<string,mixed> $account
     */
    private function offersApplePay(array $account): bool
    {
        foreach (AccountCurrencies::mapFromAccount($account) as $types) {
            if (in_array(PaymentMethods::APPLE_PAY, $types, true)) {
                return true;
            }
        }
        return false;
    }
}
