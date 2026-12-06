<?php
/**
 * Copyright © SPS. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0), see LICENSE.txt.
 */
declare(strict_types=1);

namespace SPS\Quotation\Model;

use Magento\Backend\Model\UrlInterface as BackendUrl;
use Magento\Framework\App\Area;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use SPS\Quotation\Api\Data\QuotationInterface;

/**
 * Quotation e-mails (Stores > Configuration > Sales > Quotations > E-mails). Templates get:
 * quotation, store, customer_name, quotation_number, totals (formatted), expires (formatted date), checkout_url,
 * admin_url, and render the item table with {{layout handle="sps_quotation_email_items" quotation_id=$quotation.entity_id}}.
 */
class EmailSender
{
    public function __construct(
        private readonly TransportBuilder $transportBuilder,
        private readonly Config $config,
        private readonly StoreManagerInterface $storeManager,
        private readonly PriceCurrencyInterface $priceCurrency,
        private readonly TimezoneInterface $timezone,
        private readonly BackendUrl $backendUrl,
        private readonly LoggerInterface $logger,
        private readonly AdditionalPayment $additionalPayment
    ) {
    }

    /**
     * New (or updated, see RequestService merge rule) request from the storefront: notify staff and confirm to the
     * customer. Never throws.
     */
    public function sendRequestNotifications(QuotationInterface $quotation, bool $updated = false): void
    {
        $storeId = (int) $quotation->getStoreId();
        $vars = $this->vars($quotation);
        $number = (string) $quotation->getIncrementId();
        $fromCart = $quotation->getData(QuotationInterface::SOURCE) === QuotationInterface::SOURCE_CART;
        $vars['is_update'] = $updated;
        if ($vars['is_custom_table']) {
            $vars['request_subject'] = (string) ($updated
                ? __('Updated custom table quote request %1', $number)
                : __('New custom table quote request %1', $number));
            $vars['request_intro'] = (string) ($updated
                ? __('A customer updated their custom table quote request.')
                : __('A customer would like a quote for a custom table similar to the one below. Price the table and the delivery, then send the quotation.'));
            $vars['request_from'] = (string) __('Custom Table Gallery');
            $vars['customer_subject'] = (string) __('We received your custom table quote request %1', $number);
            $vars['customer_intro'] = (string) __(
                'Thank you for your custom table request. We will review the changes you asked for and e-mail you a '
                . 'quotation for your table, including delivery or pickup. You can pay it online.'
            );
        } else {
            $vars['request_subject'] = (string) ($updated
                ? __('Updated shipping quote request %1', $number)
                : __('New shipping quote request %1', $number));
            $vars['request_intro'] = (string) ($updated
                ? __('A customer updated their shipping quote request.')
                : __('A customer requested a shipping quote.'));
            $vars['request_from'] = (string) ($fromCart
                ? __('Cart (%1 items)', count($quotation->getItems()))
                : __('Product page'));
            $vars['customer_subject'] = (string) __('We received your shipping quote request %1', $number);
            $vars['customer_intro'] = (string) ($updated
                ? __(
                    'Thank you — we updated your request %1 with the items and details below. Our team will calculate '
                    . 'the shipping and e-mail you a quotation you can pay online.',
                    $number
                )
                : __('Thank you for your request. Our team will calculate the shipping and e-mail you a quotation you can pay online.'));
        }
        foreach ($this->config->getStaffRecipients($storeId) as $to) {
            $this->send('request_staff_template', $storeId, $to, '', $vars, [], (string) $quotation->getCustomerEmail());
        }
        if ($quotation->getCustomerEmail()) {
            $this->send(
                'request_customer_template',
                $storeId,
                (string) $quotation->getCustomerEmail(),
                $quotation->getCustomerName(),
                $vars,
                []
            );
        }
    }

    /**
     * The priced quotation with its checkout link, to the customer (+ configured BCC).
     *
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function sendQuotation(
        QuotationInterface $quotation,
        string $checkoutUrl,
        string $templateField = 'quotation_template'
    ): void {
        $storeId = (int) $quotation->getStoreId();
        $vars = $this->vars($quotation) + ['checkout_url' => $checkoutUrl];
        if (!$this->send(
            $templateField,
            $storeId,
            (string) $quotation->getCustomerEmail(),
            $quotation->getCustomerName(),
            $vars,
            $this->config->getCopyTo($storeId)
        )) {
            throw new \Magento\Framework\Exception\LocalizedException(
                __('The quotation e-mail could not be sent. Please check the mail settings and the log.')
            );
        }
    }

    /**
     * @param array<string, mixed> $vars
     * @param string[] $bcc
     */
    private function send(
        string $templateField,
        int $storeId,
        string $to,
        string $toName,
        array $vars,
        array $bcc,
        string $replyTo = ''
    ): bool {
        try {
            $builder = $this->transportBuilder
                ->setTemplateIdentifier($this->config->getTemplate($templateField, $storeId))
                ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => $storeId])
                ->setTemplateVars($vars)
                ->setFromByScope($this->config->getEmailIdentity($storeId), $storeId)
                ->addTo($to, $toName);
            foreach ($bcc as $address) {
                $builder->addBcc($address);
            }
            if ($replyTo !== '') {
                $builder->setReplyTo($replyTo);
            }
            $builder->getTransport()->sendMessage();
            return true;
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('SPS_Quotation: e-mail "%s" to %s failed: %s', $templateField, $to, $e->getMessage()));
            return false;
        }
    }

    /** @return array<string, mixed> */
    private function vars(QuotationInterface $quotation): array
    {
        /** @var Quotation $quotation */
        $store = $this->storeManager->getStore((int) $quotation->getStoreId());
        $currency = (string) ($quotation->getData(QuotationInterface::CURRENCY_CODE) ?: $store->getBaseCurrencyCode());
        $format = fn($amount): string => (string) $this->priceCurrency->format((float) $amount, false, 2, $store, $currency);
        $expires = $quotation->getExpiresAt();
        $expiresText = $expires ? $this->timezone->formatDate($expires, \IntlDateFormatter::LONG) : '';
        $number = (string) $quotation->getIncrementId();
        $isCustomTable = $quotation->getData(QuotationInterface::SOURCE) === 'custom_table';
        $parentOrderId = (int) $quotation->getData(QuotationInterface::PARENT_ORDER_ID);
        $parentOrder = $parentOrderId ? $this->additionalPayment->getOrderNumber($parentOrderId) : '';
        // subject + intro per kind, built here so the templates need no nested {{if}}
        if ($parentOrderId) {
            $quotationSubject = __('Additional payment for your order #%1', $parentOrder);
            $quotationIntro = __(
                'An additional charge applies to your order #%1: %2. You can review and pay it securely with the button '
                . 'below until %3 — no need to call us or give your card details by phone.',
                $parentOrder,
                (string) $quotation->getData(QuotationInterface::FREIGHT_LABEL),
                $expiresText
            );
            $reminderSubject = __('Reminder: additional payment for your order #%1', $parentOrder);
            $reminderIntro = __(
                'A reminder that the additional charge for your order #%1 (%2) is still open until %3. Use the button '
                . 'below to review and pay — this link replaces the one in our earlier e-mail.',
                $parentOrder,
                (string) $quotation->getData(QuotationInterface::FREIGHT_LABEL),
                $expiresText
            );
        } elseif ($isCustomTable) {
            $quotationSubject = __('Your quotation %1 from %2', $number, $store->getFrontendName());
            $quotationIntro = __('Here is the quotation for your custom table, %1. The price of your table and the delivery are reserved for you until %2.', $number, $expiresText);
            $reminderSubject = __('Reminder: your quotation %1 expires on %2', $number, $expiresText);
            $reminderIntro = __('A reminder that the quotation for your custom table, %1, is reserved for you until %2. Use the button below to review and pay — this link replaces the one in our earlier e-mail.', $number, $expiresText);
        } else {
            $quotationSubject = __('Your quotation %1 from %2', $number, $store->getFrontendName());
            $quotationIntro = __('Here is your quotation %1. Prices and freight are reserved for you until %2.', $number, $expiresText);
            $reminderSubject = __('Reminder: your quotation %1 expires on %2', $number, $expiresText);
            $reminderIntro = __('A reminder that your quotation %1 is reserved for you until %2. Use the button below to review and pay — this link replaces the one in our earlier e-mail.', $number, $expiresText);
        }
        return [
            // additional payment for an existing order: no item table / subtotal (only the $0 placeholder)
            'is_additional_payment' => (bool) $parentOrderId,
            'show_items' => !$parentOrderId,
            'parent_order_number' => $parentOrder,
            'quotation_subject' => (string) $quotationSubject,
            'quotation_intro' => (string) $quotationIntro,
            'reminder_subject' => (string) $reminderSubject,
            'reminder_intro' => (string) $reminderIntro,
            'quotation' => $quotation,
            'store' => $store,
            'quotation_number' => $number,
            // requested from a Custom Table Gallery product (price on request): table wording instead of shipping
            'is_custom_table' => $isCustomTable,
            'customer_name' => $quotation->getCustomerName(),
            'customer_message' => (string) $quotation->getData(QuotationInterface::CUSTOMER_MESSAGE),
            'destination' => $this->destination($quotation),
            'subtotal' => $format($quotation->getData(QuotationInterface::SUBTOTAL)),
            'freight' => $quotation->getFreightAmount() === null ? '' : $format($quotation->getFreightAmount()),
            'freight_label' => (string) $quotation->getData(QuotationInterface::FREIGHT_LABEL),
            'tax' => $format($quotation->getData(QuotationInterface::TAX_AMOUNT)),
            'grand_total' => $format($quotation->getData(QuotationInterface::GRAND_TOTAL)),
            'expires' => $expiresText,
            'admin_url' => $this->backendUrl->getUrl('sps_quotation/quotation/edit', ['id' => $quotation->getId(), '_nosecret' => true]),
        ];
    }

    private function destination(Quotation $quotation): string
    {
        return implode(', ', array_filter([
            (string) $quotation->getData(QuotationInterface::DEST_CITY),
            (string) $quotation->getData(QuotationInterface::DEST_REGION),
            (string) $quotation->getData(QuotationInterface::DEST_POSTCODE),
            (string) $quotation->getData(QuotationInterface::DEST_COUNTRY_ID),
        ]));
    }
}
