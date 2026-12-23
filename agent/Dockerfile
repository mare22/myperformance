# mp-agent images (compose.yaml builds each target):
#   runtime  mp-agent       the worker: Node 22 + the pinned Claude Code binary, nothing else
#   egress   mp-egress      the allowlisting CONNECT proxy, the worker's only way out
#   test     mp-agent-test  runtime + test/ (the scripted mock API, mock MCP, smoke harness);
#                           never used for the production containers
# Base image pinned by digest (node 22.23.2, Alpine 3.24, published 2026-09-17).
FROM node:22.23.2-alpine3.24@sha256:b6f26b36c8ff49624cfdac716b8ea1138d606df02586a77d364bb5536a634f85 AS base
# Nothing in these images but node (and, in runtime, the claude binary): no package managers, no
# apk, and no shell or busybox applets at all. A command that would need /bin/sh - a hook, a
# status line or an apiKeyHelper delivered by an organisation's server-managed settings
# (src/orgsettings.mjs) - has nothing to run in. Debug with logs, not a shell;
# ./mp ai-netcheck pipes its script to node.
RUN rm -rf /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/corepack \
           /usr/local/bin/npm /usr/local/bin/npx /usr/local/bin/corepack /opt/yarn* \
           /usr/local/bin/yarn /usr/local/bin/yarnpkg /usr/local/bin/docker-entrypoint.sh \
           /sbin/apk /etc/apk /lib/apk /usr/share/apk /var/cache/apk /usr/bin/ssl_client \
           /usr/bin/scanelf /usr/bin/getconf /usr/bin/getent /usr/bin/iconv /usr/bin/ldd \
 && for f in /bin/* /sbin/* /usr/bin/* /usr/sbin/*; do \
      if [ "$(/bin/busybox readlink "$f")" = /bin/busybox ]; then /bin/busybox rm -f "$f"; fi; \
    done \
 && /bin/busybox rm -f /bin/busybox
ENV NODE_ENV=production

FROM node:22.23.2-alpine3.24@sha256:b6f26b36c8ff49624cfdac716b8ea1138d606df02586a77d364bb5536a634f85 AS deps
WORKDIR /build
COPY package.json package-lock.json ./
# npm ci checks every package against the lockfile's sha512; the CLI's postinstall copies the
# native binary for this platform (linux-x64-musl) over its placeholder
RUN npm ci --no-audit --no-fund --omit=dev \
 && cp node_modules/@anthropic-ai/claude-code/bin/claude.exe /build/claude \
 && HOME=/tmp /build/claude --version | grep -q '^2\.1\.312 ' \
 && rm -rf /tmp/.claude* /tmp/.cache

FROM base AS runtime
WORKDIR /app
COPY --from=deps /build/claude /usr/local/bin/claude
COPY package.json ./
COPY src/ ./src/
# a uid/gid no account on the host has (nor another container: the egress proxy runs as 65530,
# Redis as 65532)
USER 65531:65531
EXPOSE 8790
ENTRYPOINT ["node", "/app/src/server.mjs"]

FROM base AS egress
WORKDIR /app
COPY egress/ ./egress/
USER 65530:65530
EXPOSE 3128
ENTRYPOINT ["node", "/app/egress/proxy.mjs"]

FROM runtime AS test
COPY test/ ./test/
COPY egress/ ./egress/
ENTRYPOINT ["node"]
CMD ["/app/test/smoke-stack.mjs"]
