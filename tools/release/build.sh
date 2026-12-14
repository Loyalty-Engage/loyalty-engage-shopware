#!/usr/bin/env bash
set -euo pipefail

shopware=${1:?Specify the Shopware version}
modules=${2:?Specify an absolute node_modules directory containing jsdom}
case "$shopware" in
    6.5.3.0) series=6.5 ;;
    6.7.16.0) series=6.7 ;;
    *) echo "Unsupported build target: $shopware" >&2; exit 1 ;;
esac
version=$(git show HEAD:composer.json | jq -er '.version | select(test("^[0-9]+[.][0-9]+[.][0-9]+$"))')
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
plugin="$work/LoyaltyEngage"
mkdir -p "$plugin/.config"
files=(composer.json LICENSE README.md src)
if git cat-file -e "HEAD:RELEASE-NOTES-$version.md" 2>/dev/null; then
    files+=("RELEASE-NOTES-$version.md")
fi
git archive HEAD -- "${files[@]}" | tar -x -C "$plugin"
printf "build:\n  shopwareVersionConstraint: '%s'\n" "$shopware" > "$plugin/.config/shopware-extension.yml"
shopware-cli extension build "$plugin"
resources="$plugin/src/Resources"
store="$resources/app/storefront/dist/storefront/js"
admin="$resources/public/administration"
if [[ $series == 6.7 ]]; then
    test -s "$store/loyalty-engage/loyalty-engage.js"
    cp tools/release/legacy-loyaltycart.js "$store/loyalty-engage/loyaltycart.js"
    entry=$(jq -er '.entryPoints["loyalty-engage"].js[0]' "$admin/.vite/entrypoints.json")
    test -s "$admin/assets/${entry##*/}"
    test -s "$admin/.vite/manifest.json"
else
    test -s "$store/loyalty-engage.js"
    test -s "$admin/js/loyalty-engage.js"
fi

out="$PWD/staging-artifacts/ci"
mkdir -p "$out"
name="LoyaltyEngage-$version-Shopware-$series.zip"
(
    cd "$work"
    zip -Xqr "$name" LoyaltyEngage -x '*/.config/*' '*/node_modules/*' '*/.tmp/*' '*/.cache/*' '*.map' '*/package-lock.json'
    unzip -q "$name" -d check
)
node tests/tracking-regression.cjs "$modules" "$work/check/LoyaltyEngage"
mv "$work/$name" "$out/$name"
