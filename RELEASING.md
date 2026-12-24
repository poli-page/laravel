# Releasing poli-page/laravel

The package is published on [Packagist](https://packagist.org) as **`poli-page/laravel`**, the same way as [`poli-page/sdk`](https://github.com/poli-page/sdk-php). Packagist has no upload: it reads the repository, and the version comes from the git tag, so `composer.json` has no `version` field.

## Versions

`poli-page/laravel` shares its major.minor with the Poli Page API: package `0.15.x` talks to API `0.15`, passes the [API contract](https://github.com/poli-page/api-contract) `v0.15.0`, and requires `poli-page/sdk` of the same minor (`^0.15.0`, which Composer reads as `>=0.15.0 <0.16`). Patch numbers are free: a fix to the package alone is a patch, whatever the API's or the SDK's patch. A change of the API contract, a new feature, and a raise of the minimum PHP or Laravel version are each a minor. The package may skip minors when it has nothing to ship for one. The Release workflow refuses a tag whose major.minor differs from the contract version pinned in `api-contract.pin` or from the `poli-page/sdk` constraint in `composer.json` and `example-app/composer.json`.

## How a release runs

Pushing a tag `vX.Y.Z` (or a prerelease `vX.Y.Z-rc1`) starts `.github/workflows/release.yml`:

1. **test**: the whole `ci.yml` matrix on the tagged commit (Pint, PHPStan, unit tests, the API contract suite with the pinned `poli-page/api-contract`, the example-app build).
2. **Version matches tag**: `composer validate --strict`, no `version` field in `composer.json`, a `## [X.Y.Z]` section in `CHANGELOG.md`, the example app's path-repository version of `poli-page/laravel` equal to the tag, and `scripts/check-release-versions.sh`: the pinned API contract commit must carry a stable tag `vX.Y.Z` of the tag's major.minor (the `vX.Y.Z` label next to the commit is not trusted), and `poli-page/sdk` must be required as `^X.Y` of the tag's major.minor. The error names both versions.
3. **Publish to Packagist**: waits in the `packagist-release` environment until a reviewer approves, then calls Packagist's `update-package` API with the `PACKAGIST_USERNAME` and `PACKAGIST_API_TOKEN` secrets, and creates the GitHub Release with the CHANGELOG section as notes.

The approval is the publish: Packagist indexes the tag when the workflow pings it. Do not install the Packagist auto-update webhook on this repository, or the tag push alone would publish it before tests and approval. Packagist also re-crawls packages without a webhook from time to time, so approve (or delete the tag) soon after the checks finish.

The dist archive leaves out every `export-ignore` path in `.gitattributes` (tests, the example app, CI and tooling files). Check what ships with:

```bash
git archive HEAD | tar -t
```

## One-time setup (before the first release)

`poli-page/laravel` was free on Packagist on 2026-10-30 (the `poli-page` vendor held only `poli-page/sdk`).

1. On packagist.org, signed in as the account that maintains `poli-page/sdk`, open <https://packagist.org/packages/submit> and submit `https://github.com/poli-page/laravel`. Do it **before** pushing the first tag: Packagist then lists only the `dev-*` branches, and `0.13.0` appears when the release workflow pings it.
2. Leave the package without the GitHub auto-update hook (Packagist shows a "not auto-updated" notice; that is intended). If the Packagist account syncs GitHub repositories automatically, turn that off for this repository.
3. In GitHub, `poli-page/laravel` → Settings → Environments → **New environment** `packagist-release`:
   - Required reviewers: the release owner(s).
   - Deployment branches and tags: **Selected branches and tags**, add the tag rule `v*`.
4. In that environment, add two secrets. They hold the same values as the `PACKAGIST_USERNAME` and `PACKAGIST_API_TOKEN` repository secrets of `poli-page/sdk-php`; GitHub never shows a secret's value, so enter them again from Packagist:
   - `PACKAGIST_USERNAME`: the Packagist username of that account.
   - `PACKAGIST_API_TOKEN`: its **safe** API token from <https://packagist.org/profile/> (the `update-package` endpoint accepts it).

## Each release

1. On a branch off `main`:
   - Move `[Unreleased]` in `CHANGELOG.md` to `## [X.Y.Z] - YYYY-MM-DD`, leave an empty `## [Unreleased]` above it, and update the compare links at the bottom.
   - Set the example app's version of the package to `X.Y.Z`: `repositories[0].options.versions["poli-page/laravel"]` in `example-app/composer.json`, and `version` in `example-app/public/demo-manifest.json` (a test fails when they differ).
   - Update the compatibility table in `README.md` when the minor version or the supported Laravel/PHP versions change.
   - While `composer.json` and `example-app/composer.json` require a `dev-main#<sha>` commit of the SDK (the one in `sdk.pin`), no tag passes the workflow: wait for the SDK's `X.Y` release, require `poli-page/sdk` `^X.Y.0` in both and remove the `sdk-php` `vcs` repository from both. `tests/Unit/SdkPinTest.php` then skips its comparisons of the installed SDK with `sdk.pin` and `api-contract.pin`.
   - For a new minor `X.Y`: require `poli-page/sdk` `^X.Y.0` in `composer.json` and `example-app/composer.json`, pin the API contract's `vX.Y.Z` commit in `api-contract.pin`, and check both with `./scripts/check-release-versions.sh X.Y.Z` (it needs `jq` and network access to list the contract's tags).
2. Open a PR, wait for CI to be green, merge it.
3. Tag the merge commit on `main` and push the tag:

   ```bash
   git switch main && git pull
   git tag -a vX.Y.Z -m "vX.Y.Z"
   git push origin vX.Y.Z
   ```

4. In the Actions tab, wait for **test** and **Version matches tag** to pass, then approve the `packagist-release` deployment.
5. Check <https://packagist.org/packages/poli-page/laravel> lists `X.Y.Z`, and that `composer require poli-page/laravel:^X.Y` installs it in an empty project.

A failed check before the approval publishes nothing: fix it on `main`, delete the tag (`git push --delete origin vX.Y.Z && git tag -d vX.Y.Z`) and tag again. Once Packagist has indexed a version, never move its tag; release a new patch version instead.
