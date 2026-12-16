#!/bin/bash
#
# Fetch the CILogon plugins pinned in a pin file into a directory, keeping
# only the runtime parts listed for each plugin. Run during the image build;
# see container/registry/plugins.pin for the pin file format.
#
# Each plugin is downloaded from GitHub as the tarball of its pinned commit,
# without credentials. The build fails if a line is malformed, a download
# fails, the tarball is not the pinned commit, or a listed part is missing.
#
# Usage: fetch-plugins.sh PIN_FILE OUTPUT_DIR

set -euo pipefail

###########################################################################
# Echo errors to stderr and exit.
# Arguments:
#   Message, a string.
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

    # Download to a file rather than piping into tar, so a failed download
    # fails the build.
    tarball="${work}/${name}.tar.gz"
    curl -fsSL --retry 3 -o "${tarball}" "https://codeload.github.com/${repo}/tar.gz/${sha}" \
        || die "cannot download ${repo} at ${sha}"

    unpacked="${work}/${name}"
    mkdir -p "${unpacked}"
    tar -xzf "${tarball}" -C "${unpacked}"

    # GitHub names the single top-level directory after the commit it holds.
    top="${unpacked}/${repo##*/}-${sha}"
    if [[ "$(ls -A "${unpacked}" | wc -l)" -ne 1 || ! -d "${top}" ]]; then
        die "${repo} at ${sha} did not unpack to a single ${repo##*/}-${sha} directory"
    fi

    mkdir -p "${output_dir}/${name}"
    IFS=',' read -r -a part_list <<< "${parts}"
    for part in "${part_list[@]}"; do
        [[ "${part}" =~ ^[A-Za-z0-9._-]+$ && "${part}" != "." && "${part}" != ".." ]] \
            || die "${name}: bad runtime part '${part}'"
        [[ -e "${top}/${part}" ]] || die "${name}: runtime part '${part}' does not exist at ${sha}"
        cp -a "${top}/${part}" "${output_dir}/${name}/"
    done

    echo "fetch-plugins: ${name} ${repo}@${sha:0:12} (${parts})"
    fetched=$((fetched + 1))
done < "${pin_file}"

[[ ${fetched} -gt 0 ]] || die "${pin_file} pins no plugins"

# Readable by the web server, writable by no one but root.
chmod -R u=rwX,go=rX "${output_dir}"
