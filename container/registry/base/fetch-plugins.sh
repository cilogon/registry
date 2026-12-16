#!/bin/bash
#
# Fetch the CILogon plugins pinned in a pin file into a directory, keeping
# only the runtime parts listed for each plugin. Run during the image build;
# see container/registry/plugins.pin for the pin file format.
#
# Each plugin's source branch is cloned from GitHub without credentials, and
# the listed parts are exported from the pinned commit. The build fails if a
# line is malformed, the clone fails, the commit is not on the source branch,
# or a listed part is missing at that commit.
#
# Usage: fetch-plugins.sh PIN_FILE OUTPUT_DIR

set -euo pipefail

# Every pinned commit must be on this branch of its repository. GitHub serves
# commits that exist only in a fork through the parent repository's URL, so
# a commit is trusted only when it is reachable from this branch.
source_branch="registry-5"

###########################################################################
# Echo errors to stderr and exit with status 1.
# Globals:
#   None
# Arguments:
#   Message, a string.
# Outputs:
#   Writes the message to stderr.
###########################################################################
function die() {
    echo "fetch-plugins: $*" >&2
    exit 1
}

pin_file="${1:?usage: fetch-plugins.sh PIN_FILE OUTPUT_DIR}"
output_dir="${2:?usage: fetch-plugins.sh PIN_FILE OUTPUT_DIR}"

work="$(mktemp -d)"
trap 'rm -rf "${work}"' EXIT

mkdir -p "${output_dir}"
fetched=0
line_no=0

while IFS= read -r line || [[ -n "${line}" ]]; do
    line_no=$((line_no + 1))
    [[ -z "${line//[[:space:]]/}" || "${line}" =~ ^[[:space:]]*# ]] && continue

    read -r name repo sha parts extra <<< "${line}"
    if [[ -n "${extra:-}" || -z "${parts:-}" ]]; then
        die "line ${line_no}: expected four fields: name, owner/repo, SHA, runtime parts"
    fi
    [[ "${name}" =~ ^[A-Za-z0-9]+$ ]] || die "line ${line_no}: bad plugin name '${name}'"
    [[ "${repo}" =~ ^[A-Za-z0-9._-]+/[A-Za-z0-9._-]+$ ]] || die "line ${line_no}: bad repository '${repo}'"
    [[ "${sha}" =~ ^[0-9a-f]{40}$ ]] || die "line ${line_no}: '${sha}' is not a full 40-character commit SHA"
    [[ ! -e "${output_dir}/${name}" ]] || die "line ${line_no}: ${name} is pinned twice"

    clone="${work}/${name}.git"
    git clone --quiet --bare --single-branch --branch "${source_branch}" --filter=blob:none \
        "https://github.com/${repo}.git" "${clone}" \
        || die "cannot clone ${repo} branch ${source_branch}"
    git -C "${clone}" merge-base --is-ancestor "${sha}" "refs/heads/${source_branch}" 2> /dev/null \
        || die "${name}: commit ${sha} is not on ${repo} branch ${source_branch}"

    IFS=',' read -r -a part_list <<< "${parts}"
    for part in "${part_list[@]}"; do
        [[ "${part}" =~ ^[A-Za-z0-9._-]+$ && "${part}" != "." && "${part}" != ".." ]] \
            || die "${name}: bad runtime part '${part}'"
        git -C "${clone}" cat-file -e "${sha}:${part}" 2> /dev/null \
            || die "${name}: runtime part '${part}' does not exist at ${sha}"
    done

    mkdir -p "${output_dir}/${name}"
    git -C "${clone}" archive --format=tar "${sha}" -- "${part_list[@]}" \
        | tar -x -C "${output_dir}/${name}"

    echo "fetch-plugins: ${name} ${repo}@${sha:0:12} (${parts})"
    fetched=$((fetched + 1))
done < "${pin_file}"

[[ ${fetched} -gt 0 ]] || die "${pin_file} pins no plugins"

chmod -R u=rwX,go=rX "${output_dir}"
