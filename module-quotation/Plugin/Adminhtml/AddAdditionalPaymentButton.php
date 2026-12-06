<?php
/**
 * Copyright © SPS. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0), see LICENSE.txt.
 */
declare(strict_types=1);

namespace SPS\Quotation\Plugin\Adminhtml;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\UrlInterface;
use Magento\Sales\Block\Adminhtml\Order\View;
use Magento\Sales\Model\Order;

/**
 * Admin order page: "Request Additional Payment" opens a new quotation pre-filled from the order (e.g. to charge a
 * beyond-point delivery surcharge after the order was placed). Hidden for cancelled orders and without the
 * "Quotations > Create and Edit" permission.
 */
class AddAdditionalPaymentButton
{
    public function __construct(
        private readonly AuthorizationInterface $authorization,
        private readonly UrlInterface $url
    ) {
    }

    public function beforeSetLayout(View $subject): void
    {
        $order = $subject->getOrder();
        if (!$order || !$order->getId() || $order->getState() === Order::STATE_CANCELED
            || !$this->authorization->isAllowed('SPS_Quotation::manage')
        ) {
            return;
        }
        $subject->addButton('sps_additional_payment', [
            'label' => __('Request Additional Payment'),
            'class' => 'sps-additional-payment',
            'onclick' => sprintf("setLocation('%s')", $this->url->getUrl(
                'sps_quotation/quotation/new',
                ['order_id' => (int) $order->getId()]
            )),
        ]);
    }
}
