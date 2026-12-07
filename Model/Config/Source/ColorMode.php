<?php

declare(strict_types=1);

namespace XPayEG\Payment\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * The choices of the Theme setting: how the checkout's payment fields are drawn. Automatic
 * follows the checkout page's own theme.
 */
class ColorMode implements OptionSourceInterface
{
    /**
     * @return array<int,array{value:string,label:\Magento\Framework\Phrase}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => 'auto', 'label' => __('Automatic')],
            ['value' => 'light', 'label' => __('Light')],
            ['value' => 'dark', 'label' => __('Dark')],
        ];
    }
}
