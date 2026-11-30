# Security policy

## Reporting a vulnerability

This extension is an Open Foundation of the [ShopwareCommunityProjects](https://github.com/ShopwareCommunityProjects) organisation, whose security reports are handled by Shopware. Please report vulnerabilities **privately** through Shopware's [security reporting form](https://www.shopware.com/en/contact/security-reporting/): choose the scope **Shopware 6** and start the title with `MnRecommendations (ShopwareCommunityProjects):`. The form also explains Shopware's disclosure policy and bug bounty program.

Please don't open a public issue, pull request or discussion for a vulnerability, and don't publish details before a fix is released. GitHub's private vulnerability reporting isn't used for this repository.

A vulnerability in Shopware itself, not in this extension, goes through the same form: see also [Shopware's security policy](https://github.com/shopware/shopware/security/policy).

## What to include

- The affected version of the extension and the Shopware and PHP versions.
- Where the problem is: route, storefront page, administration module, Store API call, or file and line.
- Steps to reproduce, ideally the smallest request or setup that shows it, and what an attacker gains (for example reading another customer's data, changing data without the privilege, injecting script).
- Any conditions it needs (configuration, privileges, OpenSearch, headless frontend).
- Whether and how you'd like to be credited.

Please test only against a shop you own or are allowed to test, and never access or change other people's data.

## What happens next

1. **Acknowledgement and assessment** by Shopware's security team, which evaluates the report, rates its severity and involves the extension's maintainer. The maintainer works on a best-effort basis, without a guaranteed response time.
2. **Fix:** a patch release for every supported version line (see below). Until it is released, the details stay private.
3. **Disclosure:** following Shopware's disclosure policy (on the form's page): please don't disclose the vulnerability to anyone until Shopware permits it. After the fix, a GitHub security advisory for the fixed versions (with a CVE where it applies) and a changelog entry. You are credited in both unless you prefer not to be.

## Supported versions

| Version | Security fixes |
|---|---|
| 1.x | Yes. After 2.0.0 is released, for 12 months more. |
| 0.x | No. Please update to 1.x. |

Fixes are released for the newest minor version of a supported line; update to it to receive them.
