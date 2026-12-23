#!/usr/bin/env node
// A minimal MCP server (Streamable HTTP, JSON responses) for tests of the agent runtime alone,
// when Laravel's real /mcp is not the thing under test. Test-only: never in the production image.
//
// POST /mcp with Authorization: Bearer <MOCK_MCP_TOKEN> speaks JSON-RPC 2.0:
//   initialize, notifications/initialized, tools/list, tools/call, ping.
// Any other token is a 401. Every call is recorded (tool name and argument keys, never values
// that could be secrets) at GET /__mcp/calls; POST /__mcp/reset clears it; POST /__mcp/token
// {"token": "..."} sets the one token it accepts (the smoke harness sets a fresh one per run).
// The tool names mirror the real server's (App\Mcp\CoachServer) so a scenario reads the same.

import http from 'node:http';
import { createHash, randomBytes } from 'node:crypto';
import { pathToFileURL } from 'node:url';

let TOKEN = process.env.MOCK_MCP_TOKEN || '';
const CALLS = [];

// A synthetic 64x48 JPEG (a gradient with a letter, drawn by a browser's canvas: no real photo).
// meal_to_cost hands it back as MCP image content, padded with JPEG comment segments to about the
// size of a real meal photo (PHOTO_PAD_KB), so the CLI's handling of a real-sized image is what
// the photo scenario sees.
const PHOTO_BASE = Buffer.from(
  '/9j/4AAQSkZJRgABAQAAAQABAAD/4gHYSUNDX1BST0ZJTEUAAQEAAAHIAAAAAAQwAABtbnRyUkdCIFhZWiAH4AABAAEAAAAAAABhY3NwAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAQAA9tYAAQAAAADTLQAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAlkZXNjAAAA8AAAACRyWFlaAAABFAAAABRnWFlaAAABKAAAABRiWFlaAAABPAAAABR3dHB0AAABUAAAABRyVFJDAAABZAAAAChnVFJDAAABZAAAAChiVFJDAAABZAAAAChjcHJ0AAABjAAAADxtbHVjAAAAAAAAAAEAAAAMZW5VUwAAAAgAAAAcAHMAUgBHAEJYWVogAAAAAAAAb6IAADj1AAADkFhZWiAAAAAAAABimQAAt4UAABjaWFlaIAAAAAAAACSgAAAPhAAAts9YWVogAAAAAAAA9tYAAQAAAADTLXBhcmEAAAAAAAQAAAACZmYAAPKnAAANWQAAE9AAAApbAAAAAAAAAABtbHVjAAAAAAAAAAEAAAAMZW5VUwAAACAAAAAcAEcAbwBvAGcAbABlACAASQBuAGMALgAgADIAMAAxADb/2wBDAAUDBAQEAwUEBAQFBQUGBwwIBwcHBw8LCwkMEQ8SEhEPERETFhwXExQaFRERGCEYGh0dHx8fExciJCIeJBweHx7/2wBDAQUFBQcGBw4ICA4eFBEUHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh7/wAARCAAwAEADASIAAhEBAxEB/8QAGAABAQEBAQAAAAAAAAAAAAAAAwUEAQb/xAAuEAABAwMEAQICCwAAAAAAAAACAAQFAVaUA2aR01UG4iGVBxESFCIjM0FhhOP/xAAVAQEBAAAAAAAAAAAAAAAAAAAFBv/EACcRAAIBAAkDBQAAAAAAAAAAAAADAQIEESFhkaHR8FKx0jFBUWKi/9oADAMBAAIRAxEAPwCYTd/Y8LlB1IibvrJhsoOpYirA745lEZVgd78yajEJ+s5T5Fe1uMZxsbCbvrKhsoOpGTd9ZkPlB1LGVYLevMkiKsHvTmSTCFYd9w1rMe2xsLQe2bEZI9aItB7Z0Rkj1rIVYTefMijKsLvHmRTKFBjWGstB7aETkj1oi0XtoxWSPWshVhd4cyKMqw27uZBMoVjzINaw9jHG8dSTVrqeuofTDW1g0yP7qH4aVKlK1/V/la5hnrMo+jnT+kOF1yLVpQBFrp/HSKhVEq/m/Ctfs/Gn7fXRSCbvrLhsoOpGTd9ZkPlB1KIq6os9I0Kl1ObbbZ1OE6fXnEYwdiInL68onGDsXS0HtnRGSPWiLQe2fEZI9aYQkOazl5wnL28InGDsRE5e3fFV/rD2LpaD20InJHrRlovLRisketNITy8Law4Tl5dsXjD2IicvLsi8cexdLReWnFZA9aItF5akXkD1ppCZx/QY1nLiiVYPevMkiKsHvTmSVsmXqO4Gvy7/AEREz9Refa/L/eoVCyrbTw5mRSrCby5kURVhd48yKtEz9Q+ebfL/AHoiaeoPOtsD3ppCZn2DGsIxVht38yCMqw+7uZBWCaT/AJxtge9ETSe822wfemUVel06RuGNbHzzIkFWH3Zy/RFWI3Xy/Vcms75pvg+9ETWc803wvemkVWl0aR5BjXx1azsf/9k=',
  'base64',
);
const PHOTO_PAD_KB = Number(process.env.MOCK_MCP_PHOTO_KB || 300);

/** The base JPEG with COM segments (FF FE, at most 65,533 bytes each) right after SOI. */
export function paddedJpeg(kb = PHOTO_PAD_KB) {
  const segments = [];
  let left = Math.max(0, Math.round(kb * 1024) - PHOTO_BASE.length);
  while (left > 4) {
    const n = Math.min(65_533, left - 4);
    const seg = Buffer.alloc(n + 4, 0x20);
    seg[0] = 0xff;
    seg[1] = 0xfe;
    seg.writeUInt16BE(n + 2, 2);
    segments.push(seg);
    left -= n + 4;
  }
  return Buffer.concat([PHOTO_BASE.subarray(0, 2), ...segments, PHOTO_BASE.subarray(2)]);
}
const PHOTO = paddedJpeg();
export const PHOTO_SHA = createHash('sha256').update(PHOTO).digest('hex').slice(0, 12);

const TOOLS = [
  {
    name: 'training_today',
    description: 'The signed-in athlete\'s day: load, readiness and what is planned (synthetic in this mock).',
    inputSchema: { type: 'object', properties: {}, additionalProperties: false },
  },
  {
    name: 'athlete_profile',
    description: 'Anchors, zones and races (synthetic in this mock).',
    inputSchema: { type: 'object', properties: {}, additionalProperties: false },
  },
  {
    name: 'activities',
    description: 'Recent activities, newest first (synthetic in this mock).',
    inputSchema: {
      type: 'object',
      properties: { limit: { type: 'integer', minimum: 1, maximum: 50 } },
      additionalProperties: false,
    },
  },
  {
    name: 'meal_to_cost',
    description: 'The run\'s meal, with its photos as image content (synthetic in this mock).',
    inputSchema: { type: 'object', properties: {}, additionalProperties: false },
  },
  {
    name: 'cost_meal',
    description: 'Cost a pending meal (synthetic in this mock; writes nothing).',
    inputSchema: {
      type: 'object',
      properties: { meal_id: { type: 'integer' } },
      required: ['meal_id'],
      additionalProperties: false,
    },
  },
];

function send(res, status, obj, headers = {}) {
  res.writeHead(status, { 'content-type': 'application/json', ...headers });
  res.end(obj === undefined ? '' : JSON.stringify(obj));
}

function result(idv, value) {
  return { jsonrpc: '2.0', id: idv, result: value };
}

function rpcError(idv, code, message) {
  return { jsonrpc: '2.0', id: idv, error: { code, message } };
}

function handle(msg, session) {
  const { id: idv, method, params } = msg;
  if (method === 'initialize') {
    return result(idv, {
      protocolVersion: params?.protocolVersion || '2025-06-18',
      capabilities: { tools: { listChanged: false } },
      serverInfo: { name: 'mp-mock', version: '1.0.0' },
    });
  }
  if (method === 'notifications/initialized' || method?.startsWith('notifications/')) return null;
  if (method === 'ping') return result(idv, {});
  if (method === 'tools/list') return result(idv, { tools: TOOLS });
  if (method === 'tools/call') {
    const name = params?.name;
    CALLS.push({ at: new Date().toISOString(), session, name, arg_keys: Object.keys(params?.arguments || {}) });
    const tool = TOOLS.find((t) => t.name === name);
    if (!tool) return rpcError(idv, -32602, `Unknown tool: ${name}`);
    if (name === 'meal_to_cost') {
      // the real tool's shape: the meal as JSON text, then each photo as an image block
      const meal = { meal: { id: 1, sentence: 'pola ovoga', status: 'pending' }, costable: true, photos: [{ id: 7, kind: 'food_label', position: 0, sent: true }] };
      CALLS.at(-1).image_sha = PHOTO_SHA;
      CALLS.at(-1).image_bytes = PHOTO.length;
      return result(idv, {
        content: [
          { type: 'text', text: JSON.stringify(meal) },
          { type: 'text', text: 'Photo 7 (food_label), 64x48:' },
          { type: 'image', data: PHOTO.toString('base64'), mimeType: 'image/jpeg' },
        ],
        isError: false,
      });
    }
    const payload = { tool: name, ok: true, note: 'synthetic mock answer', distance_km: 42.5, missing: null };
    return result(idv, { content: [{ type: 'text', text: JSON.stringify(payload) }], isError: false });
  }
  if (idv === undefined) return null;
  return rpcError(idv, -32601, `Method not found: ${method}`);
}

export async function handleMcp(req, res) {
  const url = new URL(req.url, 'http://mock');
  if (url.pathname === '/__mcp/calls') return send(res, 200, { calls: CALLS });
  if (url.pathname === '/__mcp/token' && req.method === 'POST') {
    const chunks = [];
    for await (const c of req) chunks.push(c);
    try {
      const t = JSON.parse(Buffer.concat(chunks).toString('utf8')).token;
      TOKEN = typeof t === 'string' && t.length >= 20 ? t : '';
    } catch {
      TOKEN = '';
    }
    return send(res, 200, { ok: Boolean(TOKEN) });
  }
  if (url.pathname === '/__mcp/reset' && req.method === 'POST') {
    CALLS.length = 0;
    return send(res, 200, { ok: true });
  }
  if (url.pathname === '/__mcp/health') return send(res, 200, { ok: true });
  if (url.pathname !== '/mcp') return send(res, 404, { error: 'not found' });

  const auth = req.headers.authorization || '';
  if (!TOKEN || auth !== `Bearer ${TOKEN}`) {
    CALLS.push({ at: new Date().toISOString(), rejected: true, reason: auth ? 'wrong token' : 'no token' });
    return send(res, 401, { error: 'unauthorized' });
  }
  if (req.method === 'GET') return send(res, 405, { error: 'no server-initiated stream' }, { allow: 'POST, DELETE' });
  if (req.method === 'DELETE') return send(res, 200, {});
  if (req.method !== 'POST') return send(res, 405, { error: 'method not allowed' });

  const chunks = [];
  for await (const c of req) chunks.push(c);
  let body;
  try {
    body = JSON.parse(Buffer.concat(chunks).toString('utf8'));
  } catch {
    return send(res, 400, rpcError(null, -32700, 'Parse error'));
  }
  const session = req.headers['mcp-session-id'] || randomBytes(8).toString('hex');
  const headers = { 'mcp-session-id': session };
  if (Array.isArray(body)) {
    const out = body.map((m) => handle(m, session)).filter(Boolean);
    return out.length ? send(res, 200, out, headers) : send(res, 202, undefined, headers);
  }
  const out = handle(body, session);
  return out ? send(res, 200, out, headers) : send(res, 202, undefined, headers);
}

export function mcpCalls() {
  return CALLS;
}

export function createMockMcp() {
  return http.createServer(handleMcp);
}

if (import.meta.url === pathToFileURL(process.argv[1] || '').href) {
  const port = Number(process.env.MOCK_MCP_PORT || 4011);
  const server = createMockMcp();
  server.listen(port, '0.0.0.0', () => process.stdout.write(`${JSON.stringify({ mcp: 'listening', port })}\n`));
  for (const sig of ['SIGTERM', 'SIGINT']) process.on(sig, () => server.close(() => process.exit(0)));
}
