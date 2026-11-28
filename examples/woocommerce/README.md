# Synthetic WooCommerce-style demo

`orders.har` is a hand-made HAR file that imitates four calls to a WooCommerce-style REST API. All
values are fictional: names, addresses, keys, tokens and cookies are invented, hosts use the
reserved `.example` domain, and IP addresses come from the documentation range 203.0.113.0/24.
This demo is not affiliated with WooCommerce.

| # | Request | What it shows |
|---|---|---|
| 1 | `GET /wp-json/wc/v3/orders?consumer_key=...&consumer_secret=...` | REST API keys in the query, login cookies, `X-WP-Nonce`, order lists with billing data, IP addresses and `_links` |
| 2 | `GET /wp-json/wc/v3/customers/55` | customer profile with e-mail, username and avatar URL |
| 3 | `POST /wp-json/wc/v3/orders` | JSON request body with card details and a customer note |
| 4 | `POST /wp-json/wc/store/v1/cart/add-item` | Store API with `Cart-Token` and `Nonce` headers and a form-encoded body |

Convert it:

```console
php ../../bin/fixture-forge convert orders.har --stdout --config fixture-forge.json
```

[`fixture-forge.json`](fixture-forge.json) extends the defaults: it removes three more headers,
redacts `avatar_url`, the customer note, meta data values and payment details, and gives cart item
keys synthetic ids. The results are [`orders.fixture.json`](orders.fixture.json) and
[`summary.txt`](summary.txt).
