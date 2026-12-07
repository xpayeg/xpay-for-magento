<?php

declare(strict_types=1);

namespace XPayEG\Payment\Setup;

use Magento\Customer\Model\Customer;
use Magento\Eav\Setup\EavSetupFactory;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Setup\UninstallInterface;
use XPayEG\Payment\Model\CustomerIds;

/**
 * `bin/magento module:uninstall --remove-data` for this module: every configuration row this
 * module wrote except each method's Sort Order, every runtime flag, and the customer attribute --
 * the places this module keeps state. The configuration rows and the flags are deleted with direct
 * statements, since neither is this module's own schema to drop; the attribute is removed through
 * Magento's EAV setup, first. The Sort Order rows stay so that a reinstall does not rearrange a
 * checkout the merchant has since arranged. Order facts, the order status and the record of its
 * patch stay. The record of the attribute's patch is removed by that patch's own revert, which
 * Magento runs right after this script.
 */
class Uninstall implements UninstallInterface
{
    /**
     * Each method's Sort Order stays: reinstalling is not permission to rearrange a checkout the
     * merchant has since arranged.
     */
    private const KEPT_PATHS = [
        'payment/xpayeg_card/sort_order',
        'payment/xpayeg_valu/sort_order',
        'payment/xpayeg_fawry/sort_order',
        'payment/xpayeg_apple_pay/sort_order',
    ];

    private EavSetupFactory $eavSetupFactory;

    public function __construct(EavSetupFactory $eavSetupFactory)
    {
        $this->eavSetupFactory = $eavSetupFactory;
    }

    public function uninstall(SchemaSetupInterface $setup, ModuleContextInterface $context): void
    {
        // First, and before startSetup() below: every customer's stored ids leave with the
        // attribute row through a foreign key's cascade, and a cascade does not run while
        // startSetup() has foreign key checks switched off.
        $this->eavSetupFactory->create()->removeAttribute(Customer::ENTITY, CustomerIds::ATTRIBUTE_CODE);

        $setup->startSetup();

        $connection = $setup->getConnection();

        $connection->delete(
            $setup->getTable('core_config_data'),
            [
                $connection->quoteInto('path LIKE ?', 'payment/xpayeg%'),
                $connection->quoteInto('path NOT IN (?)', self::KEPT_PATHS),
            ]
        );

        $connection->delete(
            $setup->getTable('flag'),
            [$connection->quoteInto('flag_code LIKE ?', 'xpayeg\\_%')]
        );

        $setup->endSetup();
    }
}
