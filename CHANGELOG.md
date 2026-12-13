# Changelog

All notable changes to this project are documented here. The format is
based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the
project follows [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Fixed

- Facts under ordinary price or stock labels ("Discounted price", "MRP",
  "Price in INR", "Stock level", "कीमत", "Prix", "価格"), with a price word
  in the key (`discounted_price`, `unitCost`), or with an amount or stock
  level in the value ("Only ₹499 today", "रु 499", "inr 499", "20 percent
  off", "3 left", "Few units remaining") are now dropped and logged. Before, only exact labels
  such as "Price" or a forbidden key were caught (#5). The check is best
  effort for the forms it knows, and it runs on every fact, so a store
  attribute whose value reads as money (for example "AED 499" or "Rs 450")
  is now dropped too; "SAR 1.2 W/kg", "CAD 2024 drawings" and "RS 232"
  are kept.
- The `unverified_number` flag no longer reads digits glued to a word in
  a spaced script as numbers, so product names such as "iPhone16", "PS5"
  or "PM2.5" raise no false flag, and a name in the facts no longer hides
  the same digits used as a quantity in the copy. Amounts such as
  "Rs500", "Re1", "रु500" or "₹500", fiscal and calendar periods
  ("FY24", "FY2025", "CY25", "Q1" to "Q4", "H1", "H2", "Q3FY25", upper
  case only), numbers with units such as "10km" or "5G", and digits next
  to Chinese, Japanese, Korean or Thai characters ("容量256GB") are still
  checked.
- No longer checked: a number written straight after letters in the
  copy, unless the letters are one of the currency short forms or period
  prefixes above. Copy that says "iPhone17" when the facts say
  "iPhone16", or "PS4" for "PS5", no longer raises `unverified_number`.

### Security

- The generic provider's base URL is refused, at save and again before
  any call, when its host is or resolves to a loopback, private,
  link-local or reserved address, or is a local name such as `localhost`.
  Before, any `http` or `https` URL was accepted and called with the API
  key. A self-hosted model needs the new `PRODUCT_COPY_ALLOW_LOCAL_BASE_URL`
  constant or `product_copy_allow_local_base_url` filter. This changes
  behaviour for sites that point the generic provider at `localhost` (#14).

## [0.1.0] - 2026-11-18

### Added

- Fact list from the store's own product data: writer notes, brands, type,
  category paths, attributes as term names, weight and dimensions, tags,
  optional codes. Prices, stock, shipping, tax, reviews, URLs and current
  descriptions are never sent, even if a filter adds them.
- Empty, owned and manual field states; manual text is never written.
- Dry run on the review screen and `wp product-copy generate --dry-run`,
  with cap headroom; `--show-prompt`.
- Jobs through gen-queue when active, else Action Scheduler; idempotent
  queueing in batches of 500.
- Kill switch, daily call cap, optional daily cost cap with an assumed cost,
  spend-meter integration, per-product lock.
- Built-in generic prompt, prompt-library integration, `product_copy_prompt`.
- `ModelCaller` interface, the llm-json-php reference adapter (text only),
  and the `product_copy_caller` filter.
- Image picking, same-host fetch, resize, JPEG re-encode and metadata strip
  for callers that accept images.
- HTML clean-up and flags: unverified numbers, bad fact ids, blocked
  phrases, price mentions, removed contact details, length.
- "Copy drafts" meta box, Products > Copy drafts screen with bulk accept and
  discard, Products > Copy settings with the event log.
- Accept, explicit replace, discard, undo, stale detection.
- Daily housekeeping of old draft text; uninstall that keeps accepted
  descriptions.
- WP-CLI: `generate`, `drafts`, `show`, `accept`, `discard`, `status`,
  `pause`, `resume`.

[Unreleased]: https://github.com/IndianOpinion/wc-product-copy/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/IndianOpinion/wc-product-copy/releases/tag/v0.1.0
