# SpamDam 0.03 (2002), reference only

This directory is the original SpamDam code, kept so the rewrite can be compared with it.
**Do not install or run it.** It has remotely exploitable flaws (shell injection from inbound
mail, an authentication bypass and SQL injection), and it needs PHP 4-era functions that no longer exist.

To move an existing 0.03 installation to the current version, see [docs/UPGRADING.md](../docs/UPGRADING.md).
