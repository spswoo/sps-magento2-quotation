<?php
/**
 * Copyright © SPS. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0), see LICENSE.txt.
 */
declare(strict_types=1);

namespace SPS\Quotation\ViewModel\Adminhtml;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use SPS\Quotation\Api\Data\QuotationInterface;
use SPS\Quotation\Model\AdditionalPayment;
use SPS\Quotation\Model\ResourceModel\Quotation\CollectionFactory;
use SPS\Quotation\Model\Source\Status;

/** Admin order view: the quotation the order was placed from, and additional payments requested for the order. */
class OrderQuotation implements ArgumentInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly CollectionFactory $collectionFactory,
        private readonly UrlInterface $url,
        private readonly AdditionalPayment $additionalPayment,
        private readonly Status $status
    ) {
    }

    public function getQuotation(): ?QuotationInterface
    {
        $orderId = $this->orderId();
        if (!$orderId) {
            return null;
        }
        $quotation = $this->collectionFactory->create()
            ->addFieldToFilter(QuotationInterface::ORDER_ID, $orderId)
            ->setPageSize(1)
            ->getFirstItem();
        return $quotation->getId() ? $quotation : null;
    }

    /** @return QuotationInterface[] additional-payment quotations for this order, newest first */
    public function getAdditionalPayments(): array
    {
        $orderId = $this->orderId();
        if (!$orderId) {
            return [];
        }
        return array_values($this->collectionFactory->create()
            ->addFieldToFilter(QuotationInterface::PARENT_ORDER_ID, $orderId)
            ->setOrder(QuotationInterface::ENTITY_ID, 'DESC')
            ->getItems());
    }

    /** Order number the given (additional-payment) quotation belongs to. */
    public function getParentOrderNumber(QuotationInterface $quotation): string
    {
        return $this->additionalPayment->getOrderNumber((int) $quotation->getData(QuotationInterface::PARENT_ORDER_ID));
    }

    public function getStatusLabel(QuotationInterface $quotation): string
    {
        return $this->status->getLabel($quotation->getStatus());
    }

    public function getEditUrl(QuotationInterface $quotation): string
    {
        return $this->url->getUrl('sps_quotation/quotation/edit', ['id' => $quotation->getId()]);
    }

    public function getOrderUrl(int $orderId): string
    {
        return $this->url->getUrl('sales/order/view', ['order_id' => $orderId]);
    }

    private function orderId(): int
    {
        return (int) $this->request->getParam('order_id');
    }
}
