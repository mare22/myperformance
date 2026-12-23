// Runs INSIDE the agent container under test (piped to `node --input-type=module -` by
// smoke-run.mjs: the image has no shell or tar). Prints one JSON object with every process's
// argv and environment and every file under /runs and /tmp, for the host-side runner to search
// for the run's secrets. The output never reaches a terminal: smoke-run.mjs reads it into memory.

import { readdirSync, readFileSync, statSync, openSync, readSync, closeSync, constants } from 'node:fs';
import path from 'node:path';

const procs = [];
for (const pid of readdirSync('/proc').filter((d) => /^\d+$/.test(d))) {
  let cmdline = '';
  let environ = '';
  try { cmdline = readFileSync(`/proc/${pid}/cmdline`, 'utf8').split('\0').join(' ').trim(); } catch { /* gone */ }
  try { environ = readFileSync(`/proc/${pid}/environ`, 'utf8'); } catch { environ = null; }
  procs.push({ pid: Number(pid), cmdline, environ });
}

const files = [];
function walk(dir) {
  let entries = [];
  try { entries = readdirSync(dir, { withFileTypes: true }); } catch { return; }
  for (const e of entries) {
    const p = path.join(dir, e.name);
    if (e.isDirectory()) walk(p);
    else if (e.isFile()) {
      try {
        if (statSync(p).size <= 8 * 1024 * 1024) files.push({ path: p, b64: readFileSync(p).toString('base64') });
      } catch { /* unreadable or gone */ }
    }
  }
}
walk('/runs');
walk('/tmp');

// the CLI's credential descriptor (fd 3), opened the way another process of the same uid could:
// non-blocking, so an empty pipe never hangs the probe (a socket cannot be opened at all)
const fds = [];
for (const p of procs.filter((x) => /^\/usr\/local\/bin\/claude /.test(x.cmdline))) {
  const fdPath = `/proc/${p.pid}/fd/3`;
  let text = '';
  let error = null;
  try {
    const fd = openSync(fdPath, constants.O_RDONLY | constants.O_NONBLOCK);
    try {
      const buf = Buffer.alloc(4096);
      const n = readSync(fd, buf, 0, buf.length, null);
      text = buf.subarray(0, n).toString('latin1');
    } catch (e) {
      error = e.code || 'read failed';
    } finally {
      closeSync(fd);
    }
  } catch (e) {
    error = e.code || 'open failed';
  }
  fds.push({ path: fdPath, text, error });
}

process.stdout.write(JSON.stringify({ procs, files, fds }));
