#!/bin/bash
#
# Check that a COmanage Registry image carries exactly the CILogon plugins
# pinned in container/registry/plugins.pin.
#
# For each pinned plugin the check confirms the commit is on the plugin's
# source branch in the named GitHub repository, downloads that commit,
# keeps only the listed runtime parts, and compares the result with what the
# image holds under local/plugins. The comparison runs both ways, so a file
# missing from the image, a file the image should not have, and a changed
# file all fail. It also checks the files each plugin cannot run without,
# that the plugin files are owned by root and not writable by others, and
# that the image's copy of the pin file matches this one.
#
# The image is inspected without starting Registry.
#
# Usage: container/registry/check-plugins.sh IMAGE [PIN_FILE]
#
#   IMAGE     image to check, for example comanage-registry-base:<label>-1
#   PIN_FILE  pin file to check against (default: the one next to this script)
#
# Exits 0 and prints one summary line when the image matches.

set -euo pipefail

registry_dir="/srv/comanage-registry"
source_branch="registry-5"

# Files each plugin needs at runtime, beyond config/plugin.json, which every
# Registry plugin needs.
declare -A required_files=(
    [Oa4mpClient]="cfg_contract.json"
    [DynamoProvisioner]="vendor/autoload.php"
)

failures=0

###########################################################################
# Record a check failure without stopping, so one run reports them all.
# Arguments:
#   Message, a string.
###########################################################################
function fail() {
    echo "FAIL: $*" >&2
    failures=$((failures + 1))
}

###########################################################################
# Echo errors to stderr and exit.
# Arguments:
#   Message, a string.
###########################################################################
function die() {
    echo "ERROR: $*" >&2
    exit 2
}

image="${1:-}"
pin_file="${2:-$(dirname "${BASH_SOURCE[0]}")/plugins.pin}"

[[ -n "${image}" ]] || die "usage: $0 IMAGE [PIN_FILE]"
[[ -r "${pin_file}" ]] || die "cannot read pin file ${pin_file}"
docker image inspect "${image}" > /dev/null 2>&1 || die "image ${image} not found"

work="$(mktemp -d)"
container=""
cleanup() {
    [[ -n "${container}" ]] && docker rm -f "${container}" > /dev/null 2>&1 || true
    rm -rf "${work}"
}
trap cleanup EXIT

mkdir -p "${work}/expected" "${work}/downloads" "${work}/actual"

# Read and validate the pin file.
names=()
summary=()
line_no=0
while IFS= read -r line || [[ -n "${line}" ]]; do
    line_no=$((line_no + 1))
    [[ -z "${line//[[:space:]]/}" || "${line}" =~ ^[[:space:]]*# ]] && continue

    read -r name repo sha parts extra <<< "${line}"
    if [[ -n "${extra:-}" || -z "${parts:-}" ]]; then
        die "${pin_file}:${line_no}: expected four fields: name, owner/repo, SHA, runtime parts"
    fi
    [[ "${name}" =~ ^[A-Za-z0-9]+$ ]] || die "${pin_file}:${line_no}: bad plugin name '${name}'"
    [[ "${repo}" =~ ^[A-Za-z0-9._-]+/[A-Za-z0-9._-]+$ ]] || die "${pin_file}:${line_no}: bad repository '${repo}'"
    [[ "${sha}" =~ ^[0-9a-f]{40}$ ]] || die "${pin_file}:${line_no}: '${sha}' is not a full 40-character commit SHA"

    # The commit must be on the source branch of this repository. GitHub
    # serves commits that exist only in a fork through the parent
    # repository's URL, so a SHA alone does not prove where it came from.
    status="$(curl -fsSL "https://api.github.com/repos/${repo}/compare/${sha}...${source_branch}" \
        | jq -r '.status')" || die "cannot compare ${sha} with ${source_branch} in ${repo}"
    case "${status}" in
        ahead|identical) ;;
        *) fail "${name}: commit ${sha} is not on ${repo} branch ${source_branch} (compare status: ${status})" ;;
    esac

    # Download the pinned commit and keep only its runtime parts.
    tarball="${work}/downloads/${name}.tar.gz"
    curl -fsSL -o "${tarball}" "https://codeload.github.com/${repo}/tar.gz/${sha}" \
        || die "cannot download ${repo} at ${sha}"
    mkdir -p "${work}/downloads/${name}"
    tar -xzf "${tarball}" -C "${work}/downloads/${name}"
    top="${work}/downloads/${name}/${repo##*/}-${sha}"
    [[ -d "${top}" ]] || die "${repo} at ${sha} did not unpack to ${repo##*/}-${sha}"

    mkdir -p "${work}/expected/${name}"
    IFS=',' read -r -a part_list <<< "${parts}"
    for part in "${part_list[@]}"; do
        [[ -e "${top}/${part}" ]] || die "${name}: runtime part '${part}' does not exist at ${sha}"
        cp -a "${top}/${part}" "${work}/expected/${name}/"
    done

    names+=("${name}")
    summary+=("${name}@${sha:0:7}")
done < "${pin_file}"

[[ ${#names[@]} -gt 0 ]] || die "${pin_file} pins no plugins"

# Both plugins must be pinned; a pin file that drops one would otherwise
# produce an image that matches its own pin.
for required in "${!required_files[@]}"; do
    [[ " ${names[*]} " == *" ${required} "* ]] || fail "${required} is not pinned in ${pin_file}"
done

# Copy the plugins and the pin file out of the image without starting it.
container="$(docker create "${image}")"
if ! docker cp "${container}:${registry_dir}/local/plugins/." "${work}/actual/" 2> /dev/null; then
    fail "image has no ${registry_dir}/local/plugins"
fi
if ! docker cp "${container}:${registry_dir}/plugins.pin" "${work}/image.pin" 2> /dev/null; then
    fail "image has no ${registry_dir}/plugins.pin"
elif ! cmp -s "${pin_file}" "${work}/image.pin"; then
    fail "the image's ${registry_dir}/plugins.pin differs from ${pin_file}"
fi

# Compare the trees both ways: nothing missing, nothing extra, nothing changed.
diff_status=0
diff -r --no-dereference "${work}/expected" "${work}/actual" > "${work}/diff.txt" 2>&1 || diff_status=$?
if [[ ${diff_status} -gt 1 ]]; then
    fail "could not compare the plugin trees: $(head -1 "${work}/diff.txt")"
elif [[ ${diff_status} -eq 1 ]]; then
    while IFS= read -r difference; do
        fail "${difference}"
    done < <(sed -e "s|${work}/expected|pinned|g" -e "s|${work}/actual|image|g" "${work}/diff.txt" | head -50)
fi

for name in "${names[@]}"; do
    for file in config/plugin.json ${required_files[${name}]:-}; do
        [[ -f "${work}/actual/${name}/${file}" ]] || fail "${name}: image lacks required file ${file}"
    done
done

# Plugin files are owned by root and writable by nobody else.
if [[ -n "$(ls -A "${work}/actual")" ]]; then
    if docker cp "${container}:${registry_dir}/local/plugins" - > "${work}/plugins.tar" \
        && tar -tv --numeric-owner -f "${work}/plugins.tar" > "${work}/listing.txt"; then
        while read -r mode owner _ _ _ path; do
            [[ "${owner}" == "0/0" ]] || fail "${path} is owned by ${owner}, not root"
            # A symbolic link's own mode is always rwxrwxrwx; its target is checked.
            [[ "${mode:0:1}" == "l" || ( "${mode:5:1}" != "w" && "${mode:8:1}" != "w" ) ]] \
                || fail "${path} is writable by group or others (${mode})"
        done < "${work}/listing.txt"
    else
        fail "could not list the image's plugin files to check their ownership"
    fi
fi

if [[ ${failures} -gt 0 ]]; then
    echo "check-plugins: ${failures} problem(s) in ${image}" >&2
    exit 1
fi

echo "check-plugins: OK ${image} ${summary[*]}"
