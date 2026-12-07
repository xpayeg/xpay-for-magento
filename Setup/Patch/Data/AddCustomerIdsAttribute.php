<?php

declare(strict_types=1);

namespace XPayEG\Payment\Setup\Patch\Data;

use Magento\Customer\Model\Customer;
use Magento\Customer\Setup\CustomerSetupFactory;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Magento\Framework\Setup\Patch\PatchRevertableInterface;
use XPayEG\Payment\Model\CustomerIds;

/**
 * Creates the hidden customer attribute {@see CustomerIds} reads and writes: a plain EAV text
 * attribute on the customer entity, not a new column and not a new table, so no schema of this
 * module's own is ever declared. It is never added to a form, so it never appears on the
 * storefront account pages or in the admin customer grid. It is a system attribute, which keeps
 * it out of the customer API's custom attributes: a signed-in customer cannot write it, and the
 * ids it holds decide which XPay customer a checkout charges.
 */
class AddCustomerIdsAttribute implements DataPatchInterface, PatchRevertableInterface
{
    private ModuleDataSetupInterface $moduleDataSetup;

    private CustomerSetupFactory $customerSetupFactory;

    public function __construct(
        ModuleDataSetupInterface $moduleDataSetup,
        CustomerSetupFactory $customerSetupFactory
    ) {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->customerSetupFactory = $customerSetupFactory;
    }

    public function apply(): self
    {
        $this->moduleDataSetup->startSetup();

        /** @var \Magento\Customer\Setup\CustomerSetup $customerSetup */
        $customerSetup = $this->customerSetupFactory->create(['setup' => $this->moduleDataSetup]);
        $customerSetup->addAttribute(
            Customer::ENTITY,
            CustomerIds::ATTRIBUTE_CODE,
            [
                'type' => 'text',
                'input' => 'hidden',
                'label' => 'XPay customer ids',
                'visible' => false,
                'required' => false,
                'user_defined' => false,
                'system' => true,
                'sort_order' => 200,
            ]
        );

        $this->moduleDataSetup->endSetup();

        return $this;
    }

    /**
     * Nothing to undo here. The attribute is deleted by the module's uninstall script, because a
     * revert must not delete rows, and the delete takes every customer's stored ids with it. What
     * this method makes possible is the revert itself: Magento forgets that a revertable patch
     * ran, so a reinstall creates the attribute again.
     */
    public function revert(): void
    {
    }

    /**
     * @return string[]
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * @return string[]
     */
    public function getAliases(): array
    {
        return [];
    }
}
