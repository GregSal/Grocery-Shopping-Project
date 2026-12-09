'use strict';

const assert = require('node:assert/strict');
const vscode = require('vscode');

async function run() {
  const result = await vscode.commands.executeCommand('groceryDev.openInternalBrowser');
  assert.equal(result, 'Signed in to the development account in the internal browser.');

  const task = (await vscode.tasks.fetchTasks()).find((entry) =>
    entry.name === 'Open app in internal browser'
  );
  assert.ok(task, 'The internal-browser workspace task must be available.');
  let subscription;
  let timer;
  try {
    const finished = new Promise((resolve, reject) => {
      subscription = vscode.tasks.onDidEndTaskProcess((event) => {
        if (event.execution.task.name === task.name) resolve(event.exitCode);
      });
      timer = setTimeout(() => reject(new Error('Internal-browser task timed out.')), 45000);
    });
    await vscode.tasks.executeTask(task);
    assert.equal(await finished, 0);
  } finally {
    subscription?.dispose();
    clearTimeout(timer);
  }
}

module.exports = { run };
