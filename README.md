# World Mysticism Atlas — Recovery Edition

**Published version:** 0.1.1 · **Languages:** English / Turkish

This is a new, source-aware index built around recovered archival HTML. The originals remain under `archive/originals/`; this release does not rewrite the user's source files in `~/github/master/v3/html3jpgs/`.

## What is in this release

- A searchable 12-entry index, broad regional orientation map, English/Turkish interface, and archive links.
- A clear distinction between documented historical connections and interpretive thematic comparisons. No cross-tradition relation is asserted in v0.1.1; the recovered parallel headings are retained as research prompts pending source review.
- A plural treatment of Indigenous and shamanic categories. The map does not assign Native Nations a single point, and no sacred or community-specific teaching is generalized as universal.
- 19 preserved source HTML files, including the requested 00002752, 00002753, 00002767–00002773, both portal editions, and companion works referenced by those portals.
- Repaired relative links in the copied portal pages. The source archive on the MacBook remains unchanged.

## Preview

Open `index.html` in a browser. For browsers that restrict local JSON reads, serve this directory with any static file server.

## Membership implementation draft

`membership.html` adds a bilingual tier comparison and signup funnel. `api/index.php` provides PHP sessions, SQLite accounts, CSRF-protected account actions, hashed passwords, base member roles, separately granted editor/admin roles, and server-enforced plan gates for private saved paths and researcher collections.

The membership backend is not live yet. The public site must run on HTTPS with PHP 8.1+ and `pdo_sqlite` enabled. The API stores its database and generated app key in `~/atlas-private/`, outside `public_html/`; keep that directory private and backed up. The API denies non-HTTPS account requests outside localhost. Create accounts through the membership page. Grant editorial roles only over SSH after an account exists:

```sh
php api/cli.php assign-role account@example.com admin
php api/cli.php assign-role account@example.com editor
php api/cli.php revoke-role account@example.com editor
```

There is no checkout, subscription activation, email verification, password reset, email marketing, or public admin screen in this draft. Stripe is only a placeholder; plan selection records interest and never grants a paid entitlement. Member and Researcher features remain locked until a verified billing integration is added. Do not collect card details or present prices until checkout, cancellation, and privacy handling are configured.

## Release notes

See [CHANGELOG.md](CHANGELOG.md). The archive manifest is `data/archives.json`; index records are in `data/traditions.json`.

## Research rule for later releases

Add a documented relation only with attributable evidence and a stated boundary. Keep resemblance labels separate from historical contact. Use Nation/community names and community-authored sources when available; leave an entry unassessed when sources are not sufficient.
