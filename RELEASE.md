# Loyalty Engage releases

## One-time Packagist setup

1. Sign in to [Packagist](https://packagist.org/packages/submit) using a company-managed account with access to the GitHub organization. Submit `https://github.com/Loyalty-Engage/loyalty-engage-shopware` once. The package name is `loyalty-engage/loyalty-shop`.
2. Enable the [GitHub hook](https://packagist.org/about#how-to-update-packages) and check that automatic updates are enabled. No credentials in Actions are needed with the hook.
3. Alternatively, configure the GitHub Actions variable `PACKAGIST_USERNAME` and repository secret `PACKAGIST_TOKEN` (the **safe update token**, not the main API token). The workflow then explicitly requests an update via the [Packagist API](https://packagist.org/apidoc). Never commit tokens.
4. Verify `composer show --all loyalty-engage/loyalty-shop` from outside this repository, without a VCS override. Review historical tags: Packagist also imports older versions. Use 2.7.4 or newer for new installations.

## Release a patch

- Update the explicit Shopware version in `composer.json` and add `RELEASE-NOTES-X.Y.Z.md` in a PR. Keep the existing package name. Run the plugin integration tests for affected features on both Shopware versions.
- The PR workflow checks Composer metadata and PHP syntax, builds both ZIPs with Shopware CLI, checks compiled assets and runs tracking regression tests against the extracted packages. Verify installation and upgrades on staging using the PR artifacts. The 6.7 ZIP includes a non-executable replacement for the legacy 2.7.1 tracking entry point.
- After approval, merge to main. From a clean up-to-date main checkout, tag the exact approved commit **only after tests pass**:

```bash
git switch main
git pull --ff-only origin main
version=$(jq -er .version composer.json)
git tag -a "v$version" -m "Loyalty Engage $version"
git push origin "refs/tags/v$version"
```

A tag is public immediately. Packagist indexes Git tags independently of the ZIP jobs, not GitHub release assets. Never move a published tag. Composer users must build both the administration and storefront as explained in [INSTALLATION.md](INSTALLATION.md).

The tag workflow checks that the commit is on main and the tag matches the package version. After both builds pass it creates a [GitHub release](https://github.com/Loyalty-Engage/loyalty-engage-shopware/releases) with the 6.5 and 6.7 ZIPs and SHA256SUMS. The last job checks that Packagist points to the same commit.

If only the Packagist job fails, fix the account/hook configuration and re-run only that job. Do not republish the ZIPs or recreate the tag. A pre-existing release is never overwritten. Check downloaded files with `sha256sum -c SHA256SUMS`.

## Local packaging

Use a clean checkout, Shopware CLI 0.22.1, PHP, Composer, jq, zip, unzip, Node and jsdom 24.1.3. Run from the repository root with Node 18.17.1 for 6.5 or Node 22 for 6.7:

```bash
bash tools/release/build.sh 6.5.3.0 /absolute/path/to/node_modules
bash tools/release/build.sh 6.7.16.0 /absolute/path/to/node_modules
```

The build packages committed files from HEAD, never local uncommitted changes. Output: `staging-artifacts/ci/`.
