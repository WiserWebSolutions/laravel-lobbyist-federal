# Laravel Lobbyist Federal

Official U.S. federal legislative data drivers for Laravel Lobbyist.

| Provider name | Data |
| --- | --- |
| `congress.gov` | Bill updates, members, committees, and meetings |
| `govinfo.gov` | Bulk bill status, bill text and documents, and Senate roll calls |
| `clerk.house.gov` | House roll calls, committees, and assignments |
| `senate.gov` | Senate roll calls and committee assignments |

## Installation

```sh
composer config repositories.lobbyist-federal vcs https://github.com/WiserWebSolutions/laravel-lobbyist-federal.git
composer require wiserwebsolutions/laravel-lobbyist-federal
```

Laravel discovers the four drivers. Select a provider by name, for example `Lobbyist::provider('govinfo.gov', 'US')`.

Congress.gov accepts `CONGRESS_API_KEY` or `DATA_GOV_API_KEY`. GovInfo API requests use `GOVINFO_API_KEY` and fall back to the Congress.gov or data.gov key.

Replace the standalone GovInfo dependency with this package when upgrading. The same driver namespace, provider name, and configuration keys are available in the bundle.
