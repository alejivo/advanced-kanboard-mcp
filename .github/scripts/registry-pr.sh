#!/usr/bin/env bash
# After a GitHub release, open or update a pull request on kanboard/website
# so plugins.json points at that zip. Kanboard does not watch GitHub releases.
# Requires GH_TOKEN (KANBOARD_WEBSITE_TOKEN) and RELEASE_VERSION.
# The token is a classic PAT with public_repo and workflow. workflow is
# required when kanboard/website has changed a file under .github/workflows
# and the fork still has to receive that commit.
# --rewrite <plugins.json> <version> <download-url> <YYYY-MM-DD> edits one file and exits.
set -euo pipefail

plugin_key="AdvancedModelContextProtocol"
upstream_repo="kanboard/website"

rewrite_plugins_json() {
  python3 - "$1" "$2" "$3" "$4" "$plugin_key" <<'PY'
import json
import re
import sys

path, version, download, updated, key = sys.argv[1:6]
text = open(path, encoding="utf-8").read()
if not text.endswith("\n"):
    text += "\n"

def replace_field(block, name, value):
    new, count = re.subn(
        rf'("{re.escape(name)}": )"(?:[^"\\]|\\.)*"',
        lambda match: match.group(1) + json.dumps(value),
        block,
        count=1,
    )
    if count != 1:
        raise SystemExit(f"plugins.json entry is missing {name}")
    return new

def entry_block(version, download, updated, trailing_comma):
    comma = "," if trailing_comma else ""
    return (
        f'    "{key}": {{\n'
        f'        "author": "alejivo",\n'
        f'        "compatible_version": ">=1.2.0",\n'
        f'        "description": "An MCP that connects autonomous agents, such as Cursor and Claude, to Kanboard. Each agent gets granular access to specific boards.",\n'
        f'        "download": {json.dumps(download)},\n'
        f'        "has_hooks": true,\n'
        f'        "has_overrides": true,\n'
        f'        "has_schema": true,\n'
        f'        "homepage": "https://github.com/alejivo/advanced-kanboard-mcp",\n'
        f'        "is_type": "plugin",\n'
        f'        "last_updated": {json.dumps(updated)},\n'
        f'        "license": "MIT",\n'
        f'        "readme": "https://github.com/alejivo/advanced-kanboard-mcp/blob/master/README.md",\n'
        f'        "remote_install": true,\n'
        f'        "title": "Advanced Model Context Protocol",\n'
        f'        "version": {json.dumps(version)}\n'
        f"    }}{comma}\n"
    )

start = text.find(f'    "{key}": {{')
if start != -1:
    close = text.find("\n    }", start)
    if close < 0:
        raise SystemExit(f"plugins.json entry {key} is unterminated")
    close_end = close + len("\n    }")
    if text.startswith(",", close_end):
        close_end += 1
    if close_end < len(text) and text[close_end] == "\n":
        close_end += 1
    block = text[start:close_end]
    current_version = re.search(r'"version": "([^"]*)"', block)
    current_download = re.search(r'"download": "([^"]*)"', block)
    if current_version and current_download and current_version.group(1) == version and current_download.group(1) == download:
        print(f"plugins.json already lists {version}")
        raise SystemExit(0)
    block = replace_field(block, "download", download)
    block = replace_field(block, "last_updated", updated)
    block = replace_field(block, "version", version)
    text = text[:start] + block + text[close_end:]
else:
    keys = list(re.finditer(r'^    "([^"]+)": \{', text, re.M))
    insert_at = None
    for match in keys:
        if match.group(1).lower() > key.lower():
            insert_at = match.start()
            break
    if insert_at is None:
        raise SystemExit("plugins.json has no following entry to insert before")
    text = text[:insert_at] + entry_block(version, download, updated, True) + text[insert_at:]
    print(f"inserted {key} {version}")

json.loads(text)
open(path, "w", encoding="utf-8").write(text)
print(f"plugins.json now lists {version}")
PY
}

if [[ "${1:-}" == "--rewrite" ]]; then
  rewrite_plugins_json "$2" "$3" "$4" "$5"
  exit 0
fi

version="${RELEASE_VERSION:?RELEASE_VERSION is required}"
if [[ ! "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
  echo "RELEASE_VERSION must be MAJOR.MINOR.PATCH, found: ${version}" >&2
  exit 1
fi
if [[ -z "${GH_TOKEN:-}" ]]; then
  echo "KANBOARD_WEBSITE_TOKEN is empty. Save a classic token with the public_repo and workflow scopes as that Actions secret." >&2
  exit 1
fi

owner="${GITHUB_REPOSITORY_OWNER:?GITHUB_REPOSITORY_OWNER is required}"
source_repo="${GITHUB_REPOSITORY:?GITHUB_REPOSITORY is required}"
fork_repo="${owner}/kanboard-website"
download="https://github.com/${source_repo}/releases/download/v${version}/${plugin_key}-${version}.zip"
updated="$(date -u +%Y-%m-%d)"
title="Update ${plugin_key} to v${version}"
pr_body() {
  cat <<EOF
## Summary
- Point the Kanboard plugin directory at ${plugin_key} ${version}.
- The download is the v${version} release archive published by the plugin release job.

## Test plan
- [ ] \`python3 scripts/validate-plugins.py\` passes
- [ ] The download URL returns \`${plugin_key}-${version}.zip\`

EOF
}

# A reused pull request keeps its first title. Later releases must replace it.
refresh_pull_request() {
  gh pr edit "$1" --repo "$upstream_repo" --title "$title" --body "$(pr_body)"
}

workdir="$(mktemp -d)"
trap 'rm -rf "$workdir"' EXIT
askpass="${workdir}/askpass"
cat > "$askpass" <<EOF
#!/bin/sh
case "\$1" in
  *Username*) printf '%s\n' 'x-access-token' ;;
  *) printf '%s\n' '${GH_TOKEN}' ;;
esac
EOF
chmod 700 "$askpass"

git clone "https://github.com/${fork_repo}.git" "$workdir/repo"
cd "$workdir/repo"
git remote add upstream "https://github.com/${upstream_repo}.git"
git fetch upstream main

# A push that carries a different .github/workflows file than the fork's
# default branch is rejected unless the token has the workflow scope.
# Fast-forward main first, then commit only plugins.json on top of it.
push_ref() {
  local spec="$1"
  shift
  local err
  if err="$(GIT_ASKPASS="$askpass" GIT_TERMINAL_PROMPT=0 git push "$@" origin "$spec" 2>&1)"; then
    printf '%s\n' "$err"
    return 0
  fi
  printf '%s\n' "$err" >&2
  if [[ "$err" == *"workflow"* ]]; then
    echo "Add the workflow scope to the classic token in KANBOARD_WEBSITE_TOKEN, then rerun this job. kanboard/website changed a file under .github/workflows, and GitHub rejects that push without the workflow scope." >&2
  fi
  return 1
}

fork_main="$(git rev-parse origin/main)"
upstream_main="$(git rev-parse upstream/main)"
if [[ "$fork_main" != "$upstream_main" ]]; then
  if git merge-base --is-ancestor "$fork_main" "$upstream_main"; then
    push_ref "${upstream_main}:refs/heads/main"
  else
    echo "${fork_repo} main has commits that are not in ${upstream_repo}. This fork is only for the plugin directory update." >&2
    exit 1
  fi
fi

# Reuse the open directory pull request for this plugin, if there is one.
pr_line="$(gh pr list --repo "$upstream_repo" --author "$owner" --state open --limit 20 \
  --json number,headRefName,title \
  --jq "first(.[] | select(.headRefName | startswith(\"registry/${plugin_key}-\")) | [.number, .headRefName] | @tsv)")"
selected_number=""
ref="registry/${plugin_key}-v${version}"
if [[ -n "$pr_line" && "$pr_line" != "null" ]]; then
  selected_number="${pr_line%%$'\t'*}"
  ref="${pr_line#*$'\t'}"
  git fetch origin "refs/heads/${ref}:refs/remotes/origin/${ref}"
fi

git checkout -B "$ref" upstream/main

rewrite_plugins_json plugins.json "$version" "$download" "$updated"
if git diff --quiet -- plugins.json; then
  if [[ -n "$selected_number" ]]; then
    refresh_pull_request "$selected_number"
    echo "Pull request #${selected_number} already lists v${version}"
  else
    echo "kanboard/website main already lists v${version}"
  fi
  exit 0
fi

python3 scripts/validate-plugins.py
git add plugins.json
git -c user.name='alejivo' -c user.email='contact@alejivo.com' -c commit.gpgsign=false \
  commit -m "$title"
if git show-ref --verify --quiet "refs/remotes/origin/${ref}"; then
  push_ref "HEAD:refs/heads/${ref}" --force-with-lease="refs/heads/${ref}:refs/remotes/origin/${ref}"
else
  push_ref "HEAD:refs/heads/${ref}"
fi

if [[ -n "$selected_number" ]]; then
  refresh_pull_request "$selected_number"
  echo "Updated https://github.com/${upstream_repo}/pull/${selected_number}"
  exit 0
fi

gh pr create --repo "$upstream_repo" --base main --head "${owner}:${ref}" --title "$title" --body "$(pr_body)"
