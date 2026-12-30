# Security Policy

## Reporting a Vulnerability

Report a security problem privately. Do not open a public issue or pull request for it, and do not post it in Slack or Discussions.

1. Go to the [Security tab](https://github.com/marko-php/marko/security/advisories/new) of this repository and choose **Report a vulnerability**.
2. Say which package and version are affected, what an attacker can do, and how to reproduce it. A small code example or a failing test helps most.

You get a reply within three working days. After the report is confirmed, the fix is developed in a private advisory, released, and then published as a GitHub Security Advisory with credit to you, unless you ask not to be named.

If you are not sure whether something is a vulnerability, report it the same way.

## Supported Versions

All `marko/*` packages share one version number and are released together.

| Version | Security fixes |
|---|---|
| Newest `0.x` release | Yes |
| Older `0.x` releases | No. Upgrade to the newest release |

Before 1.0.0, a fix is released only for the newest version. Follow the [upgrade notes](https://marko.build/docs/guides/upgrading/) to get there.

From 1.0.0 on:

| Version | Bug fixes | Security fixes |
|---|---|---|
| Newest release of the current major version | Yes | Yes |
| Newest release of the previous major version | Yes | Yes |
| Newest release of the major version before that | No | Yes |
| Anything older | No | No |

A major version is released once a year, so each one gets bug fixes for about two years and security fixes for about three. For example, 1.x stops getting bug fixes when 3.0 is released, and security fixes when 4.0 is released.

A security fix can break compatibility in any release when there is no other way to close the problem. The release notes say so.

## Published Advisories

Past advisories are listed on the [Security Advisories](https://github.com/marko-php/marko/security/advisories) page.
