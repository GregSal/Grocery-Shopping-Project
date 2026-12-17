'use strict';

const vscode = require('vscode');
const fs = require('node:fs/promises');
const os = require('node:os');
const path = require('node:path');

const loginUrl = 'http://localhost/grocery/?p=login';
let launching = false;
let log;

async function withTimeout(promise, milliseconds, message) {
  let timer;
  try {
    return await Promise.race([
      promise,
      new Promise((resolve, reject) => {
        timer = setTimeout(() => reject(new Error(message)), milliseconds);
      })
    ]);
  } finally {
    clearTimeout(timer);
  }
}

async function readCredentials() {
  const file = await fs.open(
    path.join(os.homedir(), '.config', 'grocery-shopping-dev', 'credentials.json'), 'r'
  );
  try {
    const stat = await file.stat();
    if (!stat.isFile() || stat.uid !== process.getuid() || (stat.mode & 0o077) !== 0) {
      throw new Error('Development credentials must be owned by you and inaccessible to other users.');
    }
    let credentials;
    try {
      credentials = JSON.parse(await file.readFile('utf8'));
    } catch (error) {
      if (error instanceof SyntaxError) throw new Error('Invalid development credentials JSON.');
      throw error;
    }
    if (!credentials || typeof credentials.name !== 'string' || !credentials.name ||
        typeof credentials.password !== 'string' || !credentials.password) {
      throw new Error('Invalid development credentials file.');
    }
    return credentials;
  } finally {
    await file.close();
  }
}

async function evaluate(session, expression) {
  const response = await withTimeout(
    session.customRequest('evaluate', { expression, context: 'watch' }),
    2000, 'Browser evaluation is not available yet.'
  );
  return response.result;
}

async function openInternalBrowser() {
  if (launching) throw new Error('A development browser launch is already in progress.');
  launching = true;
  const sessions = new Map();
  const unavailable = new Set();
  const name = `Grocery dev ${Date.now()}`;
  const started = vscode.debug.onDidStartDebugSession((session) => {
    if (session.name === name || sessions.has(session.parentSession?.id)) {
      sessions.set(session.id, session);
      log.info(`Started browser debug session: ${session.type} (${session.id}).`);
    }
  });
  const stopped = vscode.debug.onDidTerminateDebugSession((session) => {
    sessions.delete(session.id);
  });

  try {
    const credentials = await readCredentials();
    const folder = vscode.workspace.workspaceFolders?.find((entry) =>
      entry.name === 'Grocery Shopping App'
    ) || vscode.workspace.workspaceFolders?.[0];
    log.info('Launching the integrated browser.');
    if (!await withTimeout(vscode.debug.startDebugging(folder, {
      type: 'editor-browser',
      name,
      request: 'launch',
      url: loginUrl,
      webRoot: folder ? path.join(folder.uri.fsPath, 'public') : undefined,
      // Do not write credential-bearing evaluate requests to debugger trace files.
      trace: false
    }), 20000, 'Timed out starting the integrated browser debugger.')) {
      throw new Error('VS Code could not launch its integrated browser.');
    }

    const deadline = Date.now() + 20000;
    let submitted = false;
    while (Date.now() < deadline) {
      for (const session of sessions.values()) {
        if ([...sessions.values()].some((child) => child.parentSession?.id === session.id)) continue;
        let state;
        try {
          state = await evaluate(session, `(() => {
            if (document.readyState !== 'complete') return 0;
            if (location.href === ${JSON.stringify(loginUrl)}) {
              const form = document.querySelector('form');
              if (!form?.elements.name || !form.elements.password || !form.elements.csrf) return 3;
              if (${JSON.stringify(submitted)}) return document.querySelector('.flash-error') ? 4 : 0;
              return 1;
            }
            if (location.origin === 'http://localhost' && location.pathname === '/grocery/' &&
                new URLSearchParams(location.search).get('p') === 'home') {
              return document.querySelector('.account-name')?.textContent.trim() ===
                ${JSON.stringify(credentials.name)} ? 2 : 3;
            }
            return 0;
          })()`);
        } catch (error) {
          if (!unavailable.has(session.id)) {
            log.warn(`Browser inspection not ready: ${error.message}`);
            unavailable.add(session.id);
          }
          if (/Unknown request: evaluate|Unable to evaluate|not supported|not available|execution context|not initialized|not connected/i.test(error.message)) {
            // Parent adapters and navigating pages may not yet have an execution context.
            continue;
          }
          throw new Error('Could not inspect the integrated browser login page.');
        }
        if (state === '2') {
          log.info('Verified development account sign-in.');
          return 'Signed in to the development account in the internal browser.';
        }
        if (state === '3') throw new Error('The local app did not show the expected login form or account.');
        if (state === '4') throw new Error('Development sign-in failed. Check the credentials and account.');
        if (state === '1') {
          let result;
          try {
            result = await evaluate(session, `(() => {
              if (location.href !== ${JSON.stringify(loginUrl)}) return false;
              const form = document.querySelector('form');
              if (!form?.elements.csrf) return false;
              form.elements.name.value = ${JSON.stringify(credentials.name)};
              form.elements.password.value = ${JSON.stringify(credentials.password)};
              form.requestSubmit();
              return true;
            })()`);
          } catch {
            throw new Error('Could not submit the development login form.');
          }
          if (result !== 'true') throw new Error('The login page changed before sign-in could be submitted.');
          submitted = true;
          log.info('Submitted the normal login form.');
        }
      }
      await new Promise((resolve) => setTimeout(resolve, 200));
    }
    throw new Error('Timed out signing in. Check that the local app is running and the browser remains open.');
  } finally {
    started.dispose();
    stopped.dispose();
    launching = false;
  }
}

function activate(context) {
  log = vscode.window.createOutputChannel('Grocery Development Browser', { log: true });
  context.subscriptions.push(log);
  const launch = async () => {
    try {
      const message = await openInternalBrowser();
      vscode.window.showInformationMessage(message);
      return message;
    } catch (error) {
      log.error(error.message);
      vscode.window.showErrorMessage(`Could not open Grocery: ${error.message}`);
      throw error;
    }
  };
  context.subscriptions.push(vscode.commands.registerCommand(
    'groceryDev.openInternalBrowser',
    launch
  ));
}

module.exports = { activate };
