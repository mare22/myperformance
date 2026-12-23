// How the tools here reach the stack they test: `./mp` hands over the docker command, compose's
// arguments and the stack's name (export_stack in ./mp), one argument per line, so nothing here
// knows how docker is run on this machine or what the stack is called.

import { spawnSync } from 'node:child_process';

function need(name) {
  const value = process.env[name];
  if (!value) throw new Error(`${name} is not set: run this through ./mp (ai-smoke, ai-netcheck)`);
  return value;
}

let cached = null;

/** { name, docker: [cmd, ...args], compose: [...args], mp } - read on first use. */
export function stack() {
  cached ??= {
    name: need('MP_STACK_NAME'),
    docker: need('MP_DOCKER_ARGV').split('\n'),
    compose: need('MP_COMPOSE_ARGV').split('\n'),
    mp: need('MP_SELF'),
  };
  return cached;
}

/** A service's container in this stack: container('app') is "mp-app" in a stack named "mp". */
export const container = (service) => `${stack().name}-${service}`;

/** A network of this stack by its key in compose.yaml: network('mp-data') is "mp-data" there. */
export const network = (key) => (key === 'mp' ? stack().name : `${stack().name}-${key.replace(/^mp-/, '')}`);

/** docker <args>, synchronously; the spawnSync result. */
export function docker(args, options = {}) {
  const [cmd, ...first] = stack().docker;
  return spawnSync(cmd, [...first, ...args], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024, ...options });
}
