'use strict';

const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { test } = require('node:test');

const root = path.resolve(__dirname, '..');
const manifest = require('../scripts/vscode-dev-browser/package.json');
const expected = `${manifest.publisher}.${manifest.name}@${manifest.version}`;

function runCheck(t, options = {}) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'grocery-extension-test-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const calls = path.join(dir, 'calls');
  const extensionsDir = path.join(dir, 'extensions');
  if (!options.filesMissing) {
    const installedDir = path.join(extensionsDir, expected.replace('@', '-'));
    fs.mkdirSync(installedDir, { recursive: true });
    fs.writeFileSync(path.join(installedDir, 'package.json'), '{}');
    fs.writeFileSync(path.join(installedDir, 'extension.js'), '');
  }
  const writeCommand = (name, lines) => {
    fs.writeFileSync(path.join(dir, name), `#!/bin/bash\n${lines.join('\n')}\n`, { mode: 0o755 });
  };
  writeCommand('code', [
    'printf "code %s\\n" "$*" >> "$CALLS"',
    'if [[ "$*" == *--list-extensions* ]]; then',
    '  if [[ "${FAIL_LIST:-}" == 1 ]]; then exit 1; fi',
    '  printf "%s\\n" "$INSTALLED"',
    'fi',
    'if [[ "$*" == *--install-extension* && "${FAIL_INSTALL:-}" == 1 ]]; then exit 1; fi',
  ]);
  writeCommand('npm', [
    'printf "npm %s\\n" "$*" >> "$CALLS"',
    'if [[ "${FAIL_PACKAGE:-}" == 1 ]]; then exit 1; fi',
    'for arg in "$@"; do output="$arg"; done',
    'printf "vsix" > "$output"',
  ]);
  const result = spawnSync('bash', [
    path.join(root, 'scripts/ensure_vscode_extension.sh'),
    ...(options.force ? ['--force'] : []),
  ], {
    encoding: 'utf8',
    env: {
      ...process.env,
      PATH: `${dir}${path.delimiter}${process.env.PATH}`,
      CALLS: calls,
      GROCERY_VSCODE_EXTENSIONS_DIR: extensionsDir,
      INSTALLED: options.installed || '',
      FAIL_LIST: options.failList ? '1' : '',
      FAIL_PACKAGE: options.failPackage ? '1' : '',
      FAIL_INSTALL: options.failInstall ? '1' : '',
    },
  });
  return { result, calls: fs.existsSync(calls) ? fs.readFileSync(calls, 'utf8') : '' };
}

test('skips packaging for the installed manifest version', (t) => {
  const { result, calls } = runCheck(t, { installed: expected.toUpperCase() });
  assert.equal(result.status, 0, result.stderr);
  assert.match(calls, /^code --extensions-dir .* --profile PHP --list-extensions --show-versions\n$/);
});

test('installs missing or different versions and supports forced repair', (t) => {
  for (const options of [{}, { installed: `${manifest.publisher}.${manifest.name}@0.0.0` },
    { installed: expected, filesMissing: true }, { force: true }]) {
    const { result, calls } = runCheck(t, options);
    assert.equal(result.status, 0, result.stderr);
    assert.match(calls, /npm exec --yes --package @vscode\/vsce -- vsce package /);
    assert.match(calls, /code --extensions-dir .* --profile PHP --install-extension .*\/extension\.vsix --force/);
    if (options.filesMissing) {
      assert.match(calls, /code --extensions-dir .* --profile PHP --uninstall-extension grocery-local\.grocery-dev-browser/);
      assert.ok(calls.indexOf('npm exec') < calls.indexOf('--uninstall-extension'));
    }
  }
});

test('propagates list, packaging, and installation failures', (t) => {
  for (const options of [{ failList: true }, { failPackage: true },
    { failPackage: true, installed: expected, filesMissing: true }, { failInstall: true }]) {
    const { result, calls } = runCheck(t, options);
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /Could not (list|package|install)/);
    if (!options.failInstall) assert.doesNotMatch(calls, /--install-extension/);
    if (options.failPackage) assert.doesNotMatch(calls, /--uninstall-extension/);
  }
});
