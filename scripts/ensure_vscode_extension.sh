#!/usr/bin/env bash
set -euo pipefail

if [[ $# -gt 1 || ( $# -eq 1 && $1 != "--force" ) ]]; then
    echo "Usage: bash scripts/ensure_vscode_extension.sh [--force]" >&2
    exit 2
fi

extension_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/vscode-dev-browser" && pwd)"
extensions_dir="${GROCERY_VSCODE_EXTENSIONS_DIR:-$HOME/.vscode/extensions}"
expected="$(node - "$extension_dir/package.json" <<'NODE'
const manifest = require(process.argv[2]);
if (typeof manifest.publisher !== 'string' ||
    typeof manifest.name !== 'string' ||
    typeof manifest.version !== 'string' ||
    !/^[a-z0-9][a-z0-9-]*$/i.test(manifest.publisher) ||
    !/^[a-z0-9][a-z0-9-]*$/i.test(manifest.name) ||
    !/^\d+\.\d+\.\d+(?:-[0-9a-z.-]+)?(?:\+[0-9a-z.-]+)?$/i.test(manifest.version)) {
  throw new Error('Invalid extension publisher, name, or version in package.json');
}
console.log(`${manifest.publisher}.${manifest.name}`.toLowerCase() + `@${manifest.version}`);
NODE
)"
extension_id="${expected%@*}"

if ! installed="$(code --extensions-dir "$extensions_dir" --profile PHP --list-extensions --show-versions)"; then
    echo "Could not list extensions in the VS Code PHP profile." >&2
    exit 1
fi

stale_registration=false
while IFS= read -r entry; do
    entry_id="${entry%@*}"
    if [[ "${entry_id,,}" == "$extension_id" && "$entry" == *@* ]]; then
        installed_dir="$extensions_dir/${entry_id,,}-${entry##*@}"
        if [[ ! -f "$installed_dir/package.json" || ! -f "$installed_dir/extension.js" ]]; then
            stale_registration=true
        elif [[ "${entry,,}" == "${expected,,}" && $# -eq 0 ]]; then
            exit 0
        fi
    fi
done <<< "$installed"

temp_dir="$(mktemp -d)"
trap 'rm -f -- "$temp_dir/extension.vsix"; rmdir -- "$temp_dir"' EXIT

echo "Installing $expected into the VS Code PHP profile..."
if ! (
    cd "$extension_dir" || exit 1
    npm exec --yes --package @vscode/vsce -- vsce package \
        --allow-missing-repository --skip-license --out "$temp_dir/extension.vsix"
); then
    echo "Could not package the local VS Code extension." >&2
    exit 1
fi
if [[ "$stale_registration" == true ]]; then
    if ! code --extensions-dir "$extensions_dir" --profile PHP --uninstall-extension "$extension_id"; then
        echo "Could not remove the stale extension registration from the VS Code PHP profile." >&2
        exit 1
    fi
fi
if ! code --extensions-dir "$extensions_dir" --profile PHP --install-extension "$temp_dir/extension.vsix" --force; then
    echo "Could not install the extension into the VS Code PHP profile." >&2
    exit 1
fi
echo "Extension installed. Reload the VS Code window if the command is not available."
