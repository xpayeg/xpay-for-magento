# Contributing

Thank you for helping improve XPay for Magento.

## Bug reports

Before opening an issue:

1. Update to the latest module and Magento versions.
2. Check the [troubleshooting guide](troubleshooting.md).
3. Reproduce the problem with other checkout customizations disabled when possible.
4. Turn on XPay diagnostic logging and note the relevant Magento order number.

Include the module, Magento, and PHP versions; whether the store runs Magento Open Source or Adobe Commerce; the checkout in use (Magento's own or a third-party one); clear reproduction steps; and the expected and actual result.

Never post API keys, webhook secrets, card details, personal data, or unredacted logs. The module's XPay log is redacted before it is written, but review it before attaching it.

## Feature requests

Open an issue describing the merchant problem, the expected behavior, and why existing settings do not solve it.

## Pull requests

This public repository is the release mirror for XPay for Magento. Development happens in XPay's private development repository, so unsolicited pull requests cannot be merged directly. Open an issue first. Accepted fixes may be applied to the development repository and credited in the release notes.

## Security issues

Follow [SECURITY.md](SECURITY.md). Do not disclose vulnerabilities in issues or pull requests.
