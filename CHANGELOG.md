# Changelog

## 2027.0 (unreleased)

Complete rewrite of SpamDam 0.03 (2002) for Postfix, Apache 2.4, PHP 8 and MySQL/MariaDB.
See [README](README.md#what-changed-from-003) for the full comparison.

**Upgrade note:** coming from 0.03, follow [docs/UPGRADING.md](docs/UPGRADING.md#from-spamdam-003-2002).
The mail system changes from sendmail to Postfix, and address expiry is now enforced.
