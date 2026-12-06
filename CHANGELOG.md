# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added
- Additional payment for an existing order: "Request Additional Payment" button on the admin order page (not for
  cancelled orders; needs Quotations > Create and Edit) opens a new quotation pre-filled from the order (customer,
  ship-to address, store, charge label "Additional delivery charge for order #…", one $0 placeholder item). Staff
  enter the amount as Freight Charge and Save & Send; sending without an amount is refused. The customer pays
  through the usual link; the charge is the new order's shipping amount (taxed with the shipping tax class).
  New column `sps_quotation.parent_order_id`, source `extra_payment` (grid "Additional payment"), config group
  `sps_quotation/additional_payment` (placeholder product SKU, default label with `{order}`). Internal comments on
  the original order when the request is e-mailed and when it is paid, and on the new order; the order page lists
  the order's additional payments (status, amount, paid order). Quotation and reminder e-mails use their own
  subject and intro and leave out the item table and subtotal.
- Admin quotation editor: items whose product has a Cost show "Cost $X" under the SKU as a pricing reference (also for
  products added with the product search). Staff only; no suggested price (markups vary too much).
- "Price on request" products (product attribute `sps_price_on_request`, Yes/No — created by the store for now, a data
  patch follows): the product page request dialog works for them too, titled "Request a quote for a similar table"
  (no quantity field, "What would you like changed?" message, own success message), and they cannot be added to a
  cart (storefront, REST, reorder…) except when a quotation cart is built or in admin-created orders (super mode).
  Hiding the price and the Add to Cart button is up to the theme.

### Changed
- Quotation and reminder e-mails: subject and intro come from EmailSender (`quotation_subject`/`quotation_intro`,
  `reminder_subject`/`reminder_intro`; wording for shipping quotes and custom tables unchanged) and the item table +
  subtotal are wrapped in `{{if show_items}}`. Customised copies of these templates in the admin need the same change.
- "Requested from" Custom table (source `custom_table`): requests for "price on request" products are stored with this
  source; staff e-mail ("New custom table quote request", "Deliver to", "Requested changes"), customer confirmation
  ("We received your custom table quote request"), quotation and reminder e-mails ("the quotation for your custom
  table … the price of your table and the delivery") and the admin (grid label "Custom table", notice on the
  quotation page, "Requested changes") use custom-table wording. Shipping quote requests keep their shipping wording
  (subject and intro built in EmailSender, so the templates need no nested {{if}}).

### Fixed
- Quoted-freight destination check: postcodes are compared on letters and digits only, so a saved address with
  stray punctuation (e.g. "B4E3N8. ") still matches the quoted "B4E 3N8" and the quoted freight is offered at checkout.

### Changed
- Admin editor: the price column is "Special Price (optional)" — empty quotes the item's catalog price (the price
  the customer saw, incl. special prices; shown as the placeholder and used in the row total), so a freight-only
  quotation needs no price entry. Only prices that differ from the catalog price are shown as entered values.

### Added (cart quotes)
- "Request a quote for my cart" on the cart page and in the Hyvä Checkout shipping step when the cart holds a
  quote-required product: one request for everything in the cart (quantities, custom options and other product
  configuration from the cart line's buy request, plus the option labels the cart showed). The cart is not changed;
  in the checkout the dialog is pre-filled from the address already entered.
- One customer, one open request: a new request from the same cart, or from the same e-mail for an overlapping
  product, updates the open request (status "requested") instead of creating another one; staff get an
  "Updated shipping quote request" e-mail, the customer message history is kept. Requests staff are working on are
  never changed.
- Product page hint "You have N other items in your cart — request a quote for your whole cart instead" (from the
  visitor's cart section data, page-cache safe).
- `sps_quotation.source` (product / cart / admin) and `source_quote_id`; admin grid column and editor line
  "Requested from"; the editor shows cart option details read-only and keeps non-editable configuration on save.

### Fixed
- `SPS_QuotationHyvaCheckout`: the quotation notice in the shipping step is now a Magewire component that refreshes when
  the shipping address is saved, so the "outside the quoted destination" warning appears as soon as the postcode
  changes (Hyvä Checkout hides the unavailable freight rate without a message).

### Added
- `SPS_Quotation`: "Quote required" products — a Yes/No product attribute hides all shipping methods except an
  allowed list (e.g. store pickup) when such a product is in the cart, and explains why at checkout
  (carrier `spsquote`). Ported from the store-specific `SPS_ShippingQuote` module.
- `SPS_QuotationHyva`: product-page and cart notices for Hyvä themes.
- Quotations (`sps_quotation`, `sps_quotation_item` tables; repository and data interfaces in `Api/`).
- Storefront "Request a shipping quote" form on quote-required product pages (Hyvä dialog; selected custom
  options included; honeypot + per-IP hourly limit; staff and customer e-mails).
- Admin Sales > Quotations: grid and editor (customer or guest, destination, items with custom options and quoted
  unit prices, freight charge and label, expiry date, estimated tax from the store's tax rules, internal note);
  Save, Save & Send (checkout-link e-mail; the link opens with milestone 3), Cancel, Delete; ACL resources for
  manage / send / delete.
- Settings: Stores > Configuration > Sales > Quotations, incl. an "Only for developer IPs" mode for testing on a
  live store (separate full-page-cache variant for those visitors).
- `module:uninstall --remove-data` removes the tables, settings, customised e-mail templates and the attribute.
- Pay-by-link checkout: "Review and pay" link (`sps_quotation/checkout/open`) builds a cart with the quoted items,
  custom options and prices, destination pre-filled and the quoted freight selected (guest or logged-in customer;
  re-opening re-uses the cart); explanation page for invalid / expired / cancelled / ordered links.
- Freight carrier `spsquotation`: one rate (quoted label + amount) only for quotation carts and only for the quoted
  country + postal code; other carriers are not offered for quotation carts.
- "The quote is final": no cart price rules, free shipping or coupons on quotation carts; adding other products
  is refused; an order-placement guard (before payment) refuses carts that no longer match the quotation.
- Order placed → quotation "ordered" + linked; admin order view shows the quotation.
- Daily cron: expired quotations; optional expiry reminder with a fresh link (default 3 days before).
- State / province on the request form (required where the country requires one) → better tax estimate.
- `QuotationCartResolver::isQuotationCart()` public service for other modules.
- `SPS_QuotationHyvaCheckout`: shipping-step notice for Hyvä Checkout (it hides shipping methods that return an error).
