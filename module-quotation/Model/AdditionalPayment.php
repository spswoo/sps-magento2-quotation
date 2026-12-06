<?php
/**
 * Copyright © SPS. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0), see LICENSE.txt.
 */
declare(strict_types=1);

namespace SPS\Quotation\Model;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Status\HistoryFactory;
use Psr\Log\LoggerInterface;
use SPS\Quotation\Api\Data\QuotationInterface as Q;

/**
 * Additional payment for an existing order (e.g. a beyond-point delivery surcharge found when the order is shipped):
 * a quotation pre-filled from the order whose charge is the quoted freight, carried by one $0 placeholder product
 * (configured SKU) — the customer pays it through the usual quotation link, the charge lands in the new order's
 * shipping amount, and both orders get a comment pointing to each other.
 */
class AdditionalPayment
{
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly OrderStatusHistoryRepositoryInterface $historyRepository,
        private readonly HistoryFactory $historyFactory,
        private readonly QuotationItemFactory $itemFactory,
        private readonly Config $config,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @throws LocalizedException when the order doesn't exist or can't get an additional payment
     */
    public function getOrder(int $orderId): Order
    {
        try {
            /** @var Order $order */
            $order = $this->orderRepository->get($orderId);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('Order ID %1 does not exist.', $orderId));
        }
        if ($order->getState() === Order::STATE_CANCELED) {
            throw new LocalizedException(__('Order #%1 is cancelled: no additional payment can be requested.', $order->getIncrementId()));
        }
        return $order;
    }

    /**
     * The placeholder product for the order's store.
     *
     * @throws LocalizedException with what the store has to set up
     */
    public function getProduct(int $storeId): Product
    {
        $sku = $this->config->getAdditionalPaymentSku($storeId);
        if ($sku === '') {
            throw new LocalizedException(__('Set the placeholder product SKU in Stores > Configuration > Sales > Quotations > Additional Payment for an Order.'));
        }
        try {
            /** @var Product $product */
            $product = $this->productRepository->get($sku, false, $storeId);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('The additional-payment placeholder product (SKU "%1") does not exist.', $sku));
        }
        if ((int) $product->getStatus() !== \Magento\Catalog\Model\Product\Attribute\Source\Status::STATUS_ENABLED
            || !in_array((int) $product->getStore()->getWebsiteId(), array_map('intval', (array) $product->getWebsiteIds()), true)
        ) {
            throw new LocalizedException(__('The additional-payment placeholder product (SKU "%1") must be enabled and assigned to the order\'s website.', $sku));
        }
        return $product;
    }

    /**
     * Pre-fill a NEW quotation for the order: customer, ship-to address, store, label, the placeholder item. The
     * amount (freight) is left empty for staff to enter.
     *
     * @throws LocalizedException
     */
    public function prefill(Quotation $quotation, int $orderId): void
    {
        $order = $this->getOrder($orderId);
        $storeId = (int) $order->getStoreId();
        $product = $this->getProduct($storeId);
        $address = $order->getShippingAddress() ?: $order->getBillingAddress();

        $quotation->addData([
            Q::STORE_ID => $storeId,
            Q::SOURCE => Q::SOURCE_EXTRA_PAYMENT,
            Q::PARENT_ORDER_ID => (int) $order->getId(),
            Q::CUSTOMER_EMAIL => (string) $order->getCustomerEmail(),
            Q::CUSTOMER_FIRSTNAME => (string) ($order->getCustomerFirstname() ?: $address?->getFirstname()),
            Q::CUSTOMER_LASTNAME => (string) ($order->getCustomerLastname() ?: $address?->getLastname()),
            Q::CUSTOMER_PHONE => (string) $address?->getTelephone(),
            Q::CUSTOMER_COMPANY => (string) $address?->getCompany(),
            Q::DEST_COUNTRY_ID => (string) $address?->getCountryId(),
            Q::DEST_REGION_ID => $address?->getRegionId() ? (int) $address->getRegionId() : null,
            Q::DEST_REGION => (string) $address?->getRegion(),
            Q::DEST_POSTCODE => strtoupper((string) $address?->getPostcode()),
            Q::DEST_CITY => (string) $address?->getCity(),
            Q::DEST_STREET => implode("\n", (array) $address?->getStreet()),
            Q::FREIGHT_AMOUNT => null,
            Q::FREIGHT_LABEL => $this->label($order),
        ]);
        /** @var QuotationItem $item */
        $item = $this->itemFactory->create();
        $item->addData([
            'product_id' => (int) $product->getId(),
            'sku' => (string) $product->getSku(),
            'name' => (string) $product->getName(),
            'qty' => 1,
            'original_price' => 0.0,
            'price' => 0.0,
        ]);
        $item->setBuyRequestOptions([]);
        $quotation->setItems([$item]);
    }

    public function label(OrderInterface $order): string
    {
        $label = $this->config->getAdditionalPaymentLabel((int) $order->getStoreId()) ?: 'Additional charge for order #{order}';
        return str_replace('{order}', (string) $order->getIncrementId(), $label);
    }

    /** Internal comment on an order (not e-mailed, not shown to the customer). Never throws. */
    public function addOrderComment(int $orderId, string $comment): void
    {
        try {
            $order = $this->orderRepository->get($orderId);
            $history = $this->historyFactory->create();
            $history->setParentId((int) $order->getEntityId())
                ->setComment($comment)
                ->setStatus($order->getStatus())
                ->setEntityName('order')
                ->setIsCustomerNotified(0)
                ->setIsVisibleOnFront(0);
            $this->historyRepository->save($history);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('SPS_Quotation: comment on order %d failed: %s', $orderId, $e->getMessage()));
        }
    }

    public function getOrderNumber(int $orderId): string
    {
        try {
            return (string) $this->orderRepository->get($orderId)->getIncrementId();
        } catch (\Throwable) {
            return (string) $orderId;
        }
    }
}
