# Laravel Lobbyist Federal

U.S. federal legislative data drivers for Laravel Lobbyist.

| Provider name | Data |
| --- | --- |
| `congress.gov` | Bill updates, members, committees, and meetings |
| `govinfo.gov` | Bulk bill status, bill text and documents, and Senate roll calls |
| `clerk.house.gov` | House roll calls, committees, and assignments |
| `senate.gov` | Senate roll calls and committee assignments |
| `congress-press` | Selected public House and Senate Dear Colleague letters from a third-party archive |

## Installation

```sh
composer config repositories.lobbyist-federal vcs https://github.com/WiserWebSolutions/laravel-lobbyist-federal.git
composer require wiserwebsolutions/laravel-lobbyist-federal
```

Laravel discovers the drivers. Select a provider by name, for example `Lobbyist::provider('govinfo.gov', 'US')`.

Congress.gov accepts `CONGRESS_API_KEY` or `DATA_GOV_API_KEY`. GovInfo API requests use `GOVINFO_API_KEY` and fall back to the Congress.gov or data.gov key.

Replace the standalone GovInfo dependency with this package when upgrading. The same driver namespace, provider name, and configuration keys are available in the bundle.

## Public Dear Colleague letters

Select `Lobbyist::provider('congress-press', 'US')` explicitly. Call `legislativeMemos(116, Chamber::House, $from, $to)` or use `Chamber::Senate`. Supply inclusive Carbon publication dates within the requested Congress. January 3 belongs to the incoming Congress for date-only records.

The driver reads monthly member files from [Congress Press by Derek Willis](https://github.com/dwillis/congress-press) ([MIT license](https://github.com/dwillis/congress-press/blob/main/LICENSE)). It looks for a letter salutation and language requesting legislative cosponsorship. Coverage is partial and matching is heuristic. Internal mail, PDF-only letters, committee files and unpublished letters fall outside this search.

The publishing website determines the chamber. The publisher's Bioguide ID, when available, is distinct from the author's identity. The publication date appears on `$memo->document->publishedAt`. Circulation dates, signatories and bill links remain unverified. Duplicate URLs are suppressed within a query, but separate offices can publish the same letter under different URLs. Only checkpoint a date window after consuming its entire stream successfully.
