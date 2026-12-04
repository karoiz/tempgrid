@README.md
@../../docs/protocol.md

# Rules for Claude (collector)

- This collector depends only on the protocol – never on other collectors or on portal internals.
- Portal URL, key `k` and sensor names live only in the local config file (git-ignored),
  never in code. Commit a `config.example.*` with placeholders.
- Send each sample right after measuring; never send backlogged samples (the portal timestamps on receipt).
- Retry at most 3× about 5 s apart, only on timeout / no response / HTTP 500. Never retry after 400 or 403.
  `OK skipped` is success.
- Request timeout 10–15 s; round temperatures to 1–2 decimals.
- Drop readings known to be wrong for this source instead of sending them.
- After changes, test by sending one sample to a `test-…` sensor name and checking for `OK`.
- `README.md` (English) is the committed version. `README-pl.md` is a local, git-ignored Polish copy
  for the maintainer: keep it in sync after changes, but never mention or link to it from English files.

# tuya-cloud specifics
- Tuya Access ID / Access Secret are secrets: only in the git-ignored local config.
- Forward each reading as soon as it arrives; never replay backlog after a reconnect.
- Runs as a systemd service: provide a unit file and keep the process resilient to cloud disconnects.
