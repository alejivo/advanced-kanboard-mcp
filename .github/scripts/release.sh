#!/usr/bin/env bash
# Publish a GitHub release from master.
# Runs in GitHub Actions. DRY_RUN=1 prints the decision and stops.
set -euo pipefail

repo_root="$(git rev-parse --show-toplevel)"
cd "$repo_root"

read_version() {
  sed -n "/function getPluginVersion/,/^    }/s/.*return '\\([^']*\\)'.*/\\1/p" Plugin.php
}

latest_release_tag() {
  git tag -l | grep -E '^v[0-9]+\.[0-9]+\.[0-9]+$' | sort -V | tail -n 1 || true
}

# Exit 0 when $1 > $2. Both arguments are MAJOR.MINOR.PATCH.
version_gt() {
  [[ "$1" != "$2" && "$(printf '%s\n%s\n' "$1" "$2" | sort -V | tail -n 1)" == "$1" ]]
}

# Highest stable tag strictly older than MAJOR.MINOR.PATCH $1.
previous_for() {
  local version="$1"
  local tag ver candidate=""
  while read -r tag; do
    [[ -z "$tag" ]] && continue
    ver="${tag#v}"
    if version_gt "$version" "$ver"; then
      candidate="$tag"
    fi
  done < <(git tag -l | grep -E '^v[0-9]+\.[0-9]+\.[0-9]+$' | sort -V || true)
  printf '%s' "$candidate"
}

release_notes() {
  local version="$1"
  local previous="$2"
  local range="HEAD"
  local compare_url="https://github.com/${GITHUB_REPOSITORY}/commits/v${version}"
  if [[ -n "$previous" ]]; then
    range="${previous}..HEAD"
    compare_url="https://github.com/${GITHUB_REPOSITORY}/compare/${previous}...v${version}"
  fi
  local notes
  notes="$(
    git log "$range" --first-parent --invert-grep --grep='\[release\]' --pretty=format:'%s%x1f%b%x1e' \
      | python3 -c '
import sys
items = []
for record in sys.stdin.read().split("\x1e"):
    if not record.strip():
        continue
    subject, _, body = record.partition("\x1f")
    subject = subject.strip()
    body_lines = []
    for line in body.splitlines():
        stripped = line.strip()
        if not stripped or stripped.startswith(("Co-authored-by:", "Signed-off-by:")):
            continue
        body_lines.append(stripped)
    if subject.startswith("Merge ") and body_lines:
        chosen = body_lines[0]
    elif subject:
        chosen = subject
    else:
        continue
    if chosen.startswith("chore: release ") or "[release]" in chosen:
        continue
    items.append(chosen)
print("\n".join(f"* {item}" for item in items))
'
  )"
  if [[ -z "$notes" ]]; then
    notes="* Release ${version}."
  fi
  cat <<EOF
Install by extracting \`AdvancedModelContextProtocol/\` from \`AdvancedModelContextProtocol-${version}.zip\` into the Kanboard \`plugins/\` directory. Upgrades: remove \`plugins/ModelContextProtocol\`, then point each client at \`/?controller=AdvancedModelContextProtocolController&action=handle&plugin=AdvancedModelContextProtocol\`.

${notes}

**Full Changelog**: ${compare_url}
EOF
}

publish_release() {
  local version="$1"
  local previous
  previous="$(previous_for "$version")"
  local tag="v${version}"
  local zip="AdvancedModelContextProtocol-${version}.zip"

  make package
  if ! unzip -p "$zip" AdvancedModelContextProtocol/Plugin.php | grep -q "return '${version}';"; then
    echo "Zip ${zip} does not contain Plugin.php ${version}" >&2
    exit 1
  fi
  if ! unzip -l "$zip" | grep -q "AdvancedModelContextProtocol/LICENSE"; then
    echo "Zip ${zip} does not contain LICENSE" >&2
    exit 1
  fi

  if git rev-parse -q --verify "refs/tags/${tag}" >/dev/null; then
    local tag_commit head_commit
    tag_commit="$(git rev-list -n 1 "$tag")"
    head_commit="$(git rev-parse HEAD)"
    if [[ "$tag_commit" != "$head_commit" ]]; then
      echo "Tag ${tag} already points at ${tag_commit}, not ${head_commit}" >&2
      exit 1
    fi
  else
    git -c tag.gpgsign=false tag "$tag"
    git push origin "refs/tags/${tag}"
  fi

  if gh release view "$tag" >/dev/null 2>&1; then
    echo "GitHub release ${tag} already exists"
    mark_directory_update "$version"
    return 0
  fi

  local notes_file
  notes_file="$(mktemp)"
  release_notes "$version" "$previous" >"$notes_file"
  gh release create "$tag" "$zip" --title "$tag" --notes-file "$notes_file" --verify-tag
  mark_directory_update "$version"
}

# Tell the workflow to open a plugins.json pull request for this version.
mark_directory_update() {
  local version="$1"
  if [[ -n "${GITHUB_OUTPUT:-}" ]]; then
    printf 'published=true\n' >> "$GITHUB_OUTPUT"
    printf 'version=%s\n' "$version" >> "$GITHUB_OUTPUT"
  fi
}

# The zip is built from these paths. A push that leaves them untouched,
# such as a documentation merge, does not get a release.
plugin_archive_changed() {
  local base="$1"
  git diff --name-only "$base" HEAD -- \
    Controller Core Locale Model Plugin.php Schema Template LICENSE \
    | grep -q .
}

main() {
  if [[ "${GITHUB_ACTIONS:-}" != "true" && "${DRY_RUN:-}" != "1" ]]; then
    echo "Refusing to publish outside GitHub Actions. Set DRY_RUN=1 to preview." >&2
    exit 1
  fi

  git fetch origin master --tags --force
  if [[ "${DRY_RUN:-}" != "1" ]]; then
    git checkout -B master origin/master
  fi

  local before="${GITHUB_EVENT_BEFORE:-}"
  if [[ -n "$before" && "$before" != "0000000000000000000000000000000000000000" ]] \
    && git cat-file -e "${before}^{commit}" 2>/dev/null \
    && ! plugin_archive_changed "$before"; then
    echo "This push does not change the plugin archive; not publishing a release"
    archive_version="$(read_version)"
    if git rev-parse -q --verify "refs/tags/v${archive_version}" >/dev/null; then
      mark_directory_update "$archive_version"
      echo "Release v${archive_version} already exists; the directory pull request will be updated."
    fi
    exit 0
  fi

  local version latest latest_version
  version="$(read_version)"
  if [[ ! "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    echo "Plugin.php version must be MAJOR.MINOR.PATCH, found: ${version}" >&2
    exit 1
  fi

  latest="$(latest_release_tag)"
  latest_version="${latest#v}"

  echo "Latest tag: ${latest:-none}"
  echo "Plugin.php: ${version}"

  if [[ -n "$latest_version" && "$version" != "$latest_version" ]] && ! version_gt "$version" "$latest_version"; then
    echo "Plugin.php ${version} is behind latest tag ${latest}" >&2
    exit 1
  fi

  if [[ -n "$latest" && "$version" == "$latest_version" ]]; then
    if git merge-base --is-ancestor "$latest" HEAD \
      && [[ "$(git rev-list --count "${latest}..HEAD")" == "0" ]]; then
      if [[ "${DRY_RUN:-}" == "1" ]]; then
        echo "v${version} already points at HEAD; would publish only if the GitHub release is missing"
        exit 0
      fi
      publish_release "$version"
      exit 0
    fi
    echo "Plugin.php is still ${version}, the same as ${latest}."
    echo "Raise the version in the merged pull request to publish a new release."
    exit 0
  fi

  echo "Release:    ${version}"

  if [[ "${DRY_RUN:-}" == "1" ]]; then
    echo "DRY_RUN: would publish v${version} from master"
    exit 0
  fi

  publish_release "$version"
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
  main "$@"
fi
