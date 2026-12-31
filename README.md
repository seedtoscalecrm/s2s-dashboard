# s2s-dashboard

The S2S Operations Centre: a private WordPress plugin for clients, tasks, replies and inquiries.

This repository is public. Never add client records, passwords or keys.

- `s2s-operations/` is the plugin's code.
- `s2s-operations.zip` is the file WordPress installs.
- `update.json` holds the newest version number and the SHA-256 fingerprint of the zip.

## Publishing a new version

1. Change the code and raise the version in `s2s-operations/s2s-operations.php` (in the header and in `S2S_OPS_VERSION`).
2. If a table changes, raise `s2s_db` in `includes/data.php` so existing sites are updated.
3. Zip the `s2s-operations` folder as `s2s-operations.zip`.
4. Put the new version and the zip's SHA-256 in `update.json`.
5. Push all of it to `main` in one commit.

WordPress then offers the update. The owner installs it by clicking Update. Records live in the site's database and are not touched.
