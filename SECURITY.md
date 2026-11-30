# Security policy

## A foundation, not a supported product

This extension is an Open Foundation of the [ShopwareCommunityProjects](https://github.com/ShopwareCommunityProjects) organisation: a foundation to build on, not a production-ready, supported product. Check it like your own code before you use it in a shop, and keep it up to date.

## Reporting a vulnerability

You can report a vulnerability **privately** through Shopware's [security reporting form](https://www.shopware.com/en/contact/security-reporting/). We suggest the scope **Shopware 6** and a title starting with `MnRecommendations (ShopwareCommunityProjects):`. The form's page also describes Shopware's disclosure policy.

There is **no guarantee** that a report is assessed, answered or fixed, and no timeline. Any fix is made by the maintainer on a best-effort basis.

Please don't open a public issue, pull request or discussion for a vulnerability, and don't publish details before a fix is released. GitHub's private vulnerability reporting isn't used for this repository.

A vulnerability in Shopware itself, not in this extension, goes to Shopware through the same form: see also [Shopware's security policy](https://github.com/shopware/shopware/security/policy).

## What to include

- The affected version of the extension and the Shopware and PHP versions.
- Where the problem is: route, storefront page, administration module, Store API call, or file and line.
- Steps to reproduce, ideally the smallest request or setup that shows it, and what an attacker gains (for example reading another customer's data, changing data without the privilege, injecting script).
- Any conditions it needs (configuration, privileges, OpenSearch, headless frontend).
- Whether and how you'd like to be credited.

Please test only against a shop you own or are allowed to test, and never access or change other people's data.

## What may happen next

Nothing below is promised. If a report is confirmed and the maintainer fixes it:

- the fix is released as a patch release for the supported version lines (see below);
- a changelog entry, and where it fits a GitHub security advisory, describes the fixed versions; you are credited unless you prefer not to be.

Until a fix is released, please keep the details private.

## Supported versions

| Version | Security fixes (best effort, no guarantee) |
|---|---|
| 1.x | Yes. After 2.0.0 is released, for 12 months more. |
| 0.x | No. Please update to 1.x. |

Fixes, if any, are released for the newest minor version of a supported line; update to it to receive them.
