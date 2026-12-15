Changelog
=========

1.0.0 (Unreleased)
------------------
- Enh: `GET /api/v1/site-setup-advisor`, `/space/<id>` and `/group/<id>` answer how the site is set up: access, modules and permissions per role with where each state comes from, and the page on which it is changed
- Enh: Only the settings that decide access are answered, by name; the caller's token is known to the site by its SHA-256 alone
- Enh: Several tokens, each with the name of whoever it was given to
