# Meta Conversions Api

Sends the conversions of the shop to the Meta Conversions API, from the server: PageView, AddToCart,
InitiateCheckout, CompleteRegistration, ViewContent and Purchase.

Thelia 3.2 or later. The 2.x line of this module is for Thelia 2.

## Installation

```
composer require thelia/meta-conversions-api-module:^3.0
php bin/console module:refresh
php bin/console module:activate MetaConversionsApi
```

Nothing is sent unless the environment variable `META_CONVERSION_ENV` is `prod` (in `.env.local` of the
production server only): a copy of the production database never writes into the merchant's Meta account.

## Configuration

In the back office, module configuration page:

| Setting | |
|---|---|
| Pixel Id | the Meta pixel (digits) |
| Token | the access token of the Conversions API; the field is never filled back, leave it empty to keep the saved token |
| Active Tracker | nothing is sent while unticked |
| Send the customer personal data | e-mail, phones, names, city, zip code, country and customer reference, hashed in SHA-256 after the normalisation Meta asks for: lower case and trimmed, names reduced to their letters, phones in digits with the calling code of the address country and without the national 0 (`33612345678`) |
| Product identifier sent to Meta | `reference` (default) or `reference_declination`, see below |
| Send only with the visitor consent | on by default; see below |
| Meta vendor name in the consent tool | `facebook_pixel` by default |
| Days the visitor details of an unpaid order are kept | 30 by default, see Purchase |
| Test Event Code, Test Mode | the code of the Meta test events tool, sent while the test mode is ticked |

## Events

| Event | When | Shared identifier with the pixel |
|---|---|---|
| PageView | every HTML page of the shop answering a GET (not the back office, the API, an XHR, a Turbo frame or a live component) | no |
| ViewContent | a product page displayed (`_view` is `product` and `product_id` is set), once per display, never for a live component or an XHR | yes, see below |
| AddToCart | a product added to the cart (`CART_ADDITEM`), with the added quantity; not for a product offered by a coupon | yes, see below |
| InitiateCheckout | a delivery address chosen (`CART_SET_DELIVERY_ADDRESS`), once per visit until an order is placed | yes, see below |
| CompleteRegistration | an account created from the front office (`CREATE_CUSTOMER_MINIMAL`, `CUSTOMER_CREATEACCOUNT`) | no |
| Purchase | an order reaching the paid status | the order reference |

The events of a request are queued and sent in a single call once the response is gone (`kernel.terminate`, or
the end of a command), with a 2 second timeout. Unit prices and values include taxes. A failure is logged,
without the token, and never thrown: a failure of the module never stops a page, a cart, an order or a payment.

The response leaves before the call only under PHP-FPM, where Symfony calls `fastcgi_finish_request()` before
`kernel.terminate`. Under another server API (mod_php, the PHP built-in server) the visitor waits for the call,
up to the timeout. After 5 failures in a row (timeout, error answer), nothing is sent for 10 minutes (state kept
in the `cache.app` pool), so that an unreachable Meta does not hold every PHP worker; the events of that window
are dropped.

### Product identifier

The `content_ids` and `contents[].id` of ViewContent, AddToCart and Purchase must match the `id` column of the Meta
catalog. Setting "Product identifier sent to Meta" (key `meta_tracker_content_id_format`):

| Value | Identifier | Use when |
|---|---|---|
| `reference` (default) | the product reference, `38148-018` | the catalog identifies a product by its reference |
| `reference_declination` | the reference and the id of the sale element (`product_sale_elements.id`), `38148-018-41462` | the catalog has one item per sale element, the reference being the group identifier |

With `reference_declination`:

- AddToCart: the sale element of the cart line.
- Purchase: the sale element of each order line, read in a single query for the whole order. A line whose sale element
  no longer exists (deleted since the order) falls back to the reference.
- ViewContent: the default sale element of the product, the one whose price is sent. Without a readable default sale
  element, the reference. `content_type` stays `product`.

With `reference`, the events are the same as in 3.2.0. The pixel of the browser is not part of this module: it must send
the same form of identifier for Meta to match the two.

### Consent

With "Send only with the visitor consent" ticked, a visitor event leaves only when the visitor accepted the Meta
vendor in Axeptio (cookie `axeptio_authorized_vendors`, or `axeptio_cookies`). For Purchase, the consent is the
one given when the order was placed: a visitor who withdraws it afterwards still sends the Purchase of that order. The vendor must be declared in the
Axeptio project, otherwise nobody can accept it and nothing is sent. Another consent tool plugs in by aliasing
`MetaConversionsApi\Service\VisitorConsentInterface` to its own reader.

### Purchase

The paid status is often set without the visitor's browser: the server call of a payment provider, a cheque or a
transfer recorded later by the merchant. When the visitor places the order (`ORDER_BEFORE_PAYMENT`), the module
freezes on the order, in the core `meta_data` table (key `meta_conversions_api_visitor`), the browser details of a
consenting visitor: IP address, user agent, `_fbc` (or the one built from the `fbclid` of the address) and `_fbp`
cookies, page address. Purchase reads them, never
the request that marks the order paid. An order without them sends no Purchase: the visitor refused, or the order
was created from the back office or the command line.

These details are personal data, kept only as long as they are needed:

- deleted as soon as Purchase is queued (an order paid again sends no second Purchase);
- for an order never paid, deleted by `php bin/console maintenance:purge` once older than the retention period
  (30 days by default, setting of the configuration page): schedule this command;
- exported with the personal data of the customer (section `meta_conversions_api`) and erased when the customer is
  anonymized (`CustomerPersonalDataProviderInterface`).

### Identifier shared with the pixel

The theme gets the identifier of the last AddToCart sent by the server with the Twig function
`meta_conversions_api_event_id('AddToCart')` (read once, null when none is waiting) and passes it as `eventID` to
the pixel, so that Meta counts the conversion once. Purchase uses the order reference.

InitiateCheckout works the same way with `meta_conversions_api_event_id('InitiateCheckout')`: the identifier is
remembered only when the server event is queued (the first delivery address chosen of a visit, with consent), and
read once by the page that follows. `null` means no server event was sent, so the pixel has nothing to deduplicate
against.

ViewContent works the same way with `meta_conversions_api_event_id('ViewContent')`, but the identifier belongs to the
page display: call it while the product page is rendered, it is the one the server event of that page carries
(the same value on every call of the request, so the theme may read it more than once).

### Page address of the events

`event_source_url` is the address of the page the visitor is on. A request made by the page itself (live component,
XHR, Turbo frame, API, an `Accept` header without HTML) sends the `Referer` when it has the same scheme, host and
port as the request, and no address otherwise, rather than a technical one such as `/_components/…`. The same rule applies to
the address frozen on an order for Purchase.

## Tests

Run from the root of the Thelia project, against a disposable test database whose name ends with `_test`:

```
php bin/test-prepare
vendor/bin/phpunit --bootstrap vendor/thelia/modules/MetaConversionsApi/Tests/bootstrap.php vendor/thelia/modules/MetaConversionsApi/Tests
```

Nothing leaves the machine: the Conversions API is replaced by a mock.

## Changes in 3.3.0

- New setting "Product identifier sent to Meta" (`reference` by default, or `reference_declination`): the content
  identifier of ViewContent, AddToCart and Purchase can carry the sale element id, to match a catalog with one item per
  sale element. Default unchanged.

## Changes in 3.2.0

- InitiateCheckout carries an identifier shared with the pixel (`meta_conversions_api_event_id('InitiateCheckout')`), as
  AddToCart does; it is `null` when no event was sent.
- The click identifier (`fbc`) is sent only when it is well formed and at most 90 days old: Meta flags older ones as
  expired. The age is checked again when the event is sent, so a value frozen on an order that has expired since is
  left out of Purchase. The event is sent without it, never held back.
- Without a `_fbc` cookie (or when the address carries a different click), a `fbclid` parameter of the address builds
  it as `fb.1.<now in milliseconds>.<fbclid>`, as Meta recommends: a request that carries a `fbclid` dates the built
  value from now, as the pixel does. It lasts for the requests that carry the parameter
  and for the order placed in them; it is not kept on the customer account.
- The optional last segment added by the Parameter Builder library of Meta
  (`fb.<index>.<time>.<fbclid>.<appendix>`, 1 to 64 characters of `A-Z a-z 0-9 _ -`) is accepted and the cookie is sent
  as it is; a built value never carries one.
- A cookie or a parameter sent as an array (`name[]=x`), or a `product_id` parameter that is not a whole number, is
  ignored instead of interrupting the request.
- The cookie and the `fbclid` parameter come from the visitor and are validated (prefix, subdomain index, 13-digit
  timestamp, `A-Z a-z 0-9 _ -` and 255 characters at most for the `fbclid`). A creation time more than 5 minutes in
  the future counts as malformed.

## Changes in 3.1.0

- ViewContent is sent from the server on a product page, with an identifier shared with the pixel
  (`meta_conversions_api_event_id('ViewContent')`), `content_type`, the product reference, and the price with taxes
  and the currency when the default sale element gives them.
- A request counts as a full page only when its `Accept` header is absent or accepts HTML (`text/html` or `*/*`):
  this criterion is shared with PageView, so a GET asking for another type (JSON for instance) no longer queues one.
- A page whose template asks for `meta_conversions_api_event_id('ViewContent')` is answered `private, no-store`, so
  the shared cache of the core never serves one identifier to several visitors.
- `event_source_url` is the page of the visitor, not the address of the live component or XHR request that carried
  the event (the `Referer` when its scheme, host and port are those of the request, nothing otherwise).

## Changes in 3.0.0

- Thelia 3: services by `configureServices()`, route by attribute, Twig configuration page for the default-twig
  back office. `routing.xml`, `schema.xml` and the Smarty templates are gone.
- The Meta business SDK is replaced by the Symfony HTTP client of the module, built without a logger: the access
  token travels in the request body and never reaches a log.
- Events are sent after the response in one call, with a short timeout, instead of one blocking call per event.
  PageView no longer adds a network call to the rendering of every page.
- Consent: visitor events wait for the Axeptio consent (setting on by default).
- The visitor details frozen on an order are erased once Purchase is queued, purged after a retention period
  (`maintenance:purge`, 30 days by default), exported and anonymized with the customer.
- A failure of the module is logged and never stops the shop. After 5 failures in a row, sending stops for 10
  minutes.
- Purchase reads the visitor details frozen on the order when it was placed, not those of the request that marks
  it paid (the payment provider's server). Orders created from the back office send no Purchase.
- InitiateCheckout listens to `CART_SET_DELIVERY_ADDRESS`: `ORDER_SET_DELIVERY_ADDRESS` is no longer dispatched by
  Thelia 3. CompleteRegistration also listens to `CREATE_CUSTOMER_MINIMAL`, the registration of the front office.
- AddToCart carries the added quantity and the price with taxes (promotional price when on sale), shares its
  identifier with the pixel, and is not sent for a product offered by a coupon. Purchase unit prices include taxes.
- Phones carry the calling code of the address country, names keep their letters only, as Meta asks.
- Purchase is worth what the customer pays (discount deducted); the 2.x line left the discount out.
- The customer reference (`external_id`) is hashed like the other personal data. A personal value Meta would
  refuse (invalid e-mail) is left out instead of losing the event.
- The token is no longer shown in the configuration page. The settings of the 2.x line are kept.
