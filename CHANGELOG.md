# v1.3.1 (2026-12-02)

- The release zip holds a single `container_logs/` folder (with `vendor/`), so `cv dl container_logs@<zip url>` and "install from URL" can install it. Earlier zips had the files at the top level.
- info.xml carries the release's version: the v1.3.0 zip still said 1.2.0. A release now fails if its tag and info.xml's version disagree.
- Composer installs leave out the CI files (`export-ignore`).
