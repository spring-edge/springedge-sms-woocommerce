// Local stand-in for the new Spring Edge API (docs of 30 Nov 2026). Logs every request as a JSON line to /logs/requests.jsonl.
// Every endpoint: POST form-encoded with apikey (must be "test-key") and format=json. Paths work with or without a trailing slash.
//   /api/web/send          sender, to, message, callbackurl, label, unicode -> {"groupID":N,"MessageIDs":"N-1","status":"AWAITED-DLR"}
//   /api/status/credit     -> {"credits":N}; N starts at 1000 and drops by 1 per accepted send
//   /api/status/message    messageid -> {"id","Recipient","status","UpdatedTime"}
//   /api/web/get_headers   -> {"headers":[{"header_name","type","templates"}]}
//   /api/web/get_templates sender -> {"header_name","templates":[{"template_text"}]}
// Errors come back as HTTP 200 (a few as a JSON object with "error", most as a plain string), except 429 and Promo Time (403).
// Message triggers in send: FAILME -> Invalid Template Match, NOFUNDS -> Insufficent Funds, BADNUM -> Invalid Mobile Numbers,
//   PROMOTIME -> 403 "Promo Time Exceeded.", RATELIMIT -> 429 + Retry-After: 30, SLOW -> nothing special.
// Control endpoints: /__log, /__reset (also restores credit and statuses), /__credit?n=0, /__status?id=61-1&status=DELIVRD,
//   /__ratelimit?path=web/get_headers&n=1 (answer the next n calls to that path with 429, Retry-After 17).
const http = require('http');
const fs = require('fs');
const { URLSearchParams } = require('url');

const LOG = process.env.MOCK_LOG || '/logs/requests.jsonl';
const KEY = 'test-key';
let credit = 1000;
let n = 0;
let statuses = {}; // messageid -> status override
let sent = {}; // messageid -> recipient
let limited = {}; // path -> remaining 429s

const TEMPLATES = {
  SPREDG: [
    'Hi {#var#}, your order #{#var#} is now {#var#}. Total {#var#}. - {#var#}',
    '{#var#} is your OTP for {#var#}. Do not share it with anyone.',
    'New order #{#var#} from {#var#}, total {#var#}. - {#var#}',
    'Order update: {#var#}',
  ],
  SEDEMO: [
    'New customer alert',
    '{#var#} {#var#}',
    'नमस्ते यह एक परीक्षण है',
    'Mobile Number verification code is {#var#} Do not share it',
    'Hello {#var#}, This is a {#var#} message from spring edge.',
  ],
  624262: ['Fixed promotional text with no variables.'],
};
const HEADERS = [
  { header_name: 'SPREDG', type: 'Transactional', templates: TEMPLATES.SPREDG.length },
  { header_name: 'SEDEMO', type: 'Transactional', templates: TEMPLATES.SEDEMO.length },
  { header_name: '624262', type: 'Promotional', templates: TEMPLATES['624262'].length },
];

const reply = (res, code, obj, headers) => {
  res.writeHead(code, Object.assign({ 'Content-Type': 'application/json' }, headers || {}));
  res.end(typeof obj === 'string' ? obj : JSON.stringify(obj));
};

http
  .createServer((req, res) => {
    let raw = '';
    req.on('data', (c) => (raw += c));
    req.on('end', () => {
      const u = new URL(req.url, 'http://x');
      const path = u.pathname.replace(/\/+$/, '');
      if (path === '/__log') {
        res.writeHead(200, { 'Content-Type': 'text/plain' });
        return res.end(fs.existsSync(LOG) ? fs.readFileSync(LOG, 'utf8') : '');
      }
      if (path === '/__reset') {
        fs.writeFileSync(LOG, '');
        credit = 1000;
        statuses = {};
        sent = {};
        limited = {};
        return reply(res, 200, { ok: true });
      }
      if (path === '/__credit') {
        credit = parseInt(u.searchParams.get('n'), 10) || 0;
        return reply(res, 200, { ok: true, credit });
      }
      if (path === '/__status') {
        statuses[u.searchParams.get('id')] = u.searchParams.get('status');
        return reply(res, 200, { ok: true });
      }
      if (path === '/__ratelimit') {
        limited[u.searchParams.get('path')] = parseInt(u.searchParams.get('n'), 10) || 1;
        return reply(res, 200, { ok: true });
      }
      const form = req.method === 'POST' ? Object.fromEntries(new URLSearchParams(raw)) : null;
      const query = Object.fromEntries(u.searchParams);
      const key = form ? form.apikey : query.apikey;
      const entry = { t: new Date().toISOString(), method: req.method, path: u.pathname, key_ok: key === KEY, query, form };
      fs.appendFileSync(LOG, JSON.stringify(entry) + '\n');

      const api = path.replace(/^\/api\//, '');
      if (limited[api] > 0) {
        limited[api] -= 1;
        return reply(res, 429, 'Too Many Requests', { 'Retry-After': '17' });
      }
      if (key !== KEY) return reply(res, 200, { error: 'Invalid API Key' });
      const f = form || query;

      if (api === 'web/send') {
        if (!f.to || !f.message || !f.sender) return reply(res, 200, 'Invalid Input Data');
        if (!HEADERS.some((h) => h.header_name === f.sender)) return reply(res, 200, 'Invalid Sender ID');
        if (f.message.includes('RATELIMIT')) return reply(res, 429, 'Too Many Requests', { 'Retry-After': '30' });
        if (f.message.includes('PROMOTIME')) return reply(res, 403, 'Promo Time Exceeded.');
        if (f.message.includes('NOFUNDS')) return reply(res, 200, 'Insufficent Funds');
        if (f.message.includes('FAILME')) return reply(res, 200, { error: 'Invalid Template Match' });
        if (f.message.includes('BADNUM')) return reply(res, 200, 'Invalid Mobile Numbers');
        if (credit <= 0) return reply(res, 200, 'Insufficent Funds');
        n += 1;
        credit -= 1;
        const id = `${60 + n}-1`;
        sent[id] = f.to;
        return reply(res, 200, { groupID: 60 + n, MessageIDs: id, status: 'AWAITED-DLR' });
      }
      if (api === 'status/credit') {
        if (credit <= 0) return reply(res, 200, 'Invalid Credentials or Inactive Account');
        return reply(res, 200, { credits: credit });
      }
      if (api === 'status/message') {
        const id = f.messageid;
        if (!id || !sent[id]) return reply(res, 200, 'Invalid Input Data');
        return reply(res, 200, { id, Recipient: sent[id], status: statuses[id] || 'AWAITED-DLR', UpdatedTime: new Date().toISOString() });
      }
      if (api === 'web/get_headers') return reply(res, 200, { headers: HEADERS });
      if (api === 'web/get_templates') {
        const t = TEMPLATES[f.sender];
        if (!t) return reply(res, 200, 'Invalid Sender ID');
        return reply(res, 200, { header_name: f.sender, templates: t.map((template_text) => ({ template_text })) });
      }
      return reply(res, 404, 'Not found');
    });
  })
  .listen(4011, '0.0.0.0', () => console.log('mock springedge on 4011'));
