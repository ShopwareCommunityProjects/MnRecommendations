# Security policy

## Reporting a vulnerability

Please report vulnerabilities **privately** through GitHub's private vulnerability reporting: open the repository's [Security tab](https://github.com/ShopwareCommunityProjects/MnRecommendations/security) and choose **Report a vulnerability** ([direct link](https://github.com/ShopwareCommunityProjects/MnRecommendations/security/advisories/new)). Only the maintainers see the report.

Please don't open a public issue, pull request or discussion for a vulnerability, and don't publish details before a fix is released.

A vulnerability in Shopware itself, not in this extension, belongs to Shopware: see [Shopware's security policy](https://github.com/shopware/shopware/security/policy).

## What to include

- The affected version of the extension and the Shopware and PHP versions.
- Where the problem is: route, storefront page, administration module, Store API call, or file and line.
- Steps to reproduce, ideally the smallest request or setup that shows it, and what an attacker gains (for example reading another customer's data, changing data without the privilege, injecting script).
- Any conditions it needs (configuration, privileges, OpenSearch, headless frontend).
- Whether and how you'd like to be credited.

Please test only against a shop you own or are allowed to test, and never access or change other people's data.

## What happens next

1. **Acknowledgement** of the report, on a best-effort basis: this is a project maintained in spare time, without a guaranteed response time.
2. **Assessment:** we confirm the problem (or explain why we don't consider it a vulnerability) and agree with you on the details in the private advisory.
3. **Fix:** a patch release for every supported version line (see below). Until it is released, the details stay private.
4. **Disclosure:** a GitHub security advisory for the fixed versions (with a CVE where it applies) and a changelog entry. You are credited in both unless you prefer not to be.

## Supported versions

| Version | Security fixes |
|---|---|
| 1.x | Yes. After 2.0.0 is released, for 12 months more. |
| 0.x | No. Please update to 1.x. |

Fixes are released for the newest minor version of a supported line; update to it to receive them.
