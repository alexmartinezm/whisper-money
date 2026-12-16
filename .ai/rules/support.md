---
paths:
  - '{config/banking.php,app/Support/BankLogo.php}'
---

# Support

## Bank logos: every logo that comes from outside goes through BankLogo, and logo_hosts stays upstream's list
A logo URL that comes from a provider's response, a connection or a request is stored only through `App\Support\BankLogo` (the fixed `bankLogo()` of an API-key controller is code, and `OpenBankingConnectController` writes it as it is), which accepts a file under `/images/banks/logos/`, an upload on this app's public disk (`banks/logos/`, following `APP_URL`) or an https URL on a host of `banking.logo_hosts`. `banks:check-logos` clears a stored logo outside that list without requesting it. A new place that writes `banks.logo` goes through it too. `config/banking.php` is the fork's file (`beta_banks`): a sync adds keys to it and never replaces it. `logo_hosts` stays as upstream writes it, upstream's own domain included, because the `bankLogo()` of three API-key providers (Binance, Bitpanda, Coinbase) is a fixed URL served from there; Indexa Capital, Interactive Brokers and Kraken return a file under `/images/banks/logos/`, and Wise passes no logo.
