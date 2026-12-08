#!/usr/bin/env node
'use strict';

const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawn } = require('node:child_process');

const directory = path.join(os.homedir(), '.config', 'grocery-shopping-dev');
const credentialsPath = path.join(directory, 'credentials.json');
const profilePath = path.join(directory, 'chromium-profile');
const loginUrl = 'http://localhost/grocery/?p=login';

async function main() {
  const credentials = JSON.parse(fs.readFileSync(credentialsPath, 'utf8'));
  if (typeof credentials.name !== 'string' || typeof credentials.password !== 'string') {
    throw new Error('Invalid development credentials file.');
  }
  const stat = fs.statSync(credentialsPath);
  if (stat.uid !== process.getuid() || (stat.mode & 0o077) !== 0) {
    throw new Error('Development credentials must be owned by you and inaccessible to other users.');
  }
  fs.mkdirSync(profilePath, { recursive: true, mode: 0o700 });

  const browser = spawn('chromium', [
    `--user-data-dir=${profilePath}`,
    '--remote-debugging-pipe',
    '--no-first-run',
    '--no-default-browser-check',
    'about:blank'
  ], { stdio: ['ignore', 'ignore', 'inherit', 'pipe', 'pipe'] });

  let nextId = 0;
  let buffer = '';
  const pending = new Map();
  const rejectPending = (error) => {
    for (const { reject } of pending.values()) reject(error);
    pending.clear();
  };
  browser.on('error', rejectPending);
  browser.on('exit', (code) => rejectPending(new Error(
    `Chromium exited before sign-in completed (code ${code}). Close any existing development browser and try again.`
  )));
  browser.stdio[3].on('error', rejectPending);
  browser.stdio[4].on('error', rejectPending);
  browser.stdio[4].on('data', (data) => {
    buffer += data.toString();
    let end;
    while ((end = buffer.indexOf('\0')) !== -1) {
      const message = JSON.parse(buffer.slice(0, end));
      buffer = buffer.slice(end + 1);
      if (!message.id || !pending.has(message.id)) continue;
      const { resolve, reject } = pending.get(message.id);
      pending.delete(message.id);
      if (message.error) reject(new Error(message.error.message));
      else resolve(message.result);
    }
  });

  function send(method, params = {}, sessionId) {
    return new Promise((resolve, reject) => {
      const id = ++nextId;
      pending.set(id, { resolve, reject });
      browser.stdio[3].write(JSON.stringify({ id, method, params, sessionId }) + '\0');
    });
  }

  async function evaluate(sessionId, expression) {
    const result = await send('Runtime.evaluate', {
      expression, returnByValue: true, awaitPromise: true
    }, sessionId);
    if (result.exceptionDetails) throw new Error('Browser automation failed.');
    return result.result.value;
  }

  try {
    const { targetId } = await send('Target.createTarget', { url: 'about:blank' });
    const { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });
    await send('Page.navigate', { url: loginUrl }, sessionId);
    const deadline = Date.now() + 15000;
    let submitted = false;
    while (Date.now() < deadline) {
      const state = await evaluate(sessionId, `(() => {
        if (location.href === ${JSON.stringify(loginUrl)} && document.readyState === 'complete') {
          const form = document.querySelector('form');
          if (!form || !form.elements.name || !form.elements.password || !form.elements.csrf) return 'invalid';
          if (${JSON.stringify(submitted)}) {
            return document.querySelector('.flash-error') ? 'failed' : 'waiting';
          }
          form.elements.name.value = ${JSON.stringify(credentials.name)};
          form.elements.password.value = ${JSON.stringify(credentials.password)};
          form.requestSubmit();
          return 'submitted';
        }
        if (location.origin === 'http://localhost' && location.pathname === '/grocery/' &&
            new URLSearchParams(location.search).get('p') === 'home' &&
            document.readyState === 'complete') {
          return document.querySelector('.account-name')?.textContent.trim() ===
            ${JSON.stringify(credentials.name)} ? 'signed-in' : 'invalid';
        }
        return 'waiting';
      })()`);
      if (state === 'signed-in') {
        console.log('Signed in to the development account.');
        return;
      }
      if (state === 'submitted') submitted = true;
      if (state === 'failed') throw new Error('Development sign-in failed. Check the credentials and account.');
      if (state === 'invalid') throw new Error('The local login page did not contain the expected form.');
      await new Promise((resolve) => setTimeout(resolve, 200));
    }
    throw new Error('Timed out waiting for the local application to sign in.');
  } catch (error) {
    browser.kill();
    throw error;
  }
}

main().catch((error) => {
  console.error(`Could not open the development browser: ${error.message}`);
  process.exitCode = 1;
});
