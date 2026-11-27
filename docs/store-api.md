# Store API guide (headless frontends)

This guide is for developers of a headless frontend, that is a frontend of their own on Shopware's Store API. It shows how to build every part of Recommendations with the Store API alone:
- recommendations per setup, per placement, per Shopping Experiences element, and the setups assigned to a product, with tabs;
- the merchant's display settings;
- recently viewed;
- consent;
- statistics with attribution.

The extension ships no frontend code. Merchandisers configure setups, assignments, placements, box settings and counting in the administration. These settings apply to headless sales channels exactly as they do to storefronts.

What is public and stays stable: [compatibility.md](compatibility.md#store-api). The routes are also in the shop's generated Store API reference (`/store-api/_info/openapi3.json`, tag *Recommendations*).

**Contents:** [Before you start](#before-you-start) · [Recommendations of a setup](#recommendations-of-a-setup) · [Placements](#placements) · [Setups assigned to a product](#setups-assigned-to-a-product) · [The Shopping Experiences element](#the-shopping-experiences-element) · [Displaying a result](#displaying-a-result) · [Recently viewed](#recently-viewed) · [Consent](#consent) · [Counting: impressions, clicks, add to cart](#counting-impressions-clicks-add-to-cart) · [Attribution and context tokens](#attribution-and-context-tokens) · [Errors](#errors) · [Caching](#caching) · [Route overview](#route-overview)

## Before you start

- **Headers:** every request carries the sales channel's `sw-access-key` and the shopper's `sw-context-token`, as for any Store API call. `sw-language-id` and `sw-currency-id` work as usual. Recommendations follow the context: the sales channel, language, currency, customer group and the shopper's cart.
- **One context token per shopper.** Consent, a guest's recently viewed list and the interactions used for attribution belong to the context token. A frontend that renders on a server must send each shopper's own token and never share one token between shoppers. See [Attribution and context tokens](#attribution-and-context-tokens).
- **GET or POST:** the read routes accept both. With GET, parameters go into the query (`sourceProductIds[]=…` for lists). With POST, they go into a JSON body.
- **Ids** are 32 hex characters, in lowercase or uppercase.
- **Products** in every response are Store API products (`apiAlias: product`), with the same fields as other Store API product lists: prices for the customer group and currency, availability, translated texts, cover, rating, variant characteristics. They are loaded with the same rules as in the storefront: no inactive or invisible products, never the current product or its variants. Use Shopware's `includes` parameter to shorten them, for example `"includes": {"product": ["id", "translated", "calculatedPrice", "cover"]}`.
- **No HTML.** Responses contain data only. How to display it is described in [Displaying a result](#displaying-a-result).
- **Responses depend on the shopper.** Never cache them per URL; see [Caching](#caching).

**About the examples.** Each example request below is checked automatically against a test shop, together with its documented response. The documented fields and their JSON types must match what the API returns. Lists are shortened to one element, and products are shortened to the fields the section talks about. Placeholders are written `{{setupId}}`, `{{productId}}`, `{{placement}}`, `{{contextToken}}`, `{{accessKey}}` and `{{languageId}}`.

<!--
Example format (checked by tests/Integration/StoreApi/GuideExamplesTest.php):
- A request is the fenced `http` block directly after a line `<!- - mn-example: <name> - ->` (without the spaces between the dashes).
- Its response is the fenced `json` block directly after the line `<!- - mn-response: <name> status=<code> - ->`. A 204 response has no `json` block.
- Only marked blocks are examples; unmarked code blocks are illustrations.
- Placeholders: {{setupId}}, {{productId}}, {{placement}}, {{contextToken}}, {{accessKey}}, {{languageId}}.
- Objects with a plugin apiAlias (`mn_recommendations_*`) list every field. Other objects (products, CMS objects) list a subset.
-->

## Recommendations of a setup

`GET|POST /store-api/mn-recommendations/setup/{setupId}`, with an optional `productId`.

This route returns the recommendations of one setup. With `productId`, the product is the current product: the product and its variants are never recommended, and for a variant its parent is the source of the recommendations. This is exactly what the storefront's Shopping Experiences element does on that product's page, so the products and their order are the same as in the storefront for the same shopper.

Types that need a product (*customers also bought*, *rule-based*) return nothing without `productId`. *Recently viewed* works without one.

<!-- mn-example: setup-for-product -->
```http
GET /store-api/mn-recommendations/setup/{{setupId}}?productId={{productId}}
sw-access-key: {{accessKey}}
sw-context-token: {{contextToken}}
```

<!-- mn-response: setup-for-product status=200 -->
```json
{
    "setupId": "01a2172cb6b670c28e2d10f38960f021",
    "type": "ruleBased",
    "placement": "mn-recommendations",
    "heading": "Goes well with",
    "boxSettings": null,
    "countingEnabled": true,
    "products": [
        {
            "id": "01a2172cb64d72a2a39be96fa9e67b95",
            "productNumber": "SW10012",
            "translated": {
                "name": "Linen shirt"
            },
            "calculatedPrice": {
                "unitPrice": 19.99,
                "totalPrice": 19.99,
                "apiAlias": "calculated_price"
            },
            "available": true,
            "apiAlias": "product"
        }
    ],
    "apiAlias": "mn_recommendations_recommendation"
}
```

Fields of a recommendation (`mn_recommendations_recommendation`). Every route and the element return this object:

| Field | Type | Meaning |
|---|---|---|
| `setupId` | string or null | The setup. `null` when there is nothing to show: an unknown or inactive setup, a placement without a setup, an empty cart. |
| `type` | string or null | The setup's type: `recentlyViewed`, `alsoBought`, `ruleBased` or a type of another extension. |
| `placement` | string | `mn-recommendations` for the setup route, the assigned route and the element; otherwise the placement's name. Use it when you [report events](#counting-impressions-clicks-add-to-cart). |
| `heading` | string or null | The setup's heading in the request's language. |
| `boxSettings` | object or null | Which parts each product box shows, and its size. See [Displaying a result](#displaying-a-result). Placement and assigned results and `direct` element items carry the box settings the storefront would render. The setup route doesn't know where you show the setup: it carries only box settings an extension set, usually `null`. |
| `countingEnabled` | boolean | Whether counting is on for the sales channel. Report events only when it is `true`. |
| `products` | list of `product` | The recommended products, in order. Empty: show nothing. |

An unknown or inactive setup, a type that is unavailable or needs a product, and a `productId` that is inactive or not visible in the sales channel all give `200` with empty `products`. An inactive setup looks exactly like an unknown one: `setupId`, `type` and `heading` are `null`.

The same request as POST:

```http
POST /store-api/mn-recommendations/setup/{{setupId}}
sw-access-key: {{accessKey}}
sw-context-token: {{contextToken}}
Content-Type: application/json

{"productId": "{{productId}}"}
```

## Placements

`GET|POST /store-api/mn-recommendations/placement/{placement}`, with an optional `productId` and optional `sourceProductIds` (at most 10).

This route returns what a placement shows for the shopper. It follows the placement's settings for the request's sales channel: on or off, its setup, its box settings. The result always carries the placement's box settings, also when it is empty.

| Placement | Source products | Where to show it |
|---|---|---|
| `cart` | the shopper's cart (variants as their parent); `productId` and `sourceProductIds` are not used, but are still validated (a malformed value gives `400`) | the cart page |
| `offcanvasCart` | the shopper's cart, as for `cart` | a cart flyout or drawer |
| `checkout` | the shopper's cart, as for `cart` | the order confirmation (checkout) page |
| `autoRecentlyViewed` | the parent of `productId`, if given (it is left out of the list) | above the footer of every page except checkout, order finish and the customer account; only *recently viewed* setups |
| placements of other extensions | `sourceProductIds` (variants as their parent), else `productId` | wherever that extension says |

<!-- mn-example: placement-cart -->
```http
GET /store-api/mn-recommendations/placement/cart
sw-access-key: {{accessKey}}
sw-context-token: {{contextToken}}
```

<!-- mn-response: placement-cart status=200 -->
```json
{
    "setupId": "01a2172cb6b670c28e2d10f38960f021",
    "type": "ruleBased",
    "placement": "cart",
    "heading": "Goes well with",
    "boxSettings": {
        "v": 1,
        "size": "compact",
        "parts": ["image", "name"]
    },
    "countingEnabled": true,
    "products": [
        {
            "id": "01a2172cb64d72a2a39be96fa9e67b95",
            "translated": {
                "name": "Linen shirt"
            },
            "apiAlias": "product"
        }
    ],
    "apiAlias": "mn_recommendations_recommendation"
}
```

With an empty cart, the cart placements return no products and no setup, but they do return the placement's box settings:

<!-- mn-example: placement-cart-empty -->
```http
GET /store-api/mn-recommendations/placement/cart
sw-access-key: {{accessKey}}
sw-context-token: {{contextToken}}
```

<!-- mn-response: placement-cart-empty status=200 -->
```json
{
    "setupId": null,
    "type": null,
    "placement": "cart",
    "heading": null,
    "boxSettings": {
        "v": 1,
        "size": "compact",
        "parts": ["image", "name"]
    },
    "countingEnabled": true,
    "products": [],
    "apiAlias": "mn_recommendations_recommendation"
}
```

A placement that is off, has no setup, or whose setup has no products also returns `200` with empty `products`. An unregistered placement name gives `404` (see [Errors](#errors)).

**Placements of other extensions** are reached the same way. Pass the products the placement is about as `sourceProductIds`. Variants are mapped to their parents, as the storefront does it:

<!-- mn-example: placement-of-another-extension -->
```http
POST /store-api/mn-recommendations/placement/{{placement}}
sw-access-key: {{accessKey}}
sw-context-token: {{contextToken}}
Content-Type: application/json

{"sourceProductIds": ["{{productId}}"]}
```

<!-- mn-response: placement-of-another-extension status=200 -->
```json
{
    "setupId": "01a2172cb6b670c28e2d10f38960f021",
    "type": "ruleBased",
    "placement": "exampleCheckoutFinish",
    "heading": "Goes well with",
    "boxSettings": null,
    "countingEnabled": true,
    "products": [
        {
            "id": "01a2172cb64d72a2a39be96fa9e67b95",
            "apiAlias": "product"
        }
    ],
    "apiAlias": "mn_recommendations_recommendation"
}
```

With GET, send the list as `sourceProductIds[]=<id>&sourceProductIds[]=<id>`.

## Setups assigned to a product

`GET|POST /store-api/mn-recommendations/product/{productId}/assigned`

This route returns the setups assigned to a product, each with its recommendations: the product's own assignment, else its parent's (for variants), else its category's. They come in the product's assignment order. Setups without products are left out, including shopper-specific ones such as *recently viewed* without consent. Use it on a product page that you build without Shopping Experiences. If you render the product page's layout, the [element](#the-shopping-experiences-element) already contains the same setups.

`presentation` and `boxSettings` come from the first *Recommendations* element with *Setups assigned to the current product* in the product's layout. Without such an element, they are `stacked` and `null`. Each recommendation carries the box settings the storefront would render for it.

<!-- mn-example: assigned-setups -->
```http
GET /store-api/mn-recommendations/product/{{productId}}/assigned
sw-access-key: {{accessKey}}
sw-context-token: {{contextToken}}
```

<!-- mn-response: assigned-setups status=200 -->
```json
{
    "productId": "01a2172cb6c17096beab12fa7f5e6b01",
    "presentation": "tabs",
    "boxSettings": {
        "v": 1,
        "size": "compact",
        "parts": ["image", "name", "addToCart"]
    },
    "countingEnabled": true,
    "recommendations": [
        {
            "setupId": "01a2172cb6b670c28e2d10f38960f021",
            "type": "ruleBased",
            "placement": "mn-recommendations",
            "heading": "Goes well with",
            "boxSettings": {
                "v": 1,
                "size": "compact",
                "parts": ["image", "name", "addToCart"]
            },
            "countingEnabled": true,
            "products": [
                {
                    "id": "01a2172cb64d72a2a39be96fa9e67b95",
                    "apiAlias": "product"
                }
            ],
            "apiAlias": "mn_recommendations_recommendation"
        }
    ],
    "apiAlias": "mn_recommendations_assigned"
}
```

| Field | Type | Meaning |
|---|---|---|
| `productId` | string | The product. |
| `presentation` | `stacked` or `tabs` | Separate sliders, or one slider with a tab per setup. It is returned as configured, also when only one setup is left: show a single setup as a plain slider. |
| `boxSettings` | object or null | The element's box settings. |
| `countingEnabled` | boolean | Whether counting is on for the sales channel. |
| `recommendations` | list of `mn_recommendations_recommendation` | Only setups with products, in assignment order. |

A product that is unknown, inactive or not visible in the sales channel gives `404` `MN_RECOMMENDATIONS__PRODUCT_NOT_FOUND`. So does a closeout product without stock while *Hide products after clearance* is on, as with core's product detail route.

## The Shopping Experiences element

The data of the *Recommendations* element (type `mn-recommendations`) is part of the Store API's Shopping Experiences responses: product pages (`/store-api/product/{productId}`), categories (`/store-api/category/{categoryId}`) and landing pages. Find the slot in `cmsPage.sections[].blocks[].slots[]` by `type: "mn-recommendations"`. Its `data` is a `mn_recommendations_element`:

<!-- mn-example: element-on-product-page -->
```http
POST /store-api/product/{{productId}}
sw-access-key: {{accessKey}}
sw-context-token: {{contextToken}}
```

<!-- mn-response: element-on-product-page status=200 -->
```json
{
    "product": {
        "id": "01a2172cb6c17096beab12fa7f5e6b01",
        "cmsPage": {
            "sections": [
                {
                    "blocks": [
                        {
                            "slots": [
                                {
                                    "type": "mn-recommendations",
                                    "data": {
                                        "source": "assigned",
                                        "presentation": "tabs",
                                        "layout": {
                                            "boxLayout": "standard",
                                            "displayMode": "standard",
                                            "elMinWidth": "300px",
                                            "boxSettings": {
                                                "v": 1,
                                                "size": "compact",
                                                "parts": ["image", "name", "addToCart"]
                                            }
                                        },
                                        "countingEnabled": true,
                                        "items": [
                                            {
                                                "setupId": "01a2172cb6b670c28e2d10f38960f021",
                                                "type": "ruleBased",
                                                "heading": "Goes well with",
                                                "mode": "direct",
                                                "recommendation": {
                                                    "setupId": "01a2172cb6b670c28e2d10f38960f021",
                                                    "type": "ruleBased",
                                                    "placement": "mn-recommendations",
                                                    "heading": "Goes well with",
                                                    "boxSettings": {
                                                        "v": 1,
                                                        "size": "compact",
                                                        "parts": ["image", "name", "addToCart"]
                                                    },
                                                    "countingEnabled": true,
                                                    "products": [
                                                        {
                                                            "id": "01a2172cb64d72a2a39be96fa9e67b95",
                                                            "apiAlias": "product"
                                                        }
                                                    ],
                                                    "apiAlias": "mn_recommendations_recommendation"
                                                },
                                                "apiAlias": "mn_recommendations_element_item"
                                            }
                                        ],
                                        "apiAlias": "mn_recommendations_element"
                                    }
                                }
                            ]
                        }
                    ]
                }
            ]
        },
        "apiAlias": "product"
    }
}
```

| Field | Type | Meaning |
|---|---|---|
| `source` | `fixed` or `assigned` | A fixed setup, or the setups assigned to the page's product. |
| `presentation` | `stacked` or `tabs` | `tabs` only for `assigned`. |
| `layout` | object | The element's options: `boxLayout` (`standard`, `image`, `minimal`), `displayMode` (`standard`, `cover`, `contain`), `elMinWidth` (the slider's minimum box width, CSS length) and `boxSettings` (object or null). When `boxSettings` is set, it replaces `boxLayout` and `elMinWidth`. |
| `countingEnabled` | boolean | Whether counting is on for the sales channel. |
| `items` | list of `mn_recommendations_element_item` | One per setup that can show something, in order. |

Each item has `setupId`, `type`, `heading`, `mode` and `recommendation`:
- **`direct`:** `recommendation` is the setup's `mn_recommendations_recommendation` with its products and the box settings the storefront renders (the element's, else those an extension set). An item whose setup has no products is left out.
- **`deferred`:** the setup depends on the shopper: *recently viewed*, other shopper-specific types, and setups that exclude products in the cart. `recommendation` is `null`, so that the page response stays the same for every shopper and can be cached. Load the setup per shopper through the [setup route](#recommendations-of-a-setup), with the page's product as `productId` (none on category and landing pages). Display it with the element's `layout.boxSettings`, because the setup route doesn't know the element. If it returns no products, show nothing.

  For example, the `deferred` item of the response above:

  ```json
  {
      "setupId": "01a2172cb6bb71a8bd65f30f2e057753",
      "type": "recentlyViewed",
      "heading": "Recently viewed",
      "mode": "deferred",
      "recommendation": null,
      "apiAlias": "mn_recommendations_element_item"
  }
  ```

On category and landing pages there is no current product. There, setups that need one (*customers also bought*, *rule-based*) are left out.

## Displaying a result

Show what the merchant configured. The storefront does it like this, and a headless frontend should do the same:

- **Nothing to show:** a recommendation with empty `products` shows nothing at all: no heading, no empty box, no placeholder text.
- **Heading:** show `heading` above the products, when it isn't `null`. It is already in the request's language (`sw-language-id`), with the usual fallback to the system language. See the example below the list.
- **Box settings** (`boxSettings`, version 1): `{"v": 1, "size": "normal" | "compact", "parts": [...]}`.
  - `parts` lists what each product box shows: `image`, `name`, `price`, `rating`, `variantCharacteristics`, `addToCart`. A part that is missing is not shown. The product description is never shown with box settings.
  - `size: compact` is a small box that fits about six products in a row at 1280 px, for example for recently viewed above the footer. Compact boxes leave out badges, the wishlist button and saving percentages.
  - Show every price and the legally required price information (reference price, list price, the lowest price of the last 30 days) whenever `price` is a part, also in compact boxes.
  - A box without `addToCart` links to the product as a whole.
  - `null` means the merchant chose nothing: show your full product box, as your other product sliders do.
  - A `v` other than `1` is a newer format: treat it as `null`.
- **Tabs and sliders:** with `presentation: tabs`, show one slider with a tab per setup, titled by the setup's heading, in the given order. With `stacked`, show one slider per setup, one below the other. Setups without products get no tab, and that includes `deferred` items that turn out to be empty. **When only one setup is left, show it as a plain slider without tabs.** The API returns `tabs` as the merchant configured it, also when only one setup remains.
- **Product links:** link each product to its product page. Your click report depends on it (see [Counting](#counting-impressions-clicks-add-to-cart)).

The heading in German, with the German language's id in `sw-language-id`:

<!-- mn-example: setup-heading-in-german -->
```http
GET /store-api/mn-recommendations/setup/{{setupId}}?productId={{productId}}
sw-access-key: {{accessKey}}
sw-context-token: {{contextToken}}
sw-language-id: {{languageId}}
```

<!-- mn-response: setup-heading-in-german status=200 -->
```json
{
    "setupId": "01a2172cb6b670c28e2d10f38960f021",
    "type": "ruleBased",
    "placement": "mn-recommendations",
    "heading": "Passt dazu",
    "boxSettings": null,
    "countingEnabled": true,
    "products": [
        {
            "id": "01a2172cb64d72a2a39be96fa9e67b95",
            "apiAlias": "product"
        }
    ],
    "apiAlias": "mn_recommendations_recommendation"
}
```

## Recently viewed

The shopper's last 20 viewed products, newest first, kept for 30 days. Offline products and the current product's variant family are never shown. Nothing is recorded or shown without the shopper's consent: see [Consent](#consent).

- **Guests:** the list belongs to the context token. It lasts as long as the frontend keeps the token.
- **Logged-in customers:** the list is stored with the customer. It is the same on every device, and in every storefront and headless sales channel of the shop. When a guest logs in, the guest's list is merged into the customer's list, as in the storefront (see [Context tokens and login](#context-tokens-and-login)).

**Record a view** on each product page, with the id of the product shown (a variant id is fine). It always answers `204`. Without consent, nothing is stored.

<!-- mn-example: recently-viewed-record -->
```http
POST /store-api/mn-recommendations/recently-viewed/record
sw-access-key: {{accessKey}}
sw-context-token: {{contextToken}}
Content-Type: application/json

{"productId": "{{productId}}"}
```

<!-- mn-response: recently-viewed-record status=204 -->

**Read the list.** Pass the current product as `productId` to leave it out:

<!-- mn-example: recently-viewed-read -->
```http
GET /store-api/mn-recommendations/recently-viewed?productId={{productId}}
sw-access-key: {{accessKey}}
sw-context-token: {{contextToken}}
```

<!-- mn-response: recently-viewed-read status=200 -->
```json
{
    "consent": true,
    "products": [
        {
            "id": "01a2172cb64d72a2a39be96fa9e67b95",
            "translated": {
                "name": "Linen shirt"
            },
            "apiAlias": "product"
        }
    ],
    "apiAlias": "mn_recommendations_recently_viewed"
}
```

`consent` says whether the shopper gave recently-viewed consent. Without it, `products` is empty.

This route returns the plain list. To show it the way the merchant set it up, with a heading and box settings, use a *recently viewed* setup instead: through the [setup route](#recommendations-of-a-setup), a `deferred` element item, or the `autoRecentlyViewed` [placement](#placements).

**Clear the list** (for example a "Clear history" button). It always answers `204` and works without consent too. It deletes the guest list of the token and, for a logged-in customer, the customer's stored list:

<!-- mn-example: recently-viewed-clear -->
```http
DELETE /store-api/mn-recommendations/recently-viewed
sw-access-key: {{accessKey}}
sw-context-token: {{contextToken}}
```

<!-- mn-response: recently-viewed-clear status=204 -->

## Consent

Your frontend asks the shopper for consent, for example in its cookie or privacy banner, and passes the answer to the API. There are two separate consents:

| Key | What it allows | Without it |
|---|---|---|
| `recentlyViewed` | remembering the products the shopper views (recently viewed) | nothing is recorded, reading returns an empty list |
| `statistics` | attributing orders to recommendations for up to 7 days, also across sessions of a logged-in customer | orders are attributed only in the same visit (same context token, at most 24 hours) |

Counting impressions, clicks and add to cart needs no consent: the figures are anonymous daily totals.

**Without a statement, the shopper has not consented.** State consent with POST. A key you leave out stays as it is, and a body without either key changes nothing:

<!-- mn-example: consent-give -->
```http
POST /store-api/mn-recommendations/consent
sw-access-key: {{accessKey}}
sw-context-token: {{contextToken}}
Content-Type: application/json

{"recentlyViewed": true, "statistics": true}
```

<!-- mn-response: consent-give status=200 -->
```json
{
    "recentlyViewed": true,
    "statistics": true,
    "apiAlias": "mn_recommendations_consent"
}
```

**Withdraw** with `false`. Withdrawing `recentlyViewed` deletes the history at once, in the same request: the token's guest list and, for a logged-in customer, the customer's stored list. Withdrawing `statistics` stops attribution beyond the visit for this token.

<!-- mn-example: consent-withdraw -->
```http
POST /store-api/mn-recommendations/consent
sw-access-key: {{accessKey}}
sw-context-token: {{contextToken}}
Content-Type: application/json

{"recentlyViewed": false}
```

<!-- mn-response: consent-withdraw status=200 -->
```json
{
    "recentlyViewed": false,
    "statistics": true,
    "apiAlias": "mn_recommendations_consent"
}
```

**Read** the current statement, for example to show your banner's state:

<!-- mn-example: consent-read -->
```http
GET /store-api/mn-recommendations/consent
sw-access-key: {{accessKey}}
sw-context-token: {{contextToken}}
```

<!-- mn-response: consent-read status=200 -->
```json
{
    "recentlyViewed": false,
    "statistics": true,
    "apiAlias": "mn_recommendations_consent"
}
```

**The statement belongs to the context token**, like a browser's consent cookie:
- Send it again whenever the shopper gets a new token: after logout, and when you start a new session.
- On login, it moves to the customer's token (details in [Context tokens and login](#context-tokens-and-login)).
- Withdrawing applies to the current token only, like a withdrawal on one device in the storefront. Other devices of the same customer keep their own statements.
- A value that isn't a boolean gives `400` `MN_RECOMMENDATIONS__INVALID_PARAMETER`.

The storefront's cookie consent (the cookies `mn-recently-viewed` and `mn-recommendation-statistics`) is not read by the Store API, and the Store API statement doesn't set those cookies.

## Counting: impressions, clicks, add to cart

When the merchant switches counting on for the sales channel, every result says so with `countingEnabled: true`. Report impressions, clicks and add to cart only then. They are added to the same daily totals as the storefront's, and show up in the administration's statistics per setup and placement.

**Report what the shopper did, by the same rules as the storefront:**
- **Impression:** a recommendation (one setup in one placement) counts one impression per page view when at least half of its box area has been visible in the browser window for at least 1 second without interruption. For a recommendation taller than twice the window, half of the window is enough. A slider counts once, not once per product. In tabs, only setups whose tab is shown and meets the rule count; a setup in a tab that is never opened gets no impression. A recommendation that renders no products counts nothing. In a single-page app, a route change is a new page view.
- **Click:** each click (or keyboard activation) on a recommended product that leads to its product page counts one click for that setup and placement. Include the product's id.
- **Add to cart:** each add to cart from a recommendation's product box counts one add to cart for that setup and placement, independent of the quantity. Include the product's id.

`POST /store-api/mn-recommendations/events`, with up to 50 events per report. Collect the events of a moment and send them together:

<!-- mn-example: events-report -->
```http
POST /store-api/mn-recommendations/events
sw-access-key: {{accessKey}}
sw-context-token: {{contextToken}}
Content-Type: application/json

{"events": [
    {"type": "impression", "setupId": "{{setupId}}", "placement": "cart"},
    {"type": "click", "setupId": "{{setupId}}", "placement": "cart", "productId": "{{productId}}"},
    {"type": "impression", "setupId": "{{setupId}}", "placement": "mn-recommendations", "pageType": "product"}
]}
```

<!-- mn-response: events-report status=204 -->

| Field | Required | Value |
|---|---|---|
| `type` | yes | `impression`, `click` or `addToCart` |
| `setupId` | yes | `setupId` of the result |
| `placement` | yes | `placement` of the result |
| `pageType` | for `mn-recommendations` only | the page the element (or the setup or assigned route) was shown on: `product`, `category`, `home`, `landing` or `other`. Ignored for every other placement. |
| `productId` | for `click` and `addToCart` | the product that was clicked or added |

**The answer is always `204`, and the shopper never sees an error.** Reports are dropped without a message when:
- counting is off;
- the user agent is a known bot or crawler. A frontend that sends reports from its server must forward the shopper's `User-Agent`;
- the body is larger than 16 KB or has more than 50 events;
- the report would take the context token over 300 valid events in its current 10-minute window. The window starts with the token's first counted report and is fixed, not sliding. A report that doesn't fit is dropped whole: with 280 events counted, a report of 30 is dropped, a report of 20 still counts;
- the setup doesn't exist or the placement isn't registered.

Invalid events are dropped one by one. A report without any valid event stores nothing. The one exception to `204`: a body sent as `Content-Type: application/json` that isn't valid JSON is rejected by Shopware with `400` before the route runs. Send a JSON body built by a JSON serializer.

Reports count like real shopper activity, so don't send them from tests against a live sales channel or from previews.

## Attribution and context tokens

### How orders are attributed

Orders placed through the Store API (`/store-api/checkout/order`) are attributed while counting is on, by the same rules as storefront orders:
- An order line is attributed to a recommendation when the shopper reported a click or an add to cart for that product, or any variant of the same product, from that recommendation.
- If several recommendations apply, the most recent interaction wins. Each order line is attributed to at most one setup and placement.
- Cancelled orders are not counted in the figures.
- The administration shows the origin on the order's line items, as for storefront orders.

**Which interactions count** depends on the context token the order is placed with:

| Situation | Interactions that count |
|---|---|
| no `statistics` consent | those reported with the same context token, in the last 24 hours (the same visit) |
| `statistics` consent on the token | those of the same token in the last 7 days; for a logged-in customer also those reported with the customer's other tokens that have `statistics` consent, in the same sales channel, in the last 7 days |

Time is the server's: when the report arrived. Orders created in the administration are never attributed.

So, to make attribution work:
- report clicks and add to cart with `productId`;
- place the order with the same context token you reported with;
- pass the shopper's `statistics` consent when they give it.

For example, the shopper clicks a product in the cart placement's slider, and you report the click:

<!-- mn-example: attribution-click -->
```http
POST /store-api/mn-recommendations/events
sw-access-key: {{accessKey}}
sw-context-token: {{contextToken}}
Content-Type: application/json

{"events": [{"type": "click", "setupId": "{{setupId}}", "placement": "cart", "productId": "{{productId}}"}]}
```

<!-- mn-response: attribution-click status=204 -->

Later the shopper puts that product (or a variant of it) into the cart and orders with the same context token. Core's order route needs nothing from this extension:

<!-- mn-example: attribution-order -->
```http
POST /store-api/checkout/order
sw-access-key: {{accessKey}}
sw-context-token: {{contextToken}}
Content-Type: application/json

{}
```

<!-- mn-response: attribution-order status=200 -->
```json
{
    "id": "01a2172cc0b77188a1bd7cc6a4f2b1e3",
    "orderNumber": "10042",
    "apiAlias": "order"
}
```

The order line of that product is now attributed to the setup and the `cart` placement. It shows up in the statistics and in the origin of the order line in the administration.

### Context tokens and login

- **Login** (`/store-api/account/login`) usually returns the customer's existing context token from an earlier session, often from another device, not a new one. Always continue with the token the login response returns.
- On login, the guest token's state moves to the customer's token:
  - **Consent:** if the guest token has a consent statement, it applies to the customer's token. That includes other devices that use the same token. A withdrawal stated right before login wins over consent the customer's token had. If the guest token made no statement, the customer's token keeps its own.
  - **Recently viewed:** for a registered customer with recently-viewed consent, the guest list is merged into the customer's stored list, as in the storefront.
  - **Interactions** reported as a guest move along, so an order after login is still attributed to them.
- **Guest accounts** (checkout without registration) keep their recently viewed list on the new token. They are never linked to other sessions.
- **Logout** gives the shopper a new token without consent. Ask again, or send the statement again if your frontend remembers it.
- **Rendering on a server:** send the shopper's own context token and their `User-Agent` with every call that depends on the shopper. Never use one token for several shoppers: their recently viewed lists, consent and attribution would mix.

## Errors

Errors use Shopware's Store API error format: `errors[].status`, `errors[].code`, `errors[].detail`.

| Case | Response |
|---|---|
| A malformed id: `setupId`, `productId`, an entry of `sourceProductIds`; also an empty `productId`. On the recently-viewed read, any `productId` that isn't an id string (also a number or a list) | `400` `MN_RECOMMENDATIONS__INVALID_ID` |
| Setup and placement routes: a parameter of the wrong type (for example a number instead of an id string, `sourceProductIds` that isn't a list), more than 10 `sourceProductIds`. Consent: a value that isn't a boolean | `400` `MN_RECOMMENDATIONS__INVALID_PARAMETER` |
| An unregistered placement name | `404` `MN_RECOMMENDATIONS__PLACEMENT_NOT_FOUND` |
| The product of the assigned route is unknown, inactive or not visible in the sales channel | `404` `MN_RECOMMENDATIONS__PRODUCT_NOT_FOUND` |
| An unknown or inactive setup, a placement that is off, a setup without products, an unavailable type, an offline `productId`, an empty cart | `200` with empty `products`: show nothing |
| Record, clear and report with any problem | `204` (only malformed JSON gives `400`, see [Counting](#counting-impressions-clicks-add-to-cart)) |
| A missing or wrong `sw-access-key` | `401`, as for every Store API route |

Treat any other status as a temporary failure and show nothing.

<!-- mn-example: error-invalid-id -->
```http
GET /store-api/mn-recommendations/setup/not-an-id
sw-access-key: {{accessKey}}
sw-context-token: {{contextToken}}
```

<!-- mn-response: error-invalid-id status=400 -->
```json
{
    "errors": [
        {
            "status": "400",
            "code": "MN_RECOMMENDATIONS__INVALID_ID",
            "title": "Bad Request",
            "detail": "The parameter \"setupId\" is not a valid id: \"not-an-id\".",
            "meta": {
                "parameters": {
                    "parameter": "setupId",
                    "value": "not-an-id"
                }
            }
        }
    ]
}
```

<!-- mn-example: error-placement-not-found -->
```http
GET /store-api/mn-recommendations/placement/acmeUnknown
sw-access-key: {{accessKey}}
sw-context-token: {{contextToken}}
```

<!-- mn-response: error-placement-not-found status=404 -->
```json
{
    "errors": [
        {
            "status": "404",
            "code": "MN_RECOMMENDATIONS__PLACEMENT_NOT_FOUND",
            "title": "Not Found",
            "detail": "The placement \"acmeUnknown\" is not registered.",
            "meta": {
                "parameters": {
                    "placement": "acmeUnknown"
                }
            }
        }
    ]
}
```

<!-- mn-example: error-product-not-found -->
```http
GET /store-api/mn-recommendations/product/0123456789abcdef0123456789abcdef/assigned
sw-access-key: {{accessKey}}
sw-context-token: {{contextToken}}
```

<!-- mn-response: error-product-not-found status=404 -->
```json
{
    "errors": [
        {
            "status": "404",
            "code": "MN_RECOMMENDATIONS__PRODUCT_NOT_FOUND",
            "title": "Not Found",
            "detail": "The product \"0123456789abcdef0123456789abcdef\" was not found in this sales channel.",
            "meta": {
                "parameters": {
                    "productId": "0123456789abcdef0123456789abcdef"
                }
            }
        }
    ]
}
```

<!-- mn-example: error-consent-not-boolean -->
```http
POST /store-api/mn-recommendations/consent
sw-access-key: {{accessKey}}
sw-context-token: {{contextToken}}
Content-Type: application/json

{"recentlyViewed": "yes"}
```

<!-- mn-response: error-consent-not-boolean status=400 -->
```json
{
    "errors": [
        {
            "status": "400",
            "code": "MN_RECOMMENDATIONS__INVALID_PARAMETER",
            "title": "Bad Request",
            "detail": "The parameter \"recentlyViewed\" is invalid: must be a boolean.",
            "meta": {
                "parameters": {
                    "parameter": "recentlyViewed",
                    "reason": "must be a boolean."
                }
            }
        }
    ]
}
```

## Caching

- **The routes of this extension are never cached.** Their responses carry `Cache-Control: no-store, private`, because they depend on the shopper: cart, customer group, history, consent. Don't cache them per URL in a CDN, a proxy or your frontend server, or one shopper sees another's recommendations.
- **Shopping Experiences responses stay cacheable.** Product, category and landing page responses contain only what is the same for every shopper: `direct` items. Everything shopper-specific is a `deferred` item. Cache these responses as you cache them today, and load `deferred` items per shopper with the setup route after the page.
- **Cache keys:** if you cache Shopping Experiences responses in your own layer, key them like Shopware does: by sales channel, language, currency and customer group, at least. Prices in `direct` items depend on the customer group and currency.
- **OpenSearch outages:** if the shop searches products in OpenSearch and OpenSearch fails while Shopware is set to throw instead of falling back to the database (`SHOPWARE_ES_THROW_EXCEPTION=1`, Shopware's default), rule-based recommendations come back without products, and a Shopping Experiences response containing them carries `Cache-Control: no-store` (with `CACHE_REWORK`, only for routes on Shopware's default cache policy; a route-specific policy in `shopware.http_cache.route_policies` takes precedence). Honour it in your own cache layer: don't store such a response, so recommendations return with the first request after OpenSearch recovers.
- **Freshness:** Shopware's own HTTP cache is invalidated when a merchant changes a setup, an assignment or a placement. Your own cache doesn't hear about these changes: give it a lifetime.
- **Within one page view** you may reuse a response, for example the cart placement for both the cart and a flyout, as long as the cart hasn't changed.

## Route overview

All routes are in the `store-api` scope and take the standard Store API headers.

| Route name | Method and path | Parameters | Response |
|---|---|---|---|
| `store-api.mn-recommendations.setup` | `GET`, `POST` `/store-api/mn-recommendations/setup/{setupId}` | `productId` (optional) | `mn_recommendations_recommendation` |
| `store-api.mn-recommendations.placement` | `GET`, `POST` `/store-api/mn-recommendations/placement/{placement}` | `productId` (optional), `sourceProductIds` (optional, at most 10) | `mn_recommendations_recommendation` |
| `store-api.mn-recommendations.assigned` | `GET`, `POST` `/store-api/mn-recommendations/product/{productId}/assigned` | none | `mn_recommendations_assigned` |
| `store-api.mn-recommendations.recently-viewed` | `GET`, `POST` `/store-api/mn-recommendations/recently-viewed` | `productId` (optional) | `mn_recommendations_recently_viewed` |
| `store-api.mn-recommendations.recently-viewed.record` | `POST` `/store-api/mn-recommendations/recently-viewed/record` | `productId` | `204` |
| `store-api.mn-recommendations.recently-viewed.clear` | `DELETE` `/store-api/mn-recommendations/recently-viewed` | none | `204` |
| `store-api.mn-recommendations.consent` | `GET` `/store-api/mn-recommendations/consent` | none | `mn_recommendations_consent` |
| `store-api.mn-recommendations.consent.update` | `POST` `/store-api/mn-recommendations/consent` | `recentlyViewed`, `statistics` (optional booleans) | `mn_recommendations_consent` |
| `store-api.mn-recommendations.events` | `POST` `/store-api/mn-recommendations/events` | `events` | `204` |

In Shopping Experiences responses, the slot `data` of the element `mn-recommendations` is a `mn_recommendations_element` with `mn_recommendations_element_item`s.
