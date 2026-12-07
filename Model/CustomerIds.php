<?php

declare(strict_types=1);

namespace XPayEG\Payment\Model;

use Magento\Customer\Model\CustomerFactory;
use Magento\Customer\Model\ResourceModel\Customer as CustomerResource;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * The XPay customer id this module stored for one Magento customer, one id per plane, held as a
 * JSON object in a single hidden customer attribute (this module has no table of its own).
 *
 * A read loads the customer normally; a write goes through the customer entity's own
 * attribute-level save, so linking an id never touches, and never re-saves, anything else on the
 * account.
 */
class CustomerIds
{
    public const ATTRIBUTE_CODE = 'xpayeg_customer_ids';

    private CustomerFactory $customerFactory;

    private CustomerResource $customerResource;

    private Json $json;

    public function __construct(
        CustomerFactory $customerFactory,
        CustomerResource $customerResource,
        Json $json
    ) {
        $this->customerFactory = $customerFactory;
        $this->customerResource = $customerResource;
        $this->json = $json;
    }

    /**
     * The stored XPay customer id for one Magento customer and one plane, or null when this
     * customer has none stored for that plane.
     */
    public function get(int $customerId, string $plane): ?string
    {
        $value = $this->readAll($customerId)[$plane] ?? null;
        return is_string($value) && '' !== $value ? $value : null;
    }

    /**
     * Remembers an XPay customer id for one Magento customer and one plane, leaving every other
     * plane's id untouched.
     */
    public function remember(int $customerId, string $plane, string $xpayCustomerId): void
    {
        $ids = $this->readAll($customerId);
        $ids[$plane] = $xpayCustomerId;
        $this->writeAll($customerId, $ids);
    }

    /**
     * Forgets one plane's id for one Magento customer, leaving every other plane's id untouched.
     */
    public function forget(int $customerId, string $plane): void
    {
        $ids = $this->readAll($customerId);
        if (!array_key_exists($plane, $ids)) {
            return;
        }
        unset($ids[$plane]);
        $this->writeAll($customerId, $ids);
    }

    /**
     * @return array<string,string>
     */
    private function readAll(int $customerId): array
    {
        $customer = $this->customerFactory->create();
        $this->customerResource->load($customer, $customerId);

        $raw = $customer->getData(self::ATTRIBUTE_CODE);
        if (!is_string($raw) || '' === $raw) {
            return [];
        }

        $decoded = $this->json->unserialize($raw);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string,string> $ids
     */
    private function writeAll(int $customerId, array $ids): void
    {
        $customer = $this->customerFactory->create();
        $customer->setId($customerId);
        $customer->setData(self::ATTRIBUTE_CODE, [] === $ids ? null : $this->json->serialize($ids));

        $this->customerResource->saveAttribute($customer, self::ATTRIBUTE_CODE);
    }
}
