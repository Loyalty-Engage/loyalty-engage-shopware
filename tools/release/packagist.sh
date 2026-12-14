#!/usr/bin/env bash
set -euo pipefail

tag=${1:?Expected tag}
commit=${2:?Expected commit}
package=loyalty-engage/loyalty-shop
url="https://packagist.org/packages/$package"
client=(curl -fsS --max-time 15 -A "LoyaltyEngage-release (mailto=support@loyaltyengage.tech)")

# Prefer the Packagist GitHub hook. A safe token is an alternative, not a main API key.
if [[ -n ${PACKAGIST_USERNAME:-} || -n ${PACKAGIST_TOKEN:-} ]]; then
    : "${PACKAGIST_USERNAME:?Missing Packagist username}" "${PACKAGIST_TOKEN:?Missing Packagist safe token}"
    "${client[@]}" -H "Authorization: Bearer $PACKAGIST_USERNAME:$PACKAGIST_TOKEN" \
        -H 'Content-Type: application/json' -d "{\"repository\":\"$url\"}" \
        https://packagist.org/api/update-package | jq -e '.status == "success"'
fi

for attempt in {1..15}; do
    echo "Checking Packagist ($attempt/15)"
    if "${client[@]}" "$url.json" | jq -e --arg tag "$tag" --arg commit "$commit" \
        '(.package.versions[$tag] // .package.versions[($tag | ltrimstr("v"))]).source.reference == $commit' >/dev/null; then
        echo "$package $tag is available on Packagist at $commit"
        exit 0
    fi
    sleep 15
done
echo "::error::Packagist does not list $tag at $commit. Check package registration and GitHub sync, then re-run this job only."
exit 1
