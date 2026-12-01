# Tests before merging into main (GitLab CI)

`.gitlab-ci.yml` runs on every merge request in GitLab (not on plain pushes, and not again on main after the merge):

1. **build**: `npm ci && npm run build` (the Vue pages) and a syntax check of the collector worker.
2. **test**: all PHPUnit tests (`php artisan test`) on PHP 8.4 with a PostgreSQL 16 database, using the built pages.

The pipeline takes a few minutes. Locally the same tests run with `php artisan test`.

## vendor/ is in git

The PHP packages (`vendor/`) are committed, so the server needs no Composer: `deploy.sh` only pulls and runs
`php artisan package:discover`. CI tests the committed `vendor/` as it is and fails if it does not match
`composer.lock`. So whenever packages change:

```bash
composer require some/package        # or: composer update ...
composer install                     # with dev packages, as CI and the tests expect
git add composer.json composer.lock vendor
git ls-files --others --ignored --exclude-standard vendor   # must print nothing (no vendor file hidden by .gitignore)
git commit -m "Update packages"
```

Keep `.gitignore` rules for folders anchored with a leading `/` (e.g. `/data/`): an unanchored `data/` also matches
folders inside vendor packages and silently leaves those files out of the commit.

## node_modules: offline from .npm-cache/

`npm ci` (root and `collector-worker/`) installs from `.npm-cache/` in git, without internet (`.npmrc`: `cache`,
`offline=true`). CI's build runs the same `npm ci`, so it fails if a package changed but the cache was not updated.
When adding or updating a JavaScript package (needs internet once):

```bash
npm install some-package --offline=false            # also stores it in .npm-cache/
(cd collector-worker && npm install some-package --offline=false)
node deploy/npm-cache-platforms.cjs                 # native binaries for the ARM64 server (and x86_64 PCs/CI)
git add package.json package-lock.json .npm-cache   # (collector-worker/package*.json too)
```

The server is **Linux ARM64**. npm only downloads the native binaries (rolldown, Tailwind oxide, lightningcss) for
the machine it runs on, and an offline `npm ci` silently skips missing ones; the build then fails with
"Cannot find native binding". `deploy/npm-cache-platforms.cjs` adds them for both platforms.

## GitLab settings (once, in the GitLab project `sk_hossain/gmaps-scraper`)

1. **Settings → Merge requests → Merge checks**: tick **"Pipelines must succeed"**. Save.
   A merge request into main can then only be merged when the build and all tests passed.
2. **Settings → Repository → Protected branches → main**:
   **Allowed to merge: Maintainers**, **Allowed to push and merge: No one**.
   Without this, someone could push straight to main and skip the tests.
3. **CI/CD minutes**: GitLab.com runs pipelines only after the account is verified (phone or card) on the first run;
   GitLab shows a banner if that is needed.

## Day-to-day

- Work on `dev` (or a feature branch), push to GitHub as usual. The GitHub workflow copies it to GitLab. Tests run
  when a merge request is opened or updated (or by hand: Build → Pipelines → Run pipeline).
- To release: in GitLab, open a **merge request `dev` → `main`**. When the pipeline is green, Merge.

## The GitHub → GitLab mirror and main

The mirror (`.github/workflows/mirror-to-gitlab.yml`) copies every GitHub branch to GitLab. Once main is protected in
GitLab, **do not push main on GitHub**: GitLab refuses it (the mirror run fails) because main only changes through
merge requests. After a merge in GitLab, bring GitHub's main up to date:

```bash
git remote add gitlab git@gitlab.com:sk_hossain/gmaps-scraper.git   # once
git fetch gitlab main
git push origin gitlab/main:main
```

(The mirror then pushes the same commit back to GitLab, which changes nothing.)
